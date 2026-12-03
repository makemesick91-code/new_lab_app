<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Rule 243 §2.10 residual 2, extension — every other Doctor print door
|--------------------------------------------------------------------------
| A Doctor never prints or downloads the odontogram, the PTM (consent), the
| published legacy RME / legacy odontogram archives or their staging source
| (rule 138 §18, rule 243 §1; a Doctor who also holds an intake or oversight
| role is still a Doctor). Those doors refused a Doctor with 403 only once
| binding or the controller's lookup had found the record, while an id naming
| no record answered 404: the refusal told which ids exist.
|
| `clinical-print.doctor-deny:<door>` (RefuseDoctorClinicalPrintBeforeBinding →
| DoctorPrintRefusalService) now asks the same record-independent refusal
| before the lookup (OD-243-M1): one 403, same status, headers, cookies and
| body, for an existing and a missing id, JSON and HTML, flag ON and OFF. The
| prohibition is not widened or narrowed: print-permitted roles still print,
| a Doctor holding Supervisor RME is exempt as before, and the existing audit
| row is written under exactly the conditions it was written before (never for
| a missing id, an out-of-scope or a VOID archive).
|
| The visit print/PDF doors: DoctorPatientScopePrintExistenceTest.
| Synthetic identities only. Selected by the `DoctorPatientScope` critical-gate
| token in both runner variants; declared in critical_gate_mandatory_suites.
| Helper prefix `dpdx` is unique.
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\ClinicRoom\Models\ClinicRoom;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Consent\Models\RmeVisitConsent;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\LegacyOdontogram\Models\LegacyOdontogramRecord;
use App\Modules\LegacyOdontogram\Models\LegacyOdontogramRecordPage;
use App\Modules\LegacyRme\Models\LegacyRmeImport;
use App\Modules\LegacyRme\Models\LegacyRmeRecord;
use App\Modules\LegacyRme\Models\LegacyRmeRecordPage;
use App\Modules\Odontogram\Models\Odontogram;
use App\Modules\Patient\Models\Patient;
use App\Modules\RME\Middleware\RefuseDoctorClinicalPrintBeforeBinding;
use App\Modules\RME\Services\DoctorPatientScopeService;
use App\Modules\RME\Services\DoctorPrintRefusalService;
use App\Modules\RME\Services\DoctorRoomScopeService;
use App\Modules\RmeOnlineContext\Middleware\EnsureRmeOnlineContext;
use App\Support\Storage\ClinicalEvidenceStorage;
use Carbon\Carbon;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\SortedMiddleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Symfony\Component\HttpFoundation\Cookie;

/** An id no record holds (inside the route-key pattern, so it reaches the route). */
const DPDX_MISSING_ID = 987654329;

const DPDX_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

beforeEach(function () {
    // 10:00 WITA on 2026-11-17 (CG-12, CG-20).
    Carbon::setTestNow(Carbon::parse('2026-11-17 02:00:00', 'UTC'));
    config()->set('app.debug', false);

    seedAccessControl();
    legacyRmeArchiveFlag(true);
    dpdxFlag(DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG, false);
    Storage::fake('legacy_rme_private');
    Storage::fake('legacy_odontogram_private');
    Storage::fake(ClinicalEvidenceStorage::diskName());

    // MAIN is never an RME branch.
    Branch::query()->where('code', Branch::MAIN_CODE)->update(['is_rme_enabled' => false]);

    $this->branch = Branch::factory()->create(['is_active' => true, 'is_rme_enabled' => true]);
    $this->otherBranch = Branch::factory()->create(['is_active' => true, 'is_rme_enabled' => true]);
    $this->room = ClinicRoom::factory()->create(['branch_id' => $this->branch->id, 'status' => ClinicRoom::STATUS_ACTIVE]);

    $this->doctorRecord = Doctor::factory()->withAllowedBranches([$this->branch])->create(['name' => 'drg. Uji Cetak Dokumen']);
    $this->doctor = rmeMakeDoctorOnline($this->doctorRecord, $this->branch, $this->room);
    // So the legacy odontogram door is reachable at all (the Doctor role holds
    // the legacy RME read permission already).
    $this->doctor->givePermissionTo('view_legacy_odontogram_archive');

    $this->patient = Patient::factory()->create([
        'branch_id' => $this->branch->id,
        'name' => 'Pasien Uji Sintetis Dokumen',
        'medical_record_number' => 'DPDX-RM-000001',
        'ktp_number' => '7300000000010001',
    ]);

    $this->visit = ClinicVisit::factory()->create([
        'branch_id' => $this->branch->id,
        'clinic_room_id' => $this->room->id,
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctorRecord->id,
        'status' => ClinicVisit::STATUS_IN_PROGRESS,
        'visit_date' => clinicalToday()->toDateString(),
    ]);

    $this->odontogram = Odontogram::factory()->create(['clinic_visit_id' => $this->visit->id, 'branch_id' => $this->branch->id]);
    $this->consent = RmeVisitConsent::factory()->create(['clinic_visit_id' => $this->visit->id]);
    $this->legacyRme = dpdxLegacyRme($this->patient, $this->branch, 'own');
    $this->legacyOdontogram = dpdxLegacyOdontogram($this->patient, $this->branch, 'own');
    $this->staging = dpdxStagingImport($this->patient, $this->branch);
});

afterEach(function () {
    Carbon::setTestNow();
});

function dpdxFlag(string $key, bool $on): void
{
    $flags = config('feature_flags.flags', []);
    $flags[$key]['default'] = $on;
    $flags[$key]['env_value'] = null;
    config()->set('feature_flags.flags', $flags);
}

function dpdxLegacyRme(Patient $patient, Branch $branch, string $tag): LegacyRmeRecord
{
    $record = LegacyRmeRecord::factory()->create([
        'patient_id' => $patient->id,
        'origin_branch_id' => $branch->id,
        'source_disk' => 'legacy_rme_private',
        'source_pdf_path' => "dpdx/{$tag}/rme-source.pdf",
        'page_count' => 1,
        'status' => LegacyRmeRecord::STATUS_PUBLISHED,
    ]);

    LegacyRmeRecordPage::factory()->create([
        'rme_legacy_record_id' => $record->id,
        'page_number' => 1,
        'background_disk' => 'legacy_rme_private',
        'background_path' => "dpdx/{$tag}/rme-page-1.png",
    ]);

    Storage::disk('legacy_rme_private')->put("dpdx/{$tag}/rme-source.pdf", legacyRmePdfBytes(1));
    Storage::disk('legacy_rme_private')->put("dpdx/{$tag}/rme-page-1.png", base64_decode(DPDX_PNG));

    return $record->refresh();
}

function dpdxLegacyOdontogram(Patient $patient, Branch $branch, string $tag): LegacyOdontogramRecord
{
    $record = LegacyOdontogramRecord::factory()->create([
        'patient_id' => $patient->id,
        'branch_id' => $branch->id,
        'source_disk' => 'legacy_odontogram_private',
        'source_pdf_path' => "dpdx/{$tag}/odo-source.pdf",
        'page_count' => 1,
    ]);

    LegacyOdontogramRecordPage::query()->create([
        'odontogram_legacy_record_id' => $record->id,
        'page_number' => 1,
        'width' => 1,
        'height' => 1,
        'dpi' => 200,
        'rotation' => 0,
        'image_disk' => 'legacy_odontogram_private',
        'image_path' => "dpdx/{$tag}/odo-page-1.png",
        'image_sha256' => str_repeat('c', 64),
    ]);

    Storage::disk('legacy_odontogram_private')->put("dpdx/{$tag}/odo-source.pdf", legacyRmePdfBytes(1));
    Storage::disk('legacy_odontogram_private')->put("dpdx/{$tag}/odo-page-1.png", base64_decode(DPDX_PNG));

    return $record->refresh();
}

function dpdxStagingImport(Patient $patient, Branch $branch): LegacyRmeImport
{
    $import = LegacyRmeImport::factory()->readyForReview()->create([
        'patient_id' => $patient->id,
        'origin_branch_id' => $branch->id,
        'source_disk' => 'legacy_rme_private',
        'source_pdf_path' => 'dpdx/staging/source.pdf',
    ]);

    Storage::disk('legacy_rme_private')->put('dpdx/staging/source.pdf', legacyRmePdfBytes(1));

    return $import->refresh();
}

/**
 * Every newly covered door: [route, subject property, door, audit event, audit
 * action, the Doctor variant that can reach the door past its route permission].
 *
 * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}>
 */
function dpdxDoors(): array
{
    return [
        'odontogram print' => ['rme.odontograms.print', 'odontogram', DoctorPrintRefusalService::DOOR_ODONTOGRAM, 'DOCTOR_PRINT_ODONTOGRAM_REJECTED', '', 'Doctor'],
        'PTM print' => ['rme.consents.print', 'consent', DoctorPrintRefusalService::DOOR_CONSENT, 'DOCTOR_PRINT_CONSENT_REJECTED', 'print', 'Doctor'],
        'legacy RME source' => ['rme.legacy-records.source', 'legacyRme', DoctorPrintRefusalService::DOOR_LEGACY_RME_SOURCE, 'DOCTOR_PRINT_LEGACY_RME_REJECTED', 'source', 'Doctor'],
        'legacy RME print' => ['rme.legacy-records.print', 'legacyRme', DoctorPrintRefusalService::DOOR_LEGACY_RME_PRINT, 'DOCTOR_PRINT_LEGACY_RME_REJECTED', 'print', 'Doctor'],
        'legacy RME export' => ['rme.legacy-records.export', 'legacyRme', DoctorPrintRefusalService::DOOR_LEGACY_RME_EXPORT, 'DOCTOR_PRINT_LEGACY_RME_REJECTED', 'export', 'Doctor'],
        'legacy odontogram source' => ['rme.legacy-odontograms.source', 'legacyOdontogram', DoctorPrintRefusalService::DOOR_LEGACY_ODONTOGRAM_SOURCE, 'DOCTOR_PRINT_LEGACY_ODONTOGRAM_REJECTED', 'source', 'Doctor'],
        'staging legacy RME source' => ['settings.rme.legacy-imports.source', 'staging', DoctorPrintRefusalService::DOOR_LEGACY_RME_STAGING_SOURCE, 'DOCTOR_PRINT_LEGACY_RME_REJECTED', 'staging_source', 'Front Office'],
        'oversight legacy RME source' => ['oversight.legacy.rme.source', 'legacyRme', DoctorPrintRefusalService::DOOR_OVERSIGHT_LEGACY_RME_SOURCE, 'DOCTOR_PRINT_LEGACY_RME_REJECTED', 'oversight_source', 'Finance Klinik'],
        'oversight legacy RME print' => ['oversight.legacy.rme.print', 'legacyRme', DoctorPrintRefusalService::DOOR_OVERSIGHT_LEGACY_RME_PRINT, 'DOCTOR_PRINT_LEGACY_RME_REJECTED', 'oversight_print', 'Finance Klinik'],
        'oversight legacy RME pdf' => ['oversight.legacy.rme.pdf', 'legacyRme', DoctorPrintRefusalService::DOOR_OVERSIGHT_LEGACY_RME_PDF, 'DOCTOR_PRINT_LEGACY_RME_REJECTED', 'oversight_pdf', 'Finance Klinik'],
        'oversight legacy odontogram source' => ['oversight.legacy.odontogram.source', 'legacyOdontogram', DoctorPrintRefusalService::DOOR_OVERSIGHT_LEGACY_ODONTOGRAM_SOURCE, 'DOCTOR_PRINT_LEGACY_ODONTOGRAM_REJECTED', 'oversight_source', 'Finance Klinik'],
        'oversight legacy odontogram print' => ['oversight.legacy.odontogram.print', 'legacyOdontogram', DoctorPrintRefusalService::DOOR_OVERSIGHT_LEGACY_ODONTOGRAM_PRINT, 'DOCTOR_PRINT_LEGACY_ODONTOGRAM_REJECTED', 'oversight_print', 'Finance Klinik'],
    ];
}

/** The Doctor of the fixture; with an intake or oversight role on top when the door needs one. */
function dpdxDoctor(string $variant): User
{
    $test = test();
    $doctor = $test->doctor;

    if ($variant !== 'Doctor') {
        match ($variant) {
            'Front Office' => rmeMakeFrontOfficeActive($doctor, $test->branch),
            default => $doctor->assignRole($variant),
        };
        // The doctor context stays the live one for this account.
        rmeMakeDoctorOnline($test->doctorRecord, $test->branch, $test->room, $doctor);
    }

    return $doctor->refresh();
}

function dpdxUrl(string $route, string $door, int|string $key): string
{
    return route($route, [DoctorPrintRefusalService::parameterFor($door) => $key]);
}

/**
 * What a client can observe, minus what differs on every request (Date, the
 * request id, encrypted cookie VALUES) and the one key the request named.
 *
 * @return array<string, mixed>
 */
function dpdxObservable(TestResponse $response, int|string $requestedKey): array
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

function dpdxSend(?User $viewer, string $url, bool $json): TestResponse
{
    test()->flushSession();
    $test = $viewer === null ? test() : test()->actingAs($viewer);

    return $json ? $test->getJson($url) : $test->get($url);
}

function dpdxPrintAudits(): int
{
    return DB::table('sys_audit_logs')->where('action', 'like', 'DOCTOR_PRINT_%')->count();
}

/*
|--------------------------------------------------------------------------
| The Doctor: one 403 for an existing and a missing record
|--------------------------------------------------------------------------
*/

it('DX-01 a Doctor gets the same 403 for an existing record and a missing id on every newly covered door, flag ON and OFF', function (string $route, string $subject, string $door, string $event, string $action, string $variant, bool $on) {
    dpdxFlag(DoctorPatientScopeService::ENCOUNTER_SCOPE_FLAG, $on);
    $doctor = dpdxDoctor($variant);
    $key = $this->{$subject}->getKey();

    foreach ([true, false] as $json) {
        $existing = dpdxObservable(dpdxSend($doctor, dpdxUrl($route, $door, $key), $json), $key);
        $missing = dpdxObservable(dpdxSend($doctor, dpdxUrl($route, $door, DPDX_MISSING_ID), $json), DPDX_MISSING_ID);

        expect($missing['status'])->toBe(403, "{$route} missing ".($json ? 'JSON' : 'HTML'))
            ->and($existing)->toBe($missing, "{$route} ".($json ? 'JSON' : 'HTML'));

        if ($json) {
            expect(json_decode($existing['body'], true))->toBe(['message' => DoctorRoomScopeService::CLINICAL_PRINT_DENIED_MESSAGE]);
        }
    }
})->with(dpdxDoors())->with(['flag ON' => [true], 'flag OFF' => [false]]);

it('DX-02 the refused body never names the patient', function (string $route, string $subject, string $door, string $event, string $action, string $variant) {
    $doctor = dpdxDoctor($variant);

    foreach ([true, false] as $json) {
        $body = (string) dpdxSend($doctor, dpdxUrl($route, $door, $this->{$subject}->getKey()), $json)->assertForbidden()->getContent();

        expect($body)->not->toContain((string) $this->patient->name)
            ->not->toContain((string) $this->patient->medical_record_number)
            ->not->toContain((string) $this->patient->ktp_number);
    }
})->with(dpdxDoors());

it('DX-03 the audit row is written for an existing record exactly as before, and nothing for a missing id', function (string $route, string $subject, string $door, string $event, string $action, string $variant) {
    $doctor = dpdxDoctor($variant);
    $model = $this->{$subject};

    dpdxSend($doctor, dpdxUrl($route, $door, $model->getKey()), false)->assertForbidden();

    $rows = DB::table('sys_audit_logs')->where('action', $event)->get();
    expect($rows)->toHaveCount(1)
        ->and((int) $rows->first()->entity_id)->toBe((int) $model->getKey())
        ->and($rows->first()->entity_type)->toBe($model->getTable())
        ->and((int) $rows->first()->performed_by)->toBe((int) $doctor->id)
        ->and(dpdxPrintAudits())->toBe(1);

    if ($action !== '') {
        expect((string) $rows->first()->new_values)->toContain($action);
    }
    expect((string) $rows->first()->new_values)->not->toContain((string) $this->patient->name)
        ->not->toContain((string) $this->patient->medical_record_number);

    $before = DB::table('sys_audit_logs')->count();
    dpdxSend($doctor, dpdxUrl($route, $door, DPDX_MISSING_ID), true)->assertForbidden();
    expect(DB::table('sys_audit_logs')->count())->toBe($before)
        ->and(DB::table('sys_audit_logs')->where('entity_id', DPDX_MISSING_ID)->exists())->toBeFalse();
})->with(dpdxDoors());

it('DX-04 a record the door never audited (out of branch, VOID, not viewable) is refused with the same 403 and still not audited', function () {
    $doctor = $this->doctor;
    $foreignPatient = Patient::factory()->create(['branch_id' => $this->otherBranch->id]);
    $foreignRme = dpdxLegacyRme($foreignPatient, $this->otherBranch, 'foreign');
    $foreignOdontogram = dpdxLegacyOdontogram($foreignPatient, $this->otherBranch, 'foreign');
    $void = dpdxLegacyRme($this->patient, $this->branch, 'void');
    $void->forceFill(['status' => LegacyRmeRecord::STATUS_VOID, 'voided_at' => now(), 'void_reason' => 'Uji sintetis: ditarik.'])->save();
    $foreignVisit = ClinicVisit::factory()->create(['branch_id' => $this->otherBranch->id, 'patient_id' => $foreignPatient->id, 'status' => ClinicVisit::STATUS_COMPLETED]);
    $foreignConsent = RmeVisitConsent::factory()->create(['clinic_visit_id' => $foreignVisit->id]);

    $missing = dpdxObservable(dpdxSend($doctor, route('rme.legacy-records.print', DPDX_MISSING_ID), true), DPDX_MISSING_ID);

    foreach ([
        [route('rme.legacy-records.print', $foreignRme->id), $foreignRme->id],
        [route('rme.legacy-records.source', $foreignRme->id), $foreignRme->id],
        [route('rme.legacy-records.export', $void->id), $void->id],
        [route('rme.legacy-records.print', $void->id), $void->id],
        [route('rme.legacy-odontograms.source', $foreignOdontogram->id), $foreignOdontogram->id],
    ] as [$url, $key]) {
        expect(dpdxObservable(dpdxSend($doctor, $url, true), $key))->toBe($missing, $url);
    }

    dpdxSend($doctor, route('rme.consents.print', $foreignConsent), true)
        ->assertForbidden()
        ->assertExactJson(['message' => DoctorRoomScopeService::CLINICAL_PRINT_DENIED_MESSAGE]);

    expect(dpdxPrintAudits())->toBe(0);
});

it('DX-05 the refusal runs before route-model binding, after authentication and the route permission, on exactly the covered routes, each naming its own parameter', function () {
    $kernel = app(Kernel::class);
    $router = app('router');

    $expected = [
        'rme.visits.print' => 'visit',
        'rme.visits.pdf' => 'visit',
        // O-1: DoctorPatientScopeOversightNativePrintTest.
        'oversight.rme.visits.print' => DoctorPrintRefusalService::DOOR_OVERSIGHT_VISIT_PRINT,
        'oversight.rme.visits.pdf' => DoctorPrintRefusalService::DOOR_OVERSIGHT_VISIT_PDF,
        'oversight.rme.visits.odontogram.print' => DoctorPrintRefusalService::DOOR_OVERSIGHT_VISIT_ODONTOGRAM_PRINT,
    ];
    foreach (dpdxDoors() as [$route, , $door]) {
        $expected[$route] = $door;
    }

    $carrying = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'clinical-print.doctor-deny')) {
                $carrying[$route->getName()] = substr($middleware, strlen('clinical-print.doctor-deny:'));
            }
        }
    }
    ksort($carrying);
    ksort($expected);
    expect($carrying)->toBe($expected);

    foreach ($expected as $name => $door) {
        $route = Route::getRoutes()->getByName($name);

        // The hard-coded parameter is the route's own record parameter, and it
        // is constrained to the database-key pattern before it reaches a query.
        $parameter = DoctorPrintRefusalService::parameterFor($door);
        expect($route->parameterNames())->toContain($parameter)
            ->and($route->uri())->toContain('{'.$parameter.'}');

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

        foreach (array_keys($names, PermissionMiddleware::class, true) as $permission) {
            expect($permission)->toBeLessThan($deny, $name);
        }
    }
});

it('DX-06 an unknown door fails loudly rather than letting the request through', function () {
    expect(fn () => DoctorPrintRefusalService::parameterFor('not-a-door'))->toThrow(InvalidArgumentException::class);
});

/*
|--------------------------------------------------------------------------
| Nothing else changes
|--------------------------------------------------------------------------
*/

it('DX-07 print-permitted roles still print on every newly covered door (the prohibition is not widened)', function (string $route, string $subject, string $door, string $event, string $action, string $variant) {
    if (in_array($route, ['rme.legacy-records.export', 'oversight.legacy.rme.pdf'], true) && ! extension_loaded('gd')) {
        $this->markTestSkipped('requires the GD extension (dompdf image decoding)');
    }

    $actor = match ($variant) {
        'Finance Klinik' => User::factory()->create()->assignRole('Finance Klinik'),
        default => tap(User::factory()->create(), fn (User $u) => rmeMakeFrontOfficeActive($u, $this->branch))->refresh(),
    };

    $this->withoutMiddleware(EnsureRmeOnlineContext::class);
    dpdxSend($actor, dpdxUrl($route, $door, $this->{$subject}->getKey()), false)->assertOk();

    expect(dpdxPrintAudits())->toBe(0);
})->with(dpdxDoors());

it('DX-08 a Doctor who also holds Supervisor RME is exempt exactly as before and prints', function () {
    $this->doctor->assignRole('Supervisor RME');
    $doctor = $this->doctor->refresh();

    dpdxSend($doctor, route('rme.odontograms.print', $this->odontogram), false)->assertOk();
    dpdxSend($doctor, route('rme.consents.print', $this->consent), false)->assertOk();
    dpdxSend($doctor, route('rme.legacy-records.source', $this->legacyRme->id), false)->assertOk();
    dpdxSend($doctor, route('rme.legacy-records.print', $this->legacyRme->id), false)->assertOk();
    dpdxSend($doctor, route('rme.legacy-odontograms.source', $this->legacyOdontogram->id), false)->assertOk();

    // A missing id for an exempt reader is the lookup's 404, as before.
    dpdxSend($doctor, route('rme.consents.print', DPDX_MISSING_ID), true)->assertNotFound();
    dpdxSend($doctor, route('rme.legacy-records.print', DPDX_MISSING_ID), true)->assertNotFound();
    expect(dpdxPrintAudits())->toBe(0);
});

it('DX-09 an unauthenticated request is sent to the login screen for an existing and a missing id', function (string $route, string $subject, string $door) {
    $existing = dpdxSend(null, dpdxUrl($route, $door, $this->{$subject}->getKey()), false);
    $missing = dpdxSend(null, dpdxUrl($route, $door, DPDX_MISSING_ID), false);

    $existing->assertRedirect(route('login'));
    $missing->assertRedirect(route('login'));
    expect($existing->getStatusCode())->toBe($missing->getStatusCode())
        ->and(dpdxPrintAudits())->toBe(0);
})->with(dpdxDoors());

it('DX-10 a Doctor without the route permission is refused by it first, unchanged, for both ids', function (string $route, string $subject, string $door) {
    // A pure Doctor holds no intake or oversight permission: the route
    // permission answers its own 403 before the print refusal, as before.
    $existing = dpdxObservable(dpdxSend($this->doctor, dpdxUrl($route, $door, $this->{$subject}->getKey()), true), $this->{$subject}->getKey());
    $missing = dpdxObservable(dpdxSend($this->doctor, dpdxUrl($route, $door, DPDX_MISSING_ID), true), DPDX_MISSING_ID);

    expect($missing['status'])->toBe(403)
        ->and($existing)->toBe($missing)
        ->and(json_decode($existing['body'], true)['message'] ?? null)->not->toBe(DoctorRoomScopeService::CLINICAL_PRINT_DENIED_MESSAGE)
        ->and(dpdxPrintAudits())->toBe(0);
})->with(array_filter(dpdxDoors(), static fn (array $door): bool => $door[5] !== 'Doctor'));

it('DX-11 the staging door keeps its feature-off 404 first, for both ids', function () {
    $doctor = dpdxDoctor('Front Office');
    legacyRmeArchiveFlag(false);

    $existing = dpdxObservable(dpdxSend($doctor, route('settings.rme.legacy-imports.source', $this->staging->id), true), $this->staging->id);
    $missing = dpdxObservable(dpdxSend($doctor, route('settings.rme.legacy-imports.source', DPDX_MISSING_ID), true), DPDX_MISSING_ID);

    expect($missing['status'])->toBe(404)
        ->and($existing)->toBe($missing)
        ->and(dpdxPrintAudits())->toBe(0);
});

it('DX-12 the controllers still refuse a Doctor after the lookup (defence in depth), and without the route middleware the existence signal returns', function (string $route, string $subject, string $door, string $event, string $action, string $variant) {
    $doctor = dpdxDoctor($variant);
    $this->withoutMiddleware([RefuseDoctorClinicalPrintBeforeBinding::class, EnsureRmeOnlineContext::class]);

    dpdxSend($doctor, dpdxUrl($route, $door, $this->{$subject}->getKey()), true)
        ->assertForbidden()
        ->assertJson(['message' => DoctorRoomScopeService::CLINICAL_PRINT_DENIED_MESSAGE]);

    // The negative control: the lookup alone answers a missing id 404.
    dpdxSend($doctor, dpdxUrl($route, $door, DPDX_MISSING_ID), true)->assertNotFound();
})->with(dpdxDoors());
