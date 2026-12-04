<?php

namespace App\Modules\Prescription\Policies;

use App\Models\User;
use App\Modules\Branch\Services\BranchService;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Prescription\Models\RmePrescription;
use App\Modules\Prescription\Services\PrescriptionAuthoringAuthority;
use App\Modules\RME\Services\DoctorPatientScopeService;
use App\Modules\RME\Services\DoctorRoomScopeService;
use App\Modules\RmeOnlineContext\Services\RmeWorkingBranchScope;
use Illuminate\Auth\Access\Response;

class RmePrescriptionPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canView($user);
    }

    public function view(User $user, RmePrescription $prescription): Response|bool
    {
        if (! $this->canView($user) || ! $this->mayReadDocumentAt($user, $prescription->branch_id)) {
            return false;
        }

        $visit = $prescription->clinicVisit;

        return $visit !== null ? $this->clinicalVisitAccess($user, $visit) : false;
    }

    public function print(User $user, RmePrescription $prescription): Response|bool
    {
        return $this->view($user, $prescription);
    }

    public function viewForVisit(User $user, ClinicVisit $clinicVisit): Response|bool
    {
        if (! $this->canView($user) || ! $this->mayReadDocumentAt($user, $clinicVisit->branch_id)) {
            return false;
        }

        return $this->clinicalVisitAccess($user, $clinicVisit);
    }

    public function create(User $user, ClinicVisit $clinicVisit): Response|bool
    {
        if (! $this->canManage($user)) {
            return false;
        }

        if (($outOfScope = $this->outOfEncounterScope($user, $clinicVisit)) !== null) {
            return $outOfScope;
        }

        if (! $this->belongsToActiveBranch($clinicVisit->branch_id)
            || ! $this->mayAuthorAt($user, $clinicVisit->branch_id)) {
            return false;
        }

        if ($this->documentLocked($clinicVisit)) {
            return Response::deny(PrescriptionAuthoringAuthority::LOCKED_MESSAGE);
        }

        return $this->clinicalVisitAccess($user, $clinicVisit, write: true);
    }

    /**
     * FIX-CLINIC-OPS-BRANCH-CONTEXT-WA-1 (FIX-02) — hand this prescription to
     * the patient over WhatsApp. Its own clinical permission, so viewing or
     * printing a prescription never implies the authority to transmit it.
     */
    public function sendWhatsApp(User $user, RmePrescription $prescription): Response|bool
    {
        if (! $user->can('send_prescription_whatsapp')) {
            return false;
        }

        return $this->view($user, $prescription);
    }

    public function update(User $user, RmePrescription $prescription): Response|bool
    {
        if (! $this->canManage($user)) {
            return false;
        }

        $visit = $prescription->clinicVisit;

        if (($outOfScope = $this->outOfEncounterScope($user, $visit)) !== null) {
            return $outOfScope;
        }

        if (! $this->belongsToActiveBranch($prescription->branch_id)
            || ! $this->mayAuthorAt($user, $prescription->branch_id)) {
            return false;
        }

        if ($visit === null || $this->documentLocked($visit)) {
            return Response::deny(PrescriptionAuthoringAuthority::LOCKED_MESSAGE);
        }

        // Scope first: an account outside the doctor-patient / room scope is
        // refused for THAT reason and learns nothing about the signature.
        $view = $this->view($user, $prescription);

        if ($view === false || ($view instanceof Response && $view->denied())) {
            return $view;
        }

        // Rule 243 §2 — then the own in-service encounter. Asked only with the
        // encounter scope ON: with it OFF it would only repeat the read scope
        // above, at the cost of extra queries on every row of a list.
        $scope = app(DoctorPatientScopeService::class);

        if ($scope->encounterScopeEnabled()) {
            $write = $scope->authorizeVisitWrite($user, $visit);

            if ($write instanceof Response ? $write->denied() : ! $write) {
                return $write;
            }
        }

        // DMS-RME-COMPREHENSIVE-CLOSURE-1 — signed: only its own doctor changes it.
        // The service asks again on the row it reads under the visit lock.
        if (app(PrescriptionAuthoringAuthority::class)->signedContentLocked($prescription, $user)) {
            return Response::deny(PrescriptionAuthoringAuthority::SIGNED_CONTENT_LOCK_MESSAGE);
        }

        return $view;
    }

    /**
     * Rule 243 §2.10 (g), PL-1 — while the encounter scope applies to the account
     * (flag ON, a scoped Doctor), a visit it may not read answers the scope's
     * neutral 404 before the branch and completion-lock 403s, which told that the
     * visit exists and has ended. A deleted visit is readable to no scoped Doctor.
     * With the flag OFF the doctor scope's own 403 comes first in the same way
     * (§2.10 (h)). Null for the exempt roles; a readable visit still meets every
     * check afterwards, so nothing is granted.
     */
    private function outOfEncounterScope(User $user, ?ClinicVisit $visit): ?Response
    {
        $scope = app(DoctorPatientScopeService::class);

        if ($visit === null) {
            return $scope->encounterScopeAppliesTo($user) ? Response::denyAsNotFound() : null;
        }

        return $scope->encounterScopeRefusalBeforeRoom($user, $visit);
    }

    /**
     * DMS-RME-REVISION-PROGRAM-8C (OD-8A-1, rule 228 §8) — "lock after
     * completion": a completed or cancelled visit's prescription is read-only.
     * Super Admin's Gate::before skips this method, which is why the service
     * asks the same question again under the visit row lock (CG-06).
     */
    private function documentLocked(ClinicVisit $visit): bool
    {
        return app(PrescriptionAuthoringAuthority::class)->documentLocked($visit);
    }

    /**
     * The doctor-patient scope (Sprint 66.2) and, since DMS-RME-REVISION-PROGRAM-8C
     * (OD-7-2 / R8A-1, rule 228), the doctor ROOM scope of rule 138: a doctor never
     * opens or writes the prescription of an ACTIVE visit of another treatment
     * room. Post-examination and historical visits are never room-restricted
     * (rule 138 §17), and accounts that are not doctor-scoped are unaffected.
     */
    private function clinicalVisitAccess(User $user, ClinicVisit $visit, bool $write = false): Response|bool
    {
        // Rule 243 §2 — a write asks for the doctor's own in-service encounter
        // when the encounter scope is ON (exactly the read scope when OFF).
        $scope = app(DoctorPatientScopeService::class);
        $patientScope = $write ? $scope->authorizeVisitWrite($user, $visit) : $scope->authorizeVisitAccess($user, $visit);

        if ($patientScope instanceof Response ? $patientScope->denied() : ! $patientScope) {
            return $patientScope;
        }

        return app(DoctorRoomScopeService::class)->authorizeActiveVisitRoom($user, $visit);
    }

    /**
     * DMS-RME-REVISION-PROGRAM-8B / D1 — the clinical DOCUMENT read scope:
     * the front desk and the cashier read only their working branch; since
     * DMS-RME-REVISION-PROGRAM-8C (D3-NEW-4, rule 228 §5) only the allowlisted
     * roles (clinical + Owner) keep the RME-enabled set and any other account
     * reads none (RmeWorkingBranchScope::allowsClinicalDocument()).
     */
    private function mayReadDocumentAt(User $user, ?int $branchId): bool
    {
        return app(RmeWorkingBranchScope::class)->allowsClinicalDocument($user, $branchId);
    }

    private function canView(User $user): bool
    {
        return $user->canAny(['view_clinic_visits', 'manage_clinic_visits']);
    }

    private function canManage(User $user): bool
    {
        return $user->can('manage_clinic_visits');
    }

    /**
     * DMS-RME-REVISION-PROGRAM-8A / P8-N1 — the WRITE abilities follow the
     * clinical authoring authority (rule 223 §3, rule 226): never the
     * front-desk-only tier, and only inside the actor's working branch. The read
     * abilities above keep their existing scope (P8-N2 is an owner decision).
     */
    private function mayAuthorAt(User $user, ?int $branchId): bool
    {
        return app(PrescriptionAuthoringAuthority::class)->permitsActorAtBranch($user, $branchId);
    }

    private function belongsToActiveBranch(?int $branchId): bool
    {
        if ($branchId === null) {
            return false;
        }

        return in_array($branchId, app(BranchService::class)->rmeEnabledIds(), true);
    }
}
