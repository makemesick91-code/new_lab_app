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
use Illuminate\Support\Facades\Gate;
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

    $statuses = [];
    foreach (m23xReadUrls($this->docsB) as $label => $url) {
        $statuses[$label] = $this->actingAs($reader)->get($url)->getStatusCode();
    }

    expect($statuses)->toBe(array_fill_keys(array_keys($statuses), 200), "{$role}: ".json_encode($statuses));
})->with('m23x allowlisted clinical readers');

it('M23X-02 shows the other branch\'s patient on the served medical record page', function (string $role) {
    $this->actingAs(m23xUser($role, $this->branchA))
        ->get(route('rme.visits.medical-record.show', $this->docsB['visit']))
        ->assertOk()
        ->assertSee('Pasien Cabang Bravo');
})->with('m23x allowlisted clinical readers');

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
| F-M23-1 (FIXED 2026-12-02, owner decision FIX). Rule 228 §5.2 and owner
| decision 8B D1 (a) list Perawat as a cross-branch clinical reader, but the RM
| workspace asked its canonical anchor visit's `view`, whose working-branch
| guard pins a context-bound Perawat: a patient first treated in branch B who is
| now in branch A was redirected to the branch B anchor and answered 404.
| MedicalRecordPolicy::viewWorkspace now lets exactly that guard yield for a
| READ of the workspace by a context-bound clinical reader that holds no Doctor
| role. The visit page, every mutation and the front desk stay refused.
*/

/** The patient of branch B's documents, now in an in-progress visit at branch A. */
function m23xVisitAtA(array $docsB, Branch $branchA): ClinicVisit
{
    return ClinicVisit::factory()->create([
        'branch_id' => $branchA->id,
        'patient_id' => $docsB['visit']->patient_id,
        'doctor_id' => $docsB['visit']->doctor_id,
        'status' => ClinicVisit::STATUS_IN_PROGRESS,
        'clinic_room_id' => ClinicRoom::factory()->create(['branch_id' => $branchA->id, 'status' => ClinicRoom::STATUS_ACTIVE])->id,
    ]);
}

it('M23X-06 opens the RM workspace of a patient first treated in another branch for a Perawat', function () {
    $visitA = m23xVisitAtA($this->docsB, $this->branchA);
    $perawat = m23xUser('Perawat', $this->branchA);

    $first = $this->actingAs($perawat)->get(route('rme.visits.medical-record.show', $visitA));
    expect($first->getStatusCode())->toBe(302)
        ->and($first->headers->get('Location'))->toContain('/rme/visits/'.$this->docsB['visit']->id.'/medical-record');

    $this->actingAs($perawat)
        ->get($first->headers->get('Location'))
        ->assertOk()
        ->assertSee('Pasien Cabang Bravo');
});

it('M23X-07 refuses the same realistic redirect to the front desk and the cashier', function (string $role) {
    $visitA = m23xVisitAtA($this->docsB, $this->branchA);
    $reader = m23xUser($role, $this->branchA);

    $first = $this->actingAs($reader)->get(route('rme.visits.medical-record.show', $visitA));
    $final = $first->isRedirect() ? $this->actingAs($reader)->get($first->headers->get('Location')) : $first;

    expect($final->getStatusCode())->toBeIn([403, 404])
        ->and($final->getContent())->not->toContain('Pasien Cabang Bravo');
})->with('m23x working-branch-only readers');

it('M23X-08 keeps the other branch\'s visit page itself closed to the Perawat', function () {
    $this->actingAs(m23xUser('Perawat', $this->branchA))
        ->get(route('rme.visits.show', $this->docsB['visit']))
        ->assertNotFound();
});

it('M23X-09 refuses every medical-record write of another branch to the Perawat, even while that visit is in examination', function () {
    $perawat = m23xUser('Perawat', $this->branchA);
    $visitB = $this->docsB['visit'];
    $visitB->forceFill(['status' => ClinicVisit::STATUS_IN_PROGRESS])->saveQuietly();
    $visitB = $visitB->fresh();
    $recordB = $this->docsB['record'];
    // A second in-examination visit of the same patient in branch B, with no sheet of its own yet.
    $visitB2 = ClinicVisit::factory()->create([
        'branch_id' => $this->branchB->id,
        'patient_id' => $visitB->patient_id,
        'doctor_id' => $visitB->doctor_id,
        'status' => ClinicVisit::STATUS_IN_PROGRESS,
        'clinic_room_id' => $visitB->clinic_room_id,
    ]);
    $before = MedicalRecord::query()->whereKey($recordB->id)->first()->getAttributes();
    $count = MedicalRecord::query()->count();

    // The read-only exception is asked by the workspace page alone; the writes keep their own guards
    // (rule 228 clinical write authority answers a redirect with its refusal, never a write).
    foreach ([
        'update' => fn () => $this->actingAs($perawat)->patch(route('rme.visits.medical-record.update', [$visitB, $recordB]), ['subjective' => 'M23X write']),
        'finalize' => fn () => $this->actingAs($perawat)->post(route('rme.visits.medical-record.finalize', [$visitB, $recordB])),
        'store' => fn () => $this->actingAs($perawat)->post(route('rme.visits.medical-record.store', $visitB2), ['subjective' => 'M23X write']),
    ] as $label => $write) {
        session()->flush();
        $response = $write();

        expect($response->isSuccessful())->toBeFalse("{$label} succeeded")
            ->and($response->getStatusCode() === 302 ? session('errors')?->any() : in_array($response->getStatusCode(), [403, 404], true))
            ->toBeTrue("{$label} answered {$response->getStatusCode()} without a refusal");
    }

    expect(MedicalRecord::query()->count())->toBe($count)
        ->and(MedicalRecord::query()->whereKey($recordB->id)->first()->getAttributes())->toBe($before);
});

it('M23X-10 does not widen an account that also holds Doctor', function () {
    $hybrid = m23xUser('Perawat', $this->branchA);
    $hybrid->assignRole('Doctor');
    $hybrid = $hybrid->fresh();

    // Context-bound through Perawat, so the anchor visit's own `view` refuses branch B; the Doctor role keeps the
    // read-only exception from applying, so the workspace is refused exactly as before.
    expect(Gate::forUser($hybrid)->inspect('view', $this->docsB['visit'])->allowed())->toBeFalse()
        ->and(Gate::forUser($hybrid)->inspect('viewWorkspace', [MedicalRecord::class, $this->docsB['visit']])->allowed())->toBeFalse();

    $response = $this->actingAs($hybrid)->get(route('rme.visits.medical-record.show', $this->docsB['visit']));
    expect($response->getStatusCode())->not->toBe(200)
        ->and($response->getContent())->not->toContain('Pasien Cabang Bravo');
});
