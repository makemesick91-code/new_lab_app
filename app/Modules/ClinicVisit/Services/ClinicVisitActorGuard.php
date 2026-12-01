<?php

namespace App\Modules\ClinicVisit\Services;

use App\Models\User;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\RmeInvoice\Services\RmeBillingActorGuard;
use App\Support\AccessControl\ActiveAccountResolver;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

/**
 * AUDIT-RME-CLINIC-VISIT-BRANCH-AUTHORITY-1 — the ONE answer to "is this
 * explicit actor a usable clinic-visit account?" (rule 199).
 *
 * The actor ClinicVisitService is handed is trusted only as far as its ID. The
 * decision is taken against the PERSISTED row, re-read here: it must exist, be
 * active and not be soft-deleted, so a stale object, a deactivated account
 * whose session is still alive, or an unsaved object carrying a real
 * governance id cannot carry authority it no longer has (or never had).
 *
 * Same "judge the persisted row" semantics as
 * {@see RmeBillingActorGuard::resolveUsable()},
 * deliberately NOT the same permission set: billing authority is
 * `manage_rme_billing`; clinic-visit authority is the ClinicVisitPolicy ability
 * the HTTP controller already checks for the same operation. Abilities are asked
 * of the policy rather than restated as permission strings, so this guard and
 * the controller can never disagree about who may do what.
 */
class ClinicVisitActorGuard
{
    public function __construct(
        private readonly ActiveAccountResolver $accounts,
    ) {}

    /**
     * HARDENING-RME-ACTIVE-USER-PATIENT-SELECTION-1 — delegated to the single
     * definition of a usable account (rule 200), unchanged in meaning.
     */
    public function resolveUsable(User $actor): ?User
    {
        return $this->accounts->resolveUsable($actor);
    }

    /** A usable account that may read the visit domain (`viewAny`). */
    public function resolveViewer(User $actor): ?User
    {
        $account = $this->resolveUsable($actor);

        return $account !== null && $account->can('viewAny', ClinicVisit::class) ? $account : null;
    }

    /** A usable account that may register visits (`create`). */
    public function resolveRegistrar(User $actor): ?User
    {
        $account = $this->resolveUsable($actor);

        return $account !== null && $account->can('create', ClinicVisit::class) ? $account : null;
    }

    /** A usable account that holds `$ability` on this specific visit. */
    public function resolveForVisit(User $actor, string $ability, ClinicVisit $visit): ?User
    {
        $account = $this->resolveUsable($actor);

        return $account !== null && $account->can($ability, $visit) ? $account : null;
    }

    /**
     * Rule 243 §2.10 (c), owner decision 2026-12-01 — the policy's 404 for
     * this usable account and visit (a visit outside its working branch, or
     * outside the doctor's scope while the encounter scope is ON), or null when
     * the refusal, if any, is not a 404. Lets the service re-assertion answer
     * the same non-disclosing 404 as the route instead of its own 403.
     */
    public function notFoundForVisit(User $actor, string $ability, ClinicVisit $visit): ?Response
    {
        $account = $this->resolveUsable($actor);

        if ($account === null) {
            return null;
        }

        $decision = Gate::forUser($account)->inspect($ability, $visit);

        return $decision->denied() && $decision->status() === 404 ? $decision : null;
    }
}
