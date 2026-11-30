<?php

declare(strict_types=1);

namespace App\Modules\RME\Requests\Concerns;

use App\Models\User;
use App\Modules\RME\Services\DoctorPatientScopeService;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Rule 243 §2.10 (Existence, status-code signal (b)) — a FormRequest validates
 * before its controller asks the policy, so on a route whose policy refuses an
 * out-of-scope record with 404 an invalid body answered 422 for an id that
 * exists and 404 for one that does not: the status told which ids exist.
 *
 * While the doctor encounter scope applies to the account (flag ON, a scoped
 * Doctor), the request asks BEFORE validation the same ability the controller
 * asks, on the same route-bound records, and refuses with the scope's own
 * message-less 404 exactly when that ability would refuse with 404. Every other
 * answer (allowed, or a 403: another doctor's readable visit, the doctor's own
 * visit out of service, the rule 138 room scope, a final-sheet lock, a missing
 * permission or branch) leaves the request to validation and the controller,
 * as before. The flag OFF, the exempt roles, every other account and a request
 * without an account are not touched (true). The policy and the controller
 * still decide every request; this only moves the 404 ahead of validation.
 */
trait RefusesOutOfEncounterScopeBeforeValidation
{
    /**
     * @param  string  $ability  the ability the controller authorizes
     * @param  array<int, mixed>  $arguments  the arguments it passes (route-bound records, or a class and a record)
     * @param  bool  $recordsBelongTogether  false when the controller refuses the route's records as a pair with 404
     *                                       before asking the policy (a sheet of another visit)
     */
    protected function refuseOutOfEncounterScope(string $ability, array $arguments, bool $recordsBelongTogether = true): Response|bool
    {
        $user = $this->user();

        if (! $user instanceof User || ! $this->encounterScopeAppliesToRequester()) {
            return true;
        }

        foreach ($arguments as $argument) {
            // A route record that did not bind leaves nothing to decide on: it
            // is refused like an id that does not exist (fail closed).
            if (! is_object($argument) && ! (is_string($argument) && class_exists($argument))) {
                return Response::denyAsNotFound();
            }
        }

        if (! $recordsBelongTogether) {
            return Response::denyAsNotFound();
        }

        $decision = Gate::forUser($user)->inspect($ability, $arguments);

        // A fresh message-less 404, so the body is the one a missing id renders
        // ("Not Found"), whatever text a policy might attach.
        return $decision->denied() && $decision->status() === SymfonyResponse::HTTP_NOT_FOUND
            ? Response::denyAsNotFound()
            : true;
    }

    /**
     * Does the doctor encounter scope decide for this request's account
     * ({@see DoctorPatientScopeService::encounterScopeAppliesTo()})? Lets a
     * request skip resolving its arguments for everyone it never touches.
     */
    protected function encounterScopeAppliesToRequester(): bool
    {
        $user = $this->user();

        return $user instanceof User && app(DoctorPatientScopeService::class)->encounterScopeAppliesTo($user);
    }
}
