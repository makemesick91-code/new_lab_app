<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Rule 243 §2.10 (f) — N-2 (68cz): consent void and countersign answer an
| out-of-scope consent exactly like a missing consent id
|--------------------------------------------------------------------------
| RmeVisitConsentPolicy::void and ::countersign refused a voided consent, or a
| consent whose visit is not in_progress, with a plain 403 BEFORE the doctor
| encounter scope's 404, and refused a consent outside the working branch with
| a plain 403. A Doctor holding `countersign_rme_consents` (or an account holding
| `void_rme_consents`) could tell an existing consent, and its visit's state,
| from a missing consent id (404), across doctors and branches.
|
| Now (OD-243-M1): the record-independent permission keeps its 403; a consent
| outside the working branch answers the 404 a missing consent answers (flag ON
| and OFF, rule 243 §2.10 (c)); while the encounter scope applies, a consent
| whose visit the doctor may not read answers the scope's 404 (flag ON); only
| then the state refusals (voided, not in progress: 403) and the rest. A
| readable consent keeps every 403; maker ≠ checker, the countersign identity
| and the void window stay in the service, inside the transaction.
|
| Synthetic identities only. Selected by the existing `DoctorPatientScope`
| critical-gate token in both runner variants; declared in
| critical_gate_mandatory_suites. Helper prefix `dpcv` is unique (the critical
| gate loads every suite into one process).
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\ClinicRoom\Models\ClinicRoom;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Consent\Models\RmeVisitConsent;
use App\Modules\Consent\Models\RmeVisitConsentDoctorSignature;
use App\Modules\Consent\Services\RmeVisitConsentService;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\Patient\Models\Patient;
use App\Modules\RME\Services\DoctorPatientScopeService;
use App\Support\Storage\ClinicalEvidenceStorage;
use Carbon\Carbon;
use Database\Seeders\BranchSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Cookie;

/** An id no record holds (inside the route-key pattern, so it reaches route-model binding). */
const DPCV_MISSING_ID = 987654323;

beforeEach(function () {
    // 10:00 WITA on 2026-11-17: one clinical day in both zones (CG-12, CG-20).
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC'));
    config()->set('app.debug', false);

    test()->seed(BranchSeeder::class);
    seedAccessControl();
    Storage::fake('local');
    Storage::fake(ClinicalEvidenceStorage::diskName());

    dpcvFlag(DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG, true);
    dpcvFlag('rme.consent_template_v2026_2', false);

    $b1 = Branch::factory()->create(['code' => 'CVX1', 'is_active' => true, 'is_rme_enabled' => true]);
    $b2 = Branch::factory()->create(['code' => 'CVX2', 'is_active' => true, 'is_rme_enabled' => true]);
    // Becomes a branch that is not RME-enabled once its consent is recorded.
    $bn = Branch::factory()->create(['code' => 'CVX3', 'is_active' => true, 'is_rme_enabled' => true]);
    $room1 = ClinicRoom::factory()->create(['branch_id' => $b1->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    $room1b = ClinicRoom::factory()->create(['branch_id' => $b1->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    $room2 = ClinicRoom::factory()->create(['branch_id' => $b2->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    $roomN = ClinicRoom::factory()->create(['branch_id' => $bn->id, 'status' => ClinicRoom::STATUS_ACTIVE]);

    // Doctor A: online in branch 1, room 1 (the viewer). Doctor B: online in branch 2.
    $recordA = Doctor::factory()->withAllowedBranches([$b1, $b2, $bn])->create(['name' => 'drg. Uji Konsen A']);
    $recordB = Doctor::factory()->withAllowedBranches([$b1, $b2])->create(['name' => 'drg. Uji Konsen B']);
    test()->dpcvDoctorA = rmeMakeDoctorOnline($recordA, $b1, $room1)->fresh();
    test()->dpcvDoctorB = rmeMakeDoctorOnline($recordB, $b2, $room2)->fresh();
    test()->dpcvB1 = $b1;
    test()->dpcvB2 = $b2;

    // The front-office account that captures the patient's signature (maker).
    test()->dpcvOperator = userWith(['view_clinic_visits', 'manage_rme_consents', 'view_rme_consents']);
    test()->dpcvSupervisor = userInRole('Supervisor RME');

    $today = clinicalToday()->toDateString();
    $voided = dpcvConsent($recordB, $b1, $room1b, 4, $today);
    app(RmeVisitConsentService::class)->void($voided, test()->dpcvSupervisor, 'Uji sintetis: salah pemberi persetujuan.');
    $notInProgress = dpcvConsent($recordB, $b1, $room1b, 5, $today);
    DB::table('trx_clinic_visits')->where('id', $notInProgress->clinic_visit_id)->update(['status' => ClinicVisit::STATUS_CASHIER_PENDING]);
    $nonRme = dpcvConsent($recordA, $bn, $roomN, 7, $today);
    $bn->update(['is_rme_enabled' => false]);

    test()->dpcvConsents = [
        // 1 — the viewer's own in-progress visit, its own room and branch.
        'own' => dpcvConsent($recordA, $b1, $room1, 1, $today),
        // 2 — another doctor's in-progress visit in the viewer's branch.
        'other same branch' => dpcvConsent($recordB, $b1, $room1b, 2, $today),
        // 3 — another doctor's in-progress visit in another branch.
        'other branch' => dpcvConsent($recordB, $b2, $room2, 3, $today),
        // 4 — another doctor's VOIDED consent.
        'other voided' => $voided->fresh(),
        // 5 — another doctor's consent on a visit no longer in progress.
        'other not in progress' => $notInProgress->fresh(),
        // 6 — the viewer's OWN in-progress visit in another branch (cross-branch for a context-bound account).
        'own other branch' => dpcvConsent($recordA, $b2, $room2, 6, $today),
        // 7 — the viewer's own visit in a branch that is not RME-enabled.
        'own non-RME branch' => $nonRme->fresh(),
    ];
});

afterEach(function () {
    Carbon::setTestNow();
});

function dpcvFlag(string $key, bool $on): void
{
    $flags = config('feature_flags.flags', []);
    $flags[$key]['default'] = $on;
    $flags[$key]['env_value'] = null;
    config()->set('feature_flags.flags', $flags);
}

/** A patient consent on an in-progress visit of its own synthetic, clearly marked test patient, captured through the real service. */
function dpcvConsent(Doctor $doctor, Branch $branch, ClinicRoom $room, int $n, string $date, ?User $by = null): RmeVisitConsent
{
    $patient = Patient::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'Pasien Uji Sintetis Konsen '.$n,
        'medical_record_number' => 'DPCV-RM-'.str_pad((string) $n, 6, '0', STR_PAD_LEFT),
        'ktp_number' => '730100000000'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
    ]);

    $visit = ClinicVisit::factory()->create([
        'branch_id' => $branch->id,
        'patient_id' => $patient->id,
        'doctor_id' => $doctor->id,
        'clinic_room_id' => $room->id,
        'status' => ClinicVisit::STATUS_IN_PROGRESS,
        'visit_date' => $date,
    ])->refresh();

    return app(RmeVisitConsentService::class)->sign($visit, $by ?? test()->dpcvOperator, [
        'template_code' => 'PERSETUJUAN_TINDAKAN_MEDIS',
        'consenter_relationship' => 'self',
        'medical_action' => 'Tindakan uji sintetis '.$n,
        'treatment_summary' => 'Tindakan uji sintetis',
        'documentation_consent' => '0',
        'consenter_signature' => validPodSignatureData(),
    ]);
}

function dpcvC(string $name): RmeVisitConsent
{
    return test()->dpcvConsents[$name]->fresh();
}

/** Grants a permission to a role for one test (a custom grant; the seeded roles are reset per test). */
function dpcvGrant(string $role, string $permission): void
{
    Role::findByName($role)->givePermissionTo($permission);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
}

/** A Doctor who also holds Perawat: context-bound to its working branch (branch 1). */
function dpcvDualRole(): User
{
    $user = test()->dpcvDoctorA;
    $user->assignRole('Perawat');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return $user->fresh();
}

/**
 * What a client can observe of a response, minus what differs on every request
 * (Date, the per-request id, the encrypted cookie VALUES) and the ONE key this
 * request itself named, where the framework's 404 text echoes it.
 *
 * @return array<string, mixed>
 */
function dpcvObservable(TestResponse $response, int|string $requestedKey): array
{
    $headers = $response->headers->all();
    unset(
        $headers['date'],
        $headers['set-cookie'],
        $headers[strtolower((string) config('observability.request_id.response_header', 'X-Request-ID'))],
    );
    ksort($headers);

    $cookies = array_map(static fn (Cookie $cookie): array => [
        $cookie->getName(), $cookie->getPath(), $cookie->getDomain(), $cookie->isSecure(),
        $cookie->isHttpOnly(), $cookie->getSameSite(), $cookie->getExpiresTime(),
    ], $response->headers->getCookies());
    sort($cookies);

    $body = (string) preg_replace('/\] '.preg_quote((string) $requestedKey, '/').'(?!\d)/', '] {requested key}', (string) $response->getContent());

    return ['status' => $response->getStatusCode(), 'headers' => $headers, 'cookies' => $cookies, 'body' => $body];
}

function dpcvSend(User $viewer, string $method, string $url, bool $json, array $data = []): TestResponse
{
    test()->flushSession();

    return $json
        ? test()->actingAs($viewer)->json($method, $url, $data)
        : test()->actingAs($viewer)->call($method, $url, $data);
}

/**
 * Method, URL and a body for the three routes; `$valid` false sends an INVALID
 * body (validation would answer 422 if it ran before the refusal).
 *
 * @return array{0: string, 1: string, 2: array<string, mixed>}
 */
function dpcvRoute(string $route, RmeVisitConsent|int $consent, bool $valid = false): array
{
    return match ($route) {
        'countersign form' => ['GET', route('rme.consents.countersign.create', $consent), []],
        'countersign' => ['POST', route('rme.consents.countersign', $consent), $valid ? ['doctor_signature' => validPodSignatureData()] : ['doctor_signature' => '']],
        'void' => ['POST', route('rme.consents.void', $consent), $valid ? ['void_reason' => 'Uji sintetis: alasan pembatalan.'] : ['void_reason' => '']],
    };
}

/** Asserts that $consent answers $viewer exactly as a missing consent id on the same route, JSON and HTML, and is a 404. */
function dpcvAssertLikeMissing(User $viewer, string $route, RmeVisitConsent $consent, bool $valid = false): void
{
    foreach ([true, false] as $json) {
        [$method, $existingUrl, $data] = dpcvRoute($route, $consent, $valid);
        [, $missingUrl] = dpcvRoute($route, DPCV_MISSING_ID, $valid);

        $existing = dpcvObservable(dpcvSend($viewer, $method, $existingUrl, $json, $data), $consent->getRouteKey());
        $missing = dpcvObservable(dpcvSend($viewer, $method, $missingUrl, $json, $data), DPCV_MISSING_ID);

        expect($missing['status'])->toBe(404, "{$route} missing ".($json ? 'JSON' : 'HTML'))
            ->and($existing)->toBe($missing, "{$route} existing ".($json ? 'JSON' : 'HTML'));
    }
}

/** No refused body names the fixture patient (name, RM number, NIK). */
function dpcvAssertNoPatientData(TestResponse $response, RmeVisitConsent $consent): void
{
    $patient = $consent->clinicVisit()->withTrashed()->first()->patient()->first();
    $body = (string) $response->getContent();

    expect($body)->not->toContain((string) $patient->name)
        ->not->toContain((string) $patient->medical_record_number)
        ->not->toContain((string) $patient->ktp_number);
}

/** @return array{signatures: int, consents: array<int, mixed>, audits: int, objects: int} */
function dpcvSideEffects(): array
{
    return [
        'signatures' => RmeVisitConsentDoctorSignature::query()->count(),
        'consents' => RmeVisitConsent::query()->orderBy('id')->get(['id', 'voided_at', 'voided_by', 'void_reason'])->toArray(),
        'audits' => DB::table('sys_audit_logs')->count(),
        'objects' => count(Storage::disk(ClinicalEvidenceStorage::diskName())->allFiles()),
    ];
}

/*
|--------------------------------------------------------------------------
| Flag ON: an unreadable consent answers exactly like a missing id
|--------------------------------------------------------------------------
*/

it('CVE-01 another doctor\'s consent answers a scoped Doctor exactly like a missing consent id, whatever its state or branch', function (string $consent, string $route) {
    $viewer = test()->dpcvDoctorA;
    $before = dpcvSideEffects();

    dpcvAssertLikeMissing($viewer, $route, dpcvC($consent));
    dpcvAssertLikeMissing($viewer, $route, dpcvC($consent), valid: true);

    expect(dpcvSideEffects())->toBe($before);
})->with(['other same branch', 'other branch', 'other voided', 'other not in progress'])
    ->with(['countersign form', 'countersign']);

it('CVE-02 the void route answers a scoped Doctor who holds void_rme_consents exactly like a missing consent id', function (string $consent) {
    dpcvGrant('Doctor', RmeVisitConsentService::VOID_PERMISSION);
    $viewer = test()->dpcvDoctorA->fresh();
    $before = dpcvSideEffects();

    dpcvAssertLikeMissing($viewer, 'void', dpcvC($consent));
    dpcvAssertLikeMissing($viewer, 'void', dpcvC($consent), valid: true);

    expect(dpcvSideEffects())->toBe($before);
})->with(['other same branch', 'other branch', 'other voided', 'other not in progress']);

it('CVE-03 the refused answers of an active, a voided and a not-in-progress consent are identical (no state signal)', function () {
    foreach ([true, false] as $json) {
        $answers = array_map(
            fn (string $name): array => dpcvObservable(dpcvSend(test()->dpcvDoctorA, 'GET', route('rme.consents.countersign.create', dpcvC($name)), $json), dpcvC($name)->getRouteKey()),
            ['other same branch', 'other branch', 'other voided', 'other not in progress'],
        );

        expect($answers[0]['status'])->toBe(404)
            ->and($answers[1])->toBe($answers[0])
            ->and($answers[2])->toBe($answers[0])
            ->and($answers[3])->toBe($answers[0]);

        if ($json) {
            expect(json_decode($answers[0]['body'], true))->toBe(['message' => 'Not Found']);
        }
    }
});

it('CVE-04 the policy answers the scope 404 before the voided and not-in-progress 403s', function (string $ability) {
    if ($ability === 'void') {
        dpcvGrant('Doctor', RmeVisitConsentService::VOID_PERMISSION);
    }
    $viewer = test()->dpcvDoctorA->fresh();

    foreach (['other same branch', 'other branch', 'other voided', 'other not in progress'] as $name) {
        $decision = Gate::forUser($viewer)->inspect($ability, dpcvC($name));
        expect($decision->denied())->toBeTrue("{$ability} {$name}")
            ->and($decision->status())->toBe(404, "{$ability} {$name}")
            ->and($decision->message())->toBeNull();
    }
})->with(['countersign', 'void']);

/*
|--------------------------------------------------------------------------
| Branch: out of the working branch answers like a missing consent (flag ON and OFF)
|--------------------------------------------------------------------------
*/

it('CVE-05 a Doctor who also holds Perawat answers its own consent in another branch as a missing consent id, flag ON and OFF', function (bool $on, string $route) {
    dpcvFlag(DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG, $on);
    $before = dpcvSideEffects();

    dpcvAssertLikeMissing(dpcvDualRole(), $route, dpcvC('own other branch'));

    expect(dpcvSideEffects())->toBe($before);
})->with(['flag ON' => [true], 'flag OFF' => [false]])
    ->with(['countersign form', 'countersign']);

it('CVE-06 a consent of a branch that is not RME-enabled answers the Doctor and Supervisor RME as a missing consent id, flag ON and OFF', function (bool $on) {
    dpcvFlag(DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG, $on);
    $before = dpcvSideEffects();

    dpcvAssertLikeMissing(test()->dpcvDoctorA, 'countersign form', dpcvC('own non-RME branch'));
    dpcvAssertLikeMissing(test()->dpcvDoctorA, 'countersign', dpcvC('own non-RME branch'), valid: true);
    dpcvAssertLikeMissing(test()->dpcvSupervisor, 'void', dpcvC('own non-RME branch'));
    dpcvAssertLikeMissing(test()->dpcvSupervisor, 'void', dpcvC('own non-RME branch'), valid: true);

    expect(dpcvSideEffects())->toBe($before);
})->with(['flag ON' => [true], 'flag OFF' => [false]]);

/*
|--------------------------------------------------------------------------
| Every legitimate answer and every other check is preserved
|--------------------------------------------------------------------------
*/

it('CVE-07 the treating doctor countersigns its own in-progress consent as before, flag ON and OFF', function (bool $on) {
    dpcvFlag(DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG, $on);
    $viewer = test()->dpcvDoctorA;
    $consent = dpcvC('own');

    dpcvSend($viewer, 'GET', route('rme.consents.countersign.create', $consent), false)->assertOk();
    // Authorized first, then validated: an invalid body is a 422, not a refusal.
    dpcvSend($viewer, 'POST', route('rme.consents.countersign', $consent), true, ['doctor_signature' => ''])->assertStatus(422);
    dpcvSend($viewer, 'POST', route('rme.consents.countersign', $consent), false, ['doctor_signature' => validPodSignatureData()])
        ->assertRedirect(route('rme.consents.show', $consent));

    expect(RmeVisitConsentDoctorSignature::query()->where('rme_visit_consent_id', $consent->id)->count())->toBe(1);
})->with(['flag ON' => [true], 'flag OFF' => [false]]);

it('CVE-08 Supervisor RME voids any doctor\'s in-progress consent in any RME branch as before (exempt), flag ON', function (string $name) {
    $consent = dpcvC($name);

    dpcvSend(test()->dpcvSupervisor, 'POST', route('rme.consents.void', $consent), true, ['void_reason' => ''])->assertStatus(422);
    dpcvSend(test()->dpcvSupervisor, 'POST', route('rme.consents.void', $consent), false, ['void_reason' => 'Uji sintetis: alasan pembatalan.'])
        ->assertRedirect(route('rme.visits.show', $consent->clinic_visit_id));

    expect($consent->fresh()->isVoided())->toBeTrue();
})->with(['own', 'other same branch', 'other branch']);

it('CVE-09 a readable consent keeps its state 403s (voided, not in progress) for the scoped Doctor and Supervisor RME', function () {
    $viewer = test()->dpcvDoctorA;
    $own = dpcvC('own');
    app(RmeVisitConsentService::class)->void($own, test()->dpcvSupervisor, 'Uji sintetis: salah pemberi persetujuan.');

    dpcvSend($viewer, 'GET', route('rme.consents.countersign.create', $own), true)->assertForbidden();
    dpcvSend($viewer, 'POST', route('rme.consents.countersign', $own), true, ['doctor_signature' => validPodSignatureData()])->assertForbidden();

    $ownClosed = dpcvConsent(Doctor::query()->where('user_id', $viewer->id)->firstOrFail(), test()->dpcvB1, ClinicRoom::query()->where('branch_id', test()->dpcvB1->id)->firstOrFail(), 8, clinicalToday()->toDateString());
    DB::table('trx_clinic_visits')->where('id', $ownClosed->clinic_visit_id)->update(['status' => ClinicVisit::STATUS_CASHIER_PENDING]);

    $decision = Gate::forUser($viewer)->inspect('countersign', $ownClosed->fresh());
    expect($decision->denied())->toBeTrue()->and($decision->status())->not->toBe(404);
    dpcvSend($viewer, 'POST', route('rme.consents.countersign', $ownClosed), true, ['doctor_signature' => validPodSignatureData()])->assertForbidden();

    // Supervisor RME (exempt from the encounter scope) keeps the voided / not-in-progress 403s.
    dpcvSend(test()->dpcvSupervisor, 'POST', route('rme.consents.void', dpcvC('other voided')), true, ['void_reason' => 'Uji sintetis: alasan pembatalan.'])->assertForbidden();
    dpcvSend(test()->dpcvSupervisor, 'POST', route('rme.consents.void', dpcvC('other not in progress')), true, ['void_reason' => 'Uji sintetis: alasan pembatalan.'])->assertForbidden();

    expect(RmeVisitConsentDoctorSignature::query()->count())->toBe(0);
});

it('CVE-10 a consent on another doctor\'s visit the Doctor MAY read (own in-service encounter with the patient) keeps the not-in-progress 403, not the 404', function () {
    // Doctor B's consent on a visit of the patient Doctor A is treating right now
    // (consent `own`), signed while in progress and since closed.
    $patient = Patient::query()->findOrFail(dpcvC('own')->clinicVisit->patient_id);
    $otherVisit = ClinicVisit::factory()->create([
        'branch_id' => test()->dpcvB1->id,
        'patient_id' => $patient->id,
        'doctor_id' => Doctor::query()->where('user_id', test()->dpcvDoctorB->id)->value('id'),
        'clinic_room_id' => dpcvC('other same branch')->clinicVisit->clinic_room_id,
        'status' => ClinicVisit::STATUS_IN_PROGRESS,
        'visit_date' => clinicalToday()->subDay()->toDateString(),
    ])->refresh();
    $consent = app(RmeVisitConsentService::class)->sign($otherVisit, test()->dpcvOperator, [
        'template_code' => 'PERSETUJUAN_TINDAKAN_MEDIS', 'consenter_relationship' => 'self',
        'medical_action' => 'Tindakan uji sintetis 9', 'treatment_summary' => 'Tindakan uji sintetis',
        'documentation_consent' => '0', 'consenter_signature' => validPodSignatureData(),
    ]);
    DB::table('trx_clinic_visits')->where('id', $otherVisit->id)->update(['status' => ClinicVisit::STATUS_COMPLETED, 'completed_at' => '2026-11-16 08:00:00']);

    // Precondition: the encounter scope lets Doctor A read that visit.
    expect(app(DoctorPatientScopeService::class)->authorizeVisitAccess(test()->dpcvDoctorA, $otherVisit->fresh()))->toBeTrue();

    $decision = Gate::forUser(test()->dpcvDoctorA)->inspect('countersign', $consent->fresh());
    expect($decision->denied())->toBeTrue()->and($decision->status())->toBeNull(); // a plain deny: rendered 403
    dpcvSend(test()->dpcvDoctorA, 'POST', route('rme.consents.countersign', $consent), true, ['doctor_signature' => validPodSignatureData()])
        ->assertForbidden();
    expect(RmeVisitConsentDoctorSignature::query()->count())->toBe(0);
});

it('CVE-11 maker ≠ checker is still enforced: the account that recorded the consent may not void it, the doctor who captured the patient signature may not countersign', function () {
    // Void: a supervisor-shaped account that also records consents.
    $recorder = userWith(['view_clinic_visits', 'manage_rme_consents', 'view_rme_consents', RmeVisitConsentService::VOID_PERMISSION]);
    $doctorA = Doctor::query()->where('user_id', test()->dpcvDoctorA->id)->firstOrFail();
    $room1 = ClinicRoom::query()->findOrFail(dpcvC('own')->clinicVisit->clinic_room_id);
    $recorded = dpcvConsent($doctorA, test()->dpcvB1, $room1, 10, clinicalToday()->toDateString(), $recorder);

    dpcvSend($recorder, 'POST', route('rme.consents.void', $recorded), false, ['void_reason' => 'Uji sintetis: alasan pembatalan.']);
    expect($recorded->fresh()->isVoided())->toBeFalse();
    expect(fn () => app(RmeVisitConsentService::class)->void($recorded->fresh(), $recorder, 'Uji sintetis: alasan pembatalan.'))
        ->toThrow(ValidationException::class, RmeVisitConsentService::MESSAGE_VOID_SELF);

    // Countersign: the treating doctor operated the tablet for the patient's signature.
    app(RmeVisitConsentService::class)->void($recorded->fresh(), test()->dpcvSupervisor, 'Uji sintetis: salah perekam.');
    dpcvGrant('Doctor', 'manage_rme_consents');
    $self = dpcvConsent($doctorA, test()->dpcvB1, $room1, 11, clinicalToday()->toDateString(), test()->dpcvDoctorA->fresh());

    dpcvSend(test()->dpcvDoctorA->fresh(), 'POST', route('rme.consents.countersign', $self), false, ['doctor_signature' => validPodSignatureData()]);
    expect(RmeVisitConsentDoctorSignature::query()->where('rme_visit_consent_id', $self->id)->count())->toBe(0);
    expect(fn () => app(RmeVisitConsentService::class)->countersign($self->fresh(), test()->dpcvDoctorA->fresh(), ['doctor_signature' => validPodSignatureData()]))
        ->toThrow(ValidationException::class, RmeVisitConsentService::MESSAGE_COUNTERSIGN_SELF);
});

it('CVE-12 an account without the route permission gets one 403 for an existing and a missing consent id', function () {
    // A Doctor lacks void_rme_consents; Supervisor RME lacks countersign_rme_consents.
    foreach ([[test()->dpcvDoctorA, 'void'], [test()->dpcvSupervisor, 'countersign form'], [test()->dpcvSupervisor, 'countersign']] as [$viewer, $route]) {
        foreach ([true, false] as $json) {
            [$method, $existingUrl, $data] = dpcvRoute($route, dpcvC('other branch'));
            [, $missingUrl] = dpcvRoute($route, DPCV_MISSING_ID);
            $existing = dpcvObservable(dpcvSend($viewer, $method, $existingUrl, $json, $data), dpcvC('other branch')->getRouteKey());
            $missing = dpcvObservable(dpcvSend($viewer, $method, $missingUrl, $json, $data), DPCV_MISSING_ID);

            expect($existing['status'])->toBe(403, $route)->and($existing)->toBe($missing, $route);
        }
    }
});

it('CVE-13 the exempt roles decide as before, flag ON', function () {
    // Supervisor RME: void on another doctor's consent in any RME branch allowed; state 403s kept.
    expect(Gate::forUser(test()->dpcvSupervisor)->inspect('void', dpcvC('other branch'))->allowed())->toBeTrue()
        ->and(Gate::forUser(test()->dpcvSupervisor)->inspect('void', dpcvC('other voided'))->status())->toBeNull();

    // Super Admin passes the policy (Gate::before); the service keeps the countersign identity rule.
    $superAdmin = userInRole('Super Admin');
    expect(Gate::forUser($superAdmin)->inspect('countersign', dpcvC('other branch'))->allowed())->toBeTrue();
    expect(fn () => app(RmeVisitConsentService::class)->countersign(dpcvC('other branch'), $superAdmin, ['doctor_signature' => validPodSignatureData()]))
        ->toThrow(AuthorizationException::class, RmeVisitConsentService::MESSAGE_COUNTERSIGN_NOT_LINKED);
    expect(RmeVisitConsentDoctorSignature::query()->count())->toBe(0);

    // Owner holds neither action permission: refused, as before, existing and missing alike.
    $owner = userInRole('Owner');
    expect(Gate::forUser($owner)->inspect('countersign', dpcvC('other branch'))->allowed())->toBeFalse()
        ->and(Gate::forUser($owner)->inspect('void', dpcvC('other branch'))->allowed())->toBeFalse();
});

it('CVE-14 with the flag OFF another doctor\'s consent keeps its 403 (in branch) and a missing id its framework 404', function () {
    dpcvFlag(DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG, false);
    $viewer = test()->dpcvDoctorA;

    foreach (['other same branch', 'other branch', 'other voided', 'other not in progress'] as $name) {
        dpcvSend($viewer, 'GET', route('rme.consents.countersign.create', dpcvC($name)), true)->assertForbidden();
    }

    dpcvSend($viewer, 'GET', route('rme.consents.countersign.create', DPCV_MISSING_ID), true)
        ->assertNotFound()
        ->assertJson(['message' => 'No query results for model ['.RmeVisitConsent::class.'] '.DPCV_MISSING_ID]);
});

it('CVE-15 no refused response names the patient, flag ON and OFF', function (bool $on, string $name) {
    dpcvFlag(DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG, $on);

    foreach (['countersign form', 'countersign'] as $route) {
        foreach ([true, false] as $json) {
            [$method, $url, $data] = dpcvRoute($route, dpcvC($name), valid: true);
            $response = dpcvSend(test()->dpcvDoctorA, $method, $url, $json, $data);

            expect($response->getStatusCode())->toBeIn([403, 404]);
            dpcvAssertNoPatientData($response, dpcvC($name));
        }
    }
})->with(['flag ON' => [true], 'flag OFF' => [false]])
    ->with(['other same branch', 'other branch', 'other voided', 'other not in progress', 'own non-RME branch']);

it('CVE-16 a consent whose visit is gone answers a scoped Doctor exactly like a missing consent id; Supervisor RME keeps its 403', function () {
    $consent = dpcvC('other same branch');
    ClinicVisit::query()->whereKey($consent->clinic_visit_id)->firstOrFail()->delete();
    $consent = $consent->fresh();
    expect($consent->clinicVisit)->toBeNull();
    $before = dpcvSideEffects();

    dpcvAssertLikeMissing(test()->dpcvDoctorA, 'countersign form', $consent);
    dpcvAssertLikeMissing(test()->dpcvDoctorA, 'countersign', $consent, valid: true);

    // Exempt from the encounter scope: the not-in-progress refusal stays a 403.
    dpcvSend(test()->dpcvSupervisor, 'POST', route('rme.consents.void', $consent), true, ['void_reason' => 'Uji sintetis: alasan pembatalan.'])
        ->assertForbidden();

    expect(dpcvSideEffects())->toBe($before);
});
