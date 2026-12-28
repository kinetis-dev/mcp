<?php

declare(strict_types=1);

namespace Kinetis\Mcp\Tests\Fixtures;

use DateTimeImmutable;
use Kinetis\Http\CurrentUserInterface;
use Kinetis\Mcp\McpTaskRunner;
use Kinetis\McpProtocol\Task;
use Kinetis\McpProtocol\TaskStatus;
use stdClass;
use Throwable;

/**
 * A task runner that keeps each started task in memory as working, owned
 * by the id of the user who started it, and records what it was asked.
 * Every call throws $failure instead when it is set.
 */
final class InMemoryTaskRunner implements McpTaskRunner
{
    /** @var array<string, array{tool: string, arguments: stdClass, owner: string|int|null, canElicit: bool}> */
    public array $started = [];

    /** @var list<array{string, stdClass}> */
    public array $updates = [];

    /** @var list<string> */
    public array $cancelled = [];

    public ?Throwable $failure = null;

    #[\Override]
    public function start(string $tool, stdClass $arguments, ?CurrentUserInterface $user, bool $canElicit): Task
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        $id = 'task-' . (\count($this->started) + 1);
        $this->started[$id] = ['tool' => $tool, 'arguments' => $arguments, 'owner' => $user?->id(), 'canElicit' => $canElicit];

        return self::task($id);
    }

    #[\Override]
    public function find(string $taskId, ?CurrentUserInterface $user): ?Task
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->owns($taskId, $user) ? self::task($taskId) : null;
    }

    #[\Override]
    public function update(string $taskId, ?CurrentUserInterface $user, stdClass $inputResponses): bool
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        if (!$this->owns($taskId, $user)) {
            return false;
        }

        $this->updates[] = [$taskId, $inputResponses];

        return true;
    }

    #[\Override]
    public function cancel(string $taskId, ?CurrentUserInterface $user): bool
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        if (!$this->owns($taskId, $user)) {
            return false;
        }

        $this->cancelled[] = $taskId;

        return true;
    }

    private function owns(string $taskId, ?CurrentUserInterface $user): bool
    {
        return isset($this->started[$taskId]) && $this->started[$taskId]['owner'] === $user?->id();
    }

    private static function task(string $id): Task
    {
        $at = new DateTimeImmutable('2026-12-28T10:00:00Z');

        return new Task($id, TaskStatus::Working, $at, $at, 86_400_000);
    }
}
