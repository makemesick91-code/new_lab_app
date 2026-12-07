<?php

declare(strict_types=1);

namespace App\Support\Logging;

use App\Support\Queue\FailedJobExceptionSanitizer;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Throwable;

/**
 * R2-2 LOG-A G1 (68ma §3.1, AC-R22-28) — in a `queue:work` process, every
 * Throwable in a log record's context (depth ≤ 5) is replaced by the value-free
 * R2-2 descriptor, and a record that carries an exception gets the descriptor's
 * first line as its message. Level and record count are unchanged.
 *
 * Outside a worker process this is a no-op. REM-2b
 * (RedactDatabaseErrorsProcessor) still runs on every record afterwards: the tap
 * pushes REM-2b first and this processor second, and Monolog runs processors
 * last-pushed-first.
 *
 * On any internal failure the record becomes a fixed WITHHELD line with an
 * empty context and extra: the raw record is never written.
 */
final class RedactQueueWorkerExceptionsProcessor implements ProcessorInterface
{
    public const WITHHELD = 'A queue worker log record carrying an exception could not be described and was withheld (R2-2 LOG-A).';

    private const MAX_DEPTH = 5;

    public function __construct(private readonly FailedJobExceptionSanitizer $sanitizer) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        if (! QueueWorkerProcess::active()) {
            return $record;
        }

        try {
            $summary = null;
            $context = $this->context($record->context, 0, $summary);

            if ($summary === null) {
                return $record;
            }

            $exception = $record->context['exception'] ?? null;
            $message = $exception instanceof Throwable ? $context['exception']['summary'] : $record->message;

            return $record->with(message: $message, context: $context);
        } catch (Throwable) {
            return $record->with(message: self::WITHHELD, context: [], extra: []);
        }
    }

    /**
     * @param  array<mixed>  $values
     * @return array<mixed>
     */
    private function context(array $values, int $depth, ?string &$summary): array
    {
        foreach ($values as $key => $value) {
            if ($value instanceof Throwable) {
                $descriptor = $this->sanitizer->descriptor($value);
                $values[$key] = $descriptor;
                $summary ??= $descriptor['summary'];
            } elseif (is_array($value) && $depth < self::MAX_DEPTH) {
                $values[$key] = $this->context($value, $depth + 1, $summary);
            }
        }

        return $values;
    }
}
