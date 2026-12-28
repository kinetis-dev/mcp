<?php

declare(strict_types=1);

namespace Kinetis\Mcp\Tests\Fixtures;

use Kinetis\Mcp\Attributes\McpTool;
use Kinetis\Mcp\TaskSupport;
use Kinetis\Validation\Constraints\GreaterThan;

/**
 * One tool that may run as a task, one that runs only as one, and one
 * that never does. Each inline run is counted.
 */
final class TaskToolController
{
    public static int $runs = 0;

    #[McpTool(name: 'build_report', description: 'Builds a report, as a task when it can', task: TaskSupport::Optional)]
    public function build(#[GreaterThan(0)] int $rows): array
    {
        self::$runs++;

        return ['rows' => $rows];
    }

    #[McpTool(name: 'nightly_export', description: 'Exports everything, only as a task', task: TaskSupport::Required)]
    public function export(): array
    {
        self::$runs++;

        return ['exported' => true];
    }

    #[McpTool(name: 'quick_check', description: 'Always runs inline')]
    public function check(): array
    {
        self::$runs++;

        return ['ok' => true];
    }
}
