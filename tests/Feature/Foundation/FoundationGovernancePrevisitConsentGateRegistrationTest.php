<?php

/*
| RME-PREVISIT-CONSENT-GATE-1 PR-C — the registration gate in
| ClinicVisitService::create() and "Mulai Pemeriksaan" (68jl §4.3, 68jm OD-PVC-1,
| 5, 6, 7, 11, 68jn C as amended by 68jo AM-1, S1).
|
| - Effective rule: enforced if the flag is ON or the switch is ACTIVE; SUSPENDED
|   refuses every registration, with or without a valid consent; it never loosens.
| - Enforced: patient_mode=new refused; the named consent is locked FOR UPDATE and
|   must be the same patient, same branch, unvoided, unused, the same WITA day, an
|   accepted template, with its file and both digests verifying; no role check, so
|   Super Admin is bound; the database refusals map to Indonesian messages.
| - One consent, one visit, also under two concurrent connections.
| - "Mulai Pemeriksaan" needs a linked, unvoided, verifying consent (never a date
|   check); a pre-gate visit (NULL link) is refused while enforced.
| - A visit that consumed a consent is never hard-deleted (PR-B risk B1).
|
| PostgreSQL 16; synthetic identities and the synthetic template only. Selected
| by the `FoundationGovernance` critical-gate token in both runner variants and
| declared in critical_gate_mandatory_suites (CG-19).
*/

use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\ClinicVisit\Requests\StoreClinicVisitRequest;
use App\Modules\ClinicVisit\Services\ClinicVisitService;
use App\Modules\Consent\Exceptions\RegistrationConsentDatabaseRefusal;
use App\Modules\Consent\Interfaces\RmeRegistrationConsentRepositoryInterface;
use App\Modules\Consent\Services\RegistrationConsentGate;
use App\Modules\Consent\Services\RmeRegistrationConsentService;
use App\Modules\Consent\Support\RegistrationConsentStatus;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\Patient\Models\Patient;
use App\Services\Foundation\FeatureFlagService;
use App\Support\Storage\ClinicalEvidenceStorage;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\Database\AppendOnlyOwnerWrite;

require_once __DIR__.'/../../Fixtures/consent/previsit-consent-gate-helpers.php';

const PCGR_BLOCKED = 'Pendaftaran kunjungan tidak dapat dilakukan karena pasien belum menandatangani formulir persetujuan yang diwajibkan.';

beforeEach(function () {
    // 2026-12-06 16:30 UTC = 2026-12-07 00:30 WITA: the clinical day differs from the UTC date.
    Carbon::setTestNow(Carbon::parse('2026-12-06 16:30:00', 'UTC'));
    pcgBoot();
    $this->fo = pcgFrontOffice($this->a);
    $this->patient = pcgPatient($this->a);
});

afterEach(function () {
    Carbon::setTestNow();
});

/** The message on registration_consent_id (or $key) thrown by $call, or null. */
function pcgrRefusal(Closure $call, string $key = 'registration_consent_id'): ?string
{
    try {
        $call();
    } catch (ValidationException $e) {
        return $e->errors()[$key][0] ?? ('other: '.json_encode($e->errors()));
    }

    return null;
}

/*
|--------------------------------------------------------------------------
| Flag / switch matrix (68jn C + AM-1, T36, T51)
|--------------------------------------------------------------------------
*/

it('T28 flag OFF and switch INACTIVE: registration and "Mulai Pemeriksaan" behave exactly as before', function () {
    $visit = pcgRegister($this->a, $this->patient, $this->fo);
    expect($visit->registration_consent_id)->toBeNull()
        ->and($visit->status)->toBe(ClinicVisit::STATUS_REGISTERED);

    $doctor = pcgReadyForExamination($visit);
    pcgVisits()->transitionStatus($visit->fresh(), ClinicVisit::STATUS_IN_PROGRESS, $doctor);

    expect($visit->fresh()->status)->toBe(ClinicVisit::STATUS_IN_PROGRESS);
});

it('T36 T51 decides the effective rule from the flag and the switch and never loosens', function (bool $flag, ?string $switch, bool $enforced, bool $suspended, string $consistency) {
    pcgFlag($flag);

    if ($switch !== null) {
        pcgSwitch($switch);
    }

    $gate = app(RegistrationConsentGate::class);
    expect($gate->isEnforced())->toBe($enforced)
        ->and($gate->isSuspended())->toBe($suspended)
        ->and($gate->consistency())->toBe($consistency);

    $before = ClinicVisit::count();
    $refusal = pcgrRefusal(fn () => pcgRegister($this->a, $this->patient, $this->fo));

    if ($suspended) {
        expect($refusal)->toBe(RegistrationConsentStatus::SUSPENDED_MESSAGE);
    } elseif ($enforced) {
        expect($refusal)->toBe(PCGR_BLOCKED);
    } else {
        expect($refusal)->toBeNull();
    }

    expect(ClinicVisit::count())->toBe($before + ($enforced || $suspended ? 0 : 1));
})->with([
    'OFF / absent' => [false, null, false, false, 'CONSISTENT_OFF'],
    'ON / absent (drift)' => [true, null, true, false, 'DRIFT_FLAG_ON_SWITCH_INACTIVE'],
    'ON / INACTIVE (drift)' => [true, 'INACTIVE', true, false, 'DRIFT_FLAG_ON_SWITCH_INACTIVE'],
    'OFF / ACTIVE (drift, still enforced)' => [false, 'ACTIVE', true, false, 'DRIFT_FLAG_OFF_SWITCH_ACTIVE'],
    'ON / ACTIVE' => [true, 'ACTIVE', true, false, 'CONSISTENT_ON'],
    'OFF / SUSPENDED (rollback)' => [false, 'SUSPENDED', false, true, 'SUSPENDED'],
    'ON / SUSPENDED (drift)' => [true, 'SUSPENDED', true, true, 'DRIFT_FLAG_ON_SWITCH_SUSPENDED'],
]);

it('AM-1 SUSPENDED refuses a registration even with a valid consent, flag on or off', function (bool $flag) {
    $consent = pcgSign($this->patient, $this->fo);
    pcgFlag($flag);
    pcgSwitch('SUSPENDED');

    expect(pcgrRefusal(fn () => pcgRegister($this->a, $this->patient, $this->fo, $consent->id)))
        ->toBe(RegistrationConsentStatus::SUSPENDED_MESSAGE)
        ->and(ClinicVisit::count())->toBe(0)
        ->and(pcgService()->statusFor($this->patient, (int) $this->a->id, $this->fo)->blockedMessage)
        ->toBe(RegistrationConsentStatus::SUSPENDED_MESSAGE);
})->with([true, false]);

it('ACTIVE switch with the flag OFF registers with a valid consent: application and database agree', function () {
    pcgSwitch('ACTIVE');
    $consent = pcgSign($this->patient, $this->fo);

    $visit = pcgRegister($this->a, $this->patient, $this->fo, $consent->id);

    expect((int) $visit->registration_consent_id)->toBe((int) $consent->id)
        ->and($visit->visit_date->toDateString())->toBe('2026-12-07');
});

/*
|--------------------------------------------------------------------------
| The gate at registration (68jl §4.3)
|--------------------------------------------------------------------------
*/

it('T05 registers with a valid consent and links it in the same insert', function () {
    pcgFlag(true);
    $consent = pcgSign($this->patient, $this->fo);

    $visit = pcgRegister($this->a, $this->patient, $this->fo, (string) $consent->id);

    expect($visit->status)->toBe(ClinicVisit::STATUS_REGISTERED)
        ->and((int) $visit->registration_consent_id)->toBe((int) $consent->id)
        ->and($visit->registrationConsent->is($consent))->toBeTrue()
        ->and($consent->visit->is($visit))->toBeTrue();
});

it('T01 T02 T15 T16 refuses an existing or newly created patient without a consent, from any caller, writing no visit', function (mixed $consentId) {
    pcgFlag(true);
    $newlyCreated = pcgPatient($this->a, ['ktp_number' => null]);

    foreach ([$this->patient, $newlyCreated] as $patient) {
        expect(pcgrRefusal(fn () => pcgRegister($this->a, $patient, $this->fo, $consentId)))->toBe(PCGR_BLOCKED);
    }

    expect(ClinicVisit::count())->toBe(0);
})->with(['none' => [null], 'empty' => [''], 'zero' => [0], 'crafted id' => [999999], 'not a number' => ['abc']]);

it('T03 refuses a new-patient registration while enforced, before the patient row is written', function () {
    pcgFlag(true);
    $patients = Patient::count();

    $refusal = pcgrRefusal(fn () => pcgVisits()->create([
        'patient_mode' => 'new',
        'new_patient' => ['name' => 'Pasien Baru Sintetis', 'branch_id' => $this->a->id],
    ], $this->fo));

    expect($refusal)->toBe(ClinicVisitService::MESSAGE_GATE_NEW_PATIENT)
        ->and(Patient::count())->toBe($patients)
        ->and(ClinicVisit::count())->toBe(0);
});

it('T18 binds Super Admin: no consent, and a crafted consent of another patient, are refused', function () {
    pcgFlag(true);
    $superAdmin = userInRole('Super Admin');
    $doctor = Doctor::factory()->create();
    rmeMakeDoctorOnline($doctor, $this->a);
    $otherConsent = pcgSign(pcgPatient($this->a, ['ktp_number' => null]), $this->fo);

    $payload = pcgRegisterPayload($this->a, $this->patient) + ['doctor_id' => $doctor->id];

    expect(pcgrRefusal(fn () => pcgVisits()->create($payload, $superAdmin)))->toBe(PCGR_BLOCKED)
        ->and(pcgrRefusal(fn () => pcgVisits()->create($payload + ['registration_consent_id' => $otherConsent->id], $superAdmin)))->toBe(PCGR_BLOCKED)
        ->and(ClinicVisit::count())->toBe(0);
});

it('T06 T07 T08 refuses a voided consent, another patient\'s consent (no existence leak) and another branch\'s consent', function () {
    pcgFlag(true);
    $supervisor = userInRole('Supervisor RME');

    $voided = pcgSign($this->patient, $this->fo);
    app(RmeRegistrationConsentService::class)->void($voided, $supervisor, 'Salah pemberi persetujuan (sintetis).');

    $foreign = pcgSign(pcgPatient($this->a, ['ktp_number' => null]), $this->fo);
    $otherBranch = pcgSign($this->patient, pcgFrontOffice($this->b));

    expect(pcgrRefusal(fn () => pcgRegister($this->a, $this->patient, $this->fo, $voided->id)))->toBe(RmeRegistrationConsentService::MESSAGE_CONSENT_VOIDED)
        ->and(pcgrRefusal(fn () => pcgRegister($this->a, $this->patient, $this->fo, $foreign->id)))->toBe(PCGR_BLOCKED)
        ->and(pcgrRefusal(fn () => pcgRegister($this->a, $this->patient, $this->fo, 987654)))->toBe(PCGR_BLOCKED)
        ->and(pcgrRefusal(fn () => pcgRegister($this->a, $this->patient, $this->fo, $otherBranch->id)))->toBe(RmeRegistrationConsentService::MESSAGE_OTHER_BRANCH)
        ->and(ClinicVisit::count())->toBe(0);
});

it('T09 refuses a consent whose template version is no longer the accepted one, or whose wording was withdrawn', function (array $overrides) {
    pcgFlag(true);
    $consent = pcgSign($this->patient, $this->fo);
    pcgUseFixtureTemplate($overrides);

    expect(pcgrRefusal(fn () => pcgRegister($this->a, $this->patient, $this->fo, $consent->id)))
        ->toBe(RmeRegistrationConsentService::MESSAGE_TEMPLATE_NOT_ACCEPTED);
})->with([
    'new version' => [['version' => 'sintetis-2']],
    'wording pending again' => [['wording_status' => 'pending']],
]);

it('T10 refuses a consent whose signature file is missing or altered, or whose document no longer verifies', function (string $tamper) {
    pcgFlag(true);
    $consent = pcgSign($this->patient, $this->fo);
    $path = DB::table('trx_rme_registration_consents')->where('id', $consent->id)->value('signature_path');

    match ($tamper) {
        'missing file' => ClinicalEvidenceStorage::disk()->delete($path),
        'altered file' => ClinicalEvidenceStorage::disk()->put($path, ClinicalEvidenceStorage::disk()->get($path).'x'),
        // Simulates a writer with owner rights (before R6-D the runtime could),
        // through the rule 248 test-owner helper, inside the test transaction.
        'altered document' => AppendOnlyOwnerWrite::update(
            DB::connection(),
            'trx_rme_registration_consents',
            fn ($q) => $q->where('id', $consent->id),
            ['consenter_name' => 'Nama Diubah'],
        ),
    };

    expect(pcgrRefusal(fn () => pcgRegister($this->a, $this->patient, $this->fo, $consent->id)))
        ->toBe(RmeRegistrationConsentService::MESSAGE_EVIDENCE)
        ->and(ClinicVisit::count())->toBe(0);
})->with(['missing file', 'altered file', 'altered document']);

it('T11 T13 T21 one consent registers one visit: a second registration, a duplicate submit and a raw insert are refused', function () {
    pcgFlag(true);
    $consent = pcgSign($this->patient, $this->fo);
    $first = pcgRegister($this->a, $this->patient, $this->fo, $consent->id);
    pcgVisits()->transitionStatus($first, ClinicVisit::STATUS_CANCELLED, $this->fo);

    // OD-PVC-6: a cancelled visit's consent stays consumed.
    expect(pcgrRefusal(fn () => pcgRegister($this->a, $this->patient, $this->fo, $consent->id)))
        ->toBe(RegistrationConsentDatabaseRefusal::MESSAGE_USED);

    // The partial UNIQUE index is the last line, whatever the writer.
    expect(pcgSqlState(fn () => ClinicVisit::factory()->create([
        'branch_id' => $this->a->id,
        'patient_id' => $this->patient->id,
        'registration_consent_id' => $consent->id,
    ])))->toBe('23505');

    // A returning patient signs again for the next visit (P1).
    $next = pcgSign($this->patient, $this->fo);
    expect((int) pcgRegister($this->a, $this->patient, $this->fo, $next->id)->registration_consent_id)->toBe((int) $next->id)
        ->and(ClinicVisit::count())->toBe(2);
});

it('T14 a control visit needs its own consent (P1)', function () {
    pcgFlag(true);
    $prior = ClinicVisit::factory()->create([
        'branch_id' => $this->a->id,
        'patient_id' => $this->patient->id,
        'status' => ClinicVisit::STATUS_COMPLETED,
        'visit_date' => '2026-11-30',
    ]);

    $payload = pcgRegisterPayload($this->a, $this->patient) + ['follow_up_of_visit_id' => $prior->id, 'visit_type' => ClinicVisit::VISIT_TYPE_CONTROL];

    expect(pcgrRefusal(fn () => pcgVisits()->create($payload, $this->fo)))->toBe(PCGR_BLOCKED);

    $consent = pcgSign($this->patient, $this->fo);
    $control = pcgVisits()->create($payload + ['registration_consent_id' => $consent->id], $this->fo);

    expect((int) $control->follow_up_of_visit_id)->toBe((int) $prior->id)
        ->and((int) $control->registration_consent_id)->toBe((int) $consent->id);
});

it('T12 refuses a consent signed on an earlier WITA clinical day (P1)', function () {
    pcgFlag(true);
    $consent = pcgSign($this->patient, $this->fo);

    // 2026-12-07 16:00:00 UTC = 2026-12-08 00:00 WITA: the next clinical day.
    Carbon::setTestNow(Carbon::parse('2026-12-07 16:00:00', 'UTC'));
    rmeMakeAdminClinicActive($this->fo, $this->a);

    expect(pcgrRefusal(fn () => pcgRegister($this->a, $this->patient, $this->fo, $consent->id)))
        ->toBe(RmeRegistrationConsentService::MESSAGE_CONSENT_LAPSED)
        ->and(ClinicVisit::count())->toBe(0);
});

it('T22 a failure after validation rolls everything back and leaves the consent unused', function () {
    pcgFlag(true);
    $consent = pcgSign($this->patient, $this->fo);
    // The first visit of the branch on the day gets queue number 1: refused at the insert.
    DB::statement('ALTER TABLE trx_clinic_visits ADD CONSTRAINT pcgr_force_failure CHECK (queue_number IS DISTINCT FROM 1)');

    expect(fn () => pcgVisits()->create(pcgRegisterPayload($this->a, $this->patient, $consent->id), $this->fo))
        ->toThrow(QueryException::class);

    expect(ClinicVisit::count())->toBe(0)
        ->and(pcgService()->statusFor($this->patient, (int) $this->a->id, $this->fo)->state)->toBe(RegistrationConsentStatus::VALID_UNUSED);
});

it('maps a database guard refusal the application did not anticipate to an Indonesian message (DMG01)', function () {
    // The application is told the gate is off while the Owner switch says SUSPENDED:
    // the database insert guard is the line that holds.
    pcgSwitch('SUSPENDED');
    app()->instance(RegistrationConsentGate::class, new class(app(FeatureFlagService::class), app(RmeRegistrationConsentRepositoryInterface::class)) extends RegistrationConsentGate
    {
        public function switchState(): string
        {
            return 'INACTIVE';
        }
    });
    app()->forgetInstance(ClinicVisitService::class);

    expect(pcgrRefusal(fn () => pcgRegister($this->a, $this->patient, $this->fo)))
        ->toBe(RegistrationConsentStatus::SUSPENDED_MESSAGE)
        ->and(ClinicVisit::count())->toBe(0);
});

it('a consent named while the gate is off is still validated before it is linked', function () {
    $foreign = pcgSign(pcgPatient($this->a, ['ktp_number' => null]), $this->fo);

    expect(pcgrRefusal(fn () => pcgRegister($this->a, $this->patient, $this->fo, $foreign->id)))->toBe(PCGR_BLOCKED);

    $own = pcgSign($this->patient, $this->fo);
    expect((int) pcgRegister($this->a, $this->patient, $this->fo, $own->id)->registration_consent_id)->toBe((int) $own->id);
});

it('StoreClinicVisitRequest only names the consent: nullable positive integer, no existence rule', function () {
    expect((new StoreClinicVisitRequest)->rules()['registration_consent_id'])->toBe(['nullable', 'integer', 'min:1']);
});

/*
|--------------------------------------------------------------------------
| "Mulai Pemeriksaan" (S1, OD-PVC-7)
|--------------------------------------------------------------------------
*/

it('T26 S1 starts the examination on a linked consent even after its clinical day ended (no date check)', function () {
    pcgFlag(true);
    $consent = pcgSign($this->patient, $this->fo);
    $visit = pcgRegister($this->a, $this->patient, $this->fo, $consent->id);
    $doctor = pcgReadyForExamination($visit);

    // Past valid_until: a CONSUMED consent does not lapse at midnight.
    Carbon::setTestNow(Carbon::parse('2026-12-07 16:30:00', 'UTC'));
    $doctor = pcgReadyForExamination($visit->fresh());
    pcgVisits()->transitionStatus($visit->fresh(), ClinicVisit::STATUS_IN_PROGRESS, $doctor);

    expect($visit->fresh()->status)->toBe(ClinicVisit::STATUS_IN_PROGRESS);
});

it('T23 T24 OD-PVC-7 a pre-gate visit (NULL link) stays readable but cannot start while the gate binds', function (bool $flag, ?string $switch) {
    $historical = pcgRegister($this->a, $this->patient, $this->fo);
    $doctor = pcgReadyForExamination($historical);

    pcgFlag($flag);
    if ($switch !== null) {
        pcgSwitch($switch);
    }

    expect(pcgrRefusal(fn () => pcgVisits()->transitionStatus($historical->fresh(), ClinicVisit::STATUS_IN_PROGRESS, $doctor), 'status'))
        ->toBe(RmeRegistrationConsentService::MESSAGE_EXAM_NO_CONSENT)
        ->and($historical->fresh()->status)->toBe(ClinicVisit::STATUS_WAITING)
        ->and($historical->fresh()->registration_consent_id)->toBeNull();

    // It is never shown as compliant and can still be cancelled through the existing path.
    pcgVisits()->transitionStatus($historical->fresh(), ClinicVisit::STATUS_CANCELLED, $this->fo);
    expect($historical->fresh()->status)->toBe(ClinicVisit::STATUS_CANCELLED);
})->with([
    'flag ON' => [true, null],
    'switch ACTIVE' => [false, 'ACTIVE'],
    'switch SUSPENDED' => [false, 'SUSPENDED'],
]);

it('refuses "Mulai Pemeriksaan" when the linked consent no longer verifies', function () {
    pcgFlag(true);
    $consent = pcgSign($this->patient, $this->fo);
    $visit = pcgRegister($this->a, $this->patient, $this->fo, $consent->id);
    $doctor = pcgReadyForExamination($visit);
    ClinicalEvidenceStorage::disk()->delete(DB::table('trx_rme_registration_consents')->where('id', $consent->id)->value('signature_path'));

    expect(pcgrRefusal(fn () => pcgVisits()->transitionStatus($visit->fresh(), ClinicVisit::STATUS_IN_PROGRESS, $doctor), 'status'))
        ->toBe(RmeRegistrationConsentService::MESSAGE_EXAM_EVIDENCE);
});

/*
|--------------------------------------------------------------------------
| PR-B risk B1 — no hard delete of a visit that consumed a consent
|--------------------------------------------------------------------------
*/

it('B1 refuses a hard delete of a linked visit through every Eloquent path; soft delete keeps the consent consumed', function () {
    pcgFlag(true);
    $consent = pcgSign($this->patient, $this->fo);
    $visit = pcgRegister($this->a, $this->patient, $this->fo, $consent->id);

    expect(fn () => $visit->fresh()->forceDelete())->toThrow(LogicException::class, ClinicVisit::MESSAGE_LINKED_HARD_DELETE)
        ->and(fn () => ClinicVisit::query()->whereKey($visit->id)->forceDelete())->toThrow(LogicException::class);

    // Without the scope, delete() is still the soft delete the scope registered at boot.
    ClinicVisit::withoutGlobalScopes()->whereKey($visit->id)->delete();
    expect(ClinicVisit::withTrashed()->whereKey($visit->id)->exists())->toBeTrue()
        ->and(fn () => ClinicVisit::withTrashed()->whereKey($visit->id)->forceDelete())->toThrow(LogicException::class)
        ->and(pcgrRefusal(fn () => pcgRegister($this->a, $this->patient, $this->fo, $consent->id)))->toBe(RegistrationConsentDatabaseRefusal::MESSAGE_USED);

    // An unlinked visit keeps every delete path it had.
    $plain = ClinicVisit::factory()->create(['branch_id' => $this->a->id, 'patient_id' => $this->patient->id]);
    $plain->forceDelete();
    expect(ClinicVisit::withTrashed()->whereKey($plain->id)->exists())->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| T20 — two concurrent registrations on one consent (two PostgreSQL sessions)
|--------------------------------------------------------------------------
*/

/*
| T20 proves the DATABASE PRIMITIVES the service relies on, with two real
| PostgreSQL sessions: the consent row lock the service takes (FOR UPDATE)
| holds a second session, a second visit on the same consent waits on the
| partial UNIQUE index and is then refused with 23505, which maps to the
| Indonesian "already used" refusal. Two concurrent ClinicVisitService::create()
| calls are not run: one PHP process cannot hold one call open inside its
| transaction while a second blocks on the lock (the second would block the
| test itself). The service's own lock statement is the one used here.
*/
it('T20 database primitives: the consent row lock holds a second session, and the UNIQUE index refuses its visit with 23505 (mapped)', function () {
    $base = config('database.connections.'.config('database.default'));
    config()->set('database.connections.pcgr_writer', $base);
    config()->set('database.connections.pcgr_probe', $base);
    DB::purge('pcgr_writer');
    DB::purge('pcgr_probe');
    $w = DB::connection('pcgr_writer');
    $p = DB::connection('pcgr_probe');
    $suffix = substr(uniqid(), -6);
    $ids = [];
    $bodyPassed = false;

    try {
        // Committed synthetic rows (the test transaction of the default connection is invisible to other sessions).
        $ids['branch'] = (int) $w->table('mst_branches')->insertGetId(['code' => 'PC'.substr($suffix, -4), 'name' => 'Cabang Konkurensi '.$suffix, 'is_active' => true, 'is_rme_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $ids['user'] = (int) $w->table('users')->insertGetId(['name' => 'Registrar '.$suffix, 'email' => 'pcgr-'.$suffix.'@example.test', 'password' => bcrypt('password'), 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $ids['patient'] = (int) $w->table('mst_patients')->insertGetId(['name' => 'Pasien Konkurensi', 'medical_record_number' => 'PCGR-'.$suffix, 'branch_id' => $ids['branch'], 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $ids['consent'] = (int) $w->table('trx_rme_registration_consents')->insertGetId([
            'consent_number' => 'GC-SYN-'.$suffix, 'branch_id' => $ids['branch'], 'patient_id' => $ids['patient'],
            'template_code' => PCG_FIXTURE_CODE, 'template_version' => 'sintetis-1', 'content_snapshot' => '{}',
            'consenter_relationship' => 'self', 'consenter_name' => 'Pasien Konkurensi', 'patient_name_snapshot' => 'Pasien Konkurensi',
            'signature_path' => 'registration-consents/GC-SYN-'.$suffix.'/signature.png', 'signature_sha256' => str_repeat('a', 64), 'document_sha256' => str_repeat('b', 64),
            'signed_at' => now(), 'signed_by' => $ids['user'], 'valid_until' => now()->addHours(2), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $visitRow = fn (string $n) => [
            'visit_number' => 'VIS-PCGR-'.$suffix.'-'.$n, 'branch_id' => $ids['branch'], 'patient_id' => $ids['patient'], 'visit_date' => '2026-12-07',
            'queue_number' => (int) $n, 'status' => ClinicVisit::STATUS_REGISTERED, 'visit_type' => ClinicVisit::VISIT_TYPE_NEW,
            'registration_consent_id' => $ids['consent'], 'created_by' => $ids['user'], 'created_at' => now(), 'updated_at' => now(),
        ];

        // Session 1 takes the registration lock (the same statement the service issues) and inserts its visit.
        $w->beginTransaction();
        $locked = $w->table('trx_rme_registration_consents')->where('id', $ids['consent'])->lockForUpdate()->first();
        expect($locked)->not->toBeNull();
        $w->table('trx_clinic_visits')->insert($visitRow('1'));

        // Session 2 cannot take the same lock while session 1 holds it.
        $p->statement("SET lock_timeout = '300ms'");
        $blocked = null;
        try {
            $p->transaction(fn () => $p->table('trx_rme_registration_consents')->where('id', $ids['consent'])->lockForUpdate()->first());
        } catch (QueryException $e) {
            $blocked = (string) ($e->errorInfo[0] ?? '');
        }
        expect($blocked)->toBe('55P03');

        // Nor can it slip a second visit past the lock: the UNIQUE index waits on session 1.
        $waited = null;
        try {
            $p->transaction(fn () => $p->table('trx_clinic_visits')->insert($visitRow('2')));
        } catch (QueryException $e) {
            $waited = (string) ($e->errorInfo[0] ?? '');
        }
        expect($waited)->toBe('55P03');

        $w->commit();

        // After session 1 commits, session 2's insert is refused outright.
        $p->statement("SET lock_timeout = '0'");
        $duplicate = null;
        try {
            $p->transaction(fn () => $p->table('trx_clinic_visits')->insert($visitRow('3')));
        } catch (QueryException $e) {
            $duplicate = $e;
        }

        expect($duplicate)->not->toBeNull()
            ->and((string) $duplicate->errorInfo[0])->toBe('23505')
            ->and(RegistrationConsentDatabaseRefusal::from($duplicate)?->errors())->toBe(['registration_consent_id' => [RegistrationConsentDatabaseRefusal::MESSAGE_USED]])
            ->and($p->table('trx_clinic_visits')->where('registration_consent_id', $ids['consent'])->count())->toBe(1);

        $bodyPassed = true;
    } finally {
        if ($w->transactionLevel() > 0) {
            $w->rollBack();
        }

        // Cleanup of the committed synthetic rows, each step on its own so one
        // failure never skips the others. The guarded tables go through the rule
        // 248 test-owner helper (the guards refuse DELETE by design).
        $failures = [];
        $steps = [
            'visits' => fn () => AppendOnlyOwnerWrite::delete($w, 'trx_clinic_visits', fn ($q) => $q->where('patient_id', $ids['patient'] ?? 0)),
            'consent' => fn () => AppendOnlyOwnerWrite::delete($w, 'trx_rme_registration_consents', fn ($q) => $q->where('id', $ids['consent'] ?? 0)),
            'patient' => fn () => $w->table('mst_patients')->where('id', $ids['patient'] ?? 0)->delete(),
            'user' => fn () => $w->table('users')->where('id', $ids['user'] ?? 0)->delete(),
            'branch' => fn () => $w->table('mst_branches')->where('id', $ids['branch'] ?? 0)->delete(),
        ];

        foreach ($steps as $step => $cleanup) {
            try {
                $cleanup();
            } catch (Throwable $e) {
                $failures[] = $step.': '.$e->getMessage();
            }
        }

        // Nothing may be left behind.
        $left = $ids === [] ? 0 : $w->table('trx_rme_registration_consents')->where('id', $ids['consent'] ?? 0)->count()
            + $w->table('trx_clinic_visits')->where('patient_id', $ids['patient'] ?? 0)->count()
            + $w->table('mst_patients')->where('id', $ids['patient'] ?? 0)->count()
            + $w->table('mst_branches')->where('id', $ids['branch'] ?? 0)->count();

        DB::purge('pcgr_writer');
        DB::purge('pcgr_probe');

        // Report a cleanup failure only when the test body itself passed, so an
        // original failure is never masked by its cleanup.
        if (($failures !== [] || $left !== 0) && $bodyPassed) {
            throw new RuntimeException('T20 cleanup left committed rows behind: '.implode('; ', $failures).' (rows left: '.$left.')');
        }
    }
});

it('L-1 re-checks a hinted consent against the visit\'s server-resolved branch: signed at X, registered at Y is refused', function () {
    pcgFlag(true);
    // Signed at branch B (its front desk), registration attempted at branch A by a
    // governance account that may work both branches: the visit branch decides.
    $consent = pcgSign($this->patient, pcgFrontOffice($this->b));
    $supervisor = userInRole('Supervisor RME');
    $doctor = Doctor::factory()->create();
    rmeMakeDoctorOnline($doctor, $this->a);

    expect(pcgrRefusal(fn () => pcgVisits()->create(pcgRegisterPayload($this->a, $this->patient, $consent->id) + ['doctor_id' => $doctor->id], $supervisor)))
        ->toBe(RmeRegistrationConsentService::MESSAGE_OTHER_BRANCH)
        ->and(ClinicVisit::count())->toBe(0);

    // A front desk pinned to A cannot steer the visit to B with the request either.
    expect(fn () => pcgVisits()->create(pcgRegisterPayload($this->b, $this->patient, $consent->id), $this->fo))
        ->toThrow(AuthorizationException::class);
    expect(ClinicVisit::count())->toBe(0);
});
