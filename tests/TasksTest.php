<?php

declare(strict_types=1);

namespace Kinetis\Mcp\Tests;

use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Container\RequestScope;
use Kinetis\Http\CurrentUserInterface;
use Kinetis\Http\Kernel;
use Kinetis\Http\Routing\Router;
use Kinetis\Mcp\Elicitation;
use Kinetis\Mcp\Http\McpController;
use Kinetis\Mcp\KinetisMcpApplication;
use Kinetis\Mcp\McpDispatcher;
use Kinetis\Mcp\McpRegistry;
use Kinetis\Mcp\RequestStateSigner;
use Kinetis\Mcp\TaskSupport;
use Kinetis\Mcp\Tests\Fixtures\InMemoryTaskRunner;
use Kinetis\Mcp\Tests\Fixtures\TaskToolController;
use Kinetis\McpProtocol\Exception\JsonRpcException;
use Kinetis\McpProtocol\JsonObject;
use Kinetis\McpProtocol\McpServer;
use Kinetis\McpProtocol\ProtocolContext;
use Kinetis\McpProtocol\ServerInfo;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use stdClass;

/**
 * `#[McpTool(task: …)]` through the Kinetis adapter: when a call becomes
 * a task, when it runs inline and when it is refused, the argument check
 * that comes first, the caller a task belongs to, and the HTTP headers of
 * `tasks/*`.
 */
final class TasksTest extends TestCase
{
    private const array TASKS = ['extensions' => ['io.modelcontextprotocol/tasks' => []]];

    private AppScope $app;

    private InMemoryTaskRunner $runner;

    protected function setUp(): void
    {
        TaskToolController::$runs = 0;
        $this->runner = new InMemoryTaskRunner();
    }

    public function test_a_task_tool_called_with_the_extension_answers_a_task_and_runs_nothing_inline(): void
    {
        $result = $this->call($this->server(), 'tools/call', ['name' => 'build_report', 'arguments' => ['rows' => 3]], self::TASKS)['result'];

        self::assertSame('task', $result['resultType']);
        self::assertSame('task-1', $result['taskId']);
        self::assertSame('working', $result['status']);
        self::assertSame(0, TaskToolController::$runs);
        self::assertSame('build_report', $this->runner->started['task-1']['tool']);
        self::assertSame('{"rows":3}', json_encode($this->runner->started['task-1']['arguments'], JSON_THROW_ON_ERROR));
        self::assertFalse($this->runner->started['task-1']['canElicit']);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, bool}>
     */
    public static function inlineCalls(): iterable
    {
        yield 'a client without the extension' => ['build_report', [], true];
        yield 'a tool without the flag' => ['quick_check', self::TASKS, true];
        yield 'no runner bound' => ['build_report', self::TASKS, false];
    }

    /**
     * @param array<string, mixed> $capabilities
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('inlineCalls')]
    public function test_a_call_that_cannot_be_a_task_runs_inline(string $tool, array $capabilities, bool $runner): void
    {
        $arguments = $tool === 'build_report' ? ['rows' => 3] : [];
        $result = $this->call($this->server($runner), 'tools/call', ['name' => $tool, 'arguments' => $arguments], $capabilities)['result'];

        self::assertSame('complete', $result['resultType']);
        self::assertFalse($result['isError']);
        self::assertSame(1, TaskToolController::$runs);
        self::assertSame([], $this->runner->started);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool, bool}>
     */
    public static function callsThatCannotBeATask(): iterable
    {
        yield 'a client without the extension' => [[], true, false];
        yield 'a 2025-06-18 client' => [self::TASKS, true, true];
        yield 'no runner bound' => [self::TASKS, false, false];
    }

    /**
     * @param array<string, mixed> $capabilities
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('callsThatCannotBeATask')]
    public function test_a_tool_that_runs_only_as_a_task_refuses_a_call_that_cannot_be_one(array $capabilities, bool $runner, bool $legacy): void
    {
        $response = $this->call($this->server($runner), 'tools/call', ['name' => 'nightly_export', 'arguments' => []], $capabilities, legacy: $legacy);

        self::assertSame(-32021, $response['error']['code']);
        self::assertSame(['requiredCapabilities' => ['extensions' => ['io.modelcontextprotocol/tasks' => []]]], $response['error']['data']);
        self::assertSame(0, TaskToolController::$runs);
        self::assertSame([], $this->runner->started);
    }

    public function test_a_tool_that_runs_only_as_a_task_is_started_as_one(): void
    {
        $result = $this->call($this->server(), 'tools/call', ['name' => 'nightly_export', 'arguments' => []], self::TASKS)['result'];

        self::assertSame('task', $result['resultType']);
        self::assertSame('nightly_export', $this->runner->started['task-1']['tool']);
        self::assertSame(0, TaskToolController::$runs);
    }

    public function test_arguments_are_checked_before_a_task_is_started(): void
    {
        $result = $this->call($this->server(), 'tools/call', ['name' => 'build_report', 'arguments' => ['rows' => 0]], self::TASKS)['result'];

        self::assertSame('complete', $result['resultType']);
        self::assertTrue($result['isError']);
        self::assertStringContainsString('greater_than', $result['content'][0]['text']);
        self::assertSame([], $this->runner->started);
        self::assertSame(0, TaskToolController::$runs);
    }

    public function test_a_task_started_by_a_client_that_can_answer_forms_may_ask(): void
    {
        $this->call($this->server(), 'tools/call', ['name' => 'build_report', 'arguments' => ['rows' => 3]], [...self::TASKS, 'elicitation' => []]);

        self::assertTrue($this->runner->started['task-1']['canElicit']);
    }

    public function test_discovery_advertises_the_extension_only_with_a_runner(): void
    {
        $with = $this->call($this->server(), 'server/discover', [])['result']['capabilities'];
        $without = $this->call($this->server(false), 'server/discover', [])['result']['capabilities'];

        self::assertSame(['io.modelcontextprotocol/tasks' => []], $with['extensions']);
        self::assertArrayNotHasKey('extensions', $without);
    }

    public function test_task_methods_require_the_extension(): void
    {
        $server = $this->server();

        foreach (['tasks/get', 'tasks/update', 'tasks/cancel'] as $method) {
            $response = $this->call($server, $method, ['taskId' => 'task-1', 'inputResponses' => new JsonObject()]);

            self::assertSame(-32021, $response['error']['code'], $method);
        }
    }

    public function test_a_task_answers_only_the_caller_that_started_it(): void
    {
        $server = $this->server();
        $this->call($server, 'tools/call', ['name' => 'build_report', 'arguments' => ['rows' => 3]], self::TASKS, $this->scopeFor(1));

        $own = $this->call($server, 'tasks/get', ['taskId' => 'task-1'], self::TASKS, $this->scopeFor(1));
        $other = $this->call($server, 'tasks/get', ['taskId' => 'task-1'], self::TASKS, $this->scopeFor(2));
        $anonymous = $this->call($server, 'tasks/cancel', ['taskId' => 'task-1'], self::TASKS);
        $unknown = $this->call($server, 'tasks/update', ['taskId' => 'task-9', 'inputResponses' => new JsonObject()], self::TASKS, $this->scopeFor(1));

        self::assertSame('working', $own['result']['status']);

        foreach ([$other, $anonymous, $unknown] as $refused) {
            self::assertSame(-32602, $refused['error']['code']);
            self::assertSame('Failed to retrieve task: Task not found', $refused['error']['message']);
        }

        self::assertSame([], $this->runner->cancelled);
        self::assertSame([], $this->runner->updates);
    }

    public function test_update_and_cancel_reach_the_runner_for_the_owner(): void
    {
        $server = $this->server();
        $this->call($server, 'tools/call', ['name' => 'build_report', 'arguments' => ['rows' => 3]], self::TASKS);

        $update = $this->call($server, 'tasks/update', [
            'taskId' => 'task-1',
            'inputResponses' => new JsonObject(['approve' => new JsonObject(['action' => 'accept'])]),
        ], self::TASKS);
        $cancel = $this->call($server, 'tasks/cancel', ['taskId' => 'task-1'], self::TASKS);

        self::assertSame('complete', $update['result']['resultType']);
        self::assertSame('complete', $cancel['result']['resultType']);
        self::assertSame('{"approve":{"action":"accept"}}', json_encode($this->runner->updates[0][1], JSON_THROW_ON_ERROR));
        self::assertSame(['task-1'], $this->runner->cancelled);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function runnerCalls(): iterable
    {
        yield 'tools/call' => ['tools/call', ['name' => 'build_report', 'arguments' => ['rows' => 3]]];
        yield 'tasks/get' => ['tasks/get', ['taskId' => 'task-1']];
        yield 'tasks/update' => ['tasks/update', ['taskId' => 'task-1', 'inputResponses' => new JsonObject()]];
        yield 'tasks/cancel' => ['tasks/cancel', ['taskId' => 'task-1']];
    }

    /**
     * @param array<string, mixed> $params
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('runnerCalls')]
    public function test_a_runner_failure_is_logged_and_answered_with_a_generic_internal_error(string $method, array $params): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string, array<string, mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };
        $server = $this->server(logger: $logger);
        $this->runner->failure = new RuntimeException('connection to tasks-db refused');

        $response = $this->call($server, $method, $params, self::TASKS);

        self::assertSame(['code' => -32603, 'message' => 'Internal error.'], $response['error']);
        self::assertCount(1, $logger->records);
        [$level, $message, $context] = $logger->records[0];
        self::assertSame('error', $level);
        self::assertSame('MCP task runner failed on {method}: {message}', $message);
        self::assertSame($method, $context['method']);
        self::assertSame($this->runner->failure, $context['exception']);
    }

    /**
     * @param array<string, mixed> $params
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('runnerCalls')]
    public function test_a_json_rpc_error_from_the_runner_passes_through_unlogged(string $method, array $params): void
    {
        $logger = new class extends AbstractLogger {
            public int $records = 0;

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records++;
            }
        };
        $server = $this->server(logger: $logger);
        $this->runner->failure = JsonRpcException::invalidParams('Refused by the runner.');

        $response = $this->call($server, $method, $params, self::TASKS);

        self::assertSame(['code' => -32602, 'message' => 'Refused by the runner.'], $response['error']);
        self::assertSame(0, $logger->records);
    }

    public function test_the_task_mode_survives_the_compiled_registry(): void
    {
        $live = new McpRegistry();
        $live->register(TaskToolController::class);

        $reloaded = McpRegistry::fromArray($live->toArray());

        self::assertSame(TaskSupport::Optional, $reloaded->findTool('build_report')?->task);
        self::assertSame(TaskSupport::Required, $reloaded->findTool('nightly_export')?->task);
        self::assertSame(TaskSupport::Forbidden, $reloaded->findTool('quick_check')?->task);
    }

    public function test_an_elicitation_with_a_way_to_ask_returns_its_answer(): void
    {
        $asked = [];
        $elicitation = new Elicitation([], static function (array $requests) use (&$asked): array {
            foreach ($requests as $key => $request) {
                $asked[] = [$key, $request->message];
            }

            return ['approve' => (object) ['action' => 'accept', 'content' => (object) ['reason' => 'ok']]];
        });

        $answer = $elicitation->elicit('approve', 'Proceed?', ['type' => 'object', 'properties' => ['reason' => ['type' => 'string']]]);

        self::assertSame([['approve', 'Proceed?']], $asked);
        self::assertTrue($answer->accepted());
        self::assertSame(['reason' => 'ok'], $answer->content);
    }

    public function test_over_http_a_task_request_must_name_its_task_in_mcp_name(): void
    {
        $server = $this->server();
        $router = new Router();
        $router->register(McpController::class);
        $kernel = new Kernel($this->app, $router, middlewareGroups: ['mcp' => []]);
        $this->call($server, 'tools/call', ['name' => 'build_report', 'arguments' => ['rows' => 3]], self::TASKS);

        $request = static fn (string $name): ServerRequest => new ServerRequest('POST', '/mcp', [
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'tasks/get',
            'Mcp-Name' => $name,
        ], (string) json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tasks/get',
            'params' => ['taskId' => 'task-1', '_meta' => [
                ProtocolContext::PROTOCOL_VERSION_KEY => '2026-07-28',
                ProtocolContext::CLIENT_CAPABILITIES_KEY => ['extensions' => ['io.modelcontextprotocol/tasks' => new stdClass()]],
            ]],
        ]));

        $mismatch = $kernel->handle($request('task-2'));
        $match = $kernel->handle($request('task-1'));
        $encoded = $kernel->handle($request('=?base64?' . base64_encode('task-1') . '?='));

        self::assertSame(400, $mismatch->getStatusCode());
        self::assertSame(-32020, json_decode((string) $mismatch->getBody(), true)['error']['code']);
        self::assertSame(200, $match->getStatusCode());
        self::assertSame('working', json_decode((string) $match->getBody(), true)['result']['status']);
        self::assertSame(200, $encoded->getStatusCode());
    }

    private function server(bool $runner = true, LoggerInterface $logger = new NullLogger()): McpServer
    {
        $this->app = new AppScope();
        $this->app->instance(Config::class, new Config(['MCP_HTTP_PUBLIC' => 'true']));
        $registry = new McpRegistry();
        $registry->register(TaskToolController::class);
        $server = new McpServer(new ServerInfo('Kinetis', '1.0.0'), new KinetisMcpApplication(
            $registry,
            new McpDispatcher($this->app),
            $logger,
            stateSigner: new RequestStateSigner(null),
            tasks: $runner ? $this->runner : null,
        ));
        $this->app->instance(McpServer::class, $server);
        $this->app->boot();

        return $server;
    }

    private function scopeFor(int $id): RequestScope
    {
        $scope = $this->app->createRequestScope();
        $scope->instance(CurrentUserInterface::class, new readonly class ($id) implements CurrentUserInterface {
            public function __construct(private int $id) {}

            #[\Override]
            public function id(): int
            {
                return $this->id;
            }
        });

        return $scope;
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $capabilities
     * @return array<string, mixed>
     */
    private function call(McpServer $server, string $method, array $params, array $capabilities = [], ?RequestScope $scope = null, bool $legacy = false): array
    {
        $response = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => new JsonObject([
            ...array_map(self::objects(...), $params),
            ...($legacy ? [] : ['_meta' => new JsonObject([
                ProtocolContext::PROTOCOL_VERSION_KEY => '2026-07-28',
                ProtocolContext::CLIENT_CAPABILITIES_KEY => self::objects($capabilities),
            ])]),
        ])], null, $scope ?? $this->app->createRequestScope());
        self::assertNotNull($response);

        return json_decode(json_encode($response, JSON_THROW_ON_ERROR), true);
    }

    private static function objects(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        return $value !== [] && array_is_list($value)
            ? array_map(self::objects(...), $value)
            : new JsonObject(array_map(self::objects(...), $value));
    }
}
