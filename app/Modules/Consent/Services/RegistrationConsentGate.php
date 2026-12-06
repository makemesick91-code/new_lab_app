<?php

namespace App\Modules\Consent\Services;

use App\Modules\Consent\Interfaces\RmeRegistrationConsentRepositoryInterface;
use App\Modules\Consent\Models\EnforcementSwitch;
use App\Services\Foundation\FeatureFlagService;

/**
 * RME-PREVISIT-CONSENT-GATE-1 PR-C — THE effective rule of the pre-visit General
 * Consent gate (68jn C as amended by 68jo AM-1). One place; every caller asks
 * here, never the flag or the switch on its own.
 *
 *   flag OFF + switch INACTIVE (or absent)  gate off (pre-activation only)
 *   flag ON  + switch INACTIVE              gate on (application); DRIFT, WATCH
 *   any flag + switch ACTIVE                gate on (application + database);
 *                                           flag OFF = DRIFT
 *   any flag + switch SUSPENDED             EVERY registration refused, consent
 *                                           or not (Owner stop state, AM-1)
 *
 * It never loosens on a mismatch: enforced = flag ON or switch ACTIVE, and
 * SUSPENDED is a separate, stricter answer. After the first activation no state
 * registers a visit without a valid consent. No role, Super Admin included, is
 * consulted anywhere here.
 *
 * The flag is read only through FeatureFlagService (CG-08); the switch row is
 * read fresh on every call (no cache: a rollback must bite on the next request).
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
        $state = $this->consents->enforcementSwitch(EnforcementSwitch::PREVISIT_CONSENT_GATE)?->state;

        if ($state === null) {
            return EnforcementSwitch::STATE_INACTIVE;
        }

        return in_array($state, EnforcementSwitch::STATES, true) ? $state : EnforcementSwitch::STATE_SUSPENDED;
    }

    /** A registration needs a valid General Consent (flag ON or switch ACTIVE). */
    public function isEnforced(): bool
    {
        return $this->flagEnabled() || $this->switchState() === EnforcementSwitch::STATE_ACTIVE;
    }

    /** AM-1: the Owner stop state; every new clinical visit is refused. */
    public function isSuspended(): bool
    {
        return $this->switchState() === EnforcementSwitch::STATE_SUSPENDED;
    }

    /**
     * "Mulai Pemeriksaan" needs a linked, valid consent whenever the gate is
     * enforced or suspended: once the switch has left INACTIVE nothing reopens
     * an examination on a missing or voided consent.
     */
    public function bindsExamination(): bool
    {
        return $this->isEnforced() || $this->isSuspended();
    }

    /**
     * The flag/switch consistency (68jn C): CONSISTENT_OFF, CONSISTENT_ON,
     * DRIFT_FLAG_OFF_SWITCH_ACTIVE, DRIFT_FLAG_ON_SWITCH_INACTIVE,
     * DRIFT_FLAG_ON_SWITCH_SUSPENDED or SUSPENDED (flag OFF, Owner rollback).
     */
    public function consistency(): string
    {
        $flag = $this->flagEnabled();
        $state = $this->switchState();

        return match (true) {
            ! $flag && $state === EnforcementSwitch::STATE_INACTIVE => 'CONSISTENT_OFF',
            $flag && $state === EnforcementSwitch::STATE_ACTIVE => 'CONSISTENT_ON',
            ! $flag && $state === EnforcementSwitch::STATE_ACTIVE => 'DRIFT_FLAG_OFF_SWITCH_ACTIVE',
            $flag && $state === EnforcementSwitch::STATE_INACTIVE => 'DRIFT_FLAG_ON_SWITCH_INACTIVE',
            $flag && $state === EnforcementSwitch::STATE_SUSPENDED => 'DRIFT_FLAG_ON_SWITCH_SUSPENDED',
            default => 'SUSPENDED',
        };
    }
}
