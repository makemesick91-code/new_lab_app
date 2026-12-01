<?php

namespace App\Modules\Patient\Services;

use App\Models\User;
use App\Modules\Patient\Models\Patient;
use App\Modules\RmeOnlineContext\Services\RmeWorkingBranchScope;

/**
 * MEMO-M25-BRANCH-ISOLATION-1 (memo M2.5, owner decision OD-M25 of 2026-12-02)
 * — which patients the patient register (`/settings/patients`) may list and
 * open for an account.
 *
 * The register is keyed on the patient's REGISTRATION branch
 * (`mst_patients.branch_id`) only. A visit in another branch grants nothing
 * here (R4): clinical reads of a multi-branch patient stay with the RME
 * scopes, and finding the patient for a new visit stays with the global
 * patient lookup (PatientSelectorSearchService), which this class does not
 * touch (R5).
 *
 *  - Super Admin: the full, unscoped register — every row, including patients
 *    without a branch and patients of non-RME branches (C-4, C-1). This is the
 *    only role that reviews patients without a branch.
 *  - Every other holder of `manage patients`: the working-branch scope of
 *    {@see RmeWorkingBranchScope::branchIdsFor()} — one active branch for the
 *    context-bound Front Office / Admin Klinik / Perawat, the RME-enabled set
 *    for Supervisor RME (C-2). Patients without a branch are never inside it.
 *  - Fail closed (R10): a context-bound account without a working context gets
 *    an empty scope — no rows, every record 404.
 *
 * A request `branch_id` never reaches this class; it can only be narrowed by
 * the existing clinic/doctor filters, never widened.
 */
class PatientRegisterScope
{
    public function __construct(private readonly RmeWorkingBranchScope $workingBranchScope) {}

    /**
     * The branch ids the actor's register may read, or null for the unscoped
     * register (Super Admin only). An empty array means "nothing".
     *
     * @return array<int, int>|null
     */
    public function branchIdsFor(User $actor): ?array
    {
        if ($actor->hasRole('Super Admin')) {
            return null;
        }

        return array_values(array_map('intval', $this->workingBranchScope->branchIdsFor($actor)));
    }

    public function allows(User $actor, Patient $patient): bool
    {
        $branchIds = $this->branchIdsFor($actor);

        if ($branchIds === null) {
            return true;
        }

        return $patient->branch_id !== null && in_array((int) $patient->branch_id, $branchIds, true);
    }
}
