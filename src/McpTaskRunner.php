<?php

declare(strict_types=1);

namespace Kinetis\Mcp;

use Kinetis\Http\CurrentUserInterface;
use Kinetis\McpProtocol\Exception\JsonRpcException;
use Kinetis\McpProtocol\Task;
use stdClass;

/**
 * Runs tools declared TaskSupport::Optional or TaskSupport::Required as
 * tasks of the `io.modelcontextprotocol/tasks` extension.
 * `kinetis/mcp-tasks` binds the implementation; with none bound, the
 * extension is not advertised, optional task tools run inline, and
 * required ones are refused with -32021.
 *
 * Each task belongs to the caller that started it: $user is the request
 * scope's registered CurrentUserInterface, or null for an anonymous
 * caller, and find(), update() and cancel() answer a task only to that
 * same caller. Null from them and false mean "no such task", which is
 * also the answer for another caller's task.
 *
 * kinetis/mcp has validated the arguments before start(), and owns the
 * protocol around every method: capabilities, headers and wire shapes.
 */
interface McpTaskRunner
{
    /**
     * Records the task and queues its run, committed before it returns,
     * so the task it returns can be found at once. $canElicit is whether
     * the starting request declared form elicitation: a task tool that
     * asks a client that cannot answer fails.
     */
    public function start(string $tool, stdClass $arguments, ?CurrentUserInterface $user, bool $canElicit): Task;

    public function find(string $taskId, ?CurrentUserInterface $user): ?Task;

    /**
     * Delivers the answers to the task's outstanding requests, each
     * checked against its request first; an answer for a key that is not
     * outstanding is ignored.
     *
     * @throws JsonRpcException -32602 for an answer its request does not admit
     */
    public function update(string $taskId, ?CurrentUserInterface $user, stdClass $inputResponses): bool;

    public function cancel(string $taskId, ?CurrentUserInterface $user): bool;
}
