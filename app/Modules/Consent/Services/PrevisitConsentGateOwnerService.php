<?php

namespace App\Modules\Consent\Services;

use App\Modules\Branch\Models\Branch;
use App\Modules\Branch\Services\BranchService;
use App\Modules\Consent\Interfaces\RmeRegistrationConsentRepositoryInterface;
use App\Modules\Consent\Models\EnforcementSwitch;
use RuntimeException;

/**
 * RME-PREVISIT-CONSENT-GATE-1 PR-C — the Owner operations on the database
 * enforcement switch (68jm OD-PVC-13, 68jn C, 68jo AM-1) and the read-only
 * health report (68jm §2.4 layer 4). Entry points:
 * `rme:previsit-consent-gate:enforce` and `foundation:previsit-consent-gate-check`.
 *
 * - The switch moves only to ACTIVE or SUSPENDED; INACTIVE is never offered
 *   (AM-1, also refused by the database guard, DMG06).
 * - ACTIVE needs the General Consent wording approved (template activatable)
 *   and an empty registered/waiting queue at every RME branch (OD-PVC-7),
 *   counted under a write lock in the same transaction as the switch write.
 * - SUSPENDED is always allowed: it is the stop state (every registration
 *   refused), never a way back to consent-less registration.
 */
class PrevisitConsentGateOwnerService
{
    public const TARGET_STATES = [EnforcementSwitch::STATE_ACTIVE, EnforcementSwitch::STATE_SUSPENDED];

    public const REASON_MIN = 10;

    public const REASON_MAX = 1000;

    public function __construct(
        private readonly RegistrationConsentGate $gate,
        private readonly RmeRegistrationConsentService $consents,
        private readonly RmeRegistrationConsentRepositoryInterface $repository,
        private readonly BranchService $branches,
    ) {}

    /**
     * The dry-run decision: what would change and why it would be refused.
     *
     * @return array{current: string, target: string, flag: bool, template_activatable: bool, open_queue: int, refusals: list<string>, no_change: bool}
     */
    public function plan(string $target, string $reason): array
    {
        $current = $this->gate->switchState();
        $refusals = [];

        if (! in_array($target, self::TARGET_STATES, true)) {
            $refusals[] = 'The target state must be ACTIVE or SUSPENDED; the switch never returns to INACTIVE (68jo AM-1).';
        }

        $reason = trim($reason);

        if (mb_strlen($reason) < self::REASON_MIN || mb_strlen($reason) > self::REASON_MAX) {
            $refusals[] = 'A reason of '.self::REASON_MIN.'–'.self::REASON_MAX.' characters is required.';
        }

        $templateActivatable = $this->consents->templateActivatable();
        $openQueue = $this->repository->openQueueCountAtRmeBranches();

        // A no-change request writes nothing, so it needs no precondition.
        if ($target === EnforcementSwitch::STATE_ACTIVE && $current !== $target) {
            if (! $templateActivatable) {
                $refusals[] = 'The General Consent wording is not approved (wording_status pending or a draft marker left): activation fails closed (OD-PVC-2, 68jm §4.1).';
            }

            if ($openQueue > 0) {
                $refusals[] = "{$openQueue} visit(s) are registered or waiting at an RME branch; activation is refused until the queue is empty (OD-PVC-7).";
            }
        }

        return [
            'current' => $current,
            'target' => $target,
            'flag' => $this->gate->flagEnabled(),
            'template_activatable' => $templateActivatable,
            'open_queue' => $openQueue,
            'refusals' => $refusals,
            'no_change' => $current === $target,
        ];
    }

    /**
     * Dry-run for one branch. Queue emptiness is that branch only.
     *
     * @return array{current: string, target: string, flag: bool, template_activatable: bool, open_queue: int, refusals: list<string>, no_change: bool, branch_id: int, branch_code: string}
     */
    public function planBranch(string $branchCode, string $target, string $reason): array
    {
        $refusals = [];
        $branch = $this->resolveBranchForSwitch($branchCode, $target, $refusals);
        $current = $branch === null
            ? EnforcementSwitch::STATE_INACTIVE
            : $this->gate->branchSwitchState((int) $branch->id);

        if (! in_array($target, self::TARGET_STATES, true)) {
            $refusals[] = 'The target state must be ACTIVE or SUSPENDED; the switch never returns to INACTIVE (68jo AM-1).';
        }

        $reason = trim($reason);

        if (mb_strlen($reason) < self::REASON_MIN || mb_strlen($reason) > self::REASON_MAX) {
            $refusals[] = 'A reason of '.self::REASON_MIN.'–'.self::REASON_MAX.' characters is required.';
        }

        if ($this->gate->switchState() === EnforcementSwitch::STATE_SUSPENDED) {
            $refusals[] = 'The global switch is SUSPENDED; a branch cannot be activated or independently changed until that estate stop is lifted by a later Owner act.';
        }

        $templateActivatable = $this->consents->templateActivatable();
        $openQueue = $branch === null ? 0 : $this->repository->openQueueCountAtBranches([(int) $branch->id]);

        if ($target === EnforcementSwitch::STATE_ACTIVE && $current !== $target && $branch !== null) {
            if (! $templateActivatable) {
                $refusals[] = 'The General Consent wording is not approved (wording_status pending or a draft marker left): activation fails closed (OD-PVC-2, 68jm §4.1).';
            }

            if ($openQueue > 0) {
                $refusals[] = "{$openQueue} visit(s) are registered or waiting at this branch; activation is refused until the queue is empty (OD-PVC-7).";
            }
        }

        return [
            'current' => $current,
            'target' => $target,
            'flag' => $this->gate->flagEnabled(),
            'template_activatable' => $templateActivatable,
            'open_queue' => $openQueue,
            'refusals' => $refusals,
            'no_change' => $branch !== null && $current === $target,
            'branch_id' => $branch === null ? 0 : (int) $branch->id,
            'branch_code' => $branch === null ? strtoupper(trim($branchCode)) : (string) $branch->code,
        ];
    }

    /**
     * Write the switch (after plan() allowed it) on $connection.
     *
     * @return array{previous: ?string, switch_id: int}
     */
    public function apply(string $target, string $reason, ?int $actorId, ?string $activationRef, string $connection): array
    {
        // Re-asserted here, not left to plan(): a caller that skips the dry run is
        // held to the same target, reason and wording preconditions.
        if (! in_array($target, self::TARGET_STATES, true)) {
            throw new RuntimeException('The target state must be ACTIVE or SUSPENDED; the switch never returns to INACTIVE (68jo AM-1).');
        }

        $length = mb_strlen(trim($reason));

        if ($length < self::REASON_MIN || $length > self::REASON_MAX) {
            throw new RuntimeException('A reason of '.self::REASON_MIN.'–'.self::REASON_MAX.' characters is required.');
        }

        if ($actorId === null) {
            throw new RuntimeException('An actor (an active user account) is required to change the switch.');
        }

        if ($target === EnforcementSwitch::STATE_ACTIVE && ! $this->consents->templateActivatable()) {
            throw new RuntimeException('The General Consent wording is not approved: activation fails closed (OD-PVC-2, 68jm §4.1).');
        }

        return $this->repository->applySwitch(
            $connection,
            EnforcementSwitch::PREVISIT_CONSENT_GATE,
            $target,
            trim($reason),
            $actorId,
            $activationRef,
            $this->branches->rmeEnabledIds(),
            $target === EnforcementSwitch::STATE_ACTIVE,
        );
    }

    /**
     * @return array{previous: ?string, switch_id: int}
     */
    public function applyBranch(string $branchCode, string $target, string $reason, ?int $actorId, ?string $activationRef, string $connection): array
    {
        if (! in_array($target, self::TARGET_STATES, true)) {
            throw new RuntimeException('The target state must be ACTIVE or SUSPENDED; the switch never returns to INACTIVE (68jo AM-1).');
        }

        $length = mb_strlen(trim($reason));

        if ($length < self::REASON_MIN || $length > self::REASON_MAX) {
            throw new RuntimeException('A reason of '.self::REASON_MIN.'–'.self::REASON_MAX.' characters is required.');
        }

        if ($actorId === null) {
            throw new RuntimeException('An actor (an active user account) is required to change the switch.');
        }

        $refusals = [];
        $branch = $this->resolveBranchForSwitch($branchCode, $target, $refusals);

        if ($branch === null || $refusals !== []) {
            throw new RuntimeException($refusals[0] ?? 'The branch cannot be activated.');
        }

        if ($this->gate->switchState() === EnforcementSwitch::STATE_SUSPENDED) {
            throw new RuntimeException('The global switch is SUSPENDED; a branch cannot be activated or independently changed until that estate stop is lifted by a later Owner act.');
        }

        if ($target === EnforcementSwitch::STATE_ACTIVE && ! $this->consents->templateActivatable()) {
            throw new RuntimeException('The General Consent wording is not approved: activation fails closed (OD-PVC-2, 68jm §4.1).');
        }

        return $this->repository->applyBranchSwitch(
            $connection,
            EnforcementSwitch::PREVISIT_CONSENT_GATE,
            (int) $branch->id,
            $target,
            trim($reason),
            $actorId,
            $activationRef,
            $target === EnforcementSwitch::STATE_ACTIVE,
        );
    }

    /**
     * Resolve a branch for a switch write. MAIN is never accepted. The allowlist
     * gates a new ACTIVE only: SUSPENDED rollback of a branch that already left
     * INACTIVE remains possible after that branch leaves the allowlist.
     *
     * @param  list<string>  $refusals
     */
    private function resolveBranchForSwitch(string $branchCode, string $target, array &$refusals): ?Branch
    {
        $code = strtoupper(trim($branchCode));

        if ($code === '' || $code === Branch::MAIN_CODE) {
            $refusals[] = 'MAIN remains non-RME and cannot receive a General Consent activation.';

            return null;
        }

        $branch = Branch::query()->where('code', $code)->first();

        if ($branch === null) {
            $refusals[] = "Branch {$code} was not found.";

            return null;
        }

        if (! $branch->is_active || ! $branch->is_rme_enabled) {
            $refusals[] = "Branch {$code} is not an active RME branch.";

            return null;
        }

        if (! in_array((int) $branch->id, $this->branches->rmeEnabledIds(), true)) {
            $refusals[] = "Branch {$code} is not an active RME branch.";

            return null;
        }

        $allowlist = array_map('strtoupper', (array) config('previsit_consent_gate.branch_activation_allowlist', ['SPN4']));
        $onAllowlist = in_array($code, $allowlist, true);
        $current = $this->gate->branchSwitchState((int) $branch->id);
        $alreadyLeftInactive = $current !== EnforcementSwitch::STATE_INACTIVE;

        if ($target === EnforcementSwitch::STATE_ACTIVE && ! $onAllowlist) {
            $refusals[] = "Branch {$code} is not on the branch-scoped General Consent activation allowlist.";

            return null;
        }

        if ($target === EnforcementSwitch::STATE_SUSPENDED && ! $onAllowlist && ! $alreadyLeftInactive) {
            $refusals[] = "Branch {$code} is not on the branch-scoped General Consent activation allowlist.";

            return null;
        }

        return $branch;
    }

    /**
     * The read-only health report (68jn C drift detection). `ok` is false on any
     * DRIFT and on any post-activation anomaly; the command exits non-zero then.
     *
     * @return array<string, mixed>
     */
    public function healthReport(): array
    {
        $consistency = $this->gate->consistency();
        $templateActivatable = $this->consents->templateActivatable();
        $activatedAt = $this->repository->firstAnyActivationAt(EnforcementSwitch::PREVISIT_CONSENT_GATE);
        $globalActive = $this->gate->switchState() === EnforcementSwitch::STATE_ACTIVE
            || $this->gate->switchState() === EnforcementSwitch::STATE_SUSPENDED;
        $scopeBranchIds = $globalActive ? null : $this->gate->activatedBranchIds();

        $findings = [];

        if (str_starts_with($consistency, 'DRIFT')) {
            $findings[] = $consistency;
        }

        // Enforced while no consent can be signed: every registration is refused.
        if ($this->gate->isEnforced() && ! $templateActivatable) {
            $findings[] = 'ENFORCED_WITHOUT_APPROVED_WORDING';
        }

        $anomalies = ['null_link_visits' => [], 'mismatch_visits' => [], 'evidence_failures' => []];

        if ($activatedAt !== null) {
            $since = $this->repository->visitsSince($activatedAt, $scopeBranchIds);
            $anomalies['null_link_visits'] = $since['null_link'];
            $anomalies['mismatch_visits'] = $since['mismatch'];

            foreach ($since['consents'] as $consent) {
                $outcome = $this->consents->verifyEvidence($consent);

                if ($outcome !== RmeRegistrationConsentService::EVIDENCE_OK) {
                    $anomalies['evidence_failures'][] = ['registration_consent_id' => (int) $consent->getKey(), 'reason' => $outcome];
                }
            }

            foreach (['null_link_visits' => 'VISITS_WITHOUT_CONSENT_AFTER_ACTIVATION', 'mismatch_visits' => 'CONSENT_VISIT_MISMATCH', 'evidence_failures' => 'EVIDENCE_VERIFICATION_FAILED'] as $key => $finding) {
                if ($anomalies[$key] !== []) {
                    $findings[] = $finding;
                }
            }
        }

        return [
            'flag' => $this->gate->flagEnabled(),
            'switch' => $this->gate->switchState(),
            'branch_switches' => $this->gate->branchStates(),
            'consistency' => $consistency,
            'enforced' => $this->gate->isEnforced(),
            'suspended' => $this->gate->isSuspended(),
            'template_activatable' => $templateActivatable,
            'activated_at_utc' => $activatedAt?->format('Y-m-d H:i:s'),
            'anomalies' => $anomalies,
            'findings' => $findings,
            'ok' => $findings === [],
        ];
    }
}
