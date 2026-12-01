<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| DMS-RME-COMPREHENSIVE-CLOSURE-1 memo M2.1/M2.2 — rule 243 §2.10 "Existence",
| review M-1 and LOW-3: the route permission and the device gates answer
| before route-model binding
|--------------------------------------------------------------------------
| Spatie's permission / role middleware and the two device-session gates ran
| after SubstituteBindings, so an account they refuse got 404 for an id that
| does not exist but their refusal for one that exists. The seeded Doctor lacks
| the route permission on consent, patient master-data and cashier routes, so
| this reached every Doctor, flag ON and OFF. bootstrap/app.php now raises them
| above SubstituteBindings (after the session gates, in their order). Holders
| of the permission, the exempt roles and `can:` are unchanged; nothing is
| granted.
|
| Selected by the existing `DoctorPatientScope` critical-gate token in both
| runner variants; declared in critical_gate_mandatory_suites. Helper prefix
| `dpag` is unique (the critical gate loads every suite into one process).
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\Clinic\Models\Clinic;
use App\Modules\ClinicRoom\Models\ClinicRoom;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\DoctorDevice\Services\DoctorAppLoginGate;
use App\Modules\Patient\Models\Patient;
use App\Support\Android\AndroidDoctorEnforcementScope;
use App\Support\Storage\ClinicalEvidenceStorage;
use Carbon\Carbon;
use Database\Seeders\BranchSeeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;

const DPAG_FLAG = 'rme.doctor_encounter_scope';

/** An id no record holds (inside the route-key pattern, so it reaches route-model binding). */
const DPAG_MISSING_ID = 987654321;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC')); // 10:00 WITA
    config()->set('app.debug', false);

    test()->seed(BranchSeeder::class);
    seedAccessControl();
    Storage::fake(ClinicalEvidenceStorage::diskName());
    Storage::fake('public');

    $branch = Branch::factory()->create(['code' => 'AG01', 'is_rme_enabled' => true]);
    $room = ClinicRoom::factory()->create(['branch_id' => $branch->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
    $clinic = Clinic::factory()->create();
    $doctor = Doctor::factory()->create(['clinic_id' => $clinic->id, 'branch_id' => $branch->id, 'name' => 'drg. Dokter Gerbang Akun']);
    // The SEEDED Doctor role only: no permission is granted directly.
    $user = User::factory()->create()->assignRole('Doctor');
    $doctor->update(['user_id' => $user->id]);
    $doctor->branches()->sync([(int) $branch->id]);
    rmeMakeDoctorOnline($doctor, $branch, $room, $user);

    $patient = Patient::factory()->create(['branch_id' => $branch->id]);
    test()->dpagBranch = $branch;
    test()->dpagDoctorUser = $user->refresh();
    test()->dpagPatient = $patient;
    test()->dpagVisit = ClinicVisit::factory()->create([
        'branch_id' => $branch->id,
        'patient_id' => $patient->id,
        'doctor_id' => $doctor->id,
        'clinic_room_id' => $room->id,
        'status' => ClinicVisit::STATUS_IN_PROGRESS,
        'visit_date' => '2026-11-17',
    ])->refresh();
});

afterEach(function () {
    Carbon::setTestNow();
});

function dpagFlag(bool $on): void
{
    $flags = config('feature_flags.flags', []);
    $flags[DPAG_FLAG]['default'] = $on;
    $flags[DPAG_FLAG]['env_value'] = null;
    config()->set('feature_flags.flags', $flags);
}

/**
 * Representative routes whose permission the seeded Doctor lacks: method, the
 * permission, the URL for an id that does not exist, the URL for one that exists.
 *
 * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
 */
function dpagRoutes(): array
{
    $m = DPAG_MISSING_ID;
    $visit = test()->dpagVisit;

    return [
        'consent store' => ['POST', 'manage_rme_consents', route('rme.visits.consent.store', $m), route('rme.visits.consent.store', $visit)],
        'patient master data update' => ['PUT', 'manage patients', route('settings.patients.update', $m), route('settings.patients.update', test()->dpagPatient)],
        'cashier invoice store' => ['POST', 'manage_rme_billing', route('rme.cashier.store', $m), route('rme.cashier.store', $visit)],
    ];
}

/**
 * What a client can observe of a response, minus what differs on every request
 * (the Date header, the per-request id, the encrypted cookie VALUES).
 *
 * @return array<string, mixed>
 */
function dpagObservable(TestResponse $response): array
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

    return ['status' => $response->getStatusCode(), 'headers' => $headers, 'cookies' => $cookies, 'body' => $response->getContent()];
}

function dpagSend(User $viewer, string $method, string $url, bool $json): TestResponse
{
    return $json ? test()->actingAs($viewer)->json($method, $url) : test()->actingAs($viewer)->call($method, $url);
}

/*
|--------------------------------------------------------------------------
| 1 — M-1: the route permission answers before binding
|--------------------------------------------------------------------------
*/

it('DPAG-01 gives the seeded Doctor one 403 for a missing and an existing record on a route whose permission it lacks', function (bool $on) {
    dpagFlag($on);
    $doctor = test()->dpagDoctorUser;

    foreach (dpagRoutes() as $surface => [$method, $permission, $missingUrl, $existingUrl]) {
        expect($doctor->can($permission))->toBeFalse("the seeded Doctor must lack {$permission}");

        foreach ([true, false] as $json) {
            $missing = dpagObservable(dpagSend($doctor, $method, $missingUrl, $json));
            $existing = dpagObservable(dpagSend($doctor, $method, $existingUrl, $json));

            expect($missing['status'])->toBe(403, "{$surface} json={$json}")
                ->and($existing)->toBe($missing, "{$surface} json={$json}");
        }
    }
})->with(['flag ON' => true, 'flag OFF' => false]);

it('DPAG-02 leaves a holder of the permission unchanged: a missing record is 404 from binding, an existing one reaches validation', function (bool $on) {
    dpagFlag($on);

    $patients = userWith(['manage patients']);
    $patients->assignRole('Admin Klinik');
    rmeMakeAdminClinicActive($patients, test()->dpagBranch);

    test()->actingAs($patients->fresh())->putJson(route('settings.patients.update', DPAG_MISSING_ID), [])
        ->assertNotFound()
        ->assertJsonPath('message', sprintf('No query results for model [%s] %d', Patient::class, DPAG_MISSING_ID));
    test()->actingAs($patients->fresh())->putJson(route('settings.patients.update', test()->dpagPatient), [])
        ->assertUnprocessable();
})->with(['flag ON' => true, 'flag OFF' => false]);

it('DPAG-03 leaves the exempt roles unchanged and grants nobody a route they lacked', function (string $role) {
    dpagFlag(true);
    $user = User::factory()->create()->assignRole($role);

    foreach (dpagRoutes() as $surface => [$method, $permission, $missingUrl, $existingUrl]) {
        $missing = dpagSend($user, $method, $missingUrl, json: true);

        if ($user->can($permission)) {
            // Super Admin passes every permission (Gate::before): binding answers, as before.
            expect($missing->getStatusCode())->toBe(404, "{$role} {$surface}");
        } else {
            expect($missing->getStatusCode())->toBe(403, "{$role} {$surface}")
                ->and(dpagSend($user, $method, $existingUrl, json: true)->getStatusCode())->toBe(403, "{$role} {$surface}");
        }
    }
})->with(['Super Admin', 'Supervisor RME', 'Owner']);

/*
|--------------------------------------------------------------------------
| 2 — LOW-3: the device gate answers before binding
|--------------------------------------------------------------------------
*/

it('DPAG-04 gives a Doctor whose session is not device-bound one answer for a missing and an existing visit (enforcement armed)', function (bool $json) {
    $flags = config('feature_flags.flags', []);
    $flags[DoctorAppLoginGate::ENFORCEMENT_FLAG]['default'] = true;
    $flags[DoctorAppLoginGate::ENFORCEMENT_FLAG]['env_value'] = true;
    config()->set('feature_flags.flags', $flags);
    config()->set('doctor_device_enforcement.scope', array_replace_recursive(
        (array) config('doctor_device_enforcement.scope'),
        ['mode' => AndroidDoctorEnforcementScope::MODE_UNSCOPED],
    ));
    config()->set('android_release.enforcement.scope', array_merge(
        (array) config('android_release.enforcement.scope'),
        ['global_permitted' => true],
    ));
    $doctor = test()->dpagDoctorUser;

    $missing = dpagObservable(dpagSend($doctor, 'GET', route('rme.visits.show', DPAG_MISSING_ID), $json));
    $existing = dpagObservable(dpagSend($doctor, 'GET', route('rme.visits.show', test()->dpagVisit), $json));

    expect($missing['status'])->not->toBe(404)
        ->and($missing['status'])->not->toBe(200)
        ->and($existing)->toBe($missing);
})->with(['JSON' => true, 'HTML' => false]);
