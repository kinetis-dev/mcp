<?php

declare(strict_types=1);

namespace Kinetis\Mcp\Tests\Fixtures;

use Kinetis\Mcp\Attributes\McpTool;
use Kinetis\Mcp\ProgressReporter;

use function Kinetis\Async\concurrently;

/**
 * Fans out into two concurrent tasks that each report progress twice,
 * recording in {@see StreamingProgressRecorder} every report as it is made
 * and every return from report().
 */
final readonly class ConcurrentProgressController
{
    #[McpTool(name: 'report_concurrently', description: 'Reports progress from two concurrent tasks')]
    public function run(ProgressReporter $progress): array
    {
        $reported = 0;
        $task = static function (string $name) use ($progress, &$reported): \Closure {
            return static function () use ($name, $progress, &$reported): string {
                for ($i = 0; $i < 2; $i++) {
                    $step = ++$reported;
                    StreamingProgressRecorder::$steps[] = "{$name} reports {$step}";
                    $progress->report($step, 4);
                    StreamingProgressRecorder::$steps[] = "{$name} resumed after {$step} at " . StreamingProgressRecorder::$flushes . " flushes";
                }

                return $name;
            };
        };

        return ['done' => concurrently([$task('a'), $task('b')])];
    }
}
