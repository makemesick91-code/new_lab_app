<?php

namespace App\Modules\Consent\Interfaces;

use App\Models\User;
use App\Modules\Consent\Models\RmeRegistrationConsent;
use App\Modules\Consent\Support\RegistrationConsentStatus;
use App\Modules\Patient\Models\Patient;

/**
 * RME-PREVISIT-CONSENT-GATE-1 — the General Consent contract PR-C implements and
 * PR-D consumes (pack 68jx §2). Refusals are ValidationException (field keys,
 * Indonesian messages) or AuthorizationException (scope / permission).
 */
interface RegistrationConsentServiceInterface
{
    /** Template for the capture page; ['code','version','title','clauses'=>list<string>,'declaration','wording_status','activatable'=>bool]. Never the full identity number. */
    public function captureTemplate(): array;

    /**
     * Extension of 68jx §2 requested by PR-D: read-only, whether the gate binds
     * registrations now (flag ON, switch ACTIVE, or switch SUSPENDED). Lets the
     * visit-create page show the two-step note before a patient is chosen.
     */
    public function isGateEnforced(): bool;

    /**
     * Integration (I1): read-only, whether the Owner switch is SUSPENDED (every
     * registration refused, 68jo AM-1), so a screen that cannot decide a status
     * still shows the suspension message instead of the consent message.
     */
    public function isGateSuspended(): bool;

    /** Server-decided status of the patient's General Consent for today at the branch (no identity numbers). */
    public function statusFor(Patient $patient, int $branchId, User $actor): RegistrationConsentStatus;

    /**
     * Sign a General Consent. $data keys: template_code, template_version (as shown), consenter_relationship
     * (self|istri|suami|anak|ayah|ibu|wali), consenter_name, consenter_age, consenter_gender, consenter_address,
     * consenter_identity_number, guardian_basis (wali only), signature (PNG data URI), read_confirmed (bool),
     * capture_device_id (IGNORED: the enrolled device is resolved from the server-bound session). Branch = server authority (BranchContext / online context), never $data.
     */
    public function sign(Patient $patient, User $operator, array $data): RmeRegistrationConsent;

    /** Supervised void per 68jn A (refused from in_progress onward); writes the discrepancy audit event. */
    public function void(RmeRegistrationConsent $consent, User $operator, string $reason): RmeRegistrationConsent;

    /** Policy-checked PNG bytes of the signature, or null. */
    public function signaturePng(RmeRegistrationConsent $consent, User $viewer): ?string;

    /**
     * Evidence integrity of a stored consent (68jm §3). Returns one of the
     * RmeRegistrationConsentService EVIDENCE_* codes. Authorization is decided
     * separately; this method never grants access.
     */
    public function verifyEvidence(RmeRegistrationConsent $consent): string;
}
