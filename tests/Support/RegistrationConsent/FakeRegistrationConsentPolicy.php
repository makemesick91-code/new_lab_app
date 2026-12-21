<?php

namespace Tests\Support\RegistrationConsent;

use App\Models\User;
use App\Modules\Branch\Services\BranchContext;
use App\Modules\Consent\Models\RmeRegistrationConsent;
use App\Modules\Patient\Models\Patient;
use Illuminate\Auth\Access\Response;

/**
 * RME-PREVISIT-CONSENT-GATE-1 PR-D — a TEST-ONLY policy with the 68jx §3
 * ability names, so the controller's authorize() calls and the route
 * middleware are exercised together. Branch scope as CG-05 requires: a record
 * of another branch answers 404. PR-C's RmeRegistrationConsentPolicy is the
 * real one; these UI tests replace it on purpose.
 */
final class FakeRegistrationConsentPolicy
{
    public function create(User $user, Patient $patient): Response
    {
        if (! $user->can('manage_registration_consents')) {
            return Response::deny();
        }

        return $this->inBranch($user, $patient->branch_id) ? Response::allow() : Response::denyAsNotFound();
    }

    public function view(User $user, Patient|RmeRegistrationConsent $subject): Response
    {
        if (! $user->can('view_registration_consents') && ! $user->can('manage_registration_consents')) {
            return Response::deny();
        }

        return $this->inBranch($user, $subject->getAttribute('branch_id')) ? Response::allow() : Response::denyAsNotFound();
    }

    public function viewSignature(User $user, RmeRegistrationConsent $consent): Response
    {
        if (! $user->can('manage_registration_consents') && ! $user->can('void_rme_consents')) {
            return Response::deny();
        }

        return $this->inBranch($user, $consent->getAttribute('branch_id')) ? Response::allow() : Response::denyAsNotFound();
    }

    public function print(User $user, RmeRegistrationConsent $consent): Response
    {
        if (! $user->can('manage_registration_consents')) {
            return Response::deny();
        }

        return $this->inBranch($user, $consent->getAttribute('branch_id')) ? Response::allow() : Response::denyAsNotFound();
    }

    public function void(User $user, RmeRegistrationConsent $consent): Response
    {
        if (! $user->can('void_rme_consents')) {
            return Response::deny();
        }

        return $this->inBranch($user, $consent->getAttribute('branch_id')) ? Response::allow() : Response::denyAsNotFound();
    }

    private function inBranch(User $user, mixed $branchId): bool
    {
        return $branchId === null || (int) $branchId === (int) app(BranchContext::class)->forUser($user);
    }
}
