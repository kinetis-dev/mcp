<?php

declare(strict_types=1);

namespace Kinetis\Mcp\Tests;

use Closure;
use Kinetis\Container\AppScope;
use Kinetis\Instrumentation\NullTelemetry;
use Kinetis\Instrumentation\Telemetry;
use Kinetis\Instrumentation\TelemetryInterface;
use Kinetis\Mcp\Elicitation;
use Kinetis\Mcp\Exception\ElicitationInterrupt;
use Kinetis\Mcp\McpDispatcher;
use Kinetis\Mcp\McpRegistry;
use Kinetis\Mcp\ProgressReporter;
use Kinetis\Mcp\Tests\Fixtures\ApprovalToolController;
use Kinetis\Mcp\Tests\Fixtures\CancellableProgressController;
use Kinetis\Mcp\Tests\Fixtures\StreamingProgressRecorder;
use Kinetis\Mcp\Tests\Fixtures\ThrowingToolController;
use Kinetis\Mcp\ToolDefinition;
use Kinetis\McpProtocol\Exception\RequestCancelledException;
use Kinetis\McpProtocol\ProgressEmitter;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * How a tool call's span ends: with its exception when the tool failed,
 * and without one when the call stopped because the client cancelled it,
 * because it is waiting for the user, or because its caller stopped it,
 * none of which is a server failure.
 */
final class ToolSpanTest extends TestCase
{
    /** @var list<?Throwable> */
    private array $ended = [];

    protected function setUp(): void
    {
        $backend = $this->createStub(TelemetryInterface::class);
        $backend->method('toolCallStarted')->willReturn('span');
        $backend->method('toolCallEnded')->willReturnCallback(function (mixed $token, ?Throwable $failure): void {
            $this->ended[] = $failure;
        });
        Telemetry::global()->swap($backend);
        StreamingProgressRecorder::reset();
    }

    protected function tearDown(): void
    {
        Telemetry::global()->swap(new NullTelemetry());
    }

    public function test_a_cancelled_call_ends_its_span_without_a_failure(): void
    {
        $this->expectException(RequestCancelledException::class);

        try {
            $this->dispatch(CancellableProgressController::class, 'report_until_cancelled', [], new ProgressReporter(
                new ProgressEmitter(static function (array $notification): void {}, 'tok', static fn (): bool => true),
            ));
        } finally {
            self::assertSame([null], $this->ended);
        }
    }

    public function test_a_call_waiting_for_the_user_ends_its_span_without_a_failure(): void
    {
        $this->expectException(ElicitationInterrupt::class);

        try {
            $this->dispatch(ApprovalToolController::class, 'delete_order', ['orderId' => 7]);
        } finally {
            self::assertSame([null], $this->ended);
        }
    }

    public function test_a_stop_the_caller_throws_through_the_tool_ends_its_span_without_a_failure(): void
    {
        $parked = new RuntimeException('Parked until the user answers.');

        try {
            $this->dispatch(
                ApprovalToolController::class,
                'delete_order',
                ['orderId' => 7],
                elicitation: new Elicitation([], static fn (): never => throw $parked),
                stops: static fn (Throwable $e): bool => $e === $parked,
            );
            self::fail('The stop was expected to propagate.');
        } catch (RuntimeException $thrown) {
            self::assertSame($parked, $thrown);
            self::assertSame([null], $this->ended);
        }
    }

    public function test_a_failing_tool_ends_its_span_with_the_failure_whatever_its_caller_stops_on(): void
    {
        try {
            $this->dispatch(ThrowingToolController::class, 'explode', [], stops: static fn (Throwable $e): bool => false);
            self::fail('The tool was expected to throw.');
        } catch (Throwable $thrown) {
            self::assertSame([$thrown], $this->ended);
        }
    }

    public function test_a_failing_tool_ends_its_span_with_the_failure(): void
    {
        try {
            $this->dispatch(ThrowingToolController::class, 'explode', []);
            self::fail('The tool was expected to throw.');
        } catch (Throwable $thrown) {
            self::assertSame([$thrown], $this->ended);
        }
    }

    /**
     * @param class-string $controller
     * @param array<string, mixed> $arguments
     */
    private function dispatch(
        string $controller,
        string $tool,
        array $arguments,
        ?ProgressReporter $progress = null,
        ?Elicitation $elicitation = null,
        ?Closure $stops = null,
    ): mixed {
        $app = new AppScope();
        $app->boot();
        $registry = new McpRegistry();
        $registry->register($controller);
        $definition = $registry->findTool($tool);
        self::assertInstanceOf(ToolDefinition::class, $definition);

        return new McpDispatcher($app)->callTool($definition, $arguments, $progress, null, $elicitation, $stops);
    }
}
