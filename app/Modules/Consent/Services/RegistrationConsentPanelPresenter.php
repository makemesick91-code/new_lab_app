<?php

namespace App\Modules\Consent\Services;

use App\Models\User;
use App\Modules\Consent\Interfaces\RegistrationConsentServiceInterface;
use App\Modules\Consent\Models\RmeRegistrationConsent;
use App\Modules\Patient\Interfaces\PatientRepositoryInterface;
use App\Modules\Patient\Models\Patient;
use App\Modules\Patient\Services\PatientDataCompletenessService;
use App\Support\Clinical\ClinicalClock;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Container\Container;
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
    /** The directive text, exact (68jl §5.1). PR-C's DTO normally carries it. */
    public const BLOCKED_MESSAGE = 'Pendaftaran kunjungan tidak dapat dilakukan karena pasien belum menandatangani formulir persetujuan yang diwajibkan.';

    public const STATE_NONE = 'NONE';

    public const STATE_VALID_UNUSED = 'VALID_UNUSED';

    public const STATE_USED = 'USED';

    public const STATE_VOIDED = 'VOIDED';

    public const STATE_LAPSED = 'LAPSED';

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
        private readonly Container $container,
        private readonly PatientRepositoryInterface $patients,
        private readonly PatientDataCompletenessService $completeness,
        private readonly ClinicalClock $clock,
    ) {}

    /**
     * The consent service (PR-C) when it is bound; null otherwise, so a screen
     * that only DISPLAYS the panel never fails because of it. The capture,
     * show, signature and void routes inject the interface directly.
     */
    public function consentService(): ?RegistrationConsentServiceInterface
    {
        if (! $this->container->bound(RegistrationConsentServiceInterface::class)) {
            return null;
        }

        return $this->container->make(RegistrationConsentServiceInterface::class);
    }

    /**
     * Whether "Daftar Kunjungan Baru" offers the "periksa persetujuan umum"
     * link for a patient chosen on the page (the consent service exists and the
     * viewer may read General Consent status; the policy decides per patient).
     */
    public function availableFor(User $viewer): bool
    {
        return $this->consentService() !== null
            && ($viewer->can('view_registration_consents') || $viewer->can('manage_registration_consents'));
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
        $service = $this->consentService();

        if ($service === null || $patientId === null || $patientId <= 0) {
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
            // nothing claims "valid". The server still decides on submit.
            return $panel + $this->statusView(null) + ['show_url' => null];
        }

        $status = $service->statusFor($patient, $branchId, $actor);
        $view = $this->statusView($status);

        return $panel + $view + [
            'show_url' => $view['consent_id'] !== null ? route('rme.registration-consents.show', $view['consent_id']) : null,
        ];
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
        $service = $this->consentService();
        $patient = $this->patients->findById((int) $consent->getAttribute('patient_id'));

        if (! $voided && $service !== null && $patient instanceof Patient) {
            $status = $service->statusFor($patient, (int) $consent->getAttribute('branch_id'), $viewer);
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
        ];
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
