<?php

/*
| RME-PREVISIT-CONSENT-GATE-1 PR-C — the Owner switch command and the read-only
| check (68jm OD-PVC-13, OD-PVC-7, 68jn C as amended by 68jo AM-1).
|
| - rme:previsit-consent-gate:enforce: dry run by default; ACTIVE needs approved
|   wording and an empty registered/waiting queue (T52); SUSPENDED always
|   allowed; INACTIVE never offered; --apply writes the switch and an
|   append-only audit row; outside local/testing it refuses without the owner
|   connection; a rollback leaves every consent, link and audit row (T53).
| - foundation:previsit-consent-gate-check: read-only; exit 0 only without
|   DRIFT or post-activation anomaly (T36).
|
| PostgreSQL 16; synthetic identities and the synthetic template only. Selected
| by the `FoundationGovernance` critical-gate token in both runner variants and
| declared in critical_gate_mandatory_suites (CG-19).
*/

use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Consent\Models\RmeRegistrationConsent;
use App\Modules\Consent\Repositories\RmeRegistrationConsentRepository;
use App\Modules\Consent\Services\PrevisitConsentGateOwnerService;
use App\Modules\Consent\Support\RegistrationConsentStatus;
use App\Modules\LabOrder\Models\AuditLog;
use App\Support\Storage\ClinicalEvidenceStorage;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Fixtures/consent/previsit-consent-gate-helpers.php';

const PCGC_ENFORCE = 'rme:previsit-consent-gate:enforce';

const PCGC_CHECK = 'foundation:previsit-consent-gate-check';

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-06 16:30:00', 'UTC'));
    pcgBoot();
    $this->fo = pcgFrontOffice($this->a);
    $this->patient = pcgPatient($this->a);
});

afterEach(function () {
    Carbon::setTestNow();
});

function pcgcSwitchRow(): ?object
{
    return DB::table('sys_enforcement_switches')->where('key', 'previsit_consent_gate')->first();
}

/** [exit code, output] of an artisan call. */
function pcgcRun(string $command, array $options = []): array
{
    // --actor is required with --apply (L-5). An explicit null leaves it out,
    // to test the refusal; otherwise a synthetic Owner account is named.
    if (! empty($options['--apply']) && ! array_key_exists('--actor', $options)) {
        $options['--actor'] = (string) userInRole('Owner')->id;
    }

    $options = array_filter($options, fn ($value) => $value !== null);

    $code = Artisan::call($command, $options);

    return [$code, Artisan::output()];
}

it('dry run by default: reports and writes nothing', function () {
    [$code, $output] = pcgcRun(PCGC_ENFORCE, ['--state' => 'ACTIVE', '--reason' => 'Aktivasi uji sintetis.']);

    expect($code)->toBe(0)
        ->and($output)->toContain('DRY RUN')
        ->and(pcgcSwitchRow())->toBeNull()
        ->and(AuditLog::query()->where('entity_type', 'sys_enforcement_switches')->count())->toBe(0);
});

it('never offers INACTIVE and requires a real reason', function (array $options) {
    [$code, $output] = pcgcRun(PCGC_ENFORCE, $options + ['--apply' => true]);

    expect($code)->toBe(1)
        ->and($output)->toContain('REFUSED')
        ->and(pcgcSwitchRow())->toBeNull();
})->with([
    'INACTIVE' => [['--state' => 'INACTIVE', '--reason' => 'Kembali ke awal sintetis.']],
    'no state' => [['--reason' => 'Alasan sintetis yang cukup.']],
    'unknown state' => [['--state' => 'OFF', '--reason' => 'Alasan sintetis yang cukup.']],
    'short reason' => [['--state' => 'SUSPENDED', '--reason' => 'pendek']],
]);

it('T52 refuses ACTIVE while a visit is registered or waiting at an RME branch, and while the wording is pending', function () {
    $open = pcgRegister($this->a, $this->patient, $this->fo);

    [$code, $output] = pcgcRun(PCGC_ENFORCE, ['--state' => 'ACTIVE', '--reason' => 'Aktivasi uji sintetis.', '--apply' => true]);
    expect($code)->toBe(1)
        ->and($output)->toContain('OD-PVC-7')
        ->and(pcgcSwitchRow())->toBeNull();

    pcgVisits()->transitionStatus($open, ClinicVisit::STATUS_CANCELLED, $this->fo);

    // Pending wording still fails closed, even when the isolated candidate ships the proposed approved-state flag.
    $pendingTemplates = (require config_path('rme_consent.php'))['registration_templates'];
    $pendingTemplates['PERSETUJUAN_UMUM']['wording_status'] = 'pending';
    config()->set('rme_consent.registration_template', 'PERSETUJUAN_UMUM');
    config()->set('rme_consent.registration_templates', $pendingTemplates);

    [$code, $output] = pcgcRun(PCGC_ENFORCE, ['--state' => 'ACTIVE', '--reason' => 'Aktivasi uji sintetis.', '--apply' => true]);
    expect($code)->toBe(1)
        ->and($output)->toContain('OD-PVC-2')
        ->and(pcgcSwitchRow())->toBeNull();
});

it('T52 the open-queue count is repeated under the write lock at apply time', function () {
    pcgRegister($this->a, $this->patient, $this->fo);

    expect(fn () => app(RmeRegistrationConsentRepository::class)->applySwitch(
        config('database.default'), 'previsit_consent_gate', 'ACTIVE', 'Aktivasi uji sintetis.', null, null, [(int) $this->a->id], true,
    ))->toThrow(RuntimeException::class);

    expect(pcgcSwitchRow())->toBeNull();
});

it('activates in the Owner order and the check then reports a consistent, anomaly-free gate', function () {
    $owner = userInRole('Owner');

    [$code, $output] = pcgcRun(PCGC_ENFORCE, ['--state' => 'ACTIVE', '--reason' => 'Aktivasi uji sintetis.', '--activation-ref' => 'SYN-REF-1', '--actor' => (string) $owner->id, '--apply' => true]);

    expect($code)->toBe(0)
        ->and($output)->toContain('APPLIED')
        ->and(pcgcSwitchRow()->state)->toBe('ACTIVE')
        ->and((int) pcgcSwitchRow()->changed_by)->toBe((int) $owner->id)
        ->and(pcgcSwitchRow()->activation_ref)->toBe('SYN-REF-1');

    $audit = AuditLog::query()->where('entity_type', 'sys_enforcement_switches')->sole();
    expect($audit->old_values)->toMatchArray(['state' => 'INACTIVE'])
        ->and($audit->new_values)->toMatchArray(['state' => 'ACTIVE', 'reason_length' => 22])
        ->and(json_encode($audit->new_values))->not->toContain('Aktivasi');

    // Switch ACTIVE, flag still OFF: DRIFT, non-zero exit (and the gate is on).
    [$code, $output] = pcgcRun(PCGC_CHECK);
    expect($code)->toBe(1)->and($output)->toContain('DRIFT_FLAG_OFF_SWITCH_ACTIVE');

    pcgFlag(true);
    $consent = pcgSign($this->patient, $this->fo);
    pcgRegister($this->a, $this->patient, $this->fo, $consent->id);

    [$code, $output] = pcgcRun(PCGC_CHECK);
    expect($code)->toBe(0)->and($output)->toContain('CONSISTENT_ON')->and($output)->toContain('OK');

    // No change is reported as such and writes nothing.
    [$code, $output] = pcgcRun(PCGC_ENFORCE, ['--state' => 'ACTIVE', '--reason' => 'Aktivasi uji sintetis.', '--apply' => true]);
    expect($code)->toBe(0)->and($output)->toContain('No change')
        ->and(AuditLog::query()->where('entity_type', 'sys_enforcement_switches')->count())->toBe(1);
});

it('T53 rollback to SUSPENDED stops every registration and leaves consents, links and audit rows intact; INACTIVE never returns', function () {
    pcgcRun(PCGC_ENFORCE, ['--state' => 'ACTIVE', '--reason' => 'Aktivasi uji sintetis.', '--apply' => true]);
    pcgFlag(true);
    $consent = pcgSign($this->patient, $this->fo);
    $visit = pcgRegister($this->a, $this->patient, $this->fo, $consent->id);
    $unused = pcgSign($this->patient, $this->fo);
    $auditsBefore = AuditLog::query()->count();

    // Owner rollback order: flag OFF, then the switch to SUSPENDED.
    pcgFlag(false);
    [$code] = pcgcRun(PCGC_ENFORCE, ['--state' => 'SUSPENDED', '--reason' => 'Rollback uji sintetis.', '--apply' => true]);
    expect($code)->toBe(0)->and(pcgcSwitchRow()->state)->toBe('SUSPENDED');

    // Off, consistent.
    [$code, $output] = pcgcRun(PCGC_CHECK);
    expect($code)->toBe(0)->and($output)->toContain('SUSPENDED');

    // Evidence intact.
    expect(RmeRegistrationConsent::query()->count())->toBe(2)
        ->and((int) $visit->fresh()->registration_consent_id)->toBe((int) $consent->id)
        ->and(AuditLog::query()->count())->toBe($auditsBefore + 1);

    // Stop state: even the valid unused consent registers nothing.
    try {
        pcgRegister($this->a, $this->patient, $this->fo, $unused->id);
        $refusal = null;
    } catch (ValidationException $e) {
        $refusal = $e->errors()['registration_consent_id'][0] ?? null;
    }
    expect($refusal)->toBe(RegistrationConsentStatus::SUSPENDED_MESSAGE)
        ->and(ClinicVisit::count())->toBe(1);

    // INACTIVE is offered by nothing: not the command, not a direct write.
    [$code] = pcgcRun(PCGC_ENFORCE, ['--state' => 'INACTIVE', '--reason' => 'Kembali ke awal sintetis.', '--apply' => true]);
    expect($code)->toBe(1)
        ->and(pcgSqlState(fn () => DB::table('sys_enforcement_switches')->where('key', 'previsit_consent_gate')->update(['state' => 'INACTIVE'])))->toBe('DMG06')
        ->and(pcgSqlState(fn () => DB::table('sys_enforcement_switches')->where('key', 'previsit_consent_gate')->delete()))->toBe('DMG06');
});

it('refuses --apply outside local/testing when the owner connection is not configured', function () {
    $original = app()->environment();
    app()->detectEnvironment(fn () => 'production');

    try {
        [$code, $output] = pcgcRun(PCGC_ENFORCE, ['--state' => 'SUSPENDED', '--reason' => 'Penghentian uji sintetis.', '--apply' => true]);
    } finally {
        app()->detectEnvironment(fn () => $original);
    }

    expect($code)->toBe(1)
        ->and($output)->toContain('pgsql_migrate')
        ->and(pcgcSwitchRow())->toBeNull();
});

it('refuses an --actor that is not an active account', function () {
    [$code, $output] = pcgcRun(PCGC_ENFORCE, ['--state' => 'SUSPENDED', '--reason' => 'Penghentian uji sintetis.', '--actor' => '999999', '--apply' => true]);

    expect($code)->toBe(1)->and($output)->toContain('--actor')->and(pcgcSwitchRow())->toBeNull();
});

it('T36 the check exits non-zero on drift and on every post-activation anomaly, and writes nothing', function () {
    [$code, $output] = pcgcRun(PCGC_CHECK);
    expect($code)->toBe(0)->and($output)->toContain('CONSISTENT_OFF');

    pcgFlag(true);
    [$code, $output] = pcgcRun(PCGC_CHECK, ['--json' => true]);
    $report = json_decode($output, true);
    expect($code)->toBe(1)
        ->and($report['findings'])->toContain('DRIFT_FLAG_ON_SWITCH_INACTIVE')
        ->and($report['enforced'])->toBeTrue();

    // The trace a bypass writer would leave (a visit without a consent dated after
    // the activation). It is written while the switch is still INACTIVE, so no
    // guard is disabled; its created_at places it after the activation.
    $bypass = ClinicVisit::factory()->create([
        'branch_id' => $this->a->id,
        'patient_id' => $this->patient->id,
        'status' => ClinicVisit::STATUS_CANCELLED,
        'created_at' => now()->addMinutes(5),
    ]);

    pcgcRun(PCGC_ENFORCE, ['--state' => 'ACTIVE', '--reason' => 'Aktivasi uji sintetis.', '--apply' => true]);
    $consent = pcgSign($this->patient, $this->fo);
    pcgRegister($this->a, $this->patient, $this->fo, $consent->id);

    // And a consent file disappears from the evidence disk.
    ClinicalEvidenceStorage::disk()->delete(DB::table('trx_rme_registration_consents')->where('id', $consent->id)->value('signature_path'));

    $counts = [ClinicVisit::withTrashed()->count(), RmeRegistrationConsent::count(), AuditLog::count(), DB::table('sys_enforcement_switches')->count()];

    [$code, $output] = pcgcRun(PCGC_CHECK, ['--json' => true]);
    $report = json_decode($output, true);

    expect($code)->toBe(1)
        ->and($report['consistency'])->toBe('CONSISTENT_ON')
        ->and($report['anomalies']['null_link_visits'])->toBe([(int) $bypass->id])
        ->and($report['anomalies']['evidence_failures'])->toBe([['registration_consent_id' => (int) $consent->id, 'reason' => 'signature_missing']])
        ->and($report['findings'])->toContain('VISITS_WITHOUT_CONSENT_AFTER_ACTIVATION')
        ->and($report['findings'])->toContain('EVIDENCE_VERIFICATION_FAILED')
        ->and($output)->not->toContain($this->patient->name)
        ->and([ClinicVisit::withTrashed()->count(), RmeRegistrationConsent::count(), AuditLog::count(), DB::table('sys_enforcement_switches')->count()])->toBe($counts);
});

/*
|--------------------------------------------------------------------------
| Review round 1 (L-4, L-5, L-7)
|--------------------------------------------------------------------------
*/

it('L-5 --apply requires an actor, so every audit row names who changed the switch', function () {
    [$code, $output] = pcgcRun(PCGC_ENFORCE, ['--state' => 'SUSPENDED', '--reason' => 'Penghentian uji sintetis.', '--actor' => null, '--apply' => true]);

    expect($code)->toBe(1)->and($output)->toContain('--actor')
        ->and(pcgcSwitchRow())->toBeNull()
        ->and(AuditLog::query()->where('entity_type', 'sys_enforcement_switches')->count())->toBe(0);

    // A dry run needs none.
    [$code] = pcgcRun(PCGC_ENFORCE, ['--state' => 'SUSPENDED', '--reason' => 'Penghentian uji sintetis.']);
    expect($code)->toBe(0);

    [$code] = pcgcRun(PCGC_ENFORCE, ['--state' => 'SUSPENDED', '--reason' => 'Penghentian uji sintetis.', '--apply' => true]);
    expect($code)->toBe(0)
        ->and(AuditLog::query()->where('entity_type', 'sys_enforcement_switches')->sole()->performed_by)->not->toBeNull();
});

it('L-4 apply() and applySwitch() assert the target state and the wording themselves, without plan()', function () {
    $owner = app(PrevisitConsentGateOwnerService::class);
    $actor = (int) userInRole('Owner')->id;
    $connection = (string) config('database.default');

    expect(fn () => $owner->apply('INACTIVE', 'Kembali ke awal sintetis.', $actor, null, $connection))->toThrow(RuntimeException::class)
        ->and(fn () => $owner->apply('ACTIVE', 'pendek', $actor, null, $connection))->toThrow(RuntimeException::class)
        ->and(fn () => $owner->apply('SUSPENDED', 'Penghentian uji sintetis.', null, null, $connection))->toThrow(RuntimeException::class)
        ->and(fn () => app(RmeRegistrationConsentRepository::class)->applySwitch($connection, 'previsit_consent_gate', 'INACTIVE', 'Kembali ke awal sintetis.', $actor, null, [], false))->toThrow(RuntimeException::class);

    $pendingTemplates = (require config_path('rme_consent.php'))['registration_templates'];
    $pendingTemplates['PERSETUJUAN_UMUM']['wording_status'] = 'pending';
    config()->set('rme_consent.registration_template', 'PERSETUJUAN_UMUM');
    config()->set('rme_consent.registration_templates', $pendingTemplates);
    expect(fn () => $owner->apply('ACTIVE', 'Aktivasi uji sintetis.', $actor, null, $connection))->toThrow(RuntimeException::class, 'OD-PVC-2')
        ->and(pcgcSwitchRow())->toBeNull();
});

it('L-7 the open-queue count runs while the visit table is locked against writes', function () {
    $base = config('database.connections.'.config('database.default'));
    config()->set('database.connections.pcgc_probe', $base);
    DB::purge('pcgc_probe');
    $probe = DB::connection('pcgc_probe');
    $outcomes = [];

    // A probe from a second session at the moment the count runs: an insert
    // into trx_clinic_visits must wait for the activation's SHARE lock. The row
    // is deliberately invalid, so without the lock it would fail on a constraint
    // instead (and nothing can ever be committed).
    DB::listen(function ($query) use ($probe, &$outcomes): void {
        if (! str_contains($query->sql, 'count(*)') || ! str_contains($query->sql, 'trx_clinic_visits')) {
            return;
        }

        try {
            $probe->statement("SET lock_timeout = '300ms'");
            $probe->table('trx_clinic_visits')->insert(['visit_number' => null]);
            $outcomes[] = 'inserted';
        } catch (QueryException $e) {
            $outcomes[] = (string) ($e->errorInfo[0] ?? '');
        }
    });

    try {
        app(RmeRegistrationConsentRepository::class)->applySwitch(
            (string) config('database.default'), 'previsit_consent_gate', 'ACTIVE', 'Aktivasi uji sintetis.', (int) userInRole('Owner')->id, null, [(int) $this->a->id], true,
        );
    } finally {
        DB::purge('pcgc_probe');
    }

    expect($outcomes)->toBe(['55P03'])
        ->and(pcgcSwitchRow()->state)->toBe('ACTIVE');
});
