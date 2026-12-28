<?php

declare(strict_types=1);

namespace Kinetis\Mcp\Tests;

use Closure;
use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Container\RequestScope;
use Kinetis\Http\CurrentUserInterface;
use Kinetis\Mcp\KinetisMcpApplication;
use Kinetis\Mcp\McpDispatcher;
use Kinetis\Mcp\McpRegistry;
use Kinetis\Mcp\RequestStateSigner;
use Kinetis\Mcp\Tests\Fixtures\ApprovalToolController;
use Kinetis\Mcp\Tests\Fixtures\InMemoryLogger;
use Kinetis\McpProtocol\JsonObject;
use Kinetis\McpProtocol\McpServer;
use Kinetis\McpProtocol\ProtocolContext;
use Kinetis\McpProtocol\ServerInfo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Elicitation as multi round-trip requests, end to end through the shared
 * server: the input-required answer, the retry that reaches the tool, the
 * signed state that binds a retry to its call, its caller and its expiry,
 * and the failures that refuse to ask.
 */
final class ElicitationTest extends TestCase
{
    private const string KEY = 'a-test-key-of-at-least-32-bytes-long!!';

    private AppScope $app;

    private InMemoryLogger $logger;

    private int $now = 1_800_000_000;

    /** The last response, encoded as a transport would write it. */
    private string $frame = '';

    protected function setUp(): void
    {
        ApprovalToolController::$runs = 0;
        $this->logger = new InMemoryLogger();
    }

    public function test_the_first_call_asks_with_its_request_and_a_signed_state(): void
    {
        $result = $this->call($this->server(), ['orderId' => 7])['result'];

        self::assertSame('input_required', $result['resultType']);
        self::assertSame(
            '{"confirm":{"method":"elicitation/create","params":{"mode":"form","message":"Delete order 7?",'
            . '"requestedSchema":{"type":"object","properties":{"reason":{"type":"string","maxLength":40}}}}}}',
            json_encode($result['inputRequests'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        );
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $result['requestState']);
        self::assertSame(1, ApprovalToolController::$runs);
    }

    public function test_the_injected_elicitation_is_not_a_published_argument(): void
    {
        $response = $this->server()->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        self::assertNotNull($response);

        $tools = array_column($response['result']['tools'], 'inputSchema', 'name');
        self::assertSame(['orderId'], array_keys((array) $tools['delete_order']['properties']));
    }

    public function test_the_retry_runs_the_tool_again_and_hands_it_the_answer(): void
    {
        $server = $this->server();
        $state = $this->state($server, ['orderId' => 7]);

        $response = $this->call($server, ['orderId' => 7], ['confirm' => ['action' => 'accept', 'content' => ['reason' => 'duplicate']]], $state);

        self::assertSame('complete', $response['result']['resultType']);
        self::assertSame(['deleted' => 7, 'reason' => 'duplicate'], self::text($response));
        self::assertSame(2, ApprovalToolController::$runs);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusals(): iterable
    {
        yield 'decline' => ['decline'];
        yield 'cancel' => ['cancel'];
    }

    #[DataProvider('refusals')]
    public function test_a_declined_or_cancelled_answer_reaches_the_tool_as_such(string $action): void
    {
        $server = $this->server();
        $state = $this->state($server, ['orderId' => 7]);

        $response = $this->call($server, ['orderId' => 7], ['confirm' => ['action' => $action]], $state);

        self::assertSame(['deleted' => null, 'action' => $action], self::text($response));
    }

    public function test_an_answer_of_the_wrong_type_is_invalid_params(): void
    {
        $server = $this->server();
        $state = $this->state($server, ['orderId' => 7]);

        $response = $this->call($server, ['orderId' => 7], ['confirm' => ['action' => 'accept', 'content' => ['reason' => 5]]], $state);

        self::assertSame(-32602, $response['error']['code']);
        self::assertSame([], $this->logger->records, 'a client mistake is not logged as a tool failure');
    }

    public function test_a_schema_an_elicitation_cannot_carry_fails_the_tool(): void
    {
        $response = $this->call($this->server(), [], tool: 'nested_question');

        self::assertTrue($response['result']['isError']);
        self::assertSame('Tool execution failed.', $response['result']['content'][0]['text']);
        self::assertCount(1, $this->logger->records);
    }

    /**
     * The second round's state carries the first answer, and only the
     * key it asked for is read from the retry: an attempt to change the
     * earlier answer there is ignored.
     */
    public function test_each_question_is_its_own_round_and_earlier_answers_are_kept(): void
    {
        $server = $this->server();
        $first = $this->state($server, [], tool: 'export_report');

        $second = $this->call($server, [], ['format' => ['action' => 'accept', 'content' => ['format' => 'csv'], 'padding' => 'ignored']], $first, tool: 'export_report')['result'];
        self::assertSame('input_required', $second['resultType']);
        self::assertSame(['confirm'], array_keys($second['inputRequests']));
        self::assertStringNotContainsString('padding', self::decode(explode('.', $second['requestState'])[0]));

        $final = $this->call($server, [], [
            'confirm' => ['action' => 'accept'],
            'format' => ['action' => 'accept', 'content' => ['format' => 'json']],
        ], $second['requestState'], tool: 'export_report');

        self::assertSame(['format' => 'csv', 'sent' => true], self::text($final));
        self::assertSame(3, ApprovalToolController::$runs);
    }

    public function test_questions_asked_together_are_asked_in_one_round(): void
    {
        $server = $this->server();
        $first = $this->call($server, [], tool: 'book_trip')['result'];

        self::assertSame('input_required', $first['resultType']);
        self::assertSame(['dates', 'seat'], array_keys($first['inputRequests']));

        $final = $this->call($server, [], [
            'dates' => ['action' => 'accept', 'content' => ['dates' => 'May 4-9']],
            'seat' => ['action' => 'accept', 'content' => ['seat' => 'aisle']],
        ], $first['requestState'], tool: 'book_trip');

        self::assertSame(['dates' => 'May 4-9', 'seat' => 'aisle'], self::text($final));
        self::assertSame(2, ApprovalToolController::$runs);
    }

    /**
     * A retry answering some of the keys is asked again for the rest
     * only, under a state that carries the answers it gave.
     */
    public function test_a_retry_answering_some_questions_is_asked_only_for_the_rest(): void
    {
        $server = $this->server();
        $first = $this->state($server, [], tool: 'book_trip');

        $second = $this->call($server, [], ['seat' => ['action' => 'accept', 'content' => ['seat' => 'window']]], $first, tool: 'book_trip')['result'];
        self::assertSame('input_required', $second['resultType']);
        self::assertSame(['dates'], array_keys($second['inputRequests']));

        $final = $this->call($server, [], [
            'dates' => ['action' => 'accept', 'content' => ['dates' => 'June 1-3']],
            'seat' => ['action' => 'accept', 'content' => ['seat' => 'aisle']],
        ], $second['requestState'], tool: 'book_trip');

        self::assertSame(['dates' => 'June 1-3', 'seat' => 'window'], self::text($final), 'the seat comes from the state, not the retry');
        self::assertSame(3, ApprovalToolController::$runs);
    }

    public function test_a_retry_missing_the_answer_is_asked_again(): void
    {
        $server = $this->server();
        $state = $this->state($server, ['orderId' => 7]);

        $again = $this->call($server, ['orderId' => 7], [], $state)['result'];

        self::assertSame('input_required', $again['resultType']);
        self::assertNotSame($state, $again['requestState']);
    }

    public function test_answers_without_a_state_are_ignored_and_the_question_is_asked(): void
    {
        $response = $this->call($this->server(), ['orderId' => 7], ['confirm' => ['action' => 'accept']]);

        self::assertSame('input_required', $response['result']['resultType']);
    }

    /**
     * A forged earlier answer under the original signature: only the
     * signature can refuse it, since the call, the caller and the expiry
     * all still match.
     */
    public function test_a_tampered_state_is_refused(): void
    {
        $server = $this->server();
        $first = $this->state($server, [], tool: 'export_report');
        $second = $this->call($server, [], ['format' => ['action' => 'accept', 'content' => ['format' => 'csv']]], $first, tool: 'export_report')['result']['requestState'];

        [$body, $signature] = explode('.', $second);
        $payload = json_decode(self::decode($body), true);
        $payload['answers']['format']['content']['format'] = 'json';
        $forged = self::encode(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) . '.' . $signature;

        $response = $this->call($server, [], ['confirm' => ['action' => 'accept']], $forged, tool: 'export_report');

        self::assertSame(-32602, $response['error']['code']);
        self::assertStringContainsString('failed verification', $response['error']['message']);
    }

    public function test_an_expired_state_is_refused(): void
    {
        $server = $this->server();
        $state = $this->state($server, ['orderId' => 7]);
        $this->now += RequestStateSigner::TTL_SECONDS + 1;

        $response = $this->call($server, ['orderId' => 7], ['confirm' => ['action' => 'accept']], $state);

        self::assertSame(-32602, $response['error']['code']);
        self::assertStringContainsString('expired', $response['error']['message']);
    }

    public function test_a_state_is_refused_to_another_caller(): void
    {
        $server = $this->server();
        $state = $this->state($server, ['orderId' => 7], context: $this->scopeFor(1));

        $otherUser = $this->call($server, ['orderId' => 7], ['confirm' => ['action' => 'accept']], $state, context: $this->scopeFor(2));
        $sameIdAsString = $this->call($server, ['orderId' => 7], ['confirm' => ['action' => 'accept']], $state, context: $this->scopeFor('1'));
        $anonymous = $this->call($server, ['orderId' => 7], ['confirm' => ['action' => 'accept']], $state);
        $sameUser = $this->call($server, ['orderId' => 7], ['confirm' => ['action' => 'accept']], $state, context: $this->scopeFor(1));

        foreach ([$otherUser, $sameIdAsString, $anonymous] as $refused) {
            self::assertSame(-32602, $refused['error']['code']);
            self::assertStringContainsString('another caller', $refused['error']['message']);
        }

        self::assertSame(['deleted' => 7, 'reason' => null], self::text($sameUser));
    }

    public function test_a_state_is_refused_for_other_arguments_or_another_tool(): void
    {
        $server = $this->server();
        $state = $this->state($server, ['orderId' => 7]);

        $otherArguments = $this->call($server, ['orderId' => 8], ['confirm' => ['action' => 'accept']], $state);
        $otherTool = $this->call($server, [], ['confirm' => ['action' => 'accept']], $state, tool: 'export_report');

        foreach ([$otherArguments, $otherTool] as $refused) {
            self::assertSame(-32602, $refused['error']['code']);
            self::assertStringContainsString('another call', $refused['error']['message']);
        }
    }

    public function test_the_same_arguments_in_another_order_are_the_same_call(): void
    {
        $server = $this->server();
        $state = $this->state($server, ['orderId' => 7]);

        $response = $this->call($server, ['orderId' => 7], ['confirm' => ['action' => 'accept']], $state);

        self::assertSame(['deleted' => 7, 'reason' => null], self::text($response));
        self::assertSame(
            self::digest(['b' => 1, 'a' => ['y' => 2, 'x' => 1]]),
            self::digest(['a' => ['x' => 1, 'y' => 2], 'b' => 1]),
        );
        self::assertNotSame(self::digest(['a' => new JsonObject(['0' => 1])]), self::digest(['a' => [1]]));
    }

    public function test_a_call_may_ask_only_a_bounded_number_of_times(): void
    {
        $server = $this->server();
        $state = $this->state($server, ['orderId' => 7]);

        for ($round = 2; $round <= RequestStateSigner::MAX_ROUNDS; $round++) {
            $state = $this->call($server, ['orderId' => 7], [], $state)['result']['requestState'];
        }

        $response = $this->call($server, ['orderId' => 7], [], $state);

        self::assertSame(-32602, $response['error']['code']);
        self::assertStringContainsString('more than ' . RequestStateSigner::MAX_ROUNDS . ' times', $response['error']['message']);
    }

    public function test_an_oversized_state_is_neither_accepted_nor_issued(): void
    {
        $server = $this->server();
        $oversized = str_repeat('a', RequestStateSigner::MAX_BYTES + 1);

        $accepted = $this->call($server, ['orderId' => 7], [], $oversized);

        self::assertSame(-32602, $accepted['error']['code']);
        self::assertStringContainsString('exceeds', $accepted['error']['message']);

        $first = $this->state($server, [], tool: 'export_report');
        $issued = $this->call($server, [], [
            'format' => ['action' => 'accept', 'content' => ['format' => 'csv', 'note' => str_repeat('x', RequestStateSigner::MAX_BYTES)]],
        ], $first, tool: 'export_report');

        self::assertSame(-32602, $issued['error']['code']);
        self::assertStringContainsString('request state limit', $issued['error']['message']);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function missingKeys(): iterable
    {
        yield 'no key' => [null];
        yield 'a key shorter than 32 bytes' => ['too-short'];
    }

    #[DataProvider('missingKeys')]
    public function test_without_a_key_no_state_is_issued_or_accepted(?string $key): void
    {
        $signed = $this->state($this->server(), ['orderId' => 7]);
        $server = $this->server($key);

        $asked = $this->call($server, ['orderId' => 7]);
        $retried = $this->call($server, ['orderId' => 7], ['confirm' => ['action' => 'accept']], $signed);

        foreach ([$asked, $retried] as $failed) {
            self::assertSame(-32603, $failed['error']['code']);
            self::assertSame('Internal error.', $failed['error']['message']);
        }

        self::assertCount(2, $this->logger->records);
        self::assertStringContainsString('MCP_STATE_KEY', $this->logger->records[0]['message']);
    }

    public function test_a_client_without_form_elicitation_is_refused_before_any_state(): void
    {
        $response = $this->call($this->server(null), ['orderId' => 7], capabilities: []);

        self::assertSame(-32021, $response['error']['code']);
        self::assertStringContainsString('"data":{"requiredCapabilities":{"elicitation":{"form":{}}}}', $this->frame);
    }

    public function test_a_legacy_call_is_an_error_result_and_issues_no_state(): void
    {
        $response = $this->server(null)->handle([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => new JsonObject(['name' => 'delete_order', 'arguments' => new JsonObject(['orderId' => 7])]),
        ]);

        self::assertNotNull($response);
        self::assertTrue($response['result']['isError']);
        self::assertStringContainsString('2026-07-28', $response['result']['content'][0]['text']);
        self::assertSame([], $this->logger->records);
    }

    private function server(?string $key = self::KEY): McpServer
    {
        $this->app = new AppScope();
        $this->app->instance(Config::class, new Config([]));
        $this->app->boot();
        $registry = new McpRegistry();
        $registry->register(ApprovalToolController::class);

        return new McpServer(new ServerInfo('Kinetis', '1.0.0'), new KinetisMcpApplication(
            $registry,
            new McpDispatcher($this->app),
            $this->logger,
            new RequestStateSigner($key, $this->clock()),
        ));
    }

    /**
     * @return Closure(): int
     */
    private function clock(): Closure
    {
        return fn (): int => $this->now;
    }

    private function scopeFor(string|int $id): RequestScope
    {
        $scope = $this->app->createRequestScope();
        $scope->instance(CurrentUserInterface::class, new readonly class ($id) implements CurrentUserInterface {
            public function __construct(private string|int $id) {}

            #[\Override]
            public function id(): string|int
            {
                return $this->id;
            }
        });

        return $scope;
    }

    /**
     * The state a first call to $tool is answered with.
     *
     * @param array<string, mixed> $arguments
     */
    private function state(McpServer $server, array $arguments, string $tool = 'delete_order', ?object $context = null): string
    {
        $result = $this->call($server, $arguments, tool: $tool, context: $context)['result'];
        self::assertSame('input_required', $result['resultType']);

        return $result['requestState'];
    }

    /**
     * A modern `tools/call`, declaring form elicitation unless
     * $capabilities says otherwise.
     *
     * @param array<string, mixed> $arguments
     * @param array<string, mixed>|null $responses
     * @param array<string, mixed> $capabilities
     * @return array<string, mixed>
     */
    private function call(
        McpServer $server,
        array $arguments,
        ?array $responses = null,
        ?string $state = null,
        string $tool = 'delete_order',
        ?object $context = null,
        array $capabilities = ['elicitation' => ['form' => []]],
    ): array {
        $params = [
            'name' => $tool,
            'arguments' => self::objects($arguments),
            ...($responses !== null ? ['inputResponses' => self::objects($responses)] : []),
            ...($state !== null ? ['requestState' => $state] : []),
            '_meta' => new JsonObject([
                ProtocolContext::PROTOCOL_VERSION_KEY => '2026-07-28',
                ProtocolContext::CLIENT_CAPABILITIES_KEY => self::objects($capabilities),
            ]),
        ];

        $response = $server->handle(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => new JsonObject($params)],
            null,
            $context ?? $this->app->createRequestScope(),
        );
        self::assertNotNull($response);
        $this->frame = json_encode($response, JSON_THROW_ON_ERROR);

        return json_decode($this->frame, true);
    }

    /**
     * $value with every string-keyed array, empty ones included, marked as
     * a JSON object, and every list left a list.
     */
    private static function objects(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if ($value !== [] && array_is_list($value)) {
            return array_map(self::objects(...), $value);
        }

        return new JsonObject(array_map(self::objects(...), $value));
    }

    /**
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    private static function text(array $response): array
    {
        self::assertFalse($response['result']['isError'], (string) json_encode($response));

        return json_decode($response['result']['content'][0]['text'], true);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private static function digest(array $arguments): string
    {
        $method = new \ReflectionMethod(KinetisMcpApplication::class, 'argumentsDigest');

        /** @var \stdClass $tree */
        $tree = \Kinetis\McpProtocol\JsonRpcCodec::toObjectTree(self::objects($arguments));

        return $method->invoke(null, $tree);
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/'), true);
    }
}
