<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| R2-2 (OD-R22-DESIGN-1 rev.1, AC-R22-23) — T27 the job payload inventory
|--------------------------------------------------------------------------
|
| design A stores failed_jobs.payload byte-identical, so a payload must never
| carry personal data. This is a fail-closed CI control (not a runtime filter):
| envelope keys, `data.command` property names and types, and
| `illuminate:log:context` keys are checked against the 68ma §2 inventory, and the
| set of queue job classes in app/ must equal J1–J6. A new job class, property or
| context key fails here and forces a reviewed update of the inventory.
*/

use App\Jobs\Foundation\QueueWorkerSmokeJob;
use App\Modules\LegacyOdontogram\Jobs\ProcessLegacyOdontogramPdfImport;
use App\Modules\LegacyRme\Jobs\ProcessLegacyRmePdfImport;
use App\Modules\Satusehat\Jobs\PrepareSatusehatSubmissionBatchJob;
use App\Modules\Satusehat\Jobs\ReconcileSatusehatItemJob;
use App\Modules\Satusehat\Jobs\SubmitSatusehatItemJob;
use App\Support\Logging\QueueWorkerProcess;
use App\Support\Queue\Diagnostics\QueueJobInventory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/queue-failed-job-helpers.php';

const QFJP_ENVELOPE = ['uuid', 'displayName', 'job', 'maxTries', 'maxExceptions', 'failOnTimeout', 'backoff', 'timeout',
    'retryUntil', 'data', 'createdAt', 'illuminate:log:context', 'attempts', 'delay'];

const QFJP_COMMON = ['tries', 'backoff', 'timeout', 'connection', 'queue', 'messageGroup', 'deduplicator', 'delay',
    'afterCommit', 'middleware', 'chained', 'chainConnection', 'chainQueue', 'chainCatchCallbacks', 'job'];

/** @var array<class-string, list<string>> per-class constructor properties (68ma §2) */
const QFJP_OWN = [
    QueueWorkerSmokeJob::class => ['token'],
    ProcessLegacyRmePdfImport::class => ['importId'],
    ProcessLegacyOdontogramPdfImport::class => ['importId'],
    PrepareSatusehatSubmissionBatchJob::class => ['batchId', 'correlationId'],
    SubmitSatusehatItemJob::class => ['itemId', 'correlationId'],
    ReconcileSatusehatItemJob::class => ['itemId', 'correlationId'],
];

const QFJP_CONTEXT_HIDDEN = ['laravel_unique_job_cache_store', 'laravel_unique_job_key'];

beforeEach(function (): void {
    QueueWorkerProcess::reset();
    config(['queue.default' => 'database']);
});

afterEach(function (): void {
    QueueWorkerProcess::reset();
});

/**
 * Violations of the inventory in one raw `jobs.payload`.
 *
 * @return list<string>
 */
function qfjpViolations(string $raw): array
{
    $violations = [];
    $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

    foreach (array_keys($payload) as $key) {
        if (! in_array($key, QFJP_ENVELOPE, true)) {
            $violations[] = 'envelope:'.$key;
        }
    }
    foreach (array_keys((array) ($payload['data'] ?? [])) as $key) {
        if (! in_array($key, ['commandName', 'command', 'batchId'], true)) {
            $violations[] = 'data:'.$key;
        }
    }

    $class = (string) ($payload['data']['commandName'] ?? '');
    if (! QueueJobInventory::contains($class)) {
        $violations[] = 'class:'.$class;

        return $violations;
    }

    $command = unserialize((string) $payload['data']['command'], ['allowed_classes' => true]);
    foreach ((array) $command as $name => $value) {
        $name = (string) preg_replace('/^\0[^\0]+\0/', '', (string) $name);
        if (! in_array($name, [...QFJP_COMMON, ...QFJP_OWN[$class]], true)) {
            $violations[] = 'property:'.$name;

            continue;
        }
        $typeOk = $value === null || is_int($value) || is_bool($value) || is_array($value)
            || $value instanceof DateTimeInterface
            || (is_string($value) && ($name !== 'correlationId' || Str::isUuid($value)) && ($name !== 'token' || preg_match('/^(smoke-[0-9]{14})?$/', $value) === 1));
        if (! $typeOk) {
            $violations[] = 'type:'.$name;
        }
    }

    $context = $payload['illuminate:log:context'] ?? null;
    if ($context !== null) {
        foreach (array_keys((array) ($context['data'] ?? [])) as $key) {
            $violations[] = 'context:'.$key;
        }
        foreach ((array) ($context['hidden'] ?? []) as $key => $value) {
            if (! in_array($key, QFJP_CONTEXT_HIDDEN, true)) {
                $violations[] = 'context-hidden:'.$key;
            }
            if ($key === 'laravel_unique_job_key'
                && preg_match('/^laravel_unique_job:[A-Za-z\\\\]+:legacy-(?:rme|odontogram)-import:[0-9]+$/', (string) unserialize((string) $value)) !== 1) {
                $violations[] = 'context-value:'.$key;
            }
        }
    }

    return $violations;
}

/** @return list<string> */
function qfjpRawPayloads(): array
{
    return DB::table('jobs')->orderBy('id')->pluck('payload')->map(fn ($p) => (string) $p)->all();
}

it('T27 J1–J6 dispatched through their dispatch paths stay inside the payload inventory', function (): void {
    qfjRequirePg16();

    // D1: the real smoke command.
    expect(Artisan::call('foundation:queue-worker-smoke'))->toBe(0);
    // D2 and D3: the real staging services (afterCommit inside the test transaction).
    qfjLegacyRmeQueuedImport();
    qfjLegacyOdontogramQueuedImport();
    // D4–D7: the SATUSEHAT jobs, dispatched with the same constructor shapes their
    // dispatch sites use (surrogate ids + a random UUID; D7 with a delay).
    $uuid = (string) Str::uuid();
    PrepareSatusehatSubmissionBatchJob::dispatch(99710, $uuid);
    SubmitSatusehatItemJob::dispatch(99711, $uuid);
    ReconcileSatusehatItemJob::dispatch(99712, $uuid)->delay(now()->addSeconds(30));

    $payloads = qfjpRawPayloads();
    $classes = array_map(fn ($p) => json_decode($p, true)['data']['commandName'], $payloads);
    expect(array_values(array_unique($classes)))->toEqualCanonicalizing(QueueJobInventory::CLASSES);

    foreach ($payloads as $raw) {
        expect(qfjpViolations($raw))->toBe([]);
        qfjAssertNoValues($raw.' ');
    }
});

it('T27 a Context::add in request code makes the guard fail (negative control)', function (): void {
    qfjRequirePg16();
    Context::add('uji_patient', QFJ_NIK);
    QueueWorkerSmokeJob::dispatch('');

    $violations = qfjpViolations(qfjpRawPayloads()[0]);
    expect($violations)->toContain('context:uji_patient');
    Context::forget('uji_patient');
});

it('T27 a new constructor property or job class fails the guard (negative control)', function (): void {
    $payload = json_encode([
        'uuid' => (string) Str::uuid(), 'displayName' => QueueWorkerSmokeJob::class, 'job' => 'x', 'data' => [
            'commandName' => 'App\\Jobs\\UjiUnlistedJob', 'command' => serialize(new stdClass),
        ],
    ]);
    expect(qfjpViolations((string) $payload))->toContain('class:App\\Jobs\\UjiUnlistedJob');
});

/**
 * The T27 static scan: the queue job class a PHP source declares, or null. Any order
 * of final/abstract/readonly modifiers is accepted (68nh L3); an abstract class is
 * a base, not a job, and is skipped.
 */
function qfjpQueueJobClassName(string $source): ?string
{
    if (preg_match('/^((?:(?:final|abstract|readonly)\s+)*)class\s+(\w+)\s+(?:extends\s+EnterpriseQueueJob\b|[^{]*implements[^{]*\bShouldQueue\b)/m', $source, $m) !== 1) {
        return null;
    }

    return preg_match('/\babstract\b/', $m[1]) === 1 ? null : $m[2];
}

it('T27 the job class scan finds readonly and final readonly classes (68nh L3)', function (): void {
    $shouldQueue = "<?php\nnamespace App\\Jobs;\n\n%sclass UjiJob implements ShouldQueue\n{\n}\n";
    $enterprise = "<?php\nnamespace App\\Jobs;\n\n%sclass UjiJob extends EnterpriseQueueJob\n{\n}\n";

    foreach (['', 'final ', 'readonly ', 'final readonly ', 'readonly final '] as $modifiers) {
        expect(qfjpQueueJobClassName(sprintf($shouldQueue, $modifiers)))->toBe('UjiJob')
            ->and(qfjpQueueJobClassName(sprintf($enterprise, $modifiers)))->toBe('UjiJob');
    }
    foreach (['abstract ', 'abstract readonly ', 'readonly abstract '] as $modifiers) {
        expect(qfjpQueueJobClassName(sprintf($shouldQueue, $modifiers)))->toBeNull();
    }
    expect(qfjpQueueJobClassName("<?php\nfinal readonly class UjiValue\n{\n}\n"))->toBeNull();
});

it('T27 the set of queue job classes in app/ equals the inventory J1–J6', function (): void {
    $found = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $source = (string) file_get_contents($file->getPathname());
        $class = qfjpQueueJobClassName($source);
        if ($class === null) {
            continue;
        }
        preg_match('/^namespace\s+([^;]+);/m', $source, $ns);
        $found[] = $ns[1].'\\'.$class;
    }

    expect($found)->toEqualCanonicalizing(QueueJobInventory::CLASSES);
});

it('T27 a forced failure stores failed_jobs.payload byte-identical to the popped raw body', function (): void {
    qfjRequirePg16();
    qfjLegacyRmeQueuedImport();
    DB::statement("ALTER TABLE stg_rme_legacy_imports ADD CONSTRAINT uji_r22_claim_check CHECK (status <> 'PROCESSING') NOT VALID");
    $raw = qfjpRawPayloads()[0];

    qfjRunWorker((string) config('legacy_rme.processing.queue'));

    expect((string) qfjFailedRow()->payload)->toBe($raw);
});
