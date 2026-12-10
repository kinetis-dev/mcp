<?php

declare(strict_types=1);

namespace Kinetis\Mcp\Tests\Fixtures;

/**
 * What a streamed {@see StreamingProgressController} call did, in order,
 * how many frames the test's writer had taken meanwhile, and the
 * Fiber the tool ran in.
 */
final class StreamingProgressRecorder
{
    /** @var list<string> */
    public static array $steps = [];

    public static int $writes = 0;

    public static ?\Fiber $toolFiber = null;

    public static function reset(): void
    {
        self::$steps = [];
        self::$writes = 0;
        self::$toolFiber = null;
    }
}
