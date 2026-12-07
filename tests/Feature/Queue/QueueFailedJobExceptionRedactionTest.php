<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| R2-2 (OD-R22-DESIGN-1 rev.1, design A) — failed_jobs.exception is value-free
|--------------------------------------------------------------------------
|
| T1–T10 (68lu §3.4 as amended by 68m4/68ma) and T40 (68ma §5). The worker
| failure path is driven for real: the job is put on the `database` queue and
| one `queue:work --once` attempt runs it, so `queue.failer->log()` is called by
| the framework exactly as in production. Synthetic data only. PG16-marked cases
| skip (NOT RUN) on any other driver.
*/

use App\Modules\LabOrder\Interfaces\AuditLogRepositoryInterface;
use App\Modules\LabOrder\Models\AuditLog;
use App\Modules\LegacyOdontogram\Support\LegacyOdontogramImportStatus;
use App\Modules\LegacyRme\Interfaces\LegacyRmePdfRasterizerInterface;
use App\Modules\LegacyRme\Support\LegacyRmeImportStatus;
use App\Modules\LegacyRme\Support\LegacyRmePdfFailure;
use App\Modules\LegacyRme\Support\LegacyRmeRasterizationResult;
use App\Support\DeveloperConsole\DeveloperConsoleService;
use App\Support\Logging\QueueWorkerProcess;
use App\Support\Queue\FailedJobExceptionDescriber;
use App\Support\Queue\SanitizingFailedJobProvider;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Queue\Failed\CountableFailedJobProvider;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Queue\Failed\PrunableFailedJobProvider;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/queue-failed-job-helpers.php';

beforeEach(function (): void {
    QueueWorkerProcess::reset();
    config(['queue.default' => 'database', 'queue.failed.driver' => 'database-uuids']);
});

afterEach(function (): void {
    QueueWorkerProcess::reset();
});

/** Path PA: the claim() UPDATE of the import row violates a test-added CHECK. */
function qfjForceClaimCheckViolation(): void
{
    DB::statement("ALTER TABLE stg_rme_legacy_imports ADD CONSTRAINT uji_r22_claim_check CHECK (status <> 'PROCESSING') NOT VALID");
}

it('T1 a legacy import whose claim() hits a CHECK violation stores a value-free row (path PA)', function (): void {
    qfjRequirePg16();
    $import = qfjLegacyRmeQueuedImport();
    qfjForceClaimCheckViolation();

    $rawBody = (string) DB::table('jobs')->orderByDesc('id')->value('payload');
    qfjRunWorker((string) config('legacy_rme.processing.queue'));

    expect(DB::table('failed_jobs')->count())->toBe(1);
    $row = qfjFailedRow();
    $text = (string) $row->exception;

    qfjAssertNoValues($text);
    qfjAssertGrammar($text);
    expect($text)->toStartWith('[R2-2 v2] Illuminate\Database\QueryException DB_QUERY sqlstate=23514')
        ->and($text)->toContain('  sqlstate: 23514')
        ->and($text)->toContain('pg_ids: relation=stg_rme_legacy_imports')
        ->and($text)->toContain('binding_count: ')
        ->and($text)->toContain('tables: stg_rme_legacy_imports')
        ->and($text)->not->toContain((string) $import->original_filename)
        ->and((string) $row->payload)->toBe($rawBody);
});

it('T2 a unique violation (23505) and an invalid input (22P02) keep only registry identifiers and the type', function (): void {
    qfjRequirePg16();
    qfjProbeTable();
    DB::insert('insert into uji_r22_probe (nik, name) values (?, ?)', [QFJ_NIK, QFJ_NAME]);

    $unique = qfjQueryException(fn () => DB::insert('insert into uji_r22_probe (nik, name) values (?, ?)', [QFJ_NIK, QFJ_NAME]));
    $invalid = qfjQueryException(fn () => DB::select('select * from "users" where "id" = ?::bigint', [QFJ_MRN]));

    expect($unique->getMessage())->toContain(QFJ_NIK);
    $u = qfjSanitizer()->describe($unique);
    $i = qfjSanitizer()->describe($invalid);

    foreach ([$u, $i] as $text) {
        qfjAssertNoValues($text);
        qfjAssertGrammar($text);
    }
    expect($u)->toContain('sqlstate=23505')
        ->and($u)->toContain('omitted: tables(UNKNOWN_IDENTIFIER)')
        ->and($u)->toContain('pg_ids(UNKNOWN_IDENTIFIER)')
        ->and($i)->toContain('sqlstate=22P02')
        ->and($i)->toContain('pg_ids: type=bigint')
        ->and($i)->toContain('sql_template: select * from "users" where "id" = ?::bigint');
});

it('T3 a non-DB exception with a NIK, Nomor RM, date and e-mail stores no message text', function (): void {
    $text = qfjSanitizer()->describe(new RuntimeException('NIK '.QFJ_NIK.' RM '.QFJ_MRN.' lahir '.QFJ_DATE.' '.QFJ_EMAIL));

    qfjAssertNoValues($text);
    qfjAssertGrammar($text);
    expect($text)->toStartWith('[R2-2 v2] RuntimeException MESSAGE_WITHHELD')
        ->and($text)->toContain('  at: ')
        ->and($text)->toContain('omitted: message(NOT_ALLOWLISTED)');
});

it('T4 keeps the payload byte-equal, one row, and retry/forget/prune/count behaviour', function (): void {
    qfjRequirePg16();
    QfjThrowingJob::dispatch('nondb');
    $rawBody = (string) DB::table('jobs')->value('payload');

    qfjRunWorker('qfj-test');

    expect(DB::table('failed_jobs')->count())->toBe(1);
    $row = qfjFailedRow();
    expect((string) $row->payload)->toBe($rawBody)
        ->and(app('queue.failer')->count())->toBe(1)
        ->and(app('queue.failer')->ids())->toBe([$row->uuid])
        ->and(app('queue.failer')->find($row->uuid))->not->toBeNull();

    expect(Artisan::call('queue:retry', ['id' => [$row->uuid]]))->toBe(0);
    expect(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(1);

    qfjRunWorker('qfj-test');
    $again = qfjFailedRow();
    expect(DB::table('failed_jobs')->count())->toBe(1)
        ->and(Artisan::call('queue:forget', ['id' => $again->uuid]))->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);

    QfjThrowingJob::dispatch('nondb');
    qfjRunWorker('qfj-test');
    DB::table('failed_jobs')->update(['failed_at' => now()->subDays(30)]);
    expect(Artisan::call('queue:prune-failed', ['--hours' => 24]))->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('T5 a describer that throws still writes one row, as the fixed WITHHELD line', function (): void {
    qfjRequirePg16();
    $inner = app('queue.failer')->inner();
    app()->instance('queue.failer', new SanitizingFailedJobProvider($inner, new class implements FailedJobExceptionDescriber
    {
        public function describe(Throwable $exception): string
        {
            throw new LogicException('describer double failed '.QFJ_NIK);
        }
    }));

    QfjThrowingJob::dispatch('nondb');
    qfjRunWorker('qfj-test');

    $text = (string) qfjFailedRow()->exception;
    expect(DB::table('failed_jobs')->count())->toBe(1)
        ->and($text)->toBe('[R2-2 v2] RuntimeException WITHHELD_SANITISER_FAILED')
        ->and($text)->not->toContain(QFJ_NIK);
});

it('T6 the fingerprint is stable across two synthetic NIKs and differs by constraint', function (): void {
    qfjRequirePg16();
    qfjProbeTable();

    $a = qfjQueryException(fn () => DB::insert('insert into uji_r22_probe (nik, name) values (?, ?)', ['997101010190001', 'UJI A']));
    $b = qfjQueryException(fn () => DB::insert('insert into uji_r22_probe (nik, name) values (?, ?)', ['997101010190009', 'UJI B']));
    $c = qfjQueryException(fn () => DB::insert('insert into uji_r22_probe (nik, name) values (?, ?)', [QFJ_NIK, null]));

    $fingerprint = fn (string $text): string => (string) preg_replace('/^.*\nfingerprint: ([0-9a-f]{64})\n.*$/s', '$1', $text);
    expect($fingerprint(qfjSanitizer()->describe($a)))->toBe($fingerprint(qfjSanitizer()->describe($b)))
        ->and($fingerprint(qfjSanitizer()->describe($a)))->not->toBe($fingerprint(qfjSanitizer()->describe($c)));
});

it('T7 queue.failer is the decorator around DatabaseUuidFailedJobProvider and keeps Prunable/Countable', function (): void {
    $failer = app('queue.failer');

    expect($failer)->toBeInstanceOf(SanitizingFailedJobProvider::class)
        ->and($failer->inner())->toBeInstanceOf(DatabaseUuidFailedJobProvider::class)
        ->and($failer)->toBeInstanceOf(PrunableFailedJobProvider::class)
        ->and($failer)->toBeInstanceOf(CountableFailedJobProvider::class)
        ->and(config('queue.failed.driver'))->toBe('database-uuids')
        ->and(config('queue.failed.table'))->toBe('failed_jobs');
});

it('T8 the legacy job failed() handler still marks the import FAILED with one value-free ERROR record (path PF)', function (): void {
    qfjRequirePg16();
    $log = (string) tempnam(sys_get_temp_dir(), 'qfj-');
    config(['logging.default' => 'single', 'logging.channels.single.path' => $log, 'logging.channels.single.level' => 'debug']);
    app('log')->forgetChannel('single');

    try {
        $import = qfjLegacyRmeQueuedImport();
        qfjForceClaimCheckViolation();
        qfjRunWorker((string) config('legacy_rme.processing.queue'));

        $written = (string) file_get_contents($log);
        expect($import->refresh()->status)->toBe(LegacyRmeImportStatus::FAILED)
            ->and($import->failure_code)->not->toBeNull()
            ->and(substr_count($written, '.ERROR:'))->toBe(1);
        qfjAssertNoValues($written);
    } finally {
        app('log')->forgetChannel('single');
        @unlink($log);
    }
});

it('T9 the developer-console excerpt shows the L0 line and no value', function (): void {
    qfjRequirePg16();
    QfjThrowingJob::dispatch('nondb');
    qfjRunWorker('qfj-test');

    $panel = app(DeveloperConsoleService::class)->overview()['failed_jobs'] ?? null;
    expect($panel)->not->toBeNull();
    $excerpt = (string) ($panel['recent'][0]['exception_excerpt'] ?? '');

    expect($excerpt)->toBe('[R2-2 v2] RuntimeException MESSAGE_WITHHELD');
    qfjAssertNoValues($excerpt);
});

it('T10 the five regression suites exist; they are run separately and reported with their own counts', function (): void {
    foreach ([
        'tests/Feature/Architecture/Ent5QueueRetryFailedJobGovernanceTest.php',
        'tests/Feature/Foundation/QueueRetryFailedJobGovernanceCommandTest.php',
        'tests/Feature/Patient/PatientKtpDatabaseErrorLogRedactionTest.php',
        'tests/Feature/LegacyOdontogram/LegacyOdontogramQueueProcessingInvariantsTest.php',
        'tests/Feature/Queue/QueueProducerConsumerParityTest.php',
    ] as $file) {
        expect(is_file(base_path($file)))->toBeTrue();
    }
});

/** An audit repository double whose create() fails with a real PG 23502 for one action. */
/** @param  list<string>  $failingActions */
function qfjFailingAuditRepository(array $failingActions): void
{
    $inner = app(AuditLogRepositoryInterface::class);
    DB::statement('CREATE TABLE uji_r22_audit_probe (code varchar(40) NOT NULL, note varchar(80) NOT NULL)');

    app()->instance(AuditLogRepositoryInterface::class, new class($inner, $failingActions) implements AuditLogRepositoryInterface
    {
        public function __construct(private AuditLogRepositoryInterface $inner, private array $failingActions) {}

        public function create(array $data): AuditLog
        {
            if (in_array($data['action'] ?? null, $this->failingActions, true)) {
                DB::transaction(fn () => DB::insert('insert into uji_r22_audit_probe (code, note) values (?, ?)', [QFJ_MRN, null]));
            }

            return $this->inner->create($data);
        }

        public function forEntity(string $entityType, int $entityId, int $perPage = 15): LengthAwarePaginator
        {
            return $this->inner->forEntity($entityType, $entityId, $perPage);
        }

        public function latestForEntity(string $entityType, int $entityId, int $limit = 10): Collection
        {
            return $this->inner->latestForEntity($entityType, $entityId, $limit);
        }
    });
}

it('T40 audit-after-fail() (path PB) and the completion-audit variant (PC) store only the descriptor', function (string $variant): void {
    qfjRequirePg16();
    $log = (string) tempnam(sys_get_temp_dir(), 'qfj-');
    config(['logging.default' => 'single', 'logging.channels.single.path' => $log, 'logging.channels.single.level' => 'debug']);
    app('log')->forgetChannel('single');

    try {
        // Bound before the import is staged, so every audit service resolved
        // afterwards uses the double (it delegates every other action).
        // PC: the completion audit throws, is caught, and becomes path PB.
        qfjFailingAuditRepository($variant === 'PB'
            ? ['LEGACY_RME_PROCESSING_FAILED']
            : ['LEGACY_RME_PROCESSING_COMPLETED', 'LEGACY_RME_PROCESSING_FAILED']);
        $import = qfjLegacyRmeQueuedImport();
        if ($variant === 'PB') {
            app()->instance(LegacyRmePdfRasterizerInterface::class, new class implements LegacyRmePdfRasterizerInterface
            {
                public function rasterize(string $sourceAbsolutePath, string $temporaryOutputDirectory, int $dpi): LegacyRmeRasterizationResult
                {
                    throw new RuntimeException('render failed for '.QFJ_STORAGE_PATH);
                }
            });
        }
        qfjRunWorker((string) config('legacy_rme.processing.queue'));

        expect(DB::table('failed_jobs')->count())->toBe(1);
        $text = (string) qfjFailedRow()->exception;
        qfjAssertNoValues($text);
        qfjAssertGrammar($text);
        expect($text)->toContain('DB_QUERY sqlstate=23502');

        expect($import->refresh()->status)->toBe(LegacyRmeImportStatus::FAILED)
            ->and($import->failure_code)->toBe(LegacyRmePdfFailure::PDF_RENDER_FAILED);

        $written = (string) file_get_contents($log);
        qfjAssertNoValues($written);
    } finally {
        app('log')->forgetChannel('single');
        @unlink($log);
    }
})->with(['PB', 'PC']);

it('T40 the legacy odontogram audit-after-fail() path (PB) stores only the descriptor', function (): void {
    qfjRequirePg16();
    qfjFailingAuditRepository(['LEGACY_ODONTOGRAM_PROCESSING_FAILED']);
    $import = qfjLegacyOdontogramQueuedImport();
    app()->instance(LegacyRmePdfRasterizerInterface::class, new class implements LegacyRmePdfRasterizerInterface
    {
        public function rasterize(string $sourceAbsolutePath, string $temporaryOutputDirectory, int $dpi): LegacyRmeRasterizationResult
        {
            throw new RuntimeException('render failed for '.QFJ_STORAGE_PATH);
        }
    });

    qfjRunWorker((string) config('legacy_odontogram.processing.queue'));

    expect(DB::table('failed_jobs')->count())->toBe(1);
    $text = (string) qfjFailedRow()->exception;
    qfjAssertNoValues($text);
    qfjAssertGrammar($text);
    expect($text)->toContain('DB_QUERY sqlstate=23502')
        ->and($import->refresh()->status)->toBe(LegacyOdontogramImportStatus::FAILED);
});
