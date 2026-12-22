<?php

namespace App\Modules\Consent\Services;

use App\Models\User;
use App\Modules\Consent\Interfaces\RegistrationConsentServiceInterface;
use App\Modules\Consent\Models\RmeRegistrationConsent;
use App\Modules\Consent\Support\RegistrationConsentStatus;
use App\Modules\Patient\Interfaces\PatientRepositoryInterface;
use App\Modules\Patient\Models\Patient;
use App\Modules\Patient\Services\PatientDataCompletenessService;
use App\Support\Clinical\ClinicalClock;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * RME-PREVISIT-CONSENT-GATE-1 PR-D — what the Front Office screens show of a
 * patient's pre-visit General Consent ("Persetujuan Umum").
 *
 * Read-only and decision-free: the STATE comes from
 * RegistrationConsentServiceInterface::statusFor() (PR-C), which is the
 * authority; this class only turns it into labels, links and booleans so no
 * Blade view decides anything (CG-04). Whether a visit may be registered is
 * decided again by ClinicVisitService on submit, whatever the page showed.
 *
 * Identity: the name, the Nomor RM, the date of birth and the identity number
 * MASKED ("****" + the last four) — never the full number (CG-11, OD-PVC-10).
 * No clinical information (diagnosis, RME, odontogram, PTM content) is read.
 */
final class RegistrationConsentPanelPresenter
{
    /** The directive text, exact (68jl §5.1): the DTO's own constant (PR-C). */
    public const BLOCKED_MESSAGE = RegistrationConsentStatus::BLOCKED_MESSAGE;

    public const STATE_NONE = RegistrationConsentStatus::NONE;

    public const STATE_VALID_UNUSED = RegistrationConsentStatus::VALID_UNUSED;

    public const STATE_USED = RegistrationConsentStatus::USED;

    public const STATE_VOIDED = RegistrationConsentStatus::VOIDED;

    public const STATE_LAPSED = RegistrationConsentStatus::LAPSED;

    private const STATE_LABELS = [
        self::STATE_NONE => 'Belum ada persetujuan umum',
        self::STATE_VALID_UNUSED => 'Persetujuan umum valid',
        self::STATE_USED => 'Sudah dipakai untuk kunjungan',
        self::STATE_VOIDED => 'Dibatalkan',
        self::STATE_LAPSED => 'Tidak berlaku lagi',
    ];

    private const STATE_TONES = [
        self::STATE_NONE => 'warning',
        self::STATE_VALID_UNUSED => 'success',
        self::STATE_USED => 'neutral',
        self::STATE_VOIDED => 'danger',
        self::STATE_LAPSED => 'neutral',
    ];

    /** Who signs (contract 68jx §2); the labels are display text only. */
    public const RELATIONSHIPS = [
        'self' => 'Pasien sendiri',
        'istri' => 'Istri',
        'suami' => 'Suami',
        'anak' => 'Anak',
        'ayah' => 'Ayah',
        'ibu' => 'Ibu',
        'wali' => 'Wali (kuasa hukum)',
    ];

    public function __construct(
        private readonly RegistrationConsentServiceInterface $consents,
        private readonly PatientRepositoryInterface $patients,
        private readonly PatientDataCompletenessService $completeness,
        private readonly ClinicalClock $clock,
    ) {}

    /**
     * Whether "Daftar Kunjungan Baru" offers the "periksa persetujuan umum"
     * link for a patient chosen on the page (the viewer may read General
     * Consent status; the policy decides per patient). Integration (I1): the
     * PR-C service is always bound (RepositoryServiceProvider), so it is
     * injected directly; the former "service not bound" fallback is gone.
     */
    public function availableFor(User $viewer): bool
    {
        return $viewer->can('view_registration_consents') || $viewer->can('manage_registration_consents');
    }

    /**
     * The panel of "Daftar Kunjungan Baru" for a PRESELECTED patient, or null
     * (no patient, unknown patient, no consent service, or a viewer the
     * consent policy does not let read the status).
     *
     * @return array<string, mixed>|null
     */
    public function forVisitRegistration(?int $patientId, ?int $branchId, User $actor): ?array
    {
        if ($patientId === null || $patientId <= 0) {
            return null;
        }

        $patient = $this->patients->findById($patientId);

        if (! $patient instanceof Patient
            || ! Gate::forUser($actor)->allows('view', [RmeRegistrationConsent::class, $patient])) {
            return null;
        }

        $panel = [
            'patient_id' => (int) $patient->getKey(),
            'identity' => $this->patientIdentity($patient),
            'branch_resolved' => $branchId !== null,
            'capture_url' => Gate::forUser($actor)->allows('create', [RmeRegistrationConsent::class, $patient])
                ? route('rme.registration-consents.create', $patient)
                : null,
        ];

        if ($branchId === null) {
            // No working branch: the status cannot be decided for any branch, so
            // nothing claims "valid"; whether the gate binds is still shown. The
            // server decides on submit.
            return $panel + $this->undecidedView(null) + ['show_url' => null];
        }

        try {
            $status = $this->consents->statusFor($patient, $branchId, $actor);
        } catch (AuthorizationException) {
            // The service refused the status for this branch (e.g. not a
            // workable branch for this account): a display never fails the
            // page and never claims "valid". The server decides on submit.
            return $panel + $this->undecidedView($branchId) + ['show_url' => null];
        }

        $view = $this->statusView($status);

        return $panel + $view + [
            'show_url' => $view['consent_id'] !== null ? route('rme.registration-consents.show', $view['consent_id']) : null,
        ];
    }

    /**
     * The status block when no status could be decided: NONE, with the gate's
     * enforcement read from the service (read-only, no scope, no data). While
     * the Owner switch is SUSPENDED every registration is refused, consent or
     * not, so the suspension message is shown, never the consent message.
     *
     * @return array<string, mixed>
     */
    private function undecidedView(?int $branchId): array
    {
        if ($branchId !== null && $this->consents instanceof RmeRegistrationConsentService) {
            $suspended = $this->consents->isGateSuspendedAt($branchId);
            $enforced = $this->consents->isGateEnforcedAt($branchId);
        } else {
            $suspended = $this->consents->isGateSuspended();
            $enforced = $this->consents->isGateEnforced();
        }

        return $this->statusView((object) [
            'state' => self::STATE_NONE,
            'gateEnforced' => $suspended || $enforced,
            'blockedMessage' => $suspended ? RegistrationConsentStatus::SUSPENDED_MESSAGE : null,
        ]);
    }

    /**
     * The status block of any screen, from the server-decided DTO.
     *
     * @return array{state: string, state_label: string, state_tone: string, consent_id: ?int, consent_number: ?string, signed_at_wita: ?string, valid_until_wita: ?string, template_version: ?string, consenter_relationship_label: ?string, gate_enforced: bool, can_register: bool, blocked_message: ?string, registration_consent_id: ?int}
     */
    public function statusView(?object $status): array
    {
        $state = (string) ($status->state ?? self::STATE_NONE);
        $state = array_key_exists($state, self::STATE_LABELS) ? $state : self::STATE_NONE;
        $enforced = (bool) ($status->gateEnforced ?? false);
        $valid = $status !== null && $state === self::STATE_VALID_UNUSED;
        $consentId = isset($status->consentId) ? (int) $status->consentId : null;
        $relationship = isset($status->consenterRelationship) ? (string) $status->consenterRelationship : null;

        return [
            'state' => $state,
            'state_label' => self::STATE_LABELS[$state],
            'state_tone' => self::STATE_TONES[$state],
            'consent_id' => $consentId,
            'consent_number' => isset($status->consentNumber) ? (string) $status->consentNumber : null,
            'signed_at_wita' => isset($status->signedAtWita) ? (string) $status->signedAtWita : null,
            'valid_until_wita' => isset($status->validUntilWita) ? (string) $status->validUntilWita : null,
            'template_version' => isset($status->templateVersion) ? (string) $status->templateVersion : null,
            'consenter_relationship_label' => $relationship !== null ? (self::RELATIONSHIPS[$relationship] ?? $relationship) : null,
            'gate_enforced' => $enforced,
            // A display hint only: the Register button is disabled when the gate
            // is enforced and no valid consent is known. ClinicVisitService decides.
            'can_register' => ! $enforced || $valid,
            'blocked_message' => $enforced && ! $valid
                ? (is_string($status->blockedMessage ?? null) && $status->blockedMessage !== '' ? $status->blockedMessage : self::BLOCKED_MESSAGE)
                : null,
            // Posted with the visit only when the server called it valid.
            'registration_consent_id' => $valid ? $consentId : null,
        ];
    }

    /**
     * The identity block: never a full identity number, never contact data.
     *
     * @return array{name: string, medical_record_number: string, date_of_birth: string, masked_identity_number: string}
     */
    public function patientIdentity(Patient $patient): array
    {
        return [
            'name' => self::filled($patient->name),
            'medical_record_number' => self::filled($patient->medical_record_number),
            'date_of_birth' => $patient->date_of_birth instanceof DateTimeInterface
                ? $patient->date_of_birth->format('d/m/Y')
                : '-',
            'masked_identity_number' => $this->completeness->maskKtp($patient->ktp_number) ?? '-',
        ];
    }

    /**
     * The consent document page (`rme.registration-consents.show`). The record's
     * own snapshots are rendered (the identity number is stored masked already
     * and is masked again here); the live state comes from the service.
     *
     * @return array<string, mixed>
     */
    public function forConsentShow(RmeRegistrationConsent $consent, User $viewer): array
    {
        $voided = $consent->getAttribute('voided_at') !== null;
        $status = null;
        $patient = $this->patients->findById((int) $consent->getAttribute('patient_id'));

        if (! $voided && $patient instanceof Patient) {
            try {
                $status = $this->consents->statusFor($patient, (int) $consent->getAttribute('branch_id'), $viewer);
            } catch (AuthorizationException) {
                // The policy let the viewer open this record, but the service
                // cannot decide its live status (e.g. the branch's RME was
                // disabled later): show it as kept evidence, never as valid,
                // and never fail the page (fail closed, nothing leaks).
                $status = null;
            }
        }

        $current = $status !== null && isset($status->consentId) && (int) $status->consentId === (int) $consent->getKey();

        if ($voided) {
            $view = $this->statusView((object) ['state' => self::STATE_VOIDED]);
        } elseif ($current) {
            $view = $this->statusView($status);
        } else {
            // Not the patient's current consent at its branch: kept as evidence.
            $view = $this->statusView((object) ['state' => self::STATE_LAPSED]);
        }

        $relationship = (string) $consent->getAttribute('consenter_relationship');
        $snapshot = $consent->getAttribute('content_snapshot');
        $wording = $this->historicalWording($snapshot);
        $evidence = $this->evidenceView($consent);

        return [
            'status' => $view,
            'consent_number' => (string) $consent->getAttribute('consent_number'),
            'template_code' => (string) $consent->getAttribute('template_code'),
            'template_version' => (string) $consent->getAttribute('template_version'),
            'patient_id' => (int) $consent->getAttribute('patient_id'),
            'patient_name' => self::filled($consent->getAttribute('patient_name_snapshot')),
            'medical_record_number' => self::filled($consent->getAttribute('medical_record_number_snapshot')),
            'patient_masked_identity_number' => $this->completeness->maskKtp($consent->getAttribute('patient_identity_number_masked_snapshot')) ?? '-',
            'consenter_relationship_label' => self::RELATIONSHIPS[$relationship] ?? $relationship,
            'consenter_name' => self::filled($consent->getAttribute('consenter_name')),
            'consenter_masked_identity_number' => $this->completeness->maskKtp($consent->getAttribute('consenter_identity_number')) ?? '-',
            'signed_at_wita' => $this->wita($consent->getAttribute('signed_at')),
            'valid_until_wita' => $this->wita($consent->getAttribute('valid_until')),
            'voided' => $voided,
            'voided_at_wita' => $this->wita($consent->getAttribute('voided_at')),
            'void_reason' => $voided ? (string) $consent->getAttribute('void_reason') : null,
            'register_visit_url' => $current && $view['registration_consent_id'] !== null
                ? route('rme.visits.create', ['patient_id' => (int) $consent->getAttribute('patient_id')])
                : null,
            'wording' => $wording,
            'evidence' => $evidence,
            'document_sha256' => self::digest($consent->getAttribute('document_sha256')),
            'signature_sha256' => self::digest($consent->getAttribute('signature_sha256')),
            'signed_copy' => true,
            'unsigned_copy' => false,
            // Presenter-side candidate only: complete evidence, structurally
            // readable historical wording, and a canonical snapshot. Diagnostic
            // readability is not clinical eligibility. The print action still
            // requires retrieved signature bytes before a valid signed clinical
            // copy is assembled.
            'clinical_print_eligible' => $evidence['verified'] === true
                && $wording['available'] === true
                && $this->canonicalClinicalCopyEligible($snapshot),
        ];
    }

    /**
     * Unsigned copy of the CURRENT capture template (SOP step 5). Never a
     * stored consent, never a pending draft presented as approved wording.
     *
     * @param  array<string, mixed>  $template
     * @return array<string, mixed>
     */
    public function forUnsignedPrint(Patient $patient, array $template): array
    {
        $activatable = ($template['activatable'] ?? false) === true;

        return [
            'unsigned_copy' => true,
            'signed_copy' => false,
            'activatable' => $activatable,
            'identity' => $this->patientIdentity($patient),
            'wording' => $activatable
                ? $this->historicalWording([
                    'title' => $template['title'] ?? null,
                    'version' => $template['version'] ?? null,
                    'clauses' => $template['clauses'] ?? null,
                    'declaration' => $template['declaration'] ?? null,
                    'signature_labels' => $template['signature_labels'] ?? null,
                    'location' => $template['location'] ?? null,
                ])
                : $this->unavailableWording(),
        ];
    }

    /**
     * Canonical clinical-copy eligibility for a stored General Consent snapshot.
     * Diagnostic readability is decided separately by historicalWording().
     * A signed clinical copy requires wording_status exactly `approved` and the
     * fields the canonical writer always stores. Location may be null. No
     * version allowlist is applied.
     */
    public function canonicalClinicalCopyEligible(mixed $snapshot): bool
    {
        if (! is_array($snapshot) || $snapshot === []) {
            return false;
        }

        if (($snapshot['wording_status'] ?? null) !== RmeRegistrationConsentService::WORDING_APPROVED) {
            return false;
        }

        foreach (['code', 'version', 'title', 'declaration'] as $key) {
            $value = $snapshot[$key] ?? null;
            if (! is_string($value) || trim($value) === '') {
                return false;
            }
        }

        if (! array_key_exists('clauses', $snapshot) || ! is_array($snapshot['clauses']) || $snapshot['clauses'] === []) {
            return false;
        }

        foreach ($snapshot['clauses'] as $clause) {
            if (! is_string($clause) || trim($clause) === '') {
                return false;
            }
        }

        $labels = $snapshot['signature_labels'] ?? null;
        if (! is_array($labels)) {
            return false;
        }

        $consenter = $labels['consenter'] ?? null;
        if (! is_string($consenter) || trim($consenter) === '') {
            return false;
        }

        if (! array_key_exists('location', $snapshot)) {
            return false;
        }

        $location = $snapshot['location'];
        if ($location !== null && ! is_string($location)) {
            return false;
        }

        $age = $snapshot['minimum_signer_age'] ?? null;

        return is_int($age) && $age >= 18;
    }

    /**
     * Historical wording from the immutable snapshot only. Missing fields stay
     * missing; current template configuration is never consulted. Empty or
     * structurally incomplete snapshots are not wording.
     *
     * This reader is diagnostic: a readable snapshot is not automatically a
     * valid clinical copy. Clinical-copy eligibility is decided by
     * canonicalClinicalCopyEligible(). Absence of `wording_status` does not
     * by itself make stored title, version and clauses unreadable.
     *
     * Minimum for diagnostic readability: non-empty string `title`, non-empty
     * string `version`, and at least one non-empty string clause. Capture-era
     * snapshots that store `wording_status` must also carry a non-empty string
     * `declaration` plus a non-empty consenter signature label.
     *
     * @return array{available: bool, title: ?string, version: ?string, clauses: list<string>, declaration: ?string, location: ?string, signature_label: ?string, unavailable_reason: ?string}
     */
    public function historicalWording(mixed $snapshot): array
    {
        $unavailable = $this->unavailableWording('Isi dokumen tersimpan tidak dapat ditampilkan.');

        if (! is_array($snapshot) || $snapshot === []) {
            return $unavailable;
        }

        $title = $snapshot['title'] ?? null;
        $version = $snapshot['version'] ?? null;
        if (! is_string($title) || trim($title) === '' || ! is_string($version) || trim($version) === '') {
            return $unavailable;
        }

        if (! array_key_exists('clauses', $snapshot) || ! is_array($snapshot['clauses'])) {
            return $unavailable;
        }

        $clauses = [];
        foreach ($snapshot['clauses'] as $clause) {
            if (! is_string($clause) || trim($clause) === '') {
                return $unavailable;
            }
            $clauses[] = $clause;
        }

        if ($clauses === []) {
            return $unavailable;
        }

        $captureShaped = array_key_exists('wording_status', $snapshot);
        $declaration = $snapshot['declaration'] ?? null;
        if ($captureShaped || array_key_exists('declaration', $snapshot)) {
            if (! is_string($declaration) || trim($declaration) === '') {
                return $unavailable;
            }
        } else {
            $declaration = null;
        }

        if (array_key_exists('location', $snapshot) && $snapshot['location'] !== null && ! is_string($snapshot['location'])) {
            return $unavailable;
        }
        $location = is_string($snapshot['location'] ?? null) && trim((string) $snapshot['location']) !== ''
            ? $snapshot['location']
            : null;

        $signatureLabel = null;
        if (array_key_exists('signature_labels', $snapshot)) {
            $labels = $snapshot['signature_labels'];
            if (! is_array($labels)) {
                return $unavailable;
            }
            $consenter = $labels['consenter'] ?? null;
            if ($captureShaped && (! is_string($consenter) || trim($consenter) === '')) {
                return $unavailable;
            }
            if ($consenter !== null && ! is_string($consenter)) {
                return $unavailable;
            }
            $signatureLabel = is_string($consenter) && trim($consenter) !== '' ? $consenter : null;
        } elseif ($captureShaped) {
            return $unavailable;
        }

        return [
            'available' => true,
            'title' => $title,
            'version' => $version,
            'clauses' => $clauses,
            'declaration' => $declaration,
            'location' => $location,
            'signature_label' => $signatureLabel,
            'unavailable_reason' => null,
        ];
    }

    /**
     * @return array{code: string, verified: bool, label: string}
     */
    public function evidenceView(RmeRegistrationConsent $consent): array
    {
        try {
            $code = $this->consents->verifyEvidence($consent);
        } catch (Throwable) {
            $code = 'unverified';
        }

        $verified = $code === RmeRegistrationConsentService::EVIDENCE_OK;

        return [
            'code' => $verified ? RmeRegistrationConsentService::EVIDENCE_OK : (is_string($code) ? $code : 'unverified'),
            'verified' => $verified,
            'label' => match ($code) {
                RmeRegistrationConsentService::EVIDENCE_OK => 'Bukti dokumen terverifikasi',
                RmeRegistrationConsentService::EVIDENCE_SIGNATURE_MISSING => 'Bukti tanda tangan tidak tersedia',
                RmeRegistrationConsentService::EVIDENCE_SIGNATURE_MISMATCH => 'Bukti tanda tangan tidak cocok',
                RmeRegistrationConsentService::EVIDENCE_DOCUMENT_MISMATCH => 'Bukti dokumen tidak cocok',
                default => 'Bukti dokumen tidak dapat diverifikasi',
            },
        ];
    }

    /**
     * @return array{available: bool, title: ?string, version: ?string, clauses: list<string>, declaration: ?string, location: ?string, signature_label: ?string, unavailable_reason: ?string}
     */
    private function unavailableWording(?string $reason = null): array
    {
        return [
            'available' => false,
            'title' => null,
            'version' => null,
            'clauses' => [],
            'declaration' => null,
            'location' => null,
            'signature_label' => null,
            'unavailable_reason' => $reason ?? 'Teks persetujuan belum disetujui untuk digunakan.',
        ];
    }

    private static function digest(mixed $value): string
    {
        $value = strtolower(trim((string) $value));

        return preg_match('/^[0-9a-f]{64}$/', $value) === 1 ? $value : '-';
    }

    /** A stored UTC instant as clinic-local time (CG-12), e.g. "06/12/2026 09:15 WITA". */
    public function wita(mixed $instant): ?string
    {
        if ($instant === null || $instant === '') {
            return null;
        }

        try {
            $parsed = $instant instanceof DateTimeInterface
                ? CarbonImmutable::instance($instant)
                : CarbonImmutable::parse((string) $instant, 'UTC');
        } catch (Throwable) {
            return null;
        }

        return $parsed->setTimezone($this->clock->timezoneObject())->format('d/m/Y H:i').' WITA';
    }

    private static function filled(mixed $value): string
    {
        $value = trim((string) $value);

        return $value === '' ? '-' : $value;
    }
}
