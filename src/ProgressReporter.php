<?php

declare(strict_types=1);

namespace Kinetis\Mcp;

use Kinetis\McpProtocol\Exception\RequestCancelledException;
use Kinetis\McpProtocol\ProgressEmitter;

/**
 * Injected into a tool method by type (see McpDispatcher::derivePlan())
 * so it can report progress on a long-running call, and learn that the
 * client cancelled it, without knowing anything about the transport
 * carrying that progress out.
 *
 * This is the Kinetis-facing name: a tool method declares a parameter of
 * this type, and the protocol package's own emitter stays behind it, so an
 * application controller imports nothing from the wire layer. report()
 * invokes the emitter inline, on the tool method's own call stack, and
 * returns once the transport has taken the notification: stdio writes it
 * there and then, and the HTTP stream hands it to the response while the
 * event loop keeps running.
 *
 * The emitter is absent whenever the call carried no `_meta.progressToken`
 * or the transport cannot carry a notification, so report() silently does
 * nothing and tool code can always call it unconditionally.
 *
 * Cancellation is cooperative and observed only where the transport
 * observes it: on the SSE stream of a modern (2026-07-28) HTTP call, once
 * the runtime has seen the client leave. Then isCancelled() is true and
 * report() throws RequestCancelledException, which a tool lets propagate.
 * A buffered JSON call, a legacy call and a stdio call are never
 * cancelled while they run. A task (see McpTaskRunner) sends no
 * notification: there report() is where the tool sees `tasks/cancel`,
 * and it throws the task runner's own stop, which the tool lets
 * propagate the same way.
 */
final readonly class ProgressReporter
{
    public function __construct(private ?ProgressEmitter $emitter = null) {}

    public function isCancelled(): bool
    {
        return $this->emitter?->isCancelled() ?? false;
    }

    /**
     * @throws RequestCancelledException once the client has cancelled the call
     */
    public function report(int|float $progress, int|float|null $total = null, ?string $message = null): void
    {
        $this->emitter?->report($progress, $total, $message);
    }
}
