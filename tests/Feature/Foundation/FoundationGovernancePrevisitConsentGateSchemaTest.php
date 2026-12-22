<?php

/*
| RME-PREVISIT-CONSENT-GATE-1 PR-B: the database layer of the pre-visit General
| Consent gate (68jm §2.4, 68jn B and C, 68jo AM-1).
|
| - sys_enforcement_switches: no row after migration (INACTIVE); SUSPENDED refuses
|   every new visit, consent or not; ACTIVE requires a consent of the same
|   patient and branch, not voided, signed on the visit's Asia/Makassar day; a
|   switch row is never deleted, re-keyed or returned to INACTIVE.
| - sys_enforcement_switch_branches: no row after migration (INACTIVE); a branch
|   ACTIVE requires consent at that branch only; a branch row is never deleted,
|   re-keyed, moved or returned to INACTIVE.
| - trx_clinic_visits.registration_consent_id: one consent, one visit (partial
|   UNIQUE); the link is insert-only.
| - trx_rme_registration_consents: DELETE and TRUNCATE refused; evidence columns
|   immutable; a void is set once; patient_id changes only for the merge case the
|   transaction names, in the matching direction.
| - Both new tables are classified (rule 245 #6) and the signature is in the
|   clinical asset map.
|
| Synthetic fixtures only. Selected by the `FoundationGovernance` critical-gate
| token in both runner variants and declared in critical_gate_mandatory_suites
| (CG-19). Helper prefix `fgpcg`.
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Patient\Models\Patient;
use App\Modules\PatientMerge\Repositories\PatientMergeOwnershipRepository;
use App\Modules\PatientMerge\Support\PatientMergeStatus;
use App\Support\Clinical\ClinicalClock;
use App\Support\Database\RuntimePrivilegeClass;
use App\Support\Database\RuntimePrivilegeRegistry;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

const FGPCG_SWITCH = 'previsit_consent_gate';

function fgpcgPg(): bool
{
    return DB::getDriverName() === 'pgsql';
}

/** [SQLSTATE, message] $statement fails with, inside a savepoint; null when it succeeds. */
function fgpcgRefusal(Closure $statement): ?array
{
    try {
        DB::transaction($statement);
    } catch (QueryException $exception) {
        return [(string) ($exception->errorInfo[0] ?? $exception->getCode()), $exception->getMessage()];
    }

    return null;
}

function fgpcgSwitch(string $state): void
{
    $existing = DB::table('sys_enforcement_switches')->where('key', FGPCG_SWITCH)->exists();
    $values = ['state' => $state, 'changed_at' => now(), 'reason' => 'synthetic test transition', 'updated_at' => now()];

    $existing
        ? DB::table('sys_enforcement_switches')->where('key', FGPCG_SWITCH)->update($values)
        : DB::table('sys_enforcement_switches')->insert($values + ['key' => FGPCG_SWITCH, 'created_at' => now()]);
}

/** A synthetic signed General Consent row; returns its id. */
function fgpcgConsent(Branch $branch, Patient $patient, array $overrides = []): int
{
    $signer = $overrides['signed_by'] ?? User::factory()->create()->id;
    $signedAt = $overrides['signed_at'] ?? now()->format('Y-m-d H:i:s');

    return (int) DB::table('trx_rme_registration_consents')->insertGetId(array_merge([
        'consent_number' => 'GC-SYN-'.Str::upper(Str::random(10)),
        'branch_id' => $branch->id,
        'patient_id' => $patient->id,
        'template_code' => 'synthetic_general_consent',
        'template_version' => 'synthetic-1',
        'content_snapshot' => json_encode(['synthetic' => true]),
        'consenter_relationship' => 'self',
        'consenter_name' => 'Synthetic Signer',
        'patient_name_snapshot' => 'Synthetic Patient',
        'medical_record_number_snapshot' => 'SYN-0001',
        'signature_path' => 'registration-consents/synthetic/'.Str::random(12).'.png',
        'signature_sha256' => hash('sha256', Str::random(20)),
        'document_sha256' => hash('sha256', Str::random(20)),
        'signed_at' => $signedAt,
        'signed_by' => $signer,
        'valid_until' => Carbon::parse($signedAt)->addHours(12)->format('Y-m-d H:i:s'),
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides));
}

/** A visit on $date (default: the clinical today) of $patient at $branch. */
function fgpcgVisit(Branch $branch, Patient $patient, ?int $consentId, ?string $date = null): ClinicVisit
{
    $attributes = ['branch_id' => $branch->id, 'patient_id' => $patient->id, 'registration_consent_id' => $consentId];

    if ($date !== null) {
        $attributes['visit_date'] = $date;
    }

    return ClinicVisit::factory()->create($attributes);
}

function fgpcgFixture(): array
{
    $branch = Branch::factory()->create();

    return [$branch, Patient::factory()->create(['branch_id' => $branch->id])];
}

/**
 * A synthetic merge case row in $status, source -> canonical, whose manifest lists
 * $movedConsentIds as the General Consents the merge moved.
 *
 * @param  array<int, int>  $movedConsentIds
 */
function fgpcgMergeCase(Patient $source, Patient $canonical, string $status, array $movedConsentIds = []): int
{
    return (int) DB::table('trx_patient_merge_cases')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'case_number' => 'PMC-SYN-'.Str::upper(Str::random(8)),
        'patient_a_id' => $source->id,
        'patient_b_id' => $canonical->id,
        'canonical_patient_id' => $canonical->id,
        'source_patient_id' => $source->id,
        'status' => $status,
        'requested_by' => User::factory()->create()->id,
        'requested_at' => now(),
        'request_reason' => 'Synthetic merge case for the guard test.',
        'moved_records' => json_encode(['tables' => ['trx_rme_registration_consents' => $movedConsentIds]]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function fgpcgMergeSetting(?int $caseId): void
{
    app(PatientMergeOwnershipRepository::class)->authorizeMergeCaseRepointing($caseId);
}

beforeEach(function () {
    // 2026-12-06 16:30 UTC is 2026-12-07 00:30 WITA: the clinical day differs from the UTC date.
    Carbon::setTestNow(Carbon::parse('2026-12-06 16:30:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

// --- Catalog -----------------------------------------------------------------------

it('installs the gate, link, consent and switch guards, pinned and not SECURITY DEFINER', function () {
    $triggers = collect(DB::select(<<<'SQL'
        SELECT c.relname AS table_name, t.tgname, p.proname, t.tgenabled, t.tgtype
        FROM pg_trigger t
        JOIN pg_class c ON c.oid = t.tgrelid
        JOIN pg_proc p ON p.oid = t.tgfoid
        WHERE NOT t.tgisinternal AND c.relnamespace = current_schema()::regnamespace
          AND p.proname IN ('dms_previsit_consent_insert_guard', 'dms_previsit_consent_link_guard', 'dms_registration_consent_guard', 'dms_enforcement_switch_guard', 'dms_enforcement_switch_branch_guard')
        SQL))->keyBy('tgname');

    // tgtype bits: 1 ROW, 2 BEFORE, 4 INSERT, 8 DELETE, 16 UPDATE, 32 TRUNCATE.
    $expect = [
        'trx_clinic_visits_previsit_consent_insert_guard' => ['trx_clinic_visits', 'dms_previsit_consent_insert_guard', 1 | 2 | 4],
        'trx_clinic_visits_registration_consent_link_guard' => ['trx_clinic_visits', 'dms_previsit_consent_link_guard', 1 | 2 | 16],
        'trx_clinic_visits_registration_consent_delete_guard' => ['trx_clinic_visits', 'dms_previsit_consent_link_guard', 1 | 2 | 8],
        'trx_rme_registration_consents_guard' => ['trx_rme_registration_consents', 'dms_registration_consent_guard', 1 | 2 | 8 | 16],
        'trx_rme_registration_consents_guard_trunc' => ['trx_rme_registration_consents', 'dms_registration_consent_guard', 2 | 32],
        'sys_enforcement_switches_guard' => ['sys_enforcement_switches', 'dms_enforcement_switch_guard', 1 | 2 | 8 | 16],
        'sys_enforcement_switches_guard_trunc' => ['sys_enforcement_switches', 'dms_enforcement_switch_guard', 2 | 32],
        'sys_enforcement_switch_branches_guard' => ['sys_enforcement_switch_branches', 'dms_enforcement_switch_branch_guard', 1 | 2 | 8 | 16],
        'sys_enforcement_switch_branches_guard_trunc' => ['sys_enforcement_switch_branches', 'dms_enforcement_switch_branch_guard', 2 | 32],
    ];
    expect($triggers)->toHaveCount(count($expect));
    foreach ($expect as $name => [$table, $function, $type]) {
        expect($triggers->get($name))->not->toBeNull("missing trigger {$name}")
            ->and($triggers->get($name)->table_name)->toBe($table)
            ->and($triggers->get($name)->proname)->toBe($function)
            ->and($triggers->get($name)->tgenabled)->toBe('O')
            ->and((int) $triggers->get($name)->tgtype)->toBe($type);
    }

    $functions = collect(DB::select("SELECT proname, prosecdef, proconfig, prosrc FROM pg_proc WHERE pronamespace = current_schema()::regnamespace AND proname IN ('dms_previsit_consent_insert_guard', 'dms_previsit_consent_link_guard', 'dms_registration_consent_guard', 'dms_enforcement_switch_guard', 'dms_enforcement_switch_branch_guard')"))->keyBy('proname');
    expect($functions)->toHaveCount(5);
    expect($functions->get('dms_previsit_consent_insert_guard')->prosrc)
        ->toContain('sys_enforcement_switch_branches')
        ->toContain('NEW.branch_id');
    foreach ($functions as $function) {
        expect($function->prosecdef)->toBeFalse()
            ->and((string) $function->proconfig)->toContain('search_path=pg_catalog, pg_temp');
    }

    // The merge states the consent guard trusts are the module's own.
    expect($functions->get('dms_registration_consent_guard')->prosrc)
        ->toContain("merge_status = '".PatientMergeStatus::MERGING."'")
        ->toContain("merge_status = '".PatientMergeStatus::REVERSAL_REQUIRED."'")
        ->toContain("current_setting('".PatientMergeOwnershipRepository::MERGE_CASE_SETTING."', true)");

    // Every guard trigger and body is pinned for foundation:db-privilege-check.
    $pinned = (array) config('runtime_privilege_classes.guard_functions');
    foreach ($functions as $name => $function) {
        expect($pinned[$name] ?? null)->toBe(hash('sha256', (string) $function->prosrc), "unpinned guard {$name}");
    }
    $configured = implode("\n", (array) config('runtime_privilege_classes.guard_triggers'));
    foreach (array_keys($expect) as $name) {
        expect($configured)->toContain("CREATE TRIGGER {$name} ");
    }
})->skip(fn () => ! fgpcgPg(), 'PostgreSQL triggers');

it('creates the branch switch table empty, so every branch starts INACTIVE, and constrains its state', function () {
    expect(DB::table('sys_enforcement_switch_branches')->count())->toBe(0);

    $branch = Branch::factory()->create();
    $refusal = fgpcgRefusal(fn () => DB::table('sys_enforcement_switch_branches')->insert([
        'switch_key' => FGPCG_SWITCH, 'branch_id' => $branch->id, 'state' => 'OFF', 'changed_at' => now(), 'reason' => 'synthetic', 'created_at' => now(), 'updated_at' => now(),
    ]));
    expect($refusal[0] ?? null)->toBe('23514');

    $refusal = fgpcgRefusal(fn () => DB::table('sys_enforcement_switch_branches')->insert([
        'switch_key' => FGPCG_SWITCH, 'branch_id' => $branch->id, 'state' => 'ACTIVE', 'changed_at' => now(), 'reason' => '  ', 'created_at' => now(), 'updated_at' => now(),
    ]));
    expect($refusal[0] ?? null)->toBe('23514');
})->skip(fn () => ! fgpcgPg(), 'PostgreSQL CHECK constraints');

it('creates the switch table empty, so the gate starts INACTIVE, and constrains its state', function () {
    expect(DB::table('sys_enforcement_switches')->count())->toBe(0);

    $refusal = fgpcgRefusal(fn () => DB::table('sys_enforcement_switches')->insert([
        'key' => FGPCG_SWITCH, 'state' => 'OFF', 'changed_at' => now(), 'reason' => 'synthetic', 'created_at' => now(), 'updated_at' => now(),
    ]));
    expect($refusal[0] ?? null)->toBe('23514');

    $refusal = fgpcgRefusal(fn () => DB::table('sys_enforcement_switches')->insert([
        'key' => FGPCG_SWITCH, 'state' => 'ACTIVE', 'changed_at' => now(), 'reason' => '  ', 'created_at' => now(), 'updated_at' => now(),
    ]));
    expect($refusal[0] ?? null)->toBe('23514');
})->skip(fn () => ! fgpcgPg(), 'PostgreSQL CHECK constraints');

it('classifies both new tables for the runtime and keeps visits FULL_DML (rule 245 #6)', function () {
    [$entries, $errors] = (new RuntimePrivilegeRegistry)->expected();

    expect($errors)->toBe([])
        ->and($entries['trx_rme_registration_consents']['class'])->toBe(RuntimePrivilegeClass::APPEND_ONLY_WITH_COLUMNS)
        ->and($entries['trx_rme_registration_consents']['columns'])->toBe(['voided_at', 'voided_by', 'void_reason', 'patient_id', 'updated_at'])
        ->and($entries['sys_enforcement_switches']['class'])->toBe(RuntimePrivilegeClass::READ_ONLY_RUNTIME)
        ->and($entries['sys_enforcement_switches']['columns'])->toBe([])
        ->and($entries['sys_enforcement_switch_branches']['class'])->toBe(RuntimePrivilegeClass::READ_ONLY_RUNTIME)
        ->and($entries['sys_enforcement_switch_branches']['columns'])->toBe([])
        ->and($entries['trx_clinic_visits']['class'])->toBe(RuntimePrivilegeClass::FULL_DML);

    if (fgpcgPg()) {
        $live = (new RuntimePrivilegeRegistry)->verify(DB::connection());
        expect(array_values(array_filter($live, fn (string $e): bool => str_contains($e, 'registration_consent') || str_contains($e, 'enforcement_switch'))))->toBe([]);
    }
});

it('maps the General Consent signature, with its digest, in the clinical asset map', function () {
    $rows = array_values(array_filter(
        file(base_path('deploy/clinical-assets/asset-map.tsv'), FILE_IGNORE_NEW_LINES),
        fn (string $line): bool => str_starts_with($line, "registration_consent_signature\t"),
    ));
    expect($rows)->toHaveCount(1);
    [$asset, $class, $unique, $fallback, $select] = explode("\t", $rows[0]);
    expect([$class, $unique, $fallback])->toBe(['durable', '1', '-']);

    [$branch, $patient] = fgpcgFixture();
    $id = fgpcgConsent($branch, $patient);
    $consent = DB::table('trx_rme_registration_consents')->find($id);

    $result = array_map(fn (object $row): array => array_values((array) $row), DB::select($select));
    expect($result)->toBe([['clinical_evidence', $consent->signature_path, $consent->signature_sha256, $branch->id]]);
});

// --- Visit insert guard ---------------------------------------------------------------

it('allows every insert while the switch row is absent or INACTIVE', function () {
    [$branch, $patient] = fgpcgFixture();

    expect(fgpcgVisit($branch, $patient, null)->exists)->toBeTrue();

    fgpcgSwitch('INACTIVE');
    expect(fgpcgVisit($branch, $patient, null)->exists)->toBeTrue();
})->skip(fn () => ! fgpcgPg(), 'PostgreSQL triggers');

it('refuses every new visit while SUSPENDED, with or without a valid consent (AM-1)', function () {
    [$branch, $patient] = fgpcgFixture();
    $consent = fgpcgConsent($branch, $patient);
    fgpcgSwitch('ACTIVE');
    fgpcgSwitch('SUSPENDED');

    $without = fgpcgRefusal(fn () => fgpcgVisit($branch, $patient, null));
    $with = fgpcgRefusal(fn () => fgpcgVisit($branch, $patient, $consent));
    $raw = fgpcgRefusal(fn () => DB::table('trx_clinic_visits')->insert(
        ClinicVisit::factory()->raw(['branch_id' => $branch->id, 'patient_id' => $patient->id, 'registration_consent_id' => $consent])
    ));

    foreach ([$without, $with, $raw] as $refusal) {
        expect($refusal[0] ?? null)->toBe('DMG01')
            ->and($refusal[1] ?? '')->toContain('previsit consent gate SUSPENDED');
    }
    expect(DB::table('trx_clinic_visits')->where('patient_id', $patient->id)->count())->toBe(0);
})->skip(fn () => ! fgpcgPg(), 'PostgreSQL triggers');

it('requires, while ACTIVE, an unvoided consent of the same patient and branch signed on the visit day', function () {
    [$branch, $patient] = fgpcgFixture();
    $otherBranch = Branch::factory()->create();
    $otherPatient = Patient::factory()->create(['branch_id' => $branch->id]);
    fgpcgSwitch('ACTIVE');

    $missing = fgpcgRefusal(fn () => fgpcgVisit($branch, $patient, null));
    expect($missing[0] ?? null)->toBe('DMG02')->and($missing[1] ?? '')->toContain('requires registration_consent_id');

    $wrongPatient = fgpcgRefusal(fn () => fgpcgVisit($branch, $patient, fgpcgConsent($branch, $otherPatient)));
    $wrongBranch = fgpcgRefusal(fn () => fgpcgVisit($branch, $patient, fgpcgConsent($otherBranch, $patient)));
    $voided = fgpcgRefusal(fn () => fgpcgVisit($branch, $patient, fgpcgConsent($branch, $patient, [
        'voided_at' => now(), 'voided_by' => User::factory()->create()->id, 'void_reason' => 'Synthetic void before use.',
    ])));
    // 15:59:59 UTC on 6 Dec is 23:59:59 WITA on 6 Dec: the previous clinical day.
    $yesterday = fgpcgRefusal(fn () => fgpcgVisit($branch, $patient, fgpcgConsent($branch, $patient, ['signed_at' => '2026-12-06 15:59:59'])));
    foreach ([$wrongPatient, $wrongBranch, $voided, $yesterday] as $refusal) {
        expect($refusal[0] ?? null)->toBe('DMG02')->and($refusal[1] ?? '')->toContain('is not an unvoided consent');
    }

    // Signed 16:00:00 UTC on 6 Dec = 00:00 WITA on 7 Dec, the clinical today.
    expect(app(ClinicalClock::class)->todayString())->toBe('2026-12-07');
    $visit = fgpcgVisit($branch, $patient, fgpcgConsent($branch, $patient, ['signed_at' => '2026-12-06 16:00:00']));
    expect($visit->fresh()->registration_consent_id)->not->toBeNull()
        ->and($visit->fresh()->visit_date->toDateString())->toBe('2026-12-07');

    // The UTC date of the signing is never the clinical day.
    $utcDay = fgpcgRefusal(fn () => fgpcgVisit($branch, $patient, fgpcgConsent($branch, $patient), '2026-12-06'));
    expect($utcDay[0] ?? null)->toBe('DMG02');
})->skip(fn () => ! fgpcgPg(), 'PostgreSQL triggers');

it('consumes one consent by exactly one visit, whatever the switch state (policy P1)', function () {
    [$branch, $patient] = fgpcgFixture();
    $consent = fgpcgConsent($branch, $patient);

    $index = (string) DB::scalar("SELECT indexdef FROM pg_indexes WHERE schemaname = current_schema() AND indexname = 'trx_clinic_visits_registration_consent_unique'");
    expect($index)->toContain('UNIQUE INDEX')->toContain('WHERE (registration_consent_id IS NOT NULL)');

    fgpcgVisit($branch, $patient, $consent);
    $duplicate = fgpcgRefusal(fn () => fgpcgVisit($branch, $patient, $consent));
    expect($duplicate[0] ?? null)->toBe('23505')->and($duplicate[1] ?? '')->toContain('trx_clinic_visits_registration_consent_unique');

    fgpcgSwitch('ACTIVE');
    $active = fgpcgRefusal(fn () => fgpcgVisit($branch, $patient, $consent));
    expect($active[0] ?? null)->toBe('23505');

    // Visits without a link are unconstrained (historical NULL).
    fgpcgSwitch('SUSPENDED');
    expect(DB::table('trx_clinic_visits')->where('registration_consent_id', $consent)->count())->toBe(1);
})->skip(fn () => ! fgpcgPg(), 'PostgreSQL partial unique index');

it('refuses a consent of a visit that does not exist and keeps visits without a link unlimited', function () {
    [$branch, $patient] = fgpcgFixture();

    fgpcgVisit($branch, $patient, null);
    fgpcgVisit($branch, $patient, null);
    expect(DB::table('trx_clinic_visits')->where('patient_id', $patient->id)->whereNull('registration_consent_id')->count())->toBe(2);

    $dangling = fgpcgRefusal(fn () => fgpcgVisit($branch, $patient, 999999999));
    expect($dangling[0] ?? null)->toBe('23503');
})->skip(fn () => ! fgpcgPg(), 'PostgreSQL foreign keys');

// --- Link immutability ----------------------------------------------------------------

it('keeps the visit link insert-only: no change, no unlink, no retro-link', function () {
    [$branch, $patient] = fgpcgFixture();
    $first = fgpcgConsent($branch, $patient);
    $second = fgpcgConsent($branch, $patient);
    $linked = fgpcgVisit($branch, $patient, $first);
    $historical = fgpcgVisit($branch, $patient, null);

    $change = fgpcgRefusal(fn () => DB::table('trx_clinic_visits')->where('id', $linked->id)->update(['registration_consent_id' => $second]));
    $unlink = fgpcgRefusal(fn () => DB::table('trx_clinic_visits')->where('id', $linked->id)->update(['registration_consent_id' => null]));
    $retro = fgpcgRefusal(fn () => DB::table('trx_clinic_visits')->where('id', $historical->id)->update(['registration_consent_id' => $second]));
    foreach ([$change, $unlink, $retro] as $refusal) {
        expect($refusal[0] ?? null)->toBe('DMG03')->and($refusal[1] ?? '')->toContain('registration_consent_id is insert-only');
    }

    // Other columns, and naming the same value, still update.
    DB::table('trx_clinic_visits')->where('id', $linked->id)->update(['chief_complaint' => 'synthetic', 'registration_consent_id' => $first]);
    expect($linked->fresh()->registration_consent_id)->toBe($first)
        ->and($historical->fresh()->registration_consent_id)->toBeNull();

    // The link's foreign key restricts on update and on delete.
    $key = DB::selectOne("SELECT confupdtype, confdeltype FROM pg_constraint WHERE conrelid = 'trx_clinic_visits'::regclass AND contype = 'f' AND conkey = ARRAY[(SELECT attnum FROM pg_attribute WHERE attrelid = 'trx_clinic_visits'::regclass AND attname = 'registration_consent_id')]::smallint[]");
    expect([$key->confupdtype ?? null, $key->confdeltype ?? null])->toBe(['r', 'r']);
})->skip(fn () => ! fgpcgPg(), 'PostgreSQL triggers');

it('never hard-deletes a visit that consumed a consent, so the consent is never freed (review L-1)', function () {
    [$branch, $patient] = fgpcgFixture();
    $consent = fgpcgConsent($branch, $patient);
    $linked = fgpcgVisit($branch, $patient, $consent);
    $historical = fgpcgVisit($branch, $patient, null);

    $builder = fgpcgRefusal(fn () => DB::table('trx_clinic_visits')->where('id', $linked->id)->delete());
    $raw = fgpcgRefusal(fn () => DB::delete('DELETE FROM trx_clinic_visits WHERE id = ?', [$linked->id]));
    foreach ([$builder, $raw] as $refusal) {
        expect($refusal[0] ?? null)->toBe('DMG07')->and($refusal[1] ?? '')->toContain('is never deleted (policy P1)');
    }

    // Integration (I1): with PR-C merged, the model refuses a hard delete of a
    // linked visit itself, before the database is asked (defence in depth); the
    // database refusal above is what binds every other writer.
    expect(fn () => $linked->fresh()->forceDelete())
        ->toThrow(LogicException::class, ClinicVisit::MESSAGE_LINKED_HARD_DELETE);
    expect(DB::table('trx_clinic_visits')->where('id', $linked->id)->exists())->toBeTrue();

    // Soft delete is an UPDATE; a visit without a link still hard-deletes.
    $linked->fresh()->delete();
    DB::table('trx_clinic_visits')->where('id', $historical->id)->delete();
    expect(DB::table('trx_clinic_visits')->where('id', $linked->id)->value('registration_consent_id'))->toBe($consent)
        ->and(DB::table('trx_clinic_visits')->where('id', $historical->id)->exists())->toBeFalse();

    // The consent therefore stays consumed.
    expect(fgpcgRefusal(fn () => fgpcgVisit($branch, $patient, $consent))[0] ?? null)->toBe('23505');
})->skip(fn () => ! fgpcgPg(), 'PostgreSQL triggers');

// --- Consent immutability -------------------------------------------------------------

it('refuses DELETE and TRUNCATE of a General Consent', function () {
    [$branch, $patient] = fgpcgFixture();
    $consent = fgpcgConsent($branch, $patient);

    $delete = fgpcgRefusal(fn () => DB::table('trx_rme_registration_consents')->where('id', $consent)->delete());
    $truncate = fgpcgRefusal(fn () => DB::statement('TRUNCATE trx_rme_registration_consents CASCADE'));

    expect($delete[0] ?? null)->toBe('DMG04')->and($delete[1] ?? '')->toContain('consent evidence: DELETE refused')
        ->and($truncate[0] ?? null)->toBe('DMG04')->and($truncate[1] ?? '')->toContain('consent evidence: TRUNCATE refused')
        ->and(DB::table('trx_rme_registration_consents')->where('id', $consent)->exists())->toBeTrue();
})->skip(fn () => ! fgpcgPg(), 'PostgreSQL triggers');

it('refuses any change of an evidence column', function (string $column, mixed $value) {
    [$branch, $patient] = fgpcgFixture();
    $consent = fgpcgConsent($branch, $patient);
    $value = $value instanceof Closure ? $value() : $value;

    $refusal = fgpcgRefusal(fn () => DB::table('trx_rme_registration_consents')->where('id', $consent)->update([$column => $value]));

    expect($refusal[0] ?? null)->toBe('DMG04')->and($refusal[1] ?? '')->toContain('consent evidence is immutable');
})->with([
    'consent_number' => ['consent_number', 'GC-SYN-CHANGED'],
    'branch_id' => ['branch_id', fn () => Branch::factory()->create()->id],
    'template_code' => ['template_code', 'other_template'],
    'template_version' => ['template_version', 'synthetic-2'],
    'content_snapshot' => ['content_snapshot', '{"synthetic": false}'],
    'consenter_name' => ['consenter_name', 'Another Signer'],
    'consenter_identity_number' => ['consenter_identity_number', '0000000000000000'],
    'patient_name_snapshot' => ['patient_name_snapshot', 'Another Name'],
    'medical_record_number_snapshot' => ['medical_record_number_snapshot', 'SYN-0002'],
    'signature_path' => ['signature_path', 'registration-consents/synthetic/other.png'],
    'signature_sha256' => ['signature_sha256', str_repeat('a', 64)],
    'document_sha256' => ['document_sha256', str_repeat('b', 64)],
    'signed_at' => ['signed_at', '2026-12-06 17:00:00'],
    'signed_by' => ['signed_by', fn () => User::factory()->create()->id],
    'valid_until' => ['valid_until', '2026-12-07 15:59:59'],
    'created_at' => ['created_at', '2026-12-01 00:00:00'],
])->skip(fn () => ! fgpcgPg(), 'PostgreSQL triggers');

it('records a void once, all three columns together, and lets updated_at change', function () {
    [$branch, $patient] = fgpcgFixture();
    $consent = fgpcgConsent($branch, $patient);
    $supervisor = User::factory()->create();
    $table = fn () => DB::table('trx_rme_registration_consents')->where('id', $consent);

    DB::table('trx_rme_registration_consents')->where('id', $consent)->update(['updated_at' => now()->addMinute()]);

    $partial = fgpcgRefusal(fn () => $table()->update(['voided_at' => now()]));
    expect($partial[0] ?? null)->toBe('DMG04')->and($partial[1] ?? '')->toContain('a void sets voided_at, voided_by and void_reason together');

    $blank = fgpcgRefusal(fn () => $table()->update(['voided_at' => now(), 'voided_by' => $supervisor->id, 'void_reason' => '   ']));
    expect($blank[0] ?? null)->toBe('DMG04');

    $withPatient = fgpcgRefusal(fn () => $table()->update([
        'voided_at' => now(), 'voided_by' => $supervisor->id, 'void_reason' => 'Synthetic void reason.', 'patient_id' => Patient::factory()->create()->id,
    ]));
    expect($withPatient[0] ?? null)->toBe('DMG04')->and($withPatient[1] ?? '')->toContain('never share one update');

    $table()->update(['voided_at' => now(), 'voided_by' => $supervisor->id, 'void_reason' => 'Synthetic void reason.', 'updated_at' => now()]);
    expect($table()->value('voided_by'))->toBe($supervisor->id);

    $again = fgpcgRefusal(fn () => $table()->update(['void_reason' => 'A different reason.']));
    $undo = fgpcgRefusal(fn () => $table()->update(['voided_at' => null, 'voided_by' => null, 'void_reason' => null]));
    foreach ([$again, $undo] as $refusal) {
        expect($refusal[0] ?? null)->toBe('DMG04')->and($refusal[1] ?? '')->toContain('a void is recorded once and never changed');
    }
})->skip(fn () => ! fgpcgPg(), 'PostgreSQL triggers');

it('changes patient_id only for the merge case the transaction names, in its own direction', function () {
    [$branch, $source] = fgpcgFixture();
    $canonical = Patient::factory()->create(['branch_id' => $branch->id]);
    $third = Patient::factory()->create(['branch_id' => $branch->id]);
    $consent = fgpcgConsent($branch, $source);
    $move = fn (int $to) => fn () => DB::table('trx_rme_registration_consents')->where('id', $consent)->update(['patient_id' => $to]);

    // No setting, an empty or malformed setting.
    $none = fgpcgRefusal($move($canonical->id));
    expect($none[0] ?? null)->toBe('DMG05')->and($none[1] ?? '')->toContain('only inside a patient merge or its reversal');
    DB::statement("SELECT set_config('dms.patient_merge_case_id', 'abc', true)");
    expect(fgpcgRefusal($move($canonical->id))[0] ?? null)->toBe('DMG05');

    // A case that does not exist; one in a state that moves nothing; a mismatched pair or direction.
    $merging = fgpcgMergeCase($source, $canonical, PatientMergeStatus::MERGING);
    $completed = fgpcgMergeCase($source, $canonical, PatientMergeStatus::COMPLETED);
    $pending = fgpcgMergeCase($source, $canonical, PatientMergeStatus::PENDING_REVIEW);
    $reversal = fgpcgMergeCase($source, $canonical, PatientMergeStatus::REVERSAL_REQUIRED, [$consent]);

    foreach ([
        [$merging + 1000000, $canonical->id],
        [$completed, $canonical->id],
        [$pending, $canonical->id],
        [$merging, $third->id],
        [$reversal, $canonical->id],
    ] as [$caseId, $to]) {
        fgpcgMergeSetting($caseId);
        $refusal = fgpcgRefusal($move($to));
        expect($refusal[0] ?? null)->toBe('DMG05', "case {$caseId} -> patient {$to}")
            ->and($refusal[1] ?? '')->toContain('does not authorise patient');
    }

    // The merging case moves source -> canonical; nothing else on the row changes.
    $before = (array) DB::table('trx_rme_registration_consents')->find($consent);
    fgpcgMergeSetting($merging);
    DB::transaction($move($canonical->id));
    $after = (array) DB::table('trx_rme_registration_consents')->find($consent);
    expect($after['patient_id'])->toBe($canonical->id)
        ->and(array_diff_key($after, ['patient_id' => 1]))->toBe(array_diff_key($before, ['patient_id' => 1]));

    // Inside a merge, an evidence change is still refused.
    $evidence = fgpcgRefusal(fn () => DB::table('trx_rme_registration_consents')->where('id', $consent)->update(['patient_id' => $source->id, 'document_sha256' => str_repeat('c', 64)]));
    expect($evidence[0] ?? null)->toBe('DMG04');

    // The reversal case moves canonical -> source, and only that way.
    fgpcgMergeSetting($reversal);
    DB::transaction($move($source->id));
    expect(DB::table('trx_rme_registration_consents')->where('id', $consent)->value('patient_id'))->toBe($source->id);

    // Review M-1: a committed reversal_required case moves back only the consents
    // its manifest lists; one signed for the canonical patient after the merge stays.
    $later = fgpcgConsent($branch, $canonical);
    fgpcgMergeSetting($reversal);
    $unlisted = fgpcgRefusal(fn () => DB::table('trx_rme_registration_consents')->where('id', $later)->update(['patient_id' => $source->id]));
    expect($unlisted[0] ?? null)->toBe('DMG05')->and($unlisted[1] ?? '')->toContain('does not authorise patient')
        ->and(DB::table('trx_rme_registration_consents')->where('id', $later)->value('patient_id'))->toBe($canonical->id);

    // A manifest whose consent list is not an array authorises nothing (fail closed).
    DB::table('trx_patient_merge_cases')->where('id', $reversal)->update(['moved_records' => json_encode(['tables' => ['trx_rme_registration_consents' => ['x' => $later]]])]);
    expect(fgpcgRefusal(fn () => DB::table('trx_rme_registration_consents')->where('id', $later)->update(['patient_id' => $source->id]))[0] ?? null)->toBe('DMG05');

    // Cleared: refused again.
    fgpcgMergeSetting(null);
    expect(fgpcgRefusal($move($canonical->id))[0] ?? null)->toBe('DMG05');
})->skip(fn () => ! fgpcgPg(), 'PostgreSQL triggers');

it('sets the merge setting for the current transaction only (review L-4)', function () {
    $source = (string) file_get_contents(app_path('Modules/PatientMerge/Repositories/PatientMergeOwnershipRepository.php'));
    expect($source)->toContain("SELECT set_config('\".self::MERGE_CASE_SETTING.\"', ?, true)");

    // Behaviour, on a second connection outside the test transaction: inside a
    // committed transaction the setting is visible; after COMMIT it is gone.
    config(['database.connections.fgpcg_second' => config('database.connections.'.config('database.default'))]);
    $default = config('database.default');
    $second = DB::connection('fgpcg_second');

    try {
        config(['database.default' => 'fgpcg_second']);
        $inside = $second->transaction(function () use ($second): ?string {
            fgpcgMergeSetting(424242);

            return $second->scalar("SELECT current_setting('dms.patient_merge_case_id', true)");
        });
        $after = $second->scalar("SELECT current_setting('dms.patient_merge_case_id', true)");
    } finally {
        config(['database.default' => $default]);
        DB::purge('fgpcg_second');
    }

    expect($inside)->toBe('424242')->and($after)->toBeIn([null, '']);
})->skip(fn () => ! fgpcgPg(), 'PostgreSQL settings');

it('moves a consumed consent only to the patient its visit already belongs to (IR-1)', function () {
    [$branch, $source] = fgpcgFixture();
    $canonical = Patient::factory()->create(['branch_id' => $branch->id]);
    $consent = fgpcgConsent($branch, $source);
    $visit = fgpcgVisit($branch, $source, $consent);
    $merging = fgpcgMergeCase($source, $canonical, PatientMergeStatus::MERGING);
    $reversal = fgpcgMergeCase($source, $canonical, PatientMergeStatus::REVERSAL_REQUIRED, [$consent]);
    $consentPatient = fn () => DB::table('trx_rme_registration_consents')->where('id', $consent)->value('patient_id');
    $move = fn (int $to) => fn () => DB::table('trx_rme_registration_consents')->where('id', $consent)->update(['patient_id' => $to]);

    // An authorised merge, but the visit still belongs to the source: refused, nothing moves.
    fgpcgMergeSetting($merging);
    $refusal = fgpcgRefusal($move($canonical->id));
    expect($refusal[0] ?? null)->toBe('DMG05')
        ->and($refusal[1] ?? '')->toContain('the visit that consumed this consent does not belong to patient')
        ->and($consentPatient())->toBe($source->id);

    // Visit first (registry order), then the consent: accepted.
    DB::table('trx_clinic_visits')->where('id', $visit->id)->update(['patient_id' => $canonical->id]);
    DB::transaction($move($canonical->id));
    expect($consentPatient())->toBe($canonical->id);

    // Reversal: the visit staying with the canonical patient refuses the move back.
    fgpcgMergeSetting($reversal);
    expect(fgpcgRefusal($move($source->id))[0] ?? null)->toBe('DMG05')
        ->and($consentPatient())->toBe($canonical->id);
    DB::table('trx_clinic_visits')->where('id', $visit->id)->update(['patient_id' => $source->id]);
    DB::transaction($move($source->id));
    expect($consentPatient())->toBe($source->id);
    fgpcgMergeSetting(null);
})->skip(fn () => ! fgpcgPg(), 'PostgreSQL triggers');

it('refuses a raw query-builder delete of a linked visit, not only an Eloquent one (DMG07)', function () {
    [$branch, $patient] = fgpcgFixture();
    $visit = fgpcgVisit($branch, $patient, fgpcgConsent($branch, $patient));

    $refusal = fgpcgRefusal(fn () => DB::table('trx_clinic_visits')->whereIn('id', [$visit->id])->delete());
    $statement = fgpcgRefusal(fn () => DB::delete('DELETE FROM trx_clinic_visits WHERE id = ?', [$visit->id]));

    expect($refusal[0] ?? null)->toBe('DMG07')->and($statement[0] ?? null)->toBe('DMG07')
        ->and(DB::table('trx_clinic_visits')->where('id', $visit->id)->exists())->toBeTrue();
})->skip(fn () => ! fgpcgPg(), 'PostgreSQL triggers');

// --- Switch guard ---------------------------------------------------------------------

it('never deletes, truncates, re-keys or returns a switch to INACTIVE (AM-1)', function () {
    fgpcgSwitch('INACTIVE');
    fgpcgSwitch('INACTIVE');
    fgpcgSwitch('ACTIVE');
    fgpcgSwitch('SUSPENDED');
    fgpcgSwitch('ACTIVE');

    $row = fn () => DB::table('sys_enforcement_switches')->where('key', FGPCG_SWITCH);
    $back = fgpcgRefusal(fn () => $row()->update(['state' => 'INACTIVE']));
    expect($back[0] ?? null)->toBe('DMG06')->and($back[1] ?? '')->toContain('no return to INACTIVE once ACTIVE');

    fgpcgSwitch('SUSPENDED');
    $back = fgpcgRefusal(fn () => $row()->update(['state' => 'INACTIVE']));
    $rekey = fgpcgRefusal(fn () => $row()->update(['key' => 'another_gate']));
    $delete = fgpcgRefusal(fn () => $row()->delete());
    $truncate = fgpcgRefusal(fn () => DB::statement('TRUNCATE sys_enforcement_switches'));

    foreach ([$back, $rekey, $delete, $truncate] as $refusal) {
        expect($refusal[0] ?? null)->toBe('DMG06');
    }
    expect($row()->value('state'))->toBe('SUSPENDED');
})->skip(fn () => ! fgpcgPg(), 'PostgreSQL triggers');

it('never deletes, truncates, re-keys, moves or returns a branch switch to INACTIVE (AM-1)', function () {
    $branch = Branch::factory()->create();
    $other = Branch::factory()->create();
    $insert = fn (string $state) => DB::table('sys_enforcement_switch_branches')->updateOrInsert(
        ['switch_key' => FGPCG_SWITCH, 'branch_id' => $branch->id],
        ['state' => $state, 'changed_at' => now(), 'reason' => 'synthetic test transition', 'created_at' => now(), 'updated_at' => now()],
    );

    $insert('INACTIVE');
    $insert('ACTIVE');
    $insert('SUSPENDED');
    $insert('ACTIVE');

    $row = fn () => DB::table('sys_enforcement_switch_branches')->where('switch_key', FGPCG_SWITCH)->where('branch_id', $branch->id);
    $back = fgpcgRefusal(fn () => $row()->update(['state' => 'INACTIVE']));
    expect($back[0] ?? null)->toBe('DMG06');

    $rekey = fgpcgRefusal(fn () => $row()->update(['switch_key' => 'another_gate']));
    $move = fgpcgRefusal(fn () => $row()->update(['branch_id' => $other->id]));
    $delete = fgpcgRefusal(fn () => $row()->delete());
    $truncate = fgpcgRefusal(fn () => DB::statement('TRUNCATE sys_enforcement_switch_branches'));

    foreach ([$rekey, $move, $delete, $truncate] as $refusal) {
        expect($refusal[0] ?? null)->toBe('DMG06');
    }
    expect($row()->value('state'))->toBe('ACTIVE');
})->skip(fn () => ! fgpcgPg(), 'PostgreSQL triggers');

it('enforces a branch ACTIVE insert only at that branch', function () {
    [$branch, $patient] = fgpcgFixture();
    [$other, $otherPatient] = fgpcgFixture();

    DB::table('sys_enforcement_switch_branches')->insert([
        'switch_key' => FGPCG_SWITCH, 'branch_id' => $branch->id, 'state' => 'ACTIVE',
        'changed_at' => now(), 'reason' => 'synthetic branch activation', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $blocked = fgpcgRefusal(fn () => fgpcgVisit($branch, $patient, null));
    expect($blocked[0] ?? null)->toBe('DMG02');

    $allowed = fgpcgVisit($other, $otherPatient, null);
    expect($allowed->id)->toBeGreaterThan(0);
})->skip(fn () => ! fgpcgPg(), 'PostgreSQL triggers');

// --- Migration --------------------------------------------------------------------------

it('reverses the guard migration cleanly and installs it again', function () {
    $path = database_path('migrations/2026_12_06_100004_install_previsit_consent_gate_guards.php');
    $count = fn (): int => (int) DB::scalar("SELECT count(*) FROM pg_trigger t JOIN pg_proc p ON p.oid = t.tgfoid JOIN pg_class c ON c.oid = t.tgrelid WHERE NOT t.tgisinternal AND c.relnamespace = current_schema()::regnamespace AND p.proname IN ('dms_previsit_consent_insert_guard', 'dms_previsit_consent_link_guard', 'dms_registration_consent_guard', 'dms_enforcement_switch_guard')");

    expect($count())->toBe(7);
    (require $path)->down();
    expect($count())->toBe(0);
    (require $path)->up();
    (require $path)->up();
    expect($count())->toBe(7);
})->skip(fn () => ! fgpcgPg(), 'PostgreSQL triggers');

it('reverses the branch-guard migration cleanly and installs it again', function () {
    $path = database_path('migrations/2026_12_22_100002_install_branch_scoped_previsit_consent_gate_guards.php');
    $count = fn (): int => (int) DB::scalar("SELECT count(*) FROM pg_trigger t JOIN pg_proc p ON p.oid = t.tgfoid JOIN pg_class c ON c.oid = t.tgrelid WHERE NOT t.tgisinternal AND c.relnamespace = current_schema()::regnamespace AND p.proname = 'dms_enforcement_switch_branch_guard'");

    expect($count())->toBe(2);
    (require $path)->down();
    expect($count())->toBe(0);
    (require $path)->up();
    (require $path)->up();
    expect($count())->toBe(2)
        ->and(DB::table('trx_rme_registration_consents')->count())->toBeGreaterThanOrEqual(0);
})->skip(fn () => ! fgpcgPg(), 'PostgreSQL triggers');

it('is declared a critical-gate suite (CG-19)', function () {
    expect(config('ci_runner.critical_gate_mandatory_suites'))
        ->toContain('tests/Feature/Foundation/FoundationGovernancePrevisitConsentGateSchemaTest.php')
        ->toContain('tests/Feature/PatientMerge/PatientMergeRegistrationConsentTest.php');
});
