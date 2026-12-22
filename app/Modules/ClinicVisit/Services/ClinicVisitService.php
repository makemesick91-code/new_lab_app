<?php

namespace App\Modules\ClinicVisit\Services;

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\Branch\Services\BranchService;
use App\Modules\ClinicRoom\Models\ClinicRoom;
use App\Modules\ClinicVisit\Interfaces\ClinicVisitRepositoryInterface;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Consent\Exceptions\RegistrationConsentDatabaseRefusal;
use App\Modules\Consent\Services\RegistrationConsentGate;
use App\Modules\Consent\Services\RmeRegistrationConsentService;
use App\Modules\Consent\Services\RmeVisitConsentService;
use App\Modules\Consent\Support\RegistrationConsentStatus;
use App\Modules\DoctorAccess\Services\DoctorEffectiveBranchResolver;
use App\Modules\LabOrder\Services\AuditLogService;
use App\Modules\Patient\Services\PatientSelectorSearchService;
use App\Modules\Patient\Services\PatientService;
use App\Modules\PatientMerge\Services\PatientMergeGuard;
use App\Modules\RME\Models\PatientDoctorAssignment;
use App\Modules\RME\Services\DoctorPatientScopeService;
use App\Modules\RME\Services\DoctorRoomScopeService;
use App\Modules\RME\Services\PatientDoctorAssignmentService;
use App\Modules\RmeOnlineContext\Services\RmeWorkingBranchScope;
use App\Modules\RmeOnlineContext\Services\UserOnlineContextService;
use App\Support\Clinical\ClinicalClock;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ClinicVisitService
{
    /**
     * DOCTOR-ACCESS-SINGLE-SESSION-BRANCH-LOCK-1 (open item V2) — the audit
     * vocabulary for a refused out-of-lock visit write.
     *
     * `sys_audit_logs.entity_type` is varchar(150) and `action` is varchar(100);
     * both values below are well inside those widths. `entity_id` is NULL on
     * purpose: the refusal happened precisely because no visit was created, so
     * there is no row to point at.
     */
    public const AUDIT_ENTITY_TYPE = 'trx_clinic_visits';

    public const ACTION_EFFECTIVE_BRANCH_WRITE_REFUSED = 'DOCTOR_EFFECTIVE_BRANCH_WRITE_REFUSED';

    /**
     * Rule 243 §2.13 (PR A4, review MEDIUM-1) — with the doctor encounter scope
     * ON an examination in progress only follows its own doctor.
     */
    public const IN_PROGRESS_MOVE_REFUSED = 'Pemeriksaan sedang berlangsung. Dokter pemeriksa harus pindah ruangan terlebih dahulu (online di ruangan tujuan), baru pasien dapat dipindahkan.';

    /*
     * AUDIT-RME-CLINIC-VISIT-BRANCH-AUTHORITY-1 (rule 199) — THE ACTOR CONTRACT.
     *
     * Every decision in this service that depends on WHO is asking takes that
     * person as an explicit, non-nullable `User $actor` and judges the
     * PERSISTED row through {@see ClinicVisitActorGuard} — never Auth::user(),
     * never the session, never BranchContext. A null actor is a TypeError at
     * the boundary. The ability checked is the one the HTTP controller already
     * checks for the same operation, so no legitimate request changes outcome;
     * what changes is that a non-HTTP caller (command, job, another service) can
     * no longer inherit whoever happens to be logged in — or, with nobody logged
     * in, every RME branch (`RmeWorkingBranchScope::branchIdsFor(null)`), which
     * is how the list scope failed OPEN on the base.
     *
     * The single actorless path is the cashier-owned `cashier_pending ->
     * completed` transition, reached only from RmePaymentService under its own
     * explicit billing actor (rule 197) and guarded here by its status
     * precondition. See transitionStatus().
     */
    public function __construct(
        private readonly ClinicVisitRepositoryInterface $visits,
        private readonly ClinicVisitActorGuard $actors,
        private readonly ClinicVisitRegistrationGuard $registration,
        private readonly PatientService $patients,
        private readonly BranchService $branches,
        private readonly UserOnlineContextService $onlineContext,
        private readonly DoctorPatientScopeService $doctorScope,
        private readonly DoctorRoomScopeService $doctorRoomScope,
        private readonly PatientDoctorAssignmentService $patientDoctorAssignments,
        private readonly RmeWorkingBranchScope $workingBranchScope,
        private readonly ClinicalClock $clock,
        // FEATURE-PATIENT-DUPLICATE-RESOLUTION-MERGE-1
        private readonly PatientMergeGuard $mergeGuard,
        // RME-PREVISIT-CONSENT-GATE-1 PR-C — the pre-visit General Consent gate
        private readonly RegistrationConsentGate $consentGate,
        private readonly RmeRegistrationConsentService $registrationConsents,
    ) {}

    /** RME-PREVISIT-CONSENT-GATE-1 PR-C — a new patient is created first, then signs, then registers (68jl §5). */
    public const MESSAGE_GATE_NEW_PATIENT = 'Pasien baru harus disimpan sebagai data pasien terlebih dahulu dan menandatangani Persetujuan Umum sebelum kunjungan dapat didaftarkan.';

    /**
     * Daftar Kunjungan RME lists visits across the operational "Cabang RME" set
     * (active RME-enabled branches), NOT a single BranchContext fallback branch.
     * MAIN is excluded because it is not RME-enabled. An optional `branch_id`
     * filter narrows the scope to a single RME branch; any value outside the
     * RME set is ignored and the full RME scope is used (Sprint 23 Phase 23.9.3).
     */
    public function paginate(User $actor, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $viewer = $this->actors->resolveViewer($actor);

        return $this->visits->paginateForBranches(
            $this->branchScopeFor($viewer, $filters['branch_id'] ?? null),
            $filters,
            $perPage,
            $this->doctorVisitScope($viewer),
        );
    }

    /**
     * Resolve the branch IDs a visit list / count should be scoped to.
     *
     * FIX-CLINIC-OPS-BRANCH-CONTEXT-WA-1 (FIX-04) — delegated to the canonical
     * {@see RmeWorkingBranchScope}. A context-bound operational role (Admin
     * Klinik, Perawat, Kasir) is pinned to its selected working branch and fails
     * closed to an EMPTY scope when it has no valid context; governance roles
     * keep the full active RME-enabled set. The optional `branch_id` filter may
     * only NARROW the authorised scope, never widen it, so a crafted
     * `?branch_id=` can never reach another branch. Every visit list, queue,
     * worklist and count widget funnels through here, so the scope also covers
     * aggregates and exports.
     *
     * AUDIT-RME-CLINIC-VISIT-BRANCH-AUTHORITY-1 — public, so a caller that
     * aggregates visit-domain data itself (the RME dashboard, the visit-list
     * medical-record widgets) asks THIS method rather than re-deriving branch
     * scope from `rmeEnabledIds()`. An actor that cannot read the visit domain
     * gets an EMPTY scope, never the whole estate.
     *
     * @return array<int, int>
     */
    public function scopedBranchIdsFor(User $actor, ?int $branchFilter = null): array
    {
        return $this->branchScopeFor($this->actors->resolveViewer($actor), $branchFilter);
    }

    /**
     * @return array<int, int>
     */
    private function branchScopeFor(?User $viewer, ?int $branchFilter): array
    {
        return $viewer === null ? [] : $this->workingBranchScope->resolve($viewer, $branchFilter);
    }

    /**
     * FIX-CLINIC-OPS-BRANCH-CONTEXT-WA-1 (FIX-06) — Daftar Kunjungan defaults to
     * the clinic's own calendar day. Historical visits stay reachable, but only
     * when the user explicitly touches a date filter. "Explicit" means the
     * request actually carries one of the date keys — clearing the field (an
     * empty submitted value) is itself an explicit request for the full history.
     *
     * The clinical day comes from {@see ClinicalClock} (Asia/Makassar), never
     * from a raw UTC now().
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function applyVisitIndexDateDefault(array $filters, bool $hasExplicitDateFilter): array
    {
        $filters['defaulted_to_today'] = false;

        if ($hasExplicitDateFilter) {
            return $filters;
        }

        $filters['visit_date'] = $this->clock->todayString();
        $filters['defaulted_to_today'] = true;

        return $filters;
    }

    /**
     * The RME branches this user may actually choose between — used for the
     * branch filter selector so a context-bound role is never offered a branch
     * it cannot read.
     *
     * DOCTOR-ACCESS-SINGLE-SESSION-BRANCH-LOCK-1 (open item V3) — resolved
     * through `operationalBranchIdsFor()`, NOT `branchIdsFor()`. The lists behind
     * this selector already narrow to a locked doctor's effective branch, so
     * offering the other RME branches here offered a choice that did nothing:
     * pick one and `narrow()` discards it and returns the locked branch's data
     * anyway. Never a boundary hole, but exactly the kind of UI that teaches an
     * operator the lock is unreliable. This call site NARROWS only — the
     * operational method is an intersection with the legacy answer — so it can
     * never offer a branch the pre-sprint rules withheld.
     *
     * @return Collection<int, Branch>
     */
    public function selectableRmeBranches(User $actor): Collection
    {
        $viewer = $this->actors->resolveViewer($actor);

        if ($viewer === null) {
            return new Collection;
        }

        $allowed = $this->workingBranchScope->operationalBranchIdsFor($viewer);

        return $this->branches->listRmeEnabled()
            ->filter(fn (Branch $branch) => in_array((int) $branch->id, $allowed, true))
            ->values();
    }

    /**
     * Doctor/Perawat treatment room worklist: room-assigned, non-terminal visits
     * across the active RME-enabled branch set (optionally narrowed to one RME
     * branch). Never falls back to a single BranchContext branch.
     */
    public function roomWorklist(User $actor, array $filters = [], int $perPage = 20): LengthAwarePaginator
    {
        $viewer = $this->actors->resolveViewer($actor);

        return $this->visits->worklistForBranches(
            $this->branchScopeFor($viewer, $filters['branch_id'] ?? null),
            $filters,
            $perPage,
            $this->doctorVisitScope($viewer),
        );
    }

    /**
     * Sprint 58.7 — Antrian Pasien. Registered-patient queue: active (non-terminal)
     * visits across the active RME-enabled branch set (optionally narrowed to one
     * RME branch), including both room-assigned and not-yet-assigned visits. Never
     * falls back to a single BranchContext branch.
     */
    public function registeredQueue(User $actor, array $filters = [], int $perPage = 20): LengthAwarePaginator
    {
        $viewer = $this->actors->resolveViewer($actor);

        return $this->visits->queueForBranches(
            $this->branchScopeFor($viewer, $filters['branch_id'] ?? null),
            $filters,
            $perPage,
            $this->doctorVisitScope($viewer),
        );
    }

    /**
     * Active treatment rooms for the active RME-enabled branch set, grouped by
     * branch_id, for the queue's per-row room assignment selector.
     *
     * @return Collection<int, Collection<int, ClinicRoom>>
     */
    public function activeRoomsByRmeBranch(): Collection
    {
        return ClinicRoom::query()
            ->whereIn('branch_id', $this->branches->rmeEnabledIds())
            ->where('status', ClinicRoom::STATUS_ACTIVE)
            ->orderBy('name')
            ->get()
            ->groupBy('branch_id');
    }

    /**
     * Active treatment rooms for a single branch, used by the visit detail page
     * room-assignment selector. Scoped strictly to the visit's own branch so a
     * room from another branch (or MAIN) can never be offered.
     *
     * @return Collection<int, ClinicRoom>
     */
    public function activeRoomsForBranch(int $branchId): Collection
    {
        return ClinicRoom::query()
            ->where('branch_id', $branchId)
            ->where('status', ClinicRoom::STATUS_ACTIVE)
            ->orderBy('name')
            ->get();
    }

    /**
     * Assign a treatment room to a visit. The room must be active and belong to
     * the same branch as the visit — rooms from other branches are rejected.
     *
     * AUDIT-RME-CLINIC-VISIT-BRANCH-AUTHORITY-1 — the explicit actor must hold
     * `update` on this visit (the ability the controller checks), and is the one
     * recorded as `assigned_by` on the automatic doctor assignment.
     */
    public function assignRoom(ClinicVisit $visit, int $roomId, User $actor): ClinicVisit
    {
        $account = $this->assertVisitActor($actor, 'update', $visit);

        // Hotfix Sprint 60.8 — room assignment is a queue-stage action. A visit
        // that has already been completed or cancelled is past the workflow and
        // its room must not be reassigned.
        if ($visit->isTerminal()) {
            throw ValidationException::withMessages([
                'clinic_room_id' => 'Kunjungan yang sudah selesai atau dibatalkan tidak dapat diubah ruangannya.',
            ]);
        }

        $room = ClinicRoom::query()->find($roomId);

        if ($room === null || $room->status !== ClinicRoom::STATUS_ACTIVE) {
            throw ValidationException::withMessages([
                'clinic_room_id' => 'Ruangan tidak ditemukan atau tidak aktif.',
            ]);
        }

        if ((int) $room->branch_id !== (int) $visit->branch_id) {
            throw ValidationException::withMessages([
                'clinic_room_id' => 'Ruangan harus berasal dari cabang yang sama dengan kunjungan.',
            ]);
        }

        // Rule 243 §2.13 (PR A4) — read once, through the single authority that
        // reads the encounter-scope switch (CG-08).
        $encounterScope = $this->doctorScope->encounterScopeEnabled();

        // With the flag ON the refusal of an empty (or ambiguous) destination
        // waits for the locked row: an in-progress visit is then refused with
        // the in-progress message below (review MEDIUM-1), any other status with
        // exactly this refusal. With the flag OFF it is raised here, as before.
        $noDoctorInRoom = null;

        try {
            $doctorId = $this->onlineContext->resolveDoctorIdForRoom((int) $visit->branch_id, $room->id);
        } catch (ValidationException $refused) {
            if (! $encounterScope) {
                throw $refused;
            }

            $doctorId = null;
            $noDoctorInRoom = $refused;
        }

        return DB::transaction(function () use ($visit, $room, $doctorId, $account, $encounterScope, $noDoctorInRoom) {
            // CW5-01 — the terminal check above read the caller's copy; a cancel
            // committed in the meantime must not receive a room, a doctor and a
            // patient–doctor assignment. Decide again on the locked row.
            $locked = $this->visits->lockForStatusDecision((int) $visit->getKey());

            if ($locked === null || $locked->isTerminal()) {
                throw ValidationException::withMessages([
                    'clinic_room_id' => 'Kunjungan yang sudah selesai atau dibatalkan tidak dapat diubah ruangannya.',
                ]);
            }

            // DMS-RME-REVISION-PROGRAM-8C (OD-5-3, rule 228) — once the
            // examination is finished (cashier_pending) the doctor who examined
            // the patient stays the visit's doctor: moving the visit to another
            // room only moves the room. Rewriting it here moved doctor-performance
            // and income attribution, and the printed identity, to whoever was
            // online in the new room (or to nobody).
            //
            // DMS-RME-COMPREHENSIVE-CLOSURE-1 memo M2.1/M2.2 (rule 243 §2.13, PR A4;
            // owner default 2, rule 228 §4 extended; review MEDIUM-1) — with the
            // doctor encounter scope ON, an examination already STARTED
            // (in_progress) keeps its doctor, and the visit can only FOLLOW that
            // doctor: only the visit's own doctor may write on it, and rule 138
            // binds an active visit to the room the doctor is online in. Moved
            // into another doctor's room (or an empty one) it would sit there as
            // the first doctor's encounter that neither doctor may author. So the
            // move is refused unless the destination's online doctor IS the
            // visit's doctor (the doctor moves first, then the patient). Decided
            // here, on the locked row, so it binds every caller, Super Admin
            // included (CG-06). With the flag OFF an in_progress visit changes
            // doctor exactly as before.
            if ($encounterScope
                && $locked->status === ClinicVisit::STATUS_IN_PROGRESS
                && ($locked->doctor_id === null || $doctorId !== (int) $locked->doctor_id)) {
                throw ValidationException::withMessages([
                    'clinic_room_id' => self::IN_PROGRESS_MOVE_REFUSED,
                ]);
            }

            if ($noDoctorInRoom !== null) {
                throw $noDoctorInRoom;
            }

            $roomOnly = ! in_array($locked->status, ClinicVisit::PRE_EXAM_STATUSES, true)
                || ($encounterScope && $locked->status === ClinicVisit::STATUS_IN_PROGRESS);
            $formerDoctorId = $locked->doctor_id === null ? null : (int) $locked->doctor_id;
            $doctorSwap = ! $roomOnly && $formerDoctorId !== null && $formerDoctorId !== $doctorId;

            // Review INFO-1 — two moves swapping doctors between two visits of one
            // patient would each lock one doctor's row and wait for the other's
            // (40P01). Both rows are locked first, in doctor_id order.
            if ($encounterScope && $doctorSwap) {
                $this->patientDoctorAssignments->lockActiveRowsInDoctorOrder((int) $locked->patient_id, [$formerDoctorId, (int) $doctorId]);
            }

            $updated = $this->visits->update($visit, $roomOnly
                ? ['clinic_room_id' => $room->id]
                : ['clinic_room_id' => $room->id, 'doctor_id' => $doctorId]);

            if ($doctorId !== null && ! $roomOnly) {
                $this->patientDoctorAssignments->ensureAssignedFromVisit($updated->fresh(), $account);
            }

            // Rule 243 §2.13 — the former doctor's automatic assignment is ended
            // with the doctor change, in this transaction (flag ON only).
            if ($encounterScope && $doctorSwap) {
                $this->patientDoctorAssignments->revokeStaleAutoVisit(
                    $locked,
                    $formerDoctorId,
                    PatientDoctorAssignment::END_REASON_VISIT_DOCTOR_CHANGED,
                    $account,
                    $doctorId,
                );
            }

            return $updated;
        });
    }

    /**
     * AUDIT-RME-CLINIC-VISIT-BRANCH-AUTHORITY-1 — `find(int $id)` was removed
     * here. It read BranchContext (the ambient session) to pick the branch and
     * had ZERO callers anywhere in app/, routes/, resources/ or tests/; rule 198
     * removed the identical `RmeInvoiceService::findInBranch()` for the same
     * reason. A visit is reached through route model binding + ClinicVisitPolicy.
     *
     * The explicit actor must be able to register visits AND be working the
     * branch the visit lands in (the server-side twin of the FormRequest pin),
     * and is the one recorded as `created_by`.
     *
     * Rule 244 §5.3 — `$data` may carry a new patient's values and no-phone
     * note: never in a logged stack trace (`#[\SensitiveParameter]`).
     */
    public function create(#[\SensitiveParameter] array $data, User $actor): ClinicVisit
    {
        $registrar = $this->actors->resolveRegistrar($actor);

        if ($registrar === null) {
            throw new AuthorizationException('Akun ini tidak berwenang mendaftarkan kunjungan RME.');
        }

        // RME-PREVISIT-CONSENT-GATE-1 PR-C (68jl §4.3, 68jn C, 68jo AM-1) — the
        // pre-visit General Consent gate. The request may only NAME a consent;
        // everything about it is re-derived under its row lock below. The
        // effective rule is read once, from the one authority, and consults no
        // role: Super Admin is bound like everyone else.
        $consentId = $data['registration_consent_id'] ?? null;
        unset($data['registration_consent_id']);

        // Branch is resolved BEFORE the gate so SPN4 can be enforced while other
        // branches keep pre-activation behaviour. resolveBranchId stays outside
        // the transaction (V2 audit trail).
        $branchId = $this->resolveBranchId($data, $registrar);

        // AM-1 — the Owner stop state refuses EVERY registration at this branch.
        if ($this->consentGate->isSuspendedAt($branchId)) {
            throw ValidationException::withMessages([
                RegistrationConsentDatabaseRefusal::FIELD => RegistrationConsentStatus::SUSPENDED_MESSAGE,
            ]);
        }

        $gateEnforced = $this->consentGate->isEnforcedAt($branchId);

        // Step 1 — no new patient inside a gated registration: the patient row is
        // created first (Master Data), signs, and is then registered. Refused
        // before anything is written.
        if ($gateEnforced && ($data['patient_mode'] ?? 'existing') === 'new') {
            throw ValidationException::withMessages([
                RegistrationConsentDatabaseRefusal::FIELD => self::MESSAGE_GATE_NEW_PATIENT,
            ]);
        }

        if ($gateEnforced && ($consentId === null || $consentId === '')) {
            throw ValidationException::withMessages([
                RegistrationConsentDatabaseRefusal::FIELD => RegistrationConsentStatus::BLOCKED_MESSAGE,
            ]);
        }

        if ($gateEnforced && ($data['visit_type'] ?? ClinicVisit::VISIT_TYPE_NEW) === ClinicVisit::VISIT_TYPE_EMERGENCY) {
            throw ValidationException::withMessages([
                RegistrationConsentDatabaseRefusal::FIELD => RegistrationConsentStatus::BLOCKED_MESSAGE,
            ]);
        }

        // HARDENING-RME-ACTIVE-USER-PATIENT-SELECTION-1 (rule 200) — the
        // selection rules the form applies are re-asserted here, against the
        // explicit registrar, through the ONE shared rule source. Read-only, so
        // a refusal before the transaction writes nothing.
        //
        // A room is NEVER written at registration: it comes only from
        // assignRoom(), where the same-branch / active-room / doctor-from-room
        // rules live (rule 199 §14a, now also for creation).
        unset($data['clinic_room_id']);
        $data = $this->registration->resolveDoctor($registrar, $data, $branchId);

        if (($data['patient_mode'] ?? 'existing') === 'new') {
            // A new-patient registration skips the selectability check, so it
            // must really create the patient: no patient_id rides along, and a
            // new-patient payload that cannot create one is refused rather than
            // falling through to an existing patient (security review, LOW).
            unset($data['patient_id']);

            if (! is_array($data['new_patient'] ?? null)) {
                throw ValidationException::withMessages(['new_patient' => 'Data pasien baru wajib diisi.']);
            }

            // A new patient can never carry a prior visit; refused before the
            // patient row is created.
            $this->registration->assertFollowUpLink($data);
        }

        try {
            return $this->createWithinTransaction($data, $branchId, $registrar, $gateEnforced, $consentId);
        } catch (QueryException $exception) {
            // The database guard (PR-B) or the one-consent-one-visit UNIQUE index
            // caught what the service did not (a race or a bypass): an Indonesian
            // refusal, logged with the SQLSTATE only (68jn C stop condition).
            $refusal = RegistrationConsentDatabaseRefusal::from($exception);

            if ($refusal === null) {
                throw $exception;
            }

            Log::warning('The pre-visit General Consent database guard refused a visit registration.', [
                'sqlstate' => RegistrationConsentDatabaseRefusal::sqlState($exception),
            ]);

            throw $refusal;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createWithinTransaction(#[\SensitiveParameter] array $data, int $branchId, User $registrar, bool $gateEnforced, mixed $consentId): ClinicVisit
    {
        return DB::transaction(function () use ($data, $branchId, $registrar, $gateEnforced, $consentId) {
            // Re-read the branch gate under the transaction so a concurrent
            // activation or SUSPENDED transition cannot be raced by a stale read.
            if ($this->consentGate->isSuspendedAt($branchId)) {
                throw ValidationException::withMessages([
                    RegistrationConsentDatabaseRefusal::FIELD => RegistrationConsentStatus::SUSPENDED_MESSAGE,
                ]);
            }

            $gateEnforced = $this->consentGate->isEnforcedAt($branchId);

            if ($gateEnforced && ($consentId === null || $consentId === '')) {
                throw ValidationException::withMessages([
                    RegistrationConsentDatabaseRefusal::FIELD => RegistrationConsentStatus::BLOCKED_MESSAGE,
                ]);
            }

            $data['branch_id'] = $branchId;

            $isExistingPatient = ($data['patient_mode'] ?? 'existing') !== 'new';

            // FEATURE-PATIENT-DUPLICATE-RESOLUTION-MERGE-1 — no new visit on a
            // merged patient. Re-read under FOR SHARE so a registration racing
            // a merge queues behind the merge's row lock and then sees the
            // committed merged state, instead of landing on the emptied row.
            // For an existing patient it runs BEFORE the selectability check
            // (rule 200), so a merged patient keeps the merge guard's own,
            // more useful message.
            if ($isExistingPatient) {
                $this->mergeGuard->assertNotMergedLocked((int) ($data['patient_id'] ?? 0));
                $this->registration->assertPatientSelectable($registrar, $data);
            }

            $data = $this->resolvePatient($data, $registrar);

            if (! $isExistingPatient) {
                $this->mergeGuard->assertNotMergedLocked((int) $data['patient_id']);
            }

            // The prior visit (OD-1: same patient, any RME branch, any doctor),
            // read FOR SHARE so it cannot be soft-deleted or re-pointed between
            // this check and the insert that references it.
            if ($isExistingPatient) {
                $this->registration->assertFollowUpLink($data, lock: true);
                // DMS-RME-COMPREHENSIVE-CLOSURE-1 (OD-5-5) — no second visit while an
                // examination is in progress, decided on rows read FOR SHARE.
                $this->registration->assertNoExaminationInProgress((int) $data['patient_id'], lock: true);
            }

            unset($data['branch_id']);

            // FIX-CLINIC-OPS-BRANCH-CONTEXT-WA-1 (FIX-06) — visit_date is a
            // clinical calendar date, so it is stamped from the clinic's own
            // calendar (Asia/Makassar), not from a UTC today(). Registering at
            // 00:30 WITA previously recorded YESTERDAY's date, queue number and
            // visit number, and such a visit would then be missing from the
            // "today" list this sprint makes the default.
            $visitDate = Carbon::parse($this->clock->todayString());

            // DMS-RME-REVISION-PROGRAM-7 / R5-2 — number the visit under this
            // branch's numbering lock, held until this registration commits, so
            // a concurrent registration at the same branch reads the numbers
            // only after this visit exists (it used to read the same maximum and
            // answer HTTP 500 on the unique index). Other branches never wait.
            $this->visits->lockVisitSequence($branchId);

            // RME-PREVISIT-CONSENT-GATE-1 PR-C (68jl §4.3 steps 3–5) — the named
            // consent, locked FOR UPDATE and validated against THIS patient, branch
            // and clinical day, before the visit that consumes it is inserted. A
            // consent named while the gate is off is validated the same way: a
            // link, once written, is always a valid one.
            $registrationConsentId = null;

            if ($gateEnforced || ($consentId !== null && $consentId !== '')) {
                $registrationConsentId = (int) $this->registrationConsents
                    ->lockForRegistration($consentId, (int) $data['patient_id'], $branchId, $visitDate->toDateString())
                    ->getKey();
            }

            $queueNumber = $this->visits->nextQueueNumber($branchId, $visitDate);
            $visitNumber = $this->generateUniqueVisitNumber($branchId, $visitDate);

            return $this->visits->create(array_merge($data, [
                'registration_consent_id' => $registrationConsentId,
                'branch_id' => $branchId,
                'visit_date' => $visitDate->toDateString(),
                'queue_number' => $queueNumber,
                'visit_number' => $visitNumber,
                'status' => ClinicVisit::STATUS_REGISTERED,
                'visit_type' => $data['visit_type'] ?? ClinicVisit::VISIT_TYPE_NEW,
                'follow_up_of_visit_id' => $data['follow_up_of_visit_id'] ?? null,
                'created_by' => $registrar->id,
            ]));
        });
    }

    /**
     * Patient visit history scoped to active RME-enabled branches.
     *
     * DMS-RME-COMPREHENSIVE-CLOSURE-1 memo M2.1/M2.2 (rule 243 §2.6, PR A1b) —
     * the explicit-actor pattern (rule 199): a caller that shows the history to
     * a person passes that person as `$viewer`. With `rme.doctor_encounter_scope`
     * ON a doctor viewer then sees only the visits the per-record check admits
     * (DoctorPatientScopeService::doctorCanAccessVisit(), memoised per request),
     * so the history, and the legacy timeline built from it, can never list what
     * the visit page would refuse. With the flag OFF, or without a viewer, the
     * history is unchanged.
     */
    public function patientVisitHistory(int $patientId, ?int $excludeVisitId = null, ?User $viewer = null): Collection
    {
        $history = $this->visits->listForPatient(
            $this->branches->rmeEnabledIds(),
            $patientId,
            $excludeVisitId,
        );

        if ($viewer === null || ! $this->doctorScope->encounterScopeEnabled()) {
            return $history;
        }

        return $history
            ->filter(fn (ClinicVisit $visit) => $this->doctorScope->doctorCanAccessVisit($viewer, $visit))
            ->values();
    }

    /**
     * Previous/next visit for the same patient (chronological), for the
     * prev/next arrows on the prescription and odontogram pages (Sprint 59).
     *
     * DMS-RME-ADJACENT-VISITS-BRANCH-SCOPE-1 (rule 227 §1.8c) — decided per
     * VIEWER. It used to answer over every RME branch for everyone, so a front
     * desk or cashier account working at branch A was shown a link and a title
     * naming the patient's branch-B visit, whose page refuses it (rule 228 §5),
     * and a doctor an ACTIVE visit of another room (rule 138). Now:
     *  - the viewer is judged as its PERSISTED row (rule 199 §C); an unusable
     *    account gets no arrows;
     *  - the anchor is re-asserted with the page's own ability: a viewer who may
     *    not open it gets no arrows, never its own branch's neighbours;
     *  - candidates are read only in the viewer's clinical-document branches
     *    ({@see RmeWorkingBranchScope::clinicalDocumentBranchIdsFor()}, within
     *    the RME set), and each one offered must pass the same page ability, so
     *    the doctor patient and room scopes apply exactly as on the page;
     *  - the NEAREST visit the viewer may open is offered; one it may not open
     *    is skipped and never named, so an arrow reveals nothing the viewer
     *    could not open anyway.
     *
     * `$pageAbility` on `$pageModel` is the ability the target page authorizes
     * (`viewForVisit` on RmePrescription, `create` on Odontogram), asked of the
     * policy, never restated here.
     *
     * @param  class-string  $pageModel
     * @return array{previous: ?ClinicVisit, next: ?ClinicVisit}
     */
    public function adjacentVisits(
        ClinicVisit $visit,
        User $viewer,
        string $pageAbility,
        string $pageModel,
        bool $requireMedicalRecord = false,
    ): array {
        $none = ['previous' => null, 'next' => null];
        $account = $this->actors->resolveUsable($viewer);

        if ($account === null) {
            return $none;
        }

        $mayOpen = fn (ClinicVisit $target): bool => $account->can($pageAbility, [$pageModel, $target]);

        if (! $mayOpen($visit)) {
            return $none;
        }

        $branchIds = array_values(array_intersect(
            $this->workingBranchScope->clinicalDocumentBranchIdsFor($account),
            $this->branches->rmeEnabledIds(),
        ));

        return $this->visits->adjacentVisitsForPatient($branchIds, $visit, $requireMedicalRecord, $mayOpen);
    }

    /**
     * The prior-visit picker on "Kunjungan Baru" (follow-up / Kontrol selection).
     *
     * AUDIT-RME-CLINIC-VISIT-BRANCH-AUTHORITY-1 — this is visit HISTORY, and
     * before this audit it was reachable by anyone who could merely VIEW visits:
     * a Kasir pinned to one branch could read any other branch's patient visit
     * list (number, date, type, doctor, initial treatment, status) by passing a
     * `patient_id`. The picker exists only to serve visit registration, so it
     * now requires exactly the registration boundary: an actor who may register
     * visits AND may select this patient for registration
     * ({@see PatientSelectorSearchService::isSelectable()}, the same scope the
     * submit re-asserts). Anything else is refused.
     *
     * Deliberately NOT narrowed to the registrar's working branch:
     * StoreClinicVisitRequest::validateFollowUpVisit() accepts a prior visit from
     * ANY active RME branch (a patient treated at one branch may return to
     * another for the follow-up), so the picker must be able to show it. Whether
     * cross-branch Kontrol should remain a supported workflow is an owner
     * decision recorded in the audit, not one this method makes.
     *
     * @return array<int, array<string, mixed>>
     */
    public function patientVisitOptions(User $actor, int $patientId, ?int $excludeVisitId = null): array
    {
        $registrar = $this->actors->resolveRegistrar($actor);

        if ($registrar === null || ! app(PatientSelectorSearchService::class)->isSelectable($registrar, $patientId)) {
            throw new AuthorizationException('Riwayat kunjungan pasien ini tidak tersedia untuk akun Anda.');
        }

        // DMS-RME-COMPREHENSIVE-CLOSURE-1 (OD-5-10a) — the picker offers only
        // what the registration guard accepts: never a cancelled visit.
        // Rule 243 §2.6 — a doctor registrar sees only what the encounter scope
        // admits (flag ON); every other registrar, and the flag OFF, unchanged.
        return $this->patientVisitHistory($patientId, $excludeVisitId, $registrar)
            ->reject(fn (ClinicVisit $visit) => $visit->status === ClinicVisit::STATUS_CANCELLED)
            ->map(fn (ClinicVisit $visit) => [
                'id' => $visit->id,
                'visit_number' => $visit->visit_number,
                'visit_date' => $visit->visit_date?->format('d/m/Y'),
                'visit_type' => $visit->visit_type,
                'visit_type_label' => $visit->visitTypeLabel(),
                'doctor_name' => $visit->doctor?->name,
                'initial_treatment' => $visit->initialTreatment?->name,
                'status' => $visit->status,
            ])
            ->values()
            ->all();
    }

    /**
     * Generate a globally unique visit number for the visit date and branch.
     *
     * Format:
     *   VIS-{BRANCHCODE}-{YYYYMMDD}-{NNN}
     *
     * Queue numbers remain branch/date scoped, while visit_number has a global
     * unique constraint. Including the branch code prevents cross-branch
     * collisions such as multiple branches generating VIS-YYYYMMDD-001.
     */
    private function generateUniqueVisitNumber(int $branchId, Carbon $visitDate): string
    {
        $branchCode = $this->resolveVisitBranchCode($branchId);
        $prefix = 'VIS-'.$branchCode.'-'.$visitDate->format('Ymd').'-';

        // Read under lockVisitSequence() (taken by create()), never FOR UPDATE:
        // a row lock here serialised nothing on the day's first registration
        // and held every same-day visit row of the branch until commit.
        // withTrashed(): the unique index on visit_number still holds a
        // soft-deleted visit's number, so the MAX must see it too.
        $maxSequence = ClinicVisit::withTrashed()
            ->where('visit_number', 'like', $prefix.'%')
            ->pluck('visit_number')
            ->map(function (string $visitNumber) use ($prefix): int {
                $suffix = str_replace($prefix, '', $visitNumber);

                return ctype_digit($suffix) ? (int) $suffix : 0;
            })
            ->max() ?? 0;

        $sequence = $maxSequence + 1;

        do {
            $candidate = $prefix.str_pad((string) $sequence, 3, '0', STR_PAD_LEFT);
            $sequence++;
        } while (ClinicVisit::withTrashed()->where('visit_number', $candidate)->exists());

        return $candidate;
    }

    /**
     * Resolve a safe branch code for visit_number.
     *
     * Prefer explicit code fields when available. If the branch table does not
     * have a code column yet, fall back to the branch name, then BR{id}.
     */
    private function resolveVisitBranchCode(int $branchId): string
    {
        $branch = Branch::query()->find($branchId);

        $rawCode = $branch?->code
            ?? $branch?->branch_code
            ?? $branch?->slug
            ?? $branch?->name
            ?? 'BR'.$branchId;

        $code = preg_replace('/[^A-Z0-9]/', '', Str::upper((string) $rawCode));

        if ($code === null || $code === '') {
            $code = 'BR'.$branchId;
        }

        return Str::limit($code, 8, '');
    }

    /**
     * Resolve the branch the visit belongs to ("Klinik" = "Cabang RME").
     *
     * Precedence:
     *   1. New-patient mode: the branch chosen for the new patient, so the
     *      patient and the visit always share one RME branch.
     *   2. Existing-patient mode: an explicitly selected RME branch.
     *
     * Never falls back to BranchContext/MAIN — RME visits must belong to an
     * active RME-enabled branch (Sprint 23 Phase 23.10 hardening).
     *
     * DOCTOR-ACCESS-SINGLE-SESSION-BRANCH-LOCK-1 — THE WRITE CHOKEPOINT.
     * Narrowing what a locked doctor SEES does not constrain what they WRITE.
     * Both branch inputs converge here — the existing-patient `branch_id` and
     * the new-patient `new_patient.branch_id` — so without this assertion a
     * locked doctor could POST a forged branch and create a visit, and in
     * new-patient mode a PATIENT, at any active RME branch. The assertion is
     * placed after the RME-branch check so the two refusals stay distinct: a
     * non-RME branch is a bad request, a wrong RME branch is a lock refusal.
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveBranchId(#[\SensitiveParameter] array $data, User $registrar): int
    {
        $branchId = null;

        if (($data['patient_mode'] ?? 'existing') === 'new') {
            $branchId = $data['new_patient']['branch_id'] ?? null;
        } else {
            $branchId = $data['branch_id'] ?? null;
        }

        if (! $branchId) {
            throw ValidationException::withMessages([
                'branch_id' => 'Cabang RME wajib dipilih untuk kunjungan RME.',
            ]);
        }

        $branchId = (int) $branchId;

        if (! in_array($branchId, $this->branches->rmeEnabledIds(), true)) {
            throw ValidationException::withMessages([
                'branch_id' => 'Klinik/Cabang yang dipilih harus cabang RME aktif.',
            ]);
        }

        // AUDIT-RME-CLINIC-VISIT-BRANCH-AUTHORITY-1 — the server-side twin of
        // StoreClinicVisitRequest's branch pin. Over HTTP a context-bound
        // registrar's branch_id is overwritten with its working branch before it
        // gets here, so this never refuses a legitimate request; it stops a
        // non-HTTP caller registering a visit at a branch the actor is not
        // working. The canonical per-record answer is reused, not restated.
        if (! $this->workingBranchScope->allows($registrar, $branchId)) {
            throw new AuthorizationException('Kunjungan hanya dapat didaftarkan di cabang tempat Anda bertugas.');
        }

        $this->assertWithinDoctorEffectiveBranch($branchId, $registrar);

        return $branchId;
    }

    /**
     * DOCTOR-ACCESS-SINGLE-SESSION-BRANCH-LOCK-1 — refuse a visit written
     * outside a locked doctor's effective branch.
     *
     * ONE question, to the ONE authority, and null is an answer rather than an
     * error: a null user, a non-doctor, a governance account, an unlinked
     * doctor, an UNSET doctor and a doctor whose locked branch has been retired
     * all resolve to null and write exactly as they did before this sprint
     * (owner decision O1). Only HOME and an active COVER refuse anything.
     *
     * Resolved through the container rather than the constructor: this service
     * is constructed on paths where the branch-lock module has no business
     * being touched, the resolver is a no-op read behind two feature flags, and
     * a tenth constructor dependency would be paid by every caller.
     *
     * IT AUDITS THE REFUSAL, ONCE PER ATTEMPT (open item V2). The resolver's own
     * docblock promises exactly this, and until now the promise was false: the
     * refusal happened silently, so a locked doctor posting another branch's id
     * left no trail whatsoever. A locked doctor submitting a branch they are not
     * committed to is a security-relevant event, and it belongs in
     * `sys_audit_logs` next to the lock decision that created the constraint.
     *
     * The audit write is reached only on the refusal path, so a legitimate visit
     * pays nothing. It is deliberately NOT in the resolver, which runs on every
     * protected request and must stay pure.
     */
    private function assertWithinDoctorEffectiveBranch(int $branchId, User $registrar): void
    {
        $effectiveBranchId = app(DoctorEffectiveBranchResolver::class)->branchIdFor($registrar);

        if ($effectiveBranchId === null || $effectiveBranchId === $branchId) {
            return;
        }

        $this->auditEffectiveBranchWriteRefusal($effectiveBranchId, $branchId, $registrar);

        // Names the branch the doctor is already committed to — their own
        // locked branch, not a leak — and says what to do about it, in the
        // voice of DailyBranchContextService::lockedMessage().
        $branchName = $this->branches->find($effectiveBranchId)?->name
            ?? 'cabang yang terkunci untuk Anda';

        throw ValidationException::withMessages([
            'branch_id' => 'Cabang klinis Anda terkunci di '.$branchName.'. '
                .'Kunjungan hanya dapat dibuat untuk cabang tersebut. '
                .'Ajukan perpindahan cabang atau cover sementara untuk mendapatkan '
                .'persetujuan Super Admin atau Supervisor RME.',
        ]);
    }

    /**
     * The trail for a refused out-of-lock visit write (open item V2).
     *
     * IDS AND REASON CODES ONLY. No patient name, no RM number, no KTP/NIK, no
     * complaint, no clinical field and no device or session identifier — the two
     * branch ids and the acting user are the whole story, and every one of them
     * is already visible to anyone who can read the lock decision itself. The
     * payload deliberately carries NOTHING from `$data`, so a future field added
     * to the registration form cannot leak through here.
     *
     * `AuditLogService` is resolved from the container for the same reason the
     * resolver above is: this is a refusal-only path and must not add a
     * constructor dependency paid by every caller of this service.
     *
     * Audit failure must never become the reason a refusal turns into a 500 — the
     * refusal itself is the security outcome and it is delivered by the caller's
     * ValidationException regardless.
     */
    private function auditEffectiveBranchWriteRefusal(int $effectiveBranchId, int $attemptedBranchId, User $registrar): void
    {
        try {
            // The explicit actor is passed as the audit actor too:
            // AuditLogService falls back to auth()->user() for a NULL actor, so
            // omitting it would leave `performed_by` ambient.
            app(AuditLogService::class)->log(
                self::AUDIT_ENTITY_TYPE,
                null,
                self::ACTION_EFFECTIVE_BRANCH_WRITE_REFUSED,
                null,
                [
                    'user_id' => (int) $registrar->id,
                    'effective_branch_id' => $effectiveBranchId,
                    'attempted_branch_id' => $attemptedBranchId,
                    'reason' => 'branch_outside_doctor_effective_branch',
                    'surface' => 'clinic_visit_create',
                ],
                $registrar,
            );
        } catch (\Throwable) {
            // Intentionally swallowed. See the docblock.
        }
    }

    /**
     * Resolve the visit's patient_id. In "new" mode a patient is created first
     * with the finalized RM number, then the visit is attached to it. In
     * "existing" mode the supplied patient_id is used unchanged. The transient
     * registration keys are stripped before the visit is persisted.
     *
     * Memo M4.2 (rule 244 §5) — the core fields validated by the shared builder
     * (place of birth included) are passed on, and so is a no-phone exception,
     * which PatientService re-asserts against the registrar. The registrar is
     * NOT the branch-scope actor there: the branch was already pinned and
     * re-asserted for it by resolveBranchId().
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function resolvePatient(#[\SensitiveParameter] array $data, User $registrar): array
    {
        $mode = $data['patient_mode'] ?? 'existing';
        $newPatient = $data['new_patient'] ?? null;

        unset($data['patient_mode'], $data['new_patient']);

        if ($mode === 'new' && is_array($newPatient)) {
            $patient = $this->patients->create([
                // RME patients are branch-scoped, not clinic-scoped. clinic_id is
                // intentionally left null (legacy column, now nullable).
                'clinic_id' => $data['clinic_id'] ?? null,
                'doctor_id' => $data['doctor_id'],
                'branch_id' => $newPatient['branch_id'] ?? $data['branch_id'] ?? null,
                'registered_at' => $newPatient['registered_at'] ?? null,
                'manual_rm_number' => $newPatient['manual_rm_number'] ?? null,
                'name' => $newPatient['name'] ?? null,
                'gender' => $newPatient['gender'] ?? null,
                'place_of_birth' => $newPatient['place_of_birth'] ?? null,
                'date_of_birth' => $newPatient['date_of_birth'] ?? null,
                'phone' => $newPatient['phone'] ?? null,
                'whatsapp_number' => $newPatient['whatsapp_number'] ?? null,
                'ktp_number' => $newPatient['ktp_number'] ?? null,
                'email' => $newPatient['email'] ?? null,
                'occupation' => $newPatient['occupation'] ?? null,
                'address' => $newPatient['address'] ?? null,
                'is_active' => true,
                'no_phone_reason_code' => $newPatient['no_phone_reason_code'] ?? null,
                'no_phone_reason_note' => $newPatient['no_phone_reason_note'] ?? null,
            ], null, $registrar);

            $data['patient_id'] = $patient->id;
        }

        return $data;
    }

    /**
     * The only fields the visit edit may change — exactly what
     * UpdateClinicVisitRequest accepts.
     *
     * HARDENING-RME-ACTIVE-USER-PATIENT-SELECTION-1 (rule 200) — an ALLOW-list,
     * replacing rule 199's strip-list. Status moves only through
     * transitionStatus(); room and doctor only through assignRoom(); and the
     * patient, the prior-visit link, the branch, the visit type and the
     * numbering are fixed at registration, where their selection rules are
     * enforced. A strip-list left those identity columns writable by any
     * non-HTTP caller (re-pointing a visit to another patient, or linking it to
     * another patient's history); an allow-list cannot grow a hole when a column
     * is added.
     */
    public const EDITABLE_FIELDS = ['chief_complaint', 'initial_treatment_id', 'initial_service_note'];

    public function update(ClinicVisit $visit, array $data, User $actor): ClinicVisit
    {
        $this->assertVisitActor($actor, 'update', $visit);

        $data = array_intersect_key($data, array_flip(self::EDITABLE_FIELDS));

        return DB::transaction(fn () => $this->visits->update($visit, $data));
    }

    public function visitsTodayCount(User $actor, ?int $branchId = null): int
    {
        return $this->visits->countTodayByBranches(
            $this->scopedBranchIdsFor($actor, $branchId),
            // FIX-06 — the clinic's own calendar day, not a UTC now().
            $this->clock->todayString(),
        );
    }

    public function waitingCount(User $actor, ?int $branchId = null): int
    {
        return $this->visits->countByBranchesStatus(
            $this->scopedBranchIdsFor($actor, $branchId),
            ClinicVisit::STATUS_WAITING,
        );
    }

    public function inProgressCount(User $actor, ?int $branchId = null): int
    {
        return $this->visits->countByBranchesStatus(
            $this->scopedBranchIdsFor($actor, $branchId),
            ClinicVisit::STATUS_IN_PROGRESS,
        );
    }

    /**
     * AUDIT-RME-CLINIC-VISIT-BRANCH-AUTHORITY-1 — every transition except the
     * cashier-owned completion is an act BY someone, and that someone is the
     * explicit `$actor`, re-read and asked the same policy abilities the
     * controller asks (`transition`, plus `completeExamination` for "Selesai
     * Pemeriksaan").
     *
     * The base read Auth::user() and SKIPPED the check entirely when it was
     * null ("system callers are not affected"). No system caller ever reached
     * those transitions — the only non-HTTP caller is RmePaymentService, and it
     * only ever asks for `completed` — so the skip protected nothing and left a
     * non-HTTP path able to close an examination for nobody. A null actor now
     * refuses every transition except `completed`, which stays actorless: it is
     * reachable only from `cashier_pending` (asserted below) and only from the
     * payment service, under that service's own explicit billing actor (rule
     * 197). Refusals stay ValidationExceptions on `status`, as before, so a web
     * request is redirected with a message rather than turned into a 500.
     */
    public function transitionStatus(ClinicVisit $visit, string $newStatus, ?User $actor = null): ClinicVisit
    {
        // Sprint 62.1 — Doctor → Cashier completion gate. A visit may only become
        // `completed` ("Selesai Visit") from `cashier_pending`, i.e. after the
        // cashier has settled the invoice (RmePaymentService is the only caller
        // that reaches this from cashier_pending). The doctor/front office can
        // never skip the cashier and mark a visit fully completed.
        if ($newStatus === ClinicVisit::STATUS_COMPLETED
            && $visit->status !== ClinicVisit::STATUS_CASHIER_PENDING) {
            throw ValidationException::withMessages([
                'status' => 'Visit belum dapat diselesaikan total karena pembayaran belum selesai.',
            ]);
        }

        $account = null;

        if ($newStatus !== ClinicVisit::STATUS_COMPLETED) {
            $account = $actor === null ? null : $this->actors->resolveForVisit($actor, 'transition', $visit);

            if ($account === null) {
                throw ValidationException::withMessages([
                    'status' => 'Perubahan status kunjungan memerlukan pengguna yang berwenang atas kunjungan ini.',
                ]);
            }
        }

        // FIX-CLINIC-OPS-BRANCH-CONTEXT-WA-1 (FIX-05) — "Selesai Pemeriksaan" is a
        // clinical act. Enforced here as well as at the route, so a non-HTTP
        // caller (command, job, another service) cannot close an examination on
        // behalf of a user who may not. Since AUDIT-RME-CLINIC-VISIT-BRANCH-
        // AUTHORITY-1 the actor is the explicit one resolved above — a null actor
        // has already been refused — and the cashier-owned `completed`
        // transition is untouched.
        // DMS-RME-REVISION-PROGRAM-8C (OD-5-2, rule 228) — "Mulai Pemeriksaan"
        // opens the clinical encounter, so it is a clinical act enforced here as
        // well as at the route. The front desk keeps cancel (no-show).
        if ($newStatus === ClinicVisit::STATUS_IN_PROGRESS && $account->cannot('startExamination', $visit)) {
            throw ValidationException::withMessages([
                'status' => 'Anda tidak berwenang memulai pemeriksaan. Tindakan ini dilakukan oleh tenaga klinis.',
            ]);
        }

        if ($newStatus === ClinicVisit::STATUS_CASHIER_PENDING) {
            if ($account->cannot('completeExamination', $visit)) {
                throw ValidationException::withMessages([
                    'status' => 'Anda tidak berwenang menyelesaikan pemeriksaan. Tindakan ini dilakukan oleh dokter.',
                ]);
            }

            /*
             * CORRECTIVE-03 — a consent is a PREREQUISITE of finishing the
             * examination, not merely of writing the record.
             *
             * Without this the workflow has an unrecoverable state. Consent is
             * signable only while the visit is `in_progress` (CORRECTIVE-01), so
             * an unsigned visit pushed to `cashier_pending` can never be consented
             * afterwards — the record can never be written, and the treatment
             * still arrives at the cashier as a bill. Refusing here keeps the
             * visit exactly where the missing signature can still be obtained.
             *
             * Enforced in the service rather than only the controller so a
             * command, job or another service cannot close an examination the
             * patient never agreed to. The cashier-owned `completed` transition is
             * untouched: it is reached from `cashier_pending`, which by this rule
             * already had a consent.
             */
            // DMS memo M1.1–M1.3 PR2 (rule 241 §2) — the EXECUTED consent: the
            // patient's signature and the treating doctor's countersignature.
            app(RmeVisitConsentService::class)->assertExecutedConsentForFinish($visit);
        }

        $allowed = ClinicVisit::VALID_TRANSITIONS[$visit->status] ?? [];

        if (! in_array($newStatus, $allowed, true)) {
            throw ValidationException::withMessages([
                'status' => "Transisi status dari '{$visit->status}' ke '{$newStatus}' tidak diizinkan.",
            ]);
        }

        // Rule 243 §2.13 (PR A4) — read once, through the single authority (CG-08).
        $encounterScope = $this->doctorScope->encounterScopeEnabled();

        return DB::transaction(function () use ($visit, $newStatus, $account, $encounterScope) {
            // DMS-RME-REVISION-PROGRAM-5 (CW5-01) — the checks above read the copy
            // the caller loaded, which a concurrent request may already have moved
            // on (a cancel racing "Selesai Pemeriksaan", a start racing a cancel).
            // An unconditional UPDATE from that copy let the last commit win: a
            // cancelled visit came back billable, or a visit at the cashier became
            // cancelled — an edge the map does not have. The decision is therefore
            // repeated on the LOCKED row, and the write goes to that row.
            $locked = $this->visits->lockForStatusDecision((int) $visit->getKey());

            if ($locked === null) {
                throw ValidationException::withMessages([
                    'status' => 'Kunjungan tidak ditemukan.',
                ]);
            }

            $this->assertTransitionAllowedOnLockedRow($locked, $newStatus);

            // DMS-RME-COMPREHENSIVE-CLOSURE-1 (OD-5-5) — never two examinations in
            // progress for one patient: "Mulai Pemeriksaan" is refused while another
            // visit of the patient is in progress, decided under the patient's
            // encounter lock taken after this visit's row lock (rule 223 §6).
            if ($newStatus === ClinicVisit::STATUS_IN_PROGRESS) {
                $this->registration->assertNoOtherExaminationInProgress($locked);

                // RME-PREVISIT-CONSENT-GATE-1 PR-C (68jl §4.3, OD-PVC-7, 68jo S1) —
                // while the gate binds, "Mulai Pemeriksaan" needs a LINKED,
                // unvoided, hash-verifying General Consent; a visit registered
                // before the gate (NULL link) is refused. Never a date check. The
                // consent is read after the visit and encounter locks (the same
                // order as registration and void), and no role is consulted.
                if ($this->consentGate->bindsExaminationAt((int) $locked->branch_id)) {
                    $this->registrationConsents->assertValidForExamination($locked);
                }
            }

            // 68jn A — a visit whose General Consent was voided is cancelled only
            // when it holds no clinical or financial artefact (fail closed on an
            // unknown referencing table). Visits without a link are unchanged.
            if ($newStatus === ClinicVisit::STATUS_CANCELLED) {
                $this->registrationConsents->assertCancellable($locked);
            }

            $timestamps = [];

            if ($newStatus === ClinicVisit::STATUS_WAITING && $locked->check_in_at === null) {
                $timestamps['check_in_at'] = now();
            }

            if ($newStatus === ClinicVisit::STATUS_IN_PROGRESS && $locked->started_at === null) {
                $timestamps['started_at'] = now();
            }

            if ($newStatus === ClinicVisit::STATUS_COMPLETED && $locked->completed_at === null) {
                $timestamps['completed_at'] = now();
            }

            if ($newStatus === ClinicVisit::STATUS_CANCELLED && $locked->cancelled_at === null) {
                $timestamps['cancelled_at'] = now();
            }

            $this->visits->update($locked, array_merge(['status' => $newStatus], $timestamps));

            // Rule 243 §2.13 (PR A4) — a cancelled visit no longer places its
            // doctor on the patient: the doctor's automatic assignment is ended
            // in this transaction unless another live visit still supports it
            // (flag ON only). A cancel always has an explicit actor (above).
            if ($encounterScope
                && $newStatus === ClinicVisit::STATUS_CANCELLED
                && $locked->doctor_id !== null
                && $account !== null) {
                $this->patientDoctorAssignments->revokeStaleAutoVisit(
                    $locked,
                    (int) $locked->doctor_id,
                    PatientDoctorAssignment::END_REASON_VISIT_CANCELLED,
                    $account,
                );
            }

            // Callers keep using the instance they passed in (the payment service
            // reads it after completing the visit), so it reflects the write.
            return $visit->refresh();
        });
    }

    /**
     * CW5-01 — the transition rule, evaluated on the row this transaction holds.
     *
     * Same map, same consent prerequisite and same wording as the early checks in
     * transitionStatus(); only the source of truth differs. A visit that moved
     * while the request was in flight is refused with the state it is actually in.
     */
    private function assertTransitionAllowedOnLockedRow(ClinicVisit $locked, string $newStatus): void
    {
        $allowed = ClinicVisit::VALID_TRANSITIONS[$locked->status] ?? [];

        if (! in_array($newStatus, $allowed, true)) {
            throw ValidationException::withMessages([
                'status' => "Transisi status dari '{$locked->status}' ke '{$newStatus}' tidak diizinkan.",
            ]);
        }

        if ($newStatus === ClinicVisit::STATUS_CASHIER_PENDING) {
            // Rule 241 §2 — both signatures, decided on the locked row.
            app(RmeVisitConsentService::class)->assertExecutedConsentForFinish($locked);
        }
    }

    /**
     * Resolve the explicit actor for a mutation of one visit, or refuse.
     *
     * The ability is the one the controller already authorizes for the same
     * operation, asked of the PERSISTED row. Over HTTP it never changes an
     * outcome (the controller asked first with the same user); it makes the
     * service safe for every non-HTTP caller and for an account deactivated
     * while its session was still alive.
     */
    private function assertVisitActor(User $actor, string $ability, ClinicVisit $visit): User
    {
        $account = $this->actors->resolveForVisit($actor, $ability, $visit);

        if ($account === null) {
            // Rule 243 §2.10 (c) — out of the working branch is the route's own
            // non-disclosing 404 here too, never a 403 that confirms the visit.
            $this->actors->notFoundForVisit($actor, $ability, $visit)?->authorize();

            throw new AuthorizationException('Akun ini tidak berwenang mengubah kunjungan tersebut.');
        }

        return $account;
    }

    private function doctorVisitScope(?User $user): ?\Closure
    {
        if ($user === null) {
            return null;
        }

        // Sprint 66.2 doctor-patient scope, then the Phase 1 room scope. This
        // closure feeds roomWorklist, registeredQueue AND paginate (Daftar
        // Kunjungan), and the last of those lists historical visits — so the
        // room scope narrows only ACTIVE rows and leaves history alone (§17).
        return function ($query) use ($user) {
            $query = $this->doctorScope->applyVisitScopeForUser($user, $query);

            return $this->doctorRoomScope->applyRoomScope($user, $query);
        };
    }
}
