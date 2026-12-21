<?php

/*
|--------------------------------------------------------------------------
| Consent R2 Candidate V3.2 — historical rendering, print and evidence
|--------------------------------------------------------------------------
| Real PR-C service, policy and database. Synthetic fixture wording only.
| Pending fail-closed unsigned print is proved by an explicit pending override.
| Selected by the existing `FrontOffice` critical-gate token. Prefix `frcd`.
*/

use App\Models\User;
use App\Modules\Consent\Interfaces\RegistrationConsentServiceInterface;
use App\Modules\Consent\Models\RmeRegistrationConsent;
use App\Modules\Consent\Services\RegistrationConsentPanelPresenter;
use App\Modules\Consent\Services\RmeRegistrationConsentService;
use App\Modules\Consent\Support\RegistrationConsentDocument;
use App\Modules\Consent\Support\RegistrationConsentStatus;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\Patient\Models\Patient;
use App\Support\Storage\ClinicalEvidenceStorage;
use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../../Fixtures/consent/previsit-consent-gate-helpers.php';

const FRCD_FULL_NIK = '9901010101018899';
const FRCD_MASKED_NIK = '****8899';

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-06 02:00:00', 'UTC'));
    pcgBoot();

    $this->patient = pcgPatient($this->a, ['name' => 'Pasien Uji Dokumen Sintetis', 'ktp_number' => FRCD_FULL_NIK]);
    $this->fo = User::factory()->create(['branch_id' => $this->a->id]);
    rmeMakeFrontOfficeActive($this->fo, $this->a);
    $this->fo = $this->fo->refresh();
});

afterEach(function () {
    Carbon::setTestNow();
});

function frcdSign(): RmeRegistrationConsent
{
    return pcgSign(test()->patient, test()->fo);
}

function frcdStored(array $snapshot, array $overrides = []): RmeRegistrationConsent
{
    $signer = User::factory()->create();
    $png = base64_decode(substr(validPodSignatureData(), strlen('data:image/png;base64,')), true);
    $path = $overrides['signature_path'] ?? 'registration-consents/sintetis/stored-'.bin2hex(random_bytes(4)).'.png';
    Storage::disk(ClinicalEvidenceStorage::diskName())->put($path, $png);

    $attributes = array_merge([
        'consent_number' => 'PU-SINTETIS-'.random_int(100000, 999999),
        'branch_id' => test()->a->id,
        'patient_id' => test()->patient->id,
        'template_code' => PCG_FIXTURE_CODE,
        'template_version' => is_string($snapshot['version'] ?? null) ? $snapshot['version'] : 'sintetis-1',
        'content_snapshot' => $snapshot,
        'consenter_relationship' => 'self',
        'consenter_name' => 'Pasien Uji Dokumen Sintetis',
        'patient_name_snapshot' => 'Pasien Uji Dokumen Sintetis',
        'patient_identity_number_masked_snapshot' => FRCD_MASKED_NIK,
        'medical_record_number_snapshot' => 'MRN-SINTETIS',
        'signature_path' => $path,
        'signature_sha256' => hash('sha256', $png),
        'document_sha256' => str_repeat('0', 64),
        'signed_at' => '2026-12-06 01:15:00',
        'valid_until' => '2026-12-06 15:59:59',
        'signed_by' => $signer->id,
    ], $overrides);

    $row = new RmeRegistrationConsent($attributes);
    if (! array_key_exists('document_sha256', $overrides)) {
        $attributes['document_sha256'] = RegistrationConsentDocument::sha256($row);
    }

    return RmeRegistrationConsent::query()->create($attributes);
}

function frcdWrapConsents(?callable $verify = null, ?callable $png = null): void
{
    $inner = app(RegistrationConsentServiceInterface::class);
    app()->instance(
        RegistrationConsentServiceInterface::class,
        new class($inner, $verify, $png) implements RegistrationConsentServiceInterface
        {
            public function __construct(
                private RegistrationConsentServiceInterface $inner,
                private $verify,
                private $png,
            ) {}

            public function captureTemplate(): array
            {
                return $this->inner->captureTemplate();
            }

            public function isGateEnforced(): bool
            {
                return $this->inner->isGateEnforced();
            }

            public function isGateSuspended(): bool
            {
                return $this->inner->isGateSuspended();
            }

            public function statusFor(Patient $patient, int $branchId, User $actor): RegistrationConsentStatus
            {
                return $this->inner->statusFor($patient, $branchId, $actor);
            }

            public function sign(Patient $patient, User $operator, array $data): RmeRegistrationConsent
            {
                return $this->inner->sign($patient, $operator, $data);
            }

            public function void(RmeRegistrationConsent $consent, User $operator, string $reason): RmeRegistrationConsent
            {
                return $this->inner->void($consent, $operator, $reason);
            }

            public function signaturePng(RmeRegistrationConsent $consent, User $viewer): ?string
            {
                return $this->png !== null
                    ? ($this->png)($consent, $viewer, $this->inner)
                    : $this->inner->signaturePng($consent, $viewer);
            }

            public function verifyEvidence(RmeRegistrationConsent $consent): string
            {
                return $this->verify !== null
                    ? ($this->verify)($consent, $this->inner)
                    : $this->inner->verifyEvidence($consent);
            }
        }
    );
}

function frcdAssertDiagnosticPrint(string $html): void
{
    expect($html)->toContain('SALINAN DIAGNOSTIK — BUKAN SALINAN KLINIS YANG VALID')
        ->and($html)->not->toContain('SALINAN TERTANDATANGAN')
        ->and($html)->not->toContain('data:image/png;base64,')
        ->and($html)->not->toContain('data-testid="registration-consent-print-action"')
        ->and($html)->not->toContain('onclick="window.print()"');
}

it('renders the stored historical wording, hashes, masked identity and WITA time', function () {
    $consent = frcdSign();
    $fixture = pcgFixtureTemplate();

    $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.show', $consent))
        ->assertOk()
        ->assertSee($fixture['title'])
        ->assertSee($fixture['clauses'][1])
        ->assertSee($fixture['clauses'][2])
        ->assertSee($fixture['declaration'])
        ->assertSee($fixture['location'])
        ->assertSee($fixture['signature_labels']['consenter'])
        ->assertSee($consent->document_sha256)
        ->assertSee($consent->signature_sha256)
        ->assertSee('Bukti dokumen terverifikasi')
        ->assertSee('06/12/2026 10:00 WITA')
        ->assertSee(FRCD_MASKED_NIK)
        ->assertDontSee(FRCD_FULL_NIK)
        ->assertDontSee($consent->signature_path);
});

it('keeps historical rendering unchanged after the current template configuration changes', function () {
    $consent = frcdSign();
    $original = pcgFixtureTemplate();

    pcgUseFixtureTemplate([
        'version' => 'sintetis-2',
        'title' => PCG_FIXTURE_PREFIX.' Judul pengganti',
        'clauses' => [1 => PCG_FIXTURE_PREFIX.' Klausul pengganti.'],
        'declaration' => PCG_FIXTURE_PREFIX.' Pernyataan pengganti.',
        'location' => PCG_FIXTURE_PREFIX.' Lokasi pengganti',
        'signature_labels' => ['consenter' => PCG_FIXTURE_PREFIX.' Label pengganti'],
    ]);

    $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.show', $consent))
        ->assertOk()
        ->assertSee($original['clauses'][1])
        ->assertSee($original['declaration'])
        ->assertSee($original['location'])
        ->assertDontSee(PCG_FIXTURE_PREFIX.' Klausul pengganti.')
        ->assertDontSee(PCG_FIXTURE_PREFIX.' Pernyataan pengganti.')
        ->assertDontSee('sintetis-2');
});

it('renders a supported older snapshot without fabricating missing fields from the current template', function () {
    $signer = User::factory()->create();
    $consent = RmeRegistrationConsent::query()->create([
        'consent_number' => 'PU-SINTETIS-LAMA',
        'branch_id' => $this->a->id,
        'patient_id' => $this->patient->id,
        'template_code' => PCG_FIXTURE_CODE,
        'template_version' => 'sintetis-0',
        'content_snapshot' => [
            'code' => PCG_FIXTURE_CODE,
            'version' => 'sintetis-0',
            'title' => PCG_FIXTURE_PREFIX.' Judul lama',
            'clauses' => [PCG_FIXTURE_PREFIX.' Klausul lama.'],
        ],
        'consenter_relationship' => 'self',
        'consenter_name' => 'Pasien Uji Dokumen Sintetis',
        'patient_name_snapshot' => 'Pasien Uji Dokumen Sintetis',
        'patient_identity_number_masked_snapshot' => FRCD_MASKED_NIK,
        'medical_record_number_snapshot' => 'MRN-SINTETIS',
        'signature_path' => 'registration-consents/sintetis/lama.png',
        'signature_sha256' => str_repeat('a', 64),
        'document_sha256' => str_repeat('b', 64),
        'signed_at' => '2026-12-06 01:15:00',
        'valid_until' => '2026-12-06 15:59:59',
        'signed_by' => $signer->id,
    ]);

    $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.show', $consent))
        ->assertOk()
        ->assertSee(PCG_FIXTURE_PREFIX.' Klausul lama.')
        ->assertSee(PCG_FIXTURE_PREFIX.' Judul lama')
        ->assertDontSee(pcgFixtureTemplate()['location'])
        ->assertDontSee(pcgFixtureTemplate()['declaration'])
        ->assertSee('Bukti tanda tangan tidak tersedia');
});

it('refuses empty, incomplete, mistyped and empty-clause snapshots as historical wording', function (mixed $snapshot) {
    $wording = app(RegistrationConsentPanelPresenter::class)->historicalWording($snapshot);

    expect($wording['available'])->toBeFalse()
        ->and($wording['clauses'])->toBe([])
        ->and($wording['title'])->toBeNull()
        ->and($wording['unavailable_reason'])->toBe('Isi dokumen tersimpan tidak dapat ditampilkan.');
})->with([
    'empty snapshot' => [[]],
    'missing title' => [['version' => 'sintetis-0', 'clauses' => [PCG_FIXTURE_PREFIX.' Klausul']]],
    'missing version' => [['title' => PCG_FIXTURE_PREFIX.' Judul', 'clauses' => [PCG_FIXTURE_PREFIX.' Klausul']]],
    'missing clauses' => [['title' => PCG_FIXTURE_PREFIX.' Judul', 'version' => 'sintetis-0']],
    'title not string' => [['title' => 1, 'version' => 'sintetis-0', 'clauses' => [PCG_FIXTURE_PREFIX.' Klausul']]],
    'version not string' => [['title' => PCG_FIXTURE_PREFIX.' Judul', 'version' => ['sintetis-0'], 'clauses' => [PCG_FIXTURE_PREFIX.' Klausul']]],
    'clauses not array' => [['title' => PCG_FIXTURE_PREFIX.' Judul', 'version' => 'sintetis-0', 'clauses' => PCG_FIXTURE_PREFIX.' Klausul']],
    'empty mandatory clause' => [['title' => PCG_FIXTURE_PREFIX.' Judul', 'version' => 'sintetis-0', 'clauses' => ['']]],
    'whitespace clause' => [['title' => PCG_FIXTURE_PREFIX.' Judul', 'version' => 'sintetis-0', 'clauses' => ['   ']]],
    'r2-shaped missing declaration' => [[
        'title' => PCG_FIXTURE_PREFIX.' Judul',
        'version' => 'sintetis-1',
        'wording_status' => 'approved',
        'clauses' => [PCG_FIXTURE_PREFIX.' Klausul'],
        'signature_labels' => ['consenter' => PCG_FIXTURE_PREFIX.' Label'],
    ]],
    'wording_status absent is not itself a supported version' => [['code' => PCG_FIXTURE_CODE, 'location' => PCG_FIXTURE_PREFIX.' Lokasi']],
]);

it('accepts a complete R2-shaped synthetic snapshot and a readable snapshot without wording_status as diagnostic wording', function () {
    $presenter = app(RegistrationConsentPanelPresenter::class);
    $r2 = $presenter->historicalWording(pcgFixtureTemplate());
    $olderSnapshot = [
        'code' => PCG_FIXTURE_CODE,
        'version' => 'sintetis-0',
        'title' => PCG_FIXTURE_PREFIX.' Judul lama',
        'clauses' => [PCG_FIXTURE_PREFIX.' Klausul lama.'],
    ];
    $older = $presenter->historicalWording($olderSnapshot);

    expect($r2['available'])->toBeTrue()
        ->and($r2['title'])->toBe(pcgFixtureTemplate()['title'])
        ->and($r2['declaration'])->toBe(pcgFixtureTemplate()['declaration'])
        ->and($r2['clauses'])->toBe(array_values(pcgFixtureTemplate()['clauses']))
        ->and($presenter->canonicalClinicalCopyEligible(pcgFixtureTemplate()))->toBeTrue()
        ->and($older['available'])->toBeTrue()
        ->and($older['title'])->toBe(PCG_FIXTURE_PREFIX.' Judul lama')
        ->and($older['declaration'])->toBeNull()
        ->and($older['location'])->toBeNull()
        ->and($older['clauses'])->toBe([PCG_FIXTURE_PREFIX.' Klausul lama.'])
        ->and($presenter->canonicalClinicalCopyEligible($olderSnapshot))->toBeFalse();
});

it('does not invent wording from the current configuration when an incomplete snapshot still has matching hashes', function () {
    $consent = frcdStored(['title' => PCG_FIXTURE_PREFIX.' Judul tanpa klausul']);
    $current = pcgFixtureTemplate();

    expect(app(RmeRegistrationConsentService::class)->verifyEvidence($consent->fresh()))
        ->toBe(RmeRegistrationConsentService::EVIDENCE_OK);

    pcgUseFixtureTemplate([
        'version' => 'sintetis-2',
        'title' => PCG_FIXTURE_PREFIX.' Judul pengganti',
        'clauses' => [1 => PCG_FIXTURE_PREFIX.' Klausul pengganti.'],
        'declaration' => PCG_FIXTURE_PREFIX.' Pernyataan pengganti.',
    ]);

    $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.show', $consent))
        ->assertOk()
        ->assertSee('Isi dokumen tersimpan tidak dapat ditampilkan.')
        ->assertSee('Bukti dokumen terverifikasi')
        ->assertDontSee(PCG_FIXTURE_PREFIX.' Klausul pengganti.')
        ->assertDontSee($current['clauses'][1])
        ->assertDontSee($current['declaration']);

    $html = $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.print', $consent))
        ->assertOk()
        ->assertSee('Isi dokumen tersimpan tidak dapat ditampilkan.')
        ->assertSee('Bukti dokumen terverifikasi')
        ->assertDontSee(PCG_FIXTURE_PREFIX.' Klausul pengganti.')
        ->getContent();

    frcdAssertDiagnosticPrint($html);
});

it('prints an empty snapshot with matching hashes as diagnostic only', function () {
    $consent = frcdStored([]);

    expect(app(RmeRegistrationConsentService::class)->verifyEvidence($consent->fresh()))
        ->toBe(RmeRegistrationConsentService::EVIDENCE_OK);

    $html = $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.print', $consent->fresh()))
        ->assertOk()
        ->assertSee('Isi dokumen tersimpan tidak dapat ditampilkan.')
        ->assertSee('Bukti dokumen terverifikasi')
        ->getContent();

    frcdAssertDiagnosticPrint($html);
});

it('prints a readable verified snapshot without wording_status as diagnostic only', function () {
    $consent = frcdStored([
        'code' => PCG_FIXTURE_CODE,
        'version' => 'sintetis-0',
        'title' => PCG_FIXTURE_PREFIX.' Judul lama',
        'clauses' => [PCG_FIXTURE_PREFIX.' Klausul lama.'],
    ]);

    expect(app(RmeRegistrationConsentService::class)->verifyEvidence($consent->fresh()))
        ->toBe(RmeRegistrationConsentService::EVIDENCE_OK);

    $html = $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.print', $consent->fresh()))
        ->assertOk()
        ->assertSee(PCG_FIXTURE_PREFIX.' Klausul lama.')
        ->assertSee('Bukti dokumen terverifikasi')
        ->assertDontSee(pcgFixtureTemplate()['declaration'])
        ->getContent();

    frcdAssertDiagnosticPrint($html);
});

it('does not treat a readable snapshot without wording_status as a signed clinical copy', function () {
    $consent = frcdStored([
        'code' => PCG_FIXTURE_CODE,
        'version' => 'sintetis-0',
        'title' => PCG_FIXTURE_PREFIX.' Judul lama',
        'clauses' => [PCG_FIXTURE_PREFIX.' Klausul lama.'],
    ]);

    expect(app(RmeRegistrationConsentService::class)->verifyEvidence($consent->fresh()))
        ->toBe(RmeRegistrationConsentService::EVIDENCE_OK)
        ->and(app(RmeRegistrationConsentService::class)->signaturePng($consent->fresh(), $this->fo))
        ->not->toBeNull();

    $html = $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.print', $consent->fresh()))
        ->assertOk()
        ->assertSee(PCG_FIXTURE_PREFIX.' Klausul lama.')
        ->assertSee('Bukti dokumen terverifikasi')
        ->getContent();

    frcdAssertDiagnosticPrint($html);
});

it('refuses non-approved wording_status values as a signed clinical copy', function (mixed $status) {
    $snapshot = pcgFixtureTemplate();
    $snapshot['wording_status'] = $status;
    $consent = frcdStored($snapshot);

    expect(app(RegistrationConsentPanelPresenter::class)->historicalWording($consent->fresh()->content_snapshot)['available'])->toBeTrue()
        ->and(app(RegistrationConsentPanelPresenter::class)->canonicalClinicalCopyEligible($consent->fresh()->content_snapshot))->toBeFalse()
        ->and(app(RmeRegistrationConsentService::class)->verifyEvidence($consent->fresh()))
        ->toBe(RmeRegistrationConsentService::EVIDENCE_OK);

    $html = $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.print', $consent->fresh()))
        ->assertOk()
        ->assertSee(pcgFixtureTemplate()['clauses'][1])
        ->getContent();

    frcdAssertDiagnosticPrint($html);
})->with([
    'null' => [null],
    'empty' => [''],
    'non-string' => [1],
    'pending' => ['pending'],
    'draft' => ['draft'],
    'uppercase APPROVED' => ['APPROVED'],
    'unsupported' => ['legacy'],
]);

it('refuses missing or malformed canonical capture fields as a signed clinical copy', function (string $defect) {
    $snapshot = pcgFixtureTemplate();

    match ($defect) {
        'missing code' => $snapshot = array_diff_key($snapshot, ['code' => true]),
        'missing declaration' => $snapshot = array_diff_key($snapshot, ['declaration' => true]),
        'missing signature_labels' => $snapshot = array_diff_key($snapshot, ['signature_labels' => true]),
        'missing minimum_signer_age' => $snapshot = array_diff_key($snapshot, ['minimum_signer_age' => true]),
        'missing location key' => $snapshot = array_diff_key($snapshot, ['location' => true]),
        'malformed location' => $snapshot['location'] = ['bukan teks'],
        'minimum_signer_age not int' => $snapshot['minimum_signer_age'] = '18',
        'empty consenter label' => $snapshot['signature_labels'] = ['consenter' => ''],
    };

    $consent = frcdStored($snapshot);

    expect(app(RegistrationConsentPanelPresenter::class)->canonicalClinicalCopyEligible($consent->fresh()->content_snapshot))->toBeFalse()
        ->and(app(RmeRegistrationConsentService::class)->verifyEvidence($consent->fresh()))
        ->toBe(RmeRegistrationConsentService::EVIDENCE_OK);

    $html = $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.print', $consent->fresh()))
        ->assertOk()
        ->getContent();

    frcdAssertDiagnosticPrint($html);
})->with([
    'missing code',
    'missing declaration',
    'missing signature_labels',
    'missing minimum_signer_age',
    'missing location key',
    'malformed location',
    'minimum_signer_age not int',
    'empty consenter label',
]);

it('prints an approved canonical snapshot with a null location as a signed clinical copy', function () {
    $snapshot = pcgFixtureTemplate();
    $snapshot['location'] = null;
    $consent = frcdStored($snapshot);

    expect(app(RegistrationConsentPanelPresenter::class)->canonicalClinicalCopyEligible($consent->fresh()->content_snapshot))->toBeTrue()
        ->and(app(RmeRegistrationConsentService::class)->verifyEvidence($consent->fresh()))
        ->toBe(RmeRegistrationConsentService::EVIDENCE_OK);

    $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.print', $consent->fresh()))
        ->assertOk()
        ->assertSee('SALINAN TERTANDATANGAN')
        ->assertSee('data:image/png;base64,', false)
        ->assertSee('Cetak')
        ->assertDontSee('SALINAN DIAGNOSTIK');
});

it('does not offer signed clinical print when evidence verifies but signature retrieval returns empty bytes', function (mixed $bytes) {
    $consent = frcdSign();
    expect(app(RmeRegistrationConsentService::class)->verifyEvidence($consent->fresh()))
        ->toBe(RmeRegistrationConsentService::EVIDENCE_OK);

    frcdWrapConsents(png: fn () => $bytes);

    $html = $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.print', $consent))
        ->assertOk()
        ->assertSee('Tanda tangan tidak tersedia')
        ->assertSee('Bukti dokumen terverifikasi')
        ->getContent();

    frcdAssertDiagnosticPrint($html);
})->with([
    'null bytes' => [null],
    'empty bytes' => [''],
]);

it('does not offer signed clinical print when signature retrieval throws', function () {
    $consent = frcdSign();
    expect(app(RmeRegistrationConsentService::class)->verifyEvidence($consent->fresh()))
        ->toBe(RmeRegistrationConsentService::EVIDENCE_OK);

    frcdWrapConsents(png: function () {
        throw new RuntimeException('synthetic signature read fault');
    });

    $html = $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.print', $consent))
        ->assertOk()
        ->assertSee('Tanda tangan tidak tersedia')
        ->assertDontSee('synthetic signature read fault')
        ->getContent();

    frcdAssertDiagnosticPrint($html);
});

it('refuses to render malformed snapshot content as wording', function () {
    $signer = User::factory()->create();
    $consent = RmeRegistrationConsent::query()->create([
        'consent_number' => 'PU-SINTETIS-RUSAK',
        'branch_id' => $this->a->id,
        'patient_id' => $this->patient->id,
        'template_code' => PCG_FIXTURE_CODE,
        'template_version' => 'sintetis-1',
        'content_snapshot' => [
            'title' => PCG_FIXTURE_PREFIX.' Judul',
            'clauses' => [['nested' => '<script>alert(1)</script>']],
        ],
        'consenter_relationship' => 'self',
        'consenter_name' => 'Pasien Uji Dokumen Sintetis',
        'patient_name_snapshot' => 'Pasien Uji Dokumen Sintetis',
        'patient_identity_number_masked_snapshot' => FRCD_MASKED_NIK,
        'medical_record_number_snapshot' => 'MRN-SINTETIS',
        'signature_path' => 'registration-consents/sintetis/rusak.png',
        'signature_sha256' => str_repeat('c', 64),
        'document_sha256' => str_repeat('d', 64),
        'signed_at' => '2026-12-06 01:15:00',
        'valid_until' => '2026-12-06 15:59:59',
        'signed_by' => $signer->id,
    ]);

    $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.show', $consent))
        ->assertOk()
        ->assertSee('Isi dokumen tersimpan tidak dapat ditampilkan.')
        ->assertDontSee('<script>alert(1)</script>', false)
        ->assertDontSee(pcgFixtureTemplate()['clauses'][1]);

    $html = $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.print', $consent))
        ->assertOk()
        ->assertSee('Isi dokumen tersimpan tidak dapat ditampilkan.')
        ->getContent();

    frcdAssertDiagnosticPrint($html);
});

it('escapes stored clause text instead of rendering it as HTML', function () {
    $signer = User::factory()->create();
    $row = RmeRegistrationConsent::query()->create([
        'consent_number' => 'PU-SINTETIS-ESCAPE',
        'branch_id' => $this->a->id,
        'patient_id' => $this->patient->id,
        'template_code' => PCG_FIXTURE_CODE,
        'template_version' => 'sintetis-1',
        'content_snapshot' => [
            'title' => PCG_FIXTURE_PREFIX.' Judul',
            'version' => 'sintetis-1',
            'clauses' => [PCG_FIXTURE_PREFIX.' <script>alert(1)</script>'],
            'declaration' => PCG_FIXTURE_PREFIX.' Pernyataan.',
            'location' => PCG_FIXTURE_PREFIX.' Lokasi',
            'signature_labels' => ['consenter' => PCG_FIXTURE_PREFIX.' Label'],
        ],
        'consenter_relationship' => 'self',
        'consenter_name' => 'Pasien Uji Dokumen Sintetis',
        'patient_name_snapshot' => 'Pasien Uji Dokumen Sintetis',
        'patient_identity_number_masked_snapshot' => FRCD_MASKED_NIK,
        'medical_record_number_snapshot' => 'MRN-SINTETIS',
        'signature_path' => 'registration-consents/sintetis/escape.png',
        'signature_sha256' => str_repeat('e', 64),
        'document_sha256' => str_repeat('f', 64),
        'signed_at' => '2026-12-06 01:15:00',
        'valid_until' => '2026-12-06 15:59:59',
        'signed_by' => $signer->id,
    ]);

    $html = $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.show', $row))
        ->assertOk()
        ->getContent();

    expect($html)->toContain(e(PCG_FIXTURE_PREFIX.' <script>alert(1)</script>'))
        ->and($html)->not->toContain('<script>alert(1)</script>');

    $print = $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.print', $row))
        ->assertOk()
        ->assertSee(e(PCG_FIXTURE_PREFIX.' <script>alert(1)</script>'), false)
        ->getContent();

    expect($print)->not->toContain('<script>alert(1)</script>');
    frcdAssertDiagnosticPrint($print);
});

it('prints a signed copy from the immutable snapshot with hashes, masked identity and WITA time', function () {
    $consent = frcdSign();
    $fixture = pcgFixtureTemplate();

    $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.print', $consent))
        ->assertOk()
        ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
        ->assertSee('SALINAN TERTANDATANGAN')
        ->assertSee($fixture['clauses'][1])
        ->assertSee($fixture['declaration'])
        ->assertSee($fixture['location'])
        ->assertSee($consent->document_sha256)
        ->assertSee($consent->signature_sha256)
        ->assertSee(FRCD_MASKED_NIK)
        ->assertDontSee(FRCD_FULL_NIK)
        ->assertSee('06/12/2026 10:00 WITA')
        ->assertSee('data:image/png;base64,', false)
        ->assertSee('Cetak')
        ->assertDontSee('SALINAN DIAGNOSTIK')
        ->assertDontSee('SALINAN BELUM DITANDATANGANI')
        ->assertDontSee($consent->signature_path);
});

it('prints an unsigned copy without creating a consent record', function () {
    $before = RmeRegistrationConsent::query()->count();
    $fixture = pcgFixtureTemplate();

    $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.print-unsigned', $this->patient))
        ->assertOk()
        ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
        ->assertSee('SALINAN BELUM DITANDATANGANI')
        ->assertSee('BUKAN PERSETUJUAN YANG VALID')
        ->assertSee($fixture['clauses'][1])
        ->assertSee(FRCD_MASKED_NIK)
        ->assertDontSee(FRCD_FULL_NIK)
        ->assertDontSee('SALINAN TERTANDATANGAN');

    expect(RmeRegistrationConsent::query()->count())->toBe($before);
});

it('refuses an unsigned print of pending wording and never presents it as approved', function () {
    $registry = require base_path('config/rme_consent.php');
    $registry['registration_templates']['PERSETUJUAN_UMUM']['wording_status'] = 'pending';
    config()->set('rme_consent.registration_template', 'PERSETUJUAN_UMUM');
    config()->set('rme_consent.registration_templates', $registry['registration_templates']);
    $pending = config('rme_consent.registration_templates.PERSETUJUAN_UMUM');

    expect($pending['wording_status'])->toBe('pending');

    $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.print-unsigned', $this->patient))
        ->assertOk()
        ->assertSee('SALINAN BELUM DITANDATANGANI')
        ->assertSee('Teks Persetujuan Umum belum disetujui')
        ->assertDontSee($pending['clauses'][1])
        ->assertDontSee($pending['declaration']);
});

it('never represents missing, mismatched or corrupted evidence as a verified signed document', function (string $mode, string $label) {
    $consent = frcdSign();
    $disk = Storage::disk(ClinicalEvidenceStorage::diskName());

    if ($mode === 'missing') {
        $disk->delete($consent->signature_path);
    } elseif ($mode === 'signature') {
        $png = base64_decode(substr(validPodSignatureData(), strlen('data:image/png;base64,')), true);
        $disk->put($consent->signature_path, $png."\x00");
    } else {
        $signer = User::factory()->create();
        $consent = RmeRegistrationConsent::query()->create([
            'consent_number' => 'PU-SINTETIS-HASH',
            'branch_id' => $this->a->id,
            'patient_id' => $this->patient->id,
            'template_code' => PCG_FIXTURE_CODE,
            'template_version' => 'sintetis-1',
            'content_snapshot' => pcgFixtureTemplate(),
            'consenter_relationship' => 'self',
            'consenter_name' => 'Pasien Uji Dokumen Sintetis',
            'patient_name_snapshot' => 'Pasien Uji Dokumen Sintetis',
            'patient_identity_number_masked_snapshot' => FRCD_MASKED_NIK,
            'medical_record_number_snapshot' => 'MRN-SINTETIS',
            'signature_path' => $consent->signature_path,
            'signature_sha256' => $consent->signature_sha256,
            'document_sha256' => str_repeat('0', 64),
            'signed_at' => '2026-12-06 02:00:00',
            'valid_until' => '2026-12-06 15:59:59',
            'signed_by' => $signer->id,
        ]);
    }

    expect(app(RmeRegistrationConsentService::class)->verifyEvidence($consent->fresh()))
        ->not->toBe(RmeRegistrationConsentService::EVIDENCE_OK);

    $html = $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.print', $consent->fresh()))
        ->assertOk()
        ->assertSee($label)
        ->assertSee('tidak dinyatakan terverifikasi')
        ->assertSee('SALINAN DIAGNOSTIK — BUKAN SALINAN KLINIS YANG VALID')
        ->assertDontSee('Bukti dokumen terverifikasi')
        ->assertDontSee('SALINAN TERTANDATANGAN')
        ->getContent();

    expect($html)->not->toContain('data:image/png;base64,')
        ->and($html)->not->toContain('data-testid="registration-consent-print-action"')
        ->and($html)->not->toContain('onclick="window.print()"');
})->with([
    'missing signature' => ['missing', 'Bukti tanda tangan tidak tersedia'],
    'signature mismatch' => ['signature', 'Bukti tanda tangan tidak cocok'],
    'document mismatch' => ['document', 'Bukti dokumen tidak cocok'],
]);

it('does not embed a signature or offer clinical print when evidence verification throws', function () {
    $consent = frcdSign();
    $inner = app(RegistrationConsentServiceInterface::class);
    app()->instance(
        RegistrationConsentServiceInterface::class,
        new class($inner) implements RegistrationConsentServiceInterface
        {
            public function __construct(private RegistrationConsentServiceInterface $inner) {}

            public function captureTemplate(): array
            {
                return $this->inner->captureTemplate();
            }

            public function isGateEnforced(): bool
            {
                return $this->inner->isGateEnforced();
            }

            public function isGateSuspended(): bool
            {
                return $this->inner->isGateSuspended();
            }

            public function statusFor(Patient $patient, int $branchId, User $actor): RegistrationConsentStatus
            {
                return $this->inner->statusFor($patient, $branchId, $actor);
            }

            public function sign(Patient $patient, User $operator, array $data): RmeRegistrationConsent
            {
                return $this->inner->sign($patient, $operator, $data);
            }

            public function void(RmeRegistrationConsent $consent, User $operator, string $reason): RmeRegistrationConsent
            {
                return $this->inner->void($consent, $operator, $reason);
            }

            public function signaturePng(RmeRegistrationConsent $consent, User $viewer): ?string
            {
                return $this->inner->signaturePng($consent, $viewer);
            }

            public function verifyEvidence(RmeRegistrationConsent $consent): string
            {
                throw new RuntimeException('synthetic verifier fault');
            }
        }
    );

    $html = $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.print', $consent))
        ->assertOk()
        ->assertSee('Bukti dokumen tidak dapat diverifikasi')
        ->assertSee('tidak dinyatakan terverifikasi')
        ->assertSee('SALINAN DIAGNOSTIK — BUKAN SALINAN KLINIS YANG VALID')
        ->assertDontSee('Bukti dokumen terverifikasi')
        ->assertDontSee('SALINAN TERTANDATANGAN')
        ->assertDontSee('synthetic verifier fault')
        ->getContent();

    expect($html)->not->toContain('data:image/png;base64,')
        ->and($html)->not->toContain('onclick="window.print()"');
});

it('does not treat intact signature bytes as printable when the document hash is invalid', function () {
    $consent = frcdSign();
    $signer = User::factory()->create();
    $invalid = RmeRegistrationConsent::query()->create([
        'consent_number' => 'PU-SINTETIS-PRINT-HASH',
        'branch_id' => $this->a->id,
        'patient_id' => $this->patient->id,
        'template_code' => PCG_FIXTURE_CODE,
        'template_version' => 'sintetis-1',
        'content_snapshot' => pcgFixtureTemplate(),
        'consenter_relationship' => 'self',
        'consenter_name' => 'Pasien Uji Dokumen Sintetis',
        'patient_name_snapshot' => 'Pasien Uji Dokumen Sintetis',
        'patient_identity_number_masked_snapshot' => FRCD_MASKED_NIK,
        'medical_record_number_snapshot' => 'MRN-SINTETIS',
        'signature_path' => $consent->signature_path,
        'signature_sha256' => $consent->signature_sha256,
        'document_sha256' => str_repeat('0', 64),
        'signed_at' => '2026-12-06 02:00:00',
        'valid_until' => '2026-12-06 15:59:59',
        'signed_by' => $signer->id,
    ]);

    expect(app(RmeRegistrationConsentService::class)->verifyEvidence($invalid->fresh()))
        ->toBe(RmeRegistrationConsentService::EVIDENCE_DOCUMENT_MISMATCH)
        ->and(app(RmeRegistrationConsentService::class)->signaturePng($invalid->fresh(), $this->fo))
        ->not->toBeNull();

    $html = $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.print', $invalid->fresh()))
        ->assertOk()
        ->assertSee('Bukti dokumen tidak cocok')
        ->assertSee('SALINAN DIAGNOSTIK — BUKAN SALINAN KLINIS YANG VALID')
        ->assertDontSee('SALINAN TERTANDATANGAN')
        ->getContent();

    expect($html)->not->toContain('data:image/png;base64,');
});

it('prints a voided consent as Dibatalkan and never as valid active consent', function () {
    $consent = frcdSign();
    $supervisor = userInRole('Supervisor RME');
    $supervisor->forceFill(['branch_id' => $this->a->id])->save();

    app(RmeRegistrationConsentService::class)->void($consent, $supervisor->refresh(), 'Penanda tangan keliru (uji dokumen).');

    $this->actingAs($this->fo)
        ->get(route('rme.registration-consents.print', $consent->fresh()))
        ->assertOk()
        ->assertSee('SALINAN TERTANDATANGAN')
        ->assertSee('DIBATALKAN')
        ->assertSee('bukan persetujuan aktif yang valid')
        ->assertSee('Dibatalkan')
        ->assertSee('data:image/png;base64,', false)
        ->assertSee('Cetak')
        ->assertDontSee('Persetujuan umum valid')
        ->assertDontSee('SALINAN DIAGNOSTIK');
});

it('denies print to Kasir and Doctor, another branch, and never leaks a full identity number', function () {
    $consent = frcdSign();

    $kasir = User::factory()->create(['branch_id' => $this->a->id]);
    rmeMakeKasirActive($kasir, $this->a);
    $this->actingAs($kasir->refresh())
        ->get(route('rme.registration-consents.show', $consent))
        ->assertOk()
        ->assertSee(pcgFixtureTemplate()['clauses'][1])
        ->assertDontSee(route('rme.registration-consents.print', $consent), false)
        ->assertDontSee(FRCD_FULL_NIK);
    $this->actingAs($kasir)->get(route('rme.registration-consents.print', $consent))->assertForbidden();
    $this->actingAs($kasir)->get(route('rme.registration-consents.signature', $consent))->assertForbidden();

    $doctor = rmeMakeDoctorOnline(Doctor::factory()->create(), $this->a);
    $this->actingAs($doctor)->get(route('rme.registration-consents.print', $consent))->assertForbidden();
    $this->actingAs($doctor)->get(route('rme.registration-consents.signature', $consent))->assertForbidden();

    $other = User::factory()->create(['branch_id' => $this->b->id]);
    rmeMakeFrontOfficeActive($other, $this->b);
    $this->actingAs($other->refresh())->get(route('rme.registration-consents.print', $consent))->assertNotFound();

    // Unsigned print follows the capture (`create`) scope: patient identity is
    // globally selectable across RME branches, so a Front Office account at B
    // may open the same unsigned copy the capture page would show. It still
    // never leaks a full identity number and never writes a consent row.
    $before = RmeRegistrationConsent::query()->count();
    $capture = $this->actingAs($other)->get(route('rme.registration-consents.create', $this->patient));
    $unsigned = $this->actingAs($other)->get(route('rme.registration-consents.print-unsigned', $this->patient));
    expect($unsigned->status())->toBe($capture->status());
    $unsigned->assertDontSee(FRCD_FULL_NIK);
    expect(RmeRegistrationConsent::query()->count())->toBe($before);
});

it('keeps document hashing on the canonical RegistrationConsentDocument implementation', function () {
    $consent = frcdSign();

    expect(RegistrationConsentDocument::sha256($consent->fresh()))->toBe($consent->document_sha256)
        ->and(app(RmeRegistrationConsentService::class)->verifyEvidence($consent->fresh()))
        ->toBe(RmeRegistrationConsentService::EVIDENCE_OK);
});
