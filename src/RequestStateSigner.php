<?php

declare(strict_types=1);

namespace Kinetis\Mcp;

use Closure;
use JsonException;
use Kinetis\McpProtocol\Exception\JsonRpcException;
use stdClass;

/**
 * Issues and verifies the `requestState` an elicitation round hands the
 * client: a signed record of which call asked, for whom, until when, and
 * the answers gathered in earlier rounds.
 *
 * The state passes through the client, so it is attacker-controlled input
 * on its way back. It is signed with HMAC-SHA256 under `MCP_STATE_KEY` and
 * not encrypted: everything in it is either the client's own answers or a
 * digest, and nothing in it is secret. On receipt it must carry a valid
 * signature, be unexpired, and name the same tool, the same arguments and
 * the same caller as the retry presenting it, or the retry is refused.
 * A key shorter than {@see MIN_KEY_BYTES} counts as none, and without a
 * key no state is issued or accepted at all.
 *
 * Verification does not make a state single-use: a client may present the
 * same state again until it expires. A tool that acts on an approval must
 * therefore be idempotent on its arguments.
 *
 * Immutable and request-neutral: the key and the clock are the only state,
 * so one instance serves every call in a persistent worker.
 */
final readonly class RequestStateSigner
{
    /** How long an issued state stays valid. */
    public const int TTL_SECONDS = 600;

    /** How many times one call may ask for input before it is refused. */
    public const int MAX_ROUNDS = 8;

    /** The largest encoded state issued or accepted. */
    public const int MAX_BYTES = 16_384;

    /** The shortest `MCP_STATE_KEY` that counts as a key. */
    public const int MIN_KEY_BYTES = 32;

    private const int VERSION = 1;

    private const string CONTEXT = 'kinetis-mcp-request-state.';

    private ?string $key;

    /** @var Closure(): int */
    private Closure $now;

    /**
     * @param Closure(): int|null $now the current Unix time; the system
     *        clock when null
     */
    public function __construct(?string $key, ?Closure $now = null)
    {
        $this->key = $key !== null && strlen($key) >= self::MIN_KEY_BYTES ? $key : null;
        $this->now = $now ?? time(...);
    }

    public function configured(): bool
    {
        return $this->key !== null;
    }

    /**
     * A signed state for round $round of the call to $tool with
     * $argumentsDigest, by $principal, carrying the $answers already used
     * and the $pending keys the retry is to answer.
     *
     * @param array<string, mixed> $answers
     * @param list<string> $pending
     * @throws JsonRpcException -32602 past {@see MAX_ROUNDS} or
     *     {@see MAX_BYTES}, -32603 without a key
     */
    public function issue(
        string $tool,
        string $argumentsDigest,
        string $principal,
        int $round,
        array $answers,
        array $pending,
    ): string {
        $key = $this->key ?? throw JsonRpcException::internalError();

        if ($round > self::MAX_ROUNDS) {
            throw JsonRpcException::invalidParams('The call asked for input more than ' . self::MAX_ROUNDS . ' times.');
        }

        $body = self::encode(json_encode([
            'v' => self::VERSION,
            'tool' => $tool,
            'args' => $argumentsDigest,
            'sub' => $principal,
            'exp' => ($this->now)() + self::TTL_SECONDS,
            'nonce' => self::encode(random_bytes(16)),
            'round' => $round,
            'answers' => (object) $answers,
            'pending' => $pending,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $state = $body . '.' . self::encode(self::mac($key, $body));

        if (strlen($state) > self::MAX_BYTES) {
            throw JsonRpcException::invalidParams(
                'The answers gathered so far exceed the ' . self::MAX_BYTES . '-byte request state limit.',
            );
        }

        return $state;
    }

    /**
     * The round, the answers and the pending keys $state carries, once it
     * has been verified for this call.
     *
     * @return array{round: int, answers: array<string, mixed>, pending: list<string>}
     * @throws JsonRpcException -32602 for a state this call cannot accept,
     *     -32603 without a key
     */
    public function verify(string $state, string $tool, string $argumentsDigest, string $principal): array
    {
        $key = $this->key ?? throw JsonRpcException::internalError();

        if (strlen($state) > self::MAX_BYTES) {
            throw JsonRpcException::invalidParams('The "requestState" member exceeds ' . self::MAX_BYTES . ' bytes.');
        }

        $parts = explode('.', $state);
        $signature = count($parts) === 2 ? self::decode($parts[1]) : null;

        if ($signature === null || !hash_equals(self::mac($key, $parts[0]), $signature)) {
            throw self::rejected('failed verification');
        }

        $payload = self::payload($parts[0]);

        if ($payload->exp < ($this->now)()) {
            throw self::rejected('has expired');
        }

        if (!hash_equals($payload->sub, $principal)) {
            throw self::rejected('was issued to another caller');
        }

        if ($payload->tool !== $tool || !hash_equals($payload->args, $argumentsDigest)) {
            throw self::rejected('was issued for another call');
        }

        if ($payload->round < 1 || $payload->round > self::MAX_ROUNDS) {
            throw self::rejected('carries more rounds than a call may take');
        }

        /** @var array<string, mixed> $answers a JSON object's members */
        $answers = get_object_vars($payload->answers);

        return [
            'round' => $payload->round,
            'answers' => $answers,
            'pending' => $payload->pending,
        ];
    }

    /**
     * A signed body's payload. The signature already proves this server
     * wrote it, so a payload of any other shape is refused as unverified.
     *
     * @return object{exp: int, sub: string, tool: string, args: string, round: int, answers: stdClass, pending: list<string>}
     */
    private static function payload(string $body): object
    {
        $json = self::decode($body);

        try {
            $payload = $json === null ? null : json_decode($json, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $payload = null;
        }

        if (
            !$payload instanceof stdClass
            || ($payload->v ?? null) !== self::VERSION
            || !is_int($payload->exp ?? null)
            || !is_int($payload->round ?? null)
            || !is_string($payload->sub ?? null)
            || !is_string($payload->tool ?? null)
            || !is_string($payload->args ?? null)
            || !($payload->answers ?? null) instanceof stdClass
            || !is_array($payload->pending ?? null)
            || !array_is_list($payload->pending)
            || array_filter($payload->pending, is_string(...)) !== $payload->pending
        ) {
            throw self::rejected('failed verification');
        }

        /** @var object{exp: int, sub: string, tool: string, args: string, round: int, answers: stdClass, pending: list<string>} */
        return $payload; // @phpstan-ignore varTag.nativeType (the checks above prove the shape)
    }

    private static function rejected(string $reason): JsonRpcException
    {
        return JsonRpcException::invalidParams("The \"requestState\" member {$reason}.");
    }

    private static function mac(string $key, string $body): string
    {
        return hash_hmac('sha256', self::CONTEXT . $body, $key, true);
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $text): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/', $text) !== 1) {
            return null;
        }

        $bytes = base64_decode(strtr($text, '-_', '+/'), true);

        return $bytes === false ? null : $bytes;
    }
}
