<?php

namespace App\Modules\Consent\Interfaces;

use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Consent\Models\EnforcementSwitch;
use App\Modules\Consent\Models\EnforcementSwitchBranch;
use App\Modules\Consent\Models\RmeRegistrationConsent;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * RME-PREVISIT-CONSENT-GATE-1 PR-C — persistence of the pre-visit General
 * Consent, the Owner enforcement switch it is read with, and the read-only
 * questions the gate, the void and the check command ask.
 */
interface RmeRegistrationConsentRepositoryInterface
{
    /** @param  array<string, mixed>  $attributes */
    public function create(array $attributes): RmeRegistrationConsent;

    public function find(int $id): ?RmeRegistrationConsent;

    /** True when an enrolled device row with this id exists (mst_doctor_devices). */
    public function deviceExists(int $id): bool;

    /** The consent row read FOR UPDATE (registration and void serialise on it). */
    public function lockForUpdate(int $id): ?RmeRegistrationConsent;

    /** The consuming visit row (soft-deleted included), locked FOR NO KEY UPDATE like a status decision. */
    public function lockConsumingVisit(int $visitId): ?ClinicVisit;

    /** The consent row read FOR SHARE ("Mulai Pemeriksaan" re-decides under it; a void waits). */
    public function lockForShare(int $id): ?RmeRegistrationConsent;

    /** The id of the visit (soft-deleted included) that consumed the consent, or null. */
    public function consumingVisitId(int $consentId): ?int;

    /**
     * The newest unvoided, unused consent of the patient at the branch signed in
     * [$fromUtc, $toUtc] whose valid_until is not before $nowUtc.
     */
    public function latestUsableFor(int $patientId, int $branchId, CarbonInterface $fromUtc, CarbonInterface $toUtc, CarbonInterface $nowUtc): ?RmeRegistrationConsent;

    /** The newest consent of the patient at the branch, whatever its state. */
    public function latestFor(int $patientId, int $branchId): ?RmeRegistrationConsent;

    /** Rule 225 pattern: the month's number sequence lock, before the highest number is read. */
    public function lockNumberSequence(string $month): void;

    public function latestConsentNumberForMonth(string $month): ?string;

    /** The switch row, or null (absent = INACTIVE). */
    public function enforcementSwitch(string $key): ?EnforcementSwitch;

    /** The branch switch row, or null (absent = INACTIVE). */
    public function branchEnforcementSwitch(string $key, int $branchId): ?EnforcementSwitchBranch;

    /** @return Collection<int, EnforcementSwitchBranch> */
    public function branchEnforcementSwitches(string $key): Collection;

    /**
     * 68jn A — every row that references the visit through a foreign key to
     * trx_clinic_visits, counted per known reference (counts only), and every
     * referencing column the check does not know (fail closed).
     *
     * @param  array<string, bool|array{0: string, 1: string}>  $known  'table.column' => true (every row is an artefact), false (none), or [column, value] (every row except column = value)
     * @return array{counts: array<string, int>, unknown: list<string>}
     */
    public function visitReferenceSummary(int $visitId, array $known): array;

    /** Visits in `registered`/`waiting` at an active RME branch (OD-PVC-7 activation precondition). */
    public function openQueueCountAtRmeBranches(): int;

    /**
     * Visits in `registered`/`waiting` at the named branches only.
     *
     * @param  list<int>  $branchIds
     */
    public function openQueueCountAtBranches(array $branchIds): int;

    /**
     * OD-PVC-13 — write the switch row and its append-only audit row in ONE
     * transaction on $connection (the owner connection in production). With
     * $requireEmptyQueue the visit table is locked against writes first and the
     * open queue at the RME branches is counted under that lock; a non-empty
     * queue throws a RuntimeException and nothing is written. A $state other than
     * ACTIVE or SUSPENDED is refused here too (never INACTIVE).
     *
     * @param  list<int>  $rmeBranchIds
     * @return array{previous: ?string, switch_id: int}
     */
    public function applySwitch(string $connection, string $key, string $state, string $reason, ?int $actorId, ?string $activationRef, array $rmeBranchIds, bool $requireEmptyQueue): array;

    /**
     * Write one branch switch row and its append-only audit row in ONE transaction.
     * Queue emptiness is counted only at $branchId. Never INACTIVE.
     *
     * @return array{previous: ?string, switch_id: int}
     */
    public function applyBranchSwitch(string $connection, string $key, int $branchId, string $state, string $reason, ?int $actorId, ?string $activationRef, bool $requireEmptyQueue): array;

    /** When the switch first became ACTIVE, from the append-only audit; null when never. */
    public function firstActivationAt(string $key): ?CarbonInterface;

    /** Earliest global or branch ACTIVE audit instant; null when never. */
    public function firstAnyActivationAt(string $key): ?CarbonInterface;

    /**
     * Post-activation anomalies (68jn C, 68jm §2.4 layer 4), counts and visit ids only.
     * When $branchIds is a list, only those branches are examined.
     *
     * @param  list<int>|null  $branchIds
     * @return array{null_link: list<int>, mismatch: list<int>, consents: Collection<int, RmeRegistrationConsent>}
     */
    public function visitsSince(CarbonInterface $sinceUtc, ?array $branchIds = null): array;
}
