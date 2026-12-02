<?php

namespace App\Modules\Patient\Policies;

use App\Models\User;
use App\Modules\Patient\Models\Patient;
use App\Modules\Patient\Services\PatientRegisterScope;
use App\Modules\Patient\Services\PatientService;
use Illuminate\Auth\Access\Response;

class PatientPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('manage patients');
    }

    public function view(User $user, Patient $patient): bool
    {
        return $user->can('manage patients');
    }

    public function create(User $user): bool
    {
        return $user->can('manage patients');
    }

    /**
     * DMS-RME-COMPREHENSIVE-CLOSURE-1 / memo M4.1 (rule 244 §4) — register a
     * patient under an old paper-card Nomor RM instead of the automatic one.
     * PatientService::createWithPaperCardNumber() re-asserts it, plus the
     * reason and the number checks that also bind Super Admin.
     */
    public function registerWithPaperCardNumber(User $user): bool
    {
        return $user->can('manage patients') && $user->can(PatientService::PAPER_CARD_PERMISSION);
    }

    /**
     * DMS-RME-COMPREHENSIVE-CLOSURE-1 / memo M4.1 (rule 244 §4.3, PR-3b) — read
     * the stored paper-card reasons (Supervisor RME, Owner; Super Admin through
     * Gate::before). PatientService re-asserts it and adds the branch scope
     * (out of scope: 404).
     */
    public function viewAnyPaperCardRegistrations(User $user): bool
    {
        return $user->can(PatientService::PAPER_CARD_REASON_READ_PERMISSION);
    }

    /** Rule 244 §4.3 — one patient's paper-card reasons; same permission, branch scope in the service. */
    public function viewPaperCardRegistrations(User $user, Patient $patient): bool
    {
        return $user->can(PatientService::PAPER_CARD_REASON_READ_PERMISSION);
    }

    public function update(User $user, Patient $patient): bool
    {
        return $user->can('manage patients');
    }

    public function delete(User $user, Patient $patient): bool
    {
        return $user->can('manage patients');
    }

    /**
     * MEMO-M25-BRANCH-ISOLATION-1 (R7, CG-05) — the patient register
     * (`/settings/patients`: edit form, update, activate, deactivate, destroy).
     * A patient outside the actor's register scope answers 404, so its
     * existence does not leak; PatientService re-asserts the same scope (CG-06).
     * Super Admin passes Gate::before and keeps the unscoped register (C-4).
     *
     * Deliberately a SEPARATE ability from view/update/delete: the KTP archive
     * routes (PatientDocumentController) authorize those and carry their own
     * capture-branch isolation (rule 222), which this decision does not change.
     */
    public function manageInRegister(User $user, Patient $patient): Response|bool
    {
        if (! $user->can('manage patients')) {
            return false;
        }

        return app(PatientRegisterScope::class)->allows($user, $patient)
            ? true
            : Response::denyAsNotFound();
    }
}
