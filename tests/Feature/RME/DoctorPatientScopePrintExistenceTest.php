<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Rule 243 §2.10 residual 2 — the Doctor print refusal answers before binding
|--------------------------------------------------------------------------
| A Doctor is never allowed to print or download the RME (rule 138 §18, rule
| 243 §1). ClinicVisitPolicy::print refused it with 403 only after route-model
| binding had found the visit, while a visit id that does not exist answered
| 404: the print route told a Doctor which visit ids exist, in any branch, flag
| OFF and ON (assessment 68cq, residual 2).
|
| `clinical-print.doctor-deny:visit` (RefuseDoctorClinicalPrintBeforeBinding) now asks the
| same record-independent refusal before binding (OD-243-M1): one 403, same
| status, headers, cookies and body, for an existing and a missing id, JSON and
| HTML, on `rme.visits.print` and `rme.visits.pdf`. The prohibition is not
| widened or narrowed: print-permitted roles still print, other refusals are
| unchanged, the rule 138 §23 audit row is still written for an existing visit.
|
| Synthetic identities only. Selected by the existing `DoctorPatientScope`
| critical-gate token in both runner variants; declared in
| critical_gate_mandatory_suites. Helper prefix `dppx` is unique.
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\ClinicRoom\Models\ClinicRoom;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\LabOrder\Models\AuditLog;
use App\Modules\Patient\Models\Patient;
use App\Modules\RME\Middleware\RefuseDoctorClinicalPrintBeforeBinding;
use App\Modules\RME\Services\DoctorPatientScopeService;
use App\Modules\RME\Services\DoctorRoomScopeService;
use App\Support\Storage\ClinicalEvidenceStorage;
use Carbon\Carbon;
use Database\Seeders\BranchSeeder;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\SortedMiddleware;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;

/** An id no record holds (inside the route-key pattern, so it reaches the route). */
const DPPX_MISSING_ID = 987654323;

const DPPX_AUDIT_ACTION = 'DOCTOR_PRINT_RME_REJECTED';

beforeEach(function () {
    // 10:00 WITA on 2026-11-17 (CG-12, CG-20).
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC'));
    config()->set('app.debug', false);

    test()->seed(BranchSeeder::class);
    seedAccessControl();
    Storage::fake(ClinicalEvidenceStorage::diskName());

    dppxFlag(DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG, false);

    $b1 = Branch::factory()->create(['code' => 'PRX1', 'is_active' => true, 'is_rme_enabled' => true]);
    $b2 = Branch::factory()->create(['code' => 'PRX2', 'is_active' => true, 'is_rme_enabled' => true]);
    $room1 = ClinicRoom::factory()->create(['branch_id' => $b1->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    $room2 = ClinicRoom::factory()->create(['branch_id' => $b2->id, 'status' => ClinicRoom::STATUS_ACTIVE]);

    $recordA = Doctor::factory()->withAllowedBranches([$b1, $b2])->create(['name' => 'drg. Uji Cetak A']);
    $recordB = Doctor::factory()->withAllowedBranches([$b1, $b2])->create(['name' => 'drg. Uji Cetak B']);
    test()->dppxDoctor = rmeMakeDoctorOnline($recordA, $b1, $room1)->fresh();
    rmeMakeDoctorOnline($recordB, $b2, $room2);

    test()->dppxB1 = $b1;
    $today = clinicalToday()->toDateString();

    test()->dppxVisits = [
        'own completed' => dppxVisit($recordA, $b1, $room1, ClinicVisit::STATUS_COMPLETED, $today, 1),
        'own active' => dppxVisit($recordA, $b1, $room1, ClinicVisit::STATUS_IN_PROGRESS, $today, 2),
        'other branch active' => dppxVisit($recordB, $b2, $room2, ClinicVisit::STATUS_WAITING, $today, 3),
        'other branch completed' => dppxVisit($recordB, $b2, $room2, ClinicVisit::STATUS_COMPLETED, $today, 4),
    ];
});

afterEach(function () {
    Carbon::setTestNow();
});

function dppxFlag(string $key, bool $on): void
{
    $flags = config('feature_flags.flags', []);
    $flags[$key]['default'] = $on;
    $flags[$key]['env_value'] = null;
    config()->set('feature_flags.flags', $flags);
}

/** A visit of its own synthetic, clearly marked test patient. */
function dppxVisit(Doctor $doctor, Branch $branch, ClinicRoom $room, string $status, string $date, int $n): ClinicVisit
{
    $patient = Patient::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'Pasien Uji Sintetis Cetak '.$n,
        'medical_record_number' => 'DPPX-RM-'.str_pad((string) $n, 6, '0', STR_PAD_LEFT),
        'ktp_number' => '730000000001'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
    ]);

    return ClinicVisit::factory()->create([
        'branch_id' => $branch->id,
        'patient_id' => $patient->id,
        'doctor_id' => $doctor->id,
        'clinic_room_id' => $room->id,
        'status' => $status,
        'visit_date' => $date,
        'completed_at' => $status === ClinicVisit::STATUS_COMPLETED ? '2026-11-17 01:00:00' : null,
    ])->refresh();
}

function dppxV(string $name): ClinicVisit
{
    return test()->dppxVisits[$name];
}

/**
 * What a client can observe, minus what differs on every request (Date, the
 * request id, encrypted cookie VALUES) and the one key the request named.
 *
 * @return array<string, mixed>
 */
function dppxObservable(TestResponse $response, int|string $requestedKey): array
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

function dppxSend(User $viewer, string $url, bool $json): TestResponse
{
    test()->flushSession();

    return $json ? test()->actingAs($viewer)->getJson($url) : test()->actingAs($viewer)->get($url);
}

/*
|--------------------------------------------------------------------------
| The Doctor: one 403 for an existing and a missing visit
|--------------------------------------------------------------------------
*/

it('PX-01 a Doctor gets the same 403 for an existing visit and a missing id on the print and PDF routes, flag ON and OFF', function (bool $on, string $route, string $visit) {
    dppxFlag(DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG, $on);
    $doctor = test()->dppxDoctor;
    $record = dppxV($visit);

    foreach ([true, false] as $json) {
        $existing = dppxObservable(dppxSend($doctor, route($route, $record), $json), $record->getKey());
        $missing = dppxObservable(dppxSend($doctor, route($route, DPPX_MISSING_ID), $json), DPPX_MISSING_ID);

        expect($missing['status'])->toBe(403, "{$route} missing ".($json ? 'JSON' : 'HTML'))
            ->and($existing)->toBe($missing, "{$route} {$visit} ".($json ? 'JSON' : 'HTML'));

        if ($json) {
            expect(json_decode($existing['body'], true))->toBe(['message' => DoctorRoomScopeService::CLINICAL_PRINT_DENIED_MESSAGE]);
        }
    }
})->with(['flag ON' => [true], 'flag OFF' => [false]])
    ->with(['rme.visits.print', 'rme.visits.pdf'])
    ->with(['own completed', 'own active', 'other branch active', 'other branch completed']);

it('PX-02 the refused body never names the patient', function (string $visit) {
    $patient = dppxV($visit)->patient()->first();

    foreach (['rme.visits.print', 'rme.visits.pdf'] as $route) {
        foreach ([true, false] as $json) {
            $body = (string) dppxSend(test()->dppxDoctor, route($route, dppxV($visit)), $json)->assertForbidden()->getContent();

            expect($body)->not->toContain((string) $patient->name)
                ->not->toContain((string) $patient->medical_record_number)
                ->not->toContain((string) $patient->ktp_number);
        }
    }
})->with(['own completed', 'other branch active']);

it('PX-03 the rule 138 §23 audit row is still written for an existing visit, and nothing for a missing id', function () {
    $doctor = test()->dppxDoctor;
    $visit = dppxV('other branch completed');

    dppxSend($doctor, route('rme.visits.print', $visit), false)->assertForbidden();
    dppxSend($doctor, route('rme.visits.pdf', $visit), true)->assertForbidden();

    $rows = AuditLog::query()->where('action', DPPX_AUDIT_ACTION);
    expect((clone $rows)->where('entity_id', $visit->id)->count())->toBe(2);

    $before = AuditLog::query()->count();
    dppxSend($doctor, route('rme.visits.print', DPPX_MISSING_ID), false)->assertForbidden();
    expect(AuditLog::query()->count())->toBe($before)
        ->and(AuditLog::query()->where('entity_id', DPPX_MISSING_ID)->exists())->toBeFalse();
});

it('PX-04 the refusal runs before route-model binding on exactly the two visit print routes', function () {
    $kernel = app(Kernel::class);
    $router = app('router');

    foreach (['rme.visits.print', 'rme.visits.pdf'] as $name) {
        $route = Route::getRoutes()->getByName($name);
        $resolved = $router->resolveMiddleware($route->gatherMiddleware(), $route->excludedMiddleware());
        $ordered = array_values((new SortedMiddleware($kernel->getMiddlewarePriority(), $resolved))->all());
        $names = array_map(static fn ($m) => is_string($m) ? explode(':', $m)[0] : $m, $ordered);

        $deny = array_search(RefuseDoctorClinicalPrintBeforeBinding::class, $names, true);
        $bind = array_search(SubstituteBindings::class, $names, true);
        $auth = array_search(Authenticate::class, $names, true);

        expect($deny)->not->toBeFalse($name)
            ->and($bind)->not->toBeFalse($name)
            ->and($deny)->toBeLessThan($bind, $name)
            ->and($auth)->toBeLessThan($deny, $name);
    }

    // The visit door is on exactly these two routes (the other doors:
    // DoctorPatientScopeDocumentPrintExistenceTest DX-05).
    $users = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($r) => in_array('clinical-print.doctor-deny:visit', $r->gatherMiddleware(), true))
        ->map(fn ($r) => $r->getName())->values()->all();
    expect($users)->toEqualCanonicalizing(['rme.visits.print', 'rme.visits.pdf']);
});

/*
|--------------------------------------------------------------------------
| Nothing else changes
|--------------------------------------------------------------------------
*/

it('PX-05 print-permitted roles still print (the prohibition is not widened)', function (string $role) {
    $viewer = match ($role) {
        'Admin Klinik' => tap(userInRole('Admin Klinik'), fn (User $u) => rmeMakeAdminClinicActive($u, test()->dppxB1))->fresh(),
        'Front Office' => tap(User::factory()->create(), fn (User $u) => rmeMakeFrontOfficeActive($u, test()->dppxB1))->fresh(),
        default => userInRole($role),
    };

    dppxSend($viewer, route('rme.visits.print', dppxV('own completed')), false)->assertOk();
})->with(['Admin Klinik', 'Front Office', 'Supervisor RME', 'Super Admin']);

it('PX-06 a Doctor who also holds Supervisor RME is exempt exactly as before and prints', function () {
    $doctor = test()->dppxDoctor;
    $doctor->assignRole('Supervisor RME');

    dppxSend($doctor->fresh(), route('rme.visits.print', dppxV('own completed')), false)->assertOk();
});

it('PX-07 other roles\' print refusals are unchanged', function () {
    // Admin Klinik on another branch's visit: the rule 243 §2.10 (c) 404 of a missing visit.
    $admin = tap(userInRole('Admin Klinik'), fn (User $u) => rmeMakeAdminClinicActive($u, test()->dppxB1))->fresh();
    $visit = dppxV('other branch completed');

    foreach ([true, false] as $json) {
        $existing = dppxObservable(dppxSend($admin, route('rme.visits.print', $visit), $json), $visit->getKey());
        $missing = dppxObservable(dppxSend($admin, route('rme.visits.print', DPPX_MISSING_ID), $json), DPPX_MISSING_ID);
        expect($missing['status'])->toBe(404)->and($existing)->toBe($missing);
    }

    // No route permission (a lab role): the route permission's 403, before binding, for both ids.
    $technician = userInRole('Technician');
    $existing = dppxObservable(dppxSend($technician, route('rme.visits.print', $visit), true), $visit->getKey());
    $missing = dppxObservable(dppxSend($technician, route('rme.visits.print', DPPX_MISSING_ID), true), DPPX_MISSING_ID);
    expect($missing['status'])->toBe(403)->and($existing)->toBe($missing)
        ->and(json_decode($existing['body'], true)['message'] ?? null)->not->toBe(DoctorRoomScopeService::CLINICAL_PRINT_DENIED_MESSAGE);

    // A missing id for a print-permitted role is still the framework 404.
    dppxSend(userInRole('Supervisor RME'), route('rme.visits.print', DPPX_MISSING_ID), true)->assertNotFound();
});

it('PX-08 the policy and the controller still refuse a Doctor after binding (defence in depth)', function () {
    $doctor = test()->dppxDoctor;
    $decision = Gate::forUser($doctor)->inspect('print', dppxV('own completed'));

    expect($decision->denied())->toBeTrue()
        ->and($decision->message())->toBe(DoctorRoomScopeService::CLINICAL_PRINT_DENIED_MESSAGE);

    // Bypassing the route middleware leaves the policy refusal in place.
    test()->withoutMiddleware(RefuseDoctorClinicalPrintBeforeBinding::class);
    dppxSend($doctor, route('rme.visits.print', dppxV('own completed')), true)
        ->assertForbidden()
        ->assertJson(['message' => DoctorRoomScopeService::CLINICAL_PRINT_DENIED_MESSAGE]);
});
