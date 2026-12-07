<?php

declare(strict_types=1);

namespace App\Support\Queue;

use DateTimeInterface;
use Illuminate\Queue\Failed\CountableFailedJobProvider;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Queue\Failed\PrunableFailedJobProvider;
use Throwable;

/**
 * R2-2 design A (68lu §3.2, OD-R22-DESIGN-1 rev.1) — the `queue.failer`
 * decorator. It changes only what is STORED in `failed_jobs.exception`:
 *
 *  - the payload is passed through as the same string, byte-identical;
 *  - the inner provider (database-uuids) still writes exactly one row;
 *  - ids/all/find/forget/flush/count/prune delegate unchanged, so queue:failed,
 *    queue:retry, queue:forget and queue:prune-failed behave as before.
 *
 * If describing the exception throws (it should not), the fixed WITHHELD line is
 * stored instead: the raw exception text never reaches the row. If the inner
 * provider's insert throws, that propagates unchanged, as it did before.
 */
final class SanitizingFailedJobProvider implements CountableFailedJobProvider, FailedJobProviderInterface, PrunableFailedJobProvider
{
    public function __construct(
        private readonly FailedJobProviderInterface $inner,
        private readonly FailedJobExceptionDescriber $describer,
    ) {}

    public function inner(): FailedJobProviderInterface
    {
        return $this->inner;
    }

    public function log($connection, $queue, $payload, $exception)
    {
        try {
            $descriptor = $this->describer->describe($exception);
        } catch (Throwable) {
            $descriptor = FailedJobExceptionSanitizer::withheld($exception);
        }

        return $this->inner->log($connection, $queue, $payload, new SanitizedJobFailure($descriptor));
    }

    public function ids($queue = null)
    {
        return $this->inner->ids($queue);
    }

    public function all()
    {
        return $this->inner->all();
    }

    public function find($id)
    {
        return $this->inner->find($id);
    }

    public function forget($id)
    {
        return $this->inner->forget($id);
    }

    public function flush($hours = null)
    {
        $this->inner->flush($hours);
    }

    public function count($connection = null, $queue = null)
    {
        return $this->inner instanceof CountableFailedJobProvider ? $this->inner->count($connection, $queue) : count($this->inner->all());
    }

    public function prune(DateTimeInterface $before)
    {
        return $this->inner instanceof PrunableFailedJobProvider ? $this->inner->prune($before) : 0;
    }
}
