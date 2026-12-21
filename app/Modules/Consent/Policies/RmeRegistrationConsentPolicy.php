<?php

namespace App\Modules\Consent\Policies;

use App\Models\User;
use App\Modules\Consent\Models\RmeRegistrationConsent;
use App\Modules\Consent\Services\RmeRegistrationConsentService;
use App\Modules\Patient\Models\Patient;
use App\Modules\Patient\Services\PatientSelectorSearchService;
use App\Modules\RmeOnlineContext\Services\RmeWorkingBranchScope;
use Illuminate\Auth\Access\Response;

/**
 * RME-PREVISIT-CONSENT-GATE-1 PR-C — the second authorization layer of the
 * General Consent (CG-06; 68jm OD-PVC-12, 68jx §3). The route middleware asks
 * first (PR-D) and RmeRegistrationConsentService asks every condition again.
 *
 * - capture: `manage_registration_consents` (Front Office, Admin Klinik,
 *   Supervisor RME) and the patient inside the account's selectable scope;
 * - status / document: `view_registration_consents` or the capture permission;
 * - signature image: the capture or the void permission only (never Kasir or
 *   Doctor, who see the status only);
 * - print: the capture permission only. Document-view permission is not print
 *   permission (OD-PVC-12 names view, not print). Kasir and Doctor therefore
 *   read the document on screen and never receive a print response. SOP step 5
 *   ("salinan cetak bila diminta") is a capture-role act;
 * - void: `void_rme_consents` (supervised), unvoided.
 *
 * Every record ability is scoped to the consent's branch (RmeWorkingBranchScope)
 * AND its patient (the selectable patient scope, which carries the doctor-patient
 * scope); a record outside either answers 404, never 403 (CG-05: existence must
 * not leak). Super Admin passes these abilities through Gate::before; the GATE
 * itself (registration and "Mulai Pemeriksaan") binds Super Admin in the service.
 */
class RmeRegistrationConsentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(RmeRegistrationConsentService::PERMISSION_VIEW)
            || $user->can(RmeRegistrationConsentService::PERMISSION_MANAGE);
    }

    /**
     * The document of one consent, or (PR-D: `[RmeRegistrationConsent::class,
     * $patient]`) the status panel of one patient.
     */
    public function view(User $user, RmeRegistrationConsent|Patient $subject): Response|bool
    {
        if (! $this->viewAny($user)) {
            return false;
        }

        if ($subject instanceof Patient) {
            return app(PatientSelectorSearchService::class)->findSelectable($user, (int) $subject->getKey()) !== null
                ? true
                : Response::denyAsNotFound();
        }

        return $this->withinBranch($user, $subject) ? true : Response::denyAsNotFound();
    }

    public function create(User $user, ?Patient $patient = null): Response|bool
    {
        if (! $user->can(RmeRegistrationConsentService::PERMISSION_MANAGE)) {
            return false;
        }

        if ($patient !== null && app(PatientSelectorSearchService::class)->findSelectable($user, (int) $patient->getKey()) === null) {
            return Response::denyAsNotFound();
        }

        return true;
    }

    public function viewSignature(User $user, RmeRegistrationConsent $consent): Response|bool
    {
        if (! $user->can(RmeRegistrationConsentService::PERMISSION_MANAGE)
            && ! $user->can(RmeRegistrationConsentService::VOID_PERMISSION)) {
            return false;
        }

        return $this->withinBranch($user, $consent) ? true : Response::denyAsNotFound();
    }

    /**
     * Print a stored General Consent. Capture permission only: view permission
     * is not inferred as print permission. Scope failures answer 404.
     */
    public function print(User $user, RmeRegistrationConsent $consent): Response|bool
    {
        if (! $user->can(RmeRegistrationConsentService::PERMISSION_MANAGE)) {
            return false;
        }

        return $this->withinBranch($user, $consent) ? true : Response::denyAsNotFound();
    }

    public function void(User $user, RmeRegistrationConsent $consent): Response|bool
    {
        if (! $user->can(RmeRegistrationConsentService::VOID_PERMISSION)) {
            return false;
        }

        if (! $this->withinBranch($user, $consent)) {
            return Response::denyAsNotFound();
        }

        return ! $consent->isVoided();
    }

    /** Branch AND patient scope (the selectable patient scope carries the doctor-patient scope). */
    private function withinBranch(User $user, RmeRegistrationConsent $consent): bool
    {
        return app(RmeWorkingBranchScope::class)->allows($user, (int) $consent->branch_id)
            && app(PatientSelectorSearchService::class)->findSelectable($user, (int) $consent->patient_id) !== null;
    }
}
