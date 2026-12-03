<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Rule 228 §16 — record writes follow the clinical-document branch scope
|--------------------------------------------------------------------------
| Synthetic identities only. Selected by the existing `RmeClinicalWriteAuthority`
| critical-gate token in both runner variants; declared in
| critical_gate_mandatory_suites. Helper prefix `rbbs` is unique.
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\ClinicRoom\Models\ClinicRoom;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\MedicalRecord\Models\MedicalRecord;
use App\Modules\Odontogram\Models\Odontogram;
use App\Modules\Patient\Models\Patient;
use App\Modules\RME\Services\DoctorPatientScopeService;
use App\Support\Storage\ClinicalEvidenceStorage;
use Carbon\Carbon;
use Database\Seeders\BranchSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;

/** An id no record holds (inside the route-key pattern, so it reaches route-model binding). */
const RBBS_MISSING_ID = 987654324;

const RBBS_STATES = ['waiting', 'in_progress', 'cashier_pending', 'completed', 'cancelled'];

const RBBS_DOORS = [
    'sheet store', 'sheet update', 'sheet finalize', 'handwriting store', 'diagnosis store',
    'odontogram store', 'odontogram update', 'odontogram finalize',
];

beforeEach(function () {
    // 10:00 WITA on 2026-11-17: one clinical day in both zones (CG-12, CG-20).
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC'));
    config()->set('app.debug', false);

    test()->seed(BranchSeeder::class);
    seedAccessControl();
    Storage::fake(ClinicalEvidenceStorage::diskName());

    test()->rbbsB1 = Branch::factory()->create(['code' => 'BSX1', 'is_active' => true, 'is_rme_enabled' => true]);
    test()->rbbsB2 = Branch::factory()->create(['code' => 'BSX2', 'is_active' => true, 'is_rme_enabled' => true]);
    test()->rbbsRoom1 = ClinicRoom::factory()->create(['branch_id' => test()->rbbsB1->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    test()->rbbsRoom2 = ClinicRoom::factory()->create(['branch_id' => test()->rbbsB2->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    test()->rbbsDoctor = Doctor::factory()->withAllowedBranches([test()->rbbsB1, test()->rbbsB2])->create(['name' => 'drg. Uji Cabang']);
    test()->rbbsN = 0;
});

afterEach(function () {
    Carbon::setTestNow();
});

/** @return array{visit: ClinicVisit, sheet: MedicalRecord, chart: Odontogram, patient: Patient} */
function rbbsRecords(Branch $branch, string $status, bool $signed = false): array
{
    $n = ++test()->rbbsN;
    $patient = Patient::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'Pasien Uji Sintetis Cabang '.$n,
        'medical_record_number' => 'RBBS-RM-'.str_pad((string) $n, 6, '0', STR_PAD_LEFT),
        'ktp_number' => '730000000002'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
    ]);
    $visit = ClinicVisit::factory()->create([
        'branch_id' => $branch->id,
        'patient_id' => $patient->id,
        'doctor_id' => test()->rbbsDoctor->id,
        'clinic_room_id' => $branch->is(test()->rbbsB1) ? test()->rbbsRoom1->id : test()->rbbsRoom2->id,
        'status' => $status,
        'visit_date' => '2026-11-17',
        'completed_at' => $status === 'completed' ? '2026-11-17 01:00:00' : null,
    ])->refresh();

    if ($signed) {
        rmeSignedConsentFor($visit);
    }

    return [
        'visit' => $visit,
        'sheet' => MedicalRecord::factory()->create(['clinic_visit_id' => $visit->id, 'patient_id' => $patient->id, 'branch_id' => $branch->id, 'doctor_id' => $visit->doctor_id]),
        'chart' => Odontogram::factory()->create(['clinic_visit_id' => $visit->id, 'branch_id' => $branch->id]),
        'patient' => $patient,
    ];
}

function rbbsUser(string $role, Branch $branch): User
{
    $user = User::factory()->create()->assignRole(explode('+', $role));

    match (explode('+', $role)[0]) {
        'Front Office' => rmeMakeFrontOfficeActive($user, $branch),
        'Admin Klinik' => rmeMakeAdminClinicActive($user, $branch),
        'Perawat' => rmeMakePerawatActive($user, $branch),
        'Kasir' => rmeMakeKasirActive($user, $branch),
        default => null,
    };

    return $user->fresh();
}

/**
 * @param  array{visit: ClinicVisit, sheet: MedicalRecord, chart: Odontogram}|null  $records  null: no such id
 * @return array{0: string, 1: string, 2: array<string, mixed>, 3: int}
 */
function rbbsRoute(string $door, ?array $records, bool $valid): array
{
    $visit = $records['visit'] ?? RBBS_MISSING_ID;
    $nested = [$visit, $records['sheet'] ?? RBBS_MISSING_ID];
    $chart = $records['chart'] ?? RBBS_MISSING_ID;
    $named = $records === null ? RBBS_MISSING_ID : (int) (str_starts_with($door, 'odontogram') && $door !== 'odontogram store' ? $records['chart']->id : $records['visit']->id);
    $text = $valid ? 'uji sintetis' : ['bukan', 'teks'];

    return match ($door) {
        'sheet store' => ['POST', route('rme.visits.medical-record.store', $visit), ['subjective' => $text], $named],
        'sheet update' => ['PATCH', route('rme.visits.medical-record.update', $nested), ['subjective' => $text], $named],
        'sheet finalize' => ['POST', route('rme.visits.medical-record.finalize', $nested), [], $named],
        'handwriting store' => ['POST', route('rme.visits.medical-record.handwriting.store', $nested), ['handwriting_data' => $valid ? validPodSignatureData() : ''], $named],
        'diagnosis store' => ['POST', route('rme.visits.medical-record.diagnoses.store', $nested), ['diagnosis_role' => $text], $named],
        'odontogram store' => ['PATCH', route('rme.visits.odontogram.store', $visit), ['summary_notes' => $text], $named],
        'odontogram update' => ['PATCH', route('rme.odontograms.update', $chart), ['summary_notes' => $text], $named],
        'odontogram finalize' => ['POST', route('rme.odontograms.finalize', $chart), [], $named],
    };
}

function rbbsSend(User $viewer, string $door, ?array $records, bool $json, bool $valid): TestResponse
{
    test()->flushSession();
    [$method, $url, $data] = rbbsRoute($door, $records, $valid);

    return $json
        ? test()->actingAs($viewer)->json($method, $url, $data)
        : test()->actingAs($viewer)->call($method, $url, $data);
}

/** What a client can observe, minus what differs on every request and the ONE key this request named. */
function rbbsObservable(TestResponse $response, int $requestedKey): array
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

    return [
        'status' => $response->getStatusCode(),
        'headers' => $headers,
        'cookies' => $cookies,
        'body' => (string) preg_replace('/\] '.$requestedKey.'(?!\d)/', '] {requested key}', (string) $response->getContent()),
    ];
}

/** Every clinical row a refused write could touch. */
function rbbsState(): array
{
    return collect(['trx_clinic_visits', 'trx_medical_records', 'trx_medical_record_handwritings', 'trx_odontograms', 'sys_audit_logs'])
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])
        ->all();
}

function rbbsAssertLikeMissing(User $viewer, string $door, array $records): void
{
    $before = rbbsState();

    foreach ([true, false] as $json) {
        foreach ([true, false] as $valid) {
            $label = $door.($json ? ' JSON' : ' HTML').($valid ? ' valid' : ' invalid');
            $existing = rbbsObservable(rbbsSend($viewer, $door, $records, $json, $valid), rbbsRoute($door, $records, $valid)[3]);
            $missing = rbbsObservable(rbbsSend($viewer, $door, null, $json, $valid), RBBS_MISSING_ID);

            expect($missing['status'])->toBe(404, $label)
                ->and($existing)->toBe($missing, $label)
                ->and($existing['body'])->not->toContain((string) $records['patient']->name)
                ->not->toContain((string) $records['patient']->medical_record_number);
        }
    }

    expect(rbbsState())->toBe($before);
}

/*
|--------------------------------------------------------------------------
| Outside the branch scope
|--------------------------------------------------------------------------
*/

it('BS-01 a front-desk write outside the branch scope answers not found and writes nothing', function (string $role, string $door) {
    $viewer = rbbsUser($role, test()->rbbsB1);

    foreach (RBBS_STATES as $state) {
        rbbsAssertLikeMissing($viewer, $door, rbbsRecords(test()->rbbsB2, $state));
    }
})->with(['Front Office', 'Admin Klinik', 'Front Office+Data Analyst'])->with(RBBS_DOORS);

it('BS-02 the same with a consented visit', function (string $role, string $door) {
    rbbsAssertLikeMissing(rbbsUser($role, test()->rbbsB1), $door, rbbsRecords(test()->rbbsB2, 'in_progress', signed: true));
})->with(['Front Office', 'Admin Klinik'])->with(RBBS_DOORS);

it('BS-03 the doctor encounter scope flag changes nothing here', function (bool $on, string $door) {
    $flags = config('feature_flags.flags', []);
    $flags[DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG]['default'] = $on;
    $flags[DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG]['env_value'] = null;
    config()->set('feature_flags.flags', $flags);

    rbbsAssertLikeMissing(rbbsUser('Front Office', test()->rbbsB1), $door, rbbsRecords(test()->rbbsB2, 'in_progress'));
})->with(['flag ON' => [true], 'flag OFF' => [false]])->with(RBBS_DOORS);

it('BS-04 the medical-record page outside the branch scope answers not found', function (string $role) {
    $viewer = rbbsUser($role, test()->rbbsB1);

    foreach (RBBS_STATES as $state) {
        $visit = rbbsRecords(test()->rbbsB2, $state)['visit'];

        foreach ([true, false] as $json) {
            $get = function (int $id) use ($viewer, $json): array {
                test()->flushSession();
                $url = route('rme.visits.medical-record.show', $id);

                return rbbsObservable($json ? test()->actingAs($viewer)->getJson($url) : test()->actingAs($viewer)->get($url), $id);
            };

            expect($get($visit->id))->toBe($get(RBBS_MISSING_ID), $state);
        }
    }
})->with(['Front Office', 'Admin Klinik', 'Kasir']);

it('BS-05 a sheet outside the branch scope under an own visit answers not found', function () {
    $viewer = rbbsUser('Front Office', test()->rbbsB1);
    $own = rbbsRecords(test()->rbbsB1, 'in_progress');
    $foreign = rbbsRecords(test()->rbbsB2, 'in_progress');

    $send = function (int $sheetId) use ($viewer, $own): array {
        test()->flushSession();

        return rbbsObservable(test()->actingAs($viewer)->postJson(route('rme.visits.medical-record.finalize', [$own['visit'], $sheetId])), $sheetId);
    };

    expect($send($foreign['sheet']->id))->toBe($send(RBBS_MISSING_ID));
});

/*
|--------------------------------------------------------------------------
| Everything else is unchanged
|--------------------------------------------------------------------------
*/

it('BS-06 in its own branch the front desk still gets the reason, and still writes nothing', function (string $role) {
    $viewer = rbbsUser($role, test()->rbbsB1);
    $waiting = rbbsRecords(test()->rbbsB1, 'waiting');
    $active = rbbsRecords(test()->rbbsB1, 'in_progress', signed: true);
    $before = rbbsState();

    rbbsSend($viewer, 'odontogram store', $waiting, true, true)->assertStatus(422)->assertJsonValidationErrors('consent');
    rbbsSend($viewer, 'odontogram store', $active, true, true)->assertStatus(422)->assertJsonValidationErrors('consent');
    rbbsSend($viewer, 'sheet update', $active, true, true)->assertStatus(422);

    expect(rbbsState())->toBe($before);
})->with(['Front Office', 'Admin Klinik']);

it('BS-07 the treating doctor still charts and writes the record', function () {
    $records = rbbsRecords(test()->rbbsB1, 'in_progress', signed: true);
    $doctor = rmeMakeDoctorOnline(test()->rbbsDoctor, test()->rbbsB1, test()->rbbsRoom1)->fresh();

    rbbsSend($doctor, 'odontogram update', $records, false, true)->assertRedirect()->assertSessionHasNoErrors();
    rbbsSend($doctor, 'sheet update', $records, false, true)->assertRedirect()->assertSessionHasNoErrors();

    expect($records['chart']->fresh()->summary_notes)->toBe('uji sintetis')
        ->and($records['sheet']->fresh()->subjective)->toBe('uji sintetis');
});

it('BS-08 a nurse still charts in the own branch, keeps the consent lock and the clinical-role answer', function () {
    $nurse = rbbsUser('Perawat', test()->rbbsB1);
    $signed = rbbsRecords(test()->rbbsB1, 'in_progress', signed: true);
    $unsigned = rbbsRecords(test()->rbbsB1, 'in_progress');
    $foreign = rbbsRecords(test()->rbbsB2, 'in_progress', signed: true);

    rbbsSend($nurse, 'odontogram update', $signed, false, true)->assertRedirect()->assertSessionHasNoErrors();
    rbbsSend($nurse, 'odontogram update', $unsigned, true, true)->assertStatus(422)->assertJsonValidationErrors('consent');

    // A clinical role reads documents across branches (rule 228 §5), so the reason stays; nothing is written.
    $before = rbbsState();
    rbbsSend($nurse, 'odontogram update', $foreign, true, true)->assertStatus(422)->assertJsonValidationErrors('consent');
    expect(rbbsState())->toBe($before);
});

it('BS-09 a nurse in the patient\'s current branch still writes on a book kept at another branch', function () {
    $book = rbbsRecords(test()->rbbsB2, 'completed');
    $live = ClinicVisit::factory()->create([
        'branch_id' => test()->rbbsB1->id, 'patient_id' => $book['patient']->id, 'doctor_id' => test()->rbbsDoctor->id,
        'clinic_room_id' => test()->rbbsRoom1->id, 'status' => 'in_progress', 'visit_date' => '2026-11-17',
    ])->refresh();
    rmeSignedConsentFor($live);

    rbbsSend(rbbsUser('Perawat', test()->rbbsB1), 'sheet update', $book, false, true)->assertRedirect()->assertSessionHasNoErrors();

    expect($book['sheet']->fresh()->subjective)->toBe('uji sintetis');
});

it('BS-14 a nurse keeps the answer for a branch that is not RME-enabled', function () {
    $branch = Branch::factory()->create(['code' => 'BSX3', 'is_active' => true, 'is_rme_enabled' => false]);

    rbbsSend(rbbsUser('Perawat', test()->rbbsB1), 'odontogram update', rbbsRecords($branch, 'waiting'), true, true)->assertForbidden();
});

it('BS-10 the governance roles keep their answers across branches', function (string $role) {
    $records = rbbsRecords(test()->rbbsB2, 'waiting');

    rbbsSend(userInRole($role), 'odontogram store', $records, true, true)->assertStatus(422)->assertJsonValidationErrors('consent');
})->with(['Supervisor RME', 'Super Admin']);

it('BS-11 an account without the write permission gets one 403 for any id', function (string $role, string $door) {
    $viewer = rbbsUser($role, test()->rbbsB1);

    rbbsSend($viewer, $door, rbbsRecords(test()->rbbsB2, 'in_progress'), true, true)->assertForbidden();
    rbbsSend($viewer, $door, null, true, true)->assertForbidden();
})->with(['Kasir', 'Owner'])->with(['sheet update', 'odontogram store']);

it('BS-12 without an online context the front desk gets one answer for any id', function (string $door) {
    $viewer = userInRole('Front Office');
    $missing = rbbsObservable(rbbsSend($viewer, $door, null, true, true), RBBS_MISSING_ID);

    foreach (['waiting', 'in_progress'] as $state) {
        $records = rbbsRecords(test()->rbbsB2, $state);
        expect(rbbsObservable(rbbsSend($viewer, $door, $records, true, true), rbbsRoute($door, $records, true)[3]))->toBe($missing);
    }
})->with(RBBS_DOORS);

it('BS-13 every medical-record and odontogram write route carries the branch refusal before the room gate', function () {
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($route): bool => preg_match('#^rme\.(visits\.medical-record|visits\.odontogram|odontograms)\.#', (string) $route->getName()) === 1
        && ! in_array('GET', $route->methods(), true));

    expect($routes)->toHaveCount(11);

    foreach ($routes as $route) {
        $middleware = $route->gatherMiddleware();
        $scope = array_search('clinical-document.branch', $middleware, true);

        expect($scope)->not->toBeFalse((string) $route->getName())
            ->and($scope)->toBeLessThan(array_search('visit.room', $middleware, true));
    }
});
