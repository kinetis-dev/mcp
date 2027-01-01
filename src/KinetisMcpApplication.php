<?php

declare(strict_types=1);

namespace Kinetis\Mcp;

use Closure;
use Kinetis\Container\RequestScope;
use Kinetis\Http\CurrentUserInterface;
use Kinetis\Mcp\Exception\ElicitationInterrupt;
use Kinetis\McpProtocol\Exception\JsonRpcException;
use Kinetis\McpProtocol\Exception\RequestCancelledException;
use Kinetis\McpProtocol\InputRequiredResult;
use Kinetis\McpProtocol\McpApplication;
use Kinetis\McpProtocol\McpServer;
use Kinetis\McpProtocol\McpTasks;
use Kinetis\McpProtocol\ProgressEmitter;
use Kinetis\McpProtocol\ProtocolContext;
use Kinetis\McpProtocol\ResourceDescription;
use Kinetis\McpProtocol\ResourceResult;
use Kinetis\McpProtocol\Task;
use Kinetis\McpProtocol\ToolDescription;
use Kinetis\McpProtocol\ToolResult;
use Kinetis\Validation\Exception\ValidationException;
use Kinetis\Validation\JsonObject;
use Kinetis\Validation\JsonTree;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use stdClass;
use Throwable;

/**
 * The whole of what Kinetis adds to the shared protocol server: this
 * package's attribute registry and validating dispatcher, published as the
 * tools and resources that server serves.
 *
 * $context is the per-message container the caller created: a
 * RequestScope from {@see ScopedMessageHandler} over stdio, the request's
 * own scope over HTTP. It is passed on to McpDispatcher so a tool resolves
 * its controller and dependencies from the scope of its own call; anything
 * that is not a container is ignored, and the dispatcher's own container
 * is used instead.
 *
 * A tool's return value is JSON-encoded as a successful text result,
 * except a ToolResult, which is returned as the tool built it: that is how
 * a tool reports a deliberate refusal, with text it has already made safe
 * for the client.
 *
 * A tool or resource *executing* and failing is reported as a normal MCP
 * result with `isError: true` or, for a read, as a generic protocol error.
 * A cancelled call is neither: its RequestCancelledException passes
 * through unlogged, because nothing about it is a failure and nothing it
 * would return reaches the client.
 *
 * A call stopped by {@see Elicitation::elicit()} is not a failure either.
 * It answers an {@see InputRequiredResult} whose `requestState`,
 * signed by {@see RequestStateSigner}, binds the tool, a digest of its
 * arguments, the caller, an expiry, the round and the answers already
 * used. A retry is verified against that state before the tool runs, and
 * only then do its answers reach the tool: those the state carries, and
 * those the retry gives for the keys the state left pending. Any other
 * `inputResponses` member is ignored, and so are the `inputResponses` of
 * a call carrying no state. The caller is the request scope's registered
 * CurrentUserInterface, or the anonymous caller when there is none, which
 * is every stdio call.
 * A failed validation keeps its real violations, which is the argument
 * feedback an agent retries on. Any other exception gets a fixed message and
 * the real exception goes to the logger; its text can carry SQL, a path
 * or a credential, the same client-facing/logged split
 * ExceptionHandlerMiddleware applies to an HTTP 500.
 *
 * With an McpTaskRunner bound, a call to a tool declared
 * TaskSupport::Optional or TaskSupport::Required from a modern client
 * declaring the tasks extension is checked, started as a task, and
 * answered with its handle; `tasks/*` reach that runner with the caller
 * the request scope identifies. Any other call to a required one is
 * -32021 naming the extension, and to an optional one runs inline.
 */
final readonly class KinetisMcpApplication implements McpApplication, McpTasks
{
    public function __construct(
        private McpRegistry $registry,
        private McpDispatcher $dispatcher,
        private LoggerInterface $logger = new NullLogger(),
        private RequestStateSigner $stateSigner = new RequestStateSigner(null),
        private ?McpTaskRunner $tasks = null,
    ) {}

    /**
     * @return list<ToolDescription>
     */
    #[\Override]
    public function tools(): array
    {
        return array_map(
            static fn (ToolDefinition $tool): ToolDescription => new ToolDescription(
                $tool->name,
                $tool->description,
                $tool->inputSchema,
            ),
            $this->registry->tools(),
        );
    }

    /**
     * @return list<ResourceDescription>
     */
    #[\Override]
    public function resources(): array
    {
        return array_map(
            static fn (ResourceDefinition $resource): ResourceDescription => new ResourceDescription(
                $resource->uri,
                $resource->name,
                $resource->description,
                $resource->mimeType,
            ),
            $this->registry->resources(),
        );
    }

    #[\Override]
    public function callTool(
        string $name,
        stdClass $arguments,
        ProgressEmitter $progress,
        ProtocolContext $protocol,
        ?object $context,
    ): ToolResult|InputRequiredResult|Task {
        $tool = $this->registry->findTool($name);

        if ($tool === null) {
            // The server resolves $name against tools() before calling,
            // so this is only reachable if a registry changed underneath
            // one message. Answered in the server's own vocabulary rather
            // than left to become a generic internal error.
            throw JsonRpcException::invalidParams("Unknown tool: \"{$name}\".");
        }

        if ($tool->task !== TaskSupport::Forbidden && $this->tasks !== null && $protocol->modern && $protocol->supportsTasks()) {
            return $this->startTask($tool, $arguments, $protocol, $context);
        }

        if ($tool->task === TaskSupport::Required) {
            // Never run inline, whatever was missing: the extension on
            // the request, a 2026-07-28 request, or a task runner.
            throw McpServer::missingTasksCapability();
        }

        $digest = self::argumentsDigest($arguments);
        $principal = self::principal($context);
        $state = $this->retryState($name, $digest, $principal, $protocol);

        try {
            $result = $this->dispatcher->callTool(
                $tool,
                self::hydrationArguments($arguments),
                new ProgressReporter($progress),
                self::container($context),
                new Elicitation($state['answers']),
            );

            return self::toolResult($result);
        } catch (ValidationException $e) {
            return ToolResult::error(self::validationFeedback($e));
        } catch (RequestCancelledException $e) {
            // The client cancelled the call, so the tool did not fail and
            // no result of it will be read.
            throw $e;
        } catch (ElicitationInterrupt $e) {
            return $this->inputRequired($e, $name, $digest, $principal, $state['round'], $protocol);
        } catch (Throwable $e) {
            $this->logSafely('Tool "{tool}" threw: {message}', [
                'tool' => $name,
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);

            return ToolResult::error('Tool execution failed.');
        }
    }

    /**
     * The round and the answers a retry brings, once its state is
     * verified; round 0 and no answers for a call carrying no state, and
     * for every legacy call, whose revision has no retry.
     *
     * @return array{round: int, answers: array<string, mixed>}
     * @throws JsonRpcException
     */
    private function retryState(string $tool, string $digest, string $principal, ProtocolContext $protocol): array
    {
        if (!$protocol->modern || $protocol->requestState === null) {
            return ['round' => 0, 'answers' => []];
        }

        $this->requireStateKey();
        $verified = $this->stateSigner->verify($protocol->requestState, $tool, $digest, $principal);
        $answers = $verified['answers'];

        foreach ($verified['pending'] as $key) {
            if ($protocol->inputResponses !== null && property_exists($protocol->inputResponses, $key)) {
                $answers[$key] = $protocol->inputResponses->{$key};
            }
        }

        return ['round' => $verified['round'], 'answers' => $answers];
    }

    /**
     * What a call stopped by elicit() answers. An invalid answer is the
     * -32602 it raised. A question is asked of a modern client that
     * declared form elicitation, under a new signed state; a client
     * without that capability is refused with -32021 before any state is
     * issued, and a legacy call gets no state, since the server turns its
     * input-required result into an error result.
     *
     * @throws JsonRpcException
     */
    private function inputRequired(
        ElicitationInterrupt $interrupt,
        string $tool,
        string $digest,
        string $principal,
        int $round,
        ProtocolContext $protocol,
    ): InputRequiredResult {
        if ($interrupt->refusal !== null) {
            throw $interrupt->refusal;
        }

        /** @var non-empty-array<string, \Kinetis\McpProtocol\ElicitationRequest> $requests */
        $requests = $interrupt->requests;

        if (!$protocol->modern) {
            return new InputRequiredResult($requests, null);
        }

        if (!$protocol->supportsFormElicitation()) {
            throw JsonRpcException::missingRequiredClientCapability(['elicitation' => ['form' => new stdClass()]]);
        }

        $this->requireStateKey();

        return new InputRequiredResult($requests, $this->stateSigner->issue(
            $tool,
            $digest,
            $principal,
            $round + 1,
            $interrupt->answers,
            array_map(strval(...), array_keys($requests)),
        ));
    }

    /**
     * Fails closed: without a key no state is issued or accepted, and the
     * call is a generic internal error. The reason goes to the logger
     * rather than the client.
     *
     * @throws JsonRpcException
     */
    private function requireStateKey(): void
    {
        if (!$this->stateSigner->configured()) {
            $this->logSafely('A tool asked for user input, but MCP_STATE_KEY is unset or shorter than {bytes} bytes.', [
                'bytes' => RequestStateSigner::MIN_KEY_BYTES,
            ]);

            throw JsonRpcException::internalError();
        }
    }

    /**
     * A digest of the call's arguments in a canonical form: object members
     * sorted at every depth, so the same arguments in another order are the
     * same call, while an object and a list stay different values.
     */
    private static function argumentsDigest(stdClass $arguments): string
    {
        return hash('sha256', json_encode(
            self::canonical($arguments),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ));
    }

    private static function canonical(mixed $node): mixed
    {
        if ($node instanceof stdClass) {
            $members = get_object_vars($node);
            ksort($members, SORT_STRING);

            return (object) array_map(self::canonical(...), $members);
        }

        return is_array($node) ? array_map(self::canonical(...), $node) : $node;
    }

    /**
     * Who is calling: the request scope's registered CurrentUserInterface,
     * by its id with its type kept (`7` and `"7"` are different callers),
     * or the anonymous caller.
     */
    private static function principal(?object $context): string
    {
        $user = self::currentUser($context);

        return $user === null ? 'anonymous' : 'user:' . json_encode($user->id(), JSON_THROW_ON_ERROR);
    }

    /**
     * The request scope's registered CurrentUserInterface, or null for an
     * anonymous caller, which is every stdio call.
     */
    private static function currentUser(?object $context): ?CurrentUserInterface
    {
        if ($context instanceof RequestScope && $context->isRegistered(CurrentUserInterface::class)) {
            $user = $context->get(CurrentUserInterface::class);

            return $user instanceof CurrentUserInterface ? $user : null;
        }

        return null;
    }

    /**
     * What a tool's return value is as a result: a ToolResult as the tool
     * built it, anything else JSON-encoded as a successful text result.
     * Public so a task runner reports a task's result exactly as an
     * inline call does.
     */
    public static function toolResult(mixed $returned): ToolResult
    {
        return $returned instanceof ToolResult
            ? $returned
            : ToolResult::text(json_encode($returned, JSON_THROW_ON_ERROR));
    }

    /**
     * A task tool's call from a client declaring the tasks
     * extension. The arguments are bound first, without running the tool,
     * so a call that could never run is answered with its argument
     * feedback rather than turned into a task; only a task that could
     * have run is started.
     *
     * @throws JsonRpcException
     */
    private function startTask(ToolDefinition $tool, stdClass $arguments, ProtocolContext $protocol, ?object $context): ToolResult|Task
    {
        try {
            $this->dispatcher->validateArguments($tool, self::hydrationArguments($arguments));
        } catch (ValidationException $e) {
            return ToolResult::error(self::validationFeedback($e));
        }

        return $this->onRunner('tools/call', static fn (McpTaskRunner $runner): Task => $runner->start(
            $tool->name,
            $arguments,
            self::currentUser($context),
            $protocol->supportsFormElicitation(),
        ));
    }

    #[\Override]
    public function tasksEnabled(): bool
    {
        return $this->tasks !== null;
    }

    #[\Override]
    public function getTask(string $taskId, ProtocolContext $protocol, ?object $context): Task
    {
        return $this->onRunner('tasks/get', static fn (McpTaskRunner $runner): ?Task => $runner->find($taskId, self::currentUser($context)))
            ?? throw self::unknownTask();
    }

    #[\Override]
    public function updateTask(string $taskId, stdClass $inputResponses, ProtocolContext $protocol, ?object $context): void
    {
        if (!$this->onRunner('tasks/update', static fn (McpTaskRunner $runner): bool => $runner->update($taskId, self::currentUser($context), $inputResponses))) {
            throw self::unknownTask();
        }
    }

    #[\Override]
    public function cancelTask(string $taskId, ProtocolContext $protocol, ?object $context): void
    {
        if (!$this->onRunner('tasks/cancel', static fn (McpTaskRunner $runner): bool => $runner->cancel($taskId, self::currentUser($context)))) {
            throw self::unknownTask();
        }
    }

    /**
     * Runs $call on the task runner. A JsonRpcException the runner throws
     * is its answer and passes through; any other failure is logged and
     * answered with a generic -32603, as a resource's is.
     *
     * @template T
     * @param Closure(McpTaskRunner): T $call
     * @return T
     * @throws JsonRpcException
     */
    private function onRunner(string $method, Closure $call): mixed
    {
        $runner = $this->tasks ?? throw JsonRpcException::methodNotFound('tasks');

        try {
            return $call($runner);
        } catch (JsonRpcException $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->logSafely('MCP task runner failed on {method}: {message}', [
                'method' => $method,
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);

            throw JsonRpcException::internalError();
        }
    }

    /**
     * The extension's answer for a task id that is unknown, expired, or
     * another caller's: one message for all three, so none can be told
     * apart.
     */
    private static function unknownTask(): JsonRpcException
    {
        return JsonRpcException::invalidParams('Failed to retrieve task: Task not found');
    }

    #[\Override]
    public function readResource(string $uri, ?object $context): ResourceResult
    {
        $resource = $this->registry->findResource($uri);

        if ($resource === null) {
            throw JsonRpcException::resourceNotFound($uri);
        }

        try {
            $content = $this->dispatcher->readResource($resource, self::container($context));

            return new ResourceResult(
                $resource->uri,
                $resource->mimeType,
                is_string($content) ? $content : json_encode($content, JSON_THROW_ON_ERROR),
            );
        } catch (Throwable $e) {
            $this->logSafely('Resource "{uri}" threw: {message}', [
                'uri' => $uri,
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);

            throw JsonRpcException::internalError();
        }
    }

    /**
     * The argument feedback a failed validation becomes, as the text of an
     * error result: `{"errors": [...]}`, the failure's own violations, the
     * same ordered path/code/message/parameters objects the HTTP renderer
     * puts in its problem document, not that document itself, which
     * describes a response a tool caller never receives. Substituting
     * invalid UTF-8 rather than throwing on it keeps a constraint that
     * quotes raw client bytes back from turning argument feedback into a
     * failure carrying no feedback.
     *
     * Public so an in-process caller of {@see McpDispatcher::callTool()}
     * reports the identical payload an MCP client receives.
     */
    public static function validationFeedback(ValidationException $e): string
    {
        return json_encode(['errors' => $e->violations], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * The arguments object as Hydrator needs it: a plain array of members,
     * with every nested JSON object still marked as one.
     *
     * JsonTree::convert() is what preserves that. A JSON object whose keys
     * happen to look sequential (`{"0":"a","1":"b"}`) flattens to exactly
     * the shape a real JSON array flattens to, and `array_is_list()`
     * cannot tell them apart afterwards, so Hydrator's own array/iterable
     * type-mismatch check would accept an object where a list is declared.
     * Converting from the raw tree keeps that distinction at every depth;
     * only the top-level marker is unwrapped here, because the dispatcher
     * takes the members themselves.
     *
     * Public so an in-process caller of {@see McpDispatcher::callTool()}
     * binds arguments exactly as an MCP call does.
     *
     * @return array<array-key, mixed> member names to values; PHP keeps a numeric name as an int key
     */
    public static function hydrationArguments(stdClass $arguments): array
    {
        $converted = JsonTree::convert($arguments);

        return $converted instanceof JsonObject ? $converted->toArray() : [];
    }

    private static function container(?object $context): ?ContainerInterface
    {
        return $context instanceof ContainerInterface ? $context : null;
    }

    /**
     * Logging a caught failure must never become a second failure: PSR-3
     * places no no-throw obligation on an implementation, and one bad
     * message must not crash a long-running stdio process or replace the
     * result already decided on. A logger exception is discarded rather
     * than reported anywhere else, because this already is the terminal
     * boundary.
     *
     * @param array<string, mixed> $context
     */
    private function logSafely(string $message, array $context): void
    {
        try {
            $this->logger->error($message, $context);
        } catch (Throwable) {
            // Discarded deliberately; see this method's own docblock.
        }
    }
}
