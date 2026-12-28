<?php

declare(strict_types=1);

namespace Kinetis\Mcp;

/**
 * Whether a tool runs as a task of the `io.modelcontextprotocol/tasks`
 * extension, set by `#[McpTool(task: …)]`. A tool becomes a task only
 * when a task runner is bound (`kinetis/mcp-tasks`) and a 2026-07-28
 * request declares the extension.
 */
enum TaskSupport: string
{
    /** Always runs inline. */
    case Forbidden = 'forbidden';

    /** A task when it can become one, inline otherwise. */
    case Optional = 'optional';

    /** Only a task: a call that cannot become one is refused with -32021 naming the extension. */
    case Required = 'required';
}
