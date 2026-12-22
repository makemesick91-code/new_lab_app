<?php

namespace App\Modules\Consent\Services;

use App\Modules\Consent\Interfaces\RmeRegistrationConsentRepositoryInterface;
use App\Modules\Consent\Models\EnforcementSwitch;
use App\Services\Foundation\FeatureFlagService;

/**
 * THE effective rule of the pre-visit General Consent gate (68jn C as amended
 * by 68jo AM-1), now branch-scoped for the Sunu pilot.
 *
 * Global switch (sys_enforcement_switches.previsit_consent_gate):
 *   INACTIVE  estate default; branch rows decide
 *   ACTIVE    every RME branch is enforced (legacy four-branch activation)
 *   SUSPENDED every branch refuses every registration
 *
 * Branch switch (sys_enforcement_switch_branches), absent = INACTIVE:
 *   ACTIVE    that branch only
 *   SUSPENDED that branch only (rollback; never INACTIVE)
 *
 * Flag rme.previsit_consent_gate:
 *   while no branch has left INACTIVE and the global switch is INACTIVE,
 *   flag ON still enforces globally (legacy application-only mode);
 *   once any branch is ACTIVE or SUSPENDED, flag ON is the application half
 *   of activated branches only, so other branches keep current operations.
 *
 * The flag is read only through FeatureFlagService (CG-08); switch rows are
 * read fresh on every call (no cache).
 */
class RegistrationConsentGate
{
    public const FLAG = 'rme.previsit_consent_gate';

    public function __construct(
        private readonly FeatureFlagService $flags,
        private readonly RmeRegistrationConsentRepositoryInterface $consents,
    ) {}

    public function flagEnabled(): bool
    {
        return $this->flags->enabled(self::FLAG);
    }

    /** INACTIVE, ACTIVE or SUSPENDED; an absent row is INACTIVE. An unknown value fails closed as SUSPENDED. */
    public function switchState(): string
    {
        return $this->normalizeState(
            $this->consents->enforcementSwitch(EnforcementSwitch::PREVISIT_CONSENT_GATE)?->state
        );
    }

    /** Branch row state; absent = INACTIVE. Unknown fails closed as SUSPENDED. */
    public function branchSwitchState(int $branchId): string
    {
        return $this->normalizeState(
            $this->consents->branchEnforcementSwitch(EnforcementSwitch::PREVISIT_CONSENT_GATE, $branchId)?->state
        );
    }

    /**
     * True once any branch row has left INACTIVE. Used to decide whether flag ON
     * still means the legacy estate-wide application gate.
     */
    public function anyBranchActivated(): bool
    {
        foreach ($this->consents->branchEnforcementSwitches(EnforcementSwitch::PREVISIT_CONSENT_GATE) as $row) {
            $state = $this->normalizeState($row->state);

            if ($state !== EnforcementSwitch::STATE_INACTIVE) {
                return true;
            }
        }

        return false;
    }

    /** A registration needs a valid General Consent (legacy global view). */
    public function isEnforced(): bool
    {
        if ($this->switchState() === EnforcementSwitch::STATE_ACTIVE) {
            return true;
        }

        if ($this->anyBranchActivated()) {
            return $this->anyBranchActive();
        }

        return $this->flagEnabled();
    }

    public function isEnforcedAt(int $branchId): bool
    {
        if ($this->isSuspendedAt($branchId)) {
            return false;
        }

        $global = $this->switchState();
        $branch = $this->branchSwitchState($branchId);

        if ($global === EnforcementSwitch::STATE_ACTIVE || $branch === EnforcementSwitch::STATE_ACTIVE) {
            return true;
        }

        // Legacy: flag ON before any branch or global activation.
        if ($this->flagEnabled() && $global === EnforcementSwitch::STATE_INACTIVE && ! $this->anyBranchActivated()) {
            return true;
        }

        return false;
    }

    /** AM-1: the Owner stop state; every new clinical visit is refused. */
    public function isSuspended(): bool
    {
        return $this->switchState() === EnforcementSwitch::STATE_SUSPENDED;
    }

    public function isSuspendedAt(int $branchId): bool
    {
        if ($this->switchState() === EnforcementSwitch::STATE_SUSPENDED) {
            return true;
        }

        return $this->branchSwitchState($branchId) === EnforcementSwitch::STATE_SUSPENDED;
    }

    /**
     * "Mulai Pemeriksaan" needs a linked, valid consent whenever the gate is
     * enforced or suspended at that visit's branch.
     */
    public function bindsExamination(): bool
    {
        return $this->isEnforced() || $this->isSuspended() || $this->anyBranchSuspended();
    }

    public function bindsExaminationAt(int $branchId): bool
    {
        return $this->isEnforcedAt($branchId) || $this->isSuspendedAt($branchId);
    }

    /**
     * The flag/switch consistency (68jn C), extended for mixed branch activation.
     */
    public function consistency(): string
    {
        $flag = $this->flagEnabled();
        $state = $this->switchState();

        if ($state === EnforcementSwitch::STATE_SUSPENDED) {
            return $flag ? 'DRIFT_FLAG_ON_SWITCH_SUSPENDED' : 'SUSPENDED';
        }

        if ($this->anyBranchActivated() && $state === EnforcementSwitch::STATE_INACTIVE) {
            $anyActive = $this->anyBranchActive();
            $anySuspended = $this->anyBranchSuspended();

            if ($anyActive && $flag) {
                return 'CONSISTENT_ON';
            }

            if ($anyActive && ! $flag) {
                return 'DRIFT_FLAG_OFF_SWITCH_ACTIVE';
            }

            if ($anySuspended && ! $anyActive) {
                return $flag ? 'DRIFT_FLAG_ON_SWITCH_SUSPENDED' : 'SUSPENDED';
            }
        }

        return match (true) {
            ! $flag && $state === EnforcementSwitch::STATE_INACTIVE => 'CONSISTENT_OFF',
            $flag && $state === EnforcementSwitch::STATE_ACTIVE => 'CONSISTENT_ON',
            ! $flag && $state === EnforcementSwitch::STATE_ACTIVE => 'DRIFT_FLAG_OFF_SWITCH_ACTIVE',
            $flag && $state === EnforcementSwitch::STATE_INACTIVE => 'DRIFT_FLAG_ON_SWITCH_INACTIVE',
            $flag && $state === EnforcementSwitch::STATE_SUSPENDED => 'DRIFT_FLAG_ON_SWITCH_SUSPENDED',
            default => 'SUSPENDED',
        };
    }

    /** @return array<int, string> branch_id => state for rows that exist */
    public function branchStates(): array
    {
        $states = [];

        foreach ($this->consents->branchEnforcementSwitches(EnforcementSwitch::PREVISIT_CONSENT_GATE) as $row) {
            $states[(int) $row->branch_id] = $this->normalizeState($row->state);
        }

        return $states;
    }

    /** @return list<int> */
    public function activatedBranchIds(): array
    {
        $ids = [];

        foreach ($this->branchStates() as $branchId => $state) {
            if ($state === EnforcementSwitch::STATE_ACTIVE || $state === EnforcementSwitch::STATE_SUSPENDED) {
                $ids[] = $branchId;
            }
        }

        return $ids;
    }

    private function anyBranchActive(): bool
    {
        return in_array(EnforcementSwitch::STATE_ACTIVE, $this->branchStates(), true);
    }

    private function anyBranchSuspended(): bool
    {
        return in_array(EnforcementSwitch::STATE_SUSPENDED, $this->branchStates(), true);
    }

    private function normalizeState(mixed $state): string
    {
        if ($state === null) {
            return EnforcementSwitch::STATE_INACTIVE;
        }

        return in_array($state, EnforcementSwitch::STATES, true) ? $state : EnforcementSwitch::STATE_SUSPENDED;
    }
}
