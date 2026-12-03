<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Rule 243 §2.10 (g) — PL-1: the encounter scope answers before the prescription lock
|--------------------------------------------------------------------------
| RmePrescriptionPolicy::create() and ::update() refused a completed or cancelled
| visit (rule 228 §8, 403 "Kunjungan sudah selesai atau dibatalkan…") BEFORE the
| doctor encounter scope. With `rme.doctor_encounter_scope` ON a scoped Doctor got
| that 403 for ANOTHER doctor's closed visit, in any branch, but 404 for a missing
| id: the visit exists, and it has ended.
|
| Now a visit the doctor may not read answers exactly like a missing id (status,
| headers, cookies, body; JSON and HTML). A readable closed visit keeps the lock's
| 403. Flag OFF and the exempt roles are unchanged.
|
| Synthetic identities only. Selected by the existing `DoctorPatientScope`
| critical-gate token in both runner variants; declared in
| critical_gate_mandatory_suites. Helper prefix `dppl` is unique.
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\ClinicRoom\Models\ClinicRoom;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\Patient\Models\Patient;
use App\Modules\Prescription\Models\RmePrescription;
use App\Modules\Prescription\Services\PrescriptionAuthoringAuthority;
use App\Modules\RME\Services\DoctorPatientScopeService;
use App\Support\Storage\ClinicalEvidenceStorage;
use Carbon\Carbon;
use Database\Seeders\BranchSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;

const DPPL_ROOM_MESSAGE = 'Pasien ini tidak berada di ruangan perawatan Anda saat ini.';

/** An id no record holds (inside the route-key pattern, so it reaches route-model binding). */
const DPPL_MISSING_ID = 987654323;

/** Every visit doctor A may not read. */
const DPPL_UNREADABLE = [
    'other open', 'other open other room', 'other open other branch', 'other cashier pending',
    'other completed', 'other cancelled', 'other completed other branch', 'other completed prior day',
    'other completed non-RME branch',
];

beforeEach(function () {
    // 10:00 WITA on 2026-11-17: one clinical day in both zones (CG-12, CG-20).
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC'));
    config()->set('app.debug', false);

    test()->seed(BranchSeeder::class);
    seedAccessControl();
    Storage::fake(ClinicalEvidenceStorage::diskName());
    dpplFlag(true);

    $b1 = Branch::factory()->create(['code' => 'PLX1', 'is_active' => true, 'is_rme_enabled' => true]);
    $b2 = Branch::factory()->create(['code' => 'PLX2', 'is_active' => true, 'is_rme_enabled' => true]);
    $b3 = Branch::factory()->create(['code' => 'PLX3', 'is_active' => true, 'is_rme_enabled' => false]);
    $room1 = ClinicRoom::factory()->create(['branch_id' => $b1->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    $room1b = ClinicRoom::factory()->create(['branch_id' => $b1->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    $room2 = ClinicRoom::factory()->create(['branch_id' => $b2->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    $room3 = ClinicRoom::factory()->create(['branch_id' => $b3->id, 'status' => ClinicRoom::STATUS_ACTIVE]);

    // Doctor A: online in branch 1, room 1 (the viewer). Doctor B: branch 2.
    $a = Doctor::factory()->withAllowedBranches([$b1, $b2])->create(['name' => 'drg. Uji Resep A']);
    $b = Doctor::factory()->withAllowedBranches([$b1, $b2])->create(['name' => 'drg. Uji Resep B']);
    test()->dpplDoctorA = rmeMakeDoctorOnline($a, $b1, $room1)->fresh();
    rmeMakeDoctorOnline($b, $b2, $room2);

    $today = clinicalToday()->toDateString();
    $yesterday = clinicalToday()->subDay()->toDateString();
    $done = ['completed_at' => '2026-11-17 01:00:00'];
    $doneBefore = ['completed_at' => '2026-11-16 01:00:00'];

    test()->dpplVisits = [
        'own open' => dpplVisit($a, $b1, $room1, ClinicVisit::STATUS_IN_PROGRESS, $today, 1),
        'own open other room' => dpplVisit($a, $b1, $room1b, ClinicVisit::STATUS_IN_PROGRESS, $today, 2),
        'own completed' => dpplVisit($a, $b1, $room1, ClinicVisit::STATUS_COMPLETED, $today, 3, $done),
        'own completed prior day' => dpplVisit($a, $b1, $room1, ClinicVisit::STATUS_COMPLETED, $yesterday, 4, $doneBefore),
        'other open' => dpplVisit($b, $b1, $room1, ClinicVisit::STATUS_IN_PROGRESS, $today, 5),
        'other open other room' => dpplVisit($b, $b1, $room1b, ClinicVisit::STATUS_IN_PROGRESS, $today, 6),
        'other open other branch' => dpplVisit($b, $b2, $room2, ClinicVisit::STATUS_IN_PROGRESS, $today, 7),
        'other cashier pending' => dpplVisit($b, $b1, $room1, ClinicVisit::STATUS_CASHIER_PENDING, $today, 8),
        'other completed' => dpplVisit($b, $b1, $room1, ClinicVisit::STATUS_COMPLETED, $today, 9, $done),
        'other cancelled' => dpplVisit($b, $b1, $room1, ClinicVisit::STATUS_CANCELLED, $today, 10),
        'other completed other branch' => dpplVisit($b, $b2, $room2, ClinicVisit::STATUS_COMPLETED, $today, 11, $done),
        'other completed prior day' => dpplVisit($b, $b1, $room1, ClinicVisit::STATUS_COMPLETED, $yesterday, 12, $doneBefore),
        'other completed non-RME branch' => dpplVisit($b, $b3, $room3, ClinicVisit::STATUS_COMPLETED, $today, 13, $done),
    ];
});

afterEach(function () {
    Carbon::setTestNow();
});

function dpplFlag(bool $on): void
{
    $flags = config('feature_flags.flags', []);
    $flags[DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG]['default'] = $on;
    $flags[DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG]['env_value'] = null;
    config()->set('feature_flags.flags', $flags);
}

/** A visit of its own synthetic, clearly marked test patient. */
function dpplVisit(Doctor $doctor, Branch $branch, ClinicRoom $room, string $status, string $date, int $n, array $extra = []): ClinicVisit
{
    $patient = Patient::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'Pasien Uji Sintetis Resep '.$n,
        'medical_record_number' => 'DPPL-RM-'.str_pad((string) $n, 6, '0', STR_PAD_LEFT),
        'ktp_number' => '730000000001'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
    ]);

    return ClinicVisit::factory()->create(array_merge([
        'branch_id' => $branch->id,
        'patient_id' => $patient->id,
        'doctor_id' => $doctor->id,
        'clinic_room_id' => $room->id,
        'status' => $status,
        'visit_date' => $date,
    ], $extra))->refresh();
}

function dpplV(string $name): ClinicVisit
{
    return test()->dpplVisits[$name];
}

/** The visit's one prescription, unsigned unless told otherwise. */
function dpplPrescription(ClinicVisit $visit): RmePrescription
{
    return RmePrescription::query()->where('clinic_visit_id', $visit->id)->first()
        ?? RmePrescription::factory()->withStoredCanvases()->unsigned()->create([
            'clinic_visit_id' => $visit->id,
            'branch_id' => $visit->branch_id,
            'patient_id' => $visit->patient_id,
            'doctor_id' => $visit->doctor_id,
        ])->refresh();
}

/** @return array<string, mixed> */
function dpplPayload(bool $valid): array
{
    return $valid
        ? [
            'prescription_date' => '2026-11-17',
            'patient_age_snapshot' => '30',
            'prescription_canvas_data' => validPodSignatureData(),
            'doctor_signature_canvas_data' => validPodSignatureData(),
        ]
        : ['prescription_date' => 'not-a-date'];
}

/** What a client can observe, minus what differs on every request and the ONE key this request named. */
function dpplObservable(TestResponse $response, int|string $requestedKey): array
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

/** @param  string  $door  store | update */
function dpplSend(User $viewer, string $door, ClinicVisit|int $visit, bool $json, bool $valid): TestResponse
{
    test()->flushSession();

    [$method, $url] = $door === 'store'
        ? ['POST', route('rme.visits.prescription.store', $visit)]
        : ['PATCH', route('rme.prescriptions.update', $visit instanceof ClinicVisit ? dpplPrescription($visit) : $visit)];

    return $json
        ? test()->actingAs($viewer)->json($method, $url, dpplPayload($valid))
        : test()->actingAs($viewer)->call($method, $url, dpplPayload($valid));
}

/** Every prescription row, the stored canvases and the audit count: what a refused write must leave alone. */
function dpplState(): array
{
    return [
        'rows' => DB::table('trx_rme_prescriptions')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        'files' => collect(Storage::disk(ClinicalEvidenceStorage::diskName())->allFiles())->sort()->values()->all(),
        'audits' => DB::table('sys_audit_logs')->where('action', 'like', 'RME_PRESCRIPTION%')->count(),
    ];
}

function dpplAssertLikeMissing(User $viewer, string $door, ClinicVisit $visit): void
{
    if ($door === 'update') {
        dpplPrescription($visit);
    }

    $before = dpplState();

    foreach ([true, false] as $json) {
        foreach ([true, false] as $valid) {
            $key = $door === 'update' ? dpplPrescription($visit)->getKey() : $visit->getKey();
            $existing = dpplObservable(dpplSend($viewer, $door, $visit, $json, $valid), $key);
            $missing = dpplObservable(dpplSend($viewer, $door, DPPL_MISSING_ID, $json, $valid), DPPL_MISSING_ID);
            $label = $door.($json ? ' JSON' : ' HTML').($valid ? ' valid' : ' invalid');

            expect($missing['status'])->toBe(404, $label)
                ->and($existing)->toBe($missing, $label);

            $patient = $visit->patient()->first();
            expect($existing['body'])->not->toContain((string) $patient->name)
                ->not->toContain((string) $patient->medical_record_number)
                ->not->toContain((string) $patient->ktp_number);
        }
    }

    expect(dpplState())->toBe($before);
}

/*
|--------------------------------------------------------------------------
| Flag ON: an unreadable visit answers exactly like a missing id
|--------------------------------------------------------------------------
*/

it('PL-01 another doctor\'s visit answers a scoped Doctor exactly like a missing id, whatever its state, room or branch; nothing is written', function (string $name, string $door) {
    dpplAssertLikeMissing(test()->dpplDoctorA, $door, dpplV($name));
})->with(DPPL_UNREADABLE)->with(['store', 'update']);

it('PL-02 the policy answers an unreadable visit with the neutral 404, whatever its state', function (string $name) {
    $viewer = Gate::forUser(test()->dpplDoctorA);

    foreach ([
        'create' => [RmePrescription::class, dpplV($name)],
        'update' => dpplPrescription(dpplV($name)),
    ] as $ability => $arguments) {
        $decision = $viewer->inspect($ability, $arguments);

        expect($decision->denied())->toBeTrue($ability)
            ->and($decision->status())->toBe(404, $ability)
            ->and($decision->message())->toBeNull($ability);
    }
})->with(DPPL_UNREADABLE);

it('PL-03 a prescription whose visit was deleted answers like a missing prescription', function (string $owner) {
    $visit = dpplV($owner);
    $prescription = dpplPrescription($visit);
    $visit->delete();
    $viewer = test()->dpplDoctorA;

    foreach ([true, false] as $json) {
        $send = function (int $id) use ($viewer, $json): array {
            test()->flushSession();
            $url = route('rme.prescriptions.update', $id);

            return dpplObservable($json
                ? test()->actingAs($viewer)->patchJson($url, dpplPayload(true))
                : test()->actingAs($viewer)->call('PATCH', $url, dpplPayload(true)), $id);
        };

        expect($send($prescription->id))->toBe($send(DPPL_MISSING_ID));
    }
})->with(['other completed', 'other open']);

/*
|--------------------------------------------------------------------------
| Flag ON: every legitimate answer and every other check is preserved
|--------------------------------------------------------------------------
*/

it('PL-04 the assigned doctor still writes and changes the prescription of the own open visit; one per visit', function () {
    $viewer = test()->dpplDoctorA;
    $own = dpplV('own open');

    dpplSend($viewer, 'store', $own, true, false)->assertStatus(422);
    dpplSend($viewer, 'store', $own, false, true)->assertRedirect(route('rme.visits.prescription.show', $own));
    expect(RmePrescription::query()->where('clinic_visit_id', $own->id)->count())->toBe(1);

    // One prescription per visit, as before.
    dpplSend($viewer, 'store', $own, true, true)->assertStatus(422)->assertJsonValidationErrors('clinic_visit_id');
    expect(RmePrescription::query()->where('clinic_visit_id', $own->id)->count())->toBe(1);

    dpplSend($viewer, 'update', $own, false, true)->assertRedirect(route('rme.visits.prescription.show', $own));
});

it('PL-05 a readable closed visit keeps the prescription lock and its reason', function (string $name, string $door) {
    $viewer = test()->dpplDoctorA;

    if ($door === 'update') {
        dpplPrescription(dpplV($name));
    }

    $before = dpplState();

    dpplSend($viewer, $door, dpplV($name), true, true)
        ->assertForbidden()->assertJson(['message' => PrescriptionAuthoringAuthority::LOCKED_MESSAGE]);

    expect(dpplState())->toBe($before);
})->with(['own completed', 'own completed prior day'])->with(['store', 'update']);

it('PL-06 a closed visit of another doctor that the doctor may READ in service keeps the lock 403', function (string $door) {
    // The same patient is in service with doctor A: read mode `history`, so the
    // earlier closed visit is readable and its existence is no secret.
    $own = dpplV('own open');
    $history = dpplV('other completed prior day');
    $history->update(['patient_id' => $own->patient_id]);
    $history = $history->fresh();

    dpplSend(test()->dpplDoctorA, $door, $history, true, true)
        ->assertForbidden()->assertJson(['message' => PrescriptionAuthoringAuthority::LOCKED_MESSAGE]);
})->with(['store', 'update']);

it('PL-07 a scope pass never bypasses the room: the own visit in another room keeps the room 403', function (string $door) {
    dpplSend(test()->dpplDoctorA, $door, dpplV('own open other room'), true, true)
        ->assertForbidden()->assertJson(['message' => DPPL_ROOM_MESSAGE]);
})->with(['store', 'update']);

it('PL-08 an unlinked Doctor account is refused before the lock, so no answer tells the visit\'s state', function (string $door) {
    $viewer = test()->dpplDoctorA;
    Doctor::query()->where('user_id', $viewer->id)->update(['user_id' => null]);
    $viewer = $viewer->fresh();

    $answers = [];
    foreach (['other open', 'other completed'] as $name) {
        $response = dpplSend($viewer, $door, dpplV($name), true, true);
        expect($response->getStatusCode())->toBeIn([403, 404, 409]);
        $answers[] = dpplObservable($response, $door === 'update' ? dpplPrescription(dpplV($name))->id : dpplV($name)->id);
    }

    expect($answers[0])->toBe($answers[1]);
})->with(['store', 'update']);

it('PL-09 a Doctor with no online context gets one answer for any id', function (string $door) {
    $doctor = Doctor::factory()->withAllowedBranches([test()->dpplVisits['own open']->branch])->create(['name' => 'drg. Uji Resep C']);
    $viewer = userInRole('Doctor');
    $doctor->update(['user_id' => $viewer->id]);

    $missing = dpplObservable(dpplSend($viewer, $door, DPPL_MISSING_ID, true, true), DPPL_MISSING_ID);
    foreach (['other open', 'other completed', 'other completed other branch'] as $name) {
        $key = $door === 'update' ? dpplPrescription(dpplV($name))->id : dpplV($name)->id;
        expect(dpplObservable(dpplSend($viewer, $door, dpplV($name), true, true), $key))->toBe($missing, $name);
    }
})->with(['store', 'update']);

it('PL-10 a Doctor who also holds an oversight role is scoped the same way', function (string $door) {
    $viewer = test()->dpplDoctorA;
    $viewer->assignRole('Data Analyst');
    $viewer = $viewer->fresh();

    foreach (['other completed', 'other completed other branch'] as $name) {
        dpplAssertLikeMissing($viewer, $door, dpplV($name));
    }
})->with(['store', 'update']);

it('PL-11 the exempt roles keep their answer on a closed visit, flag ON and OFF', function (string $role, bool $on) {
    dpplFlag($on);
    $viewer = userInRole($role);
    $visit = dpplV('other completed');
    $prescription = dpplPrescription($visit);

    $create = Gate::forUser($viewer)->inspect('create', [RmePrescription::class, $visit]);
    $update = Gate::forUser($viewer)->inspect('update', $prescription);

    if ($role === 'Super Admin') {
        // Gate::before skips the policy; the service still refuses the write (rule 228 §8).
        dpplSend($viewer, 'update', $visit, true, true)->assertStatus(422)->assertJsonValidationErrors('clinic_visit_id');

        return;
    }

    foreach ([$create, $update] as $decision) {
        expect($decision->denied())->toBeTrue()->and($decision->status())->not->toBe(404);
    }

    if ($role === 'Supervisor RME') {
        expect($create->message())->toBe(PrescriptionAuthoringAuthority::LOCKED_MESSAGE)
            ->and($update->message())->toBe(PrescriptionAuthoringAuthority::LOCKED_MESSAGE);
    }
})->with(['Owner', 'Super Admin', 'Supervisor RME'])->with(['flag ON' => [true], 'flag OFF' => [false]]);

it('PL-12 prescription printing is unchanged: a Doctor prints the own prescription, never an unreadable one', function () {
    $viewer = test()->dpplDoctorA;

    test()->actingAs($viewer)->get(route('rme.prescriptions.print', dpplPrescription(dpplV('own completed'))))->assertOk();
    test()->actingAs($viewer)->get(route('rme.prescriptions.print', dpplPrescription(dpplV('other completed'))))->assertNotFound();
});

/*
|--------------------------------------------------------------------------
| Flag OFF: unchanged
|--------------------------------------------------------------------------
*/

it('PL-13 with the flag OFF the own closed visit keeps the lock; an unreadable one gets the doctor-scope 403 (§2.10 (h))', function (string $name, string $door) {
    dpplFlag(false);

    dpplSend(test()->dpplDoctorA, $door, dpplV($name), true, true)->assertForbidden()->assertJson([
        'message' => $name === 'own completed' ? PrescriptionAuthoringAuthority::LOCKED_MESSAGE : DoctorPatientScopeService::OUT_OF_SCOPE_MESSAGE,
    ]);
})->with(['own completed', 'other completed', 'other completed other branch'])->with(['store', 'update']);

it('PL-14 with the flag OFF an open visit of another doctor keeps its 403', function (string $door) {
    dpplFlag(false);

    dpplSend(test()->dpplDoctorA, $door, dpplV('other open'), true, true)
        ->assertForbidden()->assertJson(['message' => DoctorPatientScopeService::OUT_OF_SCOPE_MESSAGE]);
})->with(['store', 'update']);
