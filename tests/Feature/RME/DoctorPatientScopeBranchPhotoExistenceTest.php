<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Rule 243 §2.10 (c) and (d) — owner decisions of 2026-12-01, FIX TO 404
|--------------------------------------------------------------------------
| (c) ClinicVisitPolicy refused a visit outside the account's working branch
|     (a branch that is not RME-enabled, or another branch for a context-bound
|     account: Perawat, Admin Klinik, a Doctor who also holds Perawat) with
|     403, while a visit id that does not exist is 404. It now answers the 404
|     a missing visit answers the same account on the same route (status, body,
|     headers; JSON and HTML), at the policy, before validation on the visit
|     write routes, at the room gate and at the service re-assertion.
| (d) Rule 242 refused a clinical-photo upload on a visit outside the branch or
|     the doctor-patient scope with 403 MESSAGE_UPLOAD_SCOPE. It now answers the
|     same 404 as a missing visit, before validation, before the file is read,
|     and with nothing stored, written, audited or queued.
| Record-independent refusals (a missing permission, the uploader allowlist)
| keep their 403; every legitimate workflow keeps its answer.
|
| Selected by the existing `DoctorPatientScope` critical-gate token in both
| runner variants; declared in critical_gate_mandatory_suites. Helper prefix
| `dpbp` is unique (the critical gate loads every suite into one process).
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\ClinicalPhoto\Models\RmeClinicalPhoto;
use App\Modules\ClinicalPhoto\Services\RmeClinicalPhotoService;
use App\Modules\ClinicalPhoto\Support\ClinicalPhotoNormalizer;
use App\Modules\ClinicRoom\Models\ClinicRoom;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\ClinicVisit\Services\ClinicVisitService;
use App\Modules\Consent\Services\RmeVisitConsentService;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\LabOrder\Models\AuditLog;
use App\Modules\Odontogram\Models\Odontogram;
use App\Modules\Patient\Models\Patient;
use App\Modules\PerformedTreatment\Models\RmePerformedTreatment;
use App\Modules\PerformedTreatment\Models\RmeTreatmentDeclaration;
use App\Modules\PerformedTreatment\Support\RmePerformedTreatmentFeatureGuard;
use App\Modules\PerformedTreatment\Support\RmePerformedTreatmentPilotScope;
use App\Modules\RME\Services\DoctorPatientScopeService;
use App\Modules\Treatment\Models\Treatment;
use App\Support\Storage\ClinicalEvidenceStorage;
use Carbon\Carbon;
use Database\Seeders\BranchSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;

const DPBP_PHOTO_FLAG = 'rme.clinical_photos';

/** An id no record holds (inside the route-key pattern, so it reaches route-model binding). */
const DPBP_MISSING_ID = 987654321;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC')); // 10:00 WITA
    config()->set('app.debug', false);

    test()->seed(BranchSeeder::class);
    seedAccessControl();
    Storage::fake('local');
    Storage::fake('public');
    Storage::fake(ClinicalEvidenceStorage::diskName());

    dpbpFlag(DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG, false);
    dpbpFlag(DPBP_PHOTO_FLAG, false);
    dpbpFlag('rme.consent_template_v2026_2', false);

    $a = Branch::factory()->create(['code' => 'BPX1', 'is_active' => true, 'is_rme_enabled' => true]);
    $b = Branch::factory()->create(['code' => 'BPX2', 'is_active' => true, 'is_rme_enabled' => true]);
    $n = Branch::factory()->create(['code' => 'BPX3', 'is_active' => true, 'is_rme_enabled' => false]);
    $roomA = ClinicRoom::factory()->create(['branch_id' => $a->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    $roomB = ClinicRoom::factory()->create(['branch_id' => $b->id, 'status' => ClinicRoom::STATUS_ACTIVE]);

    $record = Doctor::factory()->withAllowedBranches([$a, $b])->create(['name' => 'drg. Cabang Foto']);
    test()->dpbpDoctorRecord = $record;
    test()->dpbpDoctor = rmeMakeDoctorOnline($record, $a, $roomA)->fresh();
    test()->dpbpA = $a;
    test()->dpbpB = $b;
    test()->dpbpRoomA = $roomA;

    test()->dpbpVisitA = dpbpVisit($a, $roomA, ClinicVisit::STATUS_IN_PROGRESS);
    test()->dpbpVisitB = dpbpVisit($b, $roomB, ClinicVisit::STATUS_IN_PROGRESS);
    test()->dpbpVisitN = dpbpVisit($n, null, ClinicVisit::STATUS_IN_PROGRESS);
    test()->dpbpHistoryB = dpbpVisit($b, $roomB, ClinicVisit::STATUS_COMPLETED);
    test()->dpbpRoomlessA = dpbpVisit($a, null, ClinicVisit::STATUS_REGISTERED);
    test()->dpbpRoomlessB = dpbpVisit($b, null, ClinicVisit::STATUS_REGISTERED);

    test()->dpbpPerawat = tap(userInRole('Perawat'), fn (User $u) => rmeMakePerawatActive($u, $a))->fresh();
    test()->dpbpAdmin = tap(userInRole('Admin Klinik'), fn (User $u) => rmeMakeAdminClinicActive($u, $a))->fresh();
    test()->dpbpKasir = tap(userInRole('Kasir'), fn (User $u) => rmeMakeKasirActive($u, $a))->fresh();
    test()->dpbpFrontOffice = tap(User::factory()->create(), fn (User $u) => rmeMakeFrontOfficeActive($u, $a))->fresh();
});

afterEach(function () {
    Carbon::setTestNow();
    unset($GLOBALS['dpbpPerformedChild']);
});

function dpbpFlag(string $key, bool $on): void
{
    $flags = config('feature_flags.flags', []);
    $flags[$key]['default'] = $on;
    $flags[$key]['env_value'] = null;
    config()->set('feature_flags.flags', $flags);
}

function dpbpVisit(Branch $branch, ?ClinicRoom $room, string $status): ClinicVisit
{
    $patient = Patient::factory()->create(['branch_id' => $branch->id]);

    return ClinicVisit::factory()->create([
        'branch_id' => $branch->id,
        'patient_id' => $patient->id,
        'doctor_id' => test()->dpbpDoctorRecord->id,
        'clinic_room_id' => $room?->id,
        'status' => $status,
        'visit_date' => '2026-11-17',
    ])->refresh();
}

/** A Doctor who also holds Perawat: context-bound to one working branch. */
function dpbpDualRole(): User
{
    $user = test()->dpbpDoctor;
    $user->assignRole('Perawat');

    return $user->fresh();
}

/**
 * What a client can observe of a response, minus what differs on every request
 * (the Date header, the per-request id, the encrypted cookie VALUES) and the
 * ONE key this request itself named, where the framework's 404 text echoes it
 * ("… [Model] <key>"). Any other key in the body stays visible (review 68bk
 * F-3): a 404 naming another record, or another key, does not compare equal.
 *
 * @return array<string, mixed>
 */
function dpbpObservable(TestResponse $response, int|string $requestedKey): array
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

function dpbpSend(User $viewer, string $method, string $url, bool $json, array $data = []): TestResponse
{
    test()->flushSession();

    return $json
        ? test()->actingAs($viewer)->json($method, $url, $data)
        : test()->actingAs($viewer)->call($method, $url, $data);
}

/**
 * The route under test for a visit or a missing key: method, URL and an
 * INVALID body for the write routes (so validation would answer 422 if it ran
 * first).
 *
 * @return array{0: string, 1: string, 2: array<string, mixed>}
 */
function dpbpRoute(string $route, Model|int $visit): array
{

    return match ($route) {
        'show' => ['GET', route('rme.visits.show', $visit), []],
        'edit' => ['GET', route('rme.visits.edit', $visit), []],
        'print' => ['GET', route('rme.visits.print', $visit), []],
        'update' => ['PUT', route('rme.visits.update', $visit), ['chief_complaint' => ['not', 'a', 'string']]],
        'transition' => ['POST', route('rme.visits.transition', $visit), ['status' => 'not-a-status']],
        'assign room' => ['PATCH', route('rme.visits.assign-room', $visit), ['clinic_room_id' => 'x']],
        'medical record (room gate)' => ['GET', route('rme.visits.medical-record.show', $visit), []],
        // The same URL on a placed visit that anchors its patient's book: MedicalRecordPolicy::viewWorkspace.
        'medical record (workspace)' => ['GET', route('rme.visits.medical-record.show', $visit), []],
        // `{odontogram}`-bound, behind the room gate, which decides on the odontogram's visit (review 68bk F-2).
        'odontogram update (room gate)' => ['PATCH', route('rme.odontograms.update', $visit), ['tooth_map_payload' => ['teeth' => 'not-an-array']]],
        'odontogram finalize (room gate)' => ['POST', route('rme.odontograms.finalize', $visit), []],
        // Rule 219 performed treatments (review 68bk F-1): admission, then the policy's 404, then validation.
        'performed treatment store' => ['POST', route('rme.visits.performed-treatments.store', $visit), ['quantity' => 'x']],
        'performed treatment declaration' => ['POST', route('rme.visits.performed-treatments.declaration', $visit), ['declaration_type' => 'x']],
        // An EXISTING child row on both sides ($GLOBALS['dpbpPerformedChild']), so only the visit differs (review 68bm R-1).
        'performed treatment void' => ['POST', route('rme.visits.performed-treatments.void', [$visit, $GLOBALS['dpbpPerformedChild'] ?? DPBP_MISSING_ID]), ['void_reason' => '']],
    };
}

/** Asserts that $record answers $viewer exactly as a missing one on the same route, JSON and HTML, and is a 404. */
function dpbpAssertLikeMissing(User $viewer, string $route, Model $record): void
{
    foreach ([true, false] as $json) {
        [$method, $existingUrl, $data] = dpbpRoute($route, $record);
        [, $missingUrl] = dpbpRoute($route, DPBP_MISSING_ID);

        $existing = dpbpObservable(dpbpSend($viewer, $method, $existingUrl, $json, $data), $record->getRouteKey());
        $missing = dpbpObservable(dpbpSend($viewer, $method, $missingUrl, $json, $data), DPBP_MISSING_ID);

        expect($missing['status'])->toBe(404, "{$route} missing ".($json ? 'JSON' : 'HTML'))
            ->and($existing)->toBe($missing, "{$route} existing out of branch ".($json ? 'JSON' : 'HTML'));
    }
}

/*
|--------------------------------------------------------------------------
| (c) ClinicVisitPolicy: out of the working branch reads as a missing visit
|--------------------------------------------------------------------------
*/

it('C-01 a context-bound account answers another branch\'s visit exactly as a missing visit, before validation', function (string $actor, string $route) {
    $viewer = match ($actor) {
        'Perawat' => test()->dpbpPerawat,
        'Admin Klinik' => test()->dpbpAdmin,
    };
    $visit = $route === 'medical record (room gate)' ? test()->dpbpRoomlessB : test()->dpbpVisitB;
    $before = $visit->fresh()->only(['status', 'chief_complaint', 'clinic_room_id']);

    dpbpAssertLikeMissing($viewer, $route, $visit);

    expect($visit->fresh()->only(['status', 'chief_complaint', 'clinic_room_id']))->toBe($before);
})->with(['Perawat', 'Admin Klinik'])
    ->with(['show', 'edit', 'print', 'update', 'transition', 'assign room', 'medical record (room gate)']);

it('C-02 a Doctor who also holds Perawat answers another branch\'s visit as a missing visit, encounter scope ON and OFF', function (bool $on, string $route) {
    dpbpFlag(DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG, $on);
    $doctorAlone = test()->dpbpDoctor;

    // Positive control: the Doctor alone reads its own finished visit in another RME branch (history).
    dpbpSend($doctorAlone, 'GET', route('rme.visits.show', test()->dpbpHistoryB), false)->assertOk();

    $visit = $route === 'medical record (room gate)' ? test()->dpbpRoomlessB : test()->dpbpVisitB;
    dpbpAssertLikeMissing(dpbpDualRole(), $route, $visit);
})->with(['flag ON' => [true], 'flag OFF' => [false]])
    ->with(['show', 'update', 'transition', 'medical record (room gate)', 'medical record (workspace)']);

it('C-03 a visit of a branch that is not RME-enabled answers Owner and Supervisor RME as a missing visit', function (string $role, string $route) {
    dpbpAssertLikeMissing(userInRole($role), $route, test()->dpbpVisitN);
})->with(['Owner', 'Supervisor RME'])->with(['show', 'print']);

it('C-03b Supervisor RME is refused a not-RME-enabled branch\'s visit on the write routes as a missing visit', function (string $route) {
    dpbpAssertLikeMissing(userInRole('Supervisor RME'), $route, test()->dpbpVisitN);
})->with(['update', 'transition']);

it('C-04 keeps every legitimate branch workflow: own branch, governance cross-branch reads, Super Admin and the room-gate redirect', function () {
    // Context-bound accounts inside their working branch.
    dpbpSend(test()->dpbpPerawat, 'GET', route('rme.visits.show', test()->dpbpVisitA), false)->assertOk();
    dpbpSend(test()->dpbpAdmin, 'GET', route('rme.visits.show', test()->dpbpVisitA), false)->assertOk();

    // Governance roles read every RME-enabled branch (CG-05 cross-branch reads).
    foreach (['Owner', 'Supervisor RME'] as $role) {
        dpbpSend(userInRole($role), 'GET', route('rme.visits.show', test()->dpbpVisitB), false)->assertOk();
    }

    // Super Admin is unchanged (Gate::before), even on a branch that is not RME-enabled.
    dpbpSend(userInRole('Super Admin'), 'GET', route('rme.visits.show', test()->dpbpVisitN), false)->assertOk();

    // The room gate still redirects a roomless visit of the account's own branch.
    dpbpSend(test()->dpbpPerawat, 'GET', route('rme.visits.medical-record.show', test()->dpbpRoomlessA), false)
        ->assertRedirect(route('rme.visits.show', test()->dpbpRoomlessA));

    // An own-branch write still reaches validation (422), not a 404.
    dpbpSend(test()->dpbpPerawat, 'PUT', route('rme.visits.update', test()->dpbpVisitA), true, ['chief_complaint' => ['x']])
        ->assertStatus(422);
});

it('C-04b a Doctor who also holds Perawat still opens the workspace and the visit of its working branch', function (bool $on) {
    dpbpFlag(DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG, $on);
    $dual = dpbpDualRole();

    dpbpSend($dual, 'GET', route('rme.visits.show', test()->dpbpVisitA), false)->assertOk();
    dpbpSend($dual, 'GET', route('rme.visits.medical-record.show', test()->dpbpVisitA), false)->assertOk();
})->with(['flag ON' => [true], 'flag OFF' => [false]]);

it('C-05 a record-independent refusal keeps its 403: the policy permission is asked before the branch', function () {
    // Kasir holds view_clinic_visits only: `update` is refused for its permission, in and out of its branch.
    foreach ([test()->dpbpVisitA, test()->dpbpVisitB] as $visit) {
        dpbpSend(test()->dpbpKasir, 'PUT', route('rme.visits.update', $visit), true, ['chief_complaint' => 'x'])
            ->assertForbidden();
    }

    // A Doctor's print refusal (rule 138 §18) is not a branch answer either.
    dpbpSend(dpbpDualRole(), 'GET', route('rme.visits.print', test()->dpbpVisitB), true)->assertForbidden();
});

it('C-05b an account without the route permission gets one 403 for an out-of-branch visit and a missing id (OD-243-M1)', function () {
    // Technician (a lab role) holds neither view_clinic_visits nor manage_clinic_visits.
    $technician = userInRole('Technician');

    foreach (['show', 'update', 'transition'] as $route) {
        foreach ([true, false] as $json) {
            [$method, $existingUrl, $data] = dpbpRoute($route, test()->dpbpVisitB);
            [, $missingUrl] = dpbpRoute($route, DPBP_MISSING_ID);

            $existing = dpbpObservable(dpbpSend($technician, $method, $existingUrl, $json, $data), test()->dpbpVisitB->getRouteKey());
            $missing = dpbpObservable(dpbpSend($technician, $method, $missingUrl, $json, $data), DPBP_MISSING_ID);

            expect($missing['status'])->toBe(403, "{$route} missing ".($json ? 'JSON' : 'HTML'))
                ->and($existing)->toBe($missing, "{$route} existing ".($json ? 'JSON' : 'HTML'));
        }
    }
});

it('C-07 an out-of-branch write is refused with no visit change, no audit row and no job', function (string $route) {
    Queue::fake();
    Bus::fake();
    $visit = test()->dpbpVisitB;
    $before = $visit->fresh()->getAttributes();
    $audit = AuditLog::query()->count();

    // A VALID body this time: the refusal must not depend on validation failing.
    $data = match ($route) {
        'update' => ['chief_complaint' => 'diubah dari cabang lain'],
        'transition' => ['status' => ClinicVisit::STATUS_COMPLETED],
        'assign room' => ['clinic_room_id' => test()->dpbpRoomA->id],
    };
    [$method, $url] = dpbpRoute($route, $visit);

    foreach ([test()->dpbpPerawat, test()->dpbpAdmin] as $viewer) {
        dpbpSend($viewer, $method, $url, true, $data)->assertNotFound();
    }

    expect($visit->fresh()->getAttributes())->toBe($before)
        ->and(AuditLog::query()->count())->toBe($audit);
    Queue::assertNothingPushed();
    Bus::assertNothingDispatched();
})->with(['update', 'transition', 'assign room']);

it('C-08 the odontogram routes answer an out-of-branch chart as a missing odontogram, never naming its visit (review 68bk F-2)', function (string $actor, string $route) {
    $viewer = $actor === 'Perawat' ? test()->dpbpPerawat : test()->dpbpAdmin;
    $visit = test()->dpbpRoomlessB;
    $chart = Odontogram::factory()->create(['clinic_visit_id' => $visit->id, 'branch_id' => $visit->branch_id]);
    $before = $chart->fresh()->getAttributes();

    dpbpAssertLikeMissing($viewer, $route, $chart);

    [$method, $url, $data] = dpbpRoute($route, $chart);
    expect((string) dpbpSend($viewer, $method, $url, true, $data)->getContent())
        ->not->toContain('ClinicVisit')
        ->not->toContain('] '.$visit->getRouteKey().'"')
        ->and($chart->fresh()->getAttributes())->toBe($before);
})->with(['Perawat', 'Admin Klinik'])
    ->with(['odontogram update (room gate)', 'odontogram finalize (room gate)']);

it('C-08b the room gate still redirects an own-branch roomless visit\'s odontogram', function (string $route) {
    $visit = test()->dpbpRoomlessA;
    $chart = Odontogram::factory()->create(['clinic_visit_id' => $visit->id, 'branch_id' => $visit->branch_id]);
    [$method, $url, $data] = dpbpRoute($route, $chart);

    dpbpSend(test()->dpbpPerawat, $method, $url, false, $data)->assertRedirect(route('rme.visits.show', $visit));
})->with(['odontogram update (room gate)', 'odontogram finalize (room gate)']);

/*
|--------------------------------------------------------------------------
| (c) Performed treatments (rule 219, review 68bk F-1): the policy's 404 before validation
|--------------------------------------------------------------------------
*/

function dpbpPerformedTreatmentsOn(): void
{
    dpbpFlag(RmePerformedTreatmentFeatureGuard::FLAG, true);
    // The pilot is branch A, the branch of the fixture encounter (rule 219 §15).
    config()->set(RmePerformedTreatmentPilotScope::CONFIG_KEY, [(string) test()->dpbpA->code]);
}

/** A synthetic, live performed-treatment row on $visit (test fixture only; no factory exists). */
function dpbpPerformedTreatmentRow(ClinicVisit $visit): RmePerformedTreatment
{
    $treatment = Treatment::factory()->create(['code' => 'TRT-DPBP-'.$visit->id, 'name' => 'Tindakan Uji', 'is_active' => true]);

    return RmePerformedTreatment::query()->forceCreate([
        'clinic_visit_id' => $visit->id,
        'treatment_id' => $treatment->id,
        'treatment_code_snapshot' => $treatment->code,
        'treatment_name_snapshot' => $treatment->name,
        'requires_lab_snapshot' => false,
        'quantity' => 1,
        'status' => RmePerformedTreatment::STATUS_PERFORMED,
        'submission_token' => '00000000-0000-4000-8000-'.str_pad((string) $visit->id, 12, '0', STR_PAD_LEFT),
        'recorded_by' => test()->dpbpDoctor->id,
        'recorded_by_doctor_id' => test()->dpbpDoctorRecord->id,
        'recorded_at' => now(),
    ]);
}

/** @return array<string, int> */
function dpbpPerformedTreatmentWrites(): array
{
    return [
        'treatments' => RmePerformedTreatment::query()->count(),
        'declarations' => RmeTreatmentDeclaration::query()->count(),
        'audit' => AuditLog::query()->count(),
    ];
}

it('P-01 a Perawat of another branch gets the 404 of a missing visit before validation on the performed-treatment routes, with no side effect', function (bool $on, string $route) {
    dpbpPerformedTreatmentsOn();
    $visit = dpbpEncounter();
    $perawatB = dpbpOutOfScopeUploader('a Perawat of another branch');
    dpbpFlag(DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG, $on);

    $child = dpbpPerformedTreatmentRow($visit);
    $GLOBALS['dpbpPerformedChild'] = $child->getKey();
    $childBefore = $child->fresh()->getAttributes();

    Queue::fake();
    Bus::fake();
    $writes = dpbpPerformedTreatmentWrites();

    dpbpAssertLikeMissing($perawatB, $route, $visit);

    expect(dpbpPerformedTreatmentWrites())->toBe($writes)
        ->and($child->fresh()->getAttributes())->toBe($childBefore);
    Queue::assertNothingPushed();
    Bus::assertNothingDispatched();
})->with(['encounter scope ON' => [true], 'encounter scope OFF' => [false]])
    ->with(['performed treatment store', 'performed treatment declaration', 'performed treatment void']);

it('P-02 inside the branch validation still answers 422 and the treating doctor still declares', function (bool $on) {
    dpbpPerformedTreatmentsOn();
    $visit = dpbpEncounter();
    dpbpFlag(DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG, $on);

    foreach (['performed treatment store', 'performed treatment declaration'] as $route) {
        [$method, $url, $data] = dpbpRoute($route, $visit);
        dpbpSend(test()->dpbpPerawat, $method, $url, true, $data)->assertStatus(422);
        dpbpSend(test()->dpbpDoctor, $method, $url, true, $data)->assertStatus(422);
    }

    dpbpSend(test()->dpbpDoctor, 'POST', route('rme.visits.performed-treatments.declaration', $visit), false, [
        'declaration_type' => RmeTreatmentDeclaration::TYPE_HAS_TREATMENT,
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect(RmeTreatmentDeclaration::query()->where('clinic_visit_id', $visit->id)->count())->toBe(1);
})->with(['encounter scope ON' => [true], 'encounter scope OFF' => [false]]);

it('P-03 with the performed-treatment flag OFF (the default) the routes keep their admission 404 for every account', function () {
    $visit = dpbpEncounter();

    foreach (['performed treatment store', 'performed treatment declaration'] as $route) {
        [$method, $url, $data] = dpbpRoute($route, $visit);
        dpbpSend(test()->dpbpDoctor, $method, $url, true, $data)->assertNotFound();
        dpbpSend(test()->dpbpPerawat, $method, $url, true, $data)->assertNotFound();
    }

    expect(RmeTreatmentDeclaration::query()->count())->toBe(0);
});

it('C-06 the service re-assertion answers the same 404 out of the branch and keeps its 403 otherwise', function () {
    $service = app(ClinicVisitService::class);
    $visitB = test()->dpbpVisitB->fresh();

    expect(fn () => $service->update($visitB, ['chief_complaint' => 'diubah'], test()->dpbpPerawat))
        ->toThrow(fn (AuthorizationException $e) => expect($e->status())->toBe(404))
        ->and(fn () => $service->assignRoom($visitB, (int) test()->dpbpRoomA->id, test()->dpbpAdmin))
        ->toThrow(fn (AuthorizationException $e) => expect($e->status())->toBe(404))
        ->and(fn () => $service->update(test()->dpbpVisitA->fresh(), ['chief_complaint' => 'diubah'], test()->dpbpKasir))
        ->toThrow(fn (AuthorizationException $e) => expect([$e->status(), $e->getMessage()])
            ->toBe([null, 'Akun ini tidak berwenang mengubah kunjungan tersebut.']));

    expect($visitB->fresh()->chief_complaint)->not->toBe('diubah');

    // Inside the branch the service still writes.
    $service->update(test()->dpbpVisitA->fresh(), ['chief_complaint' => 'diubah'], test()->dpbpPerawat);
    expect(test()->dpbpVisitA->fresh()->chief_complaint)->toBe('diubah');
});

/*
|--------------------------------------------------------------------------
| (d) Clinical-photo upload: out of scope reads as a missing visit
|--------------------------------------------------------------------------
*/

/** An in-progress visit at branch A whose PTM is EXECUTED with documentation YA. */
function dpbpEncounter(): ClinicVisit
{
    $visit = test()->dpbpVisitA->fresh();
    $consents = app(RmeVisitConsentService::class);
    $consent = $consents->sign($visit, test()->dpbpFrontOffice, [
        'template_code' => 'PERSETUJUAN_TINDAKAN_MEDIS',
        'consenter_relationship' => 'self',
        'medical_action' => 'Penambalan gigi 36',
        'treatment_summary' => 'Penambalan',
        'documentation_consent' => '1',
        'consenter_signature' => validPodSignatureData(),
    ]);
    $consents->countersign($consent->fresh(), test()->dpbpDoctor, ['doctor_signature' => validPodSignatureData()]);

    return $visit->fresh();
}

function dpbpJpeg(): string
{
    $image = imagecreatetruecolor(160, 120);
    imagefilledrectangle($image, 0, 0, 159, 119, imagecolorallocate($image, 200, 120, 90));
    ob_start();
    imagejpeg($image, null, 90);
    $bytes = (string) ob_get_clean();
    imagedestroy($image);

    return $bytes;
}

/** @return array<string, mixed> */
function dpbpPhotoPayload(string $payload): array
{
    return match ($payload) {
        'a valid JPEG' => ['photo' => UploadedFile::fake()->createWithContent('foto.jpg', dpbpJpeg())],
        'no file' => [],
        'not an image' => ['photo' => UploadedFile::fake()->createWithContent('foto.jpg', 'not an image')],
    };
}

/** @return array{audit: int, photos: int, photoObjects: array<int, string>, allObjects: array<int, string>} */
function dpbpWrites(): array
{
    return [
        'audit' => AuditLog::query()->count(),
        'photos' => RmeClinicalPhoto::query()->count(),
        'photoObjects' => ClinicalEvidenceStorage::disk()->allFiles(RmeClinicalPhotoService::DIRECTORY),
        // Everything on the clinical evidence disk (the consent signatures of the fixture included).
        'allObjects' => ClinicalEvidenceStorage::disk()->allFiles(),
    ];
}

function dpbpOutOfScopeUploader(string $who): User
{
    return match ($who) {
        // Another doctor at the same branch, never on this patient.
        'another doctor' => rmeMakeDoctorOnline(
            Doctor::factory()->withAllowedBranches([test()->dpbpA])->create(),
            test()->dpbpA,
            ClinicRoom::factory()->create(['branch_id' => test()->dpbpA->id, 'status' => ClinicRoom::STATUS_ACTIVE]),
        )->fresh(),
        // A Perawat working at another branch.
        'a Perawat of another branch' => tap(userInRole('Perawat'), fn (User $u) => rmeMakePerawatActive($u, test()->dpbpB))->fresh(),
    };
}

it('D-01 an upload outside the branch or the patient scope answers exactly as a missing visit, before validation, with no side effect', function (string $who, bool $on, string $payload) {
    dpbpFlag(DPBP_PHOTO_FLAG, true);
    $visit = dpbpEncounter();
    $uploader = dpbpOutOfScopeUploader($who);
    dpbpFlag(DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG, $on);

    $decoded = new stdClass;
    $decoded->count = 0;
    app()->bind(ClinicalPhotoNormalizer::class, fn () => new class($decoded) extends ClinicalPhotoNormalizer
    {
        public function __construct(private stdClass $probe) {}

        public function normalize(string $binary): array
        {
            $this->probe->count++;

            return parent::normalize($binary);
        }
    });

    Queue::fake();
    Bus::fake();
    $writes = dpbpWrites();

    foreach ([true, false] as $json) {
        $existing = dpbpObservable(dpbpSend($uploader, 'POST', route('rme.visits.clinical-photos.store', $visit), $json, dpbpPhotoPayload($payload)), $visit->getRouteKey());
        $missing = dpbpObservable(dpbpSend($uploader, 'POST', route('rme.visits.clinical-photos.store', DPBP_MISSING_ID), $json, dpbpPhotoPayload($payload)), DPBP_MISSING_ID);

        expect($missing['status'])->toBe(404)
            ->and($existing)->toBe($missing, ($json ? 'JSON' : 'HTML').' upload out of scope');
    }

    expect(dpbpWrites())->toBe($writes)
        ->and($writes['photos'])->toBe(0)
        ->and($writes['photoObjects'])->toBe([])
        ->and($decoded->count)->toBe(0);
    Queue::assertNothingPushed();
    Bus::assertNothingDispatched();
})->with(['another doctor', 'a Perawat of another branch'])
    ->with(['encounter scope ON' => [true], 'encounter scope OFF' => [false]])
    ->with(['a valid JPEG', 'no file', 'not an image']);

it('D-02 the service answers the same 404 out of scope and writes nothing; the account refusals keep their 403', function () {
    dpbpFlag(DPBP_PHOTO_FLAG, true);
    $visit = dpbpEncounter();
    $service = app(RmeClinicalPhotoService::class);
    $other = dpbpOutOfScopeUploader('another doctor');

    expect($service->uploadAccountRefusal($other, $visit))->toBe(RmeClinicalPhotoService::MESSAGE_UPLOAD_SCOPE)
        ->and(fn () => $service->upload($visit, $other, UploadedFile::fake()->createWithContent('foto.jpg', dpbpJpeg())))
        ->toThrow(fn (AuthorizationException $e) => expect($e->status())->toBe(404))
        ->and(dpbpWrites()['photos'])->toBe(0)
        ->and(dpbpWrites()['photoObjects'])->toBe([]);

    // Record-independent: the uploader allowlist binds Super Admin (403), the route permission refuses Front Office (403).
    $superAdmin = userInRole('Super Admin');
    dpbpSend($superAdmin, 'POST', route('rme.visits.clinical-photos.store', $visit), true, dpbpPhotoPayload('a valid JPEG'))
        ->assertForbidden();
    expect(fn () => $service->upload($visit, $superAdmin, UploadedFile::fake()->createWithContent('foto.jpg', dpbpJpeg())))
        ->toThrow(fn (AuthorizationException $e) => expect([$e->status(), $e->getMessage()])
            ->toBe([null, RmeClinicalPhotoService::MESSAGE_UPLOAD_ROLE]));
    dpbpSend(test()->dpbpFrontOffice, 'POST', route('rme.visits.clinical-photos.store', $visit), true, dpbpPhotoPayload('a valid JPEG'))
        ->assertForbidden();

    expect(dpbpWrites()['photos'])->toBe(0);
});

it('D-02b an account without the upload permission gets one 403 for an existing visit and a missing id (OD-243-M1)', function (string $payload) {
    dpbpFlag(DPBP_PHOTO_FLAG, true);
    $visit = dpbpEncounter();
    Queue::fake();
    Bus::fake();
    $writes = dpbpWrites();

    foreach ([true, false] as $json) {
        $existing = dpbpObservable(dpbpSend(test()->dpbpFrontOffice, 'POST', route('rme.visits.clinical-photos.store', $visit), $json, dpbpPhotoPayload($payload)), $visit->getRouteKey());
        $missing = dpbpObservable(dpbpSend(test()->dpbpFrontOffice, 'POST', route('rme.visits.clinical-photos.store', DPBP_MISSING_ID), $json, dpbpPhotoPayload($payload)), DPBP_MISSING_ID);

        expect($missing['status'])->toBe(403)
            ->and($existing)->toBe($missing, ($json ? 'JSON' : 'HTML').' upload without permission');
    }

    expect(dpbpWrites())->toBe($writes);
    Queue::assertNothingPushed();
    Bus::assertNothingDispatched();
})->with(['a valid JPEG', 'no file']);

it('D-03 the visit\'s own doctor and a Perawat of the branch still upload, encounter scope ON and OFF', function (bool $on) {
    dpbpFlag(DPBP_PHOTO_FLAG, true);
    $visit = dpbpEncounter();
    dpbpFlag(DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG, $on);

    dpbpSend(test()->dpbpDoctor, 'POST', route('rme.visits.clinical-photos.store', $visit), true, dpbpPhotoPayload('a valid JPEG'))
        ->assertCreated();
    dpbpSend(test()->dpbpPerawat, 'POST', route('rme.visits.clinical-photos.store', $visit), true, dpbpPhotoPayload('a valid JPEG'))
        ->assertCreated();

    expect(RmeClinicalPhoto::query()->count())->toBe(2)
        ->and(ClinicalEvidenceStorage::disk()->allFiles(RmeClinicalPhotoService::DIRECTORY))->toHaveCount(2);
})->with(['encounter scope ON' => [true], 'encounter scope OFF' => [false]]);
