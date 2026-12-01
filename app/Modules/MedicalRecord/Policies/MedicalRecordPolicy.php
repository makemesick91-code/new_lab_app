<?php

namespace App\Modules\MedicalRecord\Policies;

use App\Models\User;
use App\Modules\Branch\Services\BranchService;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\MedicalRecord\Models\MedicalRecord;
use App\Modules\MedicalRecord\Services\MedicalRecordService;
use App\Modules\MedicalRecord\Services\MedicalRecordSheetWriteScope;
use App\Modules\RME\Services\DoctorPatientScopeService;
use App\Modules\RME\Services\DoctorRoomScopeService;
use App\Modules\RmeOnlineContext\Services\RmeWorkingBranchScope;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

class MedicalRecordPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canView($user);
    }

    /**
     * Rule 243 §2 — with `rme.doctor_encounter_scope` ON a per-visit sheet is
     * read by its OWN visit's rule (own visit any date; another doctor's only
     * past the pre-exam stage inside an own in-service encounter; else 404).
     * The patient's handwriting BOOK is patient-level (HISTORY). With the flag
     * OFF every sheet keeps the patient-level relationship scope, as before.
     */
    public function view(User $user, MedicalRecord $medicalRecord): Response|bool
    {
        if (! $this->canView($user) || ! $this->mayReadDocumentAt($user, $medicalRecord->branch_id)) {
            return false;
        }

        if ($this->sheetFollowsItsVisit($medicalRecord)) {
            $visit = $medicalRecord->clinicVisit;

            return $visit !== null
                ? app(DoctorPatientScopeService::class)->authorizeVisitAccess($user, $visit)
                : Response::denyAsNotFound();
        }

        return $this->authorizePatientForRecord($user, $medicalRecord);
    }

    /**
     * Rule 243 §2.11 (PR A3) — the patient's RM WORKSPACE at its canonical
     * address: the patient's canonical anchor visit (rule 237 §16), to which
     * MedicalRecordController::show redirects every visit's RM URL. With the
     * encounter scope ON, for a scoped Doctor, that address is where the book is
     * stored, never the encounter being read (it may be another doctor's
     * pre-exam visit): the workspace opens in read mode HISTORY or OWN (the
     * after-service workspace) and answers 404 in NONE
     * (DoctorPatientScopeService::authorizeWorkspaceRead()); what it lists is
     * decided per record (MedicalRecordSheetWriteScope::readableSheets()). With
     * the flag OFF, and for every other account: the anchor visit's own `view`,
     * exactly as before — with one read-only exception (F-M23-1, below).
     */
    public function viewWorkspace(User $user, ClinicVisit $anchor): Response|bool
    {
        $scope = app(DoctorPatientScopeService::class);

        if (! $scope->encounterScopeAppliesTo($user)) {
            $visit = Gate::forUser($user)->inspect('view', $anchor);

            return $visit->allowed() || ! $this->readsWorkspaceAcrossWorkingBranch($user, $anchor)
                ? $visit
                : Response::allow();
        }

        // Review LOW-1 — the anchor's branch stays inside the working-branch
        // scope the anchor visit's own `view` asked (RmeWorkingBranchScope::allows():
        // a context-bound dual-role Doctor reads only their working branch), on
        // top of the clinical-document read scope.
        if (! $this->canView($user)) {
            return false;
        }

        // Rule 243 §2.10 (c), owner decision 2026-12-01 (FIX TO 404) — after the
        // record-independent permission (403 above), an anchor visit outside the
        // working branch answers the 404 of a missing visit, exactly as the
        // anchor's own `view` answers with the flag OFF (ClinicVisitPolicy).
        if (! app(RmeWorkingBranchScope::class)->allows($user, $anchor->branch_id)) {
            return $scope->visitNotFound($user, $anchor);
        }

        if (! $this->mayReadDocumentAt($user, $anchor->branch_id)) {
            return false;
        }

        return $scope->authorizeWorkspaceRead($user, (int) $anchor->patient_id);
    }

    /**
     * Rule 243 §2.11 (PR A3, review HIGH-1) — the ANCHOR-BOUND content of a
     * sheet: its typed SOAP fields, its diagnoses and their rollout
     * state, its status and recorded/finalized metadata, and its own visit
     * (number, doctor, notes, performed treatments). All of it belongs to the
     * sheet's own visit (item 5's anchor rule), so with the encounter scope ON a
     * scoped Doctor reads it only when that visit is readable
     * (DoctorPatientScopeService::listsVisitFor()). A per-visit sheet's `view`
     * already follows its own visit, so for it this is exactly `view`. The BOOK
     * is read patient-level, but its anchor content is decided on its ANCHOR
     * visit (rule 243 §2.12 precondition (a)): the read permission, the
     * clinical-document scope of the sheet's branch, an existing anchor visit and
     * patient (404 otherwise; `view` refused a gone patient too), the
     * working-branch scope of
     * the anchor's branch (as viewWorkspace asks at the same anchor, review
     * LOW-1) and then the anchor visit through the scope
     * (DoctorPatientScopeService::authorizeVisitAccess(), the same predicate as
     * listsVisitFor(): 404 out of scope, an unlinked doctor account's 403 kept) —
     * never the patient-level `view` first, which needs read mode HISTORY and so
     * locked the doctor whose own visit anchors the book out of its versions and
     * amendments once out of service. On an anchor the doctor may not read
     * (another doctor's pre-exam visit) only its handwriting pages remain. With
     * the flag OFF, and for every other account: exactly `view`.
     */
    public function viewAnchorContent(User $user, MedicalRecord $medicalRecord): Response|bool
    {
        $scope = app(DoctorPatientScopeService::class);

        if (! $scope->encounterScopeAppliesTo($user) || $this->sheetFollowsItsVisit($medicalRecord)) {
            return $this->view($user, $medicalRecord);
        }

        if (! $this->canView($user) || ! $this->mayReadDocumentAt($user, $medicalRecord->branch_id)) {
            return false;
        }

        $anchor = $medicalRecord->clinicVisit;

        // Never wider than `view`: the book's patient-level `view` refused a
        // sheet whose patient is gone (soft-deleted, with a 403); the anchor
        // path refuses it too, as not found (the scope's existence rule).
        if ($anchor === null || $medicalRecord->patient === null) {
            return Response::denyAsNotFound();
        }

        if (! app(RmeWorkingBranchScope::class)->allows($user, $anchor->branch_id)) {
            return false;
        }

        return $scope->authorizeVisitAccess($user, $anchor);
    }

    /**
     * Rule 243 §2.8 (closed once M3.3 is in the base), widened by §2.12
     * precondition (b) — ONE stored handwriting page of a readable sheet,
     * written by $authoredVisitId (rule 240 §4.4's author stamp; null for a page
     * written before rule 240). With the encounter scope applying to a Doctor, a
     * stamped page — of the patient's BOOK or of a per-visit sheet — is served
     * only when its authoring visit is one the viewer may read
     * (MedicalRecordSheetWriteScope::pageReadable(), the twin of the page
     * sequence's filter), else 404 like a missing page. With the flag OFF, for
     * every other account and for an unstamped page: exactly `view`.
     */
    public function viewHandwritingPage(User $user, MedicalRecord $medicalRecord, ?int $authoredVisitId = null): Response|bool
    {
        $view = $this->view($user, $medicalRecord);

        if ($view instanceof Response ? $view->denied() : ! $view) {
            return $view;
        }

        return app(MedicalRecordSheetWriteScope::class)->pageReadable($user, $authoredVisitId)
            ? $view
            : Response::denyAsNotFound();
    }

    public function create(User $user, ClinicVisit $clinicVisit): Response|bool
    {
        if (! $this->canManage($user) || ! $this->belongsToActiveBranch($clinicVisit->branch_id)) {
            return false;
        }

        return app(DoctorPatientScopeService::class)->authorizeVisitAccess($user, $clinicVisit);
    }

    /**
     * Rule 243 §2.11 (PR A3) — starting the patient's handwriting BOOK on its
     * anchor: the canonical visit MedicalRecordService::startBook() locks ("Buat
     * Halaman RM Pertama"); the first handwriting save creates the book on the
     * same visit and asks `appendPage` of it. With the encounter scope ON, for a
     * scoped Doctor, the book is patient-level like every page appended to it
     * and its anchor is storage, not the encounter: this is the `appendPage`
     * rule (read mode HISTORY, 404 otherwise), never a per-visit read of an
     * anchor that may be another doctor's pre-exam visit — so both doors to the
     * book answer alike. Typed content on the new book still needs the anchor's
     * own doctor (MedicalRecordSheetWriteScope::assertTypedWriteOn()), and the
     * RME authoring gate still requires the live encounter to be the doctor's
     * own. With the flag OFF, and for every other account: exactly `create` on
     * the anchor, as before.
     */
    public function startBook(User $user, ClinicVisit $anchor): Response|bool
    {
        $scope = app(DoctorPatientScopeService::class);

        if (! $scope->encounterScopeAppliesTo($user)) {
            return $this->create($user, $anchor);
        }

        if (! $this->canManage($user) || ! $this->belongsToActiveBranch($anchor->branch_id)) {
            return false;
        }

        $patient = $anchor->patient;

        return $patient !== null ? $scope->authorizePatientAccess($user, $patient) : false;
    }

    /**
     * Rule 243 §2 — the typed fields, diagnoses and finalisation of a sheet are
     * WRITES on its own visit: with the encounter scope ON only the doctor of
     * that visit, while it is in service (403 "ditangani dokter lain" /
     * "sudah selesai dilayani"; 404 when not even readable). This includes the
     * book's own typed fields, which belong to the visit that anchors it. With
     * the flag OFF: the patient-level relationship scope, unchanged.
     */
    public function update(User $user, MedicalRecord $medicalRecord): Response|bool
    {
        if (! $this->canManage($user) || ! $this->belongsToActiveBranch($medicalRecord->branch_id)) {
            return false;
        }

        return $this->authorizeSheetWrite($user, $medicalRecord);
    }

    /**
     * Rule 240 §1 (memo M3.3, owner decision 2026-11-17) — may this user edit the
     * SHEET's own content: SOAP fields, notes, structured diagnoses, the emergency
     * diagnosis override? Scope first, so an account outside it is refused for
     * that reason and learns nothing about the sheet's state; then a final sheet
     * is refused (corrections go through a supervised amendment).
     *
     * Deliberately separate from update(), which the handwriting book still asks
     * (the canonical book is usually an earlier, final sheet; sealing its pages is
     * a later part of rule 240). Super Admin passes here through Gate::before, so
     * the services re-decide the lock on the row they lock (CG-06).
     */
    public function editSheet(User $user, MedicalRecord $medicalRecord): Response|bool
    {
        $scope = $this->update($user, $medicalRecord);

        if ($scope === false || ($scope instanceof Response && $scope->denied())) {
            return $scope;
        }

        if ($medicalRecord->status === MedicalRecord::STATUS_FINAL) {
            return Response::deny(MedicalRecordService::MESSAGE_FINAL_SHEET_LOCKED);
        }

        return $scope;
    }

    public function finalize(User $user, MedicalRecord $medicalRecord): Response|bool
    {
        if (! $this->canManage($user) || ! $this->belongsToActiveBranch($medicalRecord->branch_id)) {
            return false;
        }

        return $this->authorizeSheetWrite($user, $medicalRecord);
    }

    /**
     * Rule 243 §2 — appending a handwriting page to the patient's BOOK. The book
     * is patient-level: with the encounter scope ON a Doctor appends only inside
     * an own in-service encounter (HISTORY; RmeVisitConsentService then requires
     * the live encounter to be the doctor's own). Re-saving an existing book page
     * goes through the same door; rule 240 §4.4 (M3.3) then refuses, in
     * MedicalRecordHandwritingService::save(), a page another encounter wrote or
     * a sealed one. With the flag OFF this is `update`.
     */
    public function appendPage(User $user, MedicalRecord $medicalRecord): Response|bool
    {
        if (! $this->canManage($user) || ! $this->belongsToActiveBranch($medicalRecord->branch_id)) {
            return false;
        }

        return $this->authorizePatientForRecord($user, $medicalRecord);
    }

    private function authorizeSheetWrite(User $user, MedicalRecord $medicalRecord): Response|bool
    {
        $scope = app(DoctorPatientScopeService::class);

        if (! $scope->encounterScopeEnabled() || ! $scope->shouldApplyDoctorScope($user)) {
            return $this->authorizePatientForRecord($user, $medicalRecord);
        }

        $visit = $medicalRecord->clinicVisit;

        if ($visit === null) {
            return Response::denyAsNotFound();
        }

        // The book is read patient-level, so its typed fields must not answer
        // 404 to a doctor who may read it: read first by the sheet's own rule,
        // then the write rule of its own visit.
        $read = $this->view($user, $medicalRecord);

        if ($read !== true) {
            return $read;
        }

        return $scope->authorizeVisitWrite($user, $visit) === true
            ? true
            : $this->visitWriteDenial($scope, $user, $visit);
    }

    /**
     * The write refusal for a sheet the doctor may read: 403 with the reason
     * (another doctor's visit, or the doctor's own visit out of service) —
     * never 404, which authorizeVisitWrite() would answer for a book anchored to
     * a pre-exam visit the doctor may not read on its own.
     */
    private function visitWriteDenial(DoctorPatientScopeService $scope, User $user, ClinicVisit $visit): Response
    {
        $doctor = $scope->resolveDoctorForUser($user);

        return Response::deny($doctor !== null && (int) $visit->doctor_id === (int) $doctor->id
            ? DoctorPatientScopeService::NOT_IN_SERVICE_MESSAGE
            : DoctorPatientScopeService::OTHER_DOCTOR_MESSAGE);
    }

    /**
     * With the encounter scope ON, every sheet except the patient's handwriting
     * BOOK follows its own visit — one definition, shared with the services
     * ({@see MedicalRecordSheetWriteScope}).
     */
    private function sheetFollowsItsVisit(MedicalRecord $medicalRecord): bool
    {
        return app(MedicalRecordSheetWriteScope::class)->followsItsVisit($medicalRecord);
    }

    private function authorizePatientForRecord(User $user, MedicalRecord $medicalRecord): Response|bool
    {
        $patient = $medicalRecord->patient;

        if ($patient !== null) {
            return app(DoctorPatientScopeService::class)->authorizePatientAccess($user, $patient);
        }

        return false;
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
    /**
     * F-M23-1 (memo M2.3, owner decision FIX, 2026-12-02) — a READ-ONLY reach of
     * the patient's RM workspace for a context-bound clinical reader.
     *
     * Rule 228 §5.2 / 8B D1 (a) let the clinical tier read clinical documents in
     * every RME branch, but the workspace is anchored on the patient's EARLIEST
     * visit and asked that visit's `view`, whose working-branch guard pins a
     * context-bound Perawat. A patient first treated in branch B and now in
     * branch A was therefore refused (404) to the Perawat working in A.
     *
     * The exception is exactly that guard and nothing else:
     *  - only when the anchor is outside the working branch (`allows()` false)
     *    yet inside the clinical-document read scope, which already excludes the
     *    front desk and the cashier (8B D1 (a)) and fails closed without a
     *    working context;
     *  - never for an account holding Doctor: the doctor clinical model and its
     *    patient scope stay as they are (no Doctor widening);
     *  - the read permission, the doctor room scope and the doctor patient scope
     *    that the visit's `view` asks after its branch guard are still asked.
     *
     * It does not open the visit page, any mutation, finalization or print:
     * those ask their own abilities, which keep the working-branch guard.
     */
    private function readsWorkspaceAcrossWorkingBranch(User $user, ClinicVisit $anchor): bool
    {
        $branchScope = app(RmeWorkingBranchScope::class);

        if (! $this->canView($user)
            || $user->hasRole('Doctor')
            || ! $branchScope->isContextBound($user)
            || $branchScope->allows($user, $anchor->branch_id)
            || ! $this->mayReadDocumentAt($user, $anchor->branch_id)) {
            return false;
        }

        return app(DoctorRoomScopeService::class)->authorizeActiveVisitRoom($user, $anchor) === true
            && app(DoctorPatientScopeService::class)->authorizeVisitAccess($user, $anchor) === true;
    }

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
