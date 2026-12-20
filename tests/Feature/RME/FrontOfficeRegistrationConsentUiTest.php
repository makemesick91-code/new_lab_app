<?php

/*
|--------------------------------------------------------------------------
| RME-PREVISIT-CONSENT-GATE-1 PR-D — the General Consent screens (UI layer)
|--------------------------------------------------------------------------
| Routes, route middleware, FormRequests, controller and views of the pre-visit
| General Consent ("Persetujuan Umum"), with the PR-C service replaced by a
| test-only fake (tests/Support/RegistrationConsent, 68jx §2) and a fake policy
| carrying the 68jx §3 ability names. What is proved here is the UI contract:
| who reaches which screen (403 / 404 out of branch), that the full identity
| number is never rendered, that a crafted request cannot hand the service a
| branch, a patient or a status, that the signature and the signer's identity
| number never reach the session, and the seeded grants (OD-PVC-12).
|
| Every value is synthetic (region code 99 does not exist). Selected by the
| existing `FrontOffice` critical-gate token in BOTH runner variants and
| declared in critical_gate_mandatory_suites (CG-19). Helper prefix `frcu`.
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\Consent\Models\RmeRegistrationConsent;
use App\Modules\Patient\Models\Patient;
use App\Modules\RmeOnlineContext\Middleware\EnsureRmeOnlineContext;
use Database\Seeders\BranchSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\Support\RegistrationConsent\FakeRegistrationConsentService;

const FRCU_FULL_NIK = '9901010101015678';
const FRCU_MASKED_NIK = '****5678';
const FRCU_SIGNER_NIK = '9902020202024321';

beforeEach(function () {
    test()->seed(BranchSeeder::class);
    seedAccessControl();
    // The daily online-context redirect (rule of FEATURE-DAILY-BRANCH-CONTEXT-LOCK-1)
    // is a separate guard with its own suites; the working branch here is the
    // account's own (BranchContext), as for every role without a live context.
    $this->withoutMiddleware(EnsureRmeOnlineContext::class);

    $this->branchA = Branch::factory()->create(['code' => 'FRCA', 'is_active' => true, 'is_rme_enabled' => true]);
    $this->branchB = Branch::factory()->create(['code' => 'FRCB', 'is_active' => true, 'is_rme_enabled' => true]);
    $this->patient = Patient::factory()->create([
        'branch_id' => $this->branchA->id,
        'name' => 'Pasien Uji Sintetis',
        'ktp_number' => FRCU_FULL_NIK,
    ]);
    $this->fake = FakeRegistrationConsentService::install();
});

function frcuUser(string $role, ?Branch $branch = null): User
{
    $user = userInRole($role);
    $user->forceFill(['branch_id' => ($branch ?? test()->branchA)->id])->save();

    return $user->refresh();
}

function frcuConsent(array $overrides = []): RmeRegistrationConsent
{
    $signer = User::factory()->create();

    return RmeRegistrationConsent::query()->create(array_merge([
        'consent_number' => 'PU-SINTETIS-'.random_int(100000, 999999),
        'branch_id' => test()->branchA->id,
        'patient_id' => test()->patient->id,
        'template_code' => 'PERSETUJUAN_UMUM_SINTETIS',
        'template_version' => 'T-1',
        'content_snapshot' => [
            'title' => FakeRegistrationConsentService::SYNTHETIC_PREFIX.' Judul uji',
            'version' => 'T-1',
            'clauses' => [FakeRegistrationConsentService::SYNTHETIC_PREFIX],
        ],
        'consenter_relationship' => 'wali',
        'consenter_name' => 'Wali Uji Sintetis',
        'consenter_identity_number' => FRCU_SIGNER_NIK,
        'patient_name_snapshot' => 'Pasien Uji Sintetis',
        'patient_identity_number_masked_snapshot' => FRCU_MASKED_NIK,
        'medical_record_number_snapshot' => 'MRN-SINTETIS',
        'signature_path' => 'registration-consents/sintetis.png',
        'signature_sha256' => str_repeat('a', 64),
        'document_sha256' => str_repeat('b', 64),
        // 01:15 UTC = 09:15 WITA.
        'signed_at' => '2026-12-06 01:15:00',
        'valid_until' => '2026-12-06 15:59:59',
        'signed_by' => $signer->id,
    ], $overrides));
}

function frcuPayload(array $overrides = []): array
{
    return array_merge([
        'template_code' => 'PERSETUJUAN_UMUM_SINTETIS',
        'template_version' => 'T-1',
        'consenter_relationship' => 'self',
        'signature' => validPodSignatureData(),
        'read_confirmed' => '1',
    ], $overrides);
}

/*
| A — routes, middleware, seeded grants
*/

it('registers the General Consent routes with auth, their permission middleware and constrained keys', function () {
    $expect = [
        'rme.registration-consents.create' => ['GET', 'rme/patients/{patient}/registration-consent/create', 'permission:manage_registration_consents'],
        'rme.registration-consents.print-unsigned' => ['GET', 'rme/patients/{patient}/registration-consent/print', 'permission:manage_registration_consents'],
        'rme.registration-consents.store' => ['POST', 'rme/patients/{patient}/registration-consent', 'permission:manage_registration_consents'],
        'rme.registration-consents.show' => ['GET', 'rme/registration-consents/{consent}', 'permission:view_registration_consents|manage_registration_consents'],
        'rme.registration-consents.print' => ['GET', 'rme/registration-consents/{consent}/print', 'permission:manage_registration_consents'],
        'rme.registration-consents.signature' => ['GET', 'rme/registration-consents/{consent}/signature', 'permission:manage_registration_consents'],
        'rme.registration-consents.void' => ['POST', 'rme/registration-consents/{consent}/void', 'permission:void_rme_consents'],
    ];

    foreach ($expect as $name => [$method, $uri, $permission]) {
        $route = Route::getRoutes()->getByName($name);
        expect($route)->not->toBeNull($name)
            ->and($route->uri())->toBe($uri)
            ->and($route->methods())->toContain($method)
            ->and($route->gatherMiddleware())->toContain('auth')
            ->and($route->gatherMiddleware())->toContain($permission);
    }

    expect(Route::getRoutes()->getByName('rme.registration-consents.create')->wheres['patient'] ?? null)->toBe('[1-9][0-9]{0,17}');
    $this->actingAs(frcuUser('Front Office'))->get('/rme/patients/abc/registration-consent/create')->assertNotFound();
    $this->actingAs(frcuUser('Front Office'))->get('/rme/registration-consents/abc')->assertNotFound();
});

it('seeds the two permissions and grants them per OD-PVC-12', function () {
    expect(PermissionSeeder::PERMISSIONS)->toContain('manage_registration_consents', 'view_registration_consents');

    foreach (['Front Office', 'Admin Klinik', 'Supervisor RME'] as $role) {
        expect(RoleSeeder::ROLE_PERMISSIONS[$role])->toContain('manage_registration_consents', 'view_registration_consents')
            ->and(Role::findByName($role)->hasPermissionTo('manage_registration_consents'))->toBeTrue($role);
    }

    foreach (['Kasir', 'Doctor'] as $role) {
        expect(RoleSeeder::ROLE_PERMISSIONS[$role])->toContain('view_registration_consents')
            ->not->toContain('manage_registration_consents')
            ->and(Role::findByName($role)->hasPermissionTo('manage_registration_consents'))->toBeFalse($role);
    }

    foreach (RoleSeeder::ROLE_PERMISSIONS as $role => $granted) {
        if ($granted === '*' || in_array($role, ['Front Office', 'Admin Klinik', 'Supervisor RME', 'Kasir', 'Doctor'], true)) {
            continue;
        }
        expect($granted)->not->toContain('manage_registration_consents')->not->toContain('view_registration_consents');
    }

    // The void reuses the supervised PTM permission: Supervisor RME only.
    expect(Role::findByName('Front Office')->hasPermissionTo('void_rme_consents'))->toBeFalse()
        ->and(Role::findByName('Supervisor RME')->hasPermissionTo('void_rme_consents'))->toBeTrue();
});

/*
| B — the capture page
*/

it('opens the capture page for each capture role, masked, with an empty canvas and nothing pre-ticked', function (string $role) {
    $response = $this->actingAs(frcuUser($role))
        ->get(route('rme.registration-consents.create', $this->patient))
        ->assertOk()
        ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
        ->assertSee('Pasien Uji Sintetis')
        ->assertSee(FRCU_MASKED_NIK)
        ->assertDontSee(FRCU_FULL_NIK)
        ->assertSeeInOrder([
            $this->fake->template['title'],
            ...$this->fake->template['clauses'],
            $this->fake->template['declaration'],
            $this->fake->template['location'],
            $this->fake->template['signature_labels']['consenter'],
        ])
        ->assertSee('name="_token"', false)
        ->assertSee('<input type="hidden" name="signature" id="registration-signature-data">', false)
        ->assertSee('name="template_version" value="T-1"', false)
        ->assertSee('Saya telah membaca dan memahami isi Persetujuan Umum ini.');

    expect($response->getContent())->not->toMatch('/name="read_confirmed"[^>]*checked/');
    expect($this->fake->statusCalls)->toHaveCount(1)
        ->and($this->fake->statusCalls[0]['branch'])->toBe($this->branchA->id);
})->with(['Front Office', 'Admin Klinik', 'Supervisor RME']);

it('shows "Teks persetujuan belum disetujui" and no submit when the template is not activatable', function () {
    $this->fake->template['activatable'] = false;

    $this->actingAs(frcuUser('Front Office'))
        ->get(route('rme.registration-consents.create', $this->patient))
        ->assertOk()
        ->assertSee('Teks persetujuan belum disetujui')
        ->assertDontSee('id="registration-consent-form"', false)
        ->assertDontSee('Simpan Persetujuan Umum')
        ->assertDontSee($this->fake->template['signature_labels']['consenter'])
        ->assertDontSee($this->fake->template['location'])
        ->assertDontSee(route('rme.registration-consents.print-unsigned', $this->patient), false);
});

it('redirects the capture page to the valid consent instead of collecting a second signature', function () {
    $consent = frcuConsent();
    $this->fake->status = FakeRegistrationConsentService::statusOf('VALID_UNUSED', consentId: $consent->id, gateEnforced: true);

    $this->actingAs(frcuUser('Front Office'))
        ->get(route('rme.registration-consents.create', $this->patient))
        ->assertRedirect(route('rme.registration-consents.show', $consent));
});

it('refuses capture to Kasir, Doctor and an account without the permission (403)', function (string $role) {
    $user = $role === 'none' ? userWith(['view_clinic_visits']) : frcuUser($role);

    $this->actingAs($user)->get(route('rme.registration-consents.create', $this->patient))->assertForbidden();
    $this->actingAs($user)->post(route('rme.registration-consents.store', $this->patient), frcuPayload())->assertForbidden();

    expect($this->fake->signCalls)->toBe([]);
})->with(['Kasir', 'Doctor', 'none']);

it('answers 404 for a patient of another branch, before any validation', function () {
    $user = frcuUser('Front Office', $this->branchB);

    $this->actingAs($user)->get(route('rme.registration-consents.create', $this->patient))->assertNotFound();
    $this->actingAs($user)->post(route('rme.registration-consents.store', $this->patient), [])->assertNotFound();

    expect($this->fake->signCalls)->toBe([]);
});

/*
| C — storing: only the contract keys reach the service; nothing sensitive is flashed
*/

it('hands the service exactly the contract payload, never a branch, patient, status or device from the request', function () {
    $consent = frcuConsent();
    $this->fake->signResult = $consent;
    $operator = frcuUser('Front Office');

    $this->actingAs($operator)
        ->post(route('rme.registration-consents.store', $this->patient), frcuPayload([
            'branch_id' => $this->branchB->id,
            'patient_id' => 999999,
            'state' => 'VALID_UNUSED',
            'capture_device_id' => 77,
            'signed_at' => '2020-01-01 00:00:00',
        ]))
        ->assertRedirect(route('rme.registration-consents.show', $consent))
        ->assertSessionHas('status');

    expect($this->fake->signCalls)->toHaveCount(1);
    $call = $this->fake->signCalls[0];
    expect($call['patient'])->toBe($this->patient->id)
        ->and($call['operator'])->toBe($operator->id)
        ->and(array_keys($call['data']))->toEqualCanonicalizing([
            'template_code', 'template_version', 'consenter_relationship', 'consenter_name', 'consenter_age',
            'consenter_gender', 'consenter_address', 'consenter_identity_number', 'guardian_basis', 'signature',
            'read_confirmed', 'capture_device_id',
        ])
        ->and($call['data']['capture_device_id'])->toBeNull()
        ->and($call['data']['read_confirmed'])->toBeTrue()
        ->and($call['data']['signature'])->toBe(validPodSignatureData());
});

it('refuses a missing signature, an unread consent and an unknown signer without calling the service', function () {
    $this->actingAs(frcuUser('Front Office'))
        ->from(route('rme.registration-consents.create', $this->patient))
        ->post(route('rme.registration-consents.store', $this->patient), frcuPayload([
            'signature' => '',
            'read_confirmed' => '0',
            'consenter_relationship' => 'tetangga',
        ]))
        ->assertRedirect(route('rme.registration-consents.create', $this->patient))
        ->assertSessionHasErrors(['signature', 'read_confirmed', 'consenter_relationship']);

    expect($this->fake->signCalls)->toBe([]);
});

it('requires the signer name and, for a guardian, the basis of authority', function () {
    $this->actingAs(frcuUser('Front Office'))
        ->post(route('rme.registration-consents.store', $this->patient), frcuPayload(['consenter_relationship' => 'wali']))
        ->assertSessionHasErrors(['consenter_name', 'guardian_basis']);

    expect($this->fake->signCalls)->toBe([]);
});

it('bounds the signature payload like the PTM capture', function () {
    $this->actingAs(frcuUser('Front Office'))
        ->post(route('rme.registration-consents.store', $this->patient), frcuPayload([
            'signature' => 'data:image/png;base64,'.str_repeat('A', 1_000_001),
        ]))
        ->assertSessionHasErrors(['signature']);

    expect($this->fake->signCalls)->toBe([]);
});

it('never flashes the signature, the guardian basis or the signer identity number, on a request refusal or a service refusal', function (bool $serviceRefuses) {
    if ($serviceRefuses) {
        $this->fake->signThrows = ValidationException::withMessages(['signature' => 'Tanda tangan tidak dapat dibaca.']);
    }

    $payload = frcuPayload([
        'consenter_relationship' => 'wali',
        'consenter_name' => 'Wali Uji Sintetis',
        'consenter_identity_number' => FRCU_SIGNER_NIK,
        'guardian_basis' => $serviceRefuses ? 'Penetapan uji sintetis' : '',
    ]);

    $this->actingAs(frcuUser('Front Office'))
        ->from(route('rme.registration-consents.create', $this->patient))
        ->post(route('rme.registration-consents.store', $this->patient), $payload)
        ->assertSessionHasErrors();

    $old = session()->getOldInput();
    expect($old)->toHaveKey('consenter_name')
        ->and($old)->not->toHaveKey('signature')
        ->and($old)->not->toHaveKey('consenter_identity_number')
        ->and($old)->not->toHaveKey('guardian_basis')
        ->and(json_encode(session()->all()))->not->toContain(FRCU_SIGNER_NIK)
        ->and(json_encode(session()->all()))->not->toContain('iVBORw0KGgo');
})->with(['request refusal' => false, 'service refusal' => true]);

/*
| D — the consent page, the signature image, the void
*/

it('shows the consent masked, in WITA, valid with the register link when the server says so', function () {
    $consent = frcuConsent();
    $this->fake->status = FakeRegistrationConsentService::statusOf('VALID_UNUSED', consentId: $consent->id, consentNumber: $consent->consent_number,
        validUntilWita: '06/12/2026 23:59 WITA', gateEnforced: true,
    );

    $this->actingAs(frcuUser('Front Office'))
        ->get(route('rme.registration-consents.show', $consent))
        ->assertOk()
        ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
        ->assertSee($consent->consent_number)
        ->assertSee('Persetujuan umum valid')
        ->assertSee('06/12/2026 09:15 WITA')
        ->assertSee(FRCU_MASKED_NIK)
        ->assertSee('****4321')
        ->assertDontSee(FRCU_FULL_NIK)
        ->assertDontSee(FRCU_SIGNER_NIK)
        ->assertSee(route('rme.visits.create', ['patient_id' => $this->patient->id]), false)
        ->assertSee(route('rme.registration-consents.signature', $consent), false)
        ->assertSee(FakeRegistrationConsentService::SYNTHETIC_PREFIX)
        ->assertSee(route('rme.registration-consents.print', $consent), false);
});

it('renders the consent page as kept evidence, never 403 or valid, when the service refuses its live status (review LOW-2)', function () {
    $consent = frcuConsent();
    $this->fake->statusThrows = new AuthorizationException('synthetic refusal');

    $this->actingAs(frcuUser('Front Office'))
        ->get(route('rme.registration-consents.show', $consent))
        ->assertOk()
        ->assertSee($consent->consent_number)
        ->assertSee('Tidak berlaku lagi')
        ->assertDontSee('Persetujuan umum valid')
        ->assertDontSee('synthetic refusal')
        ->assertDontSee(FRCU_FULL_NIK)
        ->assertDontSee(route('rme.visits.create', ['patient_id' => $this->patient->id]), false);
});

it('lets Kasir and Doctor read the status but never the signature image', function (string $role) {
    $consent = frcuConsent();
    $this->fake->png = 'PNGBYTES';
    $user = frcuUser($role);

    $this->actingAs($user)
        ->get(route('rme.registration-consents.show', $consent))
        ->assertOk()
        ->assertDontSee(route('rme.registration-consents.signature', $consent), false)
        ->assertDontSee(FRCU_SIGNER_NIK);

    $this->actingAs($user)->get(route('rme.registration-consents.signature', $consent))->assertForbidden();
    $this->actingAs($user)->get(route('rme.registration-consents.print', $consent))->assertForbidden();
    $this->actingAs($user)->get(route('rme.registration-consents.print-unsigned', $this->patient))->assertForbidden();
})->with(['Kasir', 'Doctor']);

it('answers 404 for the consent of another branch, on the page, the image and the void', function () {
    $consent = frcuConsent();
    $this->fake->png = 'PNGBYTES';

    $this->actingAs(frcuUser('Front Office', $this->branchB))->get(route('rme.registration-consents.show', $consent))->assertNotFound();
    $this->actingAs(frcuUser('Front Office', $this->branchB))->get(route('rme.registration-consents.signature', $consent))->assertNotFound();
    $this->actingAs(frcuUser('Supervisor RME', $this->branchB))
        ->post(route('rme.registration-consents.void', $consent), ['void_reason' => 'Penanda tangan keliru (uji).'])
        ->assertNotFound();

    expect($this->fake->voidCalls)->toBe([]);
});

it('streams the signature privately to a capture role, and 404 when the service has none', function () {
    $consent = frcuConsent();
    $user = frcuUser('Front Office');

    $this->actingAs($user)->get(route('rme.registration-consents.signature', $consent))->assertNotFound();

    $this->fake->png = 'PNGBYTES';
    $this->actingAs($user)->get(route('rme.registration-consents.signature', $consent))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
});

it('voids only through void_rme_consents with a written reason', function () {
    $consent = frcuConsent();
    $supervisor = frcuUser('Supervisor RME');

    $this->actingAs(frcuUser('Front Office'))
        ->post(route('rme.registration-consents.void', $consent), ['void_reason' => 'Penanda tangan keliru (uji).'])
        ->assertForbidden();

    $this->actingAs($supervisor)
        ->post(route('rme.registration-consents.void', $consent), ['void_reason' => 'pendek'])
        ->assertSessionHasErrors(['void_reason']);

    expect($this->fake->voidCalls)->toBe([]);

    $this->actingAs($supervisor)
        ->post(route('rme.registration-consents.void', $consent), ['void_reason' => 'Penanda tangan keliru (uji).'])
        ->assertRedirect(route('rme.registration-consents.show', $consent));

    expect($this->fake->voidCalls)->toBe([[
        'consent' => $consent->id, 'operator' => $supervisor->id, 'reason' => 'Penanda tangan keliru (uji).',
    ]]);
});

it('offers the void form to the supervisor (CSRF token included) and never to the front office', function () {
    $consent = frcuConsent();

    $this->actingAs(frcuUser('Supervisor RME'))
        ->get(route('rme.registration-consents.show', $consent))
        ->assertSee(route('rme.registration-consents.void', $consent), false)
        ->assertSee('name="_token"', false);

    $this->actingAs(frcuUser('Front Office'))
        ->get(route('rme.registration-consents.show', $consent))
        ->assertDontSee(route('rme.registration-consents.void', $consent), false);
});

it('renders a voided consent as Dibatalkan with no register link', function () {
    $consent = frcuConsent();
    $supervisor = frcuUser('Supervisor RME');
    $consent->forceFill(['voided_at' => '2026-12-06 02:00:00', 'voided_by' => $supervisor->id, 'void_reason' => 'Penanda tangan keliru (uji).'])->save();

    $this->actingAs(frcuUser('Front Office'))
        ->get(route('rme.registration-consents.show', $consent->refresh()))
        ->assertOk()
        ->assertSee('Dibatalkan')
        ->assertSee('06/12/2026 10:00 WITA')
        ->assertDontSee(route('rme.visits.create', ['patient_id' => $this->patient->id]), false);
});
