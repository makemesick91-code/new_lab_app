<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| O-1 (rule 138 §6, rule 243 §1.8) — the native oversight prints refuse a Doctor
|--------------------------------------------------------------------------
| A Doctor never prints the native RME or odontogram. The clinical doors and the
| oversight LEGACY doors refused one, but `oversight.rme.visits.print`, `.pdf`
| and `.odontogram.print` served a Doctor who also held Finance Klinik, Data
| Analyst or the two oversight permissions directly. They now carry the same
| `clinical-print.doctor-deny:<door>` refusal: one 403 for an existing, missing,
| chartless or out-of-scope visit, before the lookup, flag ON and OFF.
|
| Everything else is unchanged: the oversight roles, the exempt roles, the
| branch scope, the prescription print and the other fourteen doors.
|
| Synthetic identities only. Selected by the `DoctorPatientScope` critical-gate
| token in both runner variants; declared in critical_gate_mandatory_suites.
| Helper prefix `dpon` is unique.
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\ClinicRoom\Models\ClinicRoom;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\MedicalRecord\Models\MedicalRecord;
use App\Modules\Odontogram\Models\Odontogram;
use App\Modules\Patient\Models\Patient;
use App\Modules\Prescription\Models\RmePrescription;
use App\Modules\RME\Middleware\RefuseDoctorClinicalPrintBeforeBinding;
use App\Modules\RME\Services\DoctorPatientScopeService;
use App\Modules\RME\Services\DoctorRoomScopeService;
use App\Modules\RmeOnlineContext\Middleware\EnsureRmeOnlineContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;

/** An id no visit holds (inside the route-key pattern, so it reaches the route). */
const DPON_MISSING_ID = 987654331;

beforeEach(function () {
    // 10:00 WITA on 2026-12-03 (CG-12, CG-20).
    Carbon::setTestNow(Carbon::parse('2026-12-03 02:00:00', 'UTC'));
    config()->set('app.debug', false);

    seedAccessControl();
    dponFlag(false);
    Branch::query()->where('code', Branch::MAIN_CODE)->update(['is_rme_enabled' => false]);

    $this->branch = Branch::factory()->create(['is_active' => true, 'is_rme_enabled' => true]);
    $this->closedBranch = Branch::factory()->create(['is_active' => true, 'is_rme_enabled' => false]);
    $this->room = ClinicRoom::factory()->create(['branch_id' => $this->branch->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    $this->doctorRecord = Doctor::factory()->withAllowedBranches([$this->branch])->create(['name' => 'drg. Uji Cetak Oversight']);

    $this->visit = dponVisit($this->branch);
    $this->odontogram = Odontogram::factory()->create(['clinic_visit_id' => $this->visit->id, 'branch_id' => $this->branch->id]);
    $this->chartless = dponVisit($this->branch);
    // Outside every oversight branch set (not RME-enabled).
    $this->outside = dponVisit($this->closedBranch);
    Odontogram::factory()->create(['clinic_visit_id' => $this->outside->id, 'branch_id' => $this->closedBranch->id]);
});

afterEach(function () {
    Carbon::setTestNow();
});

function dponFlag(bool $on): void
{
    $flags = config('feature_flags.flags', []);
    $flags[DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG]['default'] = $on;
    $flags[DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG]['env_value'] = null;
    config()->set('feature_flags.flags', $flags);
}

function dponVisit(Branch $branch): ClinicVisit
{
    $patient = Patient::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'Pasien Uji Sintetis Oversight',
        'ktp_number' => null,
    ]);
    $visit = ClinicVisit::factory()->create([
        'branch_id' => $branch->id,
        'clinic_room_id' => null,
        'patient_id' => $patient->id,
        'doctor_id' => Doctor::factory()->create()->id,
        'status' => ClinicVisit::STATUS_COMPLETED,
        'visit_date' => clinicalToday()->toDateString(),
    ]);
    MedicalRecord::factory()->create(['clinic_visit_id' => $visit->id, 'patient_id' => $patient->id, 'branch_id' => $branch->id]);

    return $visit;
}

/** The three native doors: [route, audit event, audited table, payload action]. */
function dponDoors(): array
{
    return [
        'RME print' => ['oversight.rme.visits.print', 'DOCTOR_PRINT_RME_REJECTED', 'trx_clinic_visits', 'oversight_print'],
        'RME PDF' => ['oversight.rme.visits.pdf', 'DOCTOR_PRINT_RME_REJECTED', 'trx_clinic_visits', 'oversight_pdf'],
        'odontogram print' => ['oversight.rme.visits.odontogram.print', 'DOCTOR_PRINT_ODONTOGRAM_REJECTED', 'trx_odontograms', 'oversight_print'],
    ];
}

/**
 * A Doctor with a live online context and the given extra roles; the pseudo-role
 * `direct` grants the two oversight permissions to the account itself.
 */
function dponDoctor(string ...$extra): User
{
    $test = test();
    $user = rmeMakeDoctorOnline($test->doctorRecord, $test->branch, $test->room);

    foreach ($extra as $role) {
        $role === 'direct'
            ? $user->givePermissionTo(['view_clinical_records_readonly', 'export_oversight_data'])
            : $user->assignRole($role);
    }

    return $user->refresh();
}

/** The non-exempt Doctor accounts that reach the doors past the route permission. */
function dponProhibited(): array
{
    return [
        'Doctor + Finance Klinik' => [['Finance Klinik']],
        'Doctor + Data Analyst' => [['Data Analyst']],
        'Doctor + direct grants' => [['direct']],
    ];
}

function dponSend(?User $viewer, string $url, bool $json = false): TestResponse
{
    test()->flushSession();
    $test = $viewer === null ? test() : test()->actingAs($viewer);

    return $json ? $test->getJson($url) : $test->get($url);
}

/** Status, headers, cookies and the whole body, minus what differs on every request. */
function dponObservable(TestResponse $response): array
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

    return ['status' => $response->getStatusCode(), 'headers' => $headers, 'cookies' => $cookies, 'body' => (string) $response->getContent()];
}

function dponAudits(string $like): int
{
    return DB::table('sys_audit_logs')->where('action', 'like', $like)->count();
}

/*
|--------------------------------------------------------------------------
| The prohibited Doctors
|--------------------------------------------------------------------------
*/

it('O1-01 a Doctor holding oversight access gets one 403 for an existing, missing, chartless and out-of-scope visit, flag ON and OFF', function (array $extra, string $route, string $event, string $table, string $action, bool $on) {
    dponFlag($on);
    $doctor = dponDoctor(...$extra);

    // The account really is past the route permission and the oversight gates.
    expect($doctor->can('clinic-oversight.export', 'view_clinical_records_readonly'))->toBeTrue();

    foreach ([true, false] as $json) {
        $missing = dponObservable(dponSend($doctor, route($route, DPON_MISSING_ID), $json));
        expect($missing['status'])->toBe(403);

        if ($json) {
            expect(json_decode($missing['body'], true))->toBe(['message' => DoctorRoomScopeService::CLINICAL_PRINT_DENIED_MESSAGE]);
        }

        foreach (['visit', 'chartless', 'outside'] as $subject) {
            $id = (int) $this->{$subject}->id;
            $response = dponSend($doctor, route($route, $id), $json);

            expect(dponObservable($response))->toBe($missing, "{$subject} ".($json ? 'JSON' : 'HTML'))
                ->and((string) $response->getContent())->not->toContain('Pasien Uji Sintetis Oversight');
        }
    }

    // Nothing was served, so nothing was recorded as served.
    expect(dponAudits('OVERSIGHT_%'))->toBe(0);
})->with(dponProhibited())->with(dponDoors())->with(['flag ON' => [true], 'flag OFF' => [false]]);

it('O1-02 a refused attempt on a record in oversight scope writes one identifiers-only audit row; a missing or out-of-scope one writes none', function (array $extra, string $route, string $event, string $table, string $action) {
    $doctor = dponDoctor(...$extra);

    dponSend($doctor, route($route, $this->visit->id))->assertForbidden();

    $row = DB::table('sys_audit_logs')->where('action', $event)->sole();
    $values = json_decode((string) $row->new_values, true);
    expect($row->entity_type)->toBe($table)
        ->and((int) $row->entity_id)->toBe((int) ($table === 'trx_odontograms' ? $this->odontogram->id : $this->visit->id))
        ->and((int) $row->performed_by)->toBe((int) $doctor->id)
        ->and($values['action'])->toBe($action)
        ->and(array_diff(array_keys($values), ['action', 'visit_status', 'clinic_visit_id']))->toBe([]);

    $before = DB::table('sys_audit_logs')->count();
    dponSend($doctor, route($route, DPON_MISSING_ID))->assertForbidden();
    dponSend($doctor, route($route, $this->outside->id))->assertForbidden();
    expect(DB::table('sys_audit_logs')->count())->toBe($before);

    // No chart, nothing to name on the odontogram door.
    dponSend($doctor, route($route, $this->chartless->id))->assertForbidden();
    expect(DB::table('sys_audit_logs')->count())->toBe($before + ($table === 'trx_odontograms' ? 0 : 1));
})->with(dponProhibited())->with(dponDoors());

it('O1-03 a plain Doctor is refused by the route permission first, for an existing and a missing visit', function (string $route) {
    $doctor = dponDoctor();

    $existing = dponObservable(dponSend($doctor, route($route, $this->visit->id), true));
    $missing = dponObservable(dponSend($doctor, route($route, DPON_MISSING_ID), true));

    expect($missing['status'])->toBe(403)
        ->and($existing)->toBe($missing)
        ->and(dponAudits('DOCTOR_PRINT_%'))->toBe(0);
})->with(dponDoors());

it('O1-04 one oversight permission alone does not open a door to a Doctor (no escalation)', function (string $permission, string $route) {
    $doctor = dponDoctor();
    $doctor->givePermissionTo($permission);

    dponSend($doctor->refresh(), route($route, $this->visit->id), true)->assertForbidden();
    expect(dponAudits('OVERSIGHT_%'))->toBe(0);
})->with(['view_clinical_records_readonly', 'export_oversight_data'])->with(dponDoors());

it('O1-05 the controller still refuses a Doctor without the route middleware (defence in depth), and the existence signal returns', function (string $route, string $event, string $table, string $action) {
    $doctor = dponDoctor('Finance Klinik');
    $this->withoutMiddleware([RefuseDoctorClinicalPrintBeforeBinding::class, EnsureRmeOnlineContext::class]);

    dponSend($doctor, route($route, $this->visit->id), true)
        ->assertForbidden()
        ->assertExactJson(['message' => DoctorRoomScopeService::CLINICAL_PRINT_DENIED_MESSAGE]);
    expect(dponAudits($event))->toBe(1)->and(dponAudits('OVERSIGHT_%'))->toBe(0);

    // The negative control: the lookup alone answers a missing id 404.
    dponSend($doctor, route($route, DPON_MISSING_ID), true)->assertNotFound();
})->with(dponDoors());

/*
|--------------------------------------------------------------------------
| Nothing else changes
|--------------------------------------------------------------------------
*/

it('O1-06 the plain oversight roles still print, with the branch scope and the missing-chart 404 unchanged, flag ON and OFF', function (string $role, bool $on) {
    dponFlag($on);
    $user = User::factory()->create()->assignRole($role);

    foreach (dponDoors() as [$route]) {
        dponSend($user, route($route, $this->visit->id))->assertOk();
        dponSend($user, route($route, $this->outside->id))->assertNotFound();
        dponSend($user, route($route, DPON_MISSING_ID))->assertNotFound();
    }

    dponSend($user, route('oversight.rme.visits.print', $this->chartless->id))->assertOk();
    dponSend($user, route('oversight.rme.visits.odontogram.print', $this->chartless->id))->assertNotFound();

    // One output audit row per served document: three, plus the chartless print.
    expect(dponAudits('OVERSIGHT_%'))->toBe(4)->and(dponAudits('DOCTOR_PRINT_%'))->toBe(0);
})->with(['Finance Klinik', 'Data Analyst'])->with(['flag ON' => [true], 'flag OFF' => [false]]);

it('O1-07 a Doctor who holds a canonical exempt role keeps the access that role had', function (array $extra, int $status) {
    $doctor = dponDoctor(...$extra);
    $this->withoutMiddleware(EnsureRmeOnlineContext::class);

    foreach (dponDoors() as [$route]) {
        dponSend($doctor, route($route, $this->visit->id))->assertStatus($status);
    }

    expect(dponAudits('DOCTOR_PRINT_%'))->toBe(0);
})->with([
    'Super Admin' => [['Super Admin'], 200],
    'Owner + Finance Klinik' => [['Owner', 'Finance Klinik'], 200],
    'Supervisor RME + Data Analyst' => [['Supervisor RME', 'Data Analyst'], 200],
    // Exempt, but these roles never held the oversight export: not escalated.
    'Owner' => [['Owner'], 403],
    'Supervisor RME' => [['Supervisor RME'], 403],
]);

it('O1-08 the prescription print stays open to a Doctor with oversight access, and the visit screen offers only that control', function (array $extra) {
    RmePrescription::factory()->create(['clinic_visit_id' => $this->visit->id, 'branch_id' => $this->branch->id]);
    $doctor = dponDoctor(...$extra);

    dponSend($doctor, route('oversight.rme.visits.prescription.print', $this->visit->id))->assertOk();

    $screen = dponSend($doctor, route('oversight.rme.visits.show', $this->visit->id))->assertOk();
    $screen->assertSee(route('oversight.rme.visits.prescription.print', $this->visit->id), false);
    foreach (dponDoors() as [$route]) {
        $screen->assertDontSee(route($route, $this->visit->id), false);
    }

    $analyst = User::factory()->create()->assignRole('Data Analyst');
    $screen = dponSend($analyst, route('oversight.rme.visits.show', $this->visit->id))->assertOk();
    foreach ([...array_column(dponDoors(), 0), 'oversight.rme.visits.prescription.print'] as $route) {
        $screen->assertSee(route($route, $this->visit->id), false);
    }
})->with(dponProhibited());

it('O1-09 an unauthenticated request is sent to the login screen for both ids', function (string $route) {
    dponSend(null, route($route, $this->visit->id))->assertRedirect(route('login'));
    dponSend(null, route($route, DPON_MISSING_ID))->assertRedirect(route('login'));
})->with(dponDoors());

it('O1-10 exactly seventeen routes carry the Doctor print refusal, and no prescription route does', function () {
    $carrying = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => collect($route->gatherMiddleware())
            ->contains(fn ($m) => is_string($m) && str_starts_with($m, 'clinical-print.doctor-deny:')))
        ->map(fn ($route) => $route->getName())->sort()->values()->all();

    expect($carrying)->toBe([
        'oversight.legacy.odontogram.print',
        'oversight.legacy.odontogram.source',
        'oversight.legacy.rme.pdf',
        'oversight.legacy.rme.print',
        'oversight.legacy.rme.source',
        'oversight.rme.visits.odontogram.print',
        'oversight.rme.visits.pdf',
        'oversight.rme.visits.print',
        'rme.consents.print',
        'rme.legacy-odontograms.source',
        'rme.legacy-records.export',
        'rme.legacy-records.print',
        'rme.legacy-records.source',
        'rme.odontograms.print',
        'rme.visits.pdf',
        'rme.visits.print',
        'settings.rme.legacy-imports.source',
    ])->toHaveCount(17);
});
