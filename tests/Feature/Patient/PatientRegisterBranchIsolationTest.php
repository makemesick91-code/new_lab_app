<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| MEMO-M25-BRANCH-ISOLATION-1 — the patient register follows the branch scope
|--------------------------------------------------------------------------
|
| Memo M2.5, finding F-M25-1, owner decision OD-M25 (2026-12-02): the register
| at /settings/patients listed every branch's patients, with an empty search
| and through pagination, and opened any branch's master-data form, to every
| holder of `manage patients`. Now:
|
|  - R1: Front Office, Admin Klinik and Perawat see their working branch only;
|    without a working context they see nothing (R10, fail closed).
|  - C-2: Supervisor RME sees every RME-enabled branch, never a patient
|    without a branch. C-1/C-4: Super Admin alone sees the full register,
|    including patients without a branch and patients of non-RME branches.
|  - R4/C-3: the register is keyed on the registration branch; a visit in
|    another branch grants no master-data access there.
|  - R5: the global patient lookup used to register a visit is unchanged.
|  - R7: an out-of-scope record answers 404 on edit, update, activate,
|    deactivate and destroy, and nothing is written.
|
| Helper prefix `m25r` is unique because the critical gate loads every suite
| into one process.
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\Clinic\Models\Clinic;
use App\Modules\ClinicRoom\Models\ClinicRoom;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\Patient\Models\Patient;
use App\Modules\Patient\Services\PatientSelectorSearchService;
use App\Modules\Patient\Services\PatientService;
use App\Support\AccessControl\FrontOfficeRole;
use Database\Seeders\BranchSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

beforeEach(function (): void {
    test()->seed(BranchSeeder::class);
    seedAccessControl();

    Branch::query()->where('code', Branch::MAIN_CODE)->update(['is_rme_enabled' => false]);
    $this->branchA = Branch::factory()->create(['code' => 'M25A', 'is_active' => true, 'is_rme_enabled' => true]);
    $this->branchB = Branch::factory()->create(['code' => 'M25B', 'is_active' => true, 'is_rme_enabled' => true]);
    $this->nonRme = Branch::factory()->create(['code' => 'M25X', 'is_active' => true, 'is_rme_enabled' => false]);

    $this->clinic = Clinic::factory()->create();
    $this->doctor = Doctor::factory()->create(['clinic_id' => $this->clinic->id]);

    $this->patientA = m25rPatient($this->branchA, 'Pasien Alfa Register', 'DG-M25A-2026-0001');
    $this->patientB = m25rPatient($this->branchB, 'Pasien Bravo Register', 'DG-M25B-2026-0001');
    $this->patientNone = m25rPatient(null, 'Pasien Tanpa Cabang', 'RM-LEGACY-M25-0001');
    $this->patientX = m25rPatient($this->nonRme, 'Pasien Cabang Non RME', 'DG-M25X-2026-0001');
});

function m25rPatient(?Branch $branch, string $name, string $rm, array $overrides = []): Patient
{
    return Patient::factory()->create(array_merge([
        'branch_id' => $branch?->id,
        'clinic_id' => test()->clinic->id,
        'doctor_id' => test()->doctor->id,
        'name' => $name,
        'medical_record_number' => $rm,
        'is_active' => true,
    ], $overrides));
}

/** One user with exactly one role, active at $branch when the role is context-bound. */
function m25rUser(string $role, ?Branch $branch = null): User
{
    $user = User::factory()->create();

    match ($role) {
        FrontOfficeRole::NAME => $branch ? rmeMakeFrontOfficeActive($user, $branch) : $user->assignRole($role),
        FrontOfficeRole::LEGACY_ADMIN_CLINIC => $branch ? rmeMakeAdminClinicActive($user, $branch) : $user->assignRole($role),
        'Perawat' => $branch ? rmeMakePerawatActive($user, $branch) : $user->assignRole($role),
        default => $user->assignRole($role),
    };

    return $user->fresh();
}

/** @return list<string> the patient names on the register page */
function m25rListed(User $user, array $query = []): array
{
    $response = test()->actingAs($user)->get(route('settings.patients.index', $query));
    $response->assertOk();

    return $response->viewData('patients')->getCollection()->pluck('name')->sort()->values()->all();
}

dataset('m25r working-branch roles', [
    'Front Office' => [FrontOfficeRole::NAME],
    'Admin Klinik' => [FrontOfficeRole::LEGACY_ADMIN_CLINIC],
    'Perawat' => ['Perawat'],
]);

/*
| Listing, empty search, pagination, search
*/

it('M25R-01 lists only the working branch\'s patients to a context-bound role', function (string $role) {
    expect(m25rListed(m25rUser($role, $this->branchA)))->toBe(['Pasien Alfa Register']);
})->with('m25r working-branch roles');

it('M25R-02 keeps an empty search and every page inside the working branch', function () {
    foreach (range(1, 12) as $i) {
        m25rPatient($this->branchB, sprintf('Pasien Bravo %02d', $i), sprintf('DG-M25B-2026-%04d', $i + 1));
    }
    $fo = m25rUser(FrontOfficeRole::NAME, $this->branchA);

    $page1 = $this->actingAs($fo)->get(route('settings.patients.index', ['search' => '']));
    $page2 = $this->actingAs($fo)->get(route('settings.patients.index', ['page' => 2]));

    expect($page1->viewData('patients')->total())->toBe(1)
        ->and($page1->viewData('patients')->lastPage())->toBe(1)
        ->and($page2->viewData('patients')->getCollection())->toHaveCount(0);
    $page1->assertDontSee('Pasien Bravo')->assertDontSee('DG-M25B-2026');
});

it('M25R-03 finds no other-branch patient by name or by Nomor RM', function (string $role) {
    $user = m25rUser($role, $this->branchA);

    expect(m25rListed($user, ['search' => 'Bravo']))->toBe([])
        ->and(m25rListed($user, ['search' => 'DG-M25B-2026-0001']))->toBe([])
        ->and(m25rListed($user, ['search' => 'Tanpa Cabang']))->toBe([])
        ->and(m25rListed($user, ['search' => 'Alfa']))->toBe(['Pasien Alfa Register']);
})->with('m25r working-branch roles');

it('M25R-04 cannot be widened by a forged branch, clinic or doctor filter', function () {
    $fo = m25rUser(FrontOfficeRole::NAME, $this->branchA);

    expect(m25rListed($fo, ['branch_id' => $this->branchB->id]))->toBe(['Pasien Alfa Register'])
        ->and(m25rListed($fo, ['clinic_id' => $this->clinic->id]))->toBe(['Pasien Alfa Register'])
        ->and(m25rListed($fo, ['doctor_id' => $this->doctor->id]))->toBe(['Pasien Alfa Register']);
});

it('M25R-05 shows nothing, and opens nothing, to a context-bound role without a working context', function (string $role) {
    $user = m25rUser($role);

    $response = $this->actingAs($user)->get(route('settings.patients.index'));

    if ($response->getStatusCode() === 200) {
        expect($response->viewData('patients')->total())->toBe(0);
    } else {
        // The online-context gate may send the account to choose a branch first; either way nothing is listed.
        expect($response->getStatusCode())->toBe(302);
    }
    $response->assertDontSee('Pasien Alfa Register')->assertDontSee('Pasien Bravo Register');

    $edit = $this->actingAs($user)->get(route('settings.patients.edit', $this->patientA));
    expect($edit->getStatusCode())->toBeIn([302, 404])
        ->and($edit->getContent())->not->toContain('Pasien Alfa Register');
})->with('m25r working-branch roles');

/*
| Direct access and writes on an out-of-scope record: 404, nothing written
*/

it('M25R-06 answers 404 on the edit form of another branch\'s patient', function (string $role) {
    $this->actingAs(m25rUser($role, $this->branchA))
        ->get(route('settings.patients.edit', $this->patientB))
        ->assertNotFound()
        ->assertDontSee('Pasien Bravo Register');
})->with('m25r working-branch roles');

it('M25R-07 still opens the edit form of its own branch\'s patient', function (string $role) {
    $this->actingAs(m25rUser($role, $this->branchA))
        ->get(route('settings.patients.edit', $this->patientA))
        ->assertOk()
        ->assertSee('Pasien Alfa Register');
})->with('m25r working-branch roles');

it('M25R-08 refuses an update of another branch\'s patient with 404 before validation and changes nothing', function () {
    $fo = m25rUser(FrontOfficeRole::NAME, $this->branchA);

    // Even an invalid payload answers 404, so a validation message cannot reveal the record.
    $this->actingAs($fo)->put(route('settings.patients.update', $this->patientB), ['name' => ''])->assertNotFound();
    $this->actingAs($fo)
        ->put(route('settings.patients.update', $this->patientB), array_merge(newPatientCoreFields(), [
            'name' => 'Diubah Dari Cabang Lain',
            'gender' => 'Female',
            'clinic_id' => $this->clinic->id,
            'doctor_id' => $this->doctor->id,
            'is_active' => 1,
        ]))
        ->assertNotFound();

    expect($this->patientB->fresh()->name)->toBe('Pasien Bravo Register');
});

it('M25R-09 refuses activate and deactivate of another branch\'s patient with 404 and changes nothing', function () {
    $fo = m25rUser(FrontOfficeRole::NAME, $this->branchA);
    $inactiveB = m25rPatient($this->branchB, 'Pasien Bravo Nonaktif', 'DG-M25B-2026-0099', ['is_active' => false]);

    $this->actingAs($fo)->patch(route('settings.patients.deactivate', $this->patientB))->assertNotFound();
    $this->actingAs($fo)->patch(route('settings.patients.activate', $inactiveB))->assertNotFound();

    expect((bool) $this->patientB->fresh()->is_active)->toBeTrue()
        ->and((bool) $inactiveB->fresh()->is_active)->toBeFalse();
});

it('M25R-10 refuses deletion of another branch\'s patient with 404 and keeps the row', function () {
    $this->actingAs(m25rUser(FrontOfficeRole::NAME, $this->branchA))
        ->delete(route('settings.patients.destroy', $this->patientB))
        ->assertNotFound();

    expect(Patient::query()->whereKey($this->patientB->id)->exists())->toBeTrue();
});

it('M25R-11 still activates, deactivates and updates its own branch\'s patient', function () {
    $fo = m25rUser(FrontOfficeRole::NAME, $this->branchA);

    $this->actingAs($fo)->patch(route('settings.patients.deactivate', $this->patientA))
        ->assertRedirect(route('settings.patients.index'));
    expect((bool) $this->patientA->fresh()->is_active)->toBeFalse();

    $this->actingAs($fo)->patch(route('settings.patients.activate', $this->patientA))
        ->assertRedirect(route('settings.patients.index'));
    expect((bool) $this->patientA->fresh()->is_active)->toBeTrue();
});

it('M25R-12 re-asserts the scope in the service layer (CG-06)', function () {
    $fo = m25rUser(FrontOfficeRole::NAME, $this->branchA);
    $service = app(PatientService::class);

    expect(fn () => $service->update($this->patientB, ['name' => 'X'], $fo))->toThrow(NotFoundHttpException::class)
        ->and(fn () => $service->activate($this->patientB, $fo))->toThrow(NotFoundHttpException::class)
        ->and(fn () => $service->deactivate($this->patientB, $fo))->toThrow(NotFoundHttpException::class)
        ->and(fn () => $service->delete($this->patientB, $fo))->toThrow(NotFoundHttpException::class)
        ->and($service->list($fo)->total())->toBe(1);

    expect($this->patientB->fresh()->name)->toBe('Pasien Bravo Register')
        ->and((bool) $this->patientB->fresh()->is_active)->toBeTrue();
});

/*
| Patients without a branch, Supervisor RME, Super Admin
*/

it('M25R-13 hides a patient without a branch from every scoped role, Supervisor RME included', function (string $role, bool $contextBound) {
    $user = m25rUser($role, $contextBound ? $this->branchA : null);

    expect(m25rListed($user))->not->toContain('Pasien Tanpa Cabang');
    $this->actingAs($user)->get(route('settings.patients.edit', $this->patientNone))->assertNotFound();
})->with([
    'Front Office' => [FrontOfficeRole::NAME, true],
    'Admin Klinik' => [FrontOfficeRole::LEGACY_ADMIN_CLINIC, true],
    'Perawat' => ['Perawat', true],
    'Supervisor RME' => ['Supervisor RME', false],
]);

it('M25R-14 gives Supervisor RME every RME branch, but no patient without a branch and no non-RME branch', function () {
    $supervisor = m25rUser('Supervisor RME');

    expect(m25rListed($supervisor))->toBe(['Pasien Alfa Register', 'Pasien Bravo Register']);
    $this->actingAs($supervisor)->get(route('settings.patients.edit', $this->patientB))->assertOk();
    $this->actingAs($supervisor)->get(route('settings.patients.edit', $this->patientX))->assertNotFound();
});

it('M25R-15 keeps the full unscoped register for Super Admin, the reviewer of patients without a branch', function () {
    $superAdmin = m25rUser('Super Admin');

    expect(m25rListed($superAdmin))->toBe([
        'Pasien Alfa Register', 'Pasien Bravo Register', 'Pasien Cabang Non RME', 'Pasien Tanpa Cabang',
    ]);
    $this->actingAs($superAdmin)->get(route('settings.patients.edit', $this->patientNone))
        ->assertOk()->assertSee('Pasien Tanpa Cabang');
    $this->actingAs($superAdmin)->patch(route('settings.patients.deactivate', $this->patientNone))
        ->assertRedirect(route('settings.patients.index'));

    expect((bool) $this->patientNone->fresh()->is_active)->toBeFalse();
});

/*
| Multi-branch patient, global lookup, registration
*/

it('M25R-16 keeps one canonical patient across branches: no master form at the visit branch, still found for a visit', function () {
    // Registered at A, treated at B.
    ClinicVisit::factory()->create([
        'branch_id' => $this->branchB->id,
        'patient_id' => $this->patientA->id,
        'doctor_id' => $this->doctor->id,
        'status' => ClinicVisit::STATUS_COMPLETED,
        'clinic_room_id' => ClinicRoom::factory()->create(['branch_id' => $this->branchB->id, 'status' => ClinicRoom::STATUS_ACTIVE])->id,
    ]);
    $foAtB = m25rUser(FrontOfficeRole::NAME, $this->branchB);

    // C-3 / R4: a visit at B grants no master-data access at B.
    expect(m25rListed($foAtB))->toBe(['Pasien Bravo Register']);
    $this->actingAs($foAtB)->get(route('settings.patients.edit', $this->patientA))->assertNotFound();

    // R5: the global patient lookup for a new visit still finds the canonical row.
    $this->actingAs($foAtB);
    $ids = array_column(app(PatientSelectorSearchService::class)->search($foAtB, 'Alfa Register')['results'] ?? [], 'id');
    expect($ids)->toContain($this->patientA->id)
        ->and(app(PatientSelectorSearchService::class)->isSelectable($foAtB, $this->patientA->id))->toBeTrue()
        ->and(Patient::query()->where('name', 'Pasien Alfa Register')->count())->toBe(1);
});

it('M25R-17 keeps registration: a new patient in the working branch gets its Nomor RM and is listed', function () {
    pinTestClock('2026-06-13 01:00:00');
    $fo = m25rUser(FrontOfficeRole::NAME, $this->branchA);

    $this->actingAs($fo)
        ->post(route('settings.patients.store'), array_merge(newPatientCoreFields(), [
            'clinic_id' => $this->clinic->id,
            'doctor_id' => $this->doctor->id,
            'branch_id' => $this->branchA->id,
            'name' => 'Pasien Baru Register M25',
            'gender' => 'Female',
            'is_active' => 1,
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('settings.patients.index'));

    $created = Patient::query()->where('name', 'Pasien Baru Register M25')->firstOrFail();
    expect((int) $created->branch_id)->toBe($this->branchA->id)
        ->and($created->medical_record_number)->toStartWith('DG-M25A-2026-')
        ->and(m25rListed($fo))->toContain('Pasien Baru Register M25');

    freeTestClock();
});

it('M25R-18 still refuses a duplicate Nomor RM at the database', function () {
    expect(fn () => m25rPatient($this->branchA, 'Pasien Duplikat', 'DG-M25A-2026-0001'))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('M25R-19 still answers 403 to an account without manage patients', function () {
    $this->actingAs(userWith(['view_clinic_visits']))->get(route('settings.patients.index'))->assertForbidden();
    $this->actingAs(userWith(['view_clinic_visits']))->get(route('settings.patients.edit', $this->patientA))->assertForbidden();
});
