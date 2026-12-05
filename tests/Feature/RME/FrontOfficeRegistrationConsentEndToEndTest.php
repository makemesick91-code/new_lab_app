<?php

/*
|--------------------------------------------------------------------------
| RME-PREVISIT-CONSENT-GATE-1 integration — the General Consent end to end
|--------------------------------------------------------------------------
| PR-D's screens on PR-C's REAL service, policy, gate and PR-B's database
| guards: no fake service, no fake policy, no disabled middleware or trigger.
| A Front Office account with a live working-branch context opens the capture
| page (masked identity only), signs a General Consent over HTTP, and registers
| the visit with it over HTTP; the visit is linked. Then: the same consent is
| refused a second time, a consent of another branch is refused, SUSPENDED
| refuses even a valid consent, the gate off leaves registration unchanged,
| the signature image answers 403 to Kasir, and every database guard
| SQLSTATE (DMG01–DMG07) maps to an Indonesian message.
|
| Synthetic template (tests/Fixtures/consent, loaded through a test config
| override) and synthetic identities only (region code 99 does not exist).
| Selected by the existing `FrontOffice` critical-gate token in BOTH runner
| variants and declared in critical_gate_mandatory_suites (CG-19). Prefix
| `frce`.
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Consent\Exceptions\RegistrationConsentDatabaseRefusal;
use App\Modules\Consent\Models\RmeRegistrationConsent;
use App\Modules\Consent\Services\RmeRegistrationConsentService;
use App\Modules\Consent\Support\RegistrationConsentStatus;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\Patient\Models\Patient;
use App\Modules\Treatment\Models\Treatment;
use Carbon\Carbon;
use Illuminate\Database\QueryException;

require_once __DIR__.'/../../Fixtures/consent/previsit-consent-gate-helpers.php';

const FRCE_FULL_NIK = '9901010101017788';
const FRCE_MASKED_NIK = '****7788';

beforeEach(function () {
    // 02:00 UTC = 10:00 WITA, inside one clinical day.
    Carbon::setTestNow(Carbon::parse('2026-12-06 02:00:00', 'UTC'));
    pcgBoot();

    $this->treatment = Treatment::factory()->create(['is_active' => true]);
    $this->patient = pcgPatient($this->a, ['name' => 'Pasien Uji E2E Sintetis', 'ktp_number' => FRCE_FULL_NIK]);
    $this->fo = frceFrontOffice($this->a);
});

afterEach(function () {
    Carbon::setTestNow();
});

/** A Front Office account with a live working-branch context at $branch (the real service). */
function frceFrontOffice(Branch $branch): User
{
    $user = User::factory()->create(['branch_id' => $branch->id]);
    rmeMakeFrontOfficeActive($user, $branch);

    return $user->refresh();
}

/** Signs a General Consent through the capture screen; returns the stored record. */
function frceSignOverHttp(User $operator, Patient $patient): RmeRegistrationConsent
{
    $before = RmeRegistrationConsent::query()->max('id') ?? 0;

    test()->actingAs($operator)
        ->post(route('rme.registration-consents.store', $patient), [
            'template_code' => PCG_FIXTURE_CODE,
            'template_version' => 'sintetis-1',
            'consenter_relationship' => 'self',
            'signature' => validPodSignatureData(),
            'read_confirmed' => '1',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    return RmeRegistrationConsent::query()->where('id', '>', $before)->sole();
}

/** Posts "Daftar Kunjungan Baru" for an existing patient. */
function frceRegisterOverHttp(User $operator, Patient $patient, Branch $branch, ?int $consentId)
{
    $payload = [
        'patient_mode' => 'existing',
        'patient_id' => $patient->id,
        'branch_id' => $branch->id,
        'initial_treatment_id' => test()->treatment->id,
        'visit_type' => ClinicVisit::VISIT_TYPE_NEW,
        'chief_complaint' => 'kontrol sintetis',
    ];

    if ($consentId !== null) {
        $payload['registration_consent_id'] = $consentId;
    }

    return test()->actingAs($operator)
        ->from(route('rme.visits.create', ['patient_id' => $patient->id]))
        ->post(route('rme.visits.store'), $payload);
}

it('captures a General Consent on the masked screen and registers the visit with it at the same branch', function () {
    pcgFlag(true);

    $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.create', $this->patient))
        ->assertOk()
        ->assertSee(FRCE_MASKED_NIK)
        ->assertDontSee(FRCE_FULL_NIK)
        ->assertSee(PCG_FIXTURE_PREFIX.' Klausul uji pertama.');

    // Before signing, the gate refuses the registration and writes nothing.
    frceRegisterOverHttp($this->fo, $this->patient, $this->a, null)
        ->assertSessionHasErrors(['registration_consent_id' => RegistrationConsentStatus::BLOCKED_MESSAGE]);
    expect(ClinicVisit::count())->toBe(0);

    $consent = frceSignOverHttp($this->fo, $this->patient);

    expect((int) $consent->branch_id)->toBe((int) $this->a->id)
        ->and((int) $consent->patient_id)->toBe((int) $this->patient->id)
        ->and((int) $consent->signed_by)->toBe((int) $this->fo->id);

    // The visit form now shows the valid consent and carries its id.
    $this->actingAs($this->fo)
        ->get(route('rme.visits.create', ['patient_id' => $this->patient->id]))
        ->assertOk()
        ->assertSee('Persetujuan umum valid')
        ->assertSee('name="registration_consent_id" value="'.$consent->id.'"', false)
        ->assertSee(FRCE_MASKED_NIK)
        ->assertDontSee(FRCE_FULL_NIK);

    frceRegisterOverHttp($this->fo, $this->patient, $this->a, (int) $consent->id)->assertSessionHasNoErrors();

    $visit = ClinicVisit::query()->sole();
    expect((int) $visit->registration_consent_id)->toBe((int) $consent->id)
        ->and((int) $visit->branch_id)->toBe((int) $this->a->id)
        ->and((int) $visit->patient_id)->toBe((int) $this->patient->id);

    // The consent page renders masked.
    $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.show', $consent))
        ->assertOk()
        ->assertSee($consent->consent_number)
        ->assertDontSee(FRCE_FULL_NIK);
});

it('refuses to reuse a consent for a second visit (one consent, one visit)', function () {
    pcgFlag(true);
    $consent = frceSignOverHttp($this->fo, $this->patient);
    frceRegisterOverHttp($this->fo, $this->patient, $this->a, (int) $consent->id)->assertSessionHasNoErrors();

    frceRegisterOverHttp($this->fo, $this->patient, $this->a, (int) $consent->id)
        ->assertSessionHasErrors(['registration_consent_id' => RegistrationConsentDatabaseRefusal::MESSAGE_USED]);

    expect(ClinicVisit::count())->toBe(1);
});

it('refuses a consent signed at another branch', function () {
    pcgFlag(true);
    $otherBranchConsent = frceSignOverHttp(frceFrontOffice($this->b), $this->patient);
    expect((int) $otherBranchConsent->branch_id)->toBe((int) $this->b->id);

    frceRegisterOverHttp($this->fo, $this->patient, $this->a, (int) $otherBranchConsent->id)
        ->assertSessionHasErrors(['registration_consent_id' => RmeRegistrationConsentService::MESSAGE_OTHER_BRANCH]);

    expect(ClinicVisit::count())->toBe(0)
        ->and(RmeRegistrationConsent::query()->whereKey($otherBranchConsent->id)->sole()->visit)->toBeNull();
});

it('refuses every registration while the switch is SUSPENDED, even with a valid consent', function (bool $flag) {
    $consent = frceSignOverHttp($this->fo, $this->patient);
    pcgFlag($flag);
    pcgSwitch('SUSPENDED');

    frceRegisterOverHttp($this->fo, $this->patient, $this->a, (int) $consent->id)
        ->assertSessionHasErrors(['registration_consent_id' => RegistrationConsentStatus::SUSPENDED_MESSAGE]);

    expect(ClinicVisit::count())->toBe(0);
})->with(['flag on' => true, 'flag off' => false]);

it('leaves registration unchanged while the gate is off (flag OFF, no switch row)', function () {
    pcgFlag(false);

    $this->actingAs($this->fo)
        ->get(route('rme.visits.create', ['patient_id' => $this->patient->id]))
        ->assertOk()
        ->assertSee('Kewajiban persetujuan umum belum diaktifkan')
        ->assertDontSee(RegistrationConsentStatus::BLOCKED_MESSAGE);

    frceRegisterOverHttp($this->fo, $this->patient, $this->a, null)->assertSessionHasNoErrors();

    expect(ClinicVisit::query()->sole()->registration_consent_id)->toBeNull();
});

it('streams the signature to the capture role and answers 403 to Kasir', function () {
    $consent = frceSignOverHttp($this->fo, $this->patient);

    $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.signature', $consent))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png');

    // A Kasir at the same branch, with its live working context: it may read
    // the status (view_registration_consents) but never the signature image.
    $kasir = User::factory()->create(['branch_id' => $this->a->id]);
    rmeMakeKasirActive($kasir, $this->a);

    expect($kasir->refresh()->can(RmeRegistrationConsentService::PERMISSION_VIEW))->toBeTrue();

    $this->actingAs($kasir)
        ->get(route('rme.registration-consents.signature', $consent))
        ->assertForbidden();
    $this->actingAs($kasir)
        ->get(route('rme.registration-consents.show', $consent))
        ->assertOk()
        ->assertDontSee(route('rme.registration-consents.signature', $consent), false);
});

it('maps every database guard SQLSTATE DMG01 to DMG07, and the UNIQUE violation, to an Indonesian message', function () {
    $refusal = function (string $state, string $text = 'synthetic') {
        $pdo = new PDOException($text);
        $pdo->errorInfo = [$state, null, $text];

        return RegistrationConsentDatabaseRefusal::from(new QueryException('pgsql', 'insert', [], $pdo));
    };

    foreach (['DMG01', 'DMG02', 'DMG03', 'DMG04', 'DMG05', 'DMG06', 'DMG07'] as $state) {
        $mapped = $refusal($state);
        expect($mapped)->not->toBeNull($state)
            ->and($mapped->errors()['registration_consent_id'][0])->not->toContain('synthetic');
    }

    expect($refusal('DMG07')->errors()['registration_consent_id'][0])->toBe(ClinicVisit::MESSAGE_LINKED_HARD_DELETE)
        ->and($refusal('23505', 'trx_clinic_visits_registration_consent_unique')->errors()['registration_consent_id'][0])
        ->toBe(RegistrationConsentDatabaseRefusal::MESSAGE_USED)
        ->and($refusal('23505', 'another_index'))->toBeNull()
        ->and($refusal('42501'))->toBeNull();
});

it('answers 404 to a Front Office account of another branch and 403 to a Doctor for the signature (review LOW-3)', function () {
    $consent = frceSignOverHttp($this->fo, $this->patient);

    // Branch B's Front Office holds the capture permission, but the record is
    // out of its branch: existence must not leak (CG-05).
    $this->actingAs(frceFrontOffice($this->b))
        ->get(route('rme.registration-consents.signature', $consent))
        ->assertNotFound();

    // A Doctor online at the same branch reads the status only (OD-PVC-12).
    $doctor = rmeMakeDoctorOnline(Doctor::factory()->create(), $this->a);
    expect($doctor->can(RmeRegistrationConsentService::PERMISSION_VIEW))->toBeTrue()
        ->and($doctor->can(RmeRegistrationConsentService::PERMISSION_MANAGE))->toBeFalse();

    $this->actingAs($doctor)
        ->get(route('rme.registration-consents.signature', $consent))
        ->assertForbidden();
});

it('disables Register with the right message on the visit form when no working branch can be resolved (review LOW-1, LOW-3)', function (string $switch, string $message, string $notMessage) {
    pcgFlag(true);
    if ($switch !== 'INACTIVE') {
        pcgSwitch($switch);
    }

    // A registrar with the permissions but no branch of its own and no live
    // context: BranchContext falls back to the default branch, MAIN, which is
    // not an RME branch, so the real service refuses the status
    // (AuthorizationException) and the presenter must fail closed without
    // failing the page.
    $registrar = userWith(['view_clinic_visits', 'manage_clinic_visits', 'view_registration_consents', 'manage_registration_consents']);
    $registrar->forceFill(['branch_id' => null])->save();

    $response = $this->actingAs($registrar->refresh())
        ->get(route('rme.visits.create', ['patient_id' => $this->patient->id]))
        ->assertOk()
        ->assertSee('data-registration-consent-panel', false)
        ->assertSee('Belum ada persetujuan umum')
        ->assertDontSee('Persetujuan umum valid. Kunjungan dapat didaftarkan.')
        ->assertSee($message)
        ->assertDontSee($notMessage)
        ->assertDontSee('name="registration_consent_id"', false)
        ->assertDontSee(FRCE_FULL_NIK);

    expect($response->getContent())->toMatch('/<button\s+type="submit"\s+disabled aria-disabled="true"[^>]*data-register-visit-submit/');
})->with([
    'enforced' => ['INACTIVE', RegistrationConsentStatus::BLOCKED_MESSAGE, RegistrationConsentStatus::SUSPENDED_MESSAGE],
    'suspended' => ['SUSPENDED', RegistrationConsentStatus::SUSPENDED_MESSAGE, RegistrationConsentStatus::BLOCKED_MESSAGE],
]);
