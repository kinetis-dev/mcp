<?php

declare(strict_types=1);

namespace Kinetis\Mcp\Exception;

use Kinetis\McpProtocol\ElicitationRequest;
use Kinetis\McpProtocol\Exception\JsonRpcException;
use RuntimeException;

/**
 * Ends a tool call at {@see \Kinetis\Mcp\Elicitation::elicit()} or
 * elicitAll(): either the call needs answers the client has not given
 * yet, or an answer it gave does not match what was asked. Neither is a
 * tool failure, so a tool lets it propagate; `KinetisMcpApplication`
 * turns the first into an input-required result carrying every
 * unanswered request and the second into its -32602 error.
 *
 * Outside an MCP call (a tool invoked in process through `McpDispatcher`)
 * nobody can be asked, and the exception reaches the caller with a
 * message saying so.
 */
final class ElicitationInterrupt extends RuntimeException
{
    /**
     * @param array<string, ElicitationRequest> $requests the questions still
     *        to be answered, by key; empty for a refusal
     * @param array<string, mixed> $answers the answers the call had used
     *        before it stopped
     */
    private function __construct(
        string $message,
        public readonly array $requests,
        public readonly array $answers,
        public readonly ?JsonRpcException $refusal,
    ) {
        parent::__construct($message);
    }

    /**
     * @param non-empty-array<string, ElicitationRequest> $requests
     * @param array<string, mixed> $answers
     */
    public static function inputRequired(array $requests, array $answers): self
    {
        $keys = implode(', ', array_map(static fn (int|string $key): string => "\"{$key}\"", array_keys($requests)));

        return new self("The tool needs the user's answer to {$keys} before it can continue.", $requests, $answers, null);
    }

    public static function invalidAnswer(JsonRpcException $refusal): self
    {
        return new self($refusal->getMessage(), [], [], $refusal);
    }
}
