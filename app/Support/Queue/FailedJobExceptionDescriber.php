<?php

declare(strict_types=1);

namespace App\Support\Queue;

use Throwable;

/**
 * R2-2 — the value-free description of a failed job's exception that is stored in
 * `failed_jobs.exception`. Implementations must never return raw exception text.
 */
interface FailedJobExceptionDescriber
{
    public function describe(Throwable $exception): string;
}
