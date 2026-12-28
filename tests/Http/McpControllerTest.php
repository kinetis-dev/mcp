<?php

declare(strict_types=1);

namespace Kinetis\Mcp\Tests\Http;

use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Http\Kernel;
use Kinetis\Http\Routing\Router;
use Kinetis\Http\StreamedResponse;
use Kinetis\Mcp\Http\McpController;
use Kinetis\Mcp\Http\McpOriginMiddleware;
use Kinetis\Mcp\KinetisMcpApplication;
use Kinetis\Mcp\McpDispatcher;
use Kinetis\Mcp\McpRegistry;
use Kinetis\Mcp\RequestStateSigner;
use Kinetis\Mcp\Tests\Fixtures\AccountController;
use Kinetis\Mcp\Tests\Fixtures\ApprovalToolController;
use Kinetis\Mcp\Tests\Fixtures\CancellableProgressController;
use Kinetis\Mcp\Tests\Fixtures\ConcurrentProgressController;
use Kinetis\Mcp\Tests\Fixtures\DisposalFailingToolController;
use Kinetis\Mcp\Tests\Fixtures\DisposalRecorder;
use Kinetis\Mcp\Tests\Fixtures\GlobalMiddleware;
use Kinetis\Mcp\Tests\Fixtures\IdentityReportingController;
use Kinetis\Mcp\Tests\Fixtures\InMemoryLogger;
use Kinetis\Mcp\Tests\Fixtures\McpGroupMiddleware;
use Kinetis\Mcp\Tests\Fixtures\NotificationExecutionRecorder;
use Kinetis\Mcp\Tests\Fixtures\ProgressNotificationToolController;
use Kinetis\Mcp\Tests\Fixtures\ProgressReportingController;
use Kinetis\Mcp\Tests\Fixtures\PublishesRequestNoteMiddleware;
use Kinetis\Mcp\Tests\Fixtures\PublishesUserMiddleware;
use Kinetis\Mcp\Tests\Fixtures\ReadsBodyMiddleware;
use Kinetis\Mcp\Tests\Fixtures\RecordingMiddleware;
use Kinetis\Mcp\Tests\Fixtures\RequestNoteReportingController;
use Kinetis\Mcp\Tests\Fixtures\StreamingProgressController;
use Kinetis\Mcp\Tests\Fixtures\StreamingProgressRecorder;
use Kinetis\Mcp\Tests\Fixtures\ThrowingLogger;
use Kinetis\Mcp\Tests\Fixtures\ThrowingResourceController;
use Kinetis\Mcp\Tests\Fixtures\ThrowsAfterFirstResolutionLogger;
use Kinetis\Mcp\Tests\Fixtures\UserController;
use Kinetis\McpProtocol\McpServer;
use Kinetis\McpProtocol\ProtocolContext;
use Kinetis\McpProtocol\ServerInfo;
use Kinetis\Runtime\ClientConnectionInterface;
use Kinetis\Runtime\Exception\ClientGoneException;
use Kinetis\Runtime\ResponseWriter;
use Kinetis\Runtime\UnobservableClientConnection;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * The /mcp endpoint as an ordinary route: MCP Streamable HTTP in both
 * eras, origin validation, the `mcp` middleware group, the SSE progress
 * stream, and the spec's own 405s, all exercised through a real
 * Kernel::handle() call the same way any other route is.
 *
 * A legacy (2025-06-18) request carries `MCP-Protocol-Version` as its only
 * protocol header. A modern (2026-07-28) request declares its version in
 * `_meta` and mirrors it, its method and its tool name or resource URI in
 * headers. This server issues no session in either era, so nothing here
 * carries or expects an `Mcp-Session-Id`.
 */
final class McpControllerTest extends TestCase
{
    private const string PROTOCOL_VERSION = '2025-06-18';

    /**
     * A real POST /mcp request carrying the protocol-version header every
     * non-initialize message needs.
     *
     * @param array<string, mixed> $body
     */
    private function mcpRequest(array $body, string $path = '/mcp'): ServerRequest
    {
        return new ServerRequest('POST', $path, body: json_encode($body))
            ->withHeader('MCP-Protocol-Version', self::PROTOCOL_VERSION);
    }

    /**
     * Without McpController registered there is no /mcp at all; the
     * endpoint exists exactly when this package's controller is
     * discovered, and nowhere in Kernel otherwise.
     */
    public function test_mcp_endpoint_is_absent_without_the_controller(): void
    {
        $app = new AppScope();
        $app->boot();
        $router = new Router();
        $router->register(UserController::class);

        $response = new Kernel($app, $router)->handle(new ServerRequest('POST', '/mcp', body: '{}'));

        self::assertSame(404, $response->getStatusCode());
    }

    public function test_mcp_endpoint_handles_json_rpc_over_http_when_provided(): void
    {
        $kernel = $this->mcpEnabledKernel();

        $response = $kernel->handle($this->mcpRequest([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
        ]));

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertSame('get_user_status', $body['result']['tools'][0]['name']);
    }

    /**
     * `/mcp` is an ordinary Router route, and the Router normalises the
     * trailing slash on both the registered path and the request path, so
     * `/mcp/` reaches the same controller without a redirect.
     */
    public function test_mcp_endpoint_answers_with_a_trailing_slash_too(): void
    {
        $kernel = $this->mcpEnabledKernel();

        $response = $kernel->handle($this->mcpRequest([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
        ], path: '/mcp/'));

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertSame('get_user_status', $body['result']['tools'][0]['name']);
    }

    /**
     * The terminal-boundary regression, run through a real Kernel
     * request/response cycle: a protocol error after a valid envelope
     * stays a 200 carrying the JSON-RPC error, and a broken logger must
     * not turn that into a crashed request or a leaked secret either.
     */
    public function test_a_failing_resource_with_a_throwing_logger_still_returns_a_generic_error_over_http(): void
    {
        $kernel = $this->mcpEnabledKernelWithThrowingResource(new ThrowingLogger());

        $response = $kernel->handle($this->mcpRequest([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'resources/read',
            'params' => ['uri' => 'kinetis://throws'],
        ]));

        self::assertSame(200, $response->getStatusCode());
        $rawBody = (string) $response->getBody();
        $body = json_decode($rawBody, true);

        self::assertSame(-32603, $body['error']['code']);
        self::assertSame('Internal error.', $body['error']['message']);
        self::assertStringNotContainsString('hunter2', $rawBody);
        self::assertStringNotContainsString('SQLSTATE', $rawBody);
        self::assertStringNotContainsString('logger itself failed', $rawBody);
    }

    /**
     * A well-formed, oversized JSON-RPC body. McpController::serve()
     * itself never gets far enough to answer "Parse error." for this one.
     * RequestBodyMiddleware stages and counts the body before any handler
     * runs, so this is a 413 before the server ever sees a decoded
     * message. No Content-Length header at all, so the declared-header
     * check cannot catch it either; only the staged byte count can.
     */
    public function test_an_oversized_mcp_body_with_no_content_length_is_rejected_with_413(): void
    {
        $kernel = $this->mcpEnabledKernel(config: ['MAX_BODY_SIZE' => '50']);

        $payload = json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
            'params' => ['padding' => str_repeat('x', 200)],
        ]);
        self::assertGreaterThan(50, strlen($payload));

        $response = $kernel->handle(new ServerRequest('POST', '/mcp', body: $payload));

        self::assertSame(413, $response->getStatusCode());
    }

    /**
     * The same oversized body, this time with a Content-Length header that
     * understates the real size below the configured cap; the
     * declared-header check alone would pass this through, so only the
     * actual-bytes-read backstop closes it.
     */
    public function test_an_oversized_mcp_body_with_an_understated_content_length_is_rejected_with_413(): void
    {
        $kernel = $this->mcpEnabledKernel(config: ['MAX_BODY_SIZE' => '50']);

        $payload = json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
            'params' => ['padding' => str_repeat('x', 200)],
        ]);
        self::assertGreaterThan(50, strlen($payload));

        $response = $kernel->handle(new ServerRequest(
            'POST',
            '/mcp',
            headers: ['Content-Length' => '10'],
            body: $payload,
        ));

        self::assertSame(413, $response->getStatusCode());
    }

    /**
     * The control: a genuinely small, well-formed request under the same
     * configured cap must still be processed normally; the cap closes a
     * real gap without breaking the endpoint for anyone who fits under it.
     */
    public function test_a_small_mcp_body_under_the_configured_limit_is_processed_normally(): void
    {
        $kernel = $this->mcpEnabledKernel(config: ['MAX_BODY_SIZE' => '500']);

        $request = $this->mcpRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        // getSize(), never (string); the latter reads (and leaves
        // consumed) the same PSR-7 stream the kernel is about to read from
        // itself.
        self::assertLessThanOrEqual(500, $request->getBody()->getSize());

        $response = $kernel->handle($request);

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertSame('get_user_status', $body['result']['tools'][0]['name']);
    }

    /**
     * A middleware that inspected the staged body leaves its cursor at the
     * end, where `getContents()` answers with an empty string. The
     * controller reads the replayable full representation instead, so the
     * whole envelope, arguments included, still reaches the tool.
     */
    public function test_the_whole_envelope_reaches_the_tool_after_a_middleware_read_the_body(): void
    {
        ReadsBodyMiddleware::$bytesRead = 0;

        $kernel = $this->mcpEnabledKernel([ReadsBodyMiddleware::class]);

        $response = $kernel->handle($this->mcpRequest([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'create_user',
                'arguments' => ['data' => ['name' => 'Alon', 'email' => 'alon@example.com']],
            ],
        ]));

        self::assertGreaterThan(0, ReadsBodyMiddleware::$bytesRead, 'the middleware has to have drained the body for this to prove anything');

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertSame(
            ['name' => 'Alon', 'email' => 'alon@example.com'],
            json_decode($body['result']['content'][0]['text'], true),
        );
    }

    // --- /mcp Origin validation and the scoped `mcp` middleware group. ---

    public function test_a_request_with_no_origin_header_reaches_mcp_regardless_of_the_allow_list(): void
    {
        $kernel = $this->mcpEnabledKernel(config: ['MCP_ALLOWED_ORIGINS' => 'https://allowed.example']);

        $response = $kernel->handle($this->mcpToolsListRequest());

        self::assertSame(200, $response->getStatusCode());
    }

    public function test_an_origin_not_on_the_allow_list_is_rejected_with_403(): void
    {
        $kernel = $this->mcpEnabledKernel(config: ['MCP_ALLOWED_ORIGINS' => 'https://allowed.example']);

        $response = $kernel->handle($this->mcpToolsListRequest()->withHeader('Origin', 'https://evil.example'));

        self::assertSame(403, $response->getStatusCode());
    }

    public function test_an_origin_on_the_allow_list_is_accepted(): void
    {
        $kernel = $this->mcpEnabledKernel(config: ['MCP_ALLOWED_ORIGINS' => 'https://allowed.example']);

        $response = $kernel->handle($this->mcpToolsListRequest()->withHeader('Origin', 'https://allowed.example'));

        self::assertSame(200, $response->getStatusCode());
    }

    public function test_each_comma_separated_allowed_origin_is_trimmed(): void
    {
        $kernel = $this->mcpEnabledKernel(config: [
            'MCP_ALLOWED_ORIGINS' => 'https://first.example, https://second.example',
        ]);

        $response = $kernel->handle($this->mcpToolsListRequest()->withHeader('Origin', 'https://second.example'));

        self::assertSame(200, $response->getStatusCode());
    }

    public function test_the_default_allow_list_rejects_any_origin_at_all(): void
    {
        $kernel = $this->mcpEnabledKernel();

        $response = $kernel->handle($this->mcpToolsListRequest()->withHeader('Origin', 'https://anything.example'));

        self::assertSame(403, $response->getStatusCode());
    }

    public function test_discovered_mcp_middleware_runs_for_mcp_but_not_for_a_normal_route_or_openapi(): void
    {
        RecordingMiddleware::$log = [];
        $kernel = $this->mcpEnabledKernel(extraGroupMiddleware: [McpGroupMiddleware::class]);

        $kernel->handle($this->mcpToolsListRequest());
        self::assertSame([McpGroupMiddleware::class], RecordingMiddleware::$log);

        RecordingMiddleware::$log = [];
        $kernel->handle(new ServerRequest('GET', '/users/1'));
        self::assertSame([], RecordingMiddleware::$log);

        RecordingMiddleware::$log = [];
        $kernel->handle(new ServerRequest('GET', '/openapi.json'));
        self::assertSame([], RecordingMiddleware::$log);
    }

    /**
     * The `mcp` group is route middleware, which runs inside the global
     * pipeline rather than instead of it; global concerns keep wrapping
     * /mcp like any other route.
     */
    public function test_the_mcp_group_runs_inside_the_global_pipeline_not_instead_of_it(): void
    {
        $app = $this->appWith(AccountController::class);
        $app->middleware(GlobalMiddleware::class);
        $app->boot();

        $kernel = $this->kernelFor($app, ['mcp' => [McpGroupMiddleware::class]]);

        RecordingMiddleware::$log = [];
        $kernel->handle($this->mcpToolsListRequest());

        self::assertSame([GlobalMiddleware::class, McpGroupMiddleware::class], RecordingMiddleware::$log);
    }

    // --- MCP 2025-06-18 Streamable HTTP. ---

    public function test_initialize_is_accepted_without_the_protocol_version_header(): void
    {
        $kernel = $this->emptyMcpKernel();

        $request = new ServerRequest('POST', '/mcp', body: json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => (object) [],
                'clientInfo' => ['name' => 'claude-code', 'version' => '2.1.273'],
            ],
        ]));

        $response = $kernel->handle($request);

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertSame(self::PROTOCOL_VERSION, $body['result']['protocolVersion']);
        self::assertSame('', $response->getHeaderLine('Mcp-Session-Id'));
    }

    public function test_a_subsequent_request_carrying_the_protocol_version_header_is_accepted(): void
    {
        $kernel = $this->emptyMcpKernel();

        $response = $kernel->handle($this->mcpRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], json_decode((string) $response->getBody(), true)['result']);
    }

    /**
     * A missing header on a non-initialize message means the spec's
     * 2025-03-26 fallback, which this single-version server does not
     * implement. Nothing is remembered from an earlier request to stand in
     * for it, so it is refused rather than assumed.
     */
    public function test_a_subsequent_request_without_the_protocol_version_header_is_rejected(): void
    {
        $kernel = $this->emptyMcpKernel();

        $request = new ServerRequest('POST', '/mcp', body: json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
        ]));

        $response = $kernel->handle($request);

        self::assertSame(400, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertSame(-32600, $body['error']['code']);
        self::assertSame(1, $body['id']);
    }

    /**
     * Initializing once does not let the next request omit its header:
     * this transport keeps no negotiated state, which is what makes one
     * server instance safe behind a stateless HTTP route.
     */
    public function test_an_earlier_initialize_does_not_excuse_a_later_missing_header(): void
    {
        $kernel = $this->emptyMcpKernel();

        $kernel->handle(new ServerRequest('POST', '/mcp', body: json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => self::PROTOCOL_VERSION,
                'capabilities' => (object) [],
                'clientInfo' => ['name' => 'probe', 'version' => '1.0'],
            ],
        ])));

        $response = $kernel->handle(new ServerRequest('POST', '/mcp', body: json_encode([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/list',
        ])));

        self::assertSame(400, $response->getStatusCode());
    }

    public function test_an_unsupported_protocol_version_header_is_rejected(): void
    {
        $kernel = $this->emptyMcpKernel();

        $request = $this->mcpRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->withHeader('MCP-Protocol-Version', '2025-11-25');

        $response = $kernel->handle($request);

        self::assertSame(400, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertSame(-32600, $body['error']['code']);
        self::assertStringContainsString(self::PROTOCOL_VERSION, $body['error']['message']);
    }

    /**
     * Even `initialize` is refused when it names a version this server
     * does not speak in the header: the header is the transport's own
     * claim, distinct from the body's `protocolVersion`, which is
     * negotiated rather than refused.
     */
    public function test_initialize_with_an_unsupported_protocol_version_header_is_rejected(): void
    {
        $kernel = $this->emptyMcpKernel();

        $request = new ServerRequest('POST', '/mcp', body: json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => self::PROTOCOL_VERSION,
                'capabilities' => (object) [],
                'clientInfo' => ['name' => 'probe', 'version' => '1.0'],
            ],
        ]))->withHeader('MCP-Protocol-Version', '2024-11-05');

        self::assertSame(400, $kernel->handle($request)->getStatusCode());
    }

    /**
     * An earlier revision of this transport mirrored `method` and
     * `params.name` into headers and refused a request whose headers did
     * not match. Those headers are not part of `2025-06-18`: a client
     * still sending them is answered normally, and a value contradicting
     * the body changes nothing.
     */
    public function test_the_removed_mirrored_headers_are_ignored_rather_than_checked(): void
    {
        $kernel = $this->mcpEnabledKernel();

        $request = $this->mcpRequest([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'get_user_status', 'arguments' => ['userId' => 7]],
        ])
            ->withHeader('Mcp-Method', 'resources/read')
            ->withHeader('Mcp-Name', 'some_other_tool');

        $response = $kernel->handle($request);

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertFalse($body['result']['isError']);
        self::assertSame(
            ['userId' => 7, 'status' => 'active'],
            json_decode($body['result']['content'][0]['text'], true),
        );
    }

    public function test_mcp_endpoint_returns_202_for_a_notification(): void
    {
        $kernel = $this->emptyMcpKernel();

        $response = $kernel->handle($this->mcpRequest([
            'jsonrpc' => '2.0',
            'method' => 'notifications/initialized',
        ]));

        self::assertSame(202, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
    }

    public function test_a_client_response_message_is_accepted_and_never_answered(): void
    {
        $kernel = $this->emptyMcpKernel();

        $response = $kernel->handle($this->mcpRequest([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => (object) [],
        ]));

        self::assertSame(202, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
    }

    public function test_mcp_endpoint_returns_405_for_get_since_no_server_initiated_stream_is_supported(): void
    {
        $kernel = $this->emptyMcpKernel();

        $response = $kernel->handle(new ServerRequest('GET', '/mcp'));

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('POST', $response->getHeaderLine('Allow'));
    }

    public function test_mcp_endpoint_returns_405_for_delete_since_session_termination_is_not_supported(): void
    {
        // DELETE terminates a session under the optional Mcp-Session-Id
        // mechanism. This server issues no session, so the route answers
        // the router's ordinary 405 rather than implementing one.
        $kernel = $this->emptyMcpKernel();

        $response = $kernel->handle(new ServerRequest('DELETE', '/mcp'));

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('POST', $response->getHeaderLine('Allow'));
    }

    /**
     * A method this server does not implement is understood but
     * unanswerable, which is a JSON-RPC outcome rather than a transport
     * one: 200 with the error in the envelope.
     */
    public function test_an_unknown_method_is_a_json_rpc_error_inside_a_200(): void
    {
        $kernel = $this->emptyMcpKernel();

        $response = $kernel->handle($this->mcpRequest([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'prompts/list',
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(-32601, json_decode((string) $response->getBody(), true)['error']['code']);
    }

    // --- MCP 2026-07-28 Streamable HTTP. ---

    public function test_a_modern_discover_is_answered_with_the_modern_versions_and_cache_hints(): void
    {
        $response = $this->emptyMcpKernel()->handle($this->modernRequest('server/discover'));

        self::assertSame(200, $response->getStatusCode());
        $result = json_decode((string) $response->getBody(), true)['result'];
        self::assertSame('complete', $result['resultType']);
        self::assertSame(['2026-07-28'], $result['supportedVersions']);
        self::assertSame(0, $result['ttlMs']);
        self::assertSame('public', $result['cacheScope']);
        self::assertSame(['name' => 'Kinetis', 'version' => '1.0.0'], $result['_meta']['io.modelcontextprotocol/serverInfo']);
    }

    public function test_a_modern_list_carries_the_modern_fields_and_a_legacy_one_does_not(): void
    {
        $kernel = $this->mcpEnabledKernel();

        $modern = json_decode((string) $kernel->handle($this->modernRequest('tools/list'))->getBody(), true)['result'];
        $legacy = json_decode((string) $kernel->handle($this->mcpToolsListRequest())->getBody(), true)['result'];

        self::assertSame(['complete', 0, 'public'], [$modern['resultType'], $modern['ttlMs'], $modern['cacheScope']]);
        self::assertSame($legacy['tools'], $modern['tools']);

        foreach (['resultType', 'ttlMs', 'cacheScope', '_meta'] as $member) {
            self::assertArrayNotHasKey($member, $legacy);
        }
    }

    public function test_an_unsupported_modern_version_is_a_400_naming_the_supported_ones(): void
    {
        $response = $this->emptyMcpKernel()->handle($this->modernRequest('tools/list', version: '2099-01-01'));

        self::assertSame(400, $response->getStatusCode());
        $error = json_decode((string) $response->getBody(), true)['error'];
        self::assertSame(-32022, $error['code']);
        self::assertSame(['supported' => ['2026-07-28'], 'requested' => '2099-01-01'], $error['data']);
    }

    /**
     * @return iterable<string, array{array<string, string|null>}>
     */
    public static function mismatchedModernHeaders(): iterable
    {
        yield 'no MCP-Protocol-Version' => [['MCP-Protocol-Version' => null]];
        yield 'MCP-Protocol-Version differs from _meta' => [['MCP-Protocol-Version' => '2025-06-18']];
        yield 'no Mcp-Method' => [['Mcp-Method' => null]];
        yield 'Mcp-Method differs from the body' => [['Mcp-Method' => 'tools/list']];
        yield 'no Mcp-Name' => [['Mcp-Name' => null]];
        yield 'Mcp-Name differs from the body' => [['Mcp-Name' => 'create_user']];
        yield 'base64 Mcp-Name decoding to another name' => [['Mcp-Name' => '=?base64?' . base64_encode('create_user') . '?=']];
        yield 'base64 Mcp-Name that does not decode' => [['Mcp-Name' => '=?base64?not*base64?=']];
    }

    /**
     * @param array<string, string|null> $headers
     */
    #[DataProvider('mismatchedModernHeaders')]
    public function test_a_modern_header_that_is_missing_or_differs_from_the_body_is_a_400_header_mismatch(array $headers): void
    {
        $response = $this->mcpEnabledKernel()->handle(
            $this->modernRequest('tools/call', ['name' => 'get_user_status', 'arguments' => ['userId' => 7]], headers: $headers),
        );

        self::assertSame(400, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertSame(-32020, $body['error']['code']);
        self::assertSame(1, $body['id']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function matchingToolNames(): iterable
    {
        yield 'plain' => ['get_user_status'];
        yield 'base64' => ['=?base64?' . base64_encode('get_user_status') . '?='];
    }

    #[DataProvider('matchingToolNames')]
    public function test_a_modern_tool_call_whose_headers_mirror_the_body_runs(string $name): void
    {
        $response = $this->mcpEnabledKernel()->handle(
            $this->modernRequest('tools/call', ['name' => 'get_user_status', 'arguments' => ['userId' => 7]], headers: ['Mcp-Name' => $name]),
        );

        self::assertSame(200, $response->getStatusCode());
        $result = json_decode((string) $response->getBody(), true)['result'];
        self::assertSame('complete', $result['resultType']);
        self::assertSame(['userId' => 7, 'status' => 'active'], json_decode($result['content'][0]['text'], true));
    }

    public function test_a_modern_read_mirrors_the_uri_and_an_unknown_one_is_invalid_params(): void
    {
        $kernel = $this->mcpEnabledKernel();

        $read = $kernel->handle($this->modernRequest('resources/read', ['uri' => 'kinetis://status']));
        $missing = $kernel->handle($this->modernRequest('resources/read', ['uri' => 'kinetis://missing']));
        $mismatch = $kernel->handle($this->modernRequest('resources/read', ['uri' => 'kinetis://status'], headers: ['Mcp-Name' => 'kinetis://other']));

        self::assertSame(200, $read->getStatusCode());
        self::assertSame('private', json_decode((string) $read->getBody(), true)['result']['cacheScope']);
        self::assertSame(200, $missing->getStatusCode());
        self::assertSame(-32602, json_decode((string) $missing->getBody(), true)['error']['code']);
        self::assertSame(400, $mismatch->getStatusCode());
    }

    public function test_a_modern_unknown_method_is_a_404_and_a_legacy_one_stays_a_200(): void
    {
        $kernel = $this->emptyMcpKernel();

        $modern = $kernel->handle($this->modernRequest('ping'));
        $legacy = $kernel->handle($this->mcpRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'server/discover']));

        self::assertSame(404, $modern->getStatusCode());
        self::assertSame(-32601, json_decode((string) $modern->getBody(), true)['error']['code']);
        self::assertSame(200, $legacy->getStatusCode());
        self::assertSame(-32601, json_decode((string) $legacy->getBody(), true)['error']['code']);
    }

    /**
     * A modern header with no version in the body is a modern client that
     * left out a required member, not a legacy request.
     */
    public function test_a_modern_header_without_a_body_version_is_a_400_invalid_params(): void
    {
        $request = new ServerRequest('POST', '/mcp', body: json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'server/discover',
            'params' => ['_meta' => [ProtocolContext::CLIENT_CAPABILITIES_KEY => new stdClass()]],
        ]))->withHeader('MCP-Protocol-Version', '2026-07-28')->withHeader('Mcp-Method', 'server/discover');

        $response = $this->emptyMcpKernel()->handle($request);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(-32602, json_decode((string) $response->getBody(), true)['error']['code']);
    }

    public function test_modern_meta_without_client_capabilities_is_a_400_invalid_params(): void
    {
        $request = new ServerRequest('POST', '/mcp', body: json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
            'params' => ['_meta' => [ProtocolContext::PROTOCOL_VERSION_KEY => '2026-07-28']],
        ]))->withHeader('MCP-Protocol-Version', '2026-07-28')->withHeader('Mcp-Method', 'tools/list');

        $response = $this->emptyMcpKernel()->handle($request);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(-32602, json_decode((string) $response->getBody(), true)['error']['code']);
    }

    public function test_a_modern_initialize_is_a_404(): void
    {
        $response = $this->emptyMcpKernel()->handle($this->modernRequest('initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => new stdClass(),
            'clientInfo' => ['name' => 'probe', 'version' => '1.0'],
        ]));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(-32601, json_decode((string) $response->getBody(), true)['error']['code']);
    }

    /**
     * A tool that asks the user, called by a client that declared no
     * elicitation: the -32021 its call raises is a 400.
     */
    public function test_a_tool_needing_a_capability_the_client_lacks_is_a_400(): void
    {
        $response = $this->kernelWith(ApprovalToolController::class)->handle(
            $this->modernRequest('tools/call', ['name' => 'delete_order', 'arguments' => ['orderId' => 7]]),
        );

        self::assertSame(400, $response->getStatusCode());
        $error = json_decode((string) $response->getBody(), true)['error'];
        self::assertSame(-32021, $error['code']);
        self::assertSame(['requiredCapabilities' => ['elicitation' => ['form' => []]]], $error['data']);
    }

    /**
     * Asked for input over HTTP, the call is an ordinary 200 carrying the
     * input-required result; the key is only needed to sign its state.
     */
    public function test_a_tool_asking_the_user_answers_input_required_over_http(): void
    {
        $app = new AppScope();
        $app->instance(Config::class, new Config([]));
        $registry = new McpRegistry();
        $registry->register(ApprovalToolController::class);
        $app->instance(McpServer::class, new McpServer(
            new ServerInfo('Kinetis', '1.0.0'),
            new KinetisMcpApplication($registry, new McpDispatcher($app), stateSigner: new RequestStateSigner(str_repeat('k', 32))),
        ));
        $app->boot();
        $request = $this->modernRequest('tools/call', ['name' => 'delete_order', 'arguments' => ['orderId' => 7]]);
        $body = (string) $request->getBody();
        $request = $request->withBody(\Nyholm\Psr7\Stream::create(str_replace(
            '"io.modelcontextprotocol\/clientCapabilities":{}',
            '"io.modelcontextprotocol\/clientCapabilities":{"elicitation":{}}',
            $body,
        )));

        $response = $this->kernelFor($app)->handle($request);

        self::assertSame(200, $response->getStatusCode());
        $result = json_decode((string) $response->getBody(), true)['result'];
        self::assertSame('input_required', $result['resultType']);
        self::assertArrayHasKey('confirm', $result['inputRequests']);
        self::assertIsString($result['requestState']);
    }

    public function test_a_modern_notification_is_accepted_without_headers(): void
    {
        $request = new ServerRequest('POST', '/mcp', body: json_encode([
            'jsonrpc' => '2.0',
            'method' => 'notifications/cancelled',
            'params' => ['requestId' => 1, '_meta' => self::modernMeta()],
        ]));

        $response = $this->emptyMcpKernel()->handle($request);

        self::assertSame(202, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
    }

    public function test_a_modern_listen_streams_its_acknowledgement_then_its_completion(): void
    {
        $response = $this->emptyMcpKernel()->handle(
            $this->modernRequest('subscriptions/listen', ['notifications' => ['toolsListChanged' => true]], id: 'listen-1'),
        );

        self::assertInstanceOf(StreamedResponse::class, $response);
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));
        $events = $this->emit($response);
        self::assertCount(2, $events);

        $ack = self::frame($events[0]);
        self::assertSame('notifications/subscriptions/acknowledged', $ack['method']);
        self::assertSame('listen-1', $ack['params']['_meta']['io.modelcontextprotocol/subscriptionId']);
        self::assertStringContainsString('"notifications":{}', $events[0]);

        $completion = self::frame($events[1]);
        self::assertSame('listen-1', $completion['id']);
        self::assertSame('complete', $completion['result']['resultType']);
        self::assertSame('listen-1', $completion['result']['_meta']['io.modelcontextprotocol/subscriptionId']);
    }

    /**
     * A refusal with a status of its own is settled before a stream could
     * commit the response to 200.
     */
    public function test_a_modern_streamed_request_with_an_unsupported_version_is_a_400_not_a_stream(): void
    {
        $response = $this->emptyMcpKernel()->handle(
            $this->modernRequest('subscriptions/listen', ['notifications' => new stdClass()], version: '2099-01-01'),
        );

        self::assertNotInstanceOf(StreamedResponse::class, $response);
        self::assertSame(400, $response->getStatusCode());
        self::assertSame(-32022, json_decode((string) $response->getBody(), true)['error']['code']);
    }

    /**
     * The client leaves at the first progress frame, as AMPHP and
     * FrankenPHP observe it: the write fails. The tool's next report
     * throws instead of emitting, and no final response is written.
     */
    public function test_a_modern_call_is_cancelled_once_its_stream_fails_to_write(): void
    {
        StreamingProgressRecorder::reset();
        $connection = new class implements ClientConnectionInterface {
            #[\Override]
            public function isGone(): bool
            {
                return StreamingProgressRecorder::$writes >= 1;
            }
        };
        $frames = [];

        try {
            $this->emitCounting($this->modernStreamedCall($connection), $connection, $frames);
            self::fail('The departure was expected to propagate.');
        } catch (ClientGoneException) {
            // expected
        }

        self::assertCount(1, $frames);
        self::assertSame('notifications/progress', self::frame($frames[0])['method']);
        self::assertSame(['before 1: running', 'before 2: cancelled', 'report 2 threw'], StreamingProgressRecorder::$steps);
        self::assertSame([], EventLoop::getIdentifiers(), 'no fiber or watcher outlives the request');
    }

    /**
     * The runtime reports the client gone before anything was written,
     * as the Kinetis HTTP server observes it: the tool sees the
     * cancellation before its first report, and nothing is written.
     */
    public function test_a_modern_call_is_cancelled_as_soon_as_the_runtime_reports_the_client_gone(): void
    {
        StreamingProgressRecorder::reset();
        $connection = new class implements ClientConnectionInterface {
            #[\Override]
            public function isGone(): bool
            {
                return true;
            }
        };
        $frames = [];

        $this->emitCounting($this->modernStreamedCall($connection), null, $frames);

        self::assertSame([], $frames);
        self::assertSame(['before 1: cancelled', 'report 1 threw'], StreamingProgressRecorder::$steps);
    }

    /**
     * The same departure on a legacy stream is not a cancellation: the
     * tool runs to its end with its later messages discarded.
     */
    public function test_a_legacy_call_is_not_cancelled_by_a_departure(): void
    {
        StreamingProgressRecorder::reset();
        $connection = new class implements ClientConnectionInterface {
            #[\Override]
            public function isGone(): bool
            {
                return StreamingProgressRecorder::$writes >= 1;
            }
        };

        try {
            $this->emitCounting(
                $this->streamedCall(CancellableProgressController::class, 'report_until_cancelled', [], $connection),
                $connection,
            );
            self::fail('The departure was expected to propagate.');
        } catch (ClientGoneException) {
            // expected
        }

        self::assertSame(
            ['before 1: running', 'before 2: running', 'before 3: running', 'returned'],
            StreamingProgressRecorder::$steps,
        );
    }

    public function test_malformed_json_is_a_parse_error_with_a_400(): void
    {
        $kernel = $this->emptyMcpKernel();

        $request = new ServerRequest('POST', '/mcp', body: '{"jsonrpc":')
            ->withHeader('MCP-Protocol-Version', self::PROTOCOL_VERSION);

        $response = $kernel->handle($request);

        self::assertSame(400, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertSame(-32700, $body['error']['code']);
        self::assertNull($body['id']);
    }

    /**
     * Batching is not part of this revision; a top-level JSON array must
     * be rejected the same way as any other malformed envelope, never
     * turned into the 202/no-body response a genuine notification gets.
     */
    public function test_a_top_level_json_array_body_is_rejected_with_400_not_202(): void
    {
        $kernel = $this->emptyMcpKernel();

        $batch = json_encode([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'resources/list'],
        ]);

        $request = new ServerRequest('POST', '/mcp', body: $batch)
            ->withHeader('MCP-Protocol-Version', self::PROTOCOL_VERSION);

        $response = $kernel->handle($request);

        self::assertSame(400, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertSame(-32600, $body['error']['code']);
        self::assertNull($body['id']);
    }

    /**
     * A structurally invalid body is rejected before the header check ever
     * runs, even when the header would also fail; reporting the header
     * would wrongly imply the body was an otherwise well-formed request.
     */
    public function test_structural_validation_runs_before_the_protocol_version_check(): void
    {
        $kernel = $this->emptyMcpKernel();

        // No "jsonrpc" member at all: structurally invalid.
        $request = new ServerRequest('POST', '/mcp', body: json_encode(['id' => 1, 'method' => 'tools/list']))
            ->withHeader('MCP-Protocol-Version', 'not-even-close');

        $response = $kernel->handle($request);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(-32600, json_decode((string) $response->getBody(), true)['error']['code']);
    }

    // --- The empty-list-versus-empty-object distinction, through real
    // HTTP bytes. ---

    public function test_an_empty_json_array_params_is_rejected_over_http(): void
    {
        $kernel = $this->emptyMcpKernel();

        $request = new ServerRequest(
            'POST',
            '/mcp',
            headers: ['MCP-Protocol-Version' => self::PROTOCOL_VERSION],
            body: '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":[]}',
        );

        $response = $kernel->handle($request);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(-32602, json_decode((string) $response->getBody(), true)['error']['code']);
    }

    public function test_an_empty_json_object_params_is_accepted_over_http(): void
    {
        $kernel = $this->emptyMcpKernel();

        $request = new ServerRequest(
            'POST',
            '/mcp',
            headers: ['MCP-Protocol-Version' => self::PROTOCOL_VERSION],
            body: '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}',
        );

        self::assertSame(200, $kernel->handle($request)->getStatusCode());
    }

    /**
     * A nested object argument keeps its JSON provenance all the way to
     * hydration: `{}` reaching a tool as an empty object, never as the
     * empty list the same PHP value would otherwise be indistinguishable
     * from.
     */
    public function test_a_nested_empty_object_argument_survives_the_http_boundary(): void
    {
        $kernel = $this->mcpEnabledKernel();

        $request = new ServerRequest(
            'POST',
            '/mcp',
            headers: ['MCP-Protocol-Version' => self::PROTOCOL_VERSION],
            body: '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"create_user","arguments":'
                . '{"data":{"name":"Alon","email":"alon@example.com"}}}}',
        );

        $response = $kernel->handle($request);

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertFalse($body['result']['isError']);
    }

    /**
     * A progressToken present but of the wrong type must never open an SSE
     * stream; the server rejects it once dispatched, and by then a
     * streamed response would already be committed to text/event-stream.
     */
    public function test_a_malformed_progress_token_gets_an_ordinary_json_error_not_a_stream(): void
    {
        $kernel = $this->progressMcpKernel();

        $response = $kernel->handle($this->mcpRequest([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'count_to_three', '_meta' => ['progressToken' => ['not', 'valid']]],
        ]));

        self::assertNotInstanceOf(StreamedResponse::class, $response);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(-32602, json_decode((string) $response->getBody(), true)['error']['code']);
    }

    /**
     * A tools/call *notification* (no `id` at all) never opens a stream
     * and never runs the tool: there is no response to carry a result or
     * an error to, and every notification this revision defines asks this
     * server for nothing.
     */
    public function test_a_tools_call_notification_neither_streams_nor_runs_the_tool(): void
    {
        NotificationExecutionRecorder::$calls = 0;
        $kernel = $this->kernelWith(ProgressNotificationToolController::class);

        $response = $kernel->handle($this->mcpRequest([
            'jsonrpc' => '2.0',
            'method' => 'tools/call',
            'params' => ['name' => 'count_to_three_and_record', '_meta' => ['progressToken' => 'tok']],
        ]));

        self::assertNotInstanceOf(StreamedResponse::class, $response);
        self::assertSame(202, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        self::assertSame(0, NotificationExecutionRecorder::$calls);
    }

    public function test_a_tools_call_with_a_progress_token_returns_a_streamed_sse_response(): void
    {
        $kernel = $this->progressMcpKernel();

        $response = $kernel->handle($this->mcpRequest([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'count_to_three', '_meta' => ['progressToken' => 'tok']],
        ]));

        self::assertInstanceOf(StreamedResponse::class, $response);
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));

        $events = $this->emit($response);
        self::assertCount(4, $events);

        $first = json_decode(substr($events[0], strlen('data: ')), true);
        self::assertSame('notifications/progress', $first['method']);
        self::assertSame(1, $first['params']['progress']);
        self::assertSame('tok', $first['params']['progressToken']);

        $last = json_decode(substr($events[3], strlen('data: ')), true);
        self::assertSame(1, $last['id']);
        self::assertFalse($last['result']['isError']);
    }

    /**
     * Each progress notification is written before report() returns, so
     * the client sees it while the tool is still running, including a
     * tool that never waits on the event loop.
     */
    public function test_each_progress_notification_is_written_before_the_tool_continues(): void
    {
        StreamingProgressRecorder::reset();

        $frames = $this->emitCounting($this->streamingProgressCall(wait: 0.0));

        self::assertCount(4, $frames);
        self::assertSame([
            'reported 1 after 1 writes',
            'reported 2 after 2 writes',
            'reported 3 after 3 writes',
            'returned',
            'disposed',
        ], StreamingProgressRecorder::$steps);
        self::assertSame('notifications/progress', self::frame($frames[2])['method']);
        self::assertSame(['done' => true], json_decode(self::frame($frames[3])['result']['content'][0]['text'], true));
    }

    /**
     * Request-scoped services such as an entity manager or a transaction
     * refuse calls from a Fiber other than the one that created them, so
     * a streamed call runs in the Fiber that dispatched the request and
     * emits its body, as a buffered call does.
     */
    public function test_a_streamed_tool_runs_in_the_fiber_that_dispatched_the_request(): void
    {
        StreamingProgressRecorder::reset();
        $frames = [];

        $request = new \Fiber(function () use (&$frames): void {
            $frames = $this->emitCounting($this->streamingProgressCall(wait: 0.01));
        });
        $request->start();
        EventLoop::run();

        self::assertTrue($request->isTerminated());
        self::assertCount(4, $frames);
        self::assertSame($request, StreamingProgressRecorder::$toolFiber);
    }

    public function test_a_tool_waiting_on_the_event_loop_streams_its_progress_in_order(): void
    {
        StreamingProgressRecorder::reset();

        $frames = $this->emitCounting($this->streamingProgressCall(wait: 0.02));

        self::assertSame([1, 2, 3], array_map(
            static fn (string $frame): int => self::frame($frame)['params']['progress'],
            array_slice($frames, 0, 3),
        ));
        self::assertSame(1, self::frame($frames[3])['id']);
        self::assertSame('disposed', end(StreamingProgressRecorder::$steps));
    }

    /**
     * The client leaves at the first notification: nothing more is
     * written, the tool still runs to its end with its later
     * notifications discarded, only then is the request scope it
     * resolves from disposed, and the departure is what the emitter ends
     * with.
     */
    public function test_a_client_that_leaves_ends_the_stream_after_the_call_returns_and_before_its_scope_is_disposed(): void
    {
        StreamingProgressRecorder::reset();
        $connection = new class implements ClientConnectionInterface {
            #[\Override]
            public function isGone(): bool
            {
                return StreamingProgressRecorder::$writes >= 1;
            }
        };

        $frames = [];

        try {
            $this->emitCounting($this->streamingProgressCall(wait: 0.02, connection: $connection), $connection, $frames);
            self::fail('The departure was expected to propagate.');
        } catch (ClientGoneException) {
            // expected
        }

        self::assertCount(1, $frames);
        self::assertSame('notifications/progress', self::frame($frames[0])['method']);
        self::assertSame([
            'reported 1 after 1 writes',
            'reported 2 after 1 writes',
            'reported 3 after 1 writes',
            'returned',
            'disposed',
        ], StreamingProgressRecorder::$steps);
        self::assertSame([], EventLoop::getIdentifiers(), 'no fiber or watcher outlives the request');
    }

    /**
     * A tool that fans out reports from several Fibers at once. Every
     * report is written in the order it was made, each report() returns
     * once its own frame has been written, and the tool completes with its
     * normal result.
     */
    public function test_progress_reported_from_concurrent_fibers_is_written_in_order_and_resumes_every_reporter(): void
    {
        StreamingProgressRecorder::reset();

        $frames = $this->emitCounting($this->streamedCall(ConcurrentProgressController::class, 'report_concurrently', []));

        self::assertCount(5, $frames);
        $reports = array_values(array_filter(
            StreamingProgressRecorder::$steps,
            static fn (string $step): bool => str_contains($step, ' reports '),
        ));
        self::assertCount(4, $reports);
        // Each report takes the next number, so report order is 1, 2, 3, 4.
        self::assertSame([1, 2, 3, 4], array_map(
            static fn (string $frame): int => self::frame($frame)['params']['progress'],
            array_slice($frames, 0, 4),
        ));

        foreach ($reports as $report) {
            [$name, , $step] = explode(' ', $report);
            $resumed = array_values(preg_grep("/^{$name} resumed after {$step} at \\d+ writes$/", StreamingProgressRecorder::$steps));
            self::assertCount(1, $resumed, "{$name} returned from reporting {$step}");
            self::assertGreaterThanOrEqual((int) $step, (int) explode(' ', $resumed[0])[5], "{$name} returned before frame {$step} was written");
        }

        $last = self::frame($frames[4]);
        self::assertSame(1, $last['id']);
        self::assertFalse($last['result']['isError']);
        self::assertSame(['done' => ['a', 'b']], json_decode($last['result']['content'][0]['text'], true));
        self::assertSame([], EventLoop::getIdentifiers(), 'no fiber or watcher outlives the request');
    }

    public function test_a_tools_call_without_a_progress_token_stays_a_buffered_json_response(): void
    {
        $kernel = $this->progressMcpKernel();

        $response = $kernel->handle($this->mcpRequest([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'count_to_three'],
        ]));

        self::assertNotInstanceOf(StreamedResponse::class, $response);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
    }

    /**
     * The identity an `mcp`-group middleware published has to reach the
     * tool on the streamed path too, or authentication would silently stop
     * working the moment a client asks for progress.
     */
    public function test_a_streamed_call_still_sees_the_identity_the_middleware_published(): void
    {
        $kernel = $this->kernelWith(IdentityReportingController::class, ['mcp' => [PublishesUserMiddleware::class]]);

        $response = $kernel->handle($this->mcpRequest([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'whoami_streaming', '_meta' => ['progressToken' => 'tok']],
        ]));
        self::assertInstanceOf(StreamedResponse::class, $response);

        self::assertSame(['caller' => 'agent-7'], $this->toolResult($response));
    }

    /**
     * Identity is only the most visible case. A streamed call dispatches on
     * the request's own scope, so anything an `mcp`-group middleware
     * registered on it is there for the tool to inject, and a streamed call
     * reports exactly what an ordinary one does. A scope of the stream's
     * own would autowire a fresh RequestNote carrying its default text.
     */
    public function test_a_streamed_call_sees_any_object_the_middleware_published_on_the_request_scope(): void
    {
        $kernel = $this->kernelWith(
            RequestNoteReportingController::class,
            ['mcp' => [PublishesRequestNoteMiddleware::class]],
        );

        $ordinary = $this->toolResult($kernel->handle($this->mcpRequest([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'read_request_note'],
        ])));

        $streamed = $this->toolResult($kernel->handle($this->mcpRequest([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => ['name' => 'read_request_note', '_meta' => ['progressToken' => 'tok']],
        ])));

        self::assertSame(['note' => 'published by middleware'], $ordinary);
        self::assertSame($ordinary, $streamed, 'a streamed call resolves from the request scope its middleware wrote to');
    }

    /**
     * The tool call itself succeeds and returns a real result, but
     * disposing the request scope behind the stream then fails. That
     * failure must never suppress the already-written final SSE event, and
     * a later dispose callback must still run despite an earlier one
     * throwing.
     */
    public function test_a_streamed_calls_disposal_failure_does_not_suppress_the_final_event(): void
    {
        DisposalRecorder::$secondRan = false;
        DisposalRecorder::$scope = null;

        $kernel = $this->kernelWith(DisposalFailingToolController::class);

        $response = $kernel->handle($this->disposalFailingCall());
        self::assertInstanceOf(StreamedResponse::class, $response);

        $events = $this->emit($response);

        self::assertCount(1, $events, 'exactly one SSE event; the disposal failure must never appear as a second one');
        $final = json_decode(substr($events[0], strlen('data: ')), true);
        self::assertSame(1, $final['id']);
        self::assertArrayNotHasKey('error', $final, 'the tool call itself succeeded');

        self::assertTrue(DisposalRecorder::$secondRan, 'a later dispose callback still ran despite an earlier one throwing');
        self::assertNotNull(DisposalRecorder::$scope);
        self::assertTrue(DisposalRecorder::$scope->isDisposed());
    }

    public function test_a_streamed_calls_disposal_failure_is_logged_through_the_app_scope_logger(): void
    {
        $logger = new InMemoryLogger();

        $app = $this->appWith(DisposalFailingToolController::class);
        $app->instance(LoggerInterface::class, $logger);
        $app->boot();

        $response = $this->kernelFor($app)->handle($this->disposalFailingCall());
        self::assertInstanceOf(StreamedResponse::class, $response);

        $this->emit($response);

        self::assertCount(1, $logger->records);
        self::assertSame('error', $logger->records[0]['level']);
        self::assertSame('dispose callback failed', $logger->records[0]['context']['message']);
    }

    /**
     * SafeLogger::log($app->get(LoggerInterface::class), ...) is not
     * actually safe on its own: PHP evaluates that get() call before log()
     * is ever entered, so a throwing LoggerInterface binding escapes
     * uncaught right where the stream lease's own resolution happens,
     * suppressing the already-written final event and aborting the stream.
     * This proves it does not.
     *
     * $succeeds: 1 is the number of LoggerInterface resolutions this real
     * request path makes before the lease's own:
     * ExceptionHandlerMiddleware's construction. If this test starts
     * failing because it never reaches the streamed event at all, that
     * count is the first thing to re-check.
     */
    public function test_a_streamed_calls_final_event_survives_even_when_the_logger_itself_cannot_be_resolved(): void
    {
        $app = $this->appWith(DisposalFailingToolController::class);
        $loggerFactory = new ThrowsAfterFirstResolutionLogger(succeeds: 1);
        $app->bind(LoggerInterface::class, $loggerFactory(...), shared: false);
        $app->boot();

        $response = $this->kernelFor($app)->handle($this->disposalFailingCall());
        self::assertInstanceOf(StreamedResponse::class, $response);

        $events = $this->emit($response);

        self::assertCount(1, $events, 'the final event survives even though the logger itself could not be resolved to report the disposal failure');
        $final = json_decode(substr($events[0], strlen('data: ')), true);
        self::assertSame(1, $final['id']);
        self::assertArrayNotHasKey('error', $final);
    }

    /**
     * A writer whose write fails. Proves the output failure propagates as
     * the primary failure, the request scope behind the stream is still
     * fully disposed (every dispose callback attempted, including a
     * simultaneous disposal failure, contained and logged separately, not
     * instead), and the one failed write attempt is never retried.
     */
    public function test_an_output_failure_still_disposes_the_scope_and_runs_every_callback(): void
    {
        DisposalRecorder::$secondRan = false;
        DisposalRecorder::$scope = null;

        $logger = new InMemoryLogger();

        $app = $this->appWith(DisposalFailingToolController::class);
        $app->instance(LoggerInterface::class, $logger);
        $app->boot();

        $response = $this->kernelFor($app)->handle($this->disposalFailingCall());
        self::assertInstanceOf(StreamedResponse::class, $response);

        $outputFailure = new RuntimeException('the write failed');
        $attempts = [];
        $threw = null;

        try {
            ($response->getEmitter())(new class ($attempts, $outputFailure) implements ResponseWriter {
                /** @param list<string> $attempts */
                public function __construct(private array &$attempts, private readonly RuntimeException $failure) {}

                #[\Override]
                public function write(string $bytes): void
                {
                    $this->attempts[] = $bytes;

                    throw $this->failure;
                }
            });
        } catch (Throwable $e) {
            $threw = $e;
        }

        self::assertSame($outputFailure, $threw, 'the output failure must propagate as the primary failure, unreplaced');
        self::assertCount(1, $attempts, 'the one failed write attempt is never retried or duplicated');

        self::assertTrue(DisposalRecorder::$secondRan, 'every dispose callback still ran despite the output failure');
        self::assertNotNull(DisposalRecorder::$scope);
        self::assertTrue(DisposalRecorder::$scope->isDisposed());

        self::assertCount(1, $logger->records, 'the disposal failure is still logged, separately from the output failure that propagated');
        self::assertSame('dispose callback failed', $logger->records[0]['context']['message']);
    }

    // --- Fixtures. ---

    /**
     * A Kernel with the /mcp route registered the way discovery would
     * register it in a real application: McpController as an ordinary
     * controller, the `mcp` middleware group carrying the origin check,
     * and the shared server bound on AppScope the way this package's
     * bootstrap binds it.
     *
     * @param list<class-string> $extraGroupMiddleware appended to the mcp group after the origin check
     * @param array<string, string> $config
     */
    private function mcpEnabledKernel(array $extraGroupMiddleware = [], array $config = []): Kernel
    {
        $app = $this->appWith(AccountController::class, $config);
        $app->boot();

        $router = new Router();
        $router->register(UserController::class);
        $router->register(McpController::class);

        return new Kernel(
            $app,
            $router,
            middlewareGroups: ['mcp' => [McpOriginMiddleware::class, ...$extraGroupMiddleware]],
        );
    }

    /**
     * A modern POST /mcp request: `_meta` declares $version, and the
     * headers mirror it, the method and, for `tools/call` and
     * `resources/read`, the name or URI. A null in $headers removes that
     * header; any other value replaces it.
     *
     * @param array<string, mixed> $params
     * @param array<string, string|null> $headers
     */
    private function modernRequest(
        string $method,
        array $params = [],
        string|int $id = 1,
        string $version = '2026-07-28',
        array $headers = [],
    ): ServerRequest {
        $request = new ServerRequest('POST', '/mcp', body: json_encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => [...$params, '_meta' => self::modernMeta($version, $params['_meta'] ?? [])],
        ]));
        $mirrored = match ($method) {
            'tools/call' => ['Mcp-Name' => $params['name']],
            'resources/read' => ['Mcp-Name' => $params['uri']],
            default => [],
        };

        foreach ([...['MCP-Protocol-Version' => $version, 'Mcp-Method' => $method], ...$mirrored, ...$headers] as $name => $value) {
            $request = $value === null ? $request->withoutHeader($name) : $request->withHeader($name, $value);
        }

        return $request;
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function modernMeta(string $version = '2026-07-28', array $extra = []): array
    {
        return [
            ...$extra,
            ProtocolContext::PROTOCOL_VERSION_KEY => $version,
            ProtocolContext::CLIENT_CAPABILITIES_KEY => new stdClass(),
        ];
    }

    private function modernStreamedCall(ClientConnectionInterface $connection): StreamedResponse
    {
        $app = $this->appWith(CancellableProgressController::class);
        $app->boot();

        $response = $this->kernelFor($app)->handle(
            $this->modernRequest('tools/call', ['name' => 'report_until_cancelled', '_meta' => ['progressToken' => 'tok']]),
            $connection,
        );
        self::assertInstanceOf(StreamedResponse::class, $response);

        return $response;
    }

    private function mcpToolsListRequest(): ServerRequest
    {
        return $this->mcpRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
    }

    /**
     * The same shape as mcpEnabledKernel(), registering
     * ThrowingResourceController against a server whose adapter logs
     * through the given logger.
     */
    private function mcpEnabledKernelWithThrowingResource(ThrowingLogger $logger): Kernel
    {
        $app = new AppScope();
        $app->instance(Config::class, new Config([]));
        $registry = new McpRegistry();
        $registry->register(ThrowingResourceController::class);
        $app->instance(McpServer::class, new McpServer(
            new ServerInfo('Kinetis', '1.0.0'),
            new KinetisMcpApplication($registry, new McpDispatcher($app), $logger),
        ));
        $app->boot();

        return $this->kernelFor($app);
    }

    /** The endpoint with an empty registry, for protocol tests needing no tools. */
    private function emptyMcpKernel(): Kernel
    {
        $app = new AppScope();
        $app->instance(Config::class, new Config([]));
        $app->instance(McpServer::class, new McpServer(
            new ServerInfo('Kinetis', '1.0.0'),
            new KinetisMcpApplication(new McpRegistry(), new McpDispatcher($app)),
        ));
        $app->boot();

        return $this->kernelFor($app);
    }

    private function progressMcpKernel(): Kernel
    {
        return $this->kernelWith(ProgressReportingController::class);
    }

    /**
     * @param class-string $controller
     * @param array<string, list<class-string>>|null $middlewareGroups
     */
    private function kernelWith(string $controller, ?array $middlewareGroups = null): Kernel
    {
        $app = $this->appWith($controller);
        $app->boot();

        return $this->kernelFor($app, $middlewareGroups);
    }

    /**
     * @param class-string $controller
     * @param array<string, string> $config
     */
    private function appWith(string $controller, array $config = []): AppScope
    {
        $app = new AppScope();
        $app->instance(Config::class, new Config($config));
        $registry = new McpRegistry();
        $registry->register($controller);
        $app->instance(McpServer::class, new McpServer(
            new ServerInfo('Kinetis', '1.0.0'),
            new KinetisMcpApplication($registry, new McpDispatcher($app)),
        ));

        return $app;
    }

    /**
     * @param array<string, list<class-string>>|null $middlewareGroups
     */
    private function kernelFor(AppScope $app, ?array $middlewareGroups = null): Kernel
    {
        $router = new Router();
        $router->register(McpController::class);

        return new Kernel($app, $router, middlewareGroups: $middlewareGroups ?? ['mcp' => [McpOriginMiddleware::class]]);
    }

    private function streamingProgressCall(float $wait, ?ClientConnectionInterface $connection = null): StreamedResponse
    {
        return $this->streamedCall(StreamingProgressController::class, 'report_and_record', ['wait' => $wait], $connection);
    }

    /**
     * @param class-string $controller
     * @param array<string, mixed> $arguments
     */
    private function streamedCall(string $controller, string $tool, array $arguments, ?ClientConnectionInterface $connection = null): StreamedResponse
    {
        $app = $this->appWith($controller);
        $app->boot();
        $router = new Router();
        $router->register(McpController::class);
        $kernel = new Kernel($app, $router, middlewareGroups: ['mcp' => [McpOriginMiddleware::class]]);

        $response = $kernel->handle($this->mcpRequest([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $tool, ...($arguments === [] ? [] : ['arguments' => $arguments]), '_meta' => ['progressToken' => 'tok']],
        ]), $connection ?? new UnobservableClientConnection());
        self::assertInstanceOf(StreamedResponse::class, $response);

        return $response;
    }

    /**
     * Emits to a writer that records each write as one frame and counts
     * it in StreamingProgressRecorder, where the tool and the client
     * connection read it. Like a SAPI's, the write after which $client
     * reports the client gone throws ClientGoneException.
     *
     * @param list<string> $frames
     * @return list<string>
     */
    private function emitCounting(StreamedResponse $response, ?ClientConnectionInterface $client = null, array &$frames = []): array
    {
        $frames = [];

        ($response->getEmitter())(new class ($frames, $client) implements ResponseWriter {
            /** @param list<string> $frames */
            public function __construct(private array &$frames, private readonly ?ClientConnectionInterface $client) {}

            #[\Override]
            public function write(string $bytes): void
            {
                $this->frames[] = $bytes;
                StreamingProgressRecorder::$writes++;

                if ($this->client?->isGone() === true) {
                    throw new ClientGoneException();
                }
            }
        });

        return $frames;
    }

    /**
     * @return array<string, mixed>
     */
    private static function frame(string $frame): array
    {
        self::assertStringStartsWith('data: ', $frame);
        self::assertStringEndsWith("\n\n", $frame);

        return json_decode(substr($frame, strlen('data: ')), true, flags: JSON_THROW_ON_ERROR);
    }

    private function disposalFailingCall(): ServerRequest
    {
        return $this->mcpRequest([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'disposal_failing_tool', '_meta' => ['progressToken' => 'tok']],
        ]);
    }

    /**
     * The frames the emitter writes, one per write.
     *
     * @return list<string>
     */
    private function emit(StreamedResponse $response): array
    {
        return $this->emitCounting($response);
    }

    /**
     * @return array<string, mixed>
     */
    private function toolResult(ResponseInterface $response): array
    {
        if ($response instanceof StreamedResponse) {
            $events = $this->emit($response);
            $final = json_decode(substr((string) end($events), strlen('data: ')), true);
        } else {
            self::assertSame(200, $response->getStatusCode());
            $final = json_decode((string) $response->getBody(), true);
        }

        return json_decode($final['result']['content'][0]['text'], true);
    }
}
