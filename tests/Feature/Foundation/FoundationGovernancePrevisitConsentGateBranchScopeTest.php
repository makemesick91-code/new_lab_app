<?php

/*
| ODAS-SUNU-PILOT-SIMPLIFICATION-15 Amendment 03 — branch-scoped General Consent
| activation. SPN4 can be ACTIVE while other RME branches keep pre-activation
| behaviour. MAIN stays non-RME. Rollback is SUSPENDED, never INACTIVE.
|
| PostgreSQL 16; synthetic identities and the synthetic template only. Selected
| by the `FoundationGovernance` critical-gate token. Formal UAT is NOT RUN here.
*/

use App\Modules\Branch\Models\Branch;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Consent\Models\RmeRegistrationConsent;
use App\Modules\Consent\Repositories\RmeRegistrationConsentRepository;
use App\Modules\Consent\Services\PrevisitConsentGateOwnerService;
use App\Modules\Consent\Services\RegistrationConsentGate;
use App\Modules\Consent\Services\RmeRegistrationConsentService;
use App\Modules\Consent\Support\RegistrationConsentStatus;
use App\Modules\LabOrder\Models\AuditLog;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Fixtures/consent/previsit-consent-gate-helpers.php';

const PCGBR_ENFORCE = 'rme:previsit-consent-gate:enforce';
const PCGBR_CHECK = 'foundation:previsit-consent-gate-check';
const PCGBR_BLOCKED = 'Pendaftaran kunjungan tidak dapat dilakukan karena pasien belum menandatangani formulir persetujuan yang diwajibkan.';
const PCGBR_WORDING_HASH = '9aca558f178d00495f5566701f023d122c51843a38c336759c16ce6a6381f442';

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-06 16:30:00', 'UTC'));
    pcgBoot();
    $this->spn4 = Branch::factory()->create(['code' => 'SPN4', 'name' => 'Cabang Sunu Sintetis', 'is_active' => true, 'is_rme_enabled' => true]);
    $this->foA = pcgFrontOffice($this->a);
    $this->foB = pcgFrontOffice($this->b);
    $this->foS = pcgFrontOffice($this->spn4);
    $this->patientA = pcgPatient($this->a, ['ktp_number' => '7371000000001001']);
    $this->patientB = pcgPatient($this->b, ['ktp_number' => '7371000000001002']);
    $this->patientS = pcgPatient($this->spn4, ['ktp_number' => '7371000000001004']);
});

afterEach(function () {
    Carbon::setTestNow();
});

function pcgbrRefusal(Closure $call, string $key = 'registration_consent_id'): ?string
{
    try {
        $call();
    } catch (ValidationException $e) {
        return $e->errors()[$key][0] ?? ('other: '.json_encode($e->errors()));
    }

    return null;
}

function pcgbrRun(array $options = []): array
{
    if (! empty($options['--apply']) && ! array_key_exists('--actor', $options)) {
        $options['--actor'] = (string) userInRole('Owner')->id;
    }

    $options = array_filter($options, fn ($value) => $value !== null);
    $code = Artisan::call(PCGBR_ENFORCE, $options);

    return [$code, Artisan::output()];
}

function pcgbrPg(): bool
{
    return DB::getDriverName() === 'pgsql';
}

it('keeps the General Consent wording config hash unchanged', function () {
    expect(hash_file('sha256', config_path('rme_consent.php')))->toBe(PCGBR_WORDING_HASH)
        ->and(config('previsit_consent_gate.branch_activation_allowlist'))->toBe(['SPN4'])
        ->and(config('rme_consent.branch_activation_allowlist'))->toBeNull();
});

it('defaults every branch switch to absent INACTIVE and does not activate SPN4', function () {
    expect(DB::table('sys_enforcement_switch_branches')->count())->toBe(0)
        ->and(app(RegistrationConsentGate::class)->branchSwitchState((int) $this->spn4->id))->toBe('INACTIVE')
        ->and(app(RegistrationConsentGate::class)->isEnforcedAt((int) $this->spn4->id))->toBeFalse();
});

it('activates SPN4 only: SPN4 requires consent, other RME branches keep current operations', function () {
    $openElsewhere = pcgRegister($this->a, $this->patientA, $this->foA);

    [$code, $output] = pcgbrRun(['--branch' => 'SPN4', '--state' => 'ACTIVE', '--reason' => 'Aktivasi uji sintetis SPN4.', '--apply' => true]);

    expect($code)->toBe(0)
        ->and($output)->toContain('APPLIED')
        ->and(DB::table('sys_enforcement_switches')->where('key', 'previsit_consent_gate')->exists())->toBeFalse()
        ->and(DB::table('sys_enforcement_switch_branches')->where('branch_id', $this->spn4->id)->value('state'))->toBe('ACTIVE')
        ->and(DB::table('sys_enforcement_switch_branches')->where('branch_id', $this->a->id)->exists())->toBeFalse();

    pcgFlag(true);
    $gate = app(RegistrationConsentGate::class);
    expect($gate->isEnforcedAt((int) $this->spn4->id))->toBeTrue()
        ->and($gate->isEnforcedAt((int) $this->a->id))->toBeFalse()
        ->and($gate->isEnforcedAt((int) $this->b->id))->toBeFalse()
        ->and($gate->consistency())->toBe('CONSISTENT_ON');

    expect(pcgbrRefusal(fn () => pcgRegister($this->spn4, $this->patientS, $this->foS)))->toBe(PCGBR_BLOCKED);

    $consent = pcgSign($this->patientS, $this->foS);
    $visit = pcgRegister($this->spn4, $this->patientS, $this->foS, $consent->id);
    expect((int) $visit->registration_consent_id)->toBe((int) $consent->id);

    $other = pcgRegister($this->b, $this->patientB, $this->foB);
    expect($other->registration_consent_id)->toBeNull()
        ->and($openElsewhere->fresh()->status)->toBe(ClinicVisit::STATUS_REGISTERED);

    [$check, $checkOut] = [Artisan::call(PCGBR_CHECK), Artisan::output()];
    expect($check)->toBe(0)->and($checkOut)->toContain('CONSISTENT_ON')->and($checkOut)->toContain('OK');
});

it('lets two allowlisted branches transition independently', function () {
    config()->set('previsit_consent_gate.branch_activation_allowlist', ['PCGA', 'PCGB', 'SPN4']);

    [$code] = pcgbrRun(['--branch' => 'PCGA', '--state' => 'ACTIVE', '--reason' => 'Aktivasi uji sintetis cabang A.', '--apply' => true]);
    expect($code)->toBe(0);

    pcgFlag(true);
    expect(pcgbrRefusal(fn () => pcgRegister($this->a, $this->patientA, $this->foA)))->toBe(PCGBR_BLOCKED);
    expect(pcgRegister($this->b, $this->patientB, $this->foB)->registration_consent_id)->toBeNull();

    // Activation needs an empty queue at that branch. The visit above proved B
    // still ran without consent; close it before B's own Owner activation.
    ClinicVisit::query()->where('branch_id', $this->b->id)->update(['status' => ClinicVisit::STATUS_CANCELLED]);

    [$code] = pcgbrRun(['--branch' => 'PCGB', '--state' => 'ACTIVE', '--reason' => 'Aktivasi uji sintetis cabang B.', '--apply' => true]);
    expect($code)->toBe(0);
    $patientB2 = pcgPatient($this->b, ['ktp_number' => '7371000000001003']);
    expect(pcgbrRefusal(fn () => pcgRegister($this->b, $patientB2, $this->foB)))->toBe(PCGBR_BLOCKED);

    [$code] = pcgbrRun(['--branch' => 'PCGA', '--state' => 'SUSPENDED', '--reason' => 'Rollback uji sintetis cabang A.', '--apply' => true]);
    expect($code)->toBe(0);
    expect(pcgbrRefusal(fn () => pcgRegister($this->a, $this->patientA, $this->foA)))->toBe(RegistrationConsentStatus::SUSPENDED_MESSAGE);

    $consentB = pcgSign($patientB2, $this->foB);
    expect(pcgRegister($this->b, $patientB2, $this->foB, $consentB->id)->registration_consent_id)->toBe((int) $consentB->id);
});

it('refuses unauthorized branch activation: MAIN, off-allowlist, unknown, inactive, missing actor, INACTIVE', function () {
    $main = Branch::query()->where('code', Branch::MAIN_CODE)->first();
    expect($main)->not->toBeNull();

    [$code, $output] = pcgbrRun(['--branch' => 'MAIN', '--state' => 'ACTIVE', '--reason' => 'Aktivasi MAIN sintetis.', '--apply' => true]);
    expect($code)->toBe(1)->and($output)->toContain('MAIN');

    [$code, $output] = pcgbrRun(['--branch' => 'MAIN', '--state' => 'SUSPENDED', '--reason' => 'Stop MAIN sintetis.', '--apply' => true]);
    expect($code)->toBe(1)->and($output)->toContain('MAIN');

    [$code, $output] = pcgbrRun(['--branch' => 'PCGA', '--state' => 'ACTIVE', '--reason' => 'Aktivasi cabang di luar daftar.', '--apply' => true]);
    expect($code)->toBe(1)->and($output)->toContain('allowlist');

    [$code, $output] = pcgbrRun(['--branch' => 'PCGA', '--state' => 'SUSPENDED', '--reason' => 'Stop cabang yang belum aktif.', '--apply' => true]);
    expect($code)->toBe(1)->and($output)->toContain('allowlist');

    [$code, $output] = pcgbrRun(['--branch' => 'ZZZZ', '--state' => 'ACTIVE', '--reason' => 'Aktivasi cabang tidak dikenal.', '--apply' => true]);
    expect($code)->toBe(1)->and($output)->toContain('was not found');

    $this->spn4->update(['is_rme_enabled' => false]);
    [$code, $output] = pcgbrRun(['--branch' => 'SPN4', '--state' => 'ACTIVE', '--reason' => 'Aktivasi SPN4 non-RME sintetis.', '--apply' => true]);
    expect($code)->toBe(1)->and($output)->toContain('RME');
    $this->spn4->update(['is_rme_enabled' => true]);

    [$code, $output] = pcgbrRun(['--branch' => 'SPN4', '--state' => 'ACTIVE', '--reason' => 'Aktivasi uji sintetis SPN4.', '--actor' => null, '--apply' => true]);
    expect($code)->toBe(1)->and($output)->toContain('--actor');

    [$code, $output] = pcgbrRun(['--branch' => 'SPN4', '--state' => 'INACTIVE', '--reason' => 'Kembali ke awal sintetis.', '--apply' => true]);
    expect($code)->toBe(1)->and($output)->toContain('INACTIVE');

    expect(DB::table('sys_enforcement_switch_branches')->count())->toBe(0);
});

it('refuses cross-branch consent reuse and out-of-scope capture', function () {
    pcgbrRun(['--branch' => 'SPN4', '--state' => 'ACTIVE', '--reason' => 'Aktivasi uji sintetis SPN4.', '--apply' => true]);
    pcgFlag(true);

    $foreign = pcgSign($this->patientB, $this->foB);
    expect(pcgbrRefusal(fn () => pcgRegister($this->spn4, $this->patientS, $this->foS, $foreign->id)))->not->toBeNull();

    $local = pcgSign($this->patientS, $this->foS);
    expect(pcgbrRefusal(fn () => pcgRegister($this->spn4, $this->patientB, $this->foS, $local->id)))->not->toBeNull();

    // CG-05: capture is at the operator's working branch. A PCGB desk may sign
    // an SPN4 patient, but the consent is a PCGB consent and cannot register at SPN4.
    $capturedAtB = pcgSign($this->patientS, $this->foB);
    expect((int) $capturedAtB->branch_id)->toBe((int) $this->b->id);
    expect(pcgbrRefusal(fn () => pcgRegister($this->spn4, $this->patientS, $this->foS, $capturedAtB->id)))->not->toBeNull();
});

it('preserves existing patient and visit records across SPN4 activation', function () {
    $prior = pcgRegister($this->a, $this->patientA, $this->foA);
    $patientName = $this->patientA->name;
    $visitCount = ClinicVisit::count();

    pcgbrRun(['--branch' => 'SPN4', '--state' => 'ACTIVE', '--reason' => 'Aktivasi uji sintetis SPN4.', '--apply' => true]);
    pcgFlag(true);

    expect($this->patientA->fresh()->name)->toBe($patientName)
        ->and(ClinicVisit::count())->toBe($visitCount)
        ->and($prior->fresh()->registration_consent_id)->toBeNull()
        ->and($prior->fresh()->status)->toBe(ClinicVisit::STATUS_REGISTERED);

    $doctor = pcgReadyForExamination($prior->fresh());
    pcgVisits()->transitionStatus($prior->fresh(), ClinicVisit::STATUS_IN_PROGRESS, $doctor);
    expect($prior->fresh()->status)->toBe(ClinicVisit::STATUS_IN_PROGRESS);
});

it('refuses missing, invalid, expired and emergency registration at an ACTIVE SPN4', function () {
    pcgbrRun(['--branch' => 'SPN4', '--state' => 'ACTIVE', '--reason' => 'Aktivasi uji sintetis SPN4.', '--apply' => true]);
    pcgFlag(true);

    expect(pcgbrRefusal(fn () => pcgRegister($this->spn4, $this->patientS, $this->foS)))->toBe(PCGBR_BLOCKED);

    $voided = pcgSign($this->patientS, $this->foS);
    app(RmeRegistrationConsentService::class)->void($voided, userInRole('Supervisor RME'), 'Pembatalan sintetis untuk uji gerbang.');
    expect(pcgbrRefusal(fn () => pcgRegister($this->spn4, $this->patientS, $this->foS, $voided->id)))->not->toBeNull();

    $expired = pcgSign($this->patientS, $this->foS);
    Carbon::setTestNow(Carbon::parse('2026-12-07 16:30:00', 'UTC'));
    rmeMakeAdminClinicActive($this->foS, $this->spn4); // a working context is per clinical day
    expect(pcgbrRefusal(fn () => pcgRegister($this->spn4, $this->patientS, $this->foS, $expired->id)))->not->toBeNull();
    Carbon::setTestNow(Carbon::parse('2026-12-06 16:30:00', 'UTC'));
    rmeMakeAdminClinicActive($this->foS, $this->spn4);

    $valid = pcgSign($this->patientS, $this->foS);
    $payload = pcgRegisterPayload($this->spn4, $this->patientS, $valid->id);
    $payload['visit_type'] = ClinicVisit::VISIT_TYPE_EMERGENCY;
    expect(pcgbrRefusal(fn () => pcgVisits()->create($payload, $this->foS)))->toBe(PCGBR_BLOCKED);
    expect(ClinicVisit::query()->where('branch_id', $this->spn4->id)->count())->toBe(0);
});

it('SUSPENDED at SPN4 stops that branch only and never returns to INACTIVE', function () {
    pcgbrRun(['--branch' => 'SPN4', '--state' => 'ACTIVE', '--reason' => 'Aktivasi uji sintetis SPN4.', '--apply' => true]);
    pcgFlag(true);
    $consent = pcgSign($this->patientS, $this->foS);
    $visit = pcgRegister($this->spn4, $this->patientS, $this->foS, $consent->id);
    $unused = pcgSign($this->patientS, $this->foS);
    $audits = AuditLog::query()->count();
    $consents = RmeRegistrationConsent::query()->count();

    pcgFlag(false);
    [$code] = pcgbrRun(['--branch' => 'SPN4', '--state' => 'SUSPENDED', '--reason' => 'Rollback uji sintetis SPN4.', '--apply' => true]);
    expect($code)->toBe(0)
        ->and(DB::table('sys_enforcement_switch_branches')->where('branch_id', $this->spn4->id)->value('state'))->toBe('SUSPENDED');

    expect(pcgbrRefusal(fn () => pcgRegister($this->spn4, $this->patientS, $this->foS, $unused->id)))
        ->toBe(RegistrationConsentStatus::SUSPENDED_MESSAGE);
    expect(pcgRegister($this->a, $this->patientA, $this->foA)->registration_consent_id)->toBeNull();

    expect(RmeRegistrationConsent::query()->count())->toBe($consents)
        ->and((int) $visit->fresh()->registration_consent_id)->toBe((int) $consent->id)
        ->and(AuditLog::query()->count())->toBe($audits + 1);

    [$code] = pcgbrRun(['--branch' => 'SPN4', '--state' => 'INACTIVE', '--reason' => 'Kembali ke awal sintetis.', '--apply' => true]);
    expect($code)->toBe(1);

    if (pcgbrPg()) {
        expect(pcgSqlState(fn () => DB::table('sys_enforcement_switch_branches')->where('branch_id', $this->spn4->id)->update(['state' => 'INACTIVE'])))->toBe('DMG06')
            ->and(pcgSqlState(fn () => DB::table('sys_enforcement_switch_branches')->where('branch_id', $this->spn4->id)->delete()))->toBe('DMG06');
    }
});

it('reads flag and branch switch fresh so a config or row change bites on the next call', function () {
    $gate = app(RegistrationConsentGate::class);
    expect($gate->isEnforcedAt((int) $this->spn4->id))->toBeFalse();

    pcgFlag(true);
    expect($gate->isEnforcedAt((int) $this->spn4->id))->toBeTrue();

    pcgFlag(false);
    pcgBranchSwitch($this->spn4, 'ACTIVE');
    expect($gate->isEnforcedAt((int) $this->spn4->id))->toBeTrue()
        ->and($gate->isEnforcedAt((int) $this->a->id))->toBeFalse()
        ->and($gate->consistency())->toBe('DRIFT_FLAG_OFF_SWITCH_ACTIVE');

    config()->set('previsit_consent_gate.branch_activation_allowlist', ['PCGA']);
    [$code, $output] = pcgbrRun(['--branch' => 'SPN4', '--state' => 'ACTIVE', '--reason' => 'Aktivasi setelah daftar berubah.', '--apply' => true]);
    expect($code)->toBe(1)->and($output)->toContain('allowlist');

    [$code] = pcgbrRun(['--branch' => 'SPN4', '--state' => 'SUSPENDED', '--reason' => 'Rollback setelah daftar berubah.', '--apply' => true]);
    expect($code)->toBe(0)
        ->and(DB::table('sys_enforcement_switch_branches')->where('branch_id', $this->spn4->id)->value('state'))->toBe('SUSPENDED');
});

it('refuses SPN4 activation while that branch queue is open, even if other branches are empty', function () {
    pcgRegister($this->spn4, $this->patientS, $this->foS);

    [$code, $output] = pcgbrRun(['--branch' => 'SPN4', '--state' => 'ACTIVE', '--reason' => 'Aktivasi uji sintetis SPN4.', '--apply' => true]);
    expect($code)->toBe(1)
        ->and($output)->toContain('OD-PVC-7')
        ->and(DB::table('sys_enforcement_switch_branches')->count())->toBe(0);
});

it('serialises branch activation against a concurrent visit write', function () {
    if (! pcgbrPg()) {
        $this->markTestSkipped('PostgreSQL lock');
    }

    $base = config('database.connections.'.config('database.default'));
    config()->set('database.connections.pcgbr_probe', $base);
    DB::purge('pcgbr_probe');
    $probe = DB::connection('pcgbr_probe');
    $outcomes = [];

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
        app(RmeRegistrationConsentRepository::class)->applyBranchSwitch(
            (string) config('database.default'),
            'previsit_consent_gate',
            (int) $this->spn4->id,
            'ACTIVE',
            'Aktivasi uji sintetis SPN4.',
            (int) userInRole('Owner')->id,
            null,
            true,
        );
    } finally {
        DB::purge('pcgbr_probe');
    }

    expect($outcomes)->toBe(['55P03'])
        ->and(DB::table('sys_enforcement_switch_branches')->where('branch_id', $this->spn4->id)->value('state'))->toBe('ACTIVE');
})->skip(fn () => ! pcgbrPg(), 'PostgreSQL lock');

it('enforces the branch insert guard: SPN4 ACTIVE requires consent, other branches do not', function () {
    if (! pcgbrPg()) {
        $this->markTestSkipped('PostgreSQL triggers');
    }

    pcgBranchSwitch($this->spn4, 'ACTIVE');

    $blocked = pcgSqlState(fn () => ClinicVisit::factory()->create([
        'branch_id' => $this->spn4->id,
        'patient_id' => $this->patientS->id,
        'registration_consent_id' => null,
    ]));
    expect($blocked)->toBe('DMG02');

    $allowed = ClinicVisit::factory()->create([
        'branch_id' => $this->a->id,
        'patient_id' => $this->patientA->id,
        'registration_consent_id' => null,
    ]);
    expect($allowed->id)->toBeGreaterThan(0);

    pcgBranchSwitch($this->spn4, 'SUSPENDED');
    $stopped = pcgSqlState(fn () => ClinicVisit::factory()->create([
        'branch_id' => $this->spn4->id,
        'patient_id' => $this->patientS->id,
        'registration_consent_id' => null,
    ]));
    expect($stopped)->toBe('DMG01');
})->skip(fn () => ! pcgbrPg(), 'PostgreSQL triggers');

it('rolls the branch-guard migration back and forward without touching consent evidence', function () {
    if (! pcgbrPg()) {
        $this->markTestSkipped('PostgreSQL triggers');
    }

    $consentCount = RmeRegistrationConsent::query()->count();
    $path = database_path('migrations/2026_12_22_100002_install_branch_scoped_previsit_consent_gate_guards.php');
    $migration = require $path;

    $migration->down();
    expect(DB::scalar("SELECT count(*) FROM pg_proc WHERE proname = 'dms_enforcement_switch_branch_guard'"))->toBe(0);

    $migration->up();
    $migration->up();
    expect(DB::scalar("SELECT count(*) FROM pg_proc WHERE proname = 'dms_enforcement_switch_branch_guard'"))->toBe(1)
        ->and(RmeRegistrationConsent::query()->count())->toBe($consentCount)
        ->and(hash_file('sha256', config_path('rme_consent.php')))->toBe(PCGBR_WORDING_HASH);
})->skip(fn () => ! pcgbrPg(), 'PostgreSQL triggers');

it('is declared a critical-gate suite (CG-19)', function () {
    expect(config('ci_runner.critical_gate_mandatory_suites'))
        ->toContain('tests/Feature/Foundation/FoundationGovernancePrevisitConsentGateBranchScopeTest.php');
});
