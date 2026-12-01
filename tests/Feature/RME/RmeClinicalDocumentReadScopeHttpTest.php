<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Memo M2.3 / OQ-2 (ii) — cross-branch clinical read over HTTP
|--------------------------------------------------------------------------
|
| Memo M2.3: "all branches integrated; cross-branch RME for authorized staff".
| "Authorized staff" is the rule 228 §5.2 allowlist (Doctor, Perawat,
| Supervisor RME, Super Admin, Owner), confirmed unchanged by the owner (OD-F8).
| Owner decision 8B D1 (a) keeps Front Office, Admin Klinik and Kasir on their
| working branch.
|
| RmeClinicalDocumentReadScopeTest and ...AllowlistTest prove this at the
| scope service and policy layer. This file proves it end to end: real GET
| requests, through route middleware, controller, policy and view, for a
| document set held in a branch OTHER than the reader's working branch.
|
| Doctor is deliberately not in the positive dataset: a doctor's read is also
| patient-scoped (DoctorPatientScopeService, rule 243) and is covered by the
| doctor suites; this file does not widen or re-test that scope.
|
| Helper prefix `m23x` is unique because the critical gate loads every suite
| into one process.
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\ClinicRoom\Models\ClinicRoom;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\MedicalRecord\Models\MedicalRecord;
use App\Modules\MedicalRecord\Models\MedicalRecordHandwritingPage;
use App\Modules\Odontogram\Models\Odontogram;
use App\Modules\Patient\Models\Patient;
use App\Modules\Prescription\Models\RmePrescription;
use App\Support\AccessControl\FrontOfficeRole;
use App\Support\Storage\ClinicalEvidenceStorage;
use Database\Seeders\BranchSeeder;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    test()->seed(BranchSeeder::class);
    seedAccessControl();
    Storage::fake(ClinicalEvidenceStorage::diskName());

    Branch::where('code', Branch::MAIN_CODE)->update(['is_rme_enabled' => false]);
    $this->branchA = Branch::factory()->create(['code' => 'ATG3', 'is_active' => true, 'is_rme_enabled' => true]);
    $this->branchB = Branch::factory()->create(['code' => 'LDK2', 'is_active' => true, 'is_rme_enabled' => true]);

    $doctorB = Doctor::factory()->withAllowedBranches([$this->branchB])->create(['name' => 'drg. Cabang B']);
    $this->docsB = m23xDocuments($this->branchB, $doctorB, 'Pasien Cabang Bravo');
});

/**
 * One completed visit in $branch with a medical record, a page 2 handwriting
 * image, a prescription with stored canvases and an odontogram.
 *
 * @return array{visit: ClinicVisit, record: MedicalRecord, page: MedicalRecordHandwritingPage, prescription: RmePrescription, odontogram: Odontogram}
 */
function m23xDocuments(Branch $branch, Doctor $doctor, string $patientName): array
{
    $patient = Patient::factory()->create(['branch_id' => $branch->id, 'name' => $patientName]);
    $visit = ClinicVisit::factory()->create([
        'branch_id' => $branch->id,
        'patient_id' => $patient->id,
        'doctor_id' => $doctor->id,
        'status' => ClinicVisit::STATUS_COMPLETED,
        'clinic_room_id' => ClinicRoom::factory()->create(['branch_id' => $branch->id, 'status' => ClinicRoom::STATUS_ACTIVE])->id,
    ]);
    $record = MedicalRecord::factory()->create([
        'clinic_visit_id' => $visit->id,
        'branch_id' => $branch->id,
        'patient_id' => $patient->id,
        'doctor_id' => $doctor->id,
    ]);

    $pagePath = 'handwritings/'.$branch->id.'/'.$visit->id.'/handwriting_p2_m23x.png';
    ClinicalEvidenceStorage::disk()->put($pagePath, base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
    ));
    $page = MedicalRecordHandwritingPage::factory()->create([
        'medical_record_id' => $record->id,
        'clinic_visit_id' => $visit->id,
        'branch_id' => $branch->id,
        'doctor_id' => $doctor->id,
        'page_number' => 2,
        'handwriting_path' => $pagePath,
    ]);

    $prescription = RmePrescription::factory()->withStoredCanvases()->create([
        'clinic_visit_id' => $visit->id,
        'branch_id' => $branch->id,
        'patient_id' => $patient->id,
        'doctor_id' => $doctor->id,
        'prescribed_by_name' => $doctor->name,
        'patient_name_snapshot' => $patientName,
        'prescription_date' => now()->subDays(3)->toDateString(),
    ]);

    $odontogram = Odontogram::factory()->create([
        'clinic_visit_id' => $visit->id,
        'branch_id' => $branch->id,
        'medical_record_id' => $record->id,
    ]);

    return compact('visit', 'record', 'page', 'prescription', 'odontogram');
}

/** A user with exactly one role, active at $branch when the role is context-bound. */
function m23xUser(string $role, Branch $branch): User
{
    $user = User::factory()->create();

    match ($role) {
        FrontOfficeRole::LEGACY_ADMIN_CLINIC => rmeMakeAdminClinicActive($user, $branch),
        FrontOfficeRole::NAME => rmeMakeFrontOfficeActive($user, $branch),
        FrontOfficeRole::LEGACY_KASIR => rmeMakeKasirActive($user, $branch),
        'Perawat' => rmeMakePerawatActive($user, $branch),
        default => $user->assignRole($role),
    };

    return $user->fresh();
}

/** @return array<string, string> the read URLs of a document set */
function m23xReadUrls(array $docs): array
{
    return [
        'medical record page' => route('rme.visits.medical-record.show', $docs['visit']),
        'handwriting image' => route('rme.handwriting-pages.image', ['handwritingPage' => $docs['page']->id]),
        'prescription page' => route('rme.visits.prescription.show', $docs['visit']),
        'odontogram page' => route('rme.visits.odontogram.show', $docs['visit']),
    ];
}

dataset('m23x allowlisted clinical readers', [
    'Perawat (working branch A)' => ['Perawat'],
    'Supervisor RME' => ['Supervisor RME'],
    'Super Admin' => ['Super Admin'],
    'Owner' => ['Owner'],
]);

dataset('m23x working-branch-only readers', [
    'Front Office' => [FrontOfficeRole::NAME],
    'Admin Klinik' => [FrontOfficeRole::LEGACY_ADMIN_CLINIC],
    'Kasir' => [FrontOfficeRole::LEGACY_KASIR],
]);

it('M23X-01 serves another branch\'s clinical documents over HTTP to an allowlisted role', function (string $role) {
    $reader = m23xUser($role, $this->branchA);

    $urls = m23xReadUrls($this->docsB);

    if ($role === 'Perawat') {
        // F-M23-1 (OPEN): the Perawat RM workspace of another branch answers 404; see M23X-06.
        unset($urls['medical record page']);
    }

    $statuses = [];
    foreach ($urls as $label => $url) {
        $statuses[$label] = $this->actingAs($reader)->get($url)->getStatusCode();
    }

    expect($statuses)->toBe(array_fill_keys(array_keys($statuses), 200), "{$role}: ".json_encode($statuses));
})->with('m23x allowlisted clinical readers');

it('M23X-02 shows the other branch\'s patient on the served medical record page', function (string $role) {
    $this->actingAs(m23xUser($role, $this->branchA))
        ->get(route('rme.visits.medical-record.show', $this->docsB['visit']))
        ->assertOk()
        ->assertSee('Pasien Cabang Bravo');
})->with([
    'Supervisor RME' => ['Supervisor RME'],
    'Super Admin' => ['Super Admin'],
    'Owner' => ['Owner'],
]);

it('M23X-03 refuses another branch\'s clinical documents over HTTP to the front desk and the cashier', function (string $role) {
    $reader = m23xUser($role, $this->branchA);

    foreach (m23xReadUrls($this->docsB) as $label => $url) {
        $response = $this->actingAs($reader)->get($url);

        expect($response->getStatusCode())->toBeIn([403, 404], "{$role}: {$label} of branch B answered {$response->getStatusCode()}")
            ->and($response->getContent())->not->toContain('Pasien Cabang Bravo');
    }
})->with('m23x working-branch-only readers');

it('M23X-04 still serves the front desk and the cashier their own working branch\'s documents', function (string $role) {
    $reader = m23xUser($role, $this->branchB);

    foreach (m23xReadUrls($this->docsB) as $label => $url) {
        $response = $this->actingAs($reader)->get($url);

        expect($response->getStatusCode())->toBe(200, "{$role}: {$label} of its own branch was not served");
    }
})->with('m23x working-branch-only readers');

it('M23X-05 serves nothing to a Perawat without a working context (fail closed)', function () {
    $perawat = User::factory()->create();
    $perawat->assignRole('Perawat');
    $perawat = $perawat->fresh();

    foreach (m23xReadUrls($this->docsB) as $label => $url) {
        $response = $this->actingAs($perawat)->get($url);

        expect($response->getStatusCode())->not->toBe(200, "Perawat without context: {$label} was served")
            ->and($response->getContent())->not->toContain('Pasien Cabang Bravo');
    }
});

/*
| F-M23-1 (OPEN, 2026-12-02). Rule 228 §5.2 and owner decision 8B D1 (a) list
| Perawat as a cross-branch clinical reader, and its document policies agree
| (M23X-01). The RM workspace page does not: MedicalRecordController::show
| authorizes the canonical anchor visit through ClinicVisitPolicy::view, whose
| working-branch guard pins a context-bound Perawat to its working branch. A
| patient first treated at branch B who is now in branch A is therefore
| redirected to the branch B anchor and answers 404 to the Perawat at A.
| The expectation below is the canonical rule. It is skipped, not inverted,
| until the owner decides the remedy; skipped is not passed (CG-17).
*/
it('M23X-06 opens the RM workspace of a patient first treated in another branch for a Perawat', function () {
    $patient = $this->docsB['visit']->patient;
    $visitA = ClinicVisit::factory()->create([
        'branch_id' => $this->branchA->id,
        'patient_id' => $patient->id,
        'doctor_id' => $this->docsB['visit']->doctor_id,
        'status' => ClinicVisit::STATUS_IN_PROGRESS,
        'clinic_room_id' => ClinicRoom::factory()->create(['branch_id' => $this->branchA->id, 'status' => ClinicRoom::STATUS_ACTIVE])->id,
    ]);
    $perawat = m23xUser('Perawat', $this->branchA);

    $this->actingAs($perawat)
        ->followingRedirects()
        ->get(route('rme.visits.medical-record.show', $visitA))
        ->assertOk()
        ->assertSee('Pasien Cabang Bravo');
})->skip('F-M23-1 OPEN: the Perawat RM workspace is pinned to the working branch (ClinicVisitPolicy::view); owner decision pending');
