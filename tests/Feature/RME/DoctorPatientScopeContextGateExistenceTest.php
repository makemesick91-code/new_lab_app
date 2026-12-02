<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| DMS-RME-COMPREHENSIVE-CLOSURE-1 memo M2.1/M2.2 — rule 243 §2.10 "Existence",
| status-code signal (a): the online-context gate answers before route-model
| binding
|--------------------------------------------------------------------------
| EnsureRmeOnlineContext was appended to the web group after SubstituteBindings,
| so an account that needs an online context and holds none got 404 for an id
| that does not exist but the context answer (403 JSON, 302 to the selector) for
| one that exists, with the flag ON and OFF. bootstrap/app.php now raises the four
| session gates (lease, active account, presence touch, context) above
| SubstituteBindings in the priority list as one block, so both ids get the
| context answer. Exempt roles, a live context and every other middleware's
| order are unchanged; the other context roles (Admin Klinik, Front Office,
| Perawat, Kasir) get the same closure, flag ON and OFF.
|
| Selected by the existing `DoctorPatientScope` critical-gate token in both
| runner variants; declared in critical_gate_mandatory_suites. Helper prefix
| `dpcg` is unique (the critical gate loads every suite into one process).
*/

use App\Http\Middleware\EnsureAccountIsActive;
use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\Clinic\Models\Clinic;
use App\Modules\ClinicRoom\Models\ClinicRoom;
use App\Modules\ClinicVisit\Middleware\RefuseDoctorVisitPrintBeforeBinding;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\DoctorAccess\Middleware\EnsureDoctorSessionLease;
use App\Modules\DoctorDevice\Middleware\EnsureDoctorDeviceSession;
use App\Modules\FrontOfficeDevice\Middleware\EnsureFrontOfficeDeviceSession;
use App\Modules\MedicalRecord\Models\MedicalRecord;
use App\Modules\Patient\Models\Patient;
use App\Modules\Prescription\Models\RmePrescription;
use App\Modules\RmeOnlineContext\Middleware\EnsureRmeOnlineContext;
use App\Modules\RmeOnlineContext\Middleware\TouchOnlineContextLastSeen;
use App\Modules\RmeOnlineContext\Services\UserOnlineContextService;
use App\Support\Storage\ClinicalEvidenceStorage;
use Carbon\Carbon;
use Database\Seeders\BranchSeeder;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

const DPCG_FLAG = 'rme.doctor_encounter_scope';

/** An id no record holds (inside the route-key pattern, so it reaches route-model binding). */
const DPCG_MISSING_ID = 987654321;

/** A UUID no record holds (patient merge cases are keyed by UUID). */
const DPCG_MISSING_UUID = 'ffffffff-ffff-4fff-8fff-ffffffffffff';

const DPCG_CONTEXT_JSON = 'Pilih cabang dan ruangan (dokter) atau cabang (admin klinik/perawat/kasir) terlebih dahulu.';

const DPCG_CONTEXT_FLASH = 'Lengkapi konteks kerja online Anda terlebih dahulu.';

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC')); // 10:00 WITA
    // Production renders without debug output; the bodies compared are those.
    config()->set('app.debug', false);

    test()->seed(BranchSeeder::class);
    seedAccessControl();
    Storage::fake(ClinicalEvidenceStorage::diskName());
    Storage::fake('public');

    test()->dpcgBranch = Branch::factory()->create(['code' => 'CG01', 'is_rme_enabled' => true]);
    $clinic = Clinic::factory()->create();

    foreach (['A', 'B'] as $name) {
        $room = ClinicRoom::factory()->create(['branch_id' => test()->dpcgBranch->id, 'status' => ClinicRoom::STATUS_ACTIVE]);
        $doctor = Doctor::factory()->create(['clinic_id' => $clinic->id, 'branch_id' => test()->dpcgBranch->id, 'name' => 'drg. Dokter '.$name.' Konteks']);
        $user = User::factory()->create()->assignRole('Doctor');
        $doctor->update(['user_id' => $user->id]);
        $doctor->branches()->sync([(int) test()->dpcgBranch->id]);
        rmeMakeDoctorOnline($doctor, test()->dpcgBranch, $room, $user);
        $user->givePermissionTo(['view_clinic_visits', 'manage_clinic_visits', 'send_prescription_whatsapp']);

        test()->{'dpcgRoom'.$name} = $room;
        test()->{'dpcgDoctor'.$name} = $doctor->refresh();
        test()->{'dpcgUser'.$name} = $user->refresh();
    }

    // A has no online context from here on (signed out of the selector).
    app(UserOnlineContextService::class)->markOffline(test()->dpcgUserA);

    $patient = Patient::factory()->create(['branch_id' => test()->dpcgBranch->id]);
    $visit = ClinicVisit::factory()->create([
        'branch_id' => test()->dpcgBranch->id,
        'patient_id' => $patient->id,
        'doctor_id' => test()->dpcgDoctorB->id,
        'clinic_room_id' => test()->dpcgRoomB->id,
        'status' => ClinicVisit::STATUS_IN_PROGRESS,
        'visit_date' => '2026-11-17',
    ])->refresh();
    $sheet = MedicalRecord::factory()->create([
        'clinic_visit_id' => $visit->id,
        'branch_id' => $visit->branch_id,
        'patient_id' => $visit->patient_id,
        'doctor_id' => $visit->doctor_id,
        'canonical_visit_id' => $visit->id,
    ])->refresh();
    $prescription = RmePrescription::factory()->create(['clinic_visit_id' => $visit->id, 'branch_id' => $visit->branch_id])->refresh();

    test()->dpcgExisting = compact('visit', 'sheet', 'prescription');
});

afterEach(function () {
    Carbon::setTestNow();
});

function dpcgFlag(bool $on): void
{
    $flags = config('feature_flags.flags', []);
    $flags[DPCG_FLAG]['default'] = $on;
    $flags[DPCG_FLAG]['env_value'] = null;
    config()->set('feature_flags.flags', $flags);
}

/**
 * Each surface: method, the URL for ids that do not exist, the URL for ids that exist.
 *
 * @return array<string, array{0: string, 1: string, 2: string}>
 */
function dpcgSurfaces(): array
{
    $e = test()->dpcgExisting;
    $m = DPCG_MISSING_ID;

    return [
        'visit page' => ['GET', route('rme.visits.show', $m), route('rme.visits.show', $e['visit'])],
        'visit update' => ['PATCH', route('rme.visits.update', $m), route('rme.visits.update', $e['visit'])],
        'sheet update' => ['PATCH', route('rme.visits.medical-record.update', [$m, $m]), route('rme.visits.medical-record.update', [$e['visit'], $e['sheet']])],
        'prescription WhatsApp' => ['POST', route('rme.prescriptions.whatsapp.send', $m), route('rme.prescriptions.whatsapp.send', $e['prescription'])],
    ];
}

/**
 * What a client can observe of a response, minus what differs on every request:
 * the Date header, the per-request id and the encrypted cookie VALUES (their
 * names and attributes are compared).
 *
 * @return array<string, mixed>
 */
function dpcgObservable(TestResponse $response): array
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

    return [
        'status' => $response->getStatusCode(),
        'headers' => $headers,
        'cookies' => $cookies,
        'body' => $response->getContent(),
        'flash' => session('error'),
    ];
}

function dpcgRequest(User $viewer, string $method, string $url, bool $json): TestResponse
{
    session()->forget('error');

    return $json
        ? test()->actingAs($viewer)->json($method, $url)
        : test()->actingAs($viewer)->call($method, $url);
}

/**
 * The router with the application's middleware groups and priority: they reach
 * the router when the HTTP kernel is built, which no request has done yet here.
 */
function dpcgRouter(): Router
{
    app(HttpKernel::class);

    return app(Router::class);
}

/** Does the route resolve at least one parameter by route-model (or enum) binding? */
function dpcgBindsAParameter(RoutingRoute $route, Router $router): bool
{
    foreach ($route->parameterNames() as $name) {
        if ($router->getBindingCallback($name) !== null) {
            return true;
        }

        foreach ($route->signatureParameters() as $parameter) {
            $type = $parameter->getType();

            if (! $type instanceof ReflectionNamedType || $type->isBuiltin()) {
                continue;
            }

            $bindable = is_subclass_of($type->getName(), UrlRoutable::class)
                || is_subclass_of($type->getName(), BackedEnum::class);

            if ($bindable && in_array($name, [$parameter->getName(), Str::snake($parameter->getName())], true)) {
                return true;
            }
        }
    }

    return false;
}

/*
|--------------------------------------------------------------------------
| 1 — the gap: one answer for a missing id and an existing one
|--------------------------------------------------------------------------
*/

it('DPCG-01 gives a Doctor without an online context one JSON answer for a missing and an existing record', function (bool $on) {
    dpcgFlag($on);
    $a = test()->dpcgUserA;

    foreach (dpcgSurfaces() as $surface => [$method, $missingUrl, $existingUrl]) {
        $missing = dpcgObservable(dpcgRequest($a, $method, $missingUrl, json: true));
        $existing = dpcgObservable(dpcgRequest($a, $method, $existingUrl, json: true));

        expect($missing['status'])->toBe(403, $surface)
            ->and(json_decode((string) $missing['body'], true))->toBe(['message' => DPCG_CONTEXT_JSON], $surface)
            ->and($missing)->toBe($existing, $surface);
    }
})->with(['flag ON' => true, 'flag OFF' => false]);

it('DPCG-02 redirects a Doctor without an online context to the selector for a missing and an existing record alike (HTML)', function (bool $on) {
    dpcgFlag($on);
    $a = test()->dpcgUserA;

    foreach (dpcgSurfaces() as $surface => [$method, $missingUrl, $existingUrl]) {
        $missing = dpcgObservable(dpcgRequest($a, $method, $missingUrl, json: false));
        $existing = dpcgObservable(dpcgRequest($a, $method, $existingUrl, json: false));

        expect($missing['status'])->toBe(302, $surface)
            ->and($missing['headers']['location'] ?? null)->toBe([route('rme.online-context.select')], $surface)
            ->and($missing['flash'])->toBe(DPCG_CONTEXT_FLASH, $surface)
            ->and($missing)->toBe($existing, $surface);
    }
})->with(['flag ON' => true, 'flag OFF' => false]);

it('DPCG-03 answers the context gate before binding on every context-gated route that binds a record', function () {
    $router = dpcgRouter();
    $exempt = (new ReflectionClassConstant(EnsureRmeOnlineContext::class, 'EXEMPT_ROUTE_NAMES'))->getValue();
    $a = test()->dpcgUserA;
    $checked = 0;
    $answeredBeforeTheGate = [];

    foreach ($router->getRoutes()->getRoutes() as $route) {
        if (! in_array(EnsureRmeOnlineContext::class, $router->gatherRouteMiddleware($route), true)
            || in_array($route->getName(), $exempt, true)
            || ! dpcgBindsAParameter($route, $router)) {
            continue;
        }

        $method = $route->methods()[0];
        $uri = null;

        // A numeric key, or a UUID key (patient merge cases); a route whose
        // constraint refuses both never reaches a middleware: not this signal.
        foreach ([(string) DPCG_MISSING_ID, DPCG_MISSING_UUID] as $missingKey) {
            $candidate = '/'.ltrim((string) preg_replace('/\{[^}]+\}/', $missingKey, $route->uri()), '/');

            try {
                if ($router->getRoutes()->match(Request::create($candidate, $method)) === $route) {
                    $uri = $candidate;
                    break;
                }
            } catch (HttpExceptionInterface) {
                // No route for this key shape; try the next one.
            }
        }

        if ($uri === null) {
            continue;
        }

        $checked++;
        $response = dpcgRequest($a, $method, $uri, json: true);

        if ($response->getStatusCode() !== 403 || $response->json('message') !== DPCG_CONTEXT_JSON) {
            $answeredBeforeTheGate[] = $method.' '.($route->getName() ?? $route->uri()).' => '.$response->getStatusCode();
        }
    }

    expect($checked)->toBeGreaterThan(350)
        ->and($answeredBeforeTheGate)->toBe([]);
});

/*
|--------------------------------------------------------------------------
| 2 — what does not change
|--------------------------------------------------------------------------
*/

it('DPCG-04 leaves the exempt roles unchanged: a missing record is 404, an existing one opens', function (bool $on, string $role) {
    dpcgFlag($on);
    $user = userWith(['view_clinic_visits', 'manage_clinic_visits']);
    $user->assignRole($role);
    $existing = test()->dpcgExisting['visit'];

    test()->actingAs($user)->getJson(route('rme.visits.show', DPCG_MISSING_ID))
        ->assertNotFound()
        ->assertJsonPath('message', sprintf('No query results for model [%s] %d', ClinicVisit::class, DPCG_MISSING_ID));
    test()->actingAs($user)->get(route('rme.visits.show', DPCG_MISSING_ID))->assertNotFound();
    test()->actingAs($user)->get(route('rme.visits.show', $existing))->assertOk();
})->with(['flag ON' => true, 'flag OFF' => false])->with(['Super Admin', 'Supervisor RME', 'Owner']);

it('DPCG-05 leaves a Doctor with a live context unchanged: a missing record is 404 from binding', function (bool $on) {
    dpcgFlag($on);
    $b = test()->dpcgUserB;

    $missing = test()->actingAs($b)->getJson(route('rme.visits.show', DPCG_MISSING_ID))->assertNotFound();
    expect($missing->json('message'))->toBe($on
        ? 'Not Found' // rule 243 §2.10, the neutral 404 (PR #722)
        : sprintf('No query results for model [%s] %d', ClinicVisit::class, DPCG_MISSING_ID));

    test()->actingAs($b)->get(route('rme.visits.show', test()->dpcgExisting['visit']))->assertOk();
})->with(['flag ON' => true, 'flag OFF' => false]);

it('DPCG-06 closes the same signal for the other context roles, flag ON and OFF (the recorded change)', function (bool $on, string $role) {
    dpcgFlag($on);
    $user = userWith(['view_clinic_visits']);
    $user->assignRole($role);
    $missingUrl = route('rme.visits.show', DPCG_MISSING_ID);
    $existingUrl = route('rme.visits.show', test()->dpcgExisting['visit']);

    foreach ([true, false] as $json) {
        $missing = dpcgObservable(dpcgRequest($user, 'GET', $missingUrl, $json));
        $existing = dpcgObservable(dpcgRequest($user, 'GET', $existingUrl, $json));

        expect($missing['status'])->toBe($json ? 403 : 302, $role)
            ->and($missing)->toBe($existing, $role);
    }
})->with(['flag ON' => true, 'flag OFF' => false])->with(['Admin Klinik', 'Front Office', 'Perawat', 'Kasir']);

it('DPCG-07 runs every account gate before binding: session gates, device gates, then route permissions; `can:` after', function () {
    $router = dpcgRouter();
    $block = [
        EnsureDoctorSessionLease::class, EnsureAccountIsActive::class, TouchOnlineContextLastSeen::class,
        EnsureRmeOnlineContext::class, EnsureDoctorDeviceSession::class, EnsureFrontOfficeDeviceSession::class,
    ];
    $spatie = [PermissionMiddleware::class, RoleMiddleware::class, RoleOrPermissionMiddleware::class];
    // Rule 243 §2.10 residual 2 — the doctor visit-print refusal (account only) joins the pre-binding gates.
    $spatie[] = RefuseDoctorVisitPrintBeforeBinding::class;
    $isSpatie = static fn (string $m): bool => in_array(explode(':', $m, 2)[0], $spatie, true);
    $checked = 0;
    $withPermission = 0;

    foreach ($router->getRoutes()->getRoutes() as $route) {
        $order = array_values(array_filter($router->gatherRouteMiddleware($route), 'is_string'));
        $bindings = array_search(SubstituteBindings::class, $order, true);

        if ($bindings === false || ! in_array(EnsureRmeOnlineContext::class, $order, true)) {
            continue;
        }

        $checked++;
        $name = $route->getName() ?? $route->uri();
        $positions = array_map(static fn (string $gate): int|false => array_search($gate, $order, true), $block);

        // The six gates, contiguous and in their documented order.
        expect($positions)->toBe(range($positions[0], $positions[0] + 5), $name);

        // Then the route's own permission / role checks, then binding: nothing else in between.
        $between = array_slice($order, $positions[5] + 1, $bindings - $positions[5] - 1);
        expect(array_values(array_filter($between, static fn (string $m): bool => ! $isSpatie($m))))->toBe([], $name);
        $withPermission += $between === [] ? 0 : 1;

        // No account gate after binding; `can:` (it asks a policy about the record) only after it.
        foreach (array_slice($order, $bindings + 1) as $after) {
            expect($isSpatie($after) || in_array($after, $block, true))->toBeFalse($name.': '.$after);
        }
        foreach ($order as $i => $m) {
            if (explode(':', $m, 2)[0] === Authorize::class) {
                expect($i)->toBeGreaterThan($bindings, $name);
            }
        }

        $auth = array_search(Authenticate::class, $order, true);
        if ($auth !== false) {
            expect($auth)->toBeLessThan($positions[0], $name);
        }
    }

    expect($checked)->toBeGreaterThan(800)
        ->and($withPermission)->toBeGreaterThan(500);
});
