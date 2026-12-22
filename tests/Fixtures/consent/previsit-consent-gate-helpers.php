<?php

/*
| RME-PREVISIT-CONSENT-GATE-1 PR-C — shared helpers of the FoundationGovernance
| PrevisitConsentGate* suites (prefix `pcg`). Synthetic identities and the
| synthetic template fixture only; nothing here is clinical wording or a real
| patient.
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\ClinicRoom\Models\ClinicRoom;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\ClinicVisit\Services\ClinicVisitService;
use App\Modules\Consent\Interfaces\RegistrationConsentServiceInterface;
use App\Modules\Consent\Models\RmeRegistrationConsent;
use App\Modules\Consent\Services\RmeRegistrationConsentService;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\Patient\Models\Patient;
use App\Support\Storage\ClinicalEvidenceStorage;
use Database\Seeders\BranchSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

const PCG_FIXTURE_CODE = 'PERSETUJUAN_UMUM_SINTETIS';

const PCG_FIXTURE_PREFIX = '[SINTETIS — BUKAN TEKS KLINIS]';

function pcgFixtureTemplate(): array
{
    return require base_path('tests/Fixtures/consent/persetujuan-umum-sintetis.php');
}

/** Loads the synthetic template through a config override (the only way it is ever reachable). */
function pcgUseFixtureTemplate(array $overrides = []): void
{
    config()->set('rme_consent.registration_template', PCG_FIXTURE_CODE);
    config()->set('rme_consent.registration_templates', [PCG_FIXTURE_CODE => array_replace(pcgFixtureTemplate(), $overrides)]);
}

/**
 * The 68jx §3 grants are seeded by PermissionSeeder and RoleSeeder (PR-D).
 * Integration (I1): these suites no longer create them; they assert that the
 * seeded access control carries exactly the grants the service assumes, so a
 * seeder regression fails here instead of being papered over.
 */
function pcgGrantPermissions(): void
{
    $grants = [
        RmeRegistrationConsentService::PERMISSION_MANAGE => ['Front Office', 'Admin Klinik', 'Supervisor RME'],
        RmeRegistrationConsentService::PERMISSION_VIEW => ['Front Office', 'Admin Klinik', 'Supervisor RME', 'Kasir', 'Doctor'],
    ];

    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach ($grants as $permission => $roles) {
        expect(Permission::query()->where(['name' => $permission, 'guard_name' => 'web'])->exists())
            ->toBeTrue("{$permission} must be seeded by PermissionSeeder");

        foreach ($roles as $role) {
            expect(Role::findByName($role, 'web')->hasPermissionTo($permission))
                ->toBeTrue("RoleSeeder must grant {$permission} to {$role}");
        }
    }
}

/** Branches A and B (RME), MAIN not RME, permissions, fixture template, fake clinical evidence disk. */
function pcgBoot(): void
{
    test()->seed(BranchSeeder::class);
    seedAccessControl();
    pcgGrantPermissions();
    Branch::where('code', Branch::MAIN_CODE)->update(['is_rme_enabled' => false]);

    test()->a = Branch::factory()->create(['code' => 'PCGA', 'name' => 'Cabang Sintetis A', 'is_active' => true, 'is_rme_enabled' => true]);
    test()->b = Branch::factory()->create(['code' => 'PCGB', 'name' => 'Cabang Sintetis B', 'is_active' => true, 'is_rme_enabled' => true]);

    pcgUseFixtureTemplate();
    Storage::fake(ClinicalEvidenceStorage::diskName());
    pcgFlag(false);
}

/** The flag key holds dots, so the whole registry array is rewritten (as the other flag suites do). */
function pcgFlag(bool $on): void
{
    $flags = config('feature_flags.flags', []);
    $flags['rme.previsit_consent_gate']['default'] = $on;
    $flags['rme.previsit_consent_gate']['env_value'] = null;
    config()->set('feature_flags.flags', $flags);
}

/** Writes the switch row directly (test setup only; the product path is the owner command). */
function pcgSwitch(string $state): void
{
    $values = ['state' => $state, 'changed_at' => now(), 'reason' => 'synthetic test transition', 'updated_at' => now()];

    DB::table('sys_enforcement_switches')->where('key', 'previsit_consent_gate')->exists()
        ? DB::table('sys_enforcement_switches')->where('key', 'previsit_consent_gate')->update($values)
        : DB::table('sys_enforcement_switches')->insert($values + ['key' => 'previsit_consent_gate', 'created_at' => now()]);
}

/** Writes a branch switch row directly (test setup only). */
function pcgBranchSwitch(Branch $branch, string $state): void
{
    $values = ['state' => $state, 'changed_at' => now(), 'reason' => 'synthetic branch test transition', 'updated_at' => now()];
    $query = DB::table('sys_enforcement_switch_branches')->where('switch_key', 'previsit_consent_gate')->where('branch_id', $branch->id);

    $query->exists()
        ? $query->update($values)
        : DB::table('sys_enforcement_switch_branches')->insert($values + [
            'switch_key' => 'previsit_consent_gate',
            'branch_id' => $branch->id,
            'created_at' => now(),
        ]);
}

function pcgFrontOffice(Branch $branch): User
{
    return rmeAdminClinicUser($branch);
}

function pcgPatient(Branch $branch, array $overrides = []): Patient
{
    return Patient::factory()->create(array_merge([
        'branch_id' => $branch->id,
        'date_of_birth' => '1990-05-17',
        'ktp_number' => '7371000000001234',
    ], $overrides));
}

function pcgSignPayload(array $overrides = []): array
{
    return array_merge([
        'template_code' => PCG_FIXTURE_CODE,
        'template_version' => 'sintetis-1',
        'consenter_relationship' => 'self',
        'signature' => validPodSignatureData(),
        'read_confirmed' => true,
    ], $overrides);
}

function pcgService(): RegistrationConsentServiceInterface
{
    return app(RegistrationConsentServiceInterface::class);
}

function pcgSign(Patient $patient, User $operator, array $overrides = []): RmeRegistrationConsent
{
    return pcgService()->sign($patient, $operator, pcgSignPayload($overrides));
}

function pcgVisits(): ClinicVisitService
{
    return app(ClinicVisitService::class);
}

function pcgRegisterPayload(Branch $branch, Patient $patient, mixed $consentId = null): array
{
    $payload = [
        'patient_mode' => 'existing',
        'patient_id' => $patient->id,
        'branch_id' => $branch->id,
        'chief_complaint' => 'kontrol sintetis',
    ];

    if ($consentId !== null) {
        $payload['registration_consent_id'] = $consentId;
    }

    return $payload;
}

function pcgRegister(Branch $branch, Patient $patient, User $registrar, mixed $consentId = null): ClinicVisit
{
    return pcgVisits()->create(pcgRegisterPayload($branch, $patient, $consentId), $registrar);
}

/** Puts a registered visit in `waiting` with a doctor online in its room; returns that doctor's account. */
function pcgReadyForExamination(ClinicVisit $visit): User
{
    $doctor = Doctor::factory()->create();
    $room = ClinicRoom::factory()->create(['branch_id' => $visit->branch_id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    $visit->forceFill(['doctor_id' => $doctor->id, 'clinic_room_id' => $room->id, 'status' => ClinicVisit::STATUS_WAITING])->save();

    return rmeMakeDoctorOnline($doctor, Branch::find($visit->branch_id), $room);
}

/** Runs $statement inside a savepoint; returns the SQLSTATE it fails with, or null. */
function pcgSqlState(Closure $statement): ?string
{
    try {
        DB::transaction($statement);
    } catch (QueryException $exception) {
        return (string) ($exception->errorInfo[0] ?? $exception->getCode());
    }

    return null;
}
