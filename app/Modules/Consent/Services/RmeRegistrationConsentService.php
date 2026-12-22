<?php

namespace App\Modules\Consent\Services;

use App\Models\User;
use App\Modules\Branch\Services\BranchContext;
use App\Modules\Branch\Services\BranchService;
use App\Modules\ClinicVisit\Interfaces\ClinicVisitRepositoryInterface;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Consent\Exceptions\RegistrationConsentDatabaseRefusal;
use App\Modules\Consent\Interfaces\RegistrationConsentServiceInterface;
use App\Modules\Consent\Interfaces\RmeRegistrationConsentRepositoryInterface;
use App\Modules\Consent\Models\RmeRegistrationConsent;
use App\Modules\Consent\Support\RegistrationConsentDocument;
use App\Modules\Consent\Support\RegistrationConsentStatus;
use App\Modules\FrontOfficeDevice\Services\FrontOfficeBranchDeviceLockService;
use App\Modules\LabOrder\Services\AuditLogService;
use App\Modules\Patient\Models\Patient;
use App\Modules\Patient\Services\PatientDataCompletenessService;
use App\Modules\Patient\Services\PatientSelectorSearchService;
use App\Modules\PatientMerge\Services\PatientMergeGuard;
use App\Modules\Prescription\Services\PrescriptionCanvasDecoder;
use App\Modules\RmeOnlineContext\Services\RmeWorkingBranchScope;
use App\Support\AccessControl\ActiveAccountResolver;
use App\Support\Clinical\ClinicalClock;
use App\Support\Storage\ClinicalEvidenceStorage;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * RME-PREVISIT-CONSENT-GATE-1 PR-C — the single place a PERSETUJUAN UMUM
 * (pre-visit General Consent) is signed, voided, verified and consumed
 * (68jl §4, 68jm §1.3 and §3, 68jn A, 68jo AM-1 and S1).
 *
 * A consent is evidence that a person signed a specific text: it is written
 * only from an actual signature, the template and its version are the server's
 * choice, the branch comes from the server authority (CG-05), the time from the
 * clinical clock (CG-12), and nothing is ever edited afterwards (database guard).
 *
 * Authorization is three layers (CG-06): route middleware and the policy (PR-D)
 * ask first; every public method here asks the permission and the branch and
 * patient scope again, so a command or a job is held to the same boundary. The
 * GATE ITSELF (lockForRegistration(), assertValidForExamination()) consults no
 * role at all, so Super Admin is bound by it.
 */
class RmeRegistrationConsentService implements RegistrationConsentServiceInterface
{
    public const PERMISSION_MANAGE = 'manage_registration_consents';

    public const PERMISSION_VIEW = 'view_registration_consents';

    /** Void reuses the supervised PTM void permission (68jm OD-PVC-12). */
    public const VOID_PERMISSION = RmeVisitConsentService::VOID_PERMISSION;

    public const VOID_REASON_MIN = 10;

    public const VOID_REASON_MAX = 1000;

    public const WORDING_APPROVED = 'approved';

    public const RELATIONSHIP_SELF = 'self';

    public const RELATIONSHIP_GUARDIAN = 'wali';

    public const AUDIT_TABLE = 'trx_rme_registration_consents';

    public const AUDIT_SIGNED = 'RME_REGISTRATION_CONSENT_SIGNED';

    public const AUDIT_VOIDED = 'RME_REGISTRATION_CONSENT_VOIDED';

    /** 68jn A — a consent issue that cannot be corrected by a void alone; reviewed by clinical governance. */
    public const AUDIT_DISCREPANCY = 'RME_REGISTRATION_CONSENT_DISCREPANCY';

    /**
     * 68jm §4.1 — keys a General Consent template must never carry: it asks no
     * clinical-documentation or publication question and names no medical action.
     */
    public const FORBIDDEN_TEMPLATE_KEYS = [
        'documentation_clause',
        'publication_clause',
        'medical_action',
        'documentation_labels',
        'publication_labels',
    ];

    /**
     * 68jn A — every column that references trx_clinic_visits through a foreign
     * key, as known to this check. TRUE: a row there is a clinical, financial,
     * legacy or integration artefact of the visit (prescriptions, medical
     * records and handwriting, odontograms, performed treatments and
     * declarations, PTM consents, clinical photos, legacy bindings, lab
     * candidates, invoices, payments, refunds, SATUSEHAT, a later control visit).
     * An ARRAY [column, value]: rows count as artefacts EXCEPT those whose column
     * equals value. Only the doctor's AUTOMATIC assignment (`auto_visit`) is
     * excluded: ClinicVisitService::transitionStatus() ends it itself on a cancel
     * (PatientDoctorAssignmentService::revokeStaleAutoVisit()); a manual, shared
     * or reassigned assignment is a decision someone made about the patient and
     * counts. A referencing column NOT in this list makes the check fail closed.
     *
     * @var array<string, bool|array{0: string, 1: string}>
     */
    public const VISIT_REFERENCES = [
        'stg_odontogram_legacy_imports.verification_visit_id' => true,
        'stg_rme_legacy_imports.verification_visit_id' => true,
        'trx_clinic_visits.follow_up_of_visit_id' => true,
        'trx_diagnosis_requirement_overrides.clinic_visit_id' => true,
        'trx_lab_case_candidates.clinic_visit_id' => true,
        'trx_medical_record_diagnoses.clinic_visit_id' => true,
        'trx_medical_record_handwriting_pages.authored_clinic_visit_id' => true,
        'trx_medical_record_handwriting_pages.clinic_visit_id' => true,
        'trx_medical_record_handwritings.authored_clinic_visit_id' => true,
        'trx_medical_record_handwritings.clinic_visit_id' => true,
        'trx_medical_records.canonical_visit_id' => true,
        'trx_medical_records.clinic_visit_id' => true,
        'trx_medical_records.source_visit_id' => true,
        'trx_odontograms.clinic_visit_id' => true,
        'trx_rme_amendments.clinic_visit_id' => true,
        'trx_rme_clinical_photos.clinic_visit_id' => true,
        'trx_rme_invoice_corrections.clinic_visit_id' => true,
        'trx_rme_invoices.clinic_visit_id' => true,
        'trx_rme_overpayment_obligations.clinic_visit_id' => true,
        'trx_rme_patient_doctor_assignments.source_visit_id' => ['assignment_type', 'auto_visit'],
        'trx_rme_payments.clinic_visit_id' => true,
        'trx_rme_performed_treatments.clinic_visit_id' => true,
        'trx_rme_prescription_whatsapp_deliveries.clinic_visit_id' => true,
        'trx_rme_prescriptions.clinic_visit_id' => true,
        'trx_rme_refund_requests.clinic_visit_id' => true,
        'trx_rme_treatment_declarations.clinic_visit_id' => true,
        'trx_rme_visit_consents.clinic_visit_id' => true,
        'trx_satusehat_candidates.clinic_visit_id' => true,
        'trx_satusehat_data_quality_issues.clinic_visit_id' => true,
    ];

    /** Evidence verification outcomes (codes only, never logged with a patient detail). */
    public const EVIDENCE_OK = 'ok';

    public const EVIDENCE_SIGNATURE_MISSING = 'signature_missing';

    public const EVIDENCE_SIGNATURE_MISMATCH = 'signature_mismatch';

    public const EVIDENCE_DOCUMENT_MISMATCH = 'document_mismatch';

    public const MESSAGE_PERMISSION = 'Akun ini tidak berwenang mencatat Persetujuan Umum.';

    public const MESSAGE_VIEW_PERMISSION = 'Akun ini tidak berwenang melihat Persetujuan Umum.';

    public const MESSAGE_OUT_OF_SCOPE = 'Anda tidak memiliki akses ke Persetujuan Umum ini.';

    public const MESSAGE_BRANCH = 'Persetujuan Umum hanya dapat dicatat di cabang RME tempat Anda bertugas.';

    public const MESSAGE_TEMPLATE_UNKNOWN = 'Form Persetujuan Umum tidak dikenal.';

    public const MESSAGE_TEMPLATE_NOT_APPROVED = 'Teks Persetujuan Umum belum disetujui, sehingga Persetujuan Umum belum dapat ditandatangani.';

    public const MESSAGE_TEMPLATE_VERSION_CHANGED = 'Versi Persetujuan Umum yang ditampilkan sudah tidak berlaku. Muat ulang halaman, minta pasien membaca teks terbaru, lalu tanda tangani kembali.';

    public const MESSAGE_READ_CONFIRMATION = 'Pemberi persetujuan wajib menyatakan telah membaca seluruh isi Persetujuan Umum.';

    public const MESSAGE_RELATIONSHIP = 'Hubungan pemberi persetujuan dengan pasien tidak valid.';

    public const MESSAGE_BIRTH_DATE_MISSING = 'Tanggal lahir pasien wajib dicatat di data pasien sebelum Persetujuan Umum ditandatangani.';

    public const MESSAGE_BIRTH_DATE_FUTURE = 'Tanggal lahir pasien tidak valid. Perbaiki data pasien sebelum Persetujuan Umum ditandatangani.';

    public const MESSAGE_MINOR_SELF = 'Pasien di bawah 18 tahun tidak dapat menandatangani Persetujuan Umum sendiri. Persetujuan harus diberikan oleh orang tua atau wali.';

    public const MESSAGE_CONSENTER_NAME = 'Nama pemberi persetujuan wajib diisi.';

    public const MESSAGE_GUARDIAN_BASIS = 'Dasar kewenangan wali wajib diisi.';

    public const MESSAGE_GUARDIAN_BASIS_NOT_GUARDIAN = 'Dasar kewenangan hanya diisi bila pemberi persetujuan adalah wali.';

    public const MESSAGE_SIGNATURE = 'Tanda tangan pemberi persetujuan wajib diisi.';

    public const MESSAGE_FIELD_INVALID = 'Isian ini tidak valid.';

    public const MESSAGE_VOIDED_ALREADY = 'Persetujuan Umum ini sudah dibatalkan.';

    public const MESSAGE_VOID_SELF = 'Persetujuan Umum tidak dapat dibatalkan oleh akun yang mencatatnya. Pembatalan harus dilakukan oleh pengawas lain.';

    public const MESSAGE_VOID_PERMISSION = 'Akun ini tidak berwenang membatalkan Persetujuan Umum.';

    public const MESSAGE_VOID_WINDOW = 'Persetujuan Umum tidak dapat dibatalkan karena pemeriksaan kunjungan ini sudah dimulai atau selesai. Ketidaksesuaian ini telah dicatat untuk ditinjau oleh pengawas dan tata kelola klinis.';

    public const MESSAGE_VOID_CANCELLED = 'Persetujuan Umum ini sudah terpakai oleh kunjungan yang dibatalkan, sehingga tidak dapat dibatalkan lagi; persetujuan itu tetap disimpan sebagai bukti. Ketidaksesuaian ini telah dicatat untuk ditinjau oleh pengawas dan tata kelola klinis.';

    public const MESSAGE_VOID_RETRY = 'Status Persetujuan Umum ini baru saja berubah. Muat ulang halaman, lalu ulangi pembatalan.';

    public const MESSAGE_OTHER_BRANCH = 'Persetujuan Umum ini ditandatangani di cabang lain. Pasien harus menandatangani Persetujuan Umum di cabang tempat kunjungan didaftarkan.';

    public const MESSAGE_CONSENT_VOIDED = 'Persetujuan Umum ini sudah dibatalkan. Pasien harus menandatangani Persetujuan Umum baru.';

    public const MESSAGE_CONSENT_LAPSED = 'Persetujuan Umum hanya berlaku pada hari ditandatangani. Pasien harus menandatangani Persetujuan Umum baru hari ini.';

    public const MESSAGE_TEMPLATE_NOT_ACCEPTED = 'Persetujuan Umum ini ditandatangani pada versi teks yang tidak berlaku. Pasien harus menandatangani Persetujuan Umum baru.';

    public const MESSAGE_EVIDENCE = 'Tanda tangan atau dokumen Persetujuan Umum ini tidak dapat diverifikasi. Hubungi pengawas; pendaftaran tidak dapat menggunakan persetujuan ini.';

    public const MESSAGE_EXAM_NO_CONSENT = 'Pemeriksaan belum dapat dimulai karena kunjungan ini tidak memiliki Persetujuan Umum yang sah.';

    public const MESSAGE_EXAM_VOIDED = 'Pemeriksaan tidak dapat dimulai karena Persetujuan Umum kunjungan ini sudah dibatalkan. Batalkan kunjungan, minta pasien menandatangani Persetujuan Umum baru, lalu daftarkan ulang.';

    public const MESSAGE_EXAM_EVIDENCE = 'Pemeriksaan tidak dapat dimulai karena tanda tangan atau dokumen Persetujuan Umum kunjungan ini tidak dapat diverifikasi. Hubungi pengawas.';

    public const MESSAGE_CANCEL_WITH_ARTEFACTS = 'Kunjungan ini tidak dapat dibatalkan karena sudah memiliki catatan klinis atau keuangan (atau pemeriksaan tidak dapat memastikannya). Kunjungan tetap disimpan sebagai bukti; eskalasikan ke Supervisor RME dan penanggung jawab klinis.';

    public function __construct(
        private readonly RmeRegistrationConsentRepositoryInterface $consents,
        private readonly RmeRegistrationConsentNumberGeneratorService $numbers,
        private readonly RegistrationConsentGate $gate,
        private readonly PrescriptionCanvasDecoder $canvas,
        private readonly ClinicalClock $clock,
        private readonly AuditLogService $auditLog,
        private readonly ActiveAccountResolver $accounts,
        private readonly BranchContext $branchContext,
        private readonly BranchService $branches,
        private readonly RmeWorkingBranchScope $workingBranchScope,
        private readonly PatientSelectorSearchService $patientSelector,
        private readonly PatientMergeGuard $mergeGuard,
        private readonly PatientDataCompletenessService $identity,
        private readonly ClinicVisitRepositoryInterface $visits,
    ) {}

    /*
    |--------------------------------------------------------------------------
    | Template (68jm §4.1, OD-PVC-2)
    |--------------------------------------------------------------------------
    */

    public function captureTemplate(): array
    {
        [$code, $template] = $this->currentTemplate();
        $clauses = is_array($template['clauses'] ?? null) ? $template['clauses'] : [];

        return [
            'code' => $code,
            'version' => is_scalar($template['version'] ?? null) ? (string) $template['version'] : '',
            'title' => is_string($template['title'] ?? null) ? $template['title'] : '',
            'clauses' => array_values(array_filter($clauses, 'is_string')),
            'declaration' => is_string($template['declaration'] ?? null) ? $template['declaration'] : '',
            'signature_labels' => is_array($template['signature_labels'] ?? null) ? $template['signature_labels'] : [],
            'location' => is_string($template['location'] ?? null) ? $template['location'] : null,
            'wording_status' => is_string($template['wording_status'] ?? null) ? $template['wording_status'] : '',
            'minimum_signer_age' => $this->minimumSignerAge($template),
            'relationships' => $this->relationships(),
            'activatable' => $template !== [] && $this->templateRefusal($code, $template) === null,
        ];
    }

    /** True when the configured template may be signed on (wording approved, no draft marker, sound definition). */
    public function templateActivatable(): bool
    {
        [$code, $template] = $this->currentTemplate();

        return $template !== [] && $this->templateRefusal($code, $template) === null;
    }

    /**
     * Why a template may not be signed on (fail closed), or null.
     *
     * @param  array<string, mixed>  $template
     */
    public function templateRefusal(string $code, array $template): ?string
    {
        if (($template['code'] ?? null) !== $code || $code === '') {
            return 'definition_invalid';
        }

        foreach (self::FORBIDDEN_TEMPLATE_KEYS as $key) {
            if (array_key_exists($key, $template)) {
                return 'forbidden_key';
            }
        }

        if (($template['wording_status'] ?? null) !== self::WORDING_APPROVED) {
            return 'wording_not_approved';
        }

        $clauses = $template['clauses'] ?? null;
        $labels = $template['signature_labels'] ?? null;
        $version = $template['version'] ?? null;

        if (! is_string($version) || trim($version) === ''
            || ! is_string($template['title'] ?? null) || trim($template['title']) === ''
            || ! is_string($template['declaration'] ?? null) || trim($template['declaration']) === ''
            || ! is_array($clauses) || $clauses === []
            || ! is_array($labels)
            || ! is_int($template['minimum_signer_age'] ?? null) || $template['minimum_signer_age'] < 18) {
            return 'definition_invalid';
        }

        $texts = array_merge(
            [$template['title'], $template['declaration'], $template['location'] ?? null],
            array_values($clauses),
            array_values($labels),
        );

        $markers = array_values(array_filter([(string) config('rme_consent.draft_marker', ''), '[DRAF']));

        foreach ($texts as $text) {
            if ($text !== null && ! is_string($text)) {
                return 'definition_invalid';
            }

            foreach ($markers as $marker) {
                if (is_string($text) && str_contains($text, $marker)) {
                    return 'draft_marker';
                }
            }

            // A General Consent asks no YA/TIDAK question (68jm §4.1).
            if (is_string($text) && stripos($text, 'YA/TIDAK') !== false) {
                return 'forbidden_key';
            }
        }

        foreach ($clauses as $clause) {
            if (! is_string($clause) || trim($clause) === '') {
                return 'definition_invalid';
            }
        }

        return null;
    }

    /**
     * Is a consent signed on this template code and version acceptable for a
     * registration today? Only the configured template, still activatable, at
     * exactly its current version.
     */
    public function templateAccepted(?string $code, ?string $version): bool
    {
        [$current, $template] = $this->currentTemplate();

        return $template !== []
            && $code === $current
            && $version === (is_scalar($template['version'] ?? null) ? (string) $template['version'] : null)
            && $this->templateRefusal($current, $template) === null;
    }

    /*
    |--------------------------------------------------------------------------
    | Status
    |--------------------------------------------------------------------------
    */

    /** Read-only: does a registration need a General Consent now (enforced or suspended)? No scope, no data. */
    public function isGateEnforced(): bool
    {
        return $this->gate->isEnforced() || $this->gate->isSuspended();
    }

    /** Read-only: is the Owner switch SUSPENDED (every registration refused, AM-1)? No scope, no data. */
    public function isGateSuspended(): bool
    {
        return $this->gate->isSuspended();
    }

    /** Read-only: does a registration at this branch need a General Consent now? */
    public function isGateEnforcedAt(int $branchId): bool
    {
        return $this->gate->isEnforcedAt($branchId) || $this->gate->isSuspendedAt($branchId);
    }

    /** Read-only: is registration stopped at this branch (global or branch SUSPENDED)? */
    public function isGateSuspendedAt(int $branchId): bool
    {
        return $this->gate->isSuspendedAt($branchId);
    }

    public function statusFor(Patient $patient, int $branchId, User $actor): RegistrationConsentStatus
    {
        $account = $this->usableAccount($actor);

        if (! $account->can(self::PERMISSION_VIEW) && ! $account->can(self::PERMISSION_MANAGE)) {
            throw new AuthorizationException(self::MESSAGE_VIEW_PERMISSION);
        }

        if (! $this->branchWorkable($account, $branchId)
            || $this->patientSelector->findSelectable($account, (int) $patient->getKey()) === null) {
            throw new AuthorizationException(self::MESSAGE_OUT_OF_SCOPE);
        }

        [$fromUtc, $toUtc] = $this->clinicalDayBoundsUtc();
        $nowUtc = $this->clock->now()->utc();

        $consent = $this->consents->latestUsableFor((int) $patient->getKey(), $branchId, $fromUtc, $toUtc, $nowUtc);
        $state = RegistrationConsentStatus::VALID_UNUSED;

        if ($consent === null) {
            $consent = $this->consents->latestFor((int) $patient->getKey(), $branchId);
            $state = match (true) {
                $consent === null => RegistrationConsentStatus::NONE,
                $consent->isVoided() => RegistrationConsentStatus::VOIDED,
                $this->consents->consumingVisitId((int) $consent->getKey()) !== null => RegistrationConsentStatus::USED,
                default => RegistrationConsentStatus::LAPSED,
            };
        }

        $suspended = $this->gate->isSuspendedAt($branchId);
        $enforced = $this->gate->isEnforcedAt($branchId);

        $blocked = match (true) {
            $suspended => RegistrationConsentStatus::SUSPENDED_MESSAGE,
            $enforced && $state !== RegistrationConsentStatus::VALID_UNUSED => RegistrationConsentStatus::BLOCKED_MESSAGE,
            default => null,
        };

        return new RegistrationConsentStatus(
            state: $state,
            consentId: $consent === null ? null : (int) $consent->getKey(),
            consentNumber: $consent?->consent_number,
            signedAtWita: $this->witaString($consent?->signed_at),
            validUntilWita: $this->witaString($consent?->valid_until),
            templateVersion: $consent?->template_version,
            consenterRelationship: $consent?->consenter_relationship,
            gateEnforced: $enforced || $suspended,
            blockedMessage: $blocked,
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Sign
    |--------------------------------------------------------------------------
    */

    public function sign(Patient $patient, User $operator, #[\SensitiveParameter] array $data): RmeRegistrationConsent
    {
        $account = $this->usableAccount($operator);

        if (! $account->can(self::PERMISSION_MANAGE)) {
            throw new AuthorizationException(self::MESSAGE_PERMISSION);
        }

        // CG-05 — the branch is the operator's server-side working branch, never
        // a request value; MAIN is not an RME branch and never qualifies.
        $branchId = $this->branchContext->forUser($account);

        if ($branchId === null || ! $this->branchWorkable($account, $branchId)) {
            throw new AuthorizationException(self::MESSAGE_BRANCH);
        }

        if ($this->patientSelector->findSelectable($account, (int) $patient->getKey()) === null) {
            throw new AuthorizationException(self::MESSAGE_OUT_OF_SCOPE);
        }

        // The form is the server's choice; the page must have shown exactly the
        // version in force, and that version must be approved wording.
        [$code, $template] = $this->currentTemplate();

        if ($template === [] || ! is_string($data['template_code'] ?? null) || $data['template_code'] !== $code) {
            throw ValidationException::withMessages(['template_code' => self::MESSAGE_TEMPLATE_UNKNOWN]);
        }

        if ($this->templateRefusal($code, $template) !== null) {
            throw ValidationException::withMessages(['template_code' => self::MESSAGE_TEMPLATE_NOT_APPROVED]);
        }

        $shown = $data['template_version'] ?? null;

        if (! is_scalar($shown) || (string) $shown !== (string) $template['version']) {
            throw ValidationException::withMessages(['template_version' => self::MESSAGE_TEMPLATE_VERSION_CHANGED]);
        }

        // An explicit read confirmation: missing, blank or false is not "read".
        $read = $data['read_confirmed'] ?? null;

        if ((is_bool($read) ? $read : filter_var($read, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)) !== true) {
            throw ValidationException::withMessages(['read_confirmed' => self::MESSAGE_READ_CONFIRMATION]);
        }

        $relationship = $data['consenter_relationship'] ?? null;

        if (! is_string($relationship) || ! array_key_exists($relationship, $this->relationships())) {
            throw ValidationException::withMessages(['consenter_relationship' => self::MESSAGE_RELATIONSHIP]);
        }

        $consenter = $this->consenterFields($relationship, $data);
        // The enrolled front-office device comes from the server-bound session of
        // the device lock, never from the request (a posted capture_device_id is ignored).
        $captureDevice = $this->boundCaptureDevice();

        // The signature is the evidence. Bounded and decoded before anything is
        // written (rule 228 §10.3 bound, a blank canvas refused).
        $signature = $this->canvas->decode(
            is_string($data['signature'] ?? null) ? $data['signature'] : null,
            'signature',
            maxLength: PrescriptionCanvasDecoder::MAX_SIGNATURE_PAYLOAD_LENGTH,
        );

        if ($signature === null) {
            throw ValidationException::withMessages(['signature' => self::MESSAGE_SIGNATURE]);
        }

        // Rule 224 pattern — the object is written inside the transaction, before
        // the row; a failure before the body completes removes it, a failure after
        // it (COMMIT outcome unknown) keeps it (a private orphan is the safe side).
        $written = [];
        $bodyDone = false;

        try {
            $consent = DB::transaction(function () use ($patient, $account, $branchId, $code, $template, $relationship, $consenter, $captureDevice, $signature, &$written, &$bodyDone): RmeRegistrationConsent {
                $consent = $this->signWithinTransaction($patient, $account, $branchId, $code, $template, $relationship, $consenter, $captureDevice, $signature, $written);
                $bodyDone = true;

                return $consent;
            });
        } catch (Throwable $e) {
            if (! $bodyDone) {
                $this->discardUncommitted($written);
            }

            throw $e;
        }

        return $consent;
    }

    /**
     * @param  array<string, mixed>  $template
     * @param  array<string, mixed>  $consenter
     * @param  list<string>  $written
     */
    private function signWithinTransaction(
        Patient $patient,
        User $account,
        int $branchId,
        string $code,
        array $template,
        string $relationship,
        array $consenter,
        ?int $captureDevice,
        string $signature,
        array &$written,
    ): RmeRegistrationConsent {
        // A merge racing the signing queues behind this share lock, then the
        // consent is refused on a merged (emptied) patient.
        $this->mergeGuard->assertNotMergedLocked((int) $patient->getKey());
        $patient->refresh();

        // OD-PVC-4 — decided on the persisted date of birth, on the signing
        // (clinical) day. No date of birth: nothing is signed (fail closed).
        $age = $this->ageOnClinicalDay($patient);

        if ($relationship === self::RELATIONSHIP_SELF && $age < $this->minimumSignerAge($template)) {
            throw ValidationException::withMessages(['consenter_relationship' => self::MESSAGE_MINOR_SELF]);
        }

        $number = $this->numbers->generate();
        $signedAt = $this->clock->now()->utc()->startOfSecond();
        // P1 (OD-PVC-1) — an unused consent lapses at the end of its WITA clinical day.
        $validUntil = $this->clock->today()->endOfDay()->utc()->startOfSecond();

        $directory = trim((string) config('rme_consent.registration_signature_directory', 'registration-consents'), '/');
        $path = $directory.'/'.$number.'/signature-'.Str::lower(Str::random(16)).'.png';

        ClinicalEvidenceStorage::disk()->put($path, $signature);
        $written[] = $path;

        $isSelf = $relationship === self::RELATIONSHIP_SELF;
        $snapshot = $this->snapshot($code, $template) + [
            'signing' => [
                'read_confirmed' => true,
                'patient_age_on_signing_day' => $age,
                'guardian_basis' => $consenter['guardian_basis'],
            ],
        ];

        $attributes = [
            'consent_number' => $number,
            'branch_id' => $branchId,
            'patient_id' => (int) $patient->getKey(),
            'template_code' => $code,
            'template_version' => (string) $template['version'],
            'content_snapshot' => $snapshot,
            'consenter_relationship' => $relationship,
            // Self: the system copies the patient's own details (68jm §3.1 step 1);
            // the identity number is not duplicated — the masked patient snapshot
            // carries it (data minimisation, CG-11).
            'consenter_name' => $isSelf ? (string) $patient->name : $consenter['name'],
            'consenter_age' => $isSelf ? (string) $age : $consenter['age'],
            'consenter_gender' => $isSelf ? $patient->gender : $consenter['gender'],
            'consenter_address' => $isSelf ? $patient->address : $consenter['address'],
            'consenter_identity_number' => $isSelf ? null : $consenter['identity_number'],
            'patient_name_snapshot' => (string) $patient->name,
            'patient_birth_date_snapshot' => $patient->date_of_birth?->format('Y-m-d'),
            'patient_age_snapshot' => (string) $age,
            'patient_gender_snapshot' => $patient->gender,
            'patient_identity_number_masked_snapshot' => $this->identity->maskKtp($patient->ktp_number),
            'medical_record_number_snapshot' => $patient->medical_record_number,
            'signature_path' => $path,
            'signature_sha256' => hash('sha256', $signature),
            'signed_at' => $signedAt,
            'signed_by' => (int) $account->getKey(),
            'capture_device_id' => $captureDevice,
            'valid_until' => $validUntil,
        ];

        // The document digest is computed from the same cast attributes it will
        // be verified against (RegistrationConsentDocument).
        $attributes['document_sha256'] = RegistrationConsentDocument::sha256(new RmeRegistrationConsent($attributes));

        $consent = $this->consents->create($attributes);

        // Ids and codes only (rule 248 layer 1; no name, identity number or text).
        $this->auditLog->log(self::AUDIT_TABLE, (int) $consent->getKey(), self::AUDIT_SIGNED, null, [
            'branch_id' => $branchId,
            'patient_id' => (int) $patient->getKey(),
            'template_code' => $code,
            'template_version' => (string) $template['version'],
            'consenter_relationship' => $relationship,
            'capture_device_id' => $captureDevice,
        ], $account);

        return $consent;
    }

    /*
    |--------------------------------------------------------------------------
    | Void (68jm OD-PVC-11 as amended by 68jn A)
    |--------------------------------------------------------------------------
    */

    public function void(RmeRegistrationConsent $consent, User $operator, string $reason): RmeRegistrationConsent
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < self::VOID_REASON_MIN || mb_strlen($reason) > self::VOID_REASON_MAX) {
            throw ValidationException::withMessages([
                'void_reason' => 'Alasan pembatalan wajib diisi, '.self::VOID_REASON_MIN.'–'.self::VOID_REASON_MAX.' karakter.',
            ]);
        }

        $account = $this->usableAccount($operator);

        if (! $account->can(self::VOID_PERMISSION)) {
            throw new AuthorizationException(self::MESSAGE_VOID_PERMISSION);
        }

        if (! $this->recordWithinScope($account, $consent)) {
            throw new AuthorizationException(self::MESSAGE_OUT_OF_SCOPE);
        }

        $consentId = (int) $consent->getKey();
        // Lock order (deadlock-free with "Mulai Pemeriksaan" and the cancel): the
        // consuming VISIT row first, then the consent row.
        $visitId = $this->consents->consumingVisitId($consentId);

        $outcome = DB::transaction(function () use ($consentId, $visitId, $account, $reason): array {
            // The consuming visit, soft-deleted ones included (consumingVisitId()
            // reads them too), so a deleted visit gets a definite answer, not a retry loop.
            $visit = $visitId === null ? null : $this->consents->lockConsumingVisit($visitId);
            $locked = $this->consents->lockForUpdate($consentId);

            if ($locked === null || $this->consents->consumingVisitId($consentId) !== $visitId || ($visitId !== null && $visit === null)) {
                throw ValidationException::withMessages(['consent' => self::MESSAGE_VOID_RETRY]);
            }

            if ($locked->isVoided()) {
                throw ValidationException::withMessages(['consent' => self::MESSAGE_VOIDED_ALREADY]);
            }

            // Maker ≠ checker (CG-07), identity-based inside the transaction, so it
            // binds Super Admin: the account that recorded the consent never voids it.
            if ((int) $locked->signed_by === (int) $account->getKey()) {
                throw ValidationException::withMessages(['consent' => self::MESSAGE_VOID_SELF]);
            }

            $summary = $visit === null ? ['counts' => [], 'unknown' => []] : $this->visitArtefactSummary((int) $visit->getKey());
            $event = [
                'clinic_visit_id' => $visit === null ? null : (int) $visit->getKey(),
                'visit_status' => $visit?->status,
                'artefact_counts' => $summary['counts'],
                'unknown_reference_count' => count($summary['unknown']),
                'reason_length' => mb_strlen($reason),
            ];

            // From in_progress onward the void is refused; the discrepancy is
            // recorded for clinical governance (68jn A). Care is never interrupted
            // by the system.
            if ($visit !== null && ! in_array($visit->status, [ClinicVisit::STATUS_REGISTERED, ClinicVisit::STATUS_WAITING], true)) {
                $this->auditLog->log(self::AUDIT_TABLE, (int) $locked->getKey(), self::AUDIT_DISCREPANCY, null, $event + [
                    'void_refused' => true,
                ], $account);

                return ['refused' => true, 'consent' => $locked, 'visit_status' => $visit->status];
            }

            $locked->forceFill([
                'voided_at' => $this->clock->now()->utc()->startOfSecond(),
                'voided_by' => (int) $account->getKey(),
                'void_reason' => $reason,
            ])->save();

            $escalate = $visit !== null && ($summary['counts'] !== [] || $summary['unknown'] !== []);

            $this->auditLog->log(self::AUDIT_TABLE, (int) $locked->getKey(), self::AUDIT_VOIDED, null, $event + [
                'escalation_required' => $escalate,
            ], $account);

            // A registered/waiting visit that already holds artefacts cannot simply
            // be cancelled and re-registered: clinical governance decides (68jn A).
            if ($escalate) {
                $this->auditLog->log(self::AUDIT_TABLE, (int) $locked->getKey(), self::AUDIT_DISCREPANCY, null, $event + [
                    'void_refused' => false,
                ], $account);
            }

            return ['refused' => false, 'consent' => $locked];
        });

        if ($outcome['refused']) {
            throw ValidationException::withMessages(['consent' => $outcome['visit_status'] === ClinicVisit::STATUS_CANCELLED
                ? self::MESSAGE_VOID_CANCELLED
                : self::MESSAGE_VOID_WINDOW]);
        }

        return $outcome['consent']->refresh();
    }

    /*
    |--------------------------------------------------------------------------
    | Signature image
    |--------------------------------------------------------------------------
    */

    public function signaturePng(RmeRegistrationConsent $consent, User $viewer): ?string
    {
        $account = $this->usableAccount($viewer);

        // Kasir and Doctor hold the status permission only: never the image (68jx §3).
        if (! $account->can(self::PERMISSION_MANAGE) && ! $account->can(self::VOID_PERMISSION)) {
            throw new AuthorizationException(self::MESSAGE_VIEW_PERMISSION);
        }

        if (! $this->recordWithinScope($account, $consent)) {
            throw new AuthorizationException(self::MESSAGE_OUT_OF_SCOPE);
        }

        $bytes = $this->readSignature($consent);

        return $bytes !== null && hash_equals((string) $consent->signature_sha256, hash('sha256', $bytes)) ? $bytes : null;
    }

    /*
    |--------------------------------------------------------------------------
    | The gate (called by ClinicVisitService; no role consulted)
    |--------------------------------------------------------------------------
    */

    /**
     * 68jl §4.3 step 3–4 — inside the registering transaction: the consent the
     * request NAMES is locked FOR UPDATE and every condition is re-derived from
     * the server's own data. Refusals are ValidationException on
     * `registration_consent_id`; a consent of another patient answers the
     * generic block message (no existence leak, T07).
     */
    public function lockForRegistration(mixed $consentId, int $patientId, int $branchId, string $visitDate): RmeRegistrationConsent
    {
        $id = filter_var($consentId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $consent = $id === false ? null : $this->consents->lockForUpdate((int) $id);

        if ($consent === null || (int) $consent->patient_id !== $patientId) {
            $this->refuseRegistration(RegistrationConsentStatus::BLOCKED_MESSAGE);
        }

        if ((int) $consent->branch_id !== $branchId) {
            $this->refuseRegistration(self::MESSAGE_OTHER_BRANCH);
        }

        if ($consent->isVoided()) {
            $this->refuseRegistration(self::MESSAGE_CONSENT_VOIDED);
        }

        if ($this->consents->consumingVisitId((int) $consent->getKey()) !== null) {
            $this->refuseRegistration(RegistrationConsentDatabaseRefusal::MESSAGE_USED);
        }

        // P1 — the same WITA clinical day as the visit, and still before valid_until.
        if ($consent->signed_at === null
            || $this->clock->toClinicalDateString($consent->signed_at) !== $visitDate
            || $consent->valid_until === null
            || $consent->valid_until->lt($this->clock->now())) {
            $this->refuseRegistration(self::MESSAGE_CONSENT_LAPSED);
        }

        if (! $this->templateAccepted($consent->template_code, $consent->template_version)) {
            $this->refuseRegistration(self::MESSAGE_TEMPLATE_NOT_ACCEPTED);
        }

        $evidence = $this->verifyEvidence($consent);

        if ($evidence !== self::EVIDENCE_OK) {
            // A stop condition (68jn C): codes and ids only.
            Log::warning('A General Consent failed evidence verification at registration.', [
                'registration_consent_id' => (int) $consent->getKey(),
                'reason' => $evidence,
            ]);

            $this->refuseRegistration(self::MESSAGE_EVIDENCE);
        }

        return $consent;
    }

    /**
     * S1 (68jo §3) — "Mulai Pemeriksaan": the visit needs a LINKED consent that is
     * not voided and whose file and digests verify. Never a date or expiry test:
     * a consent consumed by this visit does not lapse at midnight. Called inside
     * the transition transaction, after the visit row lock (the consent is read
     * FOR SHARE, so a concurrent void waits and is then decided on the new state).
     */
    public function assertValidForExamination(ClinicVisit $locked): void
    {
        if ($locked->registration_consent_id === null) {
            throw ValidationException::withMessages(['status' => self::MESSAGE_EXAM_NO_CONSENT]);
        }

        $consent = $this->consents->lockForShare((int) $locked->registration_consent_id);

        if ($consent === null || (int) $consent->patient_id !== (int) $locked->patient_id) {
            throw ValidationException::withMessages(['status' => self::MESSAGE_EXAM_NO_CONSENT]);
        }

        if ($consent->isVoided()) {
            throw ValidationException::withMessages(['status' => self::MESSAGE_EXAM_VOIDED]);
        }

        $evidence = $this->verifyEvidence($consent);

        if ($evidence !== self::EVIDENCE_OK) {
            Log::warning('A General Consent failed evidence verification at "Mulai Pemeriksaan".', [
                'registration_consent_id' => (int) $consent->getKey(),
                'clinic_visit_id' => (int) $locked->getKey(),
                'reason' => $evidence,
            ]);

            throw ValidationException::withMessages(['status' => self::MESSAGE_EXAM_EVIDENCE]);
        }
    }

    /**
     * 68jn A — a registered/waiting visit whose General Consent was voided may be
     * cancelled (and the patient re-registered with a fresh consent) only when
     * it is ARTEFACT-FREE; an unknown referencing table refuses (fail closed).
     * Nothing else about cancellation changes.
     */
    public function assertCancellable(ClinicVisit $locked): void
    {
        if ($locked->registration_consent_id === null) {
            return;
        }

        $consent = $this->consents->find((int) $locked->registration_consent_id);

        if ($consent === null || ! $consent->isVoided()) {
            return;
        }

        $summary = $this->visitArtefactSummary((int) $locked->getKey());

        if ($summary['counts'] !== [] || $summary['unknown'] !== []) {
            throw ValidationException::withMessages(['status' => self::MESSAGE_CANCEL_WITH_ARTEFACTS]);
        }
    }

    /**
     * @return array{counts: array<string, int>, unknown: list<string>}
     */
    public function visitArtefactSummary(int $visitId): array
    {
        return $this->consents->visitReferenceSummary($visitId, self::VISIT_REFERENCES);
    }

    /**
     * The evidence check (68jm §3): the stored object exists, its SHA-256 is
     * `signature_sha256`, and the recomputed document digest is
     * `document_sha256`. Returns one of the EVIDENCE_* codes.
     */
    public function verifyEvidence(RmeRegistrationConsent $consent): string
    {
        $bytes = $this->readSignature($consent);

        if ($bytes === null) {
            return self::EVIDENCE_SIGNATURE_MISSING;
        }

        if (! hash_equals((string) $consent->signature_sha256, hash('sha256', $bytes))) {
            return self::EVIDENCE_SIGNATURE_MISMATCH;
        }

        if (! hash_equals((string) $consent->document_sha256, RegistrationConsentDocument::sha256($consent))) {
            return self::EVIDENCE_DOCUMENT_MISMATCH;
        }

        return self::EVIDENCE_OK;
    }

    /*
    |--------------------------------------------------------------------------
    | Internals
    |--------------------------------------------------------------------------
    */

    private function refuseRegistration(string $message): never
    {
        throw ValidationException::withMessages([RegistrationConsentDatabaseRefusal::FIELD => $message]);
    }

    private function usableAccount(User $actor): User
    {
        $account = $this->accounts->resolveUsable($actor);

        if ($account === null) {
            throw new AuthorizationException(self::MESSAGE_PERMISSION);
        }

        return $account;
    }

    /**
     * The record scope of one consent (CG-05, as the PTM policy asks it): the
     * consent's branch inside the account's working scope AND its patient inside
     * the account's selectable patient scope (which carries the doctor-patient
     * scope, PatientSelectorSearchService).
     */
    public function recordWithinScope(User $account, RmeRegistrationConsent $consent): bool
    {
        return $this->workingBranchScope->allows($account, (int) $consent->branch_id)
            && $this->patientSelector->findSelectable($account, (int) $consent->patient_id) !== null;
    }

    /** An active RME branch (never MAIN) inside the account's working scope. */
    private function branchWorkable(User $account, int $branchId): bool
    {
        return in_array($branchId, $this->branches->rmeEnabledIds(), true)
            && $this->workingBranchScope->allows($account, $branchId);
    }

    /** @return array{0: string, 1: array<string, mixed>} the configured code and its definition ([] when absent) */
    private function currentTemplate(): array
    {
        $code = config('rme_consent.registration_template');
        $code = is_string($code) ? $code : '';
        // Indexed directly: a code is a literal key, never a config path.
        $template = ((array) config('rme_consent.registration_templates', []))[$code] ?? null;

        return [$code, is_array($template) ? $template : []];
    }

    /** @return array<string, string> */
    private function relationships(): array
    {
        $relationships = config('rme_consent.registration_relationships', []);

        return is_array($relationships) ? $relationships : [];
    }

    /** @param  array<string, mixed>  $template */
    private function minimumSignerAge(array $template): int
    {
        $age = $template['minimum_signer_age'] ?? 18;

        return is_int($age) && $age >= 18 ? $age : 18;
    }

    /**
     * The consenter fields of a NON-self signature, validated; for `self` the
     * system copies the patient's own (only guardian_basis is read).
     *
     * @param  array<string, mixed>  $data
     * @return array{name: ?string, age: ?string, gender: ?string, address: ?string, identity_number: ?string, guardian_basis: ?string}
     */
    private function consenterFields(string $relationship, #[\SensitiveParameter] array $data): array
    {
        $basis = $this->optionalText($data, 'guardian_basis', 500);

        if ($relationship === self::RELATIONSHIP_GUARDIAN && ($basis === null || mb_strlen($basis) < 5)) {
            throw ValidationException::withMessages(['guardian_basis' => self::MESSAGE_GUARDIAN_BASIS]);
        }

        if ($relationship !== self::RELATIONSHIP_GUARDIAN && $basis !== null) {
            throw ValidationException::withMessages(['guardian_basis' => self::MESSAGE_GUARDIAN_BASIS_NOT_GUARDIAN]);
        }

        if ($relationship === self::RELATIONSHIP_SELF) {
            return ['name' => null, 'age' => null, 'gender' => null, 'address' => null, 'identity_number' => null, 'guardian_basis' => null];
        }

        $name = $this->optionalText($data, 'consenter_name', 150);

        if ($name === null) {
            throw ValidationException::withMessages(['consenter_name' => self::MESSAGE_CONSENTER_NAME]);
        }

        $identity = $this->optionalText($data, 'consenter_identity_number', 32);

        if ($identity !== null && preg_match('/^[A-Za-z0-9]+$/', $identity) !== 1) {
            throw ValidationException::withMessages(['consenter_identity_number' => self::MESSAGE_FIELD_INVALID]);
        }

        return [
            'name' => $name,
            'age' => $this->optionalText($data, 'consenter_age', 20),
            'gender' => $this->consenterGender($data['consenter_gender'] ?? null),
            'address' => $this->optionalText($data, 'consenter_address', 500),
            'identity_number' => $identity,
            'guardian_basis' => $basis,
        ];
    }

    /** The canonical patient gender values only (Male/Female), or null. */
    private function consenterGender(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! in_array($value, ['Male', 'Female'], true)) {
            throw ValidationException::withMessages(['consenter_gender' => self::MESSAGE_FIELD_INVALID]);
        }

        return $value;
    }

    /** @param  array<string, mixed>  $data */
    private function optionalText(#[\SensitiveParameter] array $data, string $key, int $max): ?string
    {
        $value = $data[$key] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        // Valid UTF-8, no control characters other than ordinary whitespace.
        if (! is_scalar($value) || ! mb_check_encoding((string) $value, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', (string) $value) === 1) {
            throw ValidationException::withMessages([$key => self::MESSAGE_FIELD_INVALID]);
        }

        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (mb_strlen($value) > $max) {
            throw ValidationException::withMessages([$key => self::MESSAGE_FIELD_INVALID]);
        }

        return $value;
    }

    /**
     * The device the front-office device lock bound to this session at login
     * (FrontOfficeBranchDeviceLockService::SESSION_DEVICE_ID), when it exists;
     * null without a session or a bound device (an unenrolled desk, a command).
     */
    private function boundCaptureDevice(): ?int
    {
        try {
            $request = request();
            $value = $request->hasSession() ? $request->session()->get(FrontOfficeBranchDeviceLockService::SESSION_DEVICE_ID) : null;
        } catch (Throwable) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $id !== false && $this->consents->deviceExists((int) $id) ? (int) $id : null;
    }

    /** Whole years on today's clinical date; refuses a missing or future date of birth. */
    private function ageOnClinicalDay(Patient $patient): int
    {
        $birth = $patient->date_of_birth;

        if (! $birth instanceof DateTimeInterface) {
            throw ValidationException::withMessages(['date_of_birth' => self::MESSAGE_BIRTH_DATE_MISSING]);
        }

        $today = $this->clock->today();
        $birthDate = CarbonImmutable::parse($birth->format('Y-m-d'), $this->clock->timezone());

        if ($birthDate->gt($today)) {
            throw ValidationException::withMessages(['date_of_birth' => self::MESSAGE_BIRTH_DATE_FUTURE]);
        }

        $age = (int) $today->format('Y') - (int) $birthDate->format('Y');

        if ($today->format('md') < $birthDate->format('md')) {
            $age--;
        }

        return $age;
    }

    /**
     * The exact wording agreed to. Editing the config later never changes what
     * a patient already signed.
     *
     * @param  array<string, mixed>  $template
     * @return array<string, mixed>
     */
    private function snapshot(string $code, array $template): array
    {
        return [
            'code' => $code,
            'version' => (string) $template['version'],
            'title' => $template['title'],
            'wording_status' => $template['wording_status'],
            'clauses' => $template['clauses'],
            'declaration' => $template['declaration'],
            'signature_labels' => $template['signature_labels'],
            'location' => $template['location'] ?? null,
            'minimum_signer_age' => $this->minimumSignerAge($template),
        ];
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} today's WITA clinical day as UTC instants */
    private function clinicalDayBoundsUtc(): array
    {
        $today = $this->clock->today();

        return [$today->utc(), $today->endOfDay()->utc()];
    }

    private function witaString(mixed $instant): ?string
    {
        if (! $instant instanceof DateTimeInterface) {
            return null;
        }

        return CarbonImmutable::instance($instant)->setTimezone($this->clock->timezone())->format('Y-m-d H:i').' WITA';
    }

    /**
     * The stored signature's bytes when they are a PNG on the clinical evidence
     * disk under the General Consent key shape; null otherwise (logged without the key).
     */
    private function readSignature(RmeRegistrationConsent $consent): ?string
    {
        $path = (string) $consent->signature_path;

        if (! $this->isSignatureKeyShape($path)) {
            Log::warning('A General Consent signature key has an unexpected shape.', ['registration_consent_id' => (int) $consent->getKey()]);

            return null;
        }

        try {
            $disk = ClinicalEvidenceStorage::disk();

            if (! $disk->exists($path)) {
                return null;
            }

            $bytes = (string) $disk->get($path);
        } catch (Throwable $e) {
            Log::warning('A General Consent signature could not be read.', ['type' => $e::class]);

            return null;
        }

        return str_starts_with($bytes, "\x89PNG") ? $bytes : null;
    }

    /** `<registration_signature_directory>/<one segment>/<one segment>.png`, no traversal. */
    private function isSignatureKeyShape(string $path): bool
    {
        $directory = trim((string) config('rme_consent.registration_signature_directory', 'registration-consents'), '/');

        if ($directory === '' || preg_match('/[\\\\\x00-\x1F\x7F]/', $path) === 1) {
            return false;
        }

        $segments = explode('/', $path);

        if (count($segments) !== 3 || $segments[0] !== $directory || ! str_ends_with($segments[2], '.png')) {
            return false;
        }

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    /** @param  list<string>  $keys */
    private function discardUncommitted(array $keys): void
    {
        foreach ($keys as $key) {
            try {
                ClinicalEvidenceStorage::disk()->delete($key);
            } catch (Throwable $e) {
                // A private orphan is the safe failure; never mask the original error.
                Log::warning('An uncommitted General Consent signature could not be removed.', ['type' => $e::class]);
            }
        }
    }
}
