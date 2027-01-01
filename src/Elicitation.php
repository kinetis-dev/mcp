<?php

declare(strict_types=1);

namespace Kinetis\Mcp;

use Closure;
use InvalidArgumentException;
use Kinetis\Mcp\Exception\ElicitationInterrupt;
use Kinetis\McpProtocol\ElicitationRequest;
use Kinetis\McpProtocol\ElicitationResponse;
use Kinetis\McpProtocol\Exception\JsonRpcException;

/**
 * Injected into a tool method by type, like {@see ProgressReporter}, so
 * the tool can ask the user for input in the middle of a call: an
 * approval, a choice, a value.
 *
 * Revision 2026-07-28 asks without holding the call open. The first time
 * a tool reaches elicit() for a key, the call stops and the client is
 * answered with the request. The client gathers the answer and calls the
 * tool again, with the same arguments, and the tool runs from the start;
 * this time elicit() returns the answer. A tool that asks several things
 * stops once per new key, or once for several asked together with
 * elicitAll(), and the answers it already received come back on every
 * later run. So everything a tool does before its last elicit()
 * runs more than once, and a tool that changes anything does it after
 * its last answer.
 *
 * In a task (see McpTaskRunner) the call does wait: the runner supplies
 * $ask, which records the questions, parks the task until the client
 * answers every one through `tasks/update`, and returns the answers. The
 * tool still runs from the start on every continuation, as it does
 * inline.
 *
 * One instance per call, holding that call's answers and nothing else.
 */
final class Elicitation
{
    /** @var array<string, array<string, mixed>> the answers this run has used, by key, as checked */
    private array $used = [];

    /**
     * @param array<string, mixed> $answers the call's answers by key, still
     *        as the client sent them
     * @param (Closure(non-empty-array<string, ElicitationRequest>): array<string, mixed>)|null $ask
     *        obtains the answers to keys the call has none for, by key, as
     *        the client sent them; without it, the call stops to ask
     */
    public function __construct(
        private readonly array $answers = [],
        private readonly ?Closure $ask = null,
    ) {}

    /**
     * The user's answer to $message under $key, checked against
     * $requestedSchema: a flat object whose properties are strings,
     * numbers, integers, booleans or enums; `['type' => 'object',
     * 'properties' => []]` asks for approval alone. Check
     * {@see ElicitationResponse::accepted()} before acting: the user can
     * decline or cancel.
     *
     * $key names this question across the call's rounds, so it must be
     * the same on every run and unique within the call.
     *
     * @param array<string, mixed> $requestedSchema
     * @throws ElicitationInterrupt when the answer is still to be asked
     *     for, or does not match the schema; let it propagate
     * @throws InvalidArgumentException when $requestedSchema is outside the
     *     subset an elicitation may carry
     */
    public function elicit(string $key, string $message, array $requestedSchema): ElicitationResponse
    {
        // @phpstan-ignore offsetAccess.notFound (elicitAll() answers every key it is asked, or throws)
        return $this->elicitAll([$key => new ElicitationRequest($message, $requestedSchema)])[$key];
    }

    /**
     * The user's answers to several questions asked at once, keyed as
     * $requests is, each checked against its own request as elicit()
     * checks one. A client may answer them together or some at a time:
     * the call stops until every key is answered, asking each round only
     * for the keys still unanswered, so a tool asks once for what it
     * would otherwise ask over several rounds.
     *
     * Each key follows elicit()'s rule: the same on every run, and unique
     * within the call, across every elicit() and elicitAll().
     *
     * @param array<string, ElicitationRequest> $requests
     * @return array<string, ElicitationResponse>
     * @throws ElicitationInterrupt when an answer is still to be asked for,
     *     or does not match its request; let it propagate
     */
    public function elicitAll(array $requests): array
    {
        if ($requests === []) {
            throw new InvalidArgumentException('elicitAll() needs at least one question.');
        }

        $responses = [];
        $missing = [];

        foreach ($requests as $key => $request) {
            // @phpstan-ignore cast.useless (PHP stores a numeric-string key such as "42" as an int)
            $key = (string) $key;

            if (array_key_exists($key, $this->answers)) {
                $responses[$key] = $this->check($key, $request, $this->answers[$key]);
            } else {
                $missing[$key] = $request;
            }
        }

        if ($missing !== []) {
            if ($this->ask === null) {
                throw ElicitationInterrupt::inputRequired($missing, $this->used);
            }

            $asked = ($this->ask)($missing);

            foreach ($missing as $key => $request) {
                $responses[$key] = $this->check($key, $request, $asked[$key] ?? null);
            }
        }

        $ordered = [];

        foreach (array_keys($requests) as $key) {
            // @phpstan-ignore offsetAccess.notFound (every requested key was answered above, or the call threw)
            $ordered[$key] = $responses[$key];
        }

        return $ordered;
    }

    /**
     * @throws ElicitationInterrupt when $answer does not match $request
     */
    private function check(string $key, ElicitationRequest $request, mixed $answer): ElicitationResponse
    {
        try {
            $response = ElicitationResponse::fromWire($answer, $request, $key);
        } catch (JsonRpcException $refusal) {
            throw ElicitationInterrupt::invalidAnswer($refusal);
        }

        // Kept as checked rather than as sent, so a later round's state
        // carries the answer and nothing else the client added to it.
        $this->used[$key] = [
            'action' => $response->action->value,
            ...($response->accepted() ? ['content' => (object) $response->content] : []),
        ];

        return $response;
    }
}
