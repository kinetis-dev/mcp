<?php

declare(strict_types=1);

namespace Kinetis\Mcp\Tests;

use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Http\Kernel;
use Kinetis\Http\Routing\Router;
use Kinetis\Http\StreamedResponse;
use Kinetis\Mcp\Http\McpController;
use Kinetis\Mcp\KinetisMcpApplication;
use Kinetis\Mcp\McpDispatcher;
use Kinetis\Mcp\McpRegistry;
use Kinetis\Mcp\ScopedMessageHandler;
use Kinetis\Mcp\Tests\Fixtures\DisposeRecorder;
use Kinetis\Mcp\Tests\Fixtures\ScopeProbeToolController;
use Kinetis\McpProtocol\McpServer;
use Kinetis\McpProtocol\ServerInfo;
use Kinetis\McpProtocol\StdioLoop;
use Kinetis\Runtime\ResponseWriter;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

/**
 * Each MCP message is its own unit of work, the same discipline an HTTP
 * request, a queue job, and a CLI command already get. Everything here
 * asserts on behavior a tool can observe (the scope it was handed, what
 * survives to the next call, when dispose hooks fire), so these tests
 * describe the contract rather than the plumbing.
 */
final class McpScopeLifecycleTest extends TestCase
{
    public function test_http_gives_each_message_its_own_scope(): void
    {
        $app = $this->app();
        $kernel = $this->kernelFor($app);

        $first = self::toolResult($this->postTool($kernel, 1));
        $second = self::toolResult($this->postTool($kernel, 2));

        // A marker registered on the first call's scope is gone on the
        // second; the scopes are per message, not shared and not the
        // disconnected autowired scope AppScope would produce (that one
        // is also fresh per get(), so the identity check below is what
        // separates the two: see the dispose test for the connected half
        // of the proof).
        self::assertFalse($first['sawEarlierMarker']);
        self::assertFalse($second['sawEarlierMarker']);
        self::assertNotSame($first['scopeObjectId'], $second['scopeObjectId']);
    }

    public function test_http_disposes_the_scope_once_the_response_is_written(): void
    {
        $app = $this->app();
        $kernel = $this->kernelFor($app);

        $response = $this->postTool($kernel, 1, 'register_dispose_hook');

        // The hook reached an AppScope-held recorder, which is only
        // possible if the scope the tool was handed is connected to the
        // real AppScope (a disconnected autowired scope would resolve a
        // fresh DisposeRecorder nobody else sees), and only counted if
        // the request lifecycle genuinely disposed the scope.
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $app->get(DisposeRecorder::class)->disposals);
    }

    public function test_stdio_gives_each_message_its_own_scope(): void
    {
        $app = $this->app();

        $lines = $this->serve($app, [self::toolCall(1, 'probe_scope'), self::toolCall(2, 'probe_scope')]);

        self::assertCount(2, $lines);
        $first = self::toolResult($lines[0]);
        $second = self::toolResult($lines[1]);

        // Object identity is deliberately not compared here: the
        // decorator releases each scope as its message ends, so PHP is
        // free to hand the next one the same object id. What a tool can
        // observe is the marker, and the negative control below shows the
        // same probe answering true when messages do share a container.
        self::assertFalse($first['sawEarlierMarker']);
        self::assertFalse($second['sawEarlierMarker'], 'state stashed on one message\'s scope must not survive to the next');
    }

    public function test_stdio_disposes_each_scope_before_reading_the_next_line(): void
    {
        $app = $this->app();

        $this->serve($app, [
            self::toolCall(1, 'register_dispose_hook'),
            self::toolCall(2, 'register_dispose_hook'),
        ]);

        self::assertSame(2, $app->get(DisposeRecorder::class)->disposals);
    }

    /**
     * The command's own construction path hands the dispatcher a
     * command-lifetime RequestScope. The per-message scope the decorator
     * creates is what a tool actually resolves from, so nothing stashed on
     * one message's scope reaches the next.
     */
    public function test_the_per_message_scope_wins_over_the_dispatchers_own_container(): void
    {
        $app = $this->app();
        $commandScope = $app->createRequestScope();
        $server = new McpServer(
            new ServerInfo('Kinetis', '1.0.0'),
            new KinetisMcpApplication($this->registry(), new McpDispatcher($commandScope)),
        );

        $lines = $this->runLoop(
            new ScopedMessageHandler($server, $app),
            [self::toolCall(1, 'probe_scope'), self::toolCall(2, 'probe_scope')],
        );

        self::assertFalse(self::toolResult($lines[1])['sawEarlierMarker']);
    }

    /**
     * The decorator is what makes a message a unit of work. Driving the
     * same server without it shares one container across messages, which
     * is the failure this package's stdio entry point exists to prevent.
     */
    public function test_the_shared_server_alone_keeps_no_per_message_scope(): void
    {
        $app = $this->app();
        $commandScope = $app->createRequestScope();
        $server = new McpServer(
            new ServerInfo('Kinetis', '1.0.0'),
            new KinetisMcpApplication($this->registry(), new McpDispatcher($commandScope)),
        );

        $lines = $this->runLoop($server, [self::toolCall(1, 'probe_scope'), self::toolCall(2, 'probe_scope')]);

        self::assertTrue(self::toolResult($lines[1])['sawEarlierMarker']);
        self::assertSame(0, $app->get(DisposeRecorder::class)->disposals);
    }

    /**
     * The streamed path: the scope lives for the whole call (the tool is
     * still reporting progress while events are written), and its dispose
     * hook fires only after the final event carrying the JSON-RPC
     * response, never between progress events.
     */
    public function test_streaming_disposes_only_after_the_final_event(): void
    {
        $app = $this->app();
        $kernel = $this->kernelFor($app);

        $request = new ServerRequest('POST', '/mcp', ['Content-Type' => 'application/json'])
            ->withHeader('MCP-Protocol-Version', '2025-06-18');
        $request->getBody()->write(\json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'register_dispose_hook',
                '_meta' => ['progressToken' => 'tok'],
            ],
        ], JSON_THROW_ON_ERROR));
        $request->getBody()->rewind();

        $response = $kernel->handle($request);
        self::assertInstanceOf(StreamedResponse::class, $response);

        // Building the response has not run the tool yet; the scope, and
        // its hook, exist only while the emitter runs.
        self::assertSame(0, $app->get(DisposeRecorder::class)->disposals);

        $frames = [];
        ($response->getEmitter())(new class ($frames) implements ResponseWriter {
            /** @param list<string> $frames */
            public function __construct(private array &$frames) {}

            #[\Override]
            public function write(string $bytes): void
            {
                $this->frames[] = $bytes;
            }
        });

        self::assertNotSame([], $frames, 'the stream wrote its final event');

        self::assertSame(1, $app->get(DisposeRecorder::class)->disposals);
    }

    private function app(): AppScope
    {
        $app = new AppScope();
        $app->instance(Config::class, new Config([]));
        $app->instance(DisposeRecorder::class, new DisposeRecorder());
        $app->instance(McpServer::class, new McpServer(
            new ServerInfo('Kinetis', '1.0.0'),
            new KinetisMcpApplication($this->registry(), new McpDispatcher($app)),
        ));
        $app->boot();

        return $app;
    }

    private function kernelFor(AppScope $app): Kernel
    {
        $router = new Router();
        $router->register(McpController::class);

        return new Kernel($app, $router, middlewareGroups: ['mcp' => []]);
    }

    private function registry(): McpRegistry
    {
        $registry = new McpRegistry();
        $registry->register(ScopeProbeToolController::class);

        return $registry;
    }

    /**
     * The stdio entry point as `mcp:serve` assembles it: the shared loop
     * over the per-message scope decorator.
     *
     * @param list<array<string, mixed>> $messages
     * @return list<array<string, mixed>>
     */
    private function serve(AppScope $app, array $messages): array
    {
        /** @var McpServer $server */
        $server = $app->get(McpServer::class);

        return $this->runLoop(new ScopedMessageHandler($server, $app), $messages);
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @return list<array<string, mixed>>
     */
    private function runLoop(\Kinetis\McpProtocol\MessageHandler $handler, array $messages): array
    {
        $raw = '';

        foreach ($messages as $message) {
            $raw .= \json_encode($message, JSON_THROW_ON_ERROR) . "\n";
        }

        $input = $this->streamOf($raw);
        $output = \fopen('php://memory', 'r+');
        \assert($output !== false);

        new StdioLoop()->run($handler, $input, $output);

        \rewind($output);
        $decoded = [];

        foreach (\explode("\n", (string) \stream_get_contents($output)) as $line) {
            if ($line !== '') {
                $decoded[] = \json_decode($line, associative: true, flags: JSON_THROW_ON_ERROR);
            }
        }

        /** @var list<array<string, mixed>> */
        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private static function toolCall(int $id, string $tool): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => ['name' => $tool]];
    }

    /**
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    private static function toolResult(array $response): array
    {
        $text = $response['result']['content'][0]['text'];
        \assert(\is_string($text));

        /** @var array<string, mixed> */
        return \json_decode($text, associative: true, flags: JSON_THROW_ON_ERROR);
    }

    private function postTool(Kernel $kernel, int $id, string $tool = 'probe_scope'): mixed
    {
        $request = new ServerRequest('POST', '/mcp', ['Content-Type' => 'application/json'])
            ->withHeader('MCP-Protocol-Version', '2025-06-18');
        $request->getBody()->write(\json_encode(self::toolCall($id, $tool), JSON_THROW_ON_ERROR));
        $request->getBody()->rewind();

        $response = $kernel->handle($request);

        if ($tool === 'register_dispose_hook') {
            return $response;
        }

        /** @var array<string, mixed> */
        return \json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return resource
     */
    private function streamOf(string $contents): mixed
    {
        $stream = \fopen('php://memory', 'r+');
        \assert($stream !== false);
        \fwrite($stream, $contents);
        \rewind($stream);

        return $stream;
    }
}
