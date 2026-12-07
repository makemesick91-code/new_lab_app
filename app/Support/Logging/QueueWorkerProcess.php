<?php

declare(strict_types=1);

namespace App\Support\Logging;

/**
 * R2-2 LOG-A (68ma §3.1 G1) — a process-scoped flag that is set when this PHP
 * process is a `queue:work` worker. A worker process runs nothing else, so the
 * worker log processor is active for exactly the records a worker writes.
 */
final class QueueWorkerProcess
{
    private static bool $active = false;

    public static function mark(): void
    {
        self::$active = true;
    }

    public static function active(): bool
    {
        return self::$active;
    }

    /** Test seam: a test process must not keep the flag after its case. */
    public static function reset(): void
    {
        self::$active = false;
    }
}
