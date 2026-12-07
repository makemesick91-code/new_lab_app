<?php

declare(strict_types=1);

namespace App\Support\Logging;

use App\Support\Queue\FailedJobExceptionSanitizer;
use Illuminate\Log\Logger;
use Monolog\Logger as Monolog;

/**
 * DMS-SPN4-READY-PILOT-1 G6 / REM-2b — the logging `tap` every writing channel in
 * config/logging.php carries. A stack channel merges its members' processors, so
 * tapping each member covers the stack too.
 *
 * R2-2 LOG-A — the worker log processor is pushed SECOND. Monolog runs
 * processors last-pushed-first, so in a `queue:work` process it replaces
 * Throwables with value-free descriptors first, and REM-2b still runs on every
 * record afterwards. Outside a worker the LOG-A processor is a no-op.
 */
final class RedactDatabaseErrors
{
    public function __construct(
        private readonly DatabaseErrorLogSanitizer $sanitizer,
        private readonly FailedJobExceptionSanitizer $failedJobSanitizer,
    ) {}

    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();

        if ($monolog instanceof Monolog) {
            $monolog->pushProcessor(new RedactDatabaseErrorsProcessor($this->sanitizer));
            $monolog->pushProcessor(new RedactQueueWorkerExceptionsProcessor($this->failedJobSanitizer));
        }
    }
}
