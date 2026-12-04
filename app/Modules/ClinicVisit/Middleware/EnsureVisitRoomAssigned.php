<?php

namespace App\Modules\ClinicVisit\Middleware;

use App\Models\User;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\MedicalRecord\Services\PatientRmWorkspaceResolver;
use App\Modules\RME\Services\DoctorPatientScopeService;
use App\Modules\RME\Services\DoctorRoomScopeService;
use Closure;
use Illuminate\Auth\Access\Response as AuthorizationResponse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hotfix Sprint 60.8 — RME room-assignment gate before doctor examination.
 *
 * Blocks doctor examination input (Rekam Medis & Odontogram routes) for any
 * active pre-examination visit that has not been placed into a treatment room
 * yet. This is the authoritative, controller-level enforcement of the gate —
 * hiding buttons in Blade is only a UX hint. Terminal and cashier_pending
 * visits are exempt (handled by ClinicVisit::requiresRoomBeforeExam()), so
 * post-examination editing introduced in Sprint 59 is never blocked.
 */
class EnsureVisitRoomAssigned
{
    /** The patient RM workspace routes whose {clinicVisit} is the book's storage anchor. */
    private const WORKSPACE_ROUTES = [
        'rme.visits.medical-record.show',
        'rme.visits.medical-record.store',
        'rme.visits.medical-record.handwriting.store',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $this->refuseOutOfDoctorScope($request, $this->resolveVisit($request));

        $visit = $this->gatedVisit($request, $this->resolveVisit($request));

        if ($visit instanceof ClinicVisit && $visit->requiresRoomBeforeExam()) {
            $this->refuseUnreadable($request, $visit);

            return redirect()
                ->route('rme.visits.show', $visit)
                ->with('error', 'Pasien belum ditempatkan ke ruangan perawatan.');
        }

        return $next($request);
    }

    /**
     * Rule 243 §2.10 (h) — with the encounter scope flag OFF, a visit the doctor
     * may not read gets its policy's refusal here, before the room gate and the
     * controller. It only refuses. The rule 138 §7 row that the redirect's target
     * used to write is written here instead.
     */
    private function refuseOutOfDoctorScope(Request $request, ?ClinicVisit $visit): void
    {
        $user = $request->user();
        $scope = app(DoctorPatientScopeService::class);

        if (! $user instanceof User || ! $visit instanceof ClinicVisit || $scope->encounterScopeAppliesTo($user)) {
            return;
        }

        $refusal = $scope->encounterScopeRefusalBeforeRoom($user, $visit);

        if ($refusal === null) {
            return;
        }

        // The working branch's 404 first, as in the policy.
        $this->refuseUnreadable($request, $visit);

        $rooms = app(DoctorRoomScopeService::class);

        if ($visit->requiresRoomBeforeExam() && $rooms->deniesActiveVisitOutsideRoom($user, $visit)) {
            $rooms->auditRoomAccessRejected($user, $visit);
        }

        $refusal->authorize();
    }

    /**
     * Rule 243 §2.13 (PR A4, closes §2.8 item 8 (c)) — authorise before the room
     * redirect. With the encounter scope applying to the user (flag ON, a scoped
     * Doctor), a visit the doctor may not read answers the scope's 404 here,
     * exactly as it does once placed, so the redirect never tells another
     * doctor's roomless pre-exam visit apart from one that does not exist. The
     * doctor's own roomless visit is readable and keeps the redirect. Since
     * rule 243 §2.10 (c) (2026-12-01) a visit outside the account's working
     * branch answers the policy's 404 for every account, flag ON and OFF;
     * every other account and visit keep the redirect.
     */
    private function refuseUnreadable(Request $request, ClinicVisit $visit): void
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return;
        }

        $scope = app(DoctorPatientScopeService::class);

        if ($scope->encounterScopeAppliesTo($user) && ! $scope->listsVisitFor($user, $visit)) {
            // The scope's own refusal (no message), rendered like every other
            // out-of-scope 404 (rule 243 §2.10 "Existence").
            AuthorizationResponse::denyAsNotFound()->authorize();
        }

        // Rule 243 §2.10 (c), owner decision 2026-12-01 (FIX TO 404) — a visit
        // outside the account's working branch answers the policy's 404 (the
        // one a missing id answers), not the redirect to a page it may not open,
        // for every account. Only a 404 is acted on: every other refusal keeps
        // the redirect, as before.
        $view = Gate::forUser($user)->inspect('view', $visit);

        if ($view->denied() && $view->status() === 404) {
            // Review 68bk F-2 — on the `{odontogram}` routes the visit came from
            // the odontogram: answer as that odontogram id missing, never with
            // the parent visit's model and key.
            $bound = $request->route('clinicVisit');
            $odontogram = $request->route('odontogram');

            if (! $bound instanceof ClinicVisit && $odontogram instanceof Model) {
                $scope->routeRecordNotFound($user, $odontogram)->authorize();
            }

            $view->authorize();
        }
    }

    /**
     * Rule 243 §2.11 (PR A3, review MEDIUM-1) — on the patient's RM workspace
     * routes the URL visit is the canonical ANCHOR, where the book is stored,
     * not necessarily the visit under examination. With the doctor encounter
     * scope applying to the user (flag ON, a scoped Doctor), an anchor the
     * doctor may not read — another doctor's pre-exam visit, possibly roomless —
     * is never the visit this gate guards: it asks instead the visit the doctor
     * works from, chosen on the server (rule 243 §2.13, PR A4, closes §2.8 item
     * 8 (a)): the doctor's own live encounter, else the `source_visit_id` visit
     * when it is any RME visit of the doctor's own, else the doctor's latest own
     * pre-exam visit of the patient
     * ({@see PatientRmWorkspaceResolver::doctorWorkingVisit()}); else
     * nothing (no visit of theirs is queued or under examination; every write
     * still needs the doctor's own consented in-progress encounter,
     * RmeVisitConsentService). Unchanged with the flag
     * OFF, for every other account, on every other route, and whenever the URL
     * visit is readable or is not the anchor — a new patient's first visit IS
     * the doctor's own encounter and stays gated.
     */
    private function gatedVisit(Request $request, ?ClinicVisit $visit): ?ClinicVisit
    {
        $user = $request->user();

        if (! $visit instanceof ClinicVisit
            || ! $user instanceof User
            || ! in_array($request->route()?->getName(), self::WORKSPACE_ROUTES, true)) {
            return $visit;
        }

        $scope = app(DoctorPatientScopeService::class);

        if (! $scope->encounterScopeAppliesTo($user) || $scope->listsVisitFor($user, $visit)) {
            return $visit;
        }

        $workspace = app(PatientRmWorkspaceResolver::class);
        $patientId = (int) $visit->patient_id;

        if ((int) $workspace->resolveCanonicalWorkspaceVisit($patientId)?->getKey() !== (int) $visit->getKey()) {
            return $visit;
        }

        $doctor = $scope->resolveDoctorForUser($user);

        return $doctor === null
            ? null
            : $workspace->doctorWorkingVisit($patientId, (int) $doctor->getKey(), $request->integer('source_visit_id') ?: null);
    }

    /**
     * Resolve the clinic visit from the route. Most exam routes bind
     * {clinicVisit} directly; the odontogram update/finalize routes bind only
     * {odontogram}, so we fall back to the odontogram's owning visit.
     */
    private function resolveVisit(Request $request): ?ClinicVisit
    {
        $visit = $request->route('clinicVisit');

        if ($visit instanceof ClinicVisit) {
            return $visit;
        }

        $odontogram = $request->route('odontogram');

        return $odontogram?->clinicVisit;
    }
}
