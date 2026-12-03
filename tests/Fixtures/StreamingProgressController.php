<?php

declare(strict_types=1);

namespace Kinetis\Mcp\Tests\Fixtures;

use Kinetis\Container\RequestScope;
use Kinetis\Mcp\Attributes\McpTool;
use Kinetis\Mcp\ProgressReporter;
use Revolt\EventLoop;

/**
 * Reports progress three times, optionally waiting through the event loop
 * before each report, and records each step against the frames flushed
 * so far, the Fiber it ran in, and the disposal of its own request scope.
 */
final readonly class StreamingProgressController
{
    public function __construct(private RequestScope $scope) {}

    #[McpTool(name: 'report_and_record', description: 'Reports progress three times and records each step')]
    public function run(float $wait, ProgressReporter $progress): array
    {
        StreamingProgressRecorder::$toolFiber = \Fiber::getCurrent();

        $this->scope->onDispose(static function (): void {
            StreamingProgressRecorder::$steps[] = 'disposed';
        });

        for ($i = 1; $i <= 3; $i++) {
            if ($wait > 0.0) {
                $suspension = EventLoop::getSuspension();
                $callbackId = EventLoop::delay($wait, static fn () => $suspension->resume());

                try {
                    $suspension->suspend();
                } finally {
                    EventLoop::cancel($callbackId);
                }
            }

            $progress->report($i, 3);
            StreamingProgressRecorder::$steps[] = "reported {$i} after " . StreamingProgressRecorder::$flushes . ' flushes';
        }

        StreamingProgressRecorder::$steps[] = 'returned';

        return ['done' => true];
    }
}
