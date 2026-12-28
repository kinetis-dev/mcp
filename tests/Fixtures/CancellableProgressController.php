<?php

declare(strict_types=1);

namespace Kinetis\Mcp\Tests\Fixtures;

use Kinetis\Mcp\Attributes\McpTool;
use Kinetis\Mcp\ProgressReporter;
use Kinetis\McpProtocol\Exception\RequestCancelledException;

/**
 * Reports progress three times and records, in StreamingProgressRecorder,
 * whether it saw the call cancelled before each report and whether a
 * report threw.
 */
final readonly class CancellableProgressController
{
    #[McpTool(name: 'report_until_cancelled', description: 'Reports progress three times unless cancelled')]
    public function run(ProgressReporter $progress): array
    {
        for ($i = 1; $i <= 3; $i++) {
            StreamingProgressRecorder::$steps[] = "before {$i}: " . ($progress->isCancelled() ? 'cancelled' : 'running');

            try {
                $progress->report($i, 3);
            } catch (RequestCancelledException $cancelled) {
                StreamingProgressRecorder::$steps[] = "report {$i} threw";

                throw $cancelled;
            }
        }

        StreamingProgressRecorder::$steps[] = 'returned';

        return ['done' => true];
    }
}
