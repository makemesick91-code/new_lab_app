<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\A20RefreshDatabase;
use Tests\DuskTestCase;
use Tests\Support\Database\A20RoleArrangement;
use Tests\TestCase;

pest()->extend(DuskTestCase::class)
//  ->use(Illuminate\Foundation\Testing\DatabaseMigrations::class)
    ->in('Browser');

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    // A20 replaces RefreshDatabase only when the A20 cluster sets
    // R6_A20_REQUIRED=1. Ordinary Feature tests keep Laravel's RefreshDatabase
    // so files that also `uses(RefreshDatabase::class)` do not collide with
    // A20RefreshDatabase's migrateDatabases override.
    ->use(A20RoleArrangement::required() ? A20RefreshDatabase::class : RefreshDatabase::class)
    // FIX-TEST-TEMPFILE-SIBLING-LEAKS-1 — drain the temporary-artifact
    // registry after every test, passing or failing. See tempArtifactStore().
    ->afterEach(function () {
        A20RoleArrangement::cleanupCommittedFixtures();
        releaseTempArtifacts();
    })
    ->in('Feature');

// Unit tests may allocate through the same owner, so they get the same drain.
pest()->afterEach(fn () => releaseTempArtifacts())->in('Unit');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\Clinic\Models\Clinic;
use App\Modules\ClinicRoom\Models\ClinicRoom;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Consent\Models\RmeVisitConsent;
use App\Modules\Consent\Models\RmeVisitConsentDoctorSignature;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\Inventory\Models\InventoryLocation;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\ProductCategory;
use App\Modules\Inventory\Models\ProductUnit;
use App\Modules\LabOrder\Models\LabOrder;
use App\Modules\LabService\Models\LabService;
use App\Modules\LegacyRme\Models\LegacyRmeMigrationWave;
use App\Modules\LegacyRme\Models\LegacyRmeWaveBranch;
use App\Modules\LegacyRme\Models\LegacyRmeWaveOperator;
use App\Modules\LegacyRme\Support\LegacyRmeWaveBranchStatus;
use App\Modules\LegacyRme\Support\LegacyRmeWaveStatus;
use App\Modules\MedicalRecord\Models\MedicalRecord;
use App\Modules\Patient\Models\Patient;
use App\Modules\Patient\Support\KtpOcrConsent;
use App\Modules\Production\Models\LabOrderAssignment;
use App\Modules\Production\Services\AssignmentService;
use App\Modules\Production\Services\ProductionWorkflowService;
use App\Modules\QualityControl\Models\QualityControl;
use App\Modules\QualityControl\Services\QualityControlService;
use App\Modules\RmeInvoice\Models\RmeInvoice;
use App\Modules\RmeInvoice\Services\RmeControlReceivableService;
use App\Modules\RmeInvoice\Services\RmePaymentService;
use App\Modules\RmeInvoice\Support\RmePaymentDeclaredView;
use App\Modules\RmeInvoice\Support\RmePaymentIntent;
use App\Modules\RmeOnlineContext\Services\UserOnlineContextService;
use App\Modules\Technician\Models\Technician;
use App\Modules\Technician\Services\TechnicianAssignmentEligibility;
use App\Services\Foundation\FeatureFlagService;
use App\Services\Monitoring\PilotPerformanceSnapshotDiskProbe;
use App\Support\AccessControl\FrontOfficeRole;
use App\Support\Clinical\ClinicalClock;
use Illuminate\Http\Testing\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;
use Tests\Support\AccessControlSeedSnapshot;

/**
 * Seed the Sprint 0 roles & permissions for access-control tests.
 */
function seedAccessControl(): void
{
    // CI-PERF-01: the same rows as PermissionSeeder + RoleSeeder, restored from a
    // per-process snapshot after the first real seed (see the class docblock).
    AccessControlSeedSnapshot::seed(test());
}

/**
 * A Lab Order in RECEIVED status, ready for production assignment.
 */
function receivedOrder(): LabOrder
{
    return LabOrder::factory()->create(['status' => LabOrder::STATUS_RECEIVED]);
}

/**
 * The shared parent Branch that Lab operational-analytics fixtures belong to.
 *
 * CICD-FIX-4 — those fixtures used to hardcode `branch_id => 1`. Both drivers
 * declare AND enforce `trx_lab_orders_branch_id_foreign`, so this was never a
 * missing-constraint difference; it was a surrogate-id assumption:
 *
 *   LabOrder::factory() -> Doctor::factory() -> Branch::factory()
 *
 * creates a branch as a side effect. Under SQLite each test runs in a
 * transaction that is rolled back, so rowids restart and that incidental branch
 * lands on id 1 — making `branch_id => 1` resolve by accident. PostgreSQL does
 * not roll sequences back, so from the second test onward the branch is id 2,
 * 3, ... and id 1 no longer exists:
 * `Key (branch_id)=(1) is not present in table "mst_branches"`.
 *
 * So this returns a branch the fixture owns explicitly, resolved by code rather
 * than memoised in a `static` so it stays valid after RefreshDatabase rolls back
 * between tests, and so every default-scoped order inside one test still shares
 * ONE branch. The id is whatever the database assigns; no test may depend on it
 * being 1.
 */
function labOpsBranch(): Branch
{
    return Branch::query()->firstWhere('code', 'LABOPS')
        ?? Branch::factory()->create(['code' => 'LABOPS', 'is_active' => true]);
}

/**
 * The shared actor that Lab operational-analytics fixtures attribute writes to.
 *
 * CICD-FIX-4 — `trx_lab_order_status_logs.changed_by`,
 * `trx_lab_orders.created_by`, `trx_lab_model_analyses.analyzed_by` and
 * `trx_lab_external_dispatches.created_by` are all NOT NULL foreign keys to
 * `users`. Hardcoding `=> 1` only worked for the same reason as the branch: in a
 * rolled-back SQLite test the first factory-made user receives id 1, whereas on
 * PostgreSQL the sequence keeps climbing across tests in the same process, so
 * id 1 no longer exists.
 */
function labOpsActor(): User
{
    return User::query()->firstWhere('email', 'lab-ops-fixture@example.test')
        ?? User::factory()->create(['email' => 'lab-ops-fixture@example.test']);
}

/**
 * Pin the reference instant a time-sensitive fixture is built from.
 *
 * FIX-LAB-ANALYTICS-MEDIAN-LATENESS-DAY-BOUNDARY-1 — a test whose expected value
 * is an elapsed duration, an age, a lateness or an SLA verdict must not read the
 * host's live wall clock, because the host decides what time of day the suite
 * runs and therefore what the fixture's duration happens to be. Freeze first,
 * then derive every fixture timestamp from `now()`, so the fixture and the
 * expectation share one authority.
 *
 * The instant is interpreted in the application timezone — the same authority
 * the code under test uses (`today()`, `Carbon::parse(...)->endOfDay()`). It is
 * deliberately not `Asia/Makassar`: `ClinicalClock` is the clinical-date
 * authority, and no non-clinical module may borrow it without evidence that its
 * own dates are clinical.
 *
 * Always pair with {@see freeTestClock()} so the frozen instant cannot leak into
 * a later test.
 */
function pinTestClock(string $instant): Carbon
{
    $frozen = Carbon::parse($instant, config('app.timezone'));
    Carbon::setTestNow($frozen);

    return $frozen;
}

/**
 * Release a pinned clock. Safe to call when nothing was pinned.
 */
function freeTestClock(): void
{
    Carbon::setTestNow();
}

/**
 * Assign a technician to an order through the real service (management actor).
 */
function assignOrder(LabOrder $order, ?Technician $technician = null, ?User $actor = null): LabOrderAssignment
{
    // Assignment targets must be eligible (active user + Technician role).
    $technician = $technician ?? Technician::factory()->assignable()->create();
    $actor = $actor ?? superAdmin();

    return app(AssignmentService::class)->assign($order->refresh(), $technician->id, 'assigned in test', $actor);
}

/**
 * Move an order to IN_PRODUCTION (assign + start) and return [order, assignment].
 *
 * @return array{0: LabOrder, 1: LabOrderAssignment}
 */
function orderInProduction(?Technician $technician = null): array
{
    $order = receivedOrder();
    $assignment = assignOrder($order, $technician);
    app(ProductionWorkflowService::class)->startWork($order->refresh(), 'start', superAdmin());

    return [$order->refresh(), $assignment->refresh()];
}

/**
 * A user with a linked technician profile (for ownership tests).
 *
 * @param  array<int, string>  $permissions
 * @return array{0: User, 1: Technician}
 */
function technicianActor(array $permissions): array
{
    $user = User::factory()->create();
    $user->givePermissionTo($permissions);
    Role::findOrCreate(TechnicianAssignmentEligibility::ROLE, 'web');
    $user->assignRole(TechnicianAssignmentEligibility::ROLE);
    $technician = Technician::factory()->create(['user_id' => $user->id]);

    return [$user, $technician];
}

/**
 * A Lab Order in QC_PENDING status, ready for QC review.
 */
function qcPendingOrder(): LabOrder
{
    return LabOrder::factory()->create(['status' => LabOrder::STATUS_QC_PENDING]);
}

/**
 * Start a QC review (creates the default checklist) and return it.
 */
function startQcReview(LabOrder $order, ?User $actor = null): QualityControl
{
    return app(QualityControlService::class)->start($order->refresh(), 'review', $actor ?? superAdmin());
}

/**
 * Build a valid StoreLabOrderRequest payload, creating the required master data.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function labOrderPayload(array $overrides = []): array
{
    $clinic = Clinic::factory()->create();
    $doctor = Doctor::factory()->create(['clinic_id' => $clinic->id]);
    $patient = Patient::factory()->create(['clinic_id' => $clinic->id, 'doctor_id' => $doctor->id]);
    $service = LabService::factory()->create();

    return array_merge([
        'clinic_id' => $clinic->id,
        'doctor_id' => $doctor->id,
        'patient_id' => $patient->id,
        'order_date' => now()->toDateString(),
        'due_date' => now()->addDays(5)->toDateString(),
        'priority' => 'NORMAL',
        'notes' => 'Test order',
        'items' => [
            ['lab_service_id' => $service->id, 'tooth_number' => '11', 'quantity' => 2, 'unit_price' => 1000000],
        ],
    ], $overrides);
}

/**
 * A user with the Super Admin role (bypasses every gate).
 */
function superAdmin(): User
{
    return User::factory()->create()->assignRole('Super Admin');
}

/**
 * A user granted only the given permission names (no Super Admin bypass).
 *
 * @param  array<int, string>  $permissions
 */
function userWith(array $permissions): User
{
    $user = User::factory()->create();
    $user->givePermissionTo($permissions);

    return $user;
}

/**
 * DMS-RME-COMPREHENSIVE-CLOSURE-1 / memo M4.1 (rule 244 §4, plan default 4) —
 * committing a legacy patient CSV batch needs the paper-card permission; the
 * service refuses an anonymous or unpermitted committer. This is the id of a
 * fresh account holding `manage patients` and that permission (created when a
 * suite did not seed access control).
 */
function legacyPatientCommitterId(): int
{
    $permissions = ['manage patients', 'register_patient_paper_card_rm'];

    foreach ($permissions as $name) {
        Permission::findOrCreate($name, 'web');
    }

    return (int) userWith($permissions)->id;
}

/**
 * DMS-RME-COMPREHENSIVE-CLOSURE-1 / memo M4.2 (rule 244 §5, PR-4) — the core
 * fields a NEW patient registration requires on both forms (Master Data →
 * Tambah Pasien and Kunjungan → Pasien Baru): gender, place and date of birth,
 * phone (or WhatsApp), address and occupation. Suites that register a patient
 * merge these into their payload; a suite's own values win (`$overrides`, or
 * keys the suite sets after the merge).
 *
 * Synthetic values only. Each call gets its own phone number and birth date,
 * so two fixtures registered in one test are never a "strong duplicate" of
 * each other (PatientRegistrationDuplicateCheck matches a similar name with
 * the same phone or birth date).
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function newPatientCoreFields(array $overrides = []): array
{
    static $sequence = 0;
    $sequence++;

    return array_merge([
        'gender' => 'Female',
        'place_of_birth' => 'Makassar',
        'date_of_birth' => Carbon::create(1950, 1, 1)->addDays($sequence % 20000)->toDateString(),
        'phone' => '0819'.str_pad((string) $sequence, 8, '0', STR_PAD_LEFT),
        'address' => 'Jl. Uji Coba No. '.$sequence,
        'occupation' => 'Karyawan',
    ], $overrides);
}

/**
 * DMS-RME-REVISION-PROGRAM-8B / D7 — a clinical prescription author.
 *
 * Prescription authoring is an allowlist of clinical roles
 * (PrescriptionAuthoringAuthority::AUTHORING_ROLES), so the role-less
 * permission fixture `userWith([...manage_clinic_visits])` is now refused, as a
 * runtime role holding that permission would be. Suites that need "an account
 * that may write a prescription" take this instead. Supervisor RME is used
 * because it is a clinical role that is neither context-bound nor doctor-scoped,
 * which is exactly what the role-less fixture used to stand for. Created if the
 * suite did not seed the roles, so the helper never depends on the seeder.
 *
 * @param  array<int, string>  $permissions
 */
function rmeClinicalAuthor(array $permissions = ['view_clinic_visits', 'manage_clinic_visits']): User
{
    $user = userWith($permissions);
    $user->assignRole(Role::findOrCreate('Supervisor RME', 'web'));

    return $user->fresh();
}

/**
 * DMS-RME-REVISION-PROGRAM-8C (rule 228 §5) — a READ-ONLY clinical-document
 * viewer. Cross-branch clinical-document read is an allowlist of roles
 * (`RmeWorkingBranchScope::CROSS_BRANCH_DOCUMENT_READ_ROLES`), so the role-less
 * `userWith(['view_clinic_visits'])` fixture now reads no clinical document, as
 * an unclassified production account would. This fixture carries Owner — the
 * allowlisted role with no clinic-visit write permission — so a test about a
 * reader who must NOT edit keeps its meaning.
 */
function rmeClinicalReader(array $permissions = ['view_clinic_visits']): User
{
    $user = userWith($permissions);
    $user->assignRole(Role::findOrCreate('Owner', 'web'));

    return $user->fresh();
}

/**
 * A user assigned to a seeded role (no Super Admin bypass).
 */
function userInRole(string $role): User
{
    return User::factory()->create()->assignRole($role);
}

/**
 * FIX-LEGACY-RME-ROUTINE-OPS-1 — staff both legacy RME separation-of-duties
 * pairs with distinct accounts.
 *
 * Mirrors the real production topology rather than inventing one: a governance
 * account that registers batches, a branch intake operator that files
 * documents, and a separate checker that both certifies documents and approves
 * batches. Three accounts, and no account holds both halves of either pair.
 *
 * Needed because readiness now verifies that the enforced SOD rules can
 * actually be performed. A suite with no accounts at all is a deployment where
 * nobody can approve anything, and it is now reported as such.
 *
 * @return array{manager: User, maker: User, checker: User}
 */
function legacyRmeStaffSeparationOfDuties(): array
{
    return [
        'manager' => userWith(['manage_legacy_rme_migration_operations', 'view_legacy_rme_migration_operations']),
        'maker' => userWith(['create_legacy_rme_imports', 'view_legacy_rme_imports']),
        'checker' => userWith([
            'approve_legacy_rme_migration_wave',
            'publish_legacy_rme_imports',
            'review_legacy_rme_imports',
            'view_legacy_rme_migration_operations',
        ]),
    ];
}

function validPodSignatureData(): string
{
    return 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAoAAAAKCAYAAACNMs+9AAAAFUlEQVR42mNk+M9Qz0AEYBxVSF+FABJADveWkH6oAAAAAElFTkSuQmCC';
}

function podPayload(array $overrides = []): array
{
    return array_merge([
        'receiver_name' => 'Budi Santoso',
        'received_at' => now()->format('Y-m-d H:i:s'),
        'receiver_signature_data' => validPodSignatureData(),
    ], $overrides);
}

function inventoryQuickActionsPanelHtml(string $html): string
{
    if (! preg_match('/data-testid="inventory-quick-actions"[\s\S]*?<\/section>/', $html, $matches)) {
        return '';
    }

    return $matches[0];
}

if (! function_exists('createReportStockRow')) {
    /**
     * Seed a branch-scoped product/location with one ledger movement for inventory report tests.
     *
     * @param  array<string, mixed>  $overrides
     * @return array{0: Product, 1: InventoryLocation, 2: ProductCategory, 3: ProductUnit}
     */
    function createReportStockRow(Branch $branch, array $overrides = []): array
    {
        $category = isset($overrides['category_id'])
            ? ProductCategory::findOrFail($overrides['category_id'])
            : ProductCategory::factory()->create([
                'branch_id' => $branch->id,
                'name' => $overrides['category_name'] ?? 'Report Category',
            ]);
        $productCode = $overrides['product_code'] ?? 'RPT-'.fake()->unique()->numerify('###');
        $unit = ProductUnit::factory()->create([
            'name' => $overrides['unit_name'] ?? 'Report Unit',
            'symbol' => $overrides['unit_symbol'] ?? strtolower(str_replace('-', '', $productCode)),
        ]);
        $product = Product::factory()->create([
            'branch_id' => $branch->id,
            'product_category_id' => $category->id,
            'product_unit_id' => $unit->id,
            'code' => $productCode,
            'name' => $overrides['product_name'] ?? 'Report Product '.$productCode,
            'minimum_stock' => $overrides['minimum_stock'] ?? 1,
            'average_cost' => $overrides['average_cost'] ?? 100,
        ]);
        $location = isset($overrides['location_id'])
            ? InventoryLocation::findOrFail($overrides['location_id'])
            : InventoryLocation::factory()->create([
                'branch_id' => $branch->id,
                'name' => $overrides['location_name'] ?? 'Report Room '.$productCode,
            ]);

        createReportMovement(
            $branch,
            $product,
            $location,
            $overrides['quantity_in'] ?? 5,
            $overrides['quantity_out'] ?? 0,
            $overrides['movement_date'] ?? '2026-06-06',
            $overrides,
        );

        return [$product, $location, $category, $unit];
    }
}

if (! function_exists('createReportMovement')) {
    /**
     * @param  array<string, mixed>  $overrides
     */
    function createReportMovement(
        Branch $branch,
        Product $product,
        InventoryLocation $location,
        float|int $quantityIn,
        float|int $quantityOut,
        string $movementDate = '2026-06-06',
        array $overrides = [],
    ): InventoryMovement {
        return InventoryMovement::factory()->create([
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'inventory_location_id' => $location->id,
            'supplier_id' => null,
            'movement_type' => $overrides['movement_type'] ?? ($quantityOut > 0 ? InventoryMovement::TYPE_ADJUSTMENT_OUT : InventoryMovement::TYPE_OPENING),
            'movement_date' => $movementDate,
            'quantity_in' => $quantityIn,
            'quantity_out' => $quantityOut,
            'reference_type' => $overrides['reference_type'] ?? null,
            'reference_id' => $overrides['reference_id'] ?? null,
            'notes' => $overrides['notes'] ?? null,
            'created_by' => isset($overrides['creator_name'])
                ? User::factory()->create(['name' => $overrides['creator_name']])->id
                : ($overrides['created_by'] ?? null),
        ]);
    }
}

if (! function_exists('reportPanelHtml')) {
    function reportPanelHtml(string $html, string $panel): string
    {
        if (! preg_match('/<section[^>]*data-report-panel="'.preg_quote($panel, '/').'"[\s\S]*?<\/section>/', $html, $matches)) {
            return '';
        }

        return $matches[0];
    }
}

if (! function_exists('currentStockReportSectionHtml')) {
    function currentStockReportSectionHtml(string $html): string
    {
        return reportPanelHtml($html, 'current-stock');
    }
}

if (! function_exists('stockCardReportSectionHtml')) {
    function stockCardReportSectionHtml(string $html): string
    {
        return reportPanelHtml($html, 'stock-card');
    }
}

if (! function_exists('lowStockReportSectionHtml')) {
    function lowStockReportSectionHtml(string $html): string
    {
        return reportPanelHtml($html, 'low-stock');
    }
}

if (! function_exists('stockMutationReportSectionHtml')) {
    function stockMutationReportSectionHtml(string $html): string
    {
        return reportPanelHtml($html, 'mutation');
    }
}

if (! function_exists('inventoryValuationReportSectionHtml')) {
    function inventoryValuationReportSectionHtml(string $html): string
    {
        return reportPanelHtml($html, 'valuation');
    }
}

if (! function_exists('roomStockReportSectionHtml')) {
    function roomStockReportSectionHtml(string $html): string
    {
        return reportPanelHtml($html, 'room-stock');
    }
}

/**
 * Sprint 66.1.1 — doctor user with linked master record and online context.
 */
function doctorWithOnlineContext(?Branch $branch = null): User
{
    $branch ??= Branch::factory()->create([
        'is_active' => true,
        'is_rme_enabled' => true,
    ]);

    $doctor = Doctor::factory()->withAllowedBranches([$branch])->create();

    return rmeMakeDoctorOnline($doctor, $branch);
}

/**
 * Sprint 66.0 — mark a doctor master record as online in an RME branch.
 */
function rmeMakeDoctorOnline(
    Doctor $doctor,
    Branch $branch,
    ?ClinicRoom $room = null,
    ?User $user = null,
): User {
    $user ??= $doctor->user_id ? User::query()->find($doctor->user_id) : null;
    $user ??= User::factory()->create();
    $doctor->update(['user_id' => $user->id]);

    $doctor->branches()->syncWithoutDetaching([(int) $branch->id]);

    if (! $user->hasRole('Doctor')) {
        $user->assignRole('Doctor');
    }

    $room ??= ClinicRoom::factory()->create([
        'branch_id' => $branch->id,
        'status' => ClinicRoom::STATUS_ACTIVE,
    ]);

    app(UserOnlineContextService::class)
        ->startDoctorSession($user, (int) $branch->id, (int) $room->id);

    return $user;
}

/**
 * DMS-RME-REVISION-PROGRAM-8C (rule 228 §12) — the one account that may SIGN the
 * visit's prescription: the account linked to the visit's own doctor, put online
 * in the visit's own room (rule 228 §1 binds an active visit to the doctor's live
 * room, so a signer in another room would be refused for the wrong reason). Use
 * it wherever a test needs the doctor-signature canvas written; any other author
 * writes the R/ content only.
 */
function rmePrescriptionSigner(ClinicVisit $visit): User
{
    $visit->loadMissing(['doctor', 'branch', 'clinicRoom']);

    return rmeMakeDoctorOnline($visit->doctor, $visit->branch, $visit->clinicRoom)->fresh();
}

/**
 * Sprint 66.0 — activate admin klinik branch context for a user.
 */
function rmeMakeAdminClinicActive(User $user, Branch $branch): void
{
    if (! $user->hasRole('Admin Klinik')) {
        $user->assignRole('Admin Klinik');
    }

    app(UserOnlineContextService::class)
        ->startAdminClinicSession($user, (int) $branch->id);
}

/**
 * RME-BRANCH-SUN4 — activate a Perawat branch-only online context through the
 * real service (same canonical mechanism as Admin Klinik).
 */
function rmeMakePerawatActive(User $user, Branch $branch): void
{
    if (! $user->hasRole('Perawat')) {
        $user->assignRole('Perawat');
    }

    app(UserOnlineContextService::class)
        ->startPerawatSession($user, (int) $branch->id);
}

/**
 * FIX-CLINIC-OPS-BRANCH-CONTEXT-WA-1 (FIX-06) — the clinic's own calendar day.
 *
 * visit_date is a clinical calendar date, so fixtures must use the same
 * Asia/Makassar day production stamps. A raw today() is UTC and drifts from the
 * clinic's day for eight hours of every day.
 */
function clinicalToday(): Carbon
{
    return Carbon::parse(app(ClinicalClock::class)->todayString());
}

/**
 * FIX-CLINIC-OPS-BRANCH-CONTEXT-WA-1 (FIX-03) — activate a Kasir branch-only
 * online context through the real service (same canonical mechanism as Admin
 * Klinik and Perawat).
 */
function rmeMakeKasirActive(User $user, Branch $branch): void
{
    if (! $user->hasRole('Kasir')) {
        $user->assignRole('Kasir');
    }

    app(UserOnlineContextService::class)
        ->startKasirSession($user, (int) $branch->id);
}

/**
 * DAENGTISIAMS-SUNU-FINAL-RELEASE-CANDIDATE-1 / D2 — activate a Front Office
 * online context.
 *
 * Deliberately NOT `rmeMakeAdminClinicActive()`: that helper force-assigns the
 * legacy `Admin Klinik` role, and a Front Office user who also holds it is a
 * DIFFERENT user — six menu guards key on that exact role name, so the fixture
 * would hide the cashier screens from the very role created to work them and
 * the test would be measuring the legacy role instead of the merged one.
 *
 * Front Office rides the ADMIN CLINIC session on purpose; see
 * App\Support\AccessControl\FrontOfficeRole::ADMIN_CLINIC_CONTEXT.
 */
function rmeMakeFrontOfficeActive(User $user, Branch $branch): void
{
    if (! $user->hasRole(FrontOfficeRole::NAME)) {
        $user->assignRole(FrontOfficeRole::NAME);
    }

    app(UserOnlineContextService::class)
        ->startAdminClinicSession($user, (int) $branch->id);
}

function rmeAdminClinicUser(Branch $branch): User
{
    $user = userInRole('Admin Klinik');
    rmeMakeAdminClinicActive($user, $branch);

    return $user;
}

/**
 * LAB-WORKFLOW-V2 — a real (1x1) PNG upload without requiring the GD extension.
 * getimagesizefromstring + the `image` validation rule both parse these bytes
 * natively, so evidence tests run on CLI environments without GD.
 */
function fakeEvidencePhoto(string $name = 'photo.png'): File
{
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');

    return UploadedFile::fake()->createWithContent($name, $png);
}

/**
 * LEGACY-RME-PDF-1B — a structurally valid, multi-page PDF built in pure PHP.
 *
 * Real bytes with a correct xref table, so `mimetypes:application/pdf`, the
 * `%PDF-` magic check and Poppler itself all accept it — no fixture binary is
 * committed and no clinical document is ever used in a test.
 */
function legacyRmePdfBytes(int $pages = 1, float $width = 595.276, float $height = 841.89): string
{
    $objects = [];
    $kids = [];

    for ($i = 0; $i < $pages; $i++) {
        $kids[] = (3 + $i).' 0 R';
    }

    $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
    $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.$pages.' >>';

    for ($i = 0; $i < $pages; $i++) {
        $objects[3 + $i] = sprintf(
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.4F %.4F] /Resources << >> >>',
            $width,
            $height,
        );
    }

    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offsets = [];

    foreach ($objects as $number => $body) {
        $offsets[$number] = strlen($pdf);
        $pdf .= $number." 0 obj\n".$body."\nendobj\n";
    }

    $size = count($objects) + 1;
    $xref = strlen($pdf);

    $pdf .= "xref\n0 ".$size."\n0000000000 65535 f \n";

    for ($number = 1; $number < $size; $number++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$number]);
    }

    return $pdf."trailer\n<< /Size ".$size." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
}

/**
 * LEGACY-RME-PDF-1B — an uploadable legacy PDF.
 */
function legacyRmePdfUpload(string $name = 'arsip.pdf', int $pages = 1): File
{
    return UploadedFile::fake()->createWithContent($name, legacyRmePdfBytes($pages));
}

/**
 * LEGACY-RME-PDF-1B — toggle the legacy archive feature flag in a test.
 *
 * The flag key itself contains a dot ("rme.legacy_pdf_archive"), so it is a
 * literal array key and cannot be reached by config dot-notation — the whole
 * `feature_flags.flags` array has to be rewritten, exactly as
 * FeatureFlagFoundationTest does.
 */
function legacyRmeArchiveFlag(bool $enabled): void
{
    $flags = config('feature_flags.flags', []);
    $flags['rme.legacy_pdf_archive']['default'] = $enabled;

    config()->set('feature_flags.flags', $flags);
}

/**
 * LEGACY-RME-PDF-FIX-ROLL2-1 — an RME-enabled branch identified by its business
 * code, created once per test.
 *
 * The branch CODE matters now: a legacy archive's owning branch is derived from
 * the branch-code segment of the patient's Nomor RM, so a fixture branch has to
 * be reachable by that code.
 */
function legacyRmeBranch(string $code = 'TLK1', string $name = 'Cabang Telkomas'): Branch
{
    $branch = Branch::withTrashed()->firstOrNew(['code' => $code]);

    $branch->forceFill([
        'name' => $branch->exists ? $branch->name : $name,
        'is_active' => true,
        'is_rme_enabled' => true,
        'deleted_at' => null,
    ])->save();

    // LEGACY-RME-PDF-ROLL-3 — a fixture branch is also ADMITTED to the running
    // migration wave, mirroring production, where an operator admits exactly
    // the branch they are about to migrate.
    //
    // Admission enforcement deliberately stays ON for the whole suite: the
    // alternative (disabling the gate in phpunit.xml) would leave every
    // ingestion test silently bypassing it, which is how ROLL-2 shipped an
    // advisory pilot scope in the first place. Tests that need a DENIAL clear
    // or rewrite the allowlist explicitly via legacyRmeAdmittedBranches().
    legacyRmeAdmitBranch($code);

    // LEGACY-RME-PDF-ROLL-4 — and the branch is ENROLLED in a running
    // operational wave, for the same reason: the operations layer is enforced
    // for the whole suite, so a test that ingests has to satisfy it exactly as
    // production does. Tests that need a ROLL-4 denial pause the wave, drain the
    // branch or withhold the operator assignment explicitly.
    legacyRmeMigrationWave([$code]);

    return $branch->refresh();
}

/**
 * LEGACY-RME-PDF-ROLL-4 — declare and register the running migration wave.
 *
 * Mirrors what an operator does on a real deployment: config declares the wave
 * label and the approval, and a matching wave row is registered, approved,
 * activated and its branches enrolled. Idempotent, so several fixture branches
 * can join the same wave.
 *
 * The wave row MIRRORS config rather than replacing it — the binding check
 * compares the two, so the fixture has to keep them in step just as production
 * must.
 *
 * @param  list<string>  $branchCodes
 */
function legacyRmeMigrationWave(array $branchCodes, string $waveCode = 'TEST-WAVE'): LegacyRmeMigrationWave
{
    $waveCode = strtoupper(trim($waveCode));
    config()->set('legacy_rme_rollout.admission.wave', $waveCode);

    $codes = array_values(array_unique(array_map(
        static fn (string $code): string => strtoupper(trim($code)),
        $branchCodes,
    )));

    /** @var LegacyRmeMigrationWave $wave */
    $wave = LegacyRmeMigrationWave::query()->firstOrNew(['code' => $waveCode]);

    $wave->forceFill([
        'name' => $wave->exists ? $wave->name : 'Gelombang Uji',
        // Only a NEW wave starts ACTIVE. An existing one keeps whatever status
        // the test put it in: this helper runs again on every
        // legacyRmeArchivablePatient() call, and resetting the status here would
        // silently undo the pause or drain the test is asserting on.
        'status' => $wave->exists ? $wave->status : LegacyRmeWaveStatus::ACTIVE,
        'approval_reference' => (string) config('legacy_rme_rollout.admission.approval_reference', ''),
        'approved_branch_codes' => (array) config('legacy_rme_rollout.admission.approved_branch_codes', []),
        'activated_at' => $wave->activated_at ?? now(),
    ])->save();

    foreach ($codes as $code) {
        $branch = Branch::query()->where('code', $code)->first();

        if ($branch === null) {
            continue;
        }

        /** @var LegacyRmeWaveBranch $enrollment */
        $enrollment = LegacyRmeWaveBranch::query()->firstOrNew([
            'wave_id' => $wave->getKey(),
            'branch_id' => $branch->getKey(),
        ]);

        $enrollment->forceFill([
            'branch_code' => $code,
            'status' => $enrollment->exists ? $enrollment->status : LegacyRmeWaveBranchStatus::ACTIVE,
        ])->save();
    }

    return $wave->refresh();
}

/**
 * LEGACY-RME-PDF-ROLL-4 — assign a user as a migration operator for a branch.
 *
 * ROLL-4 requires an explicit assignment on top of the permission, with no
 * exemption for Super Admin: `Gate::before` grants permissions, and being
 * assigned to a clinic's archive is a domain invariant rather than a permission.
 * Tests that ingest therefore assign their actor, exactly as an operator would
 * be assigned on a real wave.
 */
function legacyRmeAssignOperator(User $user, string $branchCode = 'TLK1', string $waveCode = 'TEST-WAVE'): void
{
    $wave = LegacyRmeMigrationWave::query()->where('code', strtoupper(trim($waveCode)))->first();
    $branch = Branch::query()->where('code', strtoupper(trim($branchCode)))->first();

    if ($wave === null || $branch === null) {
        return;
    }

    /** @var LegacyRmeWaveBranch|null $enrollment */
    $enrollment = LegacyRmeWaveBranch::query()
        ->where('wave_id', $wave->getKey())
        ->where('branch_id', $branch->getKey())
        ->first();

    if ($enrollment === null) {
        return;
    }

    LegacyRmeWaveOperator::query()->updateOrCreate(
        [
            'wave_id' => $wave->getKey(),
            'user_id' => $user->getKey(),
            'branch_id' => $branch->getKey(),
        ],
        [
            'branch_code' => $enrollment->branch_code,
            'assigned_at' => now(),
            'revoked_at' => null,
        ],
    );
}

/**
 * LEGACY-RME-PDF-ROLL-4 — an actor that is BOTH permitted and assigned.
 *
 * The common case for an ingestion test: the ROLL-4 layer requires a permission
 * AND an assignment, so a fixture that supplies only one of them is testing a
 * denial by accident.
 */
function legacyRmeOperator(User $user, string $branchCode = 'TLK1'): User
{
    legacyRmeAssignOperator($user, $branchCode);

    return $user;
}

/**
 * LEGACY-RME-PDF-ROLL-3 — add one branch code to the admission allowlist.
 */
function legacyRmeAdmitBranch(string $code): void
{
    $admitted = (array) config('legacy_rme_rollout.admission.admitted_branch_codes', []);
    $admitted[] = strtoupper(trim($code));

    config()->set(
        'legacy_rme_rollout.admission.admitted_branch_codes',
        array_values(array_unique(array_filter($admitted))),
    );

    // ROLL-3 corrective: an admitted set is only authorized when the wave
    // carries its own approval covering it, so a fixture that admits a branch
    // approves it too. Denial tests override this explicitly.
    legacyRmeApproveWave(
        (string) (config('legacy_rme_rollout.admission.approval_reference') ?: 'TEST-WAVE-APPROVAL'),
        (array) config('legacy_rme_rollout.admission.admitted_branch_codes', []),
    );
}

/**
 * LEGACY-RME-PDF-ROLL-3 — record the current wave's approval.
 *
 * @param  list<string>  $codes  the exact branch set the approval covers
 */
function legacyRmeApproveWave(string $reference, array $codes): void
{
    config()->set('legacy_rme_rollout.admission.approval_reference', $reference);
    config()->set(
        'legacy_rme_rollout.admission.approved_branch_codes',
        array_values(array_unique(array_map(
            static fn (string $code): string => strtoupper(trim($code)),
            $codes,
        ))),
    );
}

/**
 * LEGACY-RME-PDF-ROLL-3 — set the admission allowlist to exactly these codes.
 *
 * Pass an empty array to prove the fail-closed default: capability on, no
 * branch admitted, nothing may be ingested anywhere.
 *
 * @param  list<string>  $codes
 */
function legacyRmeAdmittedBranches(array $codes): void
{
    config()->set(
        'legacy_rme_rollout.admission.admitted_branch_codes',
        array_values(array_unique(array_map(
            static fn (string $code): string => strtoupper(trim($code)),
            $codes,
        ))),
    );
}

/**
 * LEGACY-RME-PDF-FIX-ROLL2-1 — a patient whose Nomor RM is in the CANONICAL
 * format the archive resolves a branch from.
 *
 * PatientFactory's default (`MRN-XXXXXXXX`) is a generic placeholder and is
 * deliberately left alone — other suites pin it. Real patients, however, carry
 * `DG-{KODE_CABANG}-{TAHUN}-{NOMOR}` (the pilot's own patient is
 * `DG-TLK1-2024-9985`; the same patient was issued `DG-TKM1-2024-9985` under
 * Cabang Telkomas' deprecated branch code, which the alias policy still
 * resolves), and that is what the legacy archive reads to decide
 * which branch owns the document. A fixture that used the placeholder would be
 * testing a patient shape production does not have.
 *
 * LEGACY-RME-PDF-HISTORY-1A — the birth date is PINNED, and that is not
 * cosmetic. PatientFactory defaults it to
 * `fake()->dateTimeBetween('-80 years', '-5 years')`, so roughly 3.7% of
 * generated patients were born AFTER the hardcoded legacy dates these suites
 * use (most commonly `2019-04-02`). The 1A rule "patient birth date <= legacy
 * date" then correctly refused the upload and the test failed — with a real
 * ~28% chance per run in LegacyRmeBranchAdmissionTest alone, which is exactly
 * how it surfaced: a red NSF-R011 critical gate on a change that touched
 * neither the date rules nor this fixture.
 *
 * 1990-01-01 is early enough for every legacy date in these suites and matches
 * what the majority of call sites already pass explicitly. A caller that cares
 * about the birth date still wins: PHP's `+` keeps the LEFT operand, so an
 * explicit `date_of_birth` (including an explicit `null`, which exercises the
 * "no recorded birth date" path) overrides this default.
 */
function legacyRmeArchivablePatient(array $attributes = [], string $branchCode = 'TLK1'): Patient
{
    $branch = legacyRmeBranch($branchCode);

    static $sequence = 0;
    $sequence++;

    return Patient::factory()->create($attributes + [
        'branch_id' => $branch->id,
        'medical_record_number' => sprintf('DG-%s-2024-%04d', $branchCode, $sequence),
        'date_of_birth' => '1990-01-01',
    ]);
}

/**
 * LEGACY-RME-PDF-1B — give a patient a NATIVE RME encounter, which is what the
 * 1A date rules compare a legacy date against.
 */
function legacyRmeNativeVisit(Patient $patient, string $visitDate): ClinicVisit
{
    $visit = ClinicVisit::factory()->create([
        'patient_id' => $patient->id,
        'visit_date' => $visitDate,
    ]);

    MedicalRecord::factory()->create([
        'clinic_visit_id' => $visit->id,
        'branch_id' => $visit->branch_id,
        'patient_id' => $visit->patient_id,
        'doctor_id' => $visit->doctor_id,
    ]);

    return $visit;
}

/**
 * FIX-RME-EXAM-CONSENT-ODONTOGRAM-HISTORY-3 / CORRECTIVE-02 — make a visit a
 * legitimate, consented, ACTIVE encounter.
 *
 * Current-RME authoring now requires POSITIVE authority: the patient must have an
 * `in_progress` examination with a signed consent. `rmeSignedConsentFor()` alone is
 * no longer enough for a fixture that intends to WRITE a record, because a consent
 * on a queued or finished visit authorises nothing.
 *
 * Tests about medical-record mechanics should use this; tests about the gate
 * itself must build the state explicitly so the rules stay under test.
 */
function rmeActiveConsentedEncounter(ClinicVisit $visit): ClinicVisit
{
    // One patient is examined once at a time. The gate fails closed on two
    // concurrent in_progress visits (a second encounter's consent must never
    // authorise writes attributed to the first), so a fixture that opens a new
    // encounter closes any earlier one, exactly as the clinic would.
    ClinicVisit::query()
        ->where('patient_id', $visit->patient_id)
        ->where('id', '!=', $visit->id)
        ->where('status', ClinicVisit::STATUS_IN_PROGRESS)
        ->update(['status' => ClinicVisit::STATUS_COMPLETED]);

    if ($visit->status !== ClinicVisit::STATUS_IN_PROGRESS) {
        $visit->forceFill(['status' => ClinicVisit::STATUS_IN_PROGRESS])->save();
        $visit->refresh();
    }

    rmeSignedConsentFor($visit);

    return $visit;
}

/**
 * FIX-RME-EXAM-CONSENT-ODONTOGRAM-HISTORY-3 / CORRECTIVE-03 — a visit that is a
 * legitimate, consented, ACTIVE encounter and is therefore a writable odontogram
 * workspace.
 *
 * The active odontogram is now gated exactly like the RME beside it, so a fixture
 * that intends to CHART something must build the state the clinic would: the
 * doctor started the examination and the patient signed. Tests about the GATE
 * itself must still build their state explicitly, so the rules stay under test.
 *
 * @param  array<string, mixed>  $attributes
 */
function rmeConsentedOdontogramVisit(array $attributes = []): ClinicVisit
{
    return rmeActiveConsentedEncounter(
        ClinicVisit::factory()->create($attributes + ['status' => ClinicVisit::STATUS_IN_PROGRESS]),
    );
}

/**
 * ACTIVATION-RME-INVOICE-CORRECTION-PREPAYMENT-1 (rule 191) — a payment payload as
 * a payment page rendered RIGHT NOW would submit it.
 *
 * Every RME payment must now declare, per invoice it settles, the
 * `correction_version` the cashier saw (`invoice_versions[<id>] = <version>`);
 * the payment service refuses one that is missing or no longer current. A page
 * rendered now shows the CURRENT version of the paid invoice and of the patient's
 * other invoices it may list, so this adds exactly that — read from the database
 * at call time.
 *
 * For tests whose subject is payment mechanics, not version binding. A test about
 * a STALE form must build `invoice_versions` explicitly (an explicit key is never
 * overwritten here) — see RmeInvoiceCorrectionPaymentVersionBindingTest.
 *
 * FIX-RME-PAYMENT-SUBMISSION-IDEMPOTENCY-1 (rule 205) — a page rendered now also
 * carries a fresh, server-issued `payment_intent` and declares the `payment_plan`
 * and `invoice_balances` it displays. Each is added only when the caller did not
 * set it, so a test about a stale or replayed form builds that field explicitly.
 * A form built ONCE and submitted twice is, deliberately, the SAME form: its second
 * submission is a replay, not a second payment. Build a fresh form per payment.
 *
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function rmeFreshPaymentForm(RmeInvoice $invoice, array $data): array
{
    if (! array_key_exists('invoice_versions', $data)) {
        $data['invoice_versions'] = RmeInvoice::query()
            ->where('patient_id', $invoice->patient_id)
            ->pluck('correction_version', 'id')
            ->map(fn ($version) => (int) $version)
            ->all();
    }

    return rmeDeclaredPaymentForm($invoice, $data);
}

/**
 * Rule 205 — add ONLY what rule 205 makes a rendered page carry: a fresh,
 * server-issued `payment_intent` for $invoice and the `payment_plan` and
 * `invoice_balances` the page displays now. It never adds `invoice_versions`.
 *
 * For tests whose subject is another guard (rule 191 version binding, D10, a
 * dispute hold) that build the rest of the form themselves — including a form
 * that deliberately carries NO version. Without this such a form is refused one
 * step earlier, for a missing intent, and the guard under test never runs.
 * Each field is added only when the caller did not set it.
 *
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function rmeDeclaredPaymentForm(RmeInvoice $invoice, array $data): array
{
    if (! array_key_exists(RmePaymentIntent::FIELD, $data)) {
        $data[RmePaymentIntent::FIELD] = RmePaymentIntent::issue((int) $invoice->id);
    }

    if (! array_key_exists(RmePaymentDeclaredView::PLAN_FIELD, $data) || ! array_key_exists(RmePaymentDeclaredView::BALANCES_FIELD, $data)) {
        [$plan, $balances] = rmePaymentDisplayedView($invoice, $data);
        $data += [RmePaymentDeclaredView::PLAN_FIELD => $plan, RmePaymentDeclaredView::BALANCES_FIELD => $balances];
    }

    return $data;
}

/**
 * Rule 205 — the plan and balances the payment page for $invoice displays now,
 * by the SAME rule the controller renders with (RmePaymentDeclaredView::planFor).
 *
 * @param  array<string, mixed>  $data
 * @return array{0: string, 1: array<int, string>}
 */
function rmePaymentDisplayedView(RmeInvoice $invoice, array $data = []): array
{
    $invoice = $invoice->fresh() ?? $invoice;
    $render = fn (RmeInvoice $shown) => RmePaymentDeclaredView::render($shown->remainingAmount());
    $balances = [(int) $invoice->id => $render($invoice)];

    if (($data['payment_scope'] ?? null) === RmePaymentService::PAYMENT_SCOPE_CONTROL_ONLY) {
        return [RmePaymentDeclaredView::PLAN_CONTROL_ONLY, $balances];
    }

    $carryOver = app(RmeControlReceivableService::class);
    $summary = $carryOver->getControlPayableSummary($invoice);
    $outstanding = $summary['has_carry_over']
        ? collect()
        : $carryOver->getVisitPayableSummary($invoice)['outstanding_receivables'];

    foreach ([...$summary['carry_over_invoices']->all(), ...$outstanding->all()] as $shown) {
        $balances[(int) $shown->id] = $render($shown);
    }

    return [
        RmePaymentDeclaredView::planFor((bool) $summary['has_carry_over'], $outstanding->isNotEmpty()),
        $balances,
    ];
}

/**
 * FIX-RME-CONSENT-WORKFLOW-PRINT-UX-2 / FIX-01 — give a visit a signed consent.
 *
 * RME payment now requires a signed PERSETUJUAN TINDAKAN MEDIS, so any test
 * that exercises payment mechanics (allocation, receivables, receipts, lab
 * candidates) needs one. Those tests are not testing consent, so this writes
 * the record directly rather than driving the signing UI.
 *
 * Tests that ARE about consent — timing, signature evidence, authorisation,
 * branch scope — must go through RmeVisitConsentService instead, so that the
 * rules stay under test. See RmeVisitConsentGateTest.
 */
function rmeSignedConsentFor(ClinicVisit $visit): RmeVisitConsent
{
    $consent = RmeVisitConsent::factory()->create([
        'clinic_visit_id' => $visit->id,
        'branch_id' => $visit->branch_id,
        'patient_id' => $visit->patient_id,
        'doctor_id' => $visit->doctor_id,
        'patient_name_snapshot' => $visit->patient?->name ?? 'Pasien',
    ]);

    // DMS memo M1.1–M1.3 PR2 (rule 241 §2) — a "signed consent" fixture means
    // an EXECUTED one: the patient's signature AND the treating doctor's
    // countersignature, which together open clinical writing. Tests about the
    // two-signature gate build their state through the services instead
    // (RmeVisitConsentTwoSignatureGateTest, RmeOdontogramTwoSignatureGateTest).
    rmeDoctorCountersignatureFor($consent);

    return $consent;
}

/**
 * DMS memo M1.1–M1.3 PR2 (rule 241 §2) — FIXTURE: give a consent the treating
 * doctor's countersignature row directly, for tests whose subject is not the
 * countersignature (it writes no image object and no audit row). The doctor is
 * the consent's own; its linked account signs, else a fresh account stands in.
 * Tests about the countersignature itself use
 * RmeVisitConsentService::countersign() (RmeVisitConsentDoctorCountersignTest).
 */
function rmeDoctorCountersignatureFor(RmeVisitConsent $consent): RmeVisitConsentDoctorSignature
{
    $doctor = $consent->doctor_id !== null ? Doctor::query()->find($consent->doctor_id) : null;
    $doctor ??= Doctor::factory()->create();

    return RmeVisitConsentDoctorSignature::query()->create([
        'rme_visit_consent_id' => $consent->id,
        'doctor_id' => $doctor->id,
        // The doctor's own account; else any account already on the consent;
        // only then a fresh one (concurrency suites clean users by watermark).
        'signed_by' => $doctor->user_id ?? $consent->signed_by ?? User::factory()->create()->id,
        'signature_path' => 'rme-consents/'.$consent->consent_number.'/doctor-countersign-fixture.png',
        'signature_sha256' => str_repeat('0', 64),
        'signed_at' => $consent->signed_at,
    ]);
}

/**
 * FIX-RME-CONSENT-WORKFLOW-PRINT-UX-2 — shared PDF inspection helpers.
 *
 * These reuse Poppler (`pdfinfo` / `pdftotext`), which is already a required,
 * CI-verified dependency of this repository (LEGACY-RME-PDF-1B installs and
 * verifies it in the critical gate). Nothing new is introduced: the print
 * contracts in this sprint are proven against real renderer output rather than
 * against CSS or template strings.
 */
function popplerBinary(string $binary): string
{
    return (string) config('legacy_rme.processing.'.$binary.'_binary', $binary);
}

function pdfToolAvailable(string $binary): bool
{
    $which = @shell_exec('command -v '.escapeshellarg(popplerBinary($binary)).' 2>/dev/null');

    return is_string($which) && trim($which) !== '';
}

function pdfToTextAvailable(): bool
{
    return pdfToolAvailable('pdftotext');
}

function pdfInfoAvailable(): bool
{
    return pdfToolAvailable('pdfinfo');
}

// ---------------------------------------------------------------------------
// FIX-TEST-TEMPFILE-SIBLING-LEAKS-1 — ownership for DEFERRED temporary
// artifacts.
// ---------------------------------------------------------------------------

/**
 * `pdfWithTempFile` covers the SCOPED case: create, use and destroy inside a
 * single call, where a `finally` is the entire contract. It cannot cover a
 * fixture that must OUTLIVE the function which created it — a stub PATH
 * directory a child process still has to read, or an `UploadedFile` whose HTTP
 * request has not run yet. Those artifacts had no owner at all, which is why
 * 392 of them had accumulated in the temporary directory across ten prefixes.
 *
 * The registry IS the owner. Every path allocated through `tempArtifactFile()`
 * or `tempArtifactDir()` is recorded, and `releaseTempArtifacts()` removes
 * exactly the recorded paths. Never a glob, never a prefix sweep: a concurrent
 * test process's artifacts and the historical orphans of earlier runs are
 * untouched by construction, not by luck.
 *
 * The drain is wired into the global `afterEach` at the top of this file, so a
 * call site cannot forget it, and it runs on the failing path as well as the
 * passing one — which is precisely where the explicit per-test cleanup calls
 * that already existed were being skipped.
 *
 * Pinned by tests/Feature/Cicd/TempFileSiblingLeakContractTest.php.
 *
 * @param  string|null  $add  path to record, or null to only read
 * @param  bool  $clear  true to empty the registry and return what it held
 * @return array<string, string>
 */
function tempArtifactStore(?string $add = null, bool $clear = false): array
{
    static $paths = [];

    if ($clear) {
        $held = $paths;
        $paths = [];

        return $held;
    }

    if ($add !== null) {
        $paths[$add] = $add;
    }

    return $paths;
}

/**
 * One atomically allocated temporary FILE, owned by the registry.
 *
 * The allocation `tempnam()` returns IS the artifact. No suffix is derived
 * from it: deriving one would make the caller the owner of two paths while
 * cleaning a single one, which is the exact defect FIX-PDF-TEMPFILE-LEAK-1
 * closed for `dms-pdf-` and this sprint closes for its siblings. The 0600 mode
 * `tempnam()` assigns is kept for the same reason.
 */
function tempArtifactFile(string $prefix): string
{
    $path = tempnam(sys_get_temp_dir(), $prefix);

    if ($path === false) {
        throw new RuntimeException("could not allocate a temporary file for prefix: {$prefix}");
    }

    tempArtifactStore($path);

    return $path;
}

/**
 * One atomically allocated temporary DIRECTORY, owned by the registry.
 *
 * `mkdir()` is the atomic primitive here: it fails rather than silently
 * reusing an existing path, so a collision is loud instead of shared. The name
 * carries 48 bits of CSPRNG entropy — not `uniqid()`, whose predictability
 * would reintroduce the race the atomicity is there to prevent.
 */
function tempArtifactDir(string $prefix, int $mode = 0o700): string
{
    $path = rtrim(sys_get_temp_dir(), '/').'/'.$prefix.bin2hex(random_bytes(6));

    if (! @mkdir($path, $mode)) {
        throw new RuntimeException("could not allocate a temporary directory: {$path}");
    }

    tempArtifactStore($path);

    return $path;
}

/**
 * R6-B4 / F-1 — plant a synthetic POSIX ACL for a permission test, as the test
 * user (who owns $path). $default plants a DEFAULT ACL on a directory
 * (`default:user:65534:r--`, which overrides the umask for new files); otherwise
 * an ACCESS ACL on a file (`user:65534:rw-` under `mask::r--`, which the mode
 * reports as 0640). The real setfacl is used when installed; otherwise the
 * kernel's own `system.posix_acl_*` attribute is written through python3, so a
 * host without the acl tools still exercises the no-tools paths. Returns false
 * when neither works (no tool, or a filesystem without ACLs): the caller skips.
 */
function testPlantPosixAcl(string $path, bool $default): bool
{
    if (trim((string) shell_exec('command -v setfacl 2>/dev/null')) !== '') {
        $spec = $default ? ['-d', '-m', 'u:65534:r--'] : ['-n', '-m', 'u:65534:rw-,m::r--'];
        exec(implode(' ', array_map('escapeshellarg', ['setfacl', ...$spec, $path])).' 2>/dev/null', $out, $rc);

        return $rc === 0;
    }
    if (trim((string) shell_exec('command -v python3 2>/dev/null')) === '') {
        return false;
    }
    // ACL xattr v2: (tag, perm, id); USER_OBJ 1, USER 2, GROUP_OBJ 4, MASK 0x10, OTHER 0x20.
    $python = 'import os, struct, sys
U = 0xFFFFFFFF
d = sys.argv[2] == "1"
e = [(1, 7, U), (2, 4, 65534), (4, 7, U), (0x10, 7, U), (0x20, 0, U)] if d else [(1, 6, U), (2, 6, 65534), (4, 4, U), (0x10, 4, U), (0x20, 0, U)]
os.setxattr(sys.argv[1], "system.posix_acl_" + ("default" if d else "access"), struct.pack("<I", 2) + b"".join(struct.pack("<HHI", *x) for x in e))';
    exec(implode(' ', array_map('escapeshellarg', ['python3', '-I', '-c', $python, $path, $default ? '1' : '0'])).' 2>/dev/null', $out, $rc);

    return $rc === 0;
}

/**
 * CI-PERF-02 — a fixed test storage path made unique per test PROCESS.
 *
 * Some fixtures must live under `storage/` rather than the temp root: the
 * release-evidence service refuses any directory outside `storage/`, and the
 * restore-drill and queue scanners read project-relative paths. Those suites
 * use one fixed directory per file, which is enough when a single process runs
 * the suite. Under ParaTest (`php artisan test --parallel`, `--functional`
 * included) two workers could hold that directory at once, and one worker's
 * cleanup would delete the other's evidence mid-assertion.
 *
 * This appends the worker token when one exists (`-p3`), and returns the path
 * unchanged otherwise — so a serial run uses byte-for-byte the same paths as
 * before, and its existing cleanup keeps working. Only paths under
 * `storage/framework/testing/` are accepted: this helper never renames a real
 * evidence directory.
 */
function isolatedTestStoragePath(string $relative): string
{
    $root = 'storage/framework/testing/';

    if (! str_starts_with($relative, $root) || $relative === $root || str_contains($relative, '..')) {
        throw new InvalidArgumentException("isolatedTestStoragePath() only isolates paths under {$root}: {$relative}");
    }

    $token = ParallelTesting::token();

    return ($token === false || $token === null || $token === '') ? $relative : "{$relative}-p{$token}";
}

/**
 * Remove one owned artifact, recursively, without ever following a link.
 *
 * `is_link()` is tested FIRST and on every entry. Owned fixtures deliberately
 * contain symlinks to real system binaries (`ci-bare-host-` links `/bin/bash`
 * and friends onto a stub PATH); descending through one and deleting its
 * target would destroy the host, so the link itself is unlinked and never
 * traversed.
 *
 * The path is also confined to the temporary directory. A registry entry can
 * only ever have come from the two allocators above, but confinement makes
 * "this can never delete outside /tmp" a property of the code rather than a
 * property of every future caller's discipline.
 */
function tempArtifactRemove(string $path): bool
{
    $root = rtrim(sys_get_temp_dir(), '/').'/';

    if (! str_starts_with($path, $root) || $path === $root) {
        return false;
    }

    // A symlink is removed itself, never followed. Any other non-directory — a
    // regular file, a FIFO, a socket — is unlinked too: a FIFO a test created
    // used to survive here and strand its whole directory chain in the
    // temporary directory (DMS-DEPLOY-PRIVSEP-HARDENING-1).
    if (is_link($path) || (file_exists($path) && ! is_dir($path))) {
        return @unlink($path);
    }

    if (! is_dir($path)) {
        return false;
    }

    foreach ((scandir($path) ?: []) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        tempArtifactRemove($path.'/'.$entry);
    }

    return @rmdir($path);
}

/**
 * Drain the registry: remove every recorded artifact and forget it.
 *
 * Idempotent by design — an artifact a test already cleaned up explicitly is
 * simply absent, so the existing hand-written cleanup calls remain correct and
 * this is purely the net beneath them.
 *
 * @return int artifacts that were still present and are now gone
 */
function releaseTempArtifacts(): int
{
    $removed = 0;

    foreach (tempArtifactStore(clear: true) as $path) {
        if (tempArtifactRemove($path)) {
            $removed++;
        }
    }

    return $removed;
}

/**
 * Write PDF bytes to a temp file, run a Poppler binary over it, then clean up.
 *
 * FIX-PDF-TEMPFILE-LEAK-1 — the helper owns EXACTLY ONE path, and it is the
 * one `tempnam()` created.
 *
 * `tempnam()` does not just reserve a name, it creates the file. Deriving a
 * second path from the returned one — the previous `.'.pdf'` — therefore made
 * this helper the owner of two artifacts while its `finally` cleaned only the
 * derived one, stranding a zero-byte orphan on every PDF assertion in the
 * suite. Keeping the allocation itself as the document path removes the second
 * artifact rather than adding a second unlink, so there is no path left to
 * forget.
 *
 * The suffix is not needed: Poppler dispatches on the file header, not on the
 * filename, and `pdftotext`/`pdfinfo` read this path identically with or
 * without one. Dropping it also keeps the 0600 mode `tempnam()` assigns, and
 * closes the window in which the derived name — never atomically reserved —
 * could have been created by another process between derivation and write.
 *
 * Pinned by tests/Feature/Cicd/PdfTempFileLifecycleContractTest.php.
 */
function pdfWithTempFile(string $bytes, callable $callback): mixed
{
    $path = tempnam(sys_get_temp_dir(), 'dms-pdf-');
    file_put_contents($path, $bytes);

    try {
        return $callback($path);
    } finally {
        @unlink($path);
    }
}

/**
 * Extract the text layer of a PDF. Callers asserting that something is ABSENT
 * must also assert that something expected is PRESENT, otherwise the negative
 * assertion passes vacuously whenever extraction fails.
 */
function pdfExtractText(string $bytes): string
{
    return pdfWithTempFile($bytes, function (string $path): string {
        $out = @shell_exec(
            escapeshellarg(popplerBinary('pdftotext')).' -layout '.escapeshellarg($path).' - 2>/dev/null'
        );

        return is_string($out) ? $out : '';
    });
}

/**
 * Page count of a rendered PDF, straight from `pdfinfo`. Returns 0 when the
 * document cannot be read, which FAILS a `toBe(1)` assertion rather than
 * silently passing it.
 */
function pdfPageCount(string $bytes): int
{
    return pdfWithTempFile($bytes, function (string $path): int {
        $out = @shell_exec(
            escapeshellarg(popplerBinary('pdfinfo')).' '.escapeshellarg($path).' 2>/dev/null'
        );

        if (! is_string($out) || ! preg_match('/^Pages:\s+(\d+)/m', $out, $m)) {
            return 0;
        }

        return (int) $m[1];
    });
}

/*
|--------------------------------------------------------------------------
| Wrap-tolerant reading of `pdftotext -layout` output
|--------------------------------------------------------------------------
|
| FIX-RECEIPT-PDF-TEXT-CONTIGUITY-1.
|
| `pdftotext -layout` serialises the VISUAL layout of a PDF, so a value that is
| semantically one string is not necessarily one contiguous substring of the
| extraction. A value that overflows its cell wraps, and the columns beside it
| are interleaved into the same lines. On the RME receipt a 26-character patient
| name comes back as:
|
|   Nama Pasien     Miss Marcella O'Conner     No. Rekam Medis     MRN-U8XPPPBS
|                   DVM
|
| and in the item table the description is split AROUND its own numeric row:
|
|   Perawatan Saluran Akar Gigi Molar Pertama Rahang Bawah
|                                        1     Rp 1.250.000     Rp 1.250.000
|   Kanan Kunjungan Kedua
|
| So `expect($text)->toContain($patient->name)` is a broken contract: it asserts
| a layout property (never wraps) while claiming to assert a content property
| (the name is on the receipt). It fails on ~6% of faker names even though the
| document is perfectly correct, and no amount of escaping changes that.
|
| The fix is to read the value out of ITS OWN COLUMN and rejoin the wrap, which
| is both wrap-tolerant and stricter than the substring search it replaces:
| text from a neighbouring column can no longer satisfy the assertion, because
| it is outside the band being read.
|
| Deliberately NOT done: stripping all whitespace from the extraction, or
| flattening the whole page into one string. Both would let the patient-name
| column and the adjacent medical-record column fuse into a single haystack and
| match things that are not actually in the field under test.
*/

/**
 * Collapse whitespace runs so a rejoined wrap compares equal to the original.
 *
 * This normalises SPACING only — no character is removed — so it cannot make a
 * missing or wrong value look present.
 */
function pdfNormalizeText(string $value): string
{
    return trim((string) preg_replace('/\s+/u', ' ', $value));
}

/**
 * Split one layout line into its column cells.
 *
 * `-layout` separates columns with runs of two or more spaces and pads with
 * single spaces inside a cell, so the run length is what distinguishes "next
 * column" from "next word". Each cell is returned with the character column it
 * starts at, which is what makes a column band addressable.
 *
 * @return array<int, array{col: int, text: string}>
 */
function pdfLayoutSegments(string $line): array
{
    $chars = preg_split('//u', rtrim($line, "\r"), -1, PREG_SPLIT_NO_EMPTY) ?: [];

    $segments = [];
    $current = '';
    $start = 0;
    $spaces = 0;

    foreach ($chars as $index => $char) {
        if ($char === ' ') {
            $spaces++;

            if ($current !== '' && $spaces >= 2) {
                $segments[] = ['col' => $start, 'text' => $current];
                $current = '';
            }

            continue;
        }

        if ($current === '') {
            $start = $index;
        } elseif ($spaces === 1) {
            $current .= ' ';
        }

        $current .= $char;
        $spaces = 0;
    }

    if ($current !== '') {
        $segments[] = ['col' => $start, 'text' => $current];
    }

    return $segments;
}

/**
 * The value block printed BENEATH a label that owns its own line.
 *
 * The RME visit PDF stacks its identity fields instead of tabulating them:
 *
 *   NAMA PASIEN
 *
 *   Alexandria Catherine … Purnomo
 *   Hadiwinata Suryadi
 *
 *   NO. REKAM MEDIS
 *
 * A blank line separates one field from the next, but never separates a wrapped
 * value from its own continuation, so the first non-blank run after the label is
 * the value and the blank line after it closes the field.
 *
 * @param  array<int, string>  $lines
 */
function pdfLayoutStackedValue(array $lines, int $labelIndex, int $column): string
{
    $fragments = [];

    for ($next = $labelIndex + 1; $next < count($lines); $next++) {
        $slice = trim(mb_substr($lines[$next], $column));

        if ($slice === '') {
            // Still looking for the value, or the value just ended.
            if ($fragments === []) {
                continue;
            }

            break;
        }

        $fragments[] = $slice;
    }

    return pdfNormalizeText(implode(' ', $fragments));
}

/**
 * The value of a labelled cell, rejoined across the wraps the layout
 * introduced — whether the value sits BESIDE the label or BENEATH it.
 *
 * The value is read from the column band that starts where the value cell
 * starts and ends where the NEXT cell on that row starts, so the neighbouring
 * column is structurally excluded. A following line continues the cell only
 * while the label's own column stays empty — the moment anything appears there
 * a new row has begun and the cell is closed.
 *
 * Returns null when the label is not in the document at all, so a missing
 * label fails an assertion instead of quietly comparing empty strings.
 */
function pdfLayoutFieldValue(string $text, string $label): ?string
{
    $lines = preg_split('/\R/u', $text) ?: [];

    // Labels are routinely CSS-uppercased on the way into the PDF, so match the
    // label case-insensitively. The VALUE is always returned exactly as printed.
    $label = mb_strtolower(pdfNormalizeText($label));

    foreach ($lines as $index => $line) {
        $segments = pdfLayoutSegments($line);

        foreach ($segments as $position => $segment) {
            if (mb_strtolower($segment['text']) !== $label) {
                continue;
            }

            $value = $segments[$position + 1] ?? null;

            if ($value === null) {
                /*
                 * Nothing beside the label. Either the label owns its line and
                 * the value is stacked beneath it, or the cell is empty — and
                 * an empty cell must not silently borrow the row below.
                 */
                return count($segments) === 1
                    ? pdfLayoutStackedValue($lines, $index, $segment['col'])
                    : '';
            }

            $valueStart = $value['col'];
            $neighbour = $segments[$position + 2] ?? null;
            $width = $neighbour !== null ? $neighbour['col'] - $valueStart : null;

            $fragments = [$value['text']];

            for ($next = $index + 1; $next < count($lines); $next++) {
                // Anything in the label's own column means the next row started.
                if (trim(mb_substr($lines[$next], 0, $valueStart)) !== '') {
                    break;
                }

                if ($width === null) {
                    /*
                     * REVISION-RME-VISIT-DETAIL-INVOICE-REGISTRATION-UX-1 — with
                     * no neighbour on the label's row the band had no right edge,
                     * so on a TWO-COLUMN page (the landscape invoice puts the
                     * addressee block beside the treatment table) the next line's
                     * right-hand column text was swallowed as a "continuation".
                     * A wrapped value can only continue as a segment that STARTS
                     * in the value's own column (±2 for the text grid); a segment
                     * that starts further right belongs to another column, and
                     * the cell is closed. Strictly narrower than before: it can
                     * only ever return less, never more.
                     */
                    $continuation = pdfLayoutSegments($lines[$next])[0] ?? null;

                    // A blank line closes the cell, exactly as before.
                    if ($continuation === null) {
                        break;
                    }

                    // The other column printed a line here while the value
                    // column stayed empty (the rows of the two columns
                    // interleave): it is not part of this cell, and it does
                    // not end it either.
                    if ($continuation['col'] > $valueStart + 2) {
                        continue;
                    }

                    $fragments[] = $continuation['text'];

                    continue;
                }

                $slice = trim(mb_substr($lines[$next], $valueStart, $width));

                if ($slice === '') {
                    break;
                }

                $fragments[] = $slice;
            }

            return pdfNormalizeText(implode(' ', $fragments));
        }
    }

    return null;
}

/**
 * Every full-width line of the layout, rejoined in reading order.
 *
 * A centred header or a section title owns its whole line, so it can be reached
 * neither by a label nor by a column heading. Joining ONLY the lines that hold a
 * single cell keeps every tabular row — and therefore every opportunity for two
 * columns to fuse into a value that was never printed — out of the haystack.
 */
function pdfLayoutFullWidthText(string $text): string
{
    $collected = [];

    foreach (preg_split('/\R/u', $text) ?: [] as $line) {
        $segments = pdfLayoutSegments($line);

        if (count($segments) === 1) {
            $collected[] = $segments[0]['text'];
        }
    }

    return pdfNormalizeText(implode(' ', $collected));
}

/**
 * Everything printed under one column heading, rejoined in reading order.
 *
 * Used for tabular cells, where a wrapped value is split around its own numeric
 * row and so cannot be rebuilt by looking at the following line alone. The band
 * runs from the heading's column to the next heading's column, which keeps the
 * quantity and money columns out of the haystack.
 *
 * Both headings must appear on the same line — that is what proves they are
 * headings of the same table rather than two unrelated words.
 *
 * Returns null when the heading row is not found.
 */
function pdfLayoutColumnText(string $text, string $fromHeading, ?string $toHeading = null): ?string
{
    /*
     * REVISION-RME-VISIT-DETAIL-INVOICE-REGISTRATION-UX-1 — `pdftotext -layout`
     * places columns PER PAGE (each page's text grid starts at its own leftmost
     * text). A table that continues onto a page without the block beside it
     * therefore moves left in the text, and a band measured on page 1 reads
     * nothing useful on page 2. So the band is measured on every page from that
     * page's own (repeated) heading, and the pages are joined. On a single page,
     * or pages that share one grid, this is identical to measuring once.
     */
    if (str_contains($text, "\f")) {
        $parts = [];

        foreach (explode("\f", $text) as $page) {
            $part = pdfLayoutColumnText($page, $fromHeading, $toHeading);

            if ($part !== null && $part !== '') {
                $parts[] = $part;
            }
        }

        return $parts === [] ? null : pdfNormalizeText(implode(' ', $parts));
    }

    $lines = preg_split('/\R/u', $text) ?: [];
    $fromHeading = pdfNormalizeText($fromHeading);
    $toHeading = $toHeading === null ? null : pdfNormalizeText($toHeading);

    foreach ($lines as $index => $line) {
        $start = null;
        $width = null;

        foreach (pdfLayoutSegments($line) as $segment) {
            if ($start === null) {
                if ($segment['text'] === $fromHeading) {
                    $start = $segment['col'];
                }

                continue;
            }

            if ($toHeading !== null && $segment['text'] === $toHeading) {
                $width = $segment['col'] - $start;
                break;
            }
        }

        if ($start === null) {
            continue;
        }

        if ($toHeading !== null && $width === null) {
            continue;
        }

        $collected = [];

        for ($next = $index + 1; $next < count($lines); $next++) {
            $slice = trim(mb_substr($lines[$next], $start, $width));

            if ($slice !== '') {
                $collected[] = $slice;
            }
        }

        return pdfNormalizeText(implode(' ', $collected));
    }

    return null;
}

/**
 * A pilot-snapshot disk probe pinned to a fixed number of free gigabytes (or null
 * for "unreadable").
 *
 * `overall_status` is the worst of every snapshot section, so the free disk of
 * whichever machine runs the suite silently participates in it. Left unpinned, an
 * assertion that the aggregate is 'OK' passes on a spacious CI runner and fails on
 * a nearly full laptop, and — worse — an assertion that it is 'WATCH' passes on the
 * full laptop even if the log status stopped reaching the aggregate at all. Pinning
 * the disk makes the aggregate a property of the code under test on every host.
 *
 * Pass a value comfortably clear of the classifier's 20 GB WATCH boundary when the
 * disk is meant to be uninteresting; pass a low value to exercise the boundary.
 */
function pilotSnapshotDiskProbe(?float $freeGb): PilotPerformanceSnapshotDiskProbe
{
    return new class($freeGb) extends PilotPerformanceSnapshotDiskProbe
    {
        public function __construct(private readonly ?float $freeGb) {}

        public function freeBytes(string $path): ?float
        {
            return $this->freeGb === null ? null : $this->freeGb * 1024 * 1024 * 1024;
        }
    };
}

/**
 * DOCTOR-ACCESS-GLOBAL-ACTIVATION-BLOCKER-CLOSURE-1 (B1) — moved here from
 * tests/Feature/Foundation/FeatureFlagRuntimeOverrideTest.php so more than one
 * suite can prove the cached-config contract without a second harness.
 *
 * A duplicate config-cache harness is the duplicate-calculator failure this
 * codebase keeps legislating against: two harnesses can disagree, and the one
 * that disagrees quietly is the one a rollback would be trusted to.
 */
/**
 * Evaluate the real config file with an explicitly controlled environment.
 *
 * Every variable named in $env is restored to its prior state afterwards, so a
 * test can never leak an override into the next one — these tests must assert
 * the resolution contract, not the ambient state of the process.
 *
 * SECURITY-DOCTOR-WEBAUTHN-DEVICE-BOUND-FAIL-CLOSED-1 — `$configFile` lets a
 * second suite evaluate a DIFFERENT config file through this same harness
 * (config/webauthn.php's device-binding requirement) instead of growing a
 * second one. It defaults to the file every existing caller already meant.
 *
 * @param  array<string, string|null>  $env
 * @return array<string, mixed>
 */
function ffBuildRegistry(array $env, string $configFile = 'feature_flags.php'): array
{
    $restore = [];

    foreach ($env as $key => $value) {
        $restore[$key] = array_key_exists($key, $_ENV) ? $_ENV[$key] : null;

        if ($value === null) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);

            continue;
        }

        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv("{$key}={$value}");
    }

    try {
        return require config_path($configFile);
    } finally {
        foreach ($restore as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);

                continue;
            }

            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
            putenv("{$key}={$value}");
        }
    }
}

/**
 * Reproduce `config:cache`: var_export the built registry to a file, require it
 * back, and install it as config — which is exactly what a cached production
 * deployment resolves against. The environment is restored by ffBuildRegistry
 * before resolution happens, so a runtime env() read contributes nothing here,
 * just as it contributes nothing on a cached deployment.
 *
 * @param  array<string, string|null>  $env
 */
function ffCachedService(array $env): FeatureFlagService
{
    $registry = ffBuildRegistry($env);

    // FIX-TEST-TEMPFILE-SIBLING-LEAKS-1 — one allocation, one artifact. The
    // previous `.'.php'` derivation left the `tempnam()` file itself orphaned on
    // every call. `require` dispatches on content, never on the extension, so
    // the suffix bought nothing and cost one zero-byte orphan per invocation.
    $path = tempnam(sys_get_temp_dir(), 'ffcache');
    file_put_contents($path, '<?php return '.var_export($registry, true).';');

    try {
        $cached = require $path;
    } finally {
        @unlink($path);
    }

    config()->set('feature_flags.flags', $cached['flags']);

    return app(FeatureFlagService::class);
}

/*
|--------------------------------------------------------------------------
| FEATURE-LEGACY-RME-ODONTOGRAM-MASS-UPLOAD-1 helpers
|--------------------------------------------------------------------------
|
| Building a real ZIP is the only honest way to test package intake. A mocked
| archive would prove nothing about Zip Slip, symlink entries, compression
| ratios or byte caps, which are exactly the properties that matter.
|
| Every archive is allocated through tempArtifactFile(), so the global
| afterEach drain removes it and the leak tests stay delta-clean.
*/

/**
 * Build a mass-upload archive.
 *
 * @param  array<string, string>  $documents  entry name => file bytes
 * @param  list<array<string, string|null>>  $manifestRows  manifest data rows
 * @param  array<string, mixed>  $options
 *                                         - omit_manifest: bool         do not write manifest.csv at all
 *                                         - manifest_raw: string        write this exact manifest body
 *                                         - manifest_headers: list      override the header row
 *                                         - symlinks: list<string>      mark these entries as unix symlinks
 *                                         - corrupt: bool               truncate the archive after writing
 */
function legacyMassUploadZip(
    array $documents,
    array $manifestRows = [],
    string $importType = 'legacy_rme',
    array $options = [],
): UploadedFile {
    $path = tempArtifactFile('lmuzip');

    $zip = new ZipArchive;

    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not create test archive.');
    }

    if (! ($options['omit_manifest'] ?? false)) {
        if (isset($options['manifest_raw']) && is_string($options['manifest_raw'])) {
            $manifest = $options['manifest_raw'];
        } else {
            $headers = $options['manifest_headers'] ?? ($importType === 'legacy_odontogram'
                ? ['medical_record_number', 'file_name', 'document_date']
                : ['medical_record_number', 'file_name', 'rme_date_earliest', 'rme_date_latest']);

            $lines = [implode(',', $headers)];

            foreach ($manifestRows as $row) {
                $cells = [];

                foreach ($headers as $header) {
                    $cells[] = (string) ($row[$header] ?? '');
                }

                $lines[] = implode(',', $cells);
            }

            $manifest = implode("\n", $lines)."\n";
        }

        $zip->addFromString('manifest.csv', $manifest);
    }

    foreach ($documents as $name => $bytes) {
        $zip->addFromString((string) $name, (string) $bytes);
    }

    foreach ((array) ($options['symlinks'] ?? []) as $entry) {
        // 0120777 is S_IFLNK plus permissions, in the high 16 bits where
        // ZipArchive keeps the unix mode.
        $zip->setExternalAttributesName((string) $entry, ZipArchive::OPSYS_UNIX, (0120777 << 16));
    }

    $zip->close();

    if ($options['corrupt'] ?? false) {
        // Lop off the end so the central directory is unreadable.
        $bytes = (string) file_get_contents($path);
        file_put_contents($path, substr($bytes, 0, max(1, intdiv(strlen($bytes), 2))));
    }

    return new UploadedFile(
        $path,
        'arsip-legacy.zip',
        'application/zip',
        null,
        true,
    );
}

/**
 * One manifest row for the RME surface.
 *
 * @return array<string, string|null>
 */
function legacyMassUploadRmeRow(
    string $medicalRecordNumber,
    string $fileName,
    string $earliest,
    ?string $latest = null,
): array {
    return [
        'medical_record_number' => $medicalRecordNumber,
        'file_name' => $fileName,
        'rme_date_earliest' => $earliest,
        'rme_date_latest' => $latest,
    ];
}

/**
 * One manifest row for the odontogram surface.
 *
 * @return array<string, string|null>
 */
function legacyMassUploadOdontogramRow(
    string $medicalRecordNumber,
    string $fileName,
    string $documentDate,
): array {
    return [
        'medical_record_number' => $medicalRecordNumber,
        'file_name' => $fileName,
        'document_date' => $documentDate,
    ];
}

/**
 * Point the mass-upload workspace at a faked private disk.
 *
 * Returns the disk name so a test can assert on what was written. Storage::fake
 * gives a real local disk under a temp root, so path(), streams and directory
 * deletion all behave as they do in production.
 */
function legacyMassUploadFakeDisk(): string
{
    Storage::fake('legacy_mass_upload_private');

    config()->set('legacy_mass_upload.workspace.disk', 'legacy_mass_upload_private');

    return 'legacy_mass_upload_private';
}

/*
|--------------------------------------------------------------------------
| PHASE-1-PATIENT-KTP-CAMERA-OCR-SUPERVISED-PILOT fixtures
|--------------------------------------------------------------------------
|
| KTP camera OCR is gated by the flag AND a server-side pilot scope. These
| helpers build what production actually has: a branch-context-bound operator
| at one approved RME branch, inside a pilot period, named in the cohort.
*/

/** Arm or disarm the capability flag (the key contains a dot). */
function ktpPilotFlag(bool $on): void
{
    $flags = config('feature_flags.flags');
    $flags['patient.ktp_camera_ocr']['default'] = $on;
    $flags['patient.ktp_camera_ocr']['env_value'] = null;
    config(['feature_flags.flags' => $flags]);
}

/** An active, RME-enabled pilot branch (never MAIN). */
function ktpPilotBranch(string $code = 'KTPP'): Branch
{
    $existing = Branch::query()->where('code', $code)->first();
    if ($existing !== null) {
        return $existing;
    }

    return Branch::factory()->create([
        'code' => $code,
        'name' => 'Cabang Pilot '.$code,
        'is_active' => true,
        'is_rme_enabled' => true,
    ]);
}

/**
 * Write the pilot scope. Period defaults to a window around the frozen test
 * clock (2026-10-09). Device requirement OFF by default here; device tests
 * switch it on explicitly.
 *
 * @param  array<string, mixed>  $overrides
 */
function ktpPilotScope(array $overrides = []): void
{
    config(['patient_ktp_ocr_pilot' => array_merge([
        'operator_user_ids' => '',
        'branch_codes' => '',
        'device_ids' => '',
        'starts_on' => '2026-10-01',
        'ends_on' => '2026-10-31',
        'require_bound_device' => false,
        'max_operators' => 5,
        'max_branches' => 1,
        'max_devices' => 3,
        'max_period_days' => 31,
    ], $overrides)]);
}

/**
 * A pilot operator: Admin Klinik with a selected working branch, named in the
 * cohort, flag on. Returns the user; the branch is created if not given.
 */
/**
 * PHASE-3-PATIENT-KTP-ROI-OCR-CLINICAL-PILOT-1 — the D7 consent attestation the
 * OCR parse endpoint requires (`consent` accepted + the CURRENT wording version).
 * Read from the canonical wording, never hard-coded, so a wording change cannot
 * leave a stale version passing in tests.
 */
function ktpConsent(): array
{
    return ['consent' => true, 'consent_version' => KtpOcrConsent::version()];
}

function ktpPilotOperator(?Branch $branch = null, array $scope = []): User
{
    $branch ??= ktpPilotBranch();
    $user = User::factory()->create();
    rmeMakeAdminClinicActive($user, $branch);

    $existing = (string) (config('patient_ktp_ocr_pilot.operator_user_ids') ?? '');
    ktpPilotScope(array_merge([
        'operator_user_ids' => trim($existing.','.$user->id, ','),
        'branch_codes' => $branch->code,
    ], $scope));
    ktpPilotFlag(true);

    return $user;
}

/*
|--------------------------------------------------------------------------
| DEV-AI-CLAUDE-MEMORY-OPTIMIZATION-1 — the project's AI memory
|--------------------------------------------------------------------------
|
| CLAUDE.md used to carry every sprint closure record (1.56 MB, loaded into
| every Claude Code session). The records now live verbatim in
| docs/sprints/claude-md-archive/, hashed by its manifest.json. A test that
| pins "this sprint is recorded in the AI memory" reads CLAUDE.md AND that
| archive: moving a record out of the always-loaded file must not break the
| evidence, while deleting it from the archive must.
*/
function aiProjectMemory(): string
{
    // Only the numbered record files. The archive's README.md indexes every
    // heading, so including it would let an evidence assertion pass on the
    // index alone after the record itself had been deleted.
    $files = glob(base_path('docs/sprints/claude-md-archive/[0-9][0-9]-*.md')) ?: [];

    if ($files === []) {
        throw new RuntimeException('The CLAUDE.md archive (docs/sprints/claude-md-archive/*.md) is missing.');
    }

    sort($files);
    $parts = [(string) file_get_contents(base_path('CLAUDE.md'))];

    foreach ($files as $file) {
        $parts[] = (string) file_get_contents($file);
    }

    return implode("\n", $parts);
}

/*
 * ─── Rule 229 — exact approved release SHA sandbox ─────────────────────────
 *
 * A disposable "production" checkout plus a bare `origin` for the deploy guard
 * suites (tests/Feature/Deploy/DeployHarden*). Nothing here touches a server,
 * root or a real deploy: the deploy program is a fixture that hands over to the
 * REAL scripts/deploy-immutable-exec.sh with a private lock directory and then
 * fast-forwards the sandbox checkout, exactly as scripts/deploy-vps.sh does.
 *
 * Rule 231 (DMS-RELEASE-GUARD-TRUST-HARDENING-1): the sandbox also holds an
 * ephemeral approver key and an intruder key, a release trust anchor naming
 * only the approver, a fake SSH host key, and the deploy evidence directory —
 * all OUTSIDE the checkout, as on production. Records are contract 2 and are
 * signed with the approver key unless a test says otherwise.
 *
 * History on origin's base branch:
 *   base  — what "production" runs now ('guarded': the real deploy chain is
 *           already in the tree; 'legacy': a pre-guard runner, for the one-time
 *           bootstrap of production-host-identity.md §6c)
 *   sha   — the release commit (the real deploy chain + release.txt)
 *   tip   — the merged release approval record for `sha` (+ its evidence doc)
 * The checkout is left at `base`.
 */
function r229Git(string $dir, array $args): string
{
    $process = new Process(
        array_merge(['git', '-C', $dir, '-c', 'user.email=r229@test', '-c', 'user.name=r229', '-c', 'commit.gpgsign=false'], $args),
    );
    $process->run();
    if (! $process->isSuccessful()) {
        throw new RuntimeException('git '.implode(' ', $args).' failed: '.$process->getErrorOutput());
    }

    return trim($process->getOutput());
}

/** @param array<string, string|null> $files relative path => contents (null deletes) */
function r229Write(string $dir, array $files): void
{
    foreach ($files as $relative => $contents) {
        $path = "{$dir}/{$relative}";
        if ($contents === null) {
            @unlink($path);

            continue;
        }
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0o700, true);
        }
        file_put_contents($path, $contents);
    }
}

/** The deploy chain the release ships, copied from this repository. */
function r229DeployChain(string $program): array
{
    $chain = ['scripts/deploy-vps.sh' => $program];
    foreach ([
        'scripts/deploy-immutable-exec.sh',
        'scripts/deploy-vps-runner.sh',
        'scripts/lib/release-approval.sh',
        'scripts/lib/trusted-path.sh',
        'scripts/lib/deploy-runner-evidence.sh',
    ] as $relative) {
        $chain[$relative] = (string) file_get_contents(base_path($relative));
    }

    return $chain;
}

/**
 * A deploy program with scripts/deploy-vps.sh's shape: refuse without an
 * approval, hand over to the real bootstrap, re-assert the approval from the
 * snapshot, fast-forward to the pinned commit, verify HEAD, say DEPLOY OK.
 * R229_DURING_RUN (test only) runs inside the snapshot stage, before the
 * checkout — e.g. to move origin's branch mid-deploy.
 */
function r229FixtureProgram(string $branch, string $lock): string
{
    $b = escapeshellarg($branch);
    $l = escapeshellarg($lock);

    return <<<BASH
#!/usr/bin/env bash
set -euo pipefail
BRANCH={$b}
RELEASE_ID=""
APPROVED_SHA=""
while [ "\$#" -gt 0 ]; do
  case "\$1" in
    --release-id) RELEASE_ID="\$2"; shift 2 ;;
    --approved-sha) APPROVED_SHA="\$2"; shift 2 ;;
    *) echo "DEPLOYMENT=DENIED"; exit 77 ;;
  esac
done
[ -n "\$RELEASE_ID" ] && [ -n "\$APPROVED_SHA" ] || { echo "DEPLOYMENT=DENIED"; exit 77; }
if [ -z "\${DMS_DEPLOY_SNAPSHOT_DIR:-}" ]; then
  SELF="\$(cd "\$(dirname "\${BASH_SOURCE[0]}")" && pwd)"
  exec bash "\$SELF/deploy-immutable-exec.sh" --role deploy --app-dir "\$PWD" --lock-dir {$l} \\
    --branch "\$BRANCH" --release-id "\$RELEASE_ID" --approved-sha "\$APPROVED_SHA" \\
    -- scripts/deploy-vps.sh --release-id "\$RELEASE_ID" --approved-sha "\$APPROVED_SHA"
fi
case "\${BASH_SOURCE[0]}" in "\${DMS_DEPLOY_SNAPSHOT_DIR}"/*) ;; *) exit 2 ;; esac
if [ "\$DMS_DEPLOY_TARGET_SHA" != "\$APPROVED_SHA" ] || [ "\${DMS_DEPLOY_APPROVED_SHA:-}" != "\$APPROVED_SHA" ]; then
  echo "DEPLOYMENT=DENIED"; exit 77
fi
echo "PRODUCTION HOST PREFLIGHT: GO"
if [ -n "\${R229_DURING_RUN:-}" ]; then bash -c "\$R229_DURING_RUN"; fi
if [ -n "\${R229_HOLD_SECONDS:-}" ]; then sleep "\$R229_HOLD_SECONDS"; fi
git checkout -q "\$BRANCH"
git merge -q --ff-only "\$DMS_DEPLOY_TARGET_SHA"
HEAD_NOW="\$(git rev-parse --verify HEAD)"
[ "\$HEAD_NOW" = "\$DMS_DEPLOY_TARGET_SHA" ] || { echo "FATAL: HEAD \$HEAD_NOW does not match the pinned target"; exit 1; }
echo "DEPLOY_HEAD_TARGET_MATCH=YES (\${HEAD_NOW})"
echo "DEPLOY OK: fixture"
BASH;
}

/** An ephemeral ed25519 key pair (no passphrase) in $dir: [private key path, public key line]. */
function r229KeyPair(string $dir, string $name): array
{
    $key = "{$dir}/{$name}";
    $r = r229Run(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', "r229-{$name}", '-f', $key]);
    if ($r['exit'] !== 0) {
        throw new RuntimeException('ssh-keygen failed: '.$r['output']);
    }

    return [$key, trim((string) file_get_contents("{$key}.pub"))];
}

/** The SHA256 fingerprint ssh-keygen reports for a public key file. */
function r229Fingerprint(string $publicKeyFile): string
{
    $r = r229Run(['ssh-keygen', '-l', '-E', 'sha256', '-f', $publicKeyFile]);
    if ($r['exit'] !== 0 || preg_match('/ (SHA256:[A-Za-z0-9+\/]{43}) /', $r['output'], $m) !== 1) {
        throw new RuntimeException('ssh-keygen -l failed: '.$r['output']);
    }

    return $m[1];
}

/** A detached SSH signature over exactly $content, as the approver makes it (rule 231). */
function r229Sign(string $privateKey, string $content, string $namespace = 'dms-release-approval'): string
{
    $process = new Process(['ssh-keygen', '-q', '-Y', 'sign', '-f', $privateKey, '-n', $namespace], null, null, $content, 30);
    $process->run();
    if (! $process->isSuccessful()) {
        throw new RuntimeException('ssh-keygen -Y sign failed: '.$process->getErrorOutput());
    }

    return $process->getOutput();
}

/** The uid the sandbox's deploy runs as (the deploy identity of rule 231). */
function r229Uid(): string
{
    return trim((string) shell_exec('id -u'));
}

/** A release approval record, KEY=VALUE, with `null` dropping a key. */
function r229ApprovalRecord(array $fields): string
{
    $lines = ['# fixture release approval (rule 229)'];
    foreach ($fields as $key => $value) {
        if ($value !== null) {
            $lines[] = "{$key}={$value}";
        }
    }

    return implode("\n", $lines)."\n";
}

/**
 * @param  array{production?: string, branch?: string, release?: string, go_tag?: string, approve?: bool,
 *               approval?: array<string, string|null>, approval_raw?: string|null, evidence?: string|null,
 *               program?: string|null, approvers?: string, files?: array<string, string>,
 *               checkout?: string, sign?: string|null, signature_raw?: string|null,
 *               authority?: array<string, string|null>}  $options  `files` are added to the release commit;
 *               `checkout` leaves the checkout at 'base' (default) or at the 'release'; `sign` names the
 *               key that signs the record ('owner' by default, 'intruder', or null for no signature);
 *               `authority` overrides (null drops) authority keys
 */
function r229Sandbox(array $options = []): array
{
    $root = tempArtifactDir('r229-');
    $app = "{$root}/app";
    $origin = "{$root}/origin.git";
    $maint = "{$root}/maint";
    $lock = "{$root}/lock";
    $trust = "{$root}/trust";
    mkdir($app, 0o700);
    mkdir($lock, 0o700);
    mkdir($trust, 0o700);
    mkdir("{$root}/hostkey", 0o700);

    // Rule 231: the approver signs, the anchor names only the approver, the host
    // has its own key. None of it is in the checkout.
    [$ownerKey, $ownerPub] = r229KeyPair($trust, 'owner');
    [$intruderKey] = r229KeyPair($trust, 'intruder');
    r229KeyPair("{$root}/hostkey", 'ssh_host_ed25519_key');
    $hostKeyFile = "{$root}/hostkey/ssh_host_ed25519_key.pub";
    $hostKey = r229Fingerprint($hostKeyFile);
    $anchor = "{$trust}/release-approvers.allowed_signers";
    file_put_contents($anchor, 'owner namespaces="dms-release-approval" '.$ownerPub."\n");
    chmod($anchor, 0o644);
    $evidenceDir = "{$root}/evidence";

    $host = trim((string) gethostname());
    $branch = $options['branch'] ?? 'feature/r229-fixture-base';
    $release = $options['release'] ?? 'dms-fixture-release';
    $goTag = $options['go_tag'] ?? 'dms-fixture-release-go';
    $repository = "{$root}/origin";
    $authorityValues = array_merge([
        'DMS_PRODUCTION_HOSTNAME' => $host,
        'DMS_FROZEN_LEGACY_HOSTNAMES' => '"srv1730088"',
        'DMS_PRODUCTION_REPOSITORY' => $repository,
        'DMS_PRODUCTION_DEPLOY_BRANCH' => $branch,
        'DMS_PRODUCTION_RELEASE_APPROVERS' => '"'.($options['approvers'] ?? 'owner').'"',
        'DMS_PRODUCTION_HOST_KEY_SHA256' => $hostKey,
        'DMS_PRODUCTION_HOST_KEY_FILE' => $hostKeyFile,
        'DMS_PRODUCTION_RELEASE_TRUST_ANCHOR' => $anchor,
        'DMS_PRODUCTION_DEPLOY_EVIDENCE_DIR' => $evidenceDir,
    ], $options['authority'] ?? []);
    $authority = '';
    foreach ($authorityValues as $key => $value) {
        if ($value !== null) {
            $authority .= "{$key}={$value}\n";
        }
    }
    file_put_contents("{$root}/authority.conf", $authority);

    $program = $options['program'] ?? r229FixtureProgram($branch, $lock);
    $release_files = r229DeployChain($program) + [
        'deploy/production-host.conf' => $authority,
        'deploy/runtime-identity.conf' => "DMS_RUNTIME_USER=fixture\nDMS_RUNTIME_GROUP=fixture\n",
        '.sprint/current.yml' => "id: R229-FIXTURE\ngo_tag: {$goTag}\n",
    ] + ($options['files'] ?? []);

    r229Git($app, ['init', '-q', '-b', $branch]);
    if (($options['production'] ?? 'guarded') === 'legacy') {
        // A pre-guard runner: it would deploy whatever it is pointed at. The
        // bootstrap must never execute it.
        r229Write($app, [
            'scripts/deploy-vps-runner.sh' => "#!/usr/bin/env bash\necho 'LEGACY RUNNER EXECUTED' > \"\$PWD/legacy-runner-ran\"\nexit 99\n",
            'release.txt' => "base\n",
        ]);
    } else {
        r229Write($app, $release_files + ['release.txt' => "base\n"]);
    }
    r229Git($app, ['add', '-A']);
    r229Git($app, ['commit', '-q', '-m', 'production base']);
    $base = r229Git($app, ['rev-parse', 'HEAD']);

    r229Write($app, $release_files + ['release.txt' => "release\n"]);
    r229Git($app, ['add', '-A']);
    r229Git($app, ['commit', '-q', '-m', 'the release']);
    $sha = r229Git($app, ['rev-parse', 'HEAD']);
    $tree = r229Git($app, ['rev-parse', 'HEAD^{tree}']);

    r229Git($root, ['init', '-q', '--bare', $origin]);
    r229Git($app, ['remote', 'add', 'origin', $origin]);
    r229Git($app, ['push', '-q', 'origin', $branch]);
    r229Git($app, ['reset', '-q', '--hard', ($options['checkout'] ?? 'base') === 'release' ? $sha : $base]);
    r229Git($root, ['clone', '-q', '--branch', $branch, $origin, $maint]);

    $sandbox = [
        'root' => $root, 'app' => $app, 'origin' => $origin, 'maint' => $maint, 'lock' => $lock,
        'host' => $host, 'branch' => $branch, 'release' => $release, 'go_tag' => $goTag,
        'repository' => $repository, 'authority' => "{$root}/authority.conf",
        'base' => $base, 'sha' => $sha, 'tree' => $tree, 'tip' => $sha,
        'trust' => $trust, 'anchor' => $anchor, 'owner_key' => $ownerKey, 'intruder_key' => $intruderKey,
        'host_key' => $hostKey, 'host_key_file' => $hostKeyFile, 'evidence' => $evidenceDir,
    ];

    if ($options['approve'] ?? true) {
        $evidence = 'docs/sprints/'.$release.'.md';
        $record = $options['approval_raw'] ?? r229ApprovalRecord(array_merge([
            'DMS_APPROVAL_CONTRACT' => '2',
            'DMS_APPROVAL_RELEASE_ID' => $release,
            'DMS_APPROVAL_REPOSITORY' => $repository,
            'DMS_APPROVAL_HOST' => $host,
            'DMS_APPROVAL_HOST_KEY_SHA256' => $hostKey,
            'DMS_APPROVAL_BASE_BRANCH' => $branch,
            'DMS_APPROVAL_TARGET_SHA' => $sha,
            'DMS_APPROVAL_TARGET_TREE' => $tree,
            'DMS_APPROVAL_GO_TAG' => $goTag,
            'DMS_APPROVAL_APPROVED_BY' => 'owner',
            'DMS_APPROVAL_APPROVED_AT' => gmdate('Y-m-d\TH:i:s\Z', time() - 600),
            'DMS_APPROVAL_NOT_AFTER' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
            'DMS_APPROVAL_EVIDENCE' => $evidence,
        ], $options['approval'] ?? []));
        $signer = array_key_exists('sign', $options) ? $options['sign'] : 'owner';
        $files = [
            "deploy/release-approvals/{$release}.approval" => $record,
            $evidence => $options['evidence'] ?? "# {$release}\n\nOwner approval: deploy `{$sha}` to production.\n",
        ];
        $signature = $options['signature_raw'] ?? ($signer === null ? null : r229Sign($signer === 'intruder' ? $intruderKey : $ownerKey, $record));
        if ($signature !== null) {
            $files["deploy/release-approvals/{$release}.approval.sig"] = $signature;
        }
        $sandbox['tip'] = r229Push($sandbox, $files, 'approve the release');
    }

    return $sandbox;
}

/** Commit files on origin's base branch (as a merged pull request would) and return the new tip. */
function r229Push(array $sandbox, array $files, string $message): string
{
    r229Write($sandbox['maint'], $files);
    r229Git($sandbox['maint'], ['add', '-A']);
    r229Git($sandbox['maint'], ['commit', '-q', '-m', $message]);
    r229Git($sandbox['maint'], ['push', '-q', 'origin', $sandbox['branch']]);

    return r229Git($sandbox['maint'], ['rev-parse', 'HEAD']);
}

/** @return array{exit: int, output: string} */
function r229Run(array $command, array $env = [], ?string $cwd = null, int $timeout = 60): array
{
    $process = new Process($command, $cwd, $env, null, $timeout);
    $process->run();

    return ['exit' => (int) $process->getExitCode(), 'output' => $process->getOutput().$process->getErrorOutput()];
}

/** dms_release_approval_verify against the sandbox; any argument can be overridden. */
function r229Verify(array $sandbox, array $overrides = []): array
{
    $args = array_merge([
        'app' => $sandbox['app'],
        'branch' => $sandbox['branch'],
        'release' => $sandbox['release'],
        'sha' => $sandbox['sha'],
        'authority' => $sandbox['authority'],
        'host' => $sandbox['host'],
        'now' => (string) time(),
        'host_key' => $sandbox['host_key'],
        'uid' => r229Uid(),
    ], $overrides);

    return r229Run([
        'bash', '-c', 'set -euo pipefail; source "$1"; shift; rc=0; dms_release_approval_verify "$@" || rc=$?; echo "rc=${rc} approved=${DMS_RELEASE_APPROVED_SHA:-}"; echo "signer=${DMS_RELEASE_APPROVAL_SIGNER_KEY:-}"; exit "$rc"',
        '_', base_path('scripts/lib/release-approval.sh'),
        $args['app'], $args['branch'], $args['release'], $args['sha'], $args['authority'], $args['host'], $args['now'],
        $args['host_key'], $args['uid'],
    ]);
}

/** The runner of a sandbox — the in-tree one unless a bundle path is given. */
function r229Runner(array $sandbox, array $args, array $env = [], ?string $runner = null): array
{
    return r229Run(
        array_merge(['bash', $runner ?? "{$sandbox['app']}/scripts/deploy-vps-runner.sh"], $args),
        array_merge(['APP_DIR' => $sandbox['app']], $env),
        $sandbox['app'],
    );
}

/** The sandbox's deploy evidence directory (rule 231: outside the checkout). */
function r229EvidenceFile(array $sandbox, string $name): string
{
    return "{$sandbox['evidence']}/{$name}";
}

function r229WaitForStatus(array $sandbox, string $id, int $seconds = 30): string
{
    $status = r229EvidenceFile($sandbox, "deploy-{$id}.status");
    $deadline = microtime(true) + $seconds;
    while (microtime(true) < $deadline && ! (is_file($status) && filesize($status) > 0)) {
        usleep(100_000);
    }

    return is_file($status) ? trim((string) file_get_contents($status)) : '';
}
