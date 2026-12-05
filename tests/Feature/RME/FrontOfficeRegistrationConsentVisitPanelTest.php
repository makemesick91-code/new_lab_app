<?php

/*
|--------------------------------------------------------------------------
| RME-PREVISIT-CONSENT-GATE-1 PR-D — the General Consent panel on
| "Daftar Kunjungan Baru", and the frozen PTM screens
|--------------------------------------------------------------------------
| The panel renders the server-decided status (PR-C's service, replaced here by
| the test-only fake, 68jx §2) for a PRESELECTED patient: masked identity, the
| state, the exact blocked message, the capture link, and the Register button
| disabled only while the server reports an enforced gate without a valid
| consent. The status is asked for the registration branch from the server
| authority, never the request's branch_id (CG-05). ClinicVisitService decides
| again on submit; that is PR-C's suite. The PTM consent screens, controller
| and requests are frozen: their bytes are pinned to the PR-B base.
|
| Synthetic values only. Selected by the existing `FrontOffice` critical-gate
| token in BOTH runner variants and declared in critical_gate_mandatory_suites
| (CG-19). Helper prefix `frcp`.
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\Consent\Support\RegistrationConsentStatus;
use App\Modules\Patient\Models\Patient;
use App\Modules\RmeOnlineContext\Middleware\EnsureRmeOnlineContext;
use Database\Seeders\BranchSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Tests\Support\RegistrationConsent\FakeRegistrationConsentService;

const FRCP_FULL_NIK = '9903030303038765';
const FRCP_BLOCKED = 'Pendaftaran kunjungan tidak dapat dilakukan karena pasien belum menandatangani formulir persetujuan yang diwajibkan.';

beforeEach(function () {
    test()->seed(BranchSeeder::class);
    seedAccessControl();
    $this->withoutMiddleware(EnsureRmeOnlineContext::class);

    $this->branchA = Branch::factory()->create(['code' => 'FRPA', 'is_active' => true, 'is_rme_enabled' => true]);
    $this->branchB = Branch::factory()->create(['code' => 'FRPB', 'is_active' => true, 'is_rme_enabled' => true]);
    $this->patient = Patient::factory()->create([
        'branch_id' => $this->branchA->id,
        'name' => 'Pasien Panel Sintetis',
        'ktp_number' => FRCP_FULL_NIK,
    ]);
    $this->fake = FakeRegistrationConsentService::install();
});

function frcpUser(string $role = 'Front Office', ?Branch $branch = null): User
{
    $user = userInRole($role);
    $user->forceFill(['branch_id' => ($branch ?? test()->branchA)->id])->save();

    return $user->refresh();
}

function frcpPage(array $query, ?User $user = null)
{
    return test()->actingAs($user ?? frcpUser())->get(route('rme.visits.create', $query));
}

it('blocks with the exact directive text and disables Register when the enforced gate has no valid consent', function () {
    $this->fake->status = FakeRegistrationConsentService::statusOf('NONE', gateEnforced: true, blockedMessage: FRCP_BLOCKED);

    $response = frcpPage(['patient_id' => $this->patient->id])
        ->assertOk()
        ->assertSee('data-registration-consent-panel', false)
        ->assertSee(FRCP_BLOCKED)
        ->assertSee('Belum ada persetujuan umum')
        ->assertSee('****8765')
        ->assertDontSee(FRCP_FULL_NIK)
        ->assertSee(route('rme.registration-consents.create', $this->patient), false)
        ->assertSee('Pasien baru: simpan data pasien di Master Data Pasien terlebih dahulu', false)
        ->assertDontSee('name="registration_consent_id"', false);

    expect($response->getContent())->toMatch('/<button\s+type="submit"\s+disabled aria-disabled="true"[^>]*data-register-visit-submit/');
});

it('falls back to the exact directive text when the status carries no message', function (string $state) {
    $this->fake->status = FakeRegistrationConsentService::statusOf($state, consentId: null, gateEnforced: true);

    frcpPage(['patient_id' => $this->patient->id])->assertOk()->assertSee(FRCP_BLOCKED);
})->with(['NONE', 'USED', 'VOIDED', 'LAPSED']);

it('shows a valid consent, posts its id with the visit and enables Register', function () {
    $this->fake->status = FakeRegistrationConsentService::statusOf('VALID_UNUSED', consentId: 4242, consentNumber: 'PU-SINTETIS-1',
        signedAtWita: '06/12/2026 09:15 WITA', validUntilWita: '06/12/2026 23:59 WITA',
        templateVersion: 'T-1', consenterRelationship: 'self', gateEnforced: true,
    );

    $response = frcpPage(['patient_id' => $this->patient->id])
        ->assertOk()
        ->assertSee('Persetujuan umum valid')
        ->assertSee('PU-SINTETIS-1')
        ->assertSee('06/12/2026 23:59 WITA')
        ->assertSee('name="registration_consent_id" value="4242"', false)
        ->assertDontSee(FRCP_BLOCKED)
        ->assertDontSee(route('rme.registration-consents.create', $this->patient), false);

    expect($response->getContent())->not->toMatch('/<button\s+type="submit"\s+disabled aria-disabled="true"[^>]*data-register-visit-submit/');
});

it('never blocks while the gate is not enforced', function () {
    $this->fake->status = FakeRegistrationConsentService::statusOf('NONE', gateEnforced: false);

    $response = frcpPage(['patient_id' => $this->patient->id])
        ->assertOk()
        ->assertSee('Kewajiban persetujuan umum belum diaktifkan')
        ->assertDontSee(FRCP_BLOCKED);

    expect($response->getContent())->not->toMatch('/<button\s+type="submit"\s+disabled aria-disabled="true"[^>]*data-register-visit-submit/');
});

it('asks the status for the server branch, never the request branch_id', function () {
    frcpPage(['patient_id' => $this->patient->id, 'branch_id' => $this->branchB->id])->assertOk();

    expect($this->fake->statusCalls)->toHaveCount(1)
        ->and($this->fake->statusCalls[0]['branch'])->toBe($this->branchA->id)
        ->and($this->fake->statusCalls[0]['patient'])->toBe($this->patient->id);
});

it('renders no panel and asks nothing without a preselected patient, only the check link', function () {
    frcpPage([])
        ->assertOk()
        ->assertDontSee('data-registration-consent-panel ', false)
        ->assertSee('data-registration-consent-panel-empty', false);

    expect($this->fake->statusCalls)->toBe([]);
});

it('renders no status for a patient the consent policy keeps out of scope', function () {
    $other = Patient::factory()->create(['branch_id' => $this->branchB->id, 'ktp_number' => '9904040404041111']);

    frcpPage(['patient_id' => $other->id])
        ->assertOk()
        ->assertDontSee('data-registration-consent-panel ', false)
        ->assertDontSee('9904040404041111');

    expect($this->fake->statusCalls)->toBe([]);
});

it('offers no capture link to a registrar without the capture permission', function () {
    $this->fake->status = FakeRegistrationConsentService::statusOf('NONE', gateEnforced: true);
    $user = userWith(['view_clinic_visits', 'manage_clinic_visits', 'view_registration_consents']);
    $user->forceFill(['branch_id' => $this->branchA->id])->save();

    frcpPage(['patient_id' => $this->patient->id], $user->refresh())
        ->assertOk()
        ->assertSee(FRCP_BLOCKED)
        ->assertDontSee(route('rme.registration-consents.create', $this->patient), false);
});

it('keeps the visit form usable, blocked and without a consent id when the service refuses the status (review LOW-3)', function (bool $suspended) {
    $this->fake->statusThrows = new AuthorizationException('synthetic refusal');
    $this->fake->gateEnforced = true;
    $this->fake->gateSuspended = $suspended;

    $response = frcpPage(['patient_id' => $this->patient->id])
        ->assertOk()
        ->assertSee('data-registration-consent-panel', false)
        ->assertSee($suspended ? RegistrationConsentStatus::SUSPENDED_MESSAGE : FRCP_BLOCKED)
        ->assertDontSee($suspended ? FRCP_BLOCKED : RegistrationConsentStatus::SUSPENDED_MESSAGE)
        ->assertDontSee('synthetic refusal')
        ->assertDontSee('name="registration_consent_id"', false);

    expect($this->fake->statusCalls)->toHaveCount(1)
        ->and($response->getContent())->toMatch('/<button\s+type="submit"\s+disabled aria-disabled="true"[^>]*data-register-visit-submit/');
})->with(['enforced' => false, 'suspended (review LOW-1)' => true]);

it('keeps the PTM consent screens, controller and requests byte-identical to the base', function () {
    $pinned = [
        'resources/views/rme/consents/countersign.blade.php' => 'e14352ad7cdddeff7ce6adbc1640c9cd1d6aae706e9ef52eb22109b791a1e133',
        'resources/views/rme/consents/create.blade.php' => '7701bee546f4ed0a5497cbc9d8c15d7621ed3fb2f894cc72176a925222e20ddc',
        'resources/views/rme/consents/print.blade.php' => 'e13422411d32337fbb3beba9be00d469321185d2e827a72d2cd80d71a3ddf347',
        'resources/views/rme/consents/show.blade.php' => 'a9c4304ede6e8d9456d50730310e27b9504e2ef42281a33da3a17b56e43a26e0',
        'resources/views/rme/consents/partials/document-styles.blade.php' => '15cc2cb2006bcddfb79122d2ac2cadd230c6585f3de206ec5168ccb9dca8f920',
        'resources/views/rme/consents/partials/document.blade.php' => '0457a571e01b1a08c6b61805d48af364f936dfccfa35edc2121e3f282c4b8fd5',
        'app/Modules/Consent/Controllers/RmeVisitConsentController.php' => 'e08d4ffaf81b3bc01ecbd5cc7355f96a33886c3e927fd794e992dba047035832',
        'app/Modules/Consent/Requests/CountersignRmeVisitConsentRequest.php' => 'ba5481a0ae0eda8365e736bf9e886009120e23ef8cec82ba2eda913290776ff7',
        'app/Modules/Consent/Requests/StoreRmeVisitConsentRequest.php' => '70b4732beb66be517c54a21eefc184b0a719dfea2c3430ac1713f16be7c34a7f',
        'app/Modules/Consent/Requests/VoidRmeVisitConsentRequest.php' => '6a21db9e62846d84474a480d23224a04814d1e8db46c56feb9880eb3f122431f',
    ];

    foreach ($pinned as $path => $sha256) {
        expect(hash_file('sha256', base_path($path)))->toBe($sha256, $path);
    }

    expect(glob(resource_path('views/rme/consents/*.blade.php')))->toHaveCount(4)
        ->and(glob(resource_path('views/rme/consents/partials/*.blade.php')))->toHaveCount(2);
});
