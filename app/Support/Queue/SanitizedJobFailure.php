<?php

declare(strict_types=1);

namespace App\Support\Queue;

use RuntimeException;

/**
 * R2-2 — the carrier handed to the inner failed-job provider in place of the
 * original exception. The provider stores `(string) $exception`, so this
 * class's __toString() returns the value-free descriptor and nothing else.
 *
 * Only `failed_jobs.exception` sees this object: `JobFailed` listeners and the
 * job's own failed() handler still receive the original exception.
 */
final class SanitizedJobFailure extends RuntimeException
{
    public function __construct(private readonly string $descriptor)
    {
        parent::__construct((string) strtok($descriptor, "\n"));
    }

    public function descriptor(): string
    {
        return $this->descriptor;
    }

    public function __toString(): string
    {
        return $this->descriptor;
    }
}
