<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| R2-2 LOG-A (68ma §3, AC-R22-28) — worker log records carry no exception
| message, no raw legacy `message` field and no process stderr text
|--------------------------------------------------------------------------
|
| T28 (G1) and T29 (G2, G3). These read what Monolog actually WROTE to a
| temporary `single` channel file (removed afterwards). Synthetic data only.
*/

use App\Modules\LegacyRme\Interfaces\LegacyRmePdfRasterizerInterface;
use App\Modules\LegacyRme\Services\LegacyRmeImportProcessingService;
use App\Modules\LegacyRme\Support\LegacyRmeProcessRunner;
use App\Modules\LegacyRme\Support\LegacyRmeRasterizationResult;
use App\Support\Logging\QueueWorkerProcess;
use App\Support\Logging\RedactDatabaseErrorsProcessor;
use App\Support\Logging\RedactQueueWorkerExceptionsProcessor;
use App\Support\Queue\FailedJobExceptionSanitizer;
use Illuminate\Console\Events\CommandStarting;
use Monolog\Level;
use Monolog\LogRecord;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

require_once __DIR__.'/queue-failed-job-helpers.php';

beforeEach(function (): void {
    QueueWorkerProcess::reset();
    config(['queue.default' => 'database']);
    $this->qfjlLog = (string) tempnam(sys_get_temp_dir(), 'qfjl-');
    config(['logging.default' => 'single', 'logging.channels.single.path' => $this->qfjlLog, 'logging.channels.single.level' => 'debug']);
    app('log')->forgetChannel('single');
});

afterEach(function (): void {
    QueueWorkerProcess::reset();
    app('log')->forgetChannel('single');
    if (is_file($this->qfjlLog)) {
        unlink($this->qfjlLog);
    }
});

function qfjlWritten(): string
{
    return (string) file_get_contents(test()->qfjlLog);
}

it('T28 the CommandStarting listener sets the worker flag for queue:work only', function (): void {
    event(new CommandStarting('queue:failed', new ArrayInput([]), new NullOutput));
    expect(QueueWorkerProcess::active())->toBeFalse();

    event(new CommandStarting('queue:work', new ArrayInput([]), new NullOutput));
    expect(QueueWorkerProcess::active())->toBeTrue();
});

it('T28 a worker non-DB failure is written as the descriptor only, one ERROR record', function (): void {
    qfjRequirePg16();
    QfjThrowingJob::dispatch('nondb');
    qfjRunWorker('qfj-test');

    $written = qfjlWritten();
    qfjAssertNoValues($written);
    expect(substr_count($written, '.ERROR:'))->toBe(1)
        ->and($written)->toContain('[R2-2 v2] RuntimeException MESSAGE_WITHHELD')
        ->and($written)->toContain('r22-v2');
});

it('T28 a worker DB failure is written as the descriptor and REM-2b still applies', function (): void {
    qfjRequirePg16();
    qfjProbeTable();
    QfjThrowingJob::dispatch('db');
    qfjRunWorker('qfj-test');

    $written = qfjlWritten();
    qfjAssertNoValues($written);
    expect(substr_count($written, '.ERROR:'))->toBe(1);
});

it('T28 the same exception logged outside a worker process is unchanged by LOG-A', function (): void {
    $e = new RuntimeException('outside worker UJI marker');
    report($e);

    $written = qfjlWritten();
    expect($written)->toContain('outside worker UJI marker')
        ->and($written)->not->toContain('[R2-2 v2]');
});

it('T28 REM-2b runs after LOG-A on every record (processor order in the tap)', function (): void {
    $monolog = app('log')->channel('single')->getLogger();
    $classes = array_map(fn ($p) => $p::class, $monolog->getProcessors());

    // Monolog stores processors last-pushed-first: LOG-A runs first, REM-2b after it.
    expect(array_search(RedactQueueWorkerExceptionsProcessor::class, $classes, true))
        ->toBeLessThan(array_search(RedactDatabaseErrorsProcessor::class, $classes, true));
});

it('T28 a processor that cannot describe fails closed to the fixed WITHHELD line', function (): void {
    QueueWorkerProcess::mark();
    $processor = new RedactQueueWorkerExceptionsProcessor(qfjSanitizer());
    // A sanitiser whose dependencies are not initialised throws on use.
    $record = new LogRecord(new DateTimeImmutable, 'testing', Level::Error, 'raw '.QFJ_NIK, ['exception' => new RuntimeException('x')]);
    $failing = new RedactQueueWorkerExceptionsProcessor((new ReflectionClass(FailedJobExceptionSanitizer::class))->newInstanceWithoutConstructor());
    $result = $failing($record);

    expect($result->message)->toBe(RedactQueueWorkerExceptionsProcessor::WITHHELD)
        ->and($result->context)->toBe([])
        ->and($result->extra)->toBe([]);
    expect($processor($record)->message)->toStartWith('[R2-2 v2] RuntimeException');
});

it('T29 the legacy processing_failed record has category/template/at/fingerprint and no raw message', function (): void {
    qfjRequirePg16();
    $import = qfjLegacyRmeQueuedImport();
    app()->instance(LegacyRmePdfRasterizerInterface::class, new class implements LegacyRmePdfRasterizerInterface
    {
        public function rasterize(string $sourceAbsolutePath, string $temporaryOutputDirectory, int $dpi): LegacyRmeRasterizationResult
        {
            throw new RuntimeException('cannot write '.QFJ_STORAGE_PATH.' for '.QFJ_NAME);
        }
    });

    app(LegacyRmeImportProcessingService::class)->process((int) $import->getKey());

    $written = qfjlWritten();
    $line = collect(explode("\n", $written))->first(fn ($l) => str_contains($l, 'legacy_rme.processing_failed'));
    expect($line)->not->toBeNull()
        ->and($line)->toContain('"category":"MESSAGE_WITHHELD"')
        ->and($line)->toContain('"template":"NONE"')
        ->and($line)->toContain('"at":')
        ->and($line)->toContain('"fingerprint":')
        ->and($line)->not->toContain('"message"');
    qfjAssertNoValues($written);
});

it('T29 the process runner logs stderr size, lines and a prefix class, never the stderr text', function (): void {
    $script = sys_get_temp_dir().'/qfjl-'.bin2hex(random_bytes(4)).'.sh';
    file_put_contents($script, "#!/bin/sh\necho \"I/O Error: Couldn't open file '/srv/".QFJ_STORAGE_PATH."'\" 1>&2\necho second line 1>&2\nexit 1\n");
    chmod($script, 0700);

    try {
        (new LegacyRmeProcessRunner)->run([$script]);
    } finally {
        @unlink($script);
    }

    $written = qfjlWritten();
    $line = collect(explode("\n", $written))->first(fn ($l) => str_contains($l, 'legacy_rme.process_failed'));
    expect($line)->not->toBeNull()
        ->and($line)->toContain('"stderr_class":"S3"')
        ->and($line)->toContain('"stderr_lines":2')
        ->and($line)->toContain('"stderr_bytes":')
        ->and($line)->not->toContain('"stderr":');
    qfjAssertNoValues($written);
});

it('T29 an unrecognised stderr line is logged as UNCLASSIFIED with sizes only, no part of its text', function (): void {
    // 68nh L1: the classified branch alone left mutant M9 (UNCLASSIFIED carrying the
    // first stderr bytes) alive. This line matches no registry prefix and puts a
    // synthetic NIK and a synthetic path inside its first 40 bytes.
    $stderrLine = QFJ_NIK.' cannot open /srv/'.QFJ_STORAGE_PATH;
    $script = sys_get_temp_dir().'/qfjl-'.bin2hex(random_bytes(4)).'.sh';
    file_put_contents($script, "#!/bin/sh\necho \"".$stderrLine."\" 1>&2\nexit 1\n");
    chmod($script, 0700);

    try {
        (new LegacyRmeProcessRunner)->run([$script]);
    } finally {
        @unlink($script);
    }

    $written = qfjlWritten();
    $line = collect(explode("\n", $written))->first(fn ($l) => str_contains($l, 'legacy_rme.process_failed'));
    expect($line)->not->toBeNull()
        ->and($line)->toContain('"stderr_class":"UNCLASSIFIED"')
        ->and($line)->toContain('"stderr_lines":1')
        ->and($line)->toContain('"stderr_bytes":'.(strlen($stderrLine) + 1))
        ->and($line)->not->toContain('"stderr":')
        ->and($line)->not->toContain('cannot open')
        ->and($line)->not->toContain('/srv/');
    qfjAssertNoValues($written);
});
