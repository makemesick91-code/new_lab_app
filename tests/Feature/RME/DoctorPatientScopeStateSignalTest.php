<?php

declare(strict_types=1);

/*
| Rule 243 §2.10 (h), S-OFF — with `rme.doctor_encounter_scope` OFF a visit a
| Doctor may not read gets ONE answer, whatever its state, on the
| routes swept below; the rule 138 §7 room-rejection audit row is kept.
|
| Synthetic identities only. Selected by the `DoctorPatientScope` critical-gate
| token; declared in critical_gate_mandatory_suites. Helper prefix `dpss`.
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\ClinicRoom\Models\ClinicRoom;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Consent\Models\RmeVisitConsent;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\MedicalRecord\Models\MedicalRecord;
use App\Modules\MedicalRecord\Models\MedicalRecordHandwriting;
use App\Modules\MedicalRecord\Models\MedicalRecordHandwritingPage;
use App\Modules\Odontogram\Models\Odontogram;
use App\Modules\Patient\Models\Patient;
use App\Modules\Prescription\Models\RmePrescription;
use App\Modules\RME\Services\DoctorPatientScopeService;
use App\Modules\RME\Services\DoctorRoomScopeService;
use App\Support\Storage\ClinicalEvidenceStorage;
use Carbon\Carbon;
use Database\Seeders\BranchSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

const DPSS_STATES = [
    ClinicVisit::STATUS_REGISTERED, ClinicVisit::STATUS_WAITING, ClinicVisit::STATUS_IN_PROGRESS, ClinicVisit::STATUS_CASHIER_PENDING,
    ClinicVisit::STATUS_COMPLETED, ClinicVisit::STATUS_CANCELLED,
];

const DPSS_REQUEST_TABLES = ['sys_audit_logs', 'sessions'];

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC'));
    config()->set('app.debug', false);
    test()->seed(BranchSeeder::class);
    seedAccessControl();
    Storage::fake(ClinicalEvidenceStorage::diskName());

    $flags = config('feature_flags.flags', []);
    $flags[DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG]['default'] = false;
    $flags[DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG]['env_value'] = null;
    // As in production.
    $flags['rme.doctor_performed_treatments']['env_value'] = true;
    config()->set('feature_flags.flags', $flags);

    $b1 = Branch::factory()->create(['code' => 'PSS1', 'is_active' => true, 'is_rme_enabled' => true]);
    $b2 = Branch::factory()->create(['code' => 'PSS2', 'is_active' => true, 'is_rme_enabled' => true]);
    $room1 = ClinicRoom::factory()->create(['branch_id' => $b1->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    test()->dpssPlaces = [
        'same room' => [$b1, $room1],
        'other room' => [$b1, ClinicRoom::factory()->create(['branch_id' => $b1->id, 'status' => ClinicRoom::STATUS_ACTIVE])],
        'no room' => [$b1, null],
        'other branch' => [$b2, ClinicRoom::factory()->create(['branch_id' => $b2->id, 'status' => ClinicRoom::STATUS_ACTIVE])],
    ];
    test()->dpssViewer = rmeMakeDoctorOnline(
        Doctor::factory()->withAllowedBranches([$b1, $b2])->create(['name' => 'drg. Uji Status A']), $b1, $room1,
    )->fresh();
    test()->dpssOther = Doctor::factory()->withAllowedBranches([$b1, $b2])->create(['name' => 'drg. Uji Status B']);
});

afterEach(fn () => Carbon::setTestNow());

/** Another doctor's visit in $state, of its own synthetic patient, with the records the routes bind. */
function dpssVisit(string $place, string $state, int $n, bool $withBook = true): array
{
    [$branch, $room] = test()->dpssPlaces[$place];
    $patient = Patient::factory()->create([
        'branch_id' => $branch->id, 'name' => 'Pasien Uji Sintetis Status '.$n,
        'medical_record_number' => 'DPSS-RM-00000'.$n, 'ktp_number' => '739900000000000'.$n,
    ]);
    $visit = ClinicVisit::factory()->create([
        'branch_id' => $branch->id, 'patient_id' => $patient->id, 'doctor_id' => test()->dpssOther->id,
        'clinic_room_id' => $room?->id, 'status' => $state, 'visit_date' => '2026-11-17',
        'completed_at' => $state === ClinicVisit::STATUS_COMPLETED ? '2026-11-17 01:00:00' : null,
    ]);
    $base = ['clinic_visit_id' => $visit->id, 'branch_id' => $branch->id];

    // Without a book, the record in the URL is another patient's.
    $record = $withBook ? MedicalRecord::factory()->create($base + ['patient_id' => $patient->id]) : MedicalRecord::factory()->create();

    return [
        'clinicVisit' => $visit->id,
        'medicalRecord' => $record->id,
        'handwriting' => MedicalRecordHandwriting::factory()->create(['medical_record_id' => $record->id])->id,
        'handwritingPage' => MedicalRecordHandwritingPage::factory()->create(['medical_record_id' => $record->id])->id,
        'odontogram' => Odontogram::factory()->create($base)->id,
        'rmePrescription' => RmePrescription::factory()->create($base)->id,
        'consent' => RmeVisitConsent::factory()->create($base + ['patient_id' => $patient->id])->id,
    ];
}

/** @return array<string, mixed> one body that passes the validation of every route below */
function dpssBody(): array
{
    $signature = validPodSignatureData();

    return [
        'status' => 'waiting', 'chief_complaint' => 'uji', 'clinic_room_id' => test()->dpssPlaces['same room'][1]->id,
        'doctor_id' => test()->dpssOther->id, 'visit_date' => '2026-11-17', 'tooth_map_payload' => ['teeth' => []],
        'summary_notes' => 'uji', 'prescription_date' => '2026-11-17', 'prescription_canvas_data' => $signature,
        'doctor_signature_canvas_data' => $signature, 'doctor_signature' => $signature, 'confirm' => '1',
    ];
}

/** Every row of every table, except the audit log and the sessions a request always touches. */
function dpssRows(): array
{
    $rows = [];

    foreach (Schema::getTableListing(schemaQualified: false) as $table) {
        if (! in_array($table, DPSS_REQUEST_TABLES, true)) {
            $rows[$table] = md5(DB::table($table)->get()->map(fn ($row) => json_encode($row))->sort()->implode("\n"));
        }
    }

    return $rows;
}

/** Every RME route that binds nothing but a visit and the records of it that dpssVisit() creates. */
function dpssRoutes(): array
{
    $bindings = ['clinicVisit', 'medicalRecord', 'odontogram', 'rmePrescription', 'consent', 'handwriting', 'handwritingPage'];

    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with((string) $route->getName(), 'rme.')
            && $route->parameterNames() !== []
            && array_diff($route->parameterNames(), $bindings) === [])
        ->all();
}

/** @return array<string, array<string, mixed>> the routes whose answer to $viewer depends on the visit's state */
function dpssSignals(User $viewer, string $place, bool $withBook, bool $refused = true): array
{
    $ids = [];

    foreach (DPSS_STATES as $i => $state) {
        $ids[$state] = dpssVisit($place, $state, $i + 1, $withBook);
    }

    $before = dpssRows();
    $signals = [];
    $routes = dpssRoutes();

    foreach ($routes as $route) {
        $method = $route->methods()[0];
        $answers = [];

        foreach ($ids as $state => $id) {
            test()->flushSession();
            $response = test()->actingAs($viewer)->json($method, route($route->getName(), array_intersect_key($id, array_flip($route->parameterNames()))), dpssBody());
            $status = $response->getStatusCode();
            $answers[$state] = $status.' '.preg_replace('/\d+/', '#', $response->headers->get('Location').' '.($status < 400 ? '' : $response->json('message')));
        }

        // A single-role Doctor is always refused.
        if (count(array_unique($answers)) > 1 || ($refused && min($answers) < '400')) {
            $signals[$method.' '.$route->getName()] = $answers;
        }
    }

    expect(count($routes))->toBeGreaterThan(30)
        ->and(array_keys(array_diff_assoc(dpssRows(), $before)))->toBe([]);

    return $signals;
}

it('SS-01 no answer depends on the state of a visit the doctor may not read', function (string $place, bool $withBook) {
    expect(dpssSignals(test()->dpssViewer, $place, $withBook))->toBe([]);
})->with(['same room', 'other room', 'other branch', 'no room'])->with(['with a book' => true, 'without a book' => false]);

it('SS-05 nor with the encounter scope ON', function (bool $withBook) {
    $flags = config('feature_flags.flags', []);
    $flags[DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG]['env_value'] = true;
    config()->set('feature_flags.flags', $flags);

    expect(dpssSignals(test()->dpssViewer, 'no room', $withBook))->toBe([]);
})->with(['with a book' => true, 'without a book' => false]);

it('SS-06 the refusal is the doctor scope 403, and a visit without a room keeps its one audit row', function () {
    $ids = dpssVisit('no room', ClinicVisit::STATUS_WAITING, 1);

    test()->actingAs(test()->dpssViewer)->getJson(route('rme.visits.medical-record.show', $ids['clinicVisit']))
        ->assertForbidden()->assertJson(['message' => DoctorPatientScopeService::OUT_OF_SCOPE_MESSAGE]);

    expect(DB::table('sys_audit_logs')->where('action', DoctorRoomScopeService::AUDIT_ROOM_ACCESS_REJECTED)->where('entity_id', $ids['clinicVisit'])->count())->toBe(1);
});

it('SS-04 a Doctor who holds a second role gets no state signal either', function (string $role, string $place) {
    test()->dpssViewer->assignRole($role);

    expect(dpssSignals(test()->dpssViewer->fresh(), $place, true, refused: false))->toBe([]);
})->with(['Perawat', 'Front Office', 'Data Analyst'])->with(['other room', 'no room']);

it('SS-02 the room-rejection audit row of an active visit in another room is kept', function (string $place) {
    $ids = dpssVisit($place, ClinicVisit::STATUS_IN_PROGRESS, 1);

    test()->actingAs(test()->dpssViewer)->getJson(route('rme.visits.show', $ids['clinicVisit']))->assertForbidden();

    $rows = DB::table('sys_audit_logs')->where('action', DoctorRoomScopeService::AUDIT_ROOM_ACCESS_REJECTED)->where('entity_id', $ids['clinicVisit'])->get();
    expect($rows)->toHaveCount(1)->and((int) $rows->first()->performed_by)->toBe((int) test()->dpssViewer->id);
})->with(['other room', 'other branch']);

it('SS-03 a cancelled visit still answers 404 to an account that may read it', function () {
    $ids = dpssVisit('same room', ClinicVisit::STATUS_CANCELLED, 1);
    $owner = User::factory()->create();
    $owner->assignRole('Supervisor RME');

    test()->actingAs($owner)->getJson(route('rme.visits.medical-record.show', $ids['clinicVisit']))->assertNotFound();
});
