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
use Kinetis\McpProtocol\ProtocolContext;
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
 * Both MCP eras share the one endpoint, and each POST is classified on
 * its own by {@see ProtocolContext}: a request whose `_meta` declares a
 * protocol version is modern (2026-07-28), and every other message is
 * legacy (2025-06-18). Nothing is remembered between requests to infer an
 * era from.
 *
 * Only POST is declared. GET and DELETE answer the router's own 405
 * carrying `Allow: POST`: a legacy GET opens a server-initiated stream and
 * a legacy DELETE terminates a session, this server implements neither,
 * and revision 2026-07-28 removed both. No `Mcp-Session-Id` is ever
 * issued or read.
 *
 * A legacy request is checked against `MCP-Protocol-Version` alone, and a
 * protocol error after its envelope is a 200. A modern request must mirror
 * its body in the `MCP-Protocol-Version`, `Mcp-Method` and, for
 * `tools/call` and `resources/read`, `Mcp-Name` headers, and its errors
 * carry the status revision 2026-07-28 assigns: 400 for a header
 * mismatch, malformed `_meta`, an unsupported version or a missing client
 * capability, and 404 for an unknown method.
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

        if (
            ProtocolContext::isModern($message)
            || \in_array($request->getHeaderLine('MCP-Protocol-Version'), McpServer::SUPPORTED_VERSIONS, true)
        ) {
            return $this->serveModern($request, $message);
        }

        $versionError = $this->protocolVersionError($request, $message);

        if ($versionError !== null) {
            return $versionError;
        }

        if ($this->wantsProgressStream($message)) {
            return $this->stream($message, false);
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
     * A modern message: one whose `_meta` declares a protocol version, or
     * whose `MCP-Protocol-Version` header names a modern one. The latter
     * is a modern client that left the version out of its body, which is
     * invalid params rather than a legacy request.
     *
     * The headers are checked against the body, then the body's own
     * `_meta`, all before dispatch: every one of these refusals is a 400,
     * and an SSE response, once open, commits to 200.
     *
     * Revision 2026-07-28 defines no client notification over HTTP and no
     * header rule for one, so a modern notification is accepted unchecked
     * and, like every notification, does nothing.
     *
     * @param array<string, mixed> $message
     */
    private function serveModern(ServerRequestInterface $request, array $message): ResponseInterface
    {
        if (!\array_key_exists('id', $message)) {
            return new Response(202);
        }

        $id = $message['id'];

        if (!ProtocolContext::isModern($message)) {
            return $this->json(JsonRpcCodec::errorEnvelope($id, JsonRpcException::invalidParams(
                'The "_meta.' . ProtocolContext::PROTOCOL_VERSION_KEY . '" member is required.',
            )), 400);
        }

        $mismatch = self::headerMismatch($request, $message);

        if ($mismatch !== null) {
            return $this->json(JsonRpcCodec::errorEnvelope($id, JsonRpcException::headerMismatch($mismatch)), 400);
        }

        try {
            ProtocolContext::of($message);
        } catch (JsonRpcException $e) {
            return $this->json(JsonRpcCodec::errorEnvelope($id, $e), 400);
        }

        if ($this->wantsProgressStream($message) || ($message['method'] ?? null) === 'subscriptions/listen') {
            return $this->stream($message, true);
        }

        $response = $this->mcp->handle($message, null, $this->scope);

        if ($response === null) {
            return new Response(202);
        }

        $code = JsonRpcCodec::objectGet($response['error'] ?? null, 'code');

        return $this->json($response, self::modernStatus(\is_int($code) ? $code : null));
    }

    /**
     * Why a modern request's headers do not mirror its body, or null when
     * they do. Header names are case-insensitive and values are compared
     * exactly. `Mcp-Name` mirrors the tool name, the resource URI, or a
     * `tasks/*` request's task id, and is base64-decoded first when the
     * client sent it in the `=?base64?…?=` form.
     *
     * @param array<string, mixed> $message
     */
    private static function headerMismatch(ServerRequestInterface $request, array $message): ?string
    {
        $version = $request->getHeaderLine('MCP-Protocol-Version');

        if ($version === '') {
            return 'The "MCP-Protocol-Version" header is required.';
        }

        if ($version !== ProtocolContext::declaredVersion($message)) {
            return 'The "MCP-Protocol-Version" header does not match "_meta.' . ProtocolContext::PROTOCOL_VERSION_KEY . '".';
        }

        $method = $request->getHeaderLine('Mcp-Method');

        if ($method === '') {
            return 'The "Mcp-Method" header is required.';
        }

        if ($method !== ($message['method'] ?? null)) {
            return 'The "Mcp-Method" header does not match the request method.';
        }

        $member = match ($message['method']) {
            'tools/call' => 'name',
            'resources/read' => 'uri',
            'tasks/get', 'tasks/update', 'tasks/cancel' => 'taskId',
            default => null,
        };

        if ($member === null) {
            return null;
        }

        $name = $request->getHeaderLine('Mcp-Name');

        if ($name === '') {
            return 'The "Mcp-Name" header is required.';
        }

        $decoded = self::headerValue($name);

        if ($decoded === null) {
            return 'The "Mcp-Name" header is malformed.';
        }

        if ($decoded !== JsonRpcCodec::objectGet($message['params'] ?? null, $member)) {
            return "The \"Mcp-Name\" header does not match \"params.{$member}\".";
        }

        return null;
    }

    /**
     * A mirrored header's value: the decoded bytes of the `=?base64?…?=`
     * form, or a plain value made only of visible ASCII, space and tab.
     * Null when it is neither, which includes base64 that does not decode.
     */
    private static function headerValue(string $value): ?string
    {
        if (\strlen($value) >= 11 && \str_starts_with($value, '=?base64?') && \str_ends_with($value, '?=')) {
            $decoded = \base64_decode(\substr($value, 9, -2), true);

            return $decoded === false ? null : $decoded;
        }

        return \preg_match('/^[\x20-\x7E\t]*$/', $value) === 1 ? $value : null;
    }

    /**
     * The status of a dispatched modern response: 400 for a missing client
     * capability, 404 for an unknown method, and 200 for a result and for
     * every other error. A header mismatch, an unsupported version and
     * malformed `_meta` never reach dispatch; see serveModern().
     */
    private static function modernStatus(?int $code): int
    {
        return match ($code) {
            -32021 => 400,
            -32601 => 404,
            default => 200,
        };
    }

    /**
     * The one protocol-version rule the legacy era enforces.
     *
     * `initialize` is what establishes the version, so it may arrive
     * without the header. Every later message must carry it, and must
     * carry exactly revision 2025-06-18. A missing header on a later
     * message means the spec's 2025-03-26 fallback, which this server does
     * not implement, so it is refused rather than assumed: nothing is
     * remembered from an earlier request that could stand in for it.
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

        if ($header === McpServer::LEGACY_PROTOCOL_VERSION) {
            return null;
        }

        return $this->versionRefusal(
            $message,
            'Unsupported "MCP-Protocol-Version": a request without "_meta.' . ProtocolContext::PROTOCOL_VERSION_KEY
            . '" speaks ' . McpServer::LEGACY_PROTOCOL_VERSION . ' only.',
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
     * Which `tools/call` requests want an SSE stream for their progress. A
     * modern `subscriptions/listen` streams as well; see serveModern().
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
     * the call's later messages are discarded. The emitter returns only
     * after both the call and the writer have finished, so neither
     * outlives the request scope; the write failure, the client's
     * departure included, is then rethrown.
     *
     * In the modern era a closed stream is the client cancelling the
     * call. The call is told through its ProgressEmitter as soon as the
     * stream has ended or the runtime reports the client gone, and nothing
     * further is written for it, its final response included. A legacy
     * call is never cancelled: revision 2025-06-18 does not treat a
     * disconnect as cancellation, so it runs on to its end.
     *
     * @param array<string, mixed> $message
     */
    private function stream(array $message, bool $modern): ResponseInterface
    {
        $mcp = $this->mcp;
        $scope = $this->scope;
        $connection = $this->connection;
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

        return new StreamedResponse($sse, static function (ResponseWriter $writer) use ($mcp, $message, $scope, $modern, $connection, $write, &$pending, &$finished, &$closed, &$consumer, $wake): void {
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
                /** @var Suspension<null>|null $caller */
                $wake($caller);
            });

            $emit = static function (array $payload) use (&$pending, &$closed, &$consumer, $wake): void {
                if ($closed) {
                    return;
                }

                $reporter = EventLoop::getSuspension();
                $pending[] = [self::event($payload), $reporter];
                /** @var Suspension<null>|null $consumer */
                $wake($consumer);
                $reporter->suspend();
            };

            $cancelled = $modern
                ? static function () use (&$closed, $connection): bool {
                    return $closed || $connection->isGone();
                }
                : null;

            try {
                $response = $mcp->handle($message, $emit, $scope, $cancelled);

                if ($response !== null && !$closed && !($cancelled !== null && $cancelled())) {
                    $pending[] = [self::event($response), null];
                }
            } finally {
                $finished = true;
                /** @var Suspension<null>|null $consumer */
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
     * @param array<mixed> $payload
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
