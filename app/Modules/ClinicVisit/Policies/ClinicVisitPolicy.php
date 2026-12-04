<?php

namespace App\Modules\ClinicVisit\Policies;

use App\Models\User;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\PerformedTreatment\Support\RmePerformedTreatmentPilotScope;
use App\Modules\RME\Services\DoctorPatientScopeService;
use App\Modules\RME\Services\DoctorRoomScopeService;
use App\Modules\RmeOnlineContext\Services\RmeWorkingBranchScope;
use App\Support\AccessControl\FrontOfficeRole;
use Illuminate\Auth\Access\Response;

class ClinicVisitPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canView($user);
    }

    public function view(User $user, ClinicVisit $visit): Response|bool
    {
        if (! $this->canView($user)) {
            return false;
        }

        if (($outOfBranch = $this->outOfWorkingBranch($user, $visit)) !== null) {
            return $outOfBranch;
        }

        if (($outOfScope = $this->outOfEncounterScope($user, $visit)) !== null) {
            return $outOfScope;
        }

        $room = app(DoctorRoomScopeService::class)->authorizeActiveVisitRoom($user, $visit);

        if ($room !== true) {
            return $room;
        }

        return $this->doctorScopeDecision($user, $visit, write: false);
    }

    public function create(User $user): bool
    {
        return $this->canManage($user);
    }

    /**
     * Rule 243 §2 — update, transition, the examination start/finish and the
     * performed-treatment record are WRITES: with `rme.doctor_encounter_scope`
     * ON a Doctor writes only on their own in-service encounter
     * (DoctorPatientScopeService::authorizeVisitWrite(), which is exactly
     * authorizeVisitAccess() with the flag OFF).
     */
    public function update(User $user, ClinicVisit $visit): Response|bool
    {
        if (! $this->canManage($user)) {
            return false;
        }

        if (($outOfBranch = $this->outOfWorkingBranch($user, $visit)) !== null) {
            return $outOfBranch;
        }

        if (($outOfScope = $this->outOfEncounterScope($user, $visit)) !== null) {
            return $outOfScope;
        }

        $room = app(DoctorRoomScopeService::class)->authorizeActiveVisitRoom($user, $visit);

        if ($room !== true) {
            return $room;
        }

        return $this->doctorScopeDecision($user, $visit, write: true);
    }

    public function transition(User $user, ClinicVisit $visit): Response|bool
    {
        if (! $this->canManage($user)) {
            return false;
        }

        if (($outOfBranch = $this->outOfWorkingBranch($user, $visit)) !== null) {
            return $outOfBranch;
        }

        if (($outOfScope = $this->outOfEncounterScope($user, $visit)) !== null) {
            return $outOfScope;
        }

        $room = app(DoctorRoomScopeService::class)->authorizeActiveVisitRoom($user, $visit);

        if ($room !== true) {
            return $room;
        }

        return $this->doctorScopeDecision($user, $visit, write: true);
    }

    /**
     * §18 — a Doctor may read and edit the RME under the existing lifecycle
     * rules but may never print, export or download it. Denying here also hides
     * every `@can('print', ...)` action in the Blade views.
     */
    public function print(User $user, ClinicVisit $visit): Response|bool
    {
        $print = app(DoctorRoomScopeService::class)->authorizeClinicalPrint($user);

        if ($print !== true) {
            return $print;
        }

        if (! $this->canView($user)) {
            return false;
        }

        if (($outOfBranch = $this->outOfWorkingBranch($user, $visit)) !== null) {
            return $outOfBranch;
        }

        $room = app(DoctorRoomScopeService::class)->authorizeActiveVisitRoom($user, $visit);

        if ($room !== true) {
            return $room;
        }

        return app(DoctorPatientScopeService::class)->authorizeVisitAccess($user, $visit);
    }

    /**
     * FIX-CLINIC-OPS-BRANCH-CONTEXT-WA-1 (FIX-05) — "Selesai Pemeriksaan".
     *
     * Closing a doctor's examination and handing the patient to the cashier is a
     * clinical act, so it is gated by its own `complete_rme_examination`
     * permission (Doctor, Perawat, Supervisor RME; Super Admin via Gate::before)
     * instead of the broad `manage_clinic_visits` the front office also holds.
     * Admin Klinik therefore keeps registration and room placement but can never
     * mark an examination finished — by button, by direct POST or by any other
     * caller. The cashier-owned `completed` transition is untouched: it still
     * happens only in RmePaymentService once the invoice is settled.
     *
     * FEATURE-DOCTOR-TRUSTED-ANDROID-DEVICE-LOCK-1 Phase 1 deliberately does NOT
     * add the room guard here. The HTTP path already authorises `transition`
     * (which is room-guarded) before it reaches this ability, so the boundary is
     * covered; and this ability is additionally re-checked deep inside
     * `ClinicVisitService::transitionStatus()` for non-HTTP callers. Guarding it
     * here as well would mean a doctor whose online context lapsed mid-encounter
     * could no longer close the examination in front of them — an availability
     * risk with no security gain.
     */
    public function completeExamination(User $user, ClinicVisit $visit): Response|bool
    {
        if (! $user->can('complete_rme_examination')) {
            return false;
        }

        if (($outOfBranch = $this->outOfWorkingBranch($user, $visit)) !== null) {
            return $outOfBranch;
        }

        return app(DoctorPatientScopeService::class)->authorizeVisitWrite($user, $visit);
    }

    /**
     * DMS-RME-REVISION-PROGRAM-8C (OD-5-2, rule 228) — "Mulai Pemeriksaan".
     *
     * Starting an examination opens the clinical encounter the record, the
     * consent and the odontogram are written against, so it needs the same
     * clinical examination authority that closes it ({@see completeExamination()}:
     * `complete_rme_examination`, held by Doctor, Perawat and Supervisor RME;
     * Super Admin via Gate::before), not the broad `manage_clinic_visits` the
     * front office holds for registration and room placement. Cancelling a
     * no-show stays with the front desk: it is not gated here.
     */
    public function startExamination(User $user, ClinicVisit $visit): Response|bool
    {
        return $this->completeExamination($user, $visit);
    }

    /**
     * FEATURE-RME-DOCTOR-PERFORMED-TREATMENTS-1 (rule 219) — may this user author
     * the structured "Tindakan Dilakukan" record of this visit?
     *
     * The examination-completion authority (`complete_rme_examination`: Doctor,
     * Perawat, Supervisor RME — never Admin Klinik or Kasir), the working branch,
     * the doctor ROOM guard of an active visit (rule 138 — unlike
     * completeExamination, writing the clinical record of a live encounter is
     * room-bound) and the clinical patient scope. This is the permission layer
     * only: RmePerformedTreatmentService additionally requires the TREATING linked
     * doctor, the consented live encounter and the visit row lock, which binds
     * Super Admin too (Gate::before never reaches a business rule).
     */
    public function recordPerformedTreatments(User $user, ClinicVisit $visit): Response|bool
    {
        if (! $user->can('complete_rme_examination')) {
            return false;
        }

        if (($outOfBranch = $this->outOfWorkingBranch($user, $visit)) !== null) {
            return $outOfBranch;
        }

        // ACTIVATION-RME-DOCTOR-PERFORMED-TREATMENTS-1 (rule 219 §15) — outside the
        // approved pilot branch nobody records, so the presentation `can()` agrees
        // with the service. Defence in depth only: Gate::before lets a Super Admin
        // past this line, and the service decides the pilot again where it cannot.
        if (($outOfScope = $this->outOfEncounterScope($user, $visit)) !== null) {
            return $outOfScope;
        }

        if (! app(RmePerformedTreatmentPilotScope::class)->admits($visit->branch_id !== null ? (int) $visit->branch_id : null)) {
            return false;
        }

        $room = app(DoctorRoomScopeService::class)->authorizeActiveVisitRoom($user, $visit);

        if ($room !== true) {
            return $room;
        }

        return $this->doctorScopeDecision($user, $visit, write: true);
    }

    /**
     * FIX-CLINIC-OPS-BRANCH-CONTEXT-WA-1 (FIX-07) — may this user drive the
     * action controls on the visit DETAIL page?
     *
     * Admin Klinik operates the queue from Antrian Pasien (registration and room
     * placement) and its visit-detail page is deliberately read-only plus, since
     * FIX-RME-CONSENT-WORKFLOW-PRINT-UX-2 (FIX-04), a navigation link to the Rekam
     * Medis page (which now owns "Cetak RME") instead of
     * "Cetak RME". Every other role keeps exactly what it had. This is a
     * presentation capability, so it is expressed once here rather than as a
     * role literal scattered through Blade; the security-critical actions are
     * additionally enforced by their own abilities.
     */
    public function operateFromDetail(User $user, ClinicVisit $visit): bool
    {
        if ($this->isFrontOfficeOnly($user)) {
            return false;
        }

        // Deliberately NOT gated on manage_clinic_visits: this ability only
        // answers "is this the read-only front office?". What each control
        // actually requires is decided by its own @can guard and its own
        // server-side authorisation, so a legitimate viewer (e.g. a
        // prescription viewer holding only view_clinic_visits) keeps exactly
        // the access it had before.
        return $this->canView($user) && $this->withinWorkingBranchScope($user, $visit->branch_id);
    }

    /**
     * A user whose only clinic-visit authority comes from the Admin Klinik
     * front-office role. Holding a clinical role as well keeps full access.
     */
    private function isFrontOfficeOnly(User $user): bool
    {
        // D2 — this method was named for the tier a sprint before the tier had
        // a role of its own. `Front Office` now joins `Admin Klinik` in it, so
        // the merged role keeps exactly the visit authority its holders have
        // today rather than widening on the way across.
        // DMS-RME-REVISION-PROGRAM-5 — the tier is defined once, in
        // FrontOfficeRole, and the clinical-record authority reads the same method.
        return FrontOfficeRole::isVisitFrontDeskOnly($user);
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
     * FIX-CLINIC-OPS-BRANCH-CONTEXT-WA-1 — the server-side branch boundary.
     *
     * Delegated to the canonical {@see RmeWorkingBranchScope}: a context-bound
     * operational role (Admin Klinik, Perawat, Kasir) may only reach records of
     * the branch it is currently working in, and fails closed when it has no
     * valid working context. Governance/cross-branch roles and the Doctor
     * clinical branch model keep the full active RME-enabled set, so this is a
     * narrowing of the previous rule, never a widening. Enforced here rather
     * than in the view, so a crafted URL or direct request is denied too.
     */
    private function withinWorkingBranchScope(User $user, ?int $branchId): bool
    {
        return app(RmeWorkingBranchScope::class)->allows($user, $branchId);
    }

    /**
     * Rule 243 §2.10 (c), owner decision 2026-12-01 (gap (c), FIX TO 404) — a
     * visit outside the account's working branch (a branch that is not
     * RME-enabled, or another branch for a context-bound account such as a
     * Doctor who also holds Perawat) answers exactly the 404 a visit id that
     * does not exist answers this account on the same route
     * ({@see DoctorPatientScopeService::visitNotFound()}); before, a plain 403
     * told that the visit exists. Asked only after the record-independent
     * permission check of the ability, which keeps its 403. Null inside the
     * branch. The scope itself ({@see withinWorkingBranchScope()}) is
     * unchanged, so nobody gains or loses access; Super Admin never reaches
     * this line (Gate::before).
     */
    private function outOfWorkingBranch(User $user, ClinicVisit $visit): ?Response
    {
        return $this->withinWorkingBranchScope($user, $visit->branch_id)
            ? null
            : app(DoctorPatientScopeService::class)->visitNotFound($user, $visit);
    }

    /**
     * Rule 243 §2.10 (Finding S, 68cq) — while the encounter scope applies to
     * the account (flag ON, a scoped Doctor), a visit it may not read answers
     * the scope's neutral 404 BEFORE the rule 138 room scope, whose 403 told
     * that another doctor's visit exists and is active, in any branch. Asked
     * after the record-independent permission and the working branch; a
     * readable visit still meets the room scope and the scope's own decision
     * afterwards, so nothing is granted here. With the flag OFF the doctor
     * scope's own 403 comes first in the same way (§2.10 (h)). Null for the
     * exempt roles. print() needs none: the clinical print refusal of every
     * room-scoped account comes first there.
     */
    private function outOfEncounterScope(User $user, ClinicVisit $visit): ?Response
    {
        return app(DoctorPatientScopeService::class)->encounterScopeRefusalBeforeRoom($user, $visit);
    }

    /**
     * The doctor scope's own decision, asked after {@see outOfEncounterScope()}.
     * With the encounter scope flag OFF that call has already given this exact
     * decision, so the relationship is not read twice for every row of a list.
     */
    private function doctorScopeDecision(User $user, ClinicVisit $visit, bool $write): Response|bool
    {
        $scope = app(DoctorPatientScopeService::class);

        if (! $scope->encounterScopeEnabled()) {
            return true;
        }

        return $write ? $scope->authorizeVisitWrite($user, $visit) : $scope->authorizeVisitAccess($user, $visit);
    }
}
