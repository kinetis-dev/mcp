<?php

declare(strict_types=1);

namespace Kinetis\Mcp\Http;

use Kinetis\Container\RequestScope;
use Kinetis\Http\Attributes\Middleware;
use Kinetis\Http\Attributes\Post;
use Generator;
use Kinetis\Http\EventStream;
use Kinetis\Http\ServerEvent;
use Kinetis\Http\StreamedResponse;
use Kinetis\McpProtocol\Exception\JsonRpcException;
use Kinetis\McpProtocol\JsonRpcCodec;
use Kinetis\McpProtocol\McpServer;
use Kinetis\Runtime\ClientConnectionInterface;
use Kinetis\Runtime\ResponseWriter;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;
use Throwable;

/**
 * MCP's Streamable HTTP transport as an ordinary route, which is what
 * gives every message the full request lifecycle with nothing special to
 * wire: dispatchCore() creates the scope this controller resolves from,
 * with every AppScope::onRequestScopeCreated() initializer already run on
 * it, and the `mcp` middleware group (resolved from the same scope, like
 * any route middleware) can authenticate and publish
 * CurrentUserInterface where the tool actually sees it. That scope is
 * passed straight to the server as the message's context; this controller
 * creates none of its own and disposes none.
 *
 * Only POST is declared. GET and DELETE answer the router's own 405
 * carrying `Allow: POST`: GET opens a server-initiated stream and DELETE
 * terminates a session, and this server implements neither. Sessions are
 * optional in this revision, so no `Mcp-Session-Id` is ever issued and
 * none is ever required.
 *
 * `MCP-Protocol-Version` is the only protocol header, and the only state
 * anything here reads about which revision is in play; nothing is
 * remembered between requests to infer it from.
 */
#[Middleware('@mcp')]
final readonly class McpController
{
    public function __construct(
        private McpServer $mcp,
        private RequestScope $scope,
        private ClientConnectionInterface $connection,
    ) {}

    #[Post('/mcp')]
    public function serve(ServerRequestInterface $request): ResponseInterface
    {
        // The body reaching here is already bounded and complete:
        // RequestBodyMiddleware settles the byte ceiling and stages the
        // whole body before any handler runs, so an oversized request is a
        // 413 that never arrives at this method. Cast rather than
        // getContents(): the staged stream is seekable and replayable, and
        // the cast is the representation that rewinds first, so a
        // middleware that already inspected the body leaves the whole
        // envelope readable here rather than an empty remainder.
        $decoded = JsonRpcCodec::decode((string) $request->getBody());

        if (\array_key_exists('errorResponse', $decoded)) {
            // Transport-level malformed input: the envelope carries the
            // JSON-RPC reason and the status says the request itself was
            // never usable.
            return $this->json($decoded['errorResponse'], 400);
        }

        if (\array_key_exists('ignored', $decoded)) {
            return new Response(202);
        }

        $message = $decoded['message'];
        $versionError = $this->protocolVersionError($request, $message);

        if ($versionError !== null) {
            return $versionError;
        }

        if ($this->wantsProgressStream($message)) {
            return $this->stream($message);
        }

        $response = $this->mcp->handle($message, null, $this->scope);

        // A valid notification is accepted and answered with no body, per
        // the transport spec. $message has already passed structural
        // validation, so a null response here is always a genuine
        // notification, never a malformed request silently swallowed.
        if ($response === null) {
            return new Response(202);
        }

        // A protocol error after a valid envelope is an ordinary JSON-RPC
        // response: the request was understood, and its outcome belongs in
        // the envelope rather than in a status code a client would have to
        // map back.
        return $this->json($response, 200);
    }

    /**
     * The one protocol-version rule this transport enforces.
     *
     * `initialize` is what establishes the version, so it may arrive
     * without the header. Every later message must carry it, and must
     * carry exactly this server's revision. A missing header on a later
     * message means the spec's 2025-03-26 fallback, which this
     * single-version server does not implement, so it is refused rather
     * than assumed: nothing is remembered from an earlier request that
     * could stand in for it.
     *
     * @param array<string, mixed> $message
     */
    private function protocolVersionError(ServerRequestInterface $request, array $message): ?ResponseInterface
    {
        $header = $request->getHeaderLine('MCP-Protocol-Version');

        if ($header === '') {
            if (($message['method'] ?? null) === 'initialize') {
                return null;
            }

            return $this->versionRefusal($message, 'The "MCP-Protocol-Version" header is required.');
        }

        if ($header === McpServer::PROTOCOL_VERSION) {
            return null;
        }

        return $this->versionRefusal(
            $message,
            'Unsupported "MCP-Protocol-Version": this server implements ' . McpServer::PROTOCOL_VERSION . ' only.',
        );
    }

    /**
     * @param array<string, mixed> $message
     */
    private function versionRefusal(array $message, string $reason): ResponseInterface
    {
        return $this->json(
            JsonRpcCodec::errorEnvelope($message['id'] ?? null, JsonRpcException::invalidRequest($reason)),
            400,
        );
    }

    /**
     * Which requests want an SSE stream at all.
     *
     * Streaming is request-only: a fully valid `tools/call` *notification*
     * carrying a well-formed progress token never opens a stream, because
     * there is no response to end it with. `array_key_exists()` rather
     * than a `?? null` check, since `id: null` is a request whose id is
     * null (an invalid one this revision rejects) and never a
     * notification.
     *
     * A malformed token is deliberately not streamed either: the server
     * rejects it with -32602, and that belongs in an ordinary JSON
     * response rather than inside a stream opened for a request that was
     * never going to produce progress.
     *
     * `$message['params']` may still be the raw, not-yet-flattened value
     * JsonRpcCodec::decode() hands back, so this reads it through the
     * codec's object accessors rather than a plain array index.
     *
     * @param array<string, mixed> $message
     */
    private function wantsProgressStream(array $message): bool
    {
        if (!\array_key_exists('id', $message) || ($message['method'] ?? null) !== 'tools/call') {
            return false;
        }

        $meta = JsonRpcCodec::objectGet($message['params'] ?? null, '_meta');
        $token = JsonRpcCodec::objectGet($meta, 'progressToken');

        return JsonRpcCodec::objectHas($meta, 'progressToken') && (\is_string($token) || \is_int($token));
    }

    /**
     * An SSE response scoped to this one request: zero or more
     * `notifications/progress` events, then one final event carrying the
     * JSON-RPC response. HTTP status is always 200: headers are sent
     * before the body starts streaming, so any JSON-RPC error surfaces
     * inside the final event's payload instead.
     *
     * The call dispatches on the very scope injected here, which Kernel
     * keeps alive until the stream is emitted or abandoned and disposes
     * exactly once through its own lease. So a streamed call resolves from
     * the same container an ordinary one does: whatever an `mcp`-group
     * middleware published is simply already there, and the rollback hook
     * Kernel registered covers the tool the same way. Nothing about the
     * scope's lifetime is this package's to decide; see
     * {@see \Kinetis\Http\StreamScopeLease}.
     *
     * The server pushes each message into its emit callback, and an
     * EventStream pulls events, so the two meet one message at a time.
     * The call runs inline in the emitter, in the Fiber that dispatched
     * the request, which request-scoped services that refuse other Fibers
     * require. The EventStream writes from a Fiber queued on the event
     * loop. The emit callback returns once the writer has written its
     * event, so progress reaches the client as the tool reports it, in
     * order, including from a tool that never waits, and the final
     * response is written last.
     *
     * When the stream ends early, because a write found the client gone,
     * the call runs on with its later messages discarded. The emitter
     * returns only after both the call and the writer have finished, so
     * neither outlives the request scope; the write failure, the
     * client's departure included, is then rethrown.
     *
     * @param array<string, mixed> $message
     */
    private function stream(array $message): ResponseInterface
    {
        $mcp = $this->mcp;
        $scope = $this->scope;
        /** @var list<array{ServerEvent, Suspension<null>|null}> $pending each event with the reporter waiting for it to be written */
        $pending = [];
        // Shared by reference with the closures below, which flip them.
        /** @var bool $finished */
        $finished = false;
        /** @var bool $closed */
        $closed = false;
        /** @var Suspension<null>|null $consumer the writer, waiting for a message */
        $consumer = null;

        $wake = static function (?Suspension &$suspension): void {
            if ($suspension !== null) {
                $waiting = $suspension;
                $suspension = null;
                $waiting->resume();
            }
        };

        $events = (static function () use (&$pending, &$finished, &$closed, &$consumer, $wake): Generator {
            try {
                while (true) {
                    if ($pending !== []) {
                        [$event, $reporter] = $pending[0];

                        yield $event;
                        \array_shift($pending);
                        $wake($reporter);

                        continue;
                    }

                    if ($finished) {
                        return;
                    }

                    $consumer = EventLoop::getSuspension();
                    $consumer->suspend();
                }
            } finally {
                $closed = true;

                foreach ($pending as [, $reporter]) {
                    $wake($reporter);
                }

                $pending = [];
            }
        })();

        $sse = EventStream::response($events, $this->connection);
        $write = $sse->getEmitter();

        return new StreamedResponse($sse, static function (ResponseWriter $writer) use ($mcp, $message, $scope, $write, &$pending, &$finished, &$closed, &$consumer, $wake): void {
            $written = false;
            $writeFailure = null;
            /** @var Suspension<null>|null $caller this emitter, waiting for the writer to finish */
            $caller = null;

            // The generator's finally block flips $closed; keep it a bool here.
            /** @var bool $closed */
            EventLoop::queue(static function () use ($write, $writer, &$written, &$writeFailure, &$caller, $wake): void {
                try {
                    $write($writer);
                } catch (Throwable $failure) {
                    $writeFailure = $failure;
                }

                $written = true;
                $wake($caller);
            });

            $emit = static function (array $payload) use (&$pending, &$closed, &$consumer, $wake): void {
                if ($closed) {
                    return;
                }

                $reporter = EventLoop::getSuspension();
                $pending[] = [self::event($payload), $reporter];
                $wake($consumer);
                $reporter->suspend();
            };

            try {
                $response = $mcp->handle($message, $emit, $scope);

                if ($response !== null && !$closed) {
                    $pending[] = [self::event($response), null];
                }
            } finally {
                $finished = true;
                $wake($consumer);

                while (!$written) {
                    $caller = EventLoop::getSuspension();
                    $caller->suspend();
                }
            }

            if ($writeFailure !== null) {
                throw $writeFailure;
            }
        });
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function event(array $payload): ServerEvent
    {
        return new ServerEvent(\json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function json(mixed $data, int $status): ResponseInterface
    {
        return new Response(
            status: $status,
            headers: ['Content-Type' => 'application/json'],
            body: \json_encode($data, JSON_THROW_ON_ERROR),
        );
    }
}
