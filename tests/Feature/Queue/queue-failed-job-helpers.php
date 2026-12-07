<?php

declare(strict_types=1);

/*
| R2-2 (OD-R22-DESIGN-1 rev.1, OD-R22-IMPL-1) — shared helpers for the four
| QueueFailedJob* suites. Helper prefix `qfj`. Synthetic data only: every value
| below is a fixture shape (9971…, UJI …), not a record.
*/

use App\Modules\LegacyOdontogram\Models\LegacyOdontogramImport;
use App\Modules\LegacyRme\Interfaces\LegacyRmePdfInspectorInterface;
use App\Modules\LegacyRme\Interfaces\LegacyRmePdfRasterizerInterface;
use App\Modules\LegacyRme\Models\LegacyRmeImport;
use App\Modules\LegacyRme\Services\LegacyRmeImportService;
use App\Modules\LegacyRme\Services\Pdf\FakeLegacyRmePdfInspector;
use App\Modules\LegacyRme\Services\Pdf\FakeLegacyRmePdfRasterizer;
use App\Support\Logging\QueueWorkerProcess;
use App\Support\Queue\Diagnostics\DescriptorReason;
use App\Support\Queue\FailedJobExceptionSanitizer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

const QFJ_NIK = '9971010101900021';

const QFJ_NIK_HEAD = '99710101019';

const QFJ_NAME = 'UJI Pasien Sintetis';

const QFJ_MRN = 'DG-UJI-2026-9971';

const QFJ_DATE = '1971-01-09';

const QFJ_EMAIL = 'uji9971@example.test';

const QFJ_FREE_TEXT = 'pasien UJI datang dengan keluhan sintetis';

const QFJ_STORAGE_PATH = 'storage/app/private/imports/UJI-9971-arsip.pdf';

/** @return list<string> */
function qfjSyntheticValues(): array
{
    return [QFJ_NIK, QFJ_NIK_HEAD, QFJ_NAME, QFJ_MRN, QFJ_DATE, QFJ_EMAIL, QFJ_FREE_TEXT, QFJ_STORAGE_PATH, 'UJI-9971'];
}

function qfjAssertNoValues(string $text): void
{
    expect($text)->not->toBe('');
    foreach (qfjSyntheticValues() as $value) {
        expect($text)->not->toContain($value);
    }
    foreach (['Failing row contains', '(Connection:', 'DETAIL', 'Key (', 'Host:', 'Port:', 'Database:', "\0"] as $marker) {
        expect($text)->not->toContain($marker);
    }
}

function qfjSanitizer(): FailedJobExceptionSanitizer
{
    return app(FailedJobExceptionSanitizer::class);
}

function qfjIsPg(): bool
{
    return DB::getDriverName() === 'pgsql';
}

/** PG16-marked cases count only from a PostgreSQL 16 run (CG-20): skip, never pass, elsewhere. */
function qfjRequirePg16(): void
{
    if (! qfjIsPg()) {
        test()->markTestSkipped('PostgreSQL 16 required (CG-20): reported NOT RUN on this driver.');
    }
    $version = (string) DB::selectOne('show server_version')->server_version;
    if (! str_starts_with($version, '16.')) {
        test()->markTestSkipped('PostgreSQL 16 required (CG-20); server is '.$version.'.');
    }
}

/** Runs $statement inside a savepoint and returns the QueryException it raised. */
function qfjQueryException(callable $statement): QueryException
{
    try {
        DB::transaction(fn () => $statement());
    } catch (QueryException $exception) {
        return $exception;
    }

    throw new RuntimeException('The probe statement did not fail.');
}

/** Creates the synthetic probe table (rolled back with the test transaction). */
function qfjProbeTable(): void
{
    DB::statement('CREATE TABLE uji_r22_probe (id bigserial PRIMARY KEY, nik varchar(16) NOT NULL, name varchar(40) NOT NULL, '
        .'CONSTRAINT uji_r22_probe_nik_unique UNIQUE (nik), CONSTRAINT uji_r22_probe_nik_width CHECK (char_length(nik) = 16))');
}

/** A synthetic legacy RME import at QUEUED whose job is on the database queue. */
function qfjLegacyRmeQueuedImport(): LegacyRmeImport
{
    seedAccessControl();
    legacyRmeArchiveFlag(true);
    Storage::fake('legacy_rme_private');
    config(['legacy_rme.processing.tries' => 1]);
    app()->instance(LegacyRmePdfInspectorInterface::class, (new FakeLegacyRmePdfInspector)->withPages(1));
    app()->instance(LegacyRmePdfRasterizerInterface::class, (new FakeLegacyRmePdfRasterizer)->withPages(1));

    $patient = legacyRmeArchivablePatient(['date_of_birth' => '1990-01-01', 'name' => QFJ_NAME]);
    legacyRmeNativeVisit($patient, '2022-03-10');

    return app(LegacyRmeImportService::class)->createFromUpload(
        $patient,
        '2020-05-01',
        $patient->medical_record_number,
        null,
        legacyRmePdfUpload('UJI-9971-arsip.pdf', 1),
        superAdmin(),
    );
}

/** A synthetic legacy odontogram import at QUEUED whose job is on the database queue. */
function qfjLegacyOdontogramQueuedImport(): LegacyOdontogramImport
{
    require_once base_path('tests/Feature/LegacyOdontogram/helpers.php');
    seedAccessControl();
    lodoFlag(true);
    Storage::fake('legacy_odontogram_private');
    config(['legacy_odontogram.processing.tries' => 1]);
    app()->instance(LegacyRmePdfInspectorInterface::class, (new FakeLegacyRmePdfInspector)->withPages(1));
    app()->instance(LegacyRmePdfRasterizerInterface::class, (new FakeLegacyRmePdfRasterizer)->withPages(1));

    $patient = lodoPatient(['date_of_birth' => '1990-01-01', 'name' => QFJ_NAME]);
    lodoNativeOdontogram($patient, '2022-03-10');

    return lodoStageImport($patient, '2019-06-01', lodoOperator(), 1);
}

/**
 * One worker attempt, the way production runs it (queue:work --once).
 *
 * Under runningUnitTests() the console kernel does not re-route Symfony's
 * command events, so CommandStarting never fires for Artisan::call(). The flag
 * the production listener sets is therefore set here explicitly; the listener
 * itself is pinned separately (T28 listener case).
 */
function qfjRunWorker(string $queue): int
{
    QueueWorkerProcess::mark();
    $status = Artisan::call('queue:work', [
        'connection' => 'database',
        '--once' => true,
        '--queue' => $queue,
        '--tries' => 1,
        '--sleep' => 0,
    ]);
    QueueWorkerProcess::reset();

    return $status;
}

/** @return object|null */
function qfjFailedRow()
{
    return DB::table('failed_jobs')->orderByDesc('id')->first();
}

/**
 * Grammar G (68m4 §2.2) and the AC-R22-25 bounds. Returns the violations.
 *
 * @return list<string>
 */
function qfjGrammarErrors(string $text): array
{
    $errors = [];
    $class = '(?:[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*|\[anonymous-class\]|\[invalid-class\]|\[unknown\])';
    $category = '(?:'.implode('|', FailedJobExceptionSanitizer::CATEGORIES).')';
    $path = '(?:(?:app|bootstrap|config|database|routes|vendor)\/[A-Za-z0-9_.\/-]{1,240}\.php|\[outside-repo\]|\[compiled-view\]|\[internal\])';
    $ident = '[a-z_][a-z0-9_]{0,62}';
    $reason = '(?:'.implode('|', DescriptorReason::ALL).')';
    $call = '(?:'.$class.'(?:->|::))?(?:[A-Za-z_][A-Za-z0-9_]{0,127}|\{closure\}|\[fn\])';

    if (strlen($text) > FailedJobExceptionSanitizer::MAX_BYTES) {
        $errors[] = 'total size';
    }

    $lines = explode("\n", $text);
    foreach ($lines as $i => $line) {
        if (strlen($line) > FailedJobExceptionSanitizer::MAX_LINE_BYTES) {
            $errors[] = 'line '.$i.' too long';
        }
    }

    if (count($lines) === 1 && preg_match('/^\[R2-2 v2\] '.$class.' WITHHELD_SANITISER_FAILED$/', $lines[0]) === 1) {
        return $errors;
    }

    $values = [
        'class' => $class,
        'category' => $category,
        'at' => $path.':[0-9]{1,6}',
        'sqlstate' => '[0-9A-Z]{5}',
        'driver_code' => '[0-9]{1,5}',
        'connection' => '[a-z_][a-z0-9_]{0,31}',
        'binding_count' => '[0-9]{1,5}',
        'statement_type' => '[A-Z]{2,16}',
        'tables' => $ident.'(?:, '.$ident.'){0,7}',
        'sql_template' => '[\x20-\x7E]{1,1500}',
        'pg_ids' => '(?:relation|column|constraint|type|length)=[a-z0-9_]{1,63}(?: (?:relation|column|constraint|type|length)=[a-z0-9_]{1,63}){0,5}',
        'template' => 'M[1-6]',
        'param.job' => $class,
        'param.model' => $class,
        'param.parent_class' => $class,
        'param.id_count' => '[0-9]{1,5}',
        'param.failure_code' => '[A-Z][A-Z0-9_]{0,63}',
        'param.severity' => 'E_[A-Z_]{1,20}',
    ];

    $patterns = [
        'L0' => '/^\[R2-2 v2\] '.$class.' '.$category.'(?: sqlstate=[0-9A-Z]{5})?$/',
        'L1' => '/^format: r22-v2$/',
        'L2' => '/^fingerprint: [0-9a-f]{64}$/',
    ];
    foreach (['L0', 'L1', 'L2'] as $index => $name) {
        if (preg_match($patterns[$name], $lines[$index] ?? '') !== 1) {
            $errors[] = $name.' mismatch';
        }
    }

    $last = $lines[count($lines) - 1];
    if (preg_match('/^chain: levels=[1-5] truncated=(?:yes|no)$/', $last) !== 1) {
        $errors[] = 'L7 mismatch';
    }

    $level = -1;
    $inFrames = false;
    for ($i = 3; $i < count($lines) - 1; $i++) {
        $line = $lines[$i];
        if (preg_match('/^level ([0-4]):$/', $line, $m) === 1) {
            $level = (int) $m[1];
            $inFrames = false;

            continue;
        }
        if ($line === '  frames:') {
            if ($level !== 0) {
                $errors[] = 'frames outside level 0';
            }
            $inFrames = true;

            continue;
        }
        if ($inFrames && preg_match('/^    #[0-9]{2} '.$path.':[0-9]{1,6}(?: '.$call.')?$/', $line) === 1) {
            continue;
        }
        if (preg_match('/^  omitted: [a-z_.]{1,40}\('.$reason.'\)(?:, [a-z_.]{1,40}\('.$reason.'\))*$/', $line) === 1) {
            continue;
        }
        if (preg_match('/^  ([a-z_.]{1,48}): (.*)$/', $line, $m) === 1 && isset($values[$m[1]])
            && preg_match('/^'.$values[$m[1]].'$/', $m[2]) === 1) {
            continue;
        }
        $errors[] = 'line '.$i.' not in grammar G';
    }

    return $errors;
}

function qfjAssertGrammar(string $text): void
{
    expect(qfjGrammarErrors($text))->toBe([]);
}

/** A queued test job (not an EnterpriseQueueJob; lives in tests only). */
final class QfjThrowingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public string $mode = 'nondb')
    {
        $this->onConnection('database');
        $this->onQueue('qfj-test');
    }

    public function handle(): void
    {
        if ($this->mode === 'db') {
            // In a savepoint, so the PostgreSQL error does not abort the test transaction.
            DB::transaction(fn () => DB::insert('insert into uji_r22_probe (nik, name) values (?, ?)', ['997101010190002', QFJ_NAME]));
        }

        throw new RuntimeException('NIK '.QFJ_NIK.' nama '.QFJ_NAME.' RM '.QFJ_MRN.' lahir '.QFJ_DATE.' '.QFJ_EMAIL.' '.QFJ_STORAGE_PATH);
    }
}
