<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Rule 243 §2.10 — Finding S (68cq): the encounter scope answers before the room scope
|--------------------------------------------------------------------------
| ClinicVisitPolicy (view, update, transition, recordPerformedTreatments) and
| OdontogramPolicy (create, author, and the chart abilities through the chart's
| visit) asked the rule 138 room scope BEFORE the doctor encounter scope. With
| `rme.doctor_encounter_scope` ON a scoped Doctor got 403 "Pasien ini tidak
| berada di ruangan perawatan Anda saat ini." for ANOTHER doctor's ACTIVE visit
| in any branch, but 404 for a visit id that does not exist: existence plus a
| "this patient is in a queue right now" signal, across branches.
|
| Now, while the encounter scope applies, a visit the doctor may not read
| answers exactly like a missing id (status, headers, cookies, body; JSON and
| HTML). A visit the doctor MAY read still meets the room scope (403 kept), the
| permission, the branch and the write rule afterwards: nothing is granted.
| Flag OFF and the exempt roles are unchanged (the room 403 and the flag-OFF
| scope 403 still answer).
|
| Synthetic identities only. Selected by the existing `DoctorPatientScope`
| critical-gate token in both runner variants; declared in
| critical_gate_mandatory_suites. Helper prefix `dpro` is unique (the critical
| gate loads every suite into one process).
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\ClinicRoom\Models\ClinicRoom;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\Odontogram\Models\Odontogram;
use App\Modules\Patient\Models\Patient;
use App\Modules\PerformedTreatment\Support\RmePerformedTreatmentPilotScope;
use App\Modules\RME\Services\DoctorPatientScopeService;
use App\Modules\RME\Services\DoctorRoomScopeService;
use App\Support\Storage\ClinicalEvidenceStorage;
use Carbon\Carbon;
use Database\Seeders\BranchSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Cookie;

const DPRO_ROOM_MESSAGE = 'Pasien ini tidak berada di ruangan perawatan Anda saat ini.';

/** An id no record holds (inside the route-key pattern, so it reaches route-model binding). */
const DPRO_MISSING_ID = 987654322;

beforeEach(function () {
    // 10:00 WITA on 2026-11-17: one clinical day in both zones (CG-12, CG-20).
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC'));
    config()->set('app.debug', false);

    test()->seed(BranchSeeder::class);
    seedAccessControl();
    Storage::fake(ClinicalEvidenceStorage::diskName());

    dproFlag(DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG, true);
    dproFlag('rme.consent_template_v2026_2', false);

    $b1 = Branch::factory()->create(['code' => 'ROX1', 'is_active' => true, 'is_rme_enabled' => true]);
    $b2 = Branch::factory()->create(['code' => 'ROX2', 'is_active' => true, 'is_rme_enabled' => true]);
    $room1 = ClinicRoom::factory()->create(['branch_id' => $b1->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    $room1b = ClinicRoom::factory()->create(['branch_id' => $b1->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    $room2 = ClinicRoom::factory()->create(['branch_id' => $b2->id, 'status' => ClinicRoom::STATUS_ACTIVE]);

    // Doctor A: online in branch 1, room 1 (the viewer). Doctor B: online in branch 2.
    $recordA = Doctor::factory()->withAllowedBranches([$b1, $b2])->create(['name' => 'drg. Uji Ruang A']);
    $recordB = Doctor::factory()->withAllowedBranches([$b1, $b2])->create(['name' => 'drg. Uji Ruang B']);
    test()->dproDoctorA = rmeMakeDoctorOnline($recordA, $b1, $room1)->fresh();
    rmeMakeDoctorOnline($recordB, $b2, $room2);

    test()->dproB1 = $b1;
    $today = clinicalToday()->toDateString();
    $yesterday = clinicalToday()->subDay()->toDateString();

    test()->dproVisits = [
        // 1 — the assigned doctor, its own room and branch.
        'own' => dproVisit($recordA, $b1, $room1, ClinicVisit::STATUS_IN_PROGRESS, $today, 1),
        // 2 — the assigned doctor, a room it is not in.
        'own other room' => dproVisit($recordA, $b1, $room1b, ClinicVisit::STATUS_IN_PROGRESS, $today, 2),
        // 3 — another doctor's visit in the viewer's own room.
        'other same room' => dproVisit($recordB, $b1, $room1, ClinicVisit::STATUS_WAITING, $today, 3),
        // 4 — another doctor's active visit in another room of the same branch.
        'other other room' => dproVisit($recordB, $b1, $room1b, ClinicVisit::STATUS_IN_PROGRESS, $today, 4),
        // 5 — another doctor's active visit in another branch.
        'other branch active' => dproVisit($recordB, $b2, $room2, ClinicVisit::STATUS_WAITING, $today, 5),
        // 7 — the same, completed.
        'other branch completed' => dproVisit($recordB, $b2, $room2, ClinicVisit::STATUS_COMPLETED, $today, 6, ['completed_at' => '2026-11-17 01:00:00']),
        // 8 — another doctor's still-open visit of the PREVIOUS clinical day, another room.
        'other prior day' => dproVisit($recordB, $b1, $room1b, ClinicVisit::STATUS_IN_PROGRESS, $yesterday, 7),
    ];
});

afterEach(function () {
    Carbon::setTestNow();
});

function dproFlag(string $key, bool $on): void
{
    $flags = config('feature_flags.flags', []);
    $flags[$key]['default'] = $on;
    $flags[$key]['env_value'] = null;
    config()->set('feature_flags.flags', $flags);
}

/** A visit of its own synthetic, clearly marked test patient. */
function dproVisit(Doctor $doctor, Branch $branch, ClinicRoom $room, string $status, string $date, int $n, array $extra = []): ClinicVisit
{
    $patient = Patient::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'Pasien Uji Sintetis Ruang '.$n,
        'medical_record_number' => 'DPRO-RM-'.str_pad((string) $n, 6, '0', STR_PAD_LEFT),
        'ktp_number' => '730000000000'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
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

function dproV(string $name): ClinicVisit
{
    return test()->dproVisits[$name];
}

/**
 * What a client can observe of a response, minus what differs on every request
 * (Date, the per-request id, the encrypted cookie VALUES) and the ONE key this
 * request itself named, where the framework's 404 text echoes it.
 *
 * @return array<string, mixed>
 */
function dproObservable(TestResponse $response, int|string $requestedKey): array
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

function dproSend(User $viewer, string $method, string $url, bool $json, array $data = []): TestResponse
{
    test()->flushSession();

    return $json
        ? test()->actingAs($viewer)->json($method, $url, $data)
        : test()->actingAs($viewer)->call($method, $url, $data);
}

/**
 * Method, URL and an INVALID body for the write routes (validation would answer
 * 422 if it ran before the refusal).
 *
 * @return array{0: string, 1: string, 2: array<string, mixed>}
 */
function dproRoute(string $route, Model|int $record): array
{
    return match ($route) {
        'show' => ['GET', route('rme.visits.show', $record), []],
        'edit' => ['GET', route('rme.visits.edit', $record), []],
        'update' => ['PUT', route('rme.visits.update', $record), ['chief_complaint' => ['not', 'a', 'string']]],
        'transition' => ['POST', route('rme.visits.transition', $record), ['status' => 'not-a-status']],
        'odontogram show' => ['GET', route('rme.visits.odontogram.show', $record), []],
        'odontogram store' => ['PATCH', route('rme.visits.odontogram.store', $record), ['tooth_map_payload' => ['teeth' => 'not-an-array']]],
        // `{odontogram}`-bound: the record named is the chart, decided on its visit.
        'odontogram update' => ['PATCH', route('rme.odontograms.update', $record), ['tooth_map_payload' => ['teeth' => 'not-an-array']]],
        'odontogram finalize' => ['POST', route('rme.odontograms.finalize', $record), []],
    };
}

function dproChart(ClinicVisit $visit): Odontogram
{
    return Odontogram::query()->where('clinic_visit_id', $visit->id)->first()
        ?? Odontogram::factory()->create(['clinic_visit_id' => $visit->id, 'branch_id' => $visit->branch_id]);
}

/** The record a route names for $visit: the visit, or a chart of it on the `{odontogram}` routes. */
function dproRecordFor(string $route, ClinicVisit $visit): Model
{
    return str_starts_with($route, 'odontogram update') || str_starts_with($route, 'odontogram finalize')
        ? dproChart($visit)
        : $visit;
}

/** Asserts that $record answers $viewer exactly as a missing id on the same route, JSON and HTML, and is a 404. */
function dproAssertLikeMissing(User $viewer, string $route, Model $record): void
{
    foreach ([true, false] as $json) {
        [$method, $existingUrl, $data] = dproRoute($route, $record);
        [, $missingUrl] = dproRoute($route, DPRO_MISSING_ID);

        $existing = dproObservable(dproSend($viewer, $method, $existingUrl, $json, $data), $record->getRouteKey());
        $missing = dproObservable(dproSend($viewer, $method, $missingUrl, $json, $data), DPRO_MISSING_ID);

        expect($missing['status'])->toBe(404, "{$route} missing ".($json ? 'JSON' : 'HTML'))
            ->and($existing)->toBe($missing, "{$route} existing ".($json ? 'JSON' : 'HTML'));
    }
}

/** Case 14: no refused body names the fixture patient (name, RM number, NIK). */
function dproAssertNoPatientData(TestResponse $response, ClinicVisit $visit): void
{
    $patient = $visit->patient()->first();
    $body = (string) $response->getContent();

    expect($body)->not->toContain((string) $patient->name)
        ->not->toContain((string) $patient->medical_record_number)
        ->not->toContain((string) $patient->ktp_number);
}

/*
|--------------------------------------------------------------------------
| Flag ON: an unreadable visit answers exactly like a missing id
|--------------------------------------------------------------------------
*/

it('RO-01 (cases 3-6, 13) another doctor\'s visit answers a scoped Doctor exactly like a missing id, in any room and branch', function (string $visit, string $route) {
    $viewer = test()->dproDoctorA;
    $record = dproRecordFor($route, dproV($visit));
    $before = dproV($visit)->fresh()->only(['status', 'chief_complaint', 'clinic_room_id']);

    dproAssertLikeMissing($viewer, $route, $record);

    expect(dproV($visit)->fresh()->only(['status', 'chief_complaint', 'clinic_room_id']))->toBe($before);
})->with(['other same room', 'other other room', 'other branch active'])
    ->with(['show', 'edit', 'update', 'transition', 'odontogram show', 'odontogram store', 'odontogram update', 'odontogram finalize']);

it('RO-02 (cases 7, 8) active and completed, current-day and prior-day visits of another doctor all answer like a missing id', function (string $visit) {
    foreach (['show', 'update'] as $route) {
        dproAssertLikeMissing(test()->dproDoctorA, $route, dproV($visit));
    }
})->with(['other branch active', 'other branch completed', 'other other room', 'other prior day']);

it('RO-03 (cases 6, 13) the refused answers of an active and a completed visit are identical (no state signal)', function () {
    foreach ([true, false] as $json) {
        $active = dproObservable(dproSend(test()->dproDoctorA, 'GET', route('rme.visits.show', dproV('other branch active')), $json), dproV('other branch active')->getKey());
        $completed = dproObservable(dproSend(test()->dproDoctorA, 'GET', route('rme.visits.show', dproV('other branch completed')), $json), dproV('other branch completed')->getKey());
        $otherRoom = dproObservable(dproSend(test()->dproDoctorA, 'GET', route('rme.visits.show', dproV('other other room')), $json), dproV('other other room')->getKey());

        expect($active['status'])->toBe(404)
            ->and($active)->toBe($completed)
            ->and($otherRoom)->toBe($completed);

        if ($json) {
            expect(json_decode($active['body'], true))->toBe(['message' => 'Not Found']);
        }
    }
});

it('RO-04 (case 14) no refused response names the patient, flag ON and OFF', function (bool $on, string $visit) {
    dproFlag(DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG, $on);

    foreach (['show', 'edit', 'odontogram show', 'odontogram finalize'] as $route) {
        foreach ([true, false] as $json) {
            [$method, $url, $data] = dproRoute($route, dproRecordFor($route, dproV($visit)));
            $response = dproSend(test()->dproDoctorA, $method, $url, $json, $data);

            expect($response->getStatusCode())->toBeIn([403, 404]);
            dproAssertNoPatientData($response, dproV($visit));
        }
    }
})->with(['flag ON' => [true], 'flag OFF' => [false]])
    ->with(['own other room', 'other other room', 'other branch active', 'other branch completed']);

/*
|--------------------------------------------------------------------------
| Flag ON: every legitimate answer and every other check is preserved
|--------------------------------------------------------------------------
*/

it('RO-05 (case 1) the assigned doctor in its own branch and room is allowed', function () {
    $viewer = test()->dproDoctorA;
    $own = dproV('own');

    dproSend($viewer, 'GET', route('rme.visits.show', $own), false)->assertOk();
    dproSend($viewer, 'GET', route('rme.visits.odontogram.show', $own), false)->assertOk();
    // A write on its own in-service encounter reaches validation (422), not a refusal.
    dproSend($viewer, 'PUT', route('rme.visits.update', $own), true, ['chief_complaint' => ['x']])->assertStatus(422);

    expect(Gate::forUser($viewer)->inspect('view', $own)->allowed())->toBeTrue()
        ->and(Gate::forUser($viewer)->inspect('update', $own)->allowed())->toBeTrue()
        ->and(Gate::forUser($viewer)->inspect('transition', $own)->allowed())->toBeTrue()
        ->and(Gate::forUser($viewer)->inspect('create', [Odontogram::class, $own])->allowed())->toBeTrue()
        ->and(Gate::forUser($viewer)->inspect('author', [Odontogram::class, $own])->allowed())->toBeTrue();
});

it('RO-06 (cases 2, 15) a scope pass never bypasses the room scope: the doctor\'s own visit in another room keeps the 403', function (string $route) {
    $visit = dproV('own other room');
    $before = $visit->fresh()->getAttributes();
    [$method, $url, $data] = dproRoute($route, dproRecordFor($route, $visit));

    $response = dproSend(test()->dproDoctorA, $method, $url, true, $data);

    $response->assertForbidden()->assertJson(['message' => DPRO_ROOM_MESSAGE]);
    dproAssertNoPatientData($response, $visit);
    expect($visit->fresh()->getAttributes())->toBe($before);
})->with(['show', 'edit', 'odontogram show', 'odontogram finalize']);

it('RO-07 (case 15) a scope pass never bypasses a valid write: the room 403 answers a VALID body too, nothing changes', function () {
    $visit = dproV('own other room');
    $before = $visit->fresh()->getAttributes();

    dproSend(test()->dproDoctorA, 'PUT', route('rme.visits.update', $visit), true, ['chief_complaint' => 'diubah dari ruang lain'])
        ->assertForbidden()->assertJson(['message' => DPRO_ROOM_MESSAGE]);

    expect($visit->fresh()->getAttributes())->toBe($before);
});

it('RO-08 (case 15) a scope pass never bypasses the permission: without manage_clinic_visits the own visit is refused', function () {
    $viewer = test()->dproDoctorA;
    $own = dproV('own');

    Role::findByName('Doctor')->revokePermissionTo('manage_clinic_visits');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $viewer = $viewer->fresh();

    $decision = Gate::forUser($viewer)->inspect('update', $own);
    expect($decision->denied())->toBeTrue()->and($decision->status())->not->toBe(404);
    expect(Gate::forUser($viewer)->inspect('transition', $own)->denied())->toBeTrue()
        ->and(Gate::forUser($viewer)->inspect('author', [Odontogram::class, $own])->denied())->toBeTrue();

    dproSend($viewer, 'PUT', route('rme.visits.update', $own), true, ['chief_complaint' => 'x'])->assertForbidden();
});

it('RO-09 (case 9) the odontogram abilities answer an unreadable visit with the scope 404 at the policy, a readable other-room visit with the room 403', function () {
    $viewer = test()->dproDoctorA;

    foreach (['other other room', 'other branch active', 'other prior day'] as $name) {
        $visit = dproV($name);
        $chart = dproChart($visit);

        foreach ([
            'create' => [Odontogram::class, $visit],
            'author' => [Odontogram::class, $visit],
            'view' => $chart,
            'update' => $chart,
            'finalize' => $chart,
        ] as $ability => $arguments) {
            $decision = Gate::forUser($viewer)->inspect($ability, $arguments);
            expect($decision->denied())->toBeTrue("{$name} {$ability}")
                ->and($decision->status())->toBe(404, "{$name} {$ability}")
                ->and($decision->message())->toBeNull();
        }
    }

    $own = dproV('own other room');
    $decision = Gate::forUser($viewer)->inspect('create', [Odontogram::class, $own]);
    expect($decision->denied())->toBeTrue()->and($decision->status())->toBeNull() // a plain deny: rendered 403
        ->and($decision->message())->toBe(DPRO_ROOM_MESSAGE);
});

it('RO-10 the performed-treatment ability answers an unreadable visit with the scope 404, before the room and the pilot', function () {
    config()->set(RmePerformedTreatmentPilotScope::CONFIG_KEY, [(string) test()->dproB1->code]);
    $viewer = test()->dproDoctorA;

    foreach (['other other room', 'other branch active', 'other prior day'] as $name) {
        $decision = Gate::forUser($viewer)->inspect('recordPerformedTreatments', dproV($name));
        expect($decision->denied())->toBeTrue()->and($decision->status())->toBe(404, $name);
    }

    $own = Gate::forUser($viewer)->inspect('recordPerformedTreatments', dproV('own other room'));
    expect($own->denied())->toBeTrue()->and($own->status())->toBeNull()->and($own->message())->toBe(DPRO_ROOM_MESSAGE);
    expect(Gate::forUser($viewer)->inspect('recordPerformedTreatments', dproV('own'))->allowed())->toBeTrue();
});

it('RO-11 (case 10) the exempt roles read every visit as before, flag ON', function (string $role) {
    $viewer = userInRole($role);

    foreach (['other other room', 'other branch active', 'other branch completed'] as $name) {
        dproSend($viewer, 'GET', route('rme.visits.show', dproV($name)), false)->assertOk();
    }
})->with(['Owner', 'Super Admin', 'Supervisor RME']);

it('RO-12 (case 11) the doctor print refusal is preserved, flag ON and OFF', function (bool $on) {
    dproFlag(DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG, $on);

    foreach (['own', 'own other room'] as $name) {
        dproSend(test()->dproDoctorA, 'GET', route('rme.visits.print', dproV($name)), true)
            ->assertForbidden()
            ->assertJson(['message' => DoctorRoomScopeService::CLINICAL_PRINT_DENIED_MESSAGE]);
    }
})->with(['flag ON' => [true], 'flag OFF' => [false]]);

/*
|--------------------------------------------------------------------------
| Flag OFF: unchanged (case 12)
|--------------------------------------------------------------------------
*/

it('RO-13 (case 12) with the flag OFF an unreadable visit gets the doctor-scope 403 whatever its state; the own visit keeps the room 403', function () {
    dproFlag(DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG, false);
    $viewer = test()->dproDoctorA;

    // Another doctor's ACTIVE visit in another room or branch: the doctor-scope 403 (§2.10 (h)).
    foreach (['other other room', 'other branch active', 'other prior day'] as $name) {
        dproSend($viewer, 'GET', route('rme.visits.show', dproV($name)), true)
            ->assertForbidden()->assertJson(['message' => DoctorPatientScopeService::OUT_OF_SCOPE_MESSAGE]);
        dproSend($viewer, 'PUT', route('rme.visits.update', dproV($name)), true, ['chief_complaint' => 'x'])
            ->assertForbidden()->assertJson(['message' => DoctorPatientScopeService::OUT_OF_SCOPE_MESSAGE]);
        expect(Gate::forUser($viewer)->inspect('create', [Odontogram::class, dproV($name)])->message())->toBe(DoctorPatientScopeService::OUT_OF_SCOPE_MESSAGE);
    }

    // A visit the room admits but the flag-OFF doctor scope refuses: its 403.
    foreach (['other same room', 'other branch completed'] as $name) {
        dproSend($viewer, 'GET', route('rme.visits.show', dproV($name)), true)
            ->assertForbidden()->assertJson(['message' => DoctorPatientScopeService::OUT_OF_SCOPE_MESSAGE]);
    }

    // The own visit in another room keeps the room 403; the own visit in its room is allowed.
    dproSend($viewer, 'GET', route('rme.visits.show', dproV('own other room')), true)
        ->assertForbidden()->assertJson(['message' => DPRO_ROOM_MESSAGE]);
    dproSend($viewer, 'GET', route('rme.visits.show', dproV('own')), false)->assertOk();

    // A missing id keeps the framework's 404 body.
    dproSend($viewer, 'GET', route('rme.visits.show', DPRO_MISSING_ID), true)
        ->assertNotFound()
        ->assertJson(['message' => 'No query results for model ['.ClinicVisit::class.'] '.DPRO_MISSING_ID]);
});

it('RO-14 (case 12) the policy decisions with the flag OFF ask the doctor scope before the room', function () {
    dproFlag(DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG, false);
    $viewer = test()->dproDoctorA;

    foreach (['view', 'update', 'transition', 'recordPerformedTreatments'] as $ability) {
        config()->set(RmePerformedTreatmentPilotScope::CONFIG_KEY, [(string) test()->dproB1->code]);
        $decision = Gate::forUser($viewer)->inspect($ability, dproV('other other room'));
        expect($decision->denied())->toBeTrue($ability)
            ->and($decision->status())->toBeNull($ability) // a plain deny: rendered 403
            ->and($decision->message())->toBe(DoctorPatientScopeService::OUT_OF_SCOPE_MESSAGE, $ability);
    }

    // A readable visit still meets the room rule.
    expect(app(DoctorPatientScopeService::class)->encounterScopeRefusalBeforeRoom($viewer, dproV('own other room')))->toBeNull()
        ->and(Gate::forUser($viewer)->inspect('view', dproV('own other room'))->message())->toBe(DPRO_ROOM_MESSAGE);
});

/*
|--------------------------------------------------------------------------
| N-1 (68cz): the room-rejection audit names only a real room rejection
|--------------------------------------------------------------------------
| `rme.visits.show` audits a genuine out-of-room attempt from the controller
| (rule 138 §7). With the flag ON the encounter scope answers an unreadable
| visit with its 404 before the room scope is asked, so no
| DOCTOR_ROOM_ACCESS_REJECTED row may be written for it (misclassified, and an
| INSERT a missing id never makes). Rule 243 audits no encounter-scope read
| refusal: no other row is written in its place. A readable visit in another
| room is still a room rejection and is still audited; flag OFF unchanged.
*/

/** @return Collection<int, object> */
function dproRoomAuditRows(?ClinicVisit $visit = null): Collection
{
    return DB::table('sys_audit_logs')
        ->where('action', DoctorRoomScopeService::AUDIT_ROOM_ACCESS_REJECTED)
        ->when($visit !== null, fn ($query) => $query->where('entity_type', 'trx_clinic_visits')->where('entity_id', $visit->id))
        ->get();
}

it('RO-15 (N-1) flag ON: a visit the encounter scope refuses writes no room-rejection audit row and no audit row at all, like a missing id', function (string $name) {
    $viewer = test()->dproDoctorA;
    $visit = dproV($name);

    // The precondition of the finding: the room scope WOULD refuse this visit.
    expect(app(DoctorRoomScopeService::class)->deniesActiveVisitOutsideRoom($viewer, $visit))->toBeTrue();

    $auditsBefore = DB::table('sys_audit_logs')->count();

    foreach ([true, false] as $json) {
        dproSend($viewer, 'GET', route('rme.visits.show', $visit), $json)->assertNotFound();
        dproSend($viewer, 'GET', route('rme.visits.show', DPRO_MISSING_ID), $json)->assertNotFound();
    }

    expect(dproRoomAuditRows())->toHaveCount(0)
        ->and(DB::table('sys_audit_logs')->count())->toBe($auditsBefore);

    dproAssertLikeMissing($viewer, 'show', $visit);
})->with(['other other room', 'other branch active', 'other prior day']);

it('RO-16 (N-1) flag ON: a scope-refused show runs no INSERT, exactly as a missing id', function () {
    $viewer = test()->dproDoctorA;
    $visit = dproV('other other room');

    $statements = function (string $url) use ($viewer): array {
        test()->flushSession();
        DB::flushQueryLog();
        DB::enableQueryLog();
        test()->actingAs($viewer)->getJson($url)->assertNotFound();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        return array_values(array_filter(
            array_map(static fn (array $q): string => strtolower(ltrim($q['query'])), $log),
            static fn (string $sql): bool => str_starts_with($sql, 'insert') && str_contains($sql, 'sys_audit_logs'),
        ));
    };

    expect($statements(route('rme.visits.show', $visit)))->toBe([])
        ->and($statements(route('rme.visits.show', DPRO_MISSING_ID)))->toBe([]);
});

it('RO-17 (N-1) flag ON: a genuine room rejection (the doctor\'s own readable visit, another room) is still audited once with its classification', function () {
    $viewer = test()->dproDoctorA;
    $visit = dproV('own other room');

    dproSend($viewer, 'GET', route('rme.visits.show', $visit), true)
        ->assertForbidden()->assertJson(['message' => DPRO_ROOM_MESSAGE]);

    $rows = dproRoomAuditRows($visit);
    expect($rows)->toHaveCount(1)
        ->and((int) $rows->first()->performed_by)->toBe((int) $viewer->id);
});

it('RO-18 (N-1) flag OFF: the room-rejection audit is unchanged (another doctor\'s active visit in another room, and the own visit in another room)', function () {
    dproFlag(DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG, false);
    $viewer = test()->dproDoctorA;

    foreach (['other other room', 'other branch active', 'other prior day', 'own other room'] as $name) {
        dproSend($viewer, 'GET', route('rme.visits.show', dproV($name)), true)
            ->assertForbidden()->assertJson(['message' => $name === 'own other room' ? DPRO_ROOM_MESSAGE : DoctorPatientScopeService::OUT_OF_SCOPE_MESSAGE]);
        expect(dproRoomAuditRows(dproV($name)))->toHaveCount(1, $name);
    }

    // A visit the room admits (another doctor's waiting visit in the viewer's room) is not a room rejection.
    dproSend($viewer, 'GET', route('rme.visits.show', dproV('other same room')), true)->assertForbidden();
    expect(dproRoomAuditRows(dproV('other same room')))->toHaveCount(0)
        ->and(dproRoomAuditRows())->toHaveCount(4);
});

it('RO-19 (N-1) the exempt roles are never room-scoped: no room-rejection row, flag ON', function (string $role) {
    dproSend(userInRole($role), 'GET', route('rme.visits.show', dproV('other other room')), false)->assertOk();

    expect(dproRoomAuditRows())->toHaveCount(0);
})->with(['Owner', 'Supervisor RME']);
