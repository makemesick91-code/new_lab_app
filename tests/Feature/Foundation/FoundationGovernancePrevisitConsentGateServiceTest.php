<?php

/*
| RME-PREVISIT-CONSENT-GATE-1 PR-C — the General Consent domain service
| (68jl §4, 68jm §1.3, §3 and §4, 68jn A, 68jo S1).
|
| - sign(): template server-chosen and approved, shown version checked, explicit
|   read confirmation, guardian rules (OD-PVC-4), branch from the server
|   authority (CG-05), signature SHA-256 of the exact PNG bytes, document SHA-256
|   excluding patient_id, signed_at server UTC, valid_until = end of the WITA day,
|   GC-YYYYMM-NNNNNN numbering, evidence on the private clinical disk only.
| - statusFor(), captureTemplate(), signaturePng(), the policy.
| - void(): supervised, maker ≠ checker, refused from in_progress onward with a
|   discrepancy audit event (68jn A, T44/T45); the artefact check fails closed on
|   an unknown referencing table (T43).
| - The template contract (68jm §4.1) and the synthetic fixture never reachable
|   from config/, app/ or resources/ (T40).
|
| PostgreSQL 16; synthetic identities and the synthetic template only. Selected
| by the `FoundationGovernance` critical-gate token in both runner variants and
| declared in critical_gate_mandatory_suites (CG-19).
*/

use App\Modules\Branch\Services\BranchContext;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Consent\Models\RmeRegistrationConsent;
use App\Modules\Consent\Policies\RmeRegistrationConsentPolicy;
use App\Modules\Consent\Services\RmeRegistrationConsentService;
use App\Modules\Consent\Support\RegistrationConsentDocument;
use App\Modules\Consent\Support\RegistrationConsentStatus;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\DoctorDevice\Models\DoctorDevice;
use App\Modules\FrontOfficeDevice\Services\FrontOfficeBranchDeviceLockService;
use App\Modules\LabOrder\Models\AuditLog;
use App\Modules\Prescription\Models\RmePrescription;
use App\Modules\RME\Models\PatientDoctorAssignment;
use App\Support\Storage\ClinicalEvidenceStorage;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Fixtures/consent/previsit-consent-gate-helpers.php';

beforeEach(function () {
    // 2026-12-06 16:30 UTC = 2026-12-07 00:30 WITA: the clinical day differs from the UTC date.
    Carbon::setTestNow(Carbon::parse('2026-12-06 16:30:00', 'UTC'));
    pcgBoot();
    $this->fo = pcgFrontOffice($this->a);
    $this->patient = pcgPatient($this->a);
});

afterEach(function () {
    Carbon::setTestNow();
});

/** The validation message on $key thrown by $call, or null. */
function pcgsMessage(Closure $call, string $key): ?string
{
    try {
        $call();
    } catch (ValidationException $e) {
        return $e->errors()[$key][0] ?? ('other: '.json_encode(array_keys($e->errors())));
    }

    return null;
}

/*
|--------------------------------------------------------------------------
| Sign
|--------------------------------------------------------------------------
*/

it('T05 signs a General Consent with server-derived branch, time, number, validity and both digests', function () {
    $consent = pcgSign($this->patient, $this->fo);
    $raw = DB::table('trx_rme_registration_consents')->where('id', $consent->id)->first();

    $png = base64_decode(substr(validPodSignatureData(), strlen('data:image/png;base64,')));

    expect((int) $raw->branch_id)->toBe((int) $this->a->id)
        ->and((int) $raw->patient_id)->toBe((int) $this->patient->id)
        ->and($raw->consent_number)->toBe('GC-202612-000001')
        ->and($raw->signed_at)->toBe('2026-12-06 16:30:00')
        // End of 2026-12-07 WITA = 15:59:59 UTC that day.
        ->and($raw->valid_until)->toBe('2026-12-07 15:59:59')
        ->and($raw->template_code)->toBe(PCG_FIXTURE_CODE)
        ->and($raw->template_version)->toBe('sintetis-1')
        ->and($raw->signature_sha256)->toBe(hash('sha256', $png))
        ->and($raw->document_sha256)->toBe(RegistrationConsentDocument::sha256($consent->fresh()))
        ->and($raw->consenter_name)->toBe($this->patient->name)
        ->and($raw->consenter_identity_number)->toBeNull()
        ->and($raw->patient_identity_number_masked_snapshot)->toBe('****1234')
        ->and((int) $raw->signed_by)->toBe((int) $this->fo->id)
        ->and($raw->voided_at)->toBeNull();

    // Private clinical evidence disk only, the exact bytes.
    expect(ClinicalEvidenceStorage::disk()->get($raw->signature_path))->toBe($png)
        ->and($raw->signature_path)->toStartWith('registration-consents/GC-202612-000001/');

    $second = pcgSign($this->patient, $this->fo);
    expect($second->consent_number)->toBe('GC-202612-000002');

    expect(app(RmeRegistrationConsentService::class)->verifyEvidence($consent->fresh()))->toBe(RmeRegistrationConsentService::EVIDENCE_OK);
});

it('T05 ignores any request branch, time or number: they come from the server', function () {
    $consent = pcgSign($this->patient, $this->fo, [
        'branch_id' => $this->b->id,
        'signed_at' => '2020-01-01 00:00:00',
        'consent_number' => 'GC-FORGED',
        'valid_until' => '2099-01-01 00:00:00',
    ]);

    expect((int) $consent->branch_id)->toBe((int) $this->a->id)
        ->and($consent->consent_number)->toStartWith('GC-202612-')
        ->and($consent->signed_at->format('Y-m-d H:i:s'))->toBe('2026-12-06 16:30:00');
});

it('the document digest excludes patient_id, so a lawful merge keeps it verifying', function () {
    $consent = pcgSign($this->patient, $this->fo)->fresh();
    $hash = RegistrationConsentDocument::sha256($consent);

    $moved = clone $consent;
    $moved->patient_id = $this->patient->id + 999;

    expect(RegistrationConsentDocument::sha256($moved))->toBe($hash)
        ->and(RegistrationConsentDocument::canonicalJson($consent))->not->toContain('"patient_id"');
});

it('T04 refuses an incomplete consent and writes nothing', function (array $overrides, string $key) {
    $message = pcgsMessage(fn () => pcgSign($this->patient, $this->fo, $overrides), $key);

    expect($message)->not->toBeNull()
        ->and(RmeRegistrationConsent::count())->toBe(0)
        ->and(Storage::disk(ClinicalEvidenceStorage::diskName())->allFiles())->toBe([]);
})->with([
    'no signature' => [['signature' => null], 'signature'],
    'blank signature' => [['signature' => ''], 'signature'],
    'not a png' => [['signature' => 'data:image/png;base64,'.base64_encode('not an image at all')], 'signature'],
    'no read confirmation' => [['read_confirmed' => null], 'read_confirmed'],
    'read confirmation false' => [['read_confirmed' => false], 'read_confirmed'],
    'unknown relationship' => [['consenter_relationship' => 'tetangga'], 'consenter_relationship'],
    'family without a name' => [['consenter_relationship' => 'ibu'], 'consenter_name'],
    'guardian without basis' => [['consenter_relationship' => 'wali', 'consenter_name' => 'Wali Sintetis'], 'guardian_basis'],
    'basis without guardian' => [['consenter_relationship' => 'ibu', 'consenter_name' => 'Ibu Sintetis', 'guardian_basis' => 'penetapan pengadilan'], 'guardian_basis'],
    'another template' => [['template_code' => 'PERSETUJUAN_TINDAKAN_MEDIS'], 'template_code'],
    'stale shown version' => [['template_version' => 'sintetis-0'], 'template_version'],
    'no shown version' => [['template_version' => null], 'template_version'],
]);

it('T09 refuses to sign while the wording is pending or still carries a draft marker (fail closed)', function (array $overrides) {
    pcgUseFixtureTemplate($overrides);

    expect(pcgsMessage(fn () => pcgSign($this->patient, $this->fo), 'template_code'))
        ->toBe(RmeRegistrationConsentService::MESSAGE_TEMPLATE_NOT_APPROVED)
        ->and(RmeRegistrationConsent::count())->toBe(0);
})->with([
    'pending' => [['wording_status' => 'pending']],
    'draft marker' => [['clauses' => [1 => '[DRAF — menunggu persetujuan redaksi] teks']]],
    'yes/no answer' => [['clauses' => [1 => '[SINTETIS — BUKAN TEKS KLINIS] Setuju (YA/TIDAK)']]],
    'forbidden publication key' => [['publication_clause' => 2]],
    'forbidden documentation key' => [['documentation_clause' => 1]],
    'forbidden medical action key' => [['medical_action' => 'x']],
    'empty clauses' => [['clauses' => []]],
    'minimum age below 18' => [['minimum_signer_age' => 16]],
]);

it('T09 the shipped R2 template is the proposed approved-state candidate, with complete wording and no forbidden key', function () {
    $shipped = require config_path('rme_consent.php');
    $template = $shipped['registration_templates'][$shipped['registration_template']];

    expect($shipped['registration_template'])->toBe('PERSETUJUAN_UMUM')
        ->and($template['wording_status'])->toBe('approved')
        ->and($template['version'])->toBe('DGI-PU-2026-12-17-R2')
        ->and(array_keys($template['clauses']))->toBe(range(1, 6))
        ->and($template['declaration'])->toStartWith('7. ')
        ->and($template['signature_labels']['consenter'])->not->toBeEmpty()
        ->and($template['location'])->toBe('Makassar')
        ->and(json_encode($template, JSON_UNESCAPED_UNICODE))->not->toContain('[DRAF')
        ->and(array_intersect(array_keys($template), RmeRegistrationConsentService::FORBIDDEN_TEMPLATE_KEYS))->toBe([])
        ->and($shipped['registration_relationships'])->toHaveKey('wali');

    config()->set('rme_consent.registration_template', $shipped['registration_template']);
    config()->set('rme_consent.registration_templates', $shipped['registration_templates']);

    expect(pcgService()->captureTemplate())->toMatchArray([
        'code' => 'PERSETUJUAN_UMUM',
        'wording_status' => 'approved',
        'activatable' => true,
    ]);

    $pending = $shipped['registration_templates'];
    $pending['PERSETUJUAN_UMUM']['wording_status'] = 'pending';
    config()->set('rme_consent.registration_templates', $pending);

    expect(pcgService()->captureTemplate())->toMatchArray([
        'code' => 'PERSETUJUAN_UMUM',
        'wording_status' => 'pending',
        'activatable' => false,
    ]);

    expect(pcgsMessage(fn () => pcgSign($this->patient, $this->fo, ['template_code' => 'PERSETUJUAN_UMUM', 'template_version' => $template['version']]), 'template_code'))
        ->toBe(RmeRegistrationConsentService::MESSAGE_TEMPLATE_NOT_APPROVED);
});

it('T19 accepts a guardian or a parent for a minor and refuses a minor signing self', function () {
    // 17 years old on 2026-12-07 (WITA), 18 only on 2026-12-08.
    $minor = pcgPatient($this->a, ['date_of_birth' => '2008-12-08', 'ktp_number' => null]);

    expect(pcgsMessage(fn () => pcgSign($minor, $this->fo), 'consenter_relationship'))
        ->toBe(RmeRegistrationConsentService::MESSAGE_MINOR_SELF);

    $guardian = pcgSign($minor, $this->fo, [
        'consenter_relationship' => 'wali',
        'consenter_name' => 'Wali Sintetis',
        'consenter_identity_number' => '7371999999990001',
        'guardian_basis' => 'Penetapan pengadilan sintetis',
    ]);
    $parent = pcgSign($minor, $this->fo, ['consenter_relationship' => 'ibu', 'consenter_name' => 'Ibu Sintetis']);

    expect($guardian->consenter_relationship)->toBe('wali')
        ->and($guardian->content_snapshot['signing']['guardian_basis'])->toBe('Penetapan pengadilan sintetis')
        ->and($guardian->toArray())->not->toHaveKey('consenter_identity_number')
        ->and($parent->consenter_relationship)->toBe('ibu');

    // Turning 18 on the WITA clinical day (not the UTC date) is what counts.
    $eighteenToday = pcgPatient($this->a, ['date_of_birth' => '2008-12-07', 'ktp_number' => null]);
    expect(pcgSign($eighteenToday, $this->fo)->consenter_relationship)->toBe('self');
});

it('OD-PVC-4 refuses every signature for a patient without a recorded date of birth', function () {
    $unknown = pcgPatient($this->a, ['date_of_birth' => null, 'ktp_number' => null]);

    expect(pcgsMessage(fn () => pcgSign($unknown, $this->fo, ['consenter_relationship' => 'wali', 'consenter_name' => 'W', 'guardian_basis' => 'surat kuasa sintetis']), 'date_of_birth'))
        ->toBe(RmeRegistrationConsentService::MESSAGE_BIRTH_DATE_MISSING)
        ->and(RmeRegistrationConsent::count())->toBe(0);
});

it('CG-05 signs only at the operator\'s working RME branch, never a branch the request names', function () {
    // A patient registered at branch B who is in front of the desk at A signs at A.
    $other = pcgPatient($this->b, ['ktp_number' => null]);
    expect((int) pcgSign($other, $this->fo, ['branch_id' => $this->b->id])->branch_id)->toBe((int) $this->a->id);

    // A governance account without an RME working branch (MAIN is not RME) signs nothing.
    $supervisor = userInRole('Supervisor RME');
    expect(fn () => pcgSign($this->patient, $supervisor))->toThrow(AuthorizationException::class);

    // A merged patient is not selectable, so it signs nothing (the merge guard re-asserts it under lock).
    $this->patient->forceFill(['merged_into_patient_id' => $other->id])->save();
    expect(fn () => pcgSign($this->patient, $this->fo))->toThrow(AuthorizationException::class);

    expect(RmeRegistrationConsent::count())->toBe(1);
});

it('T17 refuses capture to accounts without the capture permission (Doctor, Kasir, Perawat)', function (string $role) {
    $user = userInRole($role);
    match ($role) {
        'Kasir' => rmeMakeKasirActive($user, $this->a),
        'Perawat' => rmeMakePerawatActive($user, $this->a),
        default => null,
    };

    expect(fn () => pcgSign($this->patient, $user))->toThrow(AuthorizationException::class)
        ->and(RmeRegistrationConsent::count())->toBe(0);
})->with(['Doctor', 'Kasir', 'Perawat']);

it('rolls the signature object back when the insert fails (write-then-insert, discard on failure)', function () {
    DB::statement("ALTER TABLE trx_rme_registration_consents ADD CONSTRAINT pcgs_force_failure CHECK (consenter_relationship <> 'self')");

    expect(fn () => pcgSign($this->patient, $this->fo))->toThrow(QueryException::class);

    expect(Storage::disk(ClinicalEvidenceStorage::diskName())->allFiles())->toBe([]);
});

/*
|--------------------------------------------------------------------------
| Status, template, signature image, policy
|--------------------------------------------------------------------------
*/

it('statusFor reports NONE, VALID_UNUSED, USED, VOIDED and LAPSED, with the exact block message while enforced', function () {
    $service = pcgService();

    $none = $service->statusFor($this->patient, (int) $this->a->id, $this->fo);
    expect($none->state)->toBe(RegistrationConsentStatus::NONE)
        ->and($none->gateEnforced)->toBeFalse()
        ->and($none->blockedMessage)->toBeNull();

    pcgFlag(true);
    expect($service->statusFor($this->patient, (int) $this->a->id, $this->fo)->blockedMessage)
        ->toBe('Pendaftaran kunjungan tidak dapat dilakukan karena pasien belum menandatangani formulir persetujuan yang diwajibkan.');

    $consent = pcgSign($this->patient, $this->fo);
    $valid = $service->statusFor($this->patient, (int) $this->a->id, $this->fo);
    expect($valid->state)->toBe(RegistrationConsentStatus::VALID_UNUSED)
        ->and($valid->consentId)->toBe((int) $consent->id)
        ->and($valid->signedAtWita)->toBe('2026-12-07 00:30 WITA')
        ->and($valid->validUntilWita)->toBe('2026-12-07 23:59 WITA')
        ->and($valid->gateEnforced)->toBeTrue()
        ->and($valid->blockedMessage)->toBeNull();

    pcgRegister($this->a, $this->patient, $this->fo, $consent->id);
    expect($service->statusFor($this->patient, (int) $this->a->id, $this->fo)->state)->toBe(RegistrationConsentStatus::USED);

    $second = pcgSign($this->patient, $this->fo);
    app(RmeRegistrationConsentService::class)->void($second, userInRole('Supervisor RME'), 'Salah pemberi persetujuan (sintetis).');
    expect($service->statusFor($this->patient, (int) $this->a->id, $this->fo)->state)->toBe(RegistrationConsentStatus::VOIDED);

    $third = pcgSign($this->patient, $this->fo);
    Carbon::setTestNow(Carbon::parse('2026-12-07 16:00:01', 'UTC')); // 00:00:01 WITA the next day
    rmeMakeAdminClinicActive($this->fo, $this->a); // a working context is per clinical day
    $lapsed = $service->statusFor($this->patient, (int) $this->a->id, $this->fo);
    expect($lapsed->state)->toBe(RegistrationConsentStatus::LAPSED)
        ->and($lapsed->consentId)->toBe((int) $third->id);

    // The DTO carries no identity number.
    expect(json_encode((array) $lapsed))->not->toContain('1234');
});

it('statusFor answers only inside the viewer\'s scope', function () {
    $kasir = userInRole('Kasir');
    rmeMakeKasirActive($kasir, $this->a);

    expect(pcgService()->statusFor($this->patient, (int) $this->a->id, $kasir)->state)->toBe(RegistrationConsentStatus::NONE)
        ->and(fn () => pcgService()->statusFor($this->patient, (int) $this->b->id, $kasir))->toThrow(AuthorizationException::class)
        ->and(fn () => pcgService()->statusFor($this->patient, (int) $this->a->id, userInRole('Perawat')))->toThrow(AuthorizationException::class);
});

it('T32 serves the signature only to the capture or void permission, in scope, verified against its digest', function () {
    $consent = pcgSign($this->patient, $this->fo);
    $png = base64_decode(substr(validPodSignatureData(), strlen('data:image/png;base64,')));

    expect(pcgService()->signaturePng($consent, $this->fo))->toBe($png);

    $kasir = userInRole('Kasir');
    rmeMakeKasirActive($kasir, $this->a);
    $doctor = userInRole('Doctor');
    expect(fn () => pcgService()->signaturePng($consent, $kasir))->toThrow(AuthorizationException::class)
        ->and(fn () => pcgService()->signaturePng($consent, $doctor))->toThrow(AuthorizationException::class)
        ->and(Gate::forUser($kasir)->allows('viewSignature', $consent))->toBeFalse()
        ->and(Gate::forUser($this->fo)->allows('viewSignature', $consent))->toBeTrue();

    // Another branch's front desk: 404 from the policy, refused by the service.
    $foB = pcgFrontOffice($this->b);
    $response = (new RmeRegistrationConsentPolicy)->viewSignature($foB, $consent);
    expect($response->status())->toBe(404)
        ->and(fn () => pcgService()->signaturePng($consent, $foB))->toThrow(AuthorizationException::class);

    // A tampered object is never served.
    ClinicalEvidenceStorage::disk()->put(DB::table('trx_rme_registration_consents')->where('id', $consent->id)->value('signature_path'), $png.'x');
    expect(pcgService()->signaturePng($consent->fresh(), $this->fo))->toBeNull();

    // No public URL exists for the clinical evidence disk.
    expect(ClinicalEvidenceStorage::diskName())->not->toBe('public');
});

it('T31 never serialises the identity number, signature key or digests', function () {
    $consent = pcgSign($this->patient, $this->fo, ['consenter_relationship' => 'suami', 'consenter_name' => 'Suami Sintetis', 'consenter_identity_number' => '7371888888880002']);
    $json = $consent->fresh()->toJson();

    expect($json)->not->toContain('7371888888880002')
        ->and($json)->not->toContain('registration-consents/')
        ->and($json)->not->toContain((string) $consent->signature_sha256);

    $audit = AuditLog::query()->where('entity_type', 'trx_rme_registration_consents')->get()->toJson();
    expect($audit)->not->toContain('7371888888880002')
        ->and($audit)->not->toContain('Suami Sintetis');
});

it('captureTemplate returns the server-chosen fixture template, activatable, without identity data', function () {
    expect(pcgService()->captureTemplate())->toMatchArray([
        'code' => PCG_FIXTURE_CODE,
        'version' => 'sintetis-1',
        'wording_status' => 'approved',
        'activatable' => true,
    ])->and(pcgService()->captureTemplate()['clauses'])->toHaveCount(2);
});

/*
|--------------------------------------------------------------------------
| Void (68jn A)
|--------------------------------------------------------------------------
*/

it('voids an unused consent: supervised, reason required, maker ≠ checker, audited with ids only', function () {
    $consent = pcgSign($this->patient, $this->fo);
    $supervisor = userInRole('Supervisor RME');
    $service = app(RmeRegistrationConsentService::class);

    expect(pcgsMessage(fn () => $service->void($consent, $supervisor, 'pendek'), 'void_reason'))->not->toBeNull()
        ->and(fn () => $service->void($consent, $this->fo, 'Alasan pembatalan sintetis.'))->toThrow(AuthorizationException::class);

    // The signer itself, even holding the void permission (Super Admin), is refused.
    $superAdmin = userInRole('Super Admin');
    $own = pcgSign($this->patient, tap($this->fo)->givePermissionTo(RmeRegistrationConsentService::VOID_PERMISSION));
    expect(pcgsMessage(fn () => $service->void($own, $this->fo, 'Alasan pembatalan sintetis.'), 'consent'))
        ->toBe(RmeRegistrationConsentService::MESSAGE_VOID_SELF);

    $voided = $service->void($consent, $supervisor, 'Alasan pembatalan sintetis.');
    expect($voided->isVoided())->toBeTrue()
        ->and((int) $voided->voided_by)->toBe((int) $supervisor->id);

    expect(pcgsMessage(fn () => $service->void($consent->fresh(), $superAdmin, 'Alasan pembatalan sintetis.'), 'consent'))
        ->toBe(RmeRegistrationConsentService::MESSAGE_VOIDED_ALREADY);

    $audit = AuditLog::query()->where('action', RmeRegistrationConsentService::AUDIT_VOIDED)->sole();
    expect($audit->new_values)->toMatchArray(['clinic_visit_id' => null, 'reason_length' => 27, 'escalation_required' => false])
        ->and(json_encode($audit->new_values))->not->toContain('Alasan');
});

it('T27 voids a consumed consent of a waiting visit, which then blocks "Mulai Pemeriksaan"', function () {
    pcgFlag(true);
    $consent = pcgSign($this->patient, $this->fo);
    $visit = pcgRegister($this->a, $this->patient, $this->fo, $consent->id);
    $doctor = pcgReadyForExamination($visit);

    app(RmeRegistrationConsentService::class)->void($consent, userInRole('Supervisor RME'), 'Pasien salah tanda tangan (sintetis).');

    expect(pcgsMessage(fn () => pcgVisits()->transitionStatus($visit->fresh(), ClinicVisit::STATUS_IN_PROGRESS, $doctor), 'status'))
        ->toBe(RmeRegistrationConsentService::MESSAGE_EXAM_VOIDED)
        ->and($visit->fresh()->status)->toBe(ClinicVisit::STATUS_WAITING)
        // The link itself never changes.
        ->and((int) $visit->fresh()->registration_consent_id)->toBe((int) $consent->id);

    // Artefact-free: the existing cancel path works, then a fresh consent registers again.
    pcgVisits()->transitionStatus($visit->fresh(), ClinicVisit::STATUS_CANCELLED, $this->fo);
    $fresh = pcgSign($this->patient, $this->fo);
    expect(pcgRegister($this->a, $this->patient, $this->fo, $fresh->id)->registration_consent_id)->toBe((int) $fresh->id);
});

it('T42 refuses to cancel a waiting visit whose consent was voided when a prescription exists, and escalates', function () {
    pcgFlag(true);
    $consent = pcgSign($this->patient, $this->fo);
    $visit = pcgRegister($this->a, $this->patient, $this->fo, $consent->id);
    pcgReadyForExamination($visit);

    RmePrescription::factory()->create([
        'clinic_visit_id' => $visit->id,
        'patient_id' => $this->patient->id,
        'branch_id' => $this->a->id,
    ]);

    app(RmeRegistrationConsentService::class)->void($consent, userInRole('Supervisor RME'), 'Ketidaksesuaian pemberi persetujuan (sintetis).');

    expect(pcgsMessage(fn () => pcgVisits()->transitionStatus($visit->fresh(), ClinicVisit::STATUS_CANCELLED, $this->fo), 'status'))
        ->toBe(RmeRegistrationConsentService::MESSAGE_CANCEL_WITH_ARTEFACTS)
        ->and($visit->fresh()->status)->toBe(ClinicVisit::STATUS_WAITING);

    $voided = AuditLog::query()->where('action', RmeRegistrationConsentService::AUDIT_VOIDED)->sole();
    $discrepancy = AuditLog::query()->where('action', RmeRegistrationConsentService::AUDIT_DISCREPANCY)->sole();
    expect($voided->new_values['escalation_required'])->toBeTrue()
        ->and($voided->new_values['artefact_counts'])->toBe(['trx_rme_prescriptions.clinic_visit_id' => 1])
        ->and($discrepancy->new_values['void_refused'])->toBeFalse();
});

it('T43 an unknown table referencing the visit makes the cancellation fail closed', function () {
    pcgFlag(true);
    $consent = pcgSign($this->patient, $this->fo);
    $visit = pcgRegister($this->a, $this->patient, $this->fo, $consent->id);

    DB::statement('CREATE TABLE pcgs_unknown_visit_artefacts (id bigserial PRIMARY KEY, visit_id bigint REFERENCES trx_clinic_visits (id))');

    $summary = app(RmeRegistrationConsentService::class)->visitArtefactSummary((int) $visit->id);
    expect($summary['unknown'])->toBe(['pcgs_unknown_visit_artefacts.visit_id'])
        ->and($summary['counts'])->toBe([]);

    app(RmeRegistrationConsentService::class)->void($consent, userInRole('Supervisor RME'), 'Ketidaksesuaian pemberi persetujuan (sintetis).');

    expect(pcgsMessage(fn () => pcgVisits()->transitionStatus($visit->fresh(), ClinicVisit::STATUS_CANCELLED, $this->fo), 'status'))
        ->toBe(RmeRegistrationConsentService::MESSAGE_CANCEL_WITH_ARTEFACTS);
});

it('T43 knows every column that references trx_clinic_visits in the current schema', function () {
    $summary = app(RmeRegistrationConsentService::class)->visitArtefactSummary(0);

    expect($summary['unknown'])->toBe([]);
});

it('T44 T45 refuses the void from in_progress onward and records a discrepancy event without patient data', function (string $status) {
    pcgFlag(true);
    $consent = pcgSign($this->patient, $this->fo);
    $visit = pcgRegister($this->a, $this->patient, $this->fo, $consent->id);
    $visit->forceFill(['status' => $status])->save();

    expect(pcgsMessage(fn () => app(RmeRegistrationConsentService::class)->void($consent, userInRole('Supervisor RME'), 'Pasien menarik persetujuan (sintetis).'), 'consent'))
        // L-2 — a cancelled visit gets its own, accurate refusal.
        ->toBe($status === ClinicVisit::STATUS_CANCELLED ? RmeRegistrationConsentService::MESSAGE_VOID_CANCELLED : RmeRegistrationConsentService::MESSAGE_VOID_WINDOW)
        ->and($consent->fresh()->isVoided())->toBeFalse();

    $event = AuditLog::query()->where('action', RmeRegistrationConsentService::AUDIT_DISCREPANCY)->sole();
    $payload = json_encode($event->new_values);

    expect($event->new_values)->toMatchArray([
        'clinic_visit_id' => (int) $visit->id,
        'visit_status' => $status,
        'void_refused' => true,
    ])
        ->and($payload)->not->toContain($this->patient->name)
        ->and($payload)->not->toContain('1234')
        ->and($payload)->not->toContain('menarik');
})->with([
    ClinicVisit::STATUS_IN_PROGRESS,
    ClinicVisit::STATUS_CASHIER_PENDING,
    ClinicVisit::STATUS_COMPLETED,
    ClinicVisit::STATUS_CANCELLED,
]);

/*
|--------------------------------------------------------------------------
| Fixture containment (T40)
|--------------------------------------------------------------------------
*/

it('T40 the synthetic fixture code and prefix are unreachable from config/, app/ and resources/', function () {
    $offenders = [];

    foreach ([config_path(), app_path(), resource_path()] as $root) {
        foreach (File::allFiles($root) as $file) {
            $contents = $file->getContents();

            if (str_contains($contents, PCG_FIXTURE_CODE) || str_contains($contents, PCG_FIXTURE_PREFIX) || str_contains($contents, 'persetujuan-umum-sintetis')) {
                $offenders[] = $file->getRelativePathname();
            }
        }
    }

    expect($offenders)->toBe([])
        ->and(array_keys((require config_path('rme_consent.php'))['registration_templates']))->toBe(['PERSETUJUAN_UMUM']);

    foreach (pcgFixtureTemplate()['clauses'] as $clause) {
        expect($clause)->toStartWith(PCG_FIXTURE_PREFIX);
    }
});

it('logs nothing that identifies the patient when a signature fails verification', function () {
    Log::spy();
    pcgFlag(true);
    $consent = pcgSign($this->patient, $this->fo);
    ClinicalEvidenceStorage::disk()->delete(DB::table('trx_rme_registration_consents')->where('id', $consent->id)->value('signature_path'));

    expect(pcgsMessage(fn () => pcgRegister($this->a, $this->patient, $this->fo, $consent->id), 'registration_consent_id'))
        ->toBe(RmeRegistrationConsentService::MESSAGE_EVIDENCE);

    Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context = []) {
        return str_contains($message, 'General Consent')
            && ! str_contains(json_encode($context), $this->patient->name)
            && ($context['reason'] ?? null) === RmeRegistrationConsentService::EVIDENCE_SIGNATURE_MISSING;
    });
});

/*
|--------------------------------------------------------------------------
| PR-D integration (68jx §2 extension and review L-2)
|--------------------------------------------------------------------------
*/

it('L-2 refuses to sign when the server cannot resolve a branch (scope refusal, nothing written)', function () {
    $context = Mockery::mock(BranchContext::class);
    $context->shouldReceive('forUser')->andReturn(null);
    app()->instance(BranchContext::class, $context);

    expect(fn () => pcgSign($this->patient, $this->fo))->toThrow(AuthorizationException::class, RmeRegistrationConsentService::MESSAGE_BRANCH)
        ->and(RmeRegistrationConsent::count())->toBe(0)
        ->and(Storage::disk(ClinicalEvidenceStorage::diskName())->allFiles())->toBe([]);
});

it('records the device bound to the session by the device lock and ignores a posted capture_device_id', function () {
    $device = DoctorDevice::factory()->create();
    $forged = DoctorDevice::factory()->create();

    // No bound device: null, whatever the request says.
    expect(pcgSign($this->patient, $this->fo, ['capture_device_id' => $forged->id])->capture_device_id)->toBeNull();

    $request = Request::create('/');
    $request->setLaravelSession(app('session')->driver());
    $request->session()->put(FrontOfficeBranchDeviceLockService::SESSION_DEVICE_ID, $device->id);
    app()->instance('request', $request);

    $consent = pcgSign($this->patient, $this->fo, ['capture_device_id' => $forged->id]);
    expect((int) $consent->capture_device_id)->toBe((int) $device->id)
        ->and(app(RmeRegistrationConsentService::class)->verifyEvidence($consent->fresh()))->toBe(RmeRegistrationConsentService::EVIDENCE_OK);
});

it('accepts consenter_gender Male/Female only', function () {
    $ok = pcgSign($this->patient, $this->fo, ['consenter_relationship' => 'istri', 'consenter_name' => 'Istri Sintetis', 'consenter_gender' => 'Female']);
    expect($ok->consenter_gender)->toBe('Female')
        ->and(pcgsMessage(fn () => pcgSign($this->patient, $this->fo, ['consenter_relationship' => 'anak', 'consenter_name' => 'Anak Sintetis', 'consenter_gender' => 'P']), 'consenter_gender'))
        ->toBe(RmeRegistrationConsentService::MESSAGE_FIELD_INVALID);
});

it('policy: create and view answer for [class, patient]; view and void for a consent; out of branch is 404', function () {
    $consent = pcgSign($this->patient, $this->fo);
    $kasir = userInRole('Kasir');
    rmeMakeKasirActive($kasir, $this->a);
    $foB = pcgFrontOffice($this->b);
    $supervisor = userInRole('Supervisor RME');
    $policy = new RmeRegistrationConsentPolicy;

    expect(Gate::forUser($this->fo)->allows('create', [RmeRegistrationConsent::class, $this->patient]))->toBeTrue()
        ->and(Gate::forUser($kasir)->allows('create', [RmeRegistrationConsent::class, $this->patient]))->toBeFalse()
        ->and(Gate::forUser($kasir)->allows('view', [RmeRegistrationConsent::class, $this->patient]))->toBeTrue()
        ->and(Gate::forUser($this->fo)->allows('view', $consent))->toBeTrue()
        ->and($policy->view($foB, $consent)->status())->toBe(404)
        ->and(Gate::forUser($supervisor)->allows('void', $consent))->toBeTrue()
        ->and(Gate::forUser($this->fo)->allows('void', $consent))->toBeFalse();

    expect($policy->void($kasir->givePermissionTo(RmeRegistrationConsentService::VOID_PERMISSION), $consent))->toBeTrue();
    $kasirB = userInRole('Kasir')->givePermissionTo(RmeRegistrationConsentService::VOID_PERMISSION);
    rmeMakeKasirActive($kasirB, $this->b);
    expect($policy->void($kasirB, $consent)->status())->toBe(404);
});

it('isGateEnforced is read-only and follows the effective rule', function () {
    expect(pcgService()->isGateEnforced())->toBeFalse();
    pcgFlag(true);
    expect(pcgService()->isGateEnforced())->toBeTrue();
    pcgFlag(false);
    pcgSwitch('SUSPENDED');
    expect(pcgService()->isGateEnforced())->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| Review round 1 (L-1, L-3, L-6)
|--------------------------------------------------------------------------
*/

it('L-1 voids a consent whose consuming visit was soft-deleted with a definite answer, never a retry loop', function () {
    pcgFlag(true);
    $supervisor = userInRole('Supervisor RME');

    $registered = pcgSign($this->patient, $this->fo);
    pcgRegister($this->a, $this->patient, $this->fo, $registered->id)->delete();

    expect(app(RmeRegistrationConsentService::class)->void($registered, $supervisor, 'Kunjungan terhapus, persetujuan dibatalkan.')->isVoided())->toBeTrue();

    $cancelled = pcgSign($this->patient, $this->fo);
    $visit = pcgRegister($this->a, $this->patient, $this->fo, $cancelled->id);
    pcgVisits()->transitionStatus($visit, ClinicVisit::STATUS_CANCELLED, $this->fo);
    $visit->fresh()->delete();

    expect(pcgsMessage(fn () => app(RmeRegistrationConsentService::class)->void($cancelled, $supervisor, 'Kunjungan terhapus, persetujuan dibatalkan.'), 'consent'))
        ->toBe(RmeRegistrationConsentService::MESSAGE_VOID_CANCELLED);
});

it('L-3 counts a manual, shared or reassigned doctor assignment of the visit as an artefact, the automatic one not', function () {
    pcgFlag(true);
    $consent = pcgSign($this->patient, $this->fo);
    $visit = pcgRegister($this->a, $this->patient, $this->fo, $consent->id);
    $doctor = Doctor::factory()->create();
    $row = fn (string $type) => [
        'patient_id' => $this->patient->id, 'doctor_id' => $doctor->id, 'branch_id' => $this->a->id,
        'source_visit_id' => $visit->id, 'assigned_by' => $this->fo->id, 'assigned_at' => now(),
        'assignment_type' => $type, 'created_at' => now(), 'updated_at' => now(),
    ];
    $service = app(RmeRegistrationConsentService::class);
    $key = 'trx_rme_patient_doctor_assignments.source_visit_id';

    DB::table('trx_rme_patient_doctor_assignments')->insert($row(PatientDoctorAssignment::TYPE_AUTO_VISIT));
    expect($service->visitArtefactSummary((int) $visit->id)['counts'])->not->toHaveKey($key);

    DB::table('trx_rme_patient_doctor_assignments')->insert(array_merge($row(PatientDoctorAssignment::TYPE_MANUAL), ['unassigned_at' => now()]));
    expect($service->visitArtefactSummary((int) $visit->id)['counts'][$key] ?? null)->toBe(1);

    // And the cancel of its voided-consent visit is refused for it.
    $service->void($consent, userInRole('Supervisor RME'), 'Ketidaksesuaian pemberi persetujuan (sintetis).');
    expect(pcgsMessage(fn () => pcgVisits()->transitionStatus($visit->fresh(), ClinicVisit::STATUS_CANCELLED, $this->fo), 'status'))
        ->toBe(RmeRegistrationConsentService::MESSAGE_CANCEL_WITH_ARTEFACTS);
});

it('L-6 record abilities and the service enforce the patient scope as well as the branch', function () {
    $consent = pcgSign($this->patient, $this->fo);
    $supervisor = userInRole('Supervisor RME');
    $policy = new RmeRegistrationConsentPolicy;

    expect(Gate::forUser($this->fo)->allows('view', $consent))->toBeTrue();

    // The patient leaves every selectable scope (merged into another record).
    $this->patient->forceFill(['merged_into_patient_id' => pcgPatient($this->a, ['ktp_number' => null])->id])->save();
    $consent = $consent->fresh();

    expect($policy->view($this->fo, $consent)->status())->toBe(404)
        ->and($policy->viewSignature($this->fo, $consent)->status())->toBe(404)
        ->and($policy->void($supervisor, $consent)->status())->toBe(404)
        ->and(fn () => pcgService()->signaturePng($consent, $this->fo))->toThrow(AuthorizationException::class)
        ->and(fn () => pcgService()->void($consent, $supervisor, 'Alasan pembatalan sintetis.'))->toThrow(AuthorizationException::class)
        ->and($consent->fresh()->isVoided())->toBeFalse();
});
