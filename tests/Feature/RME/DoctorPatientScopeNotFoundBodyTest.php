<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| DMS-RME-COMPREHENSIVE-CLOSURE-1 memo M2.1/M2.2 — rule 243 §2.10 "Existence",
| the "known limit, a precondition for ON": a missing route-bound record renders
| the scope's own 404
|--------------------------------------------------------------------------
| With `rme.doctor_encounter_scope` ON every scope refusal is the message-less
| `Response::denyAsNotFound()`, rendered "Not Found". A native visit or sheet
| missing from route-model binding still answered JSON "No query results for
| model …", and a bare abort(404) (the amendment request's 404 before
| validation) an empty message, so a doctor could tell an id that does not exist
| from one that exists out of scope. For an account the scope applies to, both
| now render "Not Found", byte for byte. The flag OFF, the exempt roles and
| other accounts keep the framework's body; a failure while deciding renders the
| neutral 404, never a 500.
|
| Selected by the existing `DoctorPatientScope` critical-gate token in both
| runner variants; declared in critical_gate_mandatory_suites. Helper prefix
| `dpnf` is unique (the critical gate loads every suite into one process).
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\Clinic\Models\Clinic;
use App\Modules\ClinicRoom\Models\ClinicRoom;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\MedicalRecord\Models\MedicalRecord;
use App\Modules\MedicalRecord\Models\MedicalRecordHandwritingPage;
use App\Modules\Patient\Models\Patient;
use App\Modules\RME\Services\DoctorPatientScopeService;
use App\Support\Storage\ClinicalEvidenceStorage;
use Carbon\Carbon;
use Database\Seeders\BranchSeeder;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

const DPNF_FLAG = 'rme.doctor_encounter_scope';

/** An id no record holds (inside the route-key pattern, so it reaches route-model binding). */
const DPNF_MISSING_ID = 987654321;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC')); // 10:00 WITA
    // Production renders without debug output; the bodies compared are those.
    config()->set('app.debug', false);

    test()->seed(BranchSeeder::class);
    seedAccessControl();
    Storage::fake(ClinicalEvidenceStorage::diskName());
    Storage::fake('public');

    test()->dpnfBranch = Branch::factory()->create(['code' => 'NF01', 'is_rme_enabled' => true]);
    $roomA = ClinicRoom::factory()->create(['branch_id' => test()->dpnfBranch->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    $roomB = ClinicRoom::factory()->create(['branch_id' => test()->dpnfBranch->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    test()->dpnfRoom = $roomA;
    $clinic = Clinic::factory()->create();

    // One doctor per room; B's visits are created in A's room so that, from A's
    // side, the rule 138 room scope admits them and only the encounter scope decides.
    foreach (['A' => $roomA, 'B' => $roomB] as $name => $room) {
        $doctor = Doctor::factory()->create(['clinic_id' => $clinic->id, 'branch_id' => test()->dpnfBranch->id, 'name' => 'drg. Dokter '.$name.' Tidak Ada']);
        $user = User::factory()->create()->assignRole('Doctor');
        $doctor->update(['user_id' => $user->id]);
        $doctor->branches()->sync([(int) test()->dpnfBranch->id]);
        rmeMakeDoctorOnline($doctor, test()->dpnfBranch, $room, $user);
        $user->givePermissionTo(['view_clinic_visits', 'manage_clinic_visits']);

        test()->{'dpnfDoctor'.$name} = $doctor->refresh();
        test()->{'dpnfUser'.$name} = $user->refresh();
    }

    test()->dpnfPatient = Patient::factory()->create(['branch_id' => test()->dpnfBranch->id]);
});

afterEach(function () {
    Carbon::setTestNow();
});

function dpnfFlag(bool $on): void
{
    $flags = config('feature_flags.flags', []);
    $flags[DPNF_FLAG]['default'] = $on;
    $flags[DPNF_FLAG]['env_value'] = null;
    config()->set('feature_flags.flags', $flags);
}

function dpnfVisit(Doctor $doctor, string $status, array $overrides = []): ClinicVisit
{
    return ClinicVisit::factory()->create(array_merge([
        'branch_id' => test()->dpnfBranch->id,
        'patient_id' => test()->dpnfPatient->id,
        'doctor_id' => $doctor->id,
        'clinic_room_id' => test()->dpnfRoom->id,
        'status' => $status,
        'visit_date' => '2026-11-17',
    ], $overrides))->refresh();
}

/**
 * The book on B's 2025 visit; B's live PRE-EXAM encounter today with its own
 * per-visit sheet and a page of it; A at the cashier today (read mode
 * `history`): A may read neither B's live visit nor its sheet or page.
 */
function dpnfFixture(): array
{
    $bookVisit = dpnfVisit(test()->dpnfDoctorB, ClinicVisit::STATUS_COMPLETED, [
        'completed_at' => '2025-01-01 03:00:00',
        'visit_date' => '2025-01-01',
    ]);
    MedicalRecord::factory()->create([
        'clinic_visit_id' => $bookVisit->id,
        'branch_id' => $bookVisit->branch_id,
        'patient_id' => $bookVisit->patient_id,
        'doctor_id' => $bookVisit->doctor_id,
        'canonical_visit_id' => $bookVisit->id,
    ]);
    $bLive = dpnfVisit(test()->dpnfDoctorB, ClinicVisit::STATUS_IN_PROGRESS);
    $sheet = MedicalRecord::factory()->create([
        'clinic_visit_id' => $bLive->id,
        'branch_id' => $bLive->branch_id,
        'patient_id' => $bLive->patient_id,
        'doctor_id' => $bLive->doctor_id,
        'canonical_visit_id' => $bookVisit->id,
    ])->refresh();
    $path = sprintf('rme/handwriting/dpnf-%d-2.png', $sheet->id);
    Storage::disk(ClinicalEvidenceStorage::diskName())->put($path, 'dpnf-png-bytes');
    $page = MedicalRecordHandwritingPage::query()->create([
        'medical_record_id' => $sheet->id,
        'clinic_visit_id' => $bLive->id,
        'branch_id' => $sheet->branch_id,
        'doctor_id' => $sheet->doctor_id,
        'page_number' => 2,
        'handwriting_path' => $path,
        'handwriting_hash' => str_repeat('c', 64),
        'saved_at' => now(),
        'authored_clinic_visit_id' => $bLive->id,
    ]);
    dpnfVisit(test()->dpnfDoctorA, ClinicVisit::STATUS_CASHIER_PENDING);

    return compact('bLive', 'sheet', 'page');
}

/**
 * Each pair: the route for an id that does not exist, and the route for an id
 * that exists out of the scope.
 *
 * @return array<string, array{0: string, 1: string}>
 */
function dpnfReadPairs(array $f): array
{
    return [
        'visit page' => [route('rme.visits.show', DPNF_MISSING_ID), route('rme.visits.show', $f['bLive'])],
        'sheet versions' => [route('rme.amendments.versions.sheet', DPNF_MISSING_ID), route('rme.amendments.versions.sheet', $f['sheet'])],
        'sheet page image' => [route('rme.handwriting-pages.image', DPNF_MISSING_ID), route('rme.handwriting-pages.image', $f['page'])],
    ];
}

function dpnfJson(User $viewer, string $url, string $method = 'GET'): TestResponse
{
    return test()->actingAs($viewer)->json($method, $url);
}

/*
|--------------------------------------------------------------------------
| 1 — the gap: one 404 body for a missing id and an out-of-scope one
|--------------------------------------------------------------------------
*/

it('DPNF-01 answers a missing native visit, sheet and page exactly like one out of scope', function () {
    dpnfFlag(true);
    $f = dpnfFixture();
    $a = test()->dpnfUserA;

    foreach (dpnfReadPairs($f) as $surface => [$missingUrl, $outOfScopeUrl]) {
        $missing = dpnfJson($a, $missingUrl)->assertNotFound();
        $outOfScope = dpnfJson($a, $outOfScopeUrl)->assertNotFound();

        expect($missing->json())->toBe(['message' => 'Not Found'], $surface)
            ->and($missing->getContent())->toBe($outOfScope->getContent(), $surface);
    }
});

it('DPNF-02 answers the amendment request\'s bare 404 exactly like a missing sheet', function () {
    dpnfFlag(true);
    $f = dpnfFixture();
    $a = test()->dpnfUserA;

    // RmeAmendmentActionRequest::authorize() refuses a sheet the doctor may not see with abort(404), before validation.
    $missing = dpnfJson($a, route('rme.amendments.store-sheet', DPNF_MISSING_ID), 'POST')->assertNotFound();
    $outOfScope = dpnfJson($a, route('rme.amendments.store-sheet', $f['sheet']), 'POST')->assertNotFound();

    expect($outOfScope->json())->toBe(['message' => 'Not Found'])
        ->and($missing->getContent())->toBe($outOfScope->getContent());
});

it('DPNF-03 never shows the model or the id in a scoped doctor\'s 404', function () {
    dpnfFlag(true);
    dpnfFixture();

    $body = dpnfJson(test()->dpnfUserA, route('rme.visits.show', DPNF_MISSING_ID))->assertNotFound()->getContent();

    expect($body)->not->toContain('No query results')
        ->and($body)->not->toContain('ClinicVisit')
        ->and($body)->not->toContain((string) DPNF_MISSING_ID);
});

/*
|--------------------------------------------------------------------------
| 2 — what does not change
|--------------------------------------------------------------------------
*/

it('DPNF-04 keeps the framework body with the flag OFF', function () {
    dpnfFlag(false);
    dpnfFixture();

    dpnfJson(test()->dpnfUserA, route('rme.visits.show', DPNF_MISSING_ID))
        ->assertNotFound()
        ->assertJsonPath('message', sprintf('No query results for model [%s] %d', ClinicVisit::class, DPNF_MISSING_ID));
});

it('DPNF-05 keeps the framework body for the exempt roles with the flag ON', function () {
    dpnfFlag(true);
    dpnfFixture();
    $supervisor = rmeClinicalAuthor();

    dpnfJson($supervisor, route('rme.visits.show', DPNF_MISSING_ID))
        ->assertNotFound()
        ->assertJsonPath('message', sprintf('No query results for model [%s] %d', ClinicVisit::class, DPNF_MISSING_ID));
});

it('DPNF-06 keeps the HTML 404 page identical for a missing and an out-of-scope visit', function (bool $on) {
    dpnfFlag($on);
    $f = dpnfFixture();
    $a = test()->dpnfUserA;

    $missing = $this->actingAs($a)->get(route('rme.visits.show', DPNF_MISSING_ID))->assertNotFound();

    if ($on) {
        $outOfScope = $this->actingAs($a)->get(route('rme.visits.show', $f['bLive']))->assertNotFound();
        expect($missing->getContent())->toBe($outOfScope->getContent());
    }

    expect($missing->getContent())->not->toContain('No query results');
})->with(['flag ON' => true, 'flag OFF' => false]);

it('DPNF-07 renders the neutral 404, never a 500, when the account cannot be decided, and logs the failure\'s class only', function () {
    dpnfFlag(true);
    app()->bind(DoctorPatientScopeService::class, fn () => throw new RuntimeException('dpnf: the scope cannot be decided'));
    Log::spy();
    $request = Request::create('/rme/visits/'.DPNF_MISSING_ID, 'GET', server: ['HTTP_ACCEPT' => 'application/json']);

    $response = app(ExceptionHandler::class)->render(
        $request,
        (new ModelNotFoundException)->setModel(ClinicVisit::class, [DPNF_MISSING_ID]),
    );

    expect($response->getStatusCode())->toBe(404)
        ->and(json_decode((string) $response->getContent(), true))->toBe(['message' => 'Not Found']);

    // A warning (never report()) naming the class only: no exception message, no id.
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $context === ['type' => RuntimeException::class]
            && ! str_contains($message, 'dpnf:')
            && ! str_contains($message, (string) DPNF_MISSING_ID))
        ->once();
    Log::shouldNotHaveReceived('error');
});

it('DPNF-08 keeps an HTTP 404\'s headers and the original exception behind the neutral text', function () {
    $original = new NotFoundHttpException('', null, 0, ['X-Dpnf' => 'kept']);
    $neutral = DoctorPatientScopeService::neutralNotFound($original);
    $model = (new ModelNotFoundException)->setModel(ClinicVisit::class, [DPNF_MISSING_ID]);

    expect($neutral->getMessage())->toBe('Not Found')
        ->and($neutral->getHeaders())->toBe(['X-Dpnf' => 'kept'])
        ->and($neutral->getPrevious())->toBe($original)
        ->and(DoctorPatientScopeService::neutralNotFound($neutral))->toBe($neutral)
        ->and(DoctorPatientScopeService::neutralNotFound($model)->getPrevious())->toBe($model);
});
