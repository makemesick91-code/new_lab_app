<?php

namespace App\Modules\Odontogram\Policies;

use App\Models\User;
use App\Modules\Branch\Services\BranchService;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Odontogram\Models\Odontogram;
use App\Modules\Odontogram\Services\OdontogramService;
use App\Modules\RME\Services\DoctorPatientScopeService;
use App\Modules\RME\Services\DoctorRoomScopeService;
use App\Modules\RmeOnlineContext\Services\RmeWorkingBranchScope;
use Illuminate\Auth\Access\Response;

class OdontogramPolicy
{
    public function view(User $user, Odontogram $odontogram): Response|bool
    {
        if (! $this->canView($user) || ! $this->mayReadDocumentAt($user, $odontogram->branch_id)) {
            return false;
        }

        return $this->authorizePatientForOdontogram($user, $odontogram);
    }

    /**
     * §19 — a Doctor may read and edit the odontogram under the existing
     * lifecycle rules but may never print or export it.
     */
    public function print(User $user, Odontogram $odontogram): Response|bool
    {
        $printGuard = app(DoctorRoomScopeService::class)->authorizeClinicalPrint($user);

        if ($printGuard !== true) {
            return $printGuard;
        }

        if (! $this->canView($user) || ! $this->mayReadDocumentAt($user, $odontogram->branch_id)) {
            return false;
        }

        return $this->authorizePatientForOdontogram($user, $odontogram);
    }

    public function create(User $user, ClinicVisit $clinicVisit): Response|bool
    {
        if (! $this->canView($user) || ! $this->mayReadDocumentAt($user, $clinicVisit->branch_id)) {
            return false;
        }

        if (($outOfScope = $this->outOfEncounterScope($user, $clinicVisit)) !== null) {
            return $outOfScope;
        }

        $room = app(DoctorRoomScopeService::class)->authorizeActiveVisitRoom($user, $clinicVisit);

        if ($room !== true) {
            return $room;
        }

        return app(DoctorPatientScopeService::class)->authorizeVisitAccess($user, $clinicVisit);
    }

    /**
     * POST-RME-ODONTOGRAM-STABILIZATION-1 / FIX-01 — may this user CREATE the
     * first chart for this visit?
     *
     * Deliberately separate from {@see self::create()}. `create` is what the
     * read page authorizes and only requires canView(), because opening a chart
     * is a read; since FIX-01 it writes nothing. Authoring a chart is a
     * clinical write and therefore requires canManage(), matching
     * {@see self::update()} — the ability a revision of the same chart needs.
     *
     * The encounter is NOT checked here.
     * RmeVisitConsentService::assertOdontogramAuthoringAllowed() is the
     * authority for that (live encounter, actor, chart; rule 134 — no consent
     * condition) and the service asserts it before the insert, so this stays a
     * pure permission + branch + patient-scope decision.
     */
    public function author(User $user, ClinicVisit $clinicVisit): Response|bool
    {
        if (! $this->canManage($user) || ! $this->belongsToActiveBranch($clinicVisit->branch_id)) {
            return false;
        }

        if (($outOfScope = $this->outOfEncounterScope($user, $clinicVisit)) !== null) {
            return $outOfScope;
        }

        $room = app(DoctorRoomScopeService::class)->authorizeActiveVisitRoom($user, $clinicVisit);

        if ($room !== true) {
            return $room;
        }

        // Rule 243 §2 — charting is a write: the doctor's own in-service
        // encounter only, when the encounter scope is ON (unchanged when OFF).
        return app(DoctorPatientScopeService::class)->authorizeVisitWrite($user, $clinicVisit);
    }

    /**
     * Role, branch and patient scope first, so an account outside it is refused
     * for that reason and learns nothing about the chart's state. Then rule 240
     * §1 (memo M3.3, owner decision 2026-11-17): a FINALIZED chart — of the live
     * encounter or of a previous visit — is denied HERE with the lock message
     * (HTTP 403). A DRAFT chart of a previous visit passes here and is refused by
     * OdontogramService with the history reason (rule 109 §4). A finalized chart
     * is corrected only through a supervised amendment (later M3.3 PRs): a
     * supervised correction, never a "reopening" in the sense of rule 109 §4.
     * Super Admin passes through Gate::before, so the service re-decides the lock
     * on the chart row it locks (CG-06).
     */
    public function update(User $user, Odontogram $odontogram): Response|bool
    {
        if (! $this->canManage($user) || ! $this->belongsToActiveBranch($odontogram->branch_id)) {
            return false;
        }

        $scope = $this->authorizePatientForOdontogram($user, $odontogram, write: true);

        if ($scope === false || ($scope instanceof Response && $scope->denied())) {
            return $scope;
        }

        if ($odontogram->isFinalized()) {
            return Response::deny(OdontogramService::MESSAGE_FINALIZED_CHART_LOCKED);
        }

        return $scope;
    }

    public function finalize(User $user, Odontogram $odontogram): Response|bool
    {
        if (! $this->canManage($user) || ! $this->belongsToActiveBranch($odontogram->branch_id)) {
            return false;
        }

        return $this->authorizePatientForOdontogram($user, $odontogram, write: true);
    }

    private function authorizePatientForOdontogram(User $user, Odontogram $odontogram, bool $write = false): Response|bool
    {
        $visit = $odontogram->clinicVisit;

        if ($visit !== null) {
            if (($outOfScope = $this->outOfEncounterScope($user, $visit)) !== null) {
                return $outOfScope;
            }

            $room = app(DoctorRoomScopeService::class)->authorizeActiveVisitRoom($user, $visit);

            if ($room !== true) {
                return $room;
            }

            $scope = app(DoctorPatientScopeService::class);

            return $write ? $scope->authorizeVisitWrite($user, $visit) : $scope->authorizeVisitAccess($user, $visit);
        }

        $patient = $odontogram->medicalRecord?->patient;

        if ($patient !== null) {
            return app(DoctorPatientScopeService::class)->authorizePatientAccess($user, $patient);
        }

        return false;
    }

    /**
     * Rule 243 §2.10 (Finding S, 68cq) — while the encounter scope applies to
     * the account (flag ON, a scoped Doctor), a visit it may not read answers
     * the scope's neutral 404 BEFORE the rule 138 room scope, whose 403 told
     * that another doctor's visit exists and is active. A readable visit still
     * meets the room scope and the scope's own decision afterwards (nothing is
     * granted here). With the flag OFF the doctor scope's own 403 comes first in
     * the same way (§2.10 (h)); null for the exempt roles. The same answer as ClinicVisitPolicy and
     * RmePrescriptionPolicy.
     */
    private function outOfEncounterScope(User $user, ClinicVisit $visit): ?Response
    {
        return app(DoctorPatientScopeService::class)->encounterScopeRefusalBeforeRoom($user, $visit);
    }

    /**
     * DMS-RME-REVISION-PROGRAM-8B / D1 — the clinical DOCUMENT read scope, an
     * allowlist since DMS-RME-REVISION-PROGRAM-8C (D3-NEW-4, rule 228 §5): the
     * context-bound front desk and cashier read only their working branch; only
     * RmeWorkingBranchScope::CROSS_BRANCH_DOCUMENT_READ_ROLES (the clinical roles
     * and Owner) keep the RME-enabled set, never wider; any other account,
     * including an unclassified role, reads none
     * (RmeWorkingBranchScope::allowsClinicalDocument()). The doctor-patient scope
     * still applies on top, in this policy.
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

    private function belongsToActiveBranch(?int $branchId): bool
    {
        if ($branchId === null) {
            return false;
        }

        return in_array($branchId, app(BranchService::class)->rmeEnabledIds(), true);
    }
}
