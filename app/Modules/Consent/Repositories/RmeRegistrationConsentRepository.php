<?php

namespace App\Modules\Consent\Repositories;

use App\Modules\Branch\Services\BranchService;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Consent\Interfaces\RmeRegistrationConsentRepositoryInterface;
use App\Modules\Consent\Models\EnforcementSwitch;
use App\Modules\Consent\Models\EnforcementSwitchBranch;
use App\Modules\Consent\Models\RmeRegistrationConsent;
use App\Support\Clinical\ClinicalClock;
use App\Support\Database\DocumentNumberSequenceLock;
use App\Support\Database\ForeignKeyCatalog;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class RmeRegistrationConsentRepository implements RmeRegistrationConsentRepositoryInterface
{
    public function __construct(
        private readonly BranchService $branches,
        private readonly ClinicalClock $clock,
        private readonly ForeignKeyCatalog $foreignKeys = new ForeignKeyCatalog,
    ) {}

    public function create(array $attributes): RmeRegistrationConsent
    {
        return RmeRegistrationConsent::query()->create($attributes);
    }

    public function find(int $id): ?RmeRegistrationConsent
    {
        return RmeRegistrationConsent::query()->find($id);
    }

    public function deviceExists(int $id): bool
    {
        return DB::table('mst_doctor_devices')->where('id', $id)->exists();
    }

    public function lockForUpdate(int $id): ?RmeRegistrationConsent
    {
        return RmeRegistrationConsent::query()->whereKey($id)->lockForUpdate()->first();
    }

    public function lockConsumingVisit(int $visitId): ?ClinicVisit
    {
        return ClinicVisit::withTrashed()->whereKey($visitId)->lock('for no key update')->first();
    }

    public function lockForShare(int $id): ?RmeRegistrationConsent
    {
        return RmeRegistrationConsent::query()->whereKey($id)->sharedLock()->first();
    }

    public function consumingVisitId(int $consentId): ?int
    {
        $id = ClinicVisit::withTrashed()->where('registration_consent_id', $consentId)->value('id');

        return $id === null ? null : (int) $id;
    }

    public function latestUsableFor(int $patientId, int $branchId, CarbonInterface $fromUtc, CarbonInterface $toUtc, CarbonInterface $nowUtc): ?RmeRegistrationConsent
    {
        return RmeRegistrationConsent::query()
            ->where('patient_id', $patientId)
            ->where('branch_id', $branchId)
            ->whereNull('voided_at')
            ->whereBetween('signed_at', [$fromUtc->format('Y-m-d H:i:s'), $toUtc->format('Y-m-d H:i:s')])
            ->where('valid_until', '>=', $nowUtc->format('Y-m-d H:i:s'))
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('trx_clinic_visits')
                    ->whereColumn('trx_clinic_visits.registration_consent_id', 'trx_rme_registration_consents.id');
            })
            ->orderByDesc('signed_at')
            ->orderByDesc('id')
            ->first();
    }

    public function latestFor(int $patientId, int $branchId): ?RmeRegistrationConsent
    {
        return RmeRegistrationConsent::query()
            ->where('patient_id', $patientId)
            ->where('branch_id', $branchId)
            ->orderByDesc('signed_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * The General Consent sequence shares the visit-consent namespace of
     * DocumentNumberSequenceLock (92_004) on purpose: no new advisory-lock
     * namespace is introduced (the inventory is pinned by tests), and the two
     * consent sequences of one month merely serialise together. Taken BEFORE the
     * highest number is read, released at COMMIT/ROLLBACK.
     */
    public function lockNumberSequence(string $month): void
    {
        DocumentNumberSequenceLock::acquire(DocumentNumberSequenceLock::RME_VISIT_CONSENT, $month);
    }

    public function latestConsentNumberForMonth(string $month): ?string
    {
        return RmeRegistrationConsent::query()
            ->where('consent_number', 'like', 'GC-'.$month.'-%')
            ->orderByDesc('consent_number')
            ->value('consent_number');
    }

    public function enforcementSwitch(string $key): ?EnforcementSwitch
    {
        return EnforcementSwitch::query()->where('key', $key)->first();
    }

    public function branchEnforcementSwitch(string $key, int $branchId): ?EnforcementSwitchBranch
    {
        if (! Schema::hasTable('sys_enforcement_switch_branches')) {
            return null;
        }

        return EnforcementSwitchBranch::query()
            ->where('switch_key', $key)
            ->where('branch_id', $branchId)
            ->first();
    }

    public function branchEnforcementSwitches(string $key): Collection
    {
        if (! Schema::hasTable('sys_enforcement_switch_branches')) {
            return collect();
        }

        return EnforcementSwitchBranch::query()->where('switch_key', $key)->orderBy('branch_id')->get();
    }

    public function visitReferenceSummary(int $visitId, array $known): array
    {
        $counts = [];
        $unknown = [];

        foreach ($this->visitForeignKeys() as $reference) {
            if (! array_key_exists($reference, $known)) {
                $unknown[] = $reference;

                continue;
            }

            if ($known[$reference] === false) {
                continue;
            }

            [$table, $column] = explode('.', $reference, 2);
            $query = DB::table($table)->where($column, $visitId);

            if (is_array($known[$reference])) {
                [$except, $value] = $known[$reference];
                $query->where(fn ($q) => $q->where($except, '<>', $value)->orWhereNull($except));
            }

            $count = $query->count();

            if ($count > 0) {
                $counts[$reference] = $count;
            }
        }

        sort($unknown);
        ksort($counts);

        return ['counts' => $counts, 'unknown' => array_values(array_unique($unknown))];
    }

    public function openQueueCountAtRmeBranches(): int
    {
        return $this->openQueueCountAtBranches($this->branches->rmeEnabledIds());
    }

    public function openQueueCountAtBranches(array $branchIds): int
    {
        if ($branchIds === []) {
            return 0;
        }

        return ClinicVisit::query()
            ->whereIn('branch_id', $branchIds)
            ->whereIn('status', [ClinicVisit::STATUS_REGISTERED, ClinicVisit::STATUS_WAITING])
            ->count();
    }

    public const SWITCH_AUDIT_ENTITY = 'sys_enforcement_switches';

    public const BRANCH_SWITCH_AUDIT_ENTITY = 'sys_enforcement_switch_branches';

    public const SWITCH_AUDIT_ACTION = 'ENFORCEMENT_SWITCH_CHANGED';

    public function applySwitch(string $connection, string $key, string $state, string $reason, ?int $actorId, ?string $activationRef, array $rmeBranchIds, bool $requireEmptyQueue): array
    {
        // Never INACTIVE (68jo AM-1), whatever the caller decided before.
        if (! in_array($state, [EnforcementSwitch::STATE_ACTIVE, EnforcementSwitch::STATE_SUSPENDED], true)) {
            throw new RuntimeException('The switch moves only to ACTIVE or SUSPENDED (68jo AM-1).');
        }

        $db = DB::connection($connection);

        return $db->transaction(function () use ($db, $key, $state, $reason, $actorId, $activationRef, $rmeBranchIds, $requireEmptyQueue): array {
            $now = now()->utc()->format('Y-m-d H:i:s');

            if ($requireEmptyQueue) {
                // OD-PVC-7 — decided under a lock that holds every visit write
                // (registration, status change) until this transaction ends, so no
                // visit can enter the queue between the count and the switch.
                if ($db->getDriverName() === 'pgsql') {
                    $db->statement("SET LOCAL lock_timeout = '5s'");
                    $db->statement('LOCK TABLE trx_clinic_visits IN SHARE MODE');
                }

                $open = $rmeBranchIds === [] ? 0 : $db->table('trx_clinic_visits')
                    ->whereIn('branch_id', $rmeBranchIds)
                    ->whereIn('status', [ClinicVisit::STATUS_REGISTERED, ClinicVisit::STATUS_WAITING])
                    ->whereNull('deleted_at')
                    ->count();

                if ($open > 0) {
                    throw new RuntimeException("{$open} visit(s) are registered or waiting at an RME branch; activation is refused until the queue is empty (OD-PVC-7).");
                }
            }

            $row = $db->table('sys_enforcement_switches')->where('key', $key)->lockForUpdate()->first();
            $previous = $row === null ? null : (string) $row->state;

            $values = [
                'state' => $state,
                'changed_at' => $now,
                'changed_by' => $actorId,
                'reason' => $reason,
                'activation_ref' => $activationRef,
                'updated_at' => $now,
            ];

            if ($row === null) {
                $id = (int) $db->table('sys_enforcement_switches')->insertGetId($values + ['key' => $key, 'created_at' => $now]);
            } else {
                $id = (int) $row->id;
                $db->table('sys_enforcement_switches')->where('id', $id)->update($values);
            }

            // Append-only audit (rule 248 layer 1): states and the reason's length,
            // never the reason text (it stays on the switch row).
            $db->table('sys_audit_logs')->insert([
                'entity_type' => self::SWITCH_AUDIT_ENTITY,
                'entity_id' => $id,
                'action' => self::SWITCH_AUDIT_ACTION,
                'old_values' => json_encode(['key' => $key, 'state' => $previous ?? EnforcementSwitch::STATE_INACTIVE]),
                'new_values' => json_encode(['key' => $key, 'state' => $state, 'reason_length' => mb_strlen($reason), 'activation_ref' => $activationRef]),
                'performed_by' => $actorId,
                'performed_at' => $now,
                'ip_address' => null,
                'user_agent' => 'artisan',
                'created_at' => $now,
            ]);

            return ['previous' => $previous, 'switch_id' => $id];
        });
    }

    public function applyBranchSwitch(string $connection, string $key, int $branchId, string $state, string $reason, ?int $actorId, ?string $activationRef, bool $requireEmptyQueue): array
    {
        if (! in_array($state, [EnforcementSwitch::STATE_ACTIVE, EnforcementSwitch::STATE_SUSPENDED], true)) {
            throw new RuntimeException('The switch moves only to ACTIVE or SUSPENDED (68jo AM-1).');
        }

        $db = DB::connection($connection);

        return $db->transaction(function () use ($db, $key, $branchId, $state, $reason, $actorId, $activationRef, $requireEmptyQueue): array {
            $now = now()->utc()->format('Y-m-d H:i:s');

            if ($requireEmptyQueue) {
                if ($db->getDriverName() === 'pgsql') {
                    $db->statement("SET LOCAL lock_timeout = '5s'");
                    $db->statement('LOCK TABLE trx_clinic_visits IN SHARE MODE');
                }

                $open = $db->table('trx_clinic_visits')
                    ->where('branch_id', $branchId)
                    ->whereIn('status', [ClinicVisit::STATUS_REGISTERED, ClinicVisit::STATUS_WAITING])
                    ->whereNull('deleted_at')
                    ->count();

                if ($open > 0) {
                    throw new RuntimeException("{$open} visit(s) are registered or waiting at this branch; activation is refused until the queue is empty (OD-PVC-7).");
                }
            }

            $row = $db->table('sys_enforcement_switch_branches')
                ->where('switch_key', $key)
                ->where('branch_id', $branchId)
                ->lockForUpdate()
                ->first();
            $previous = $row === null ? null : (string) $row->state;

            $values = [
                'state' => $state,
                'changed_at' => $now,
                'changed_by' => $actorId,
                'reason' => $reason,
                'activation_ref' => $activationRef,
                'updated_at' => $now,
            ];

            if ($row === null) {
                $id = (int) $db->table('sys_enforcement_switch_branches')->insertGetId($values + [
                    'switch_key' => $key,
                    'branch_id' => $branchId,
                    'created_at' => $now,
                ]);
            } else {
                $id = (int) $row->id;
                $db->table('sys_enforcement_switch_branches')->where('id', $id)->update($values);
            }

            $db->table('sys_audit_logs')->insert([
                'entity_type' => self::BRANCH_SWITCH_AUDIT_ENTITY,
                'entity_id' => $id,
                'action' => self::SWITCH_AUDIT_ACTION,
                'old_values' => json_encode(['key' => $key, 'branch_id' => $branchId, 'state' => $previous ?? EnforcementSwitch::STATE_INACTIVE]),
                'new_values' => json_encode(['key' => $key, 'branch_id' => $branchId, 'state' => $state, 'reason_length' => mb_strlen($reason), 'activation_ref' => $activationRef]),
                'performed_by' => $actorId,
                'performed_at' => $now,
                'ip_address' => null,
                'user_agent' => 'artisan',
                'created_at' => $now,
            ]);

            return ['previous' => $previous, 'switch_id' => $id];
        });
    }

    public function firstActivationAt(string $key): ?CarbonInterface
    {
        return $this->firstActivationAtFromAudit(self::SWITCH_AUDIT_ENTITY, $key, null);
    }

    public function firstAnyActivationAt(string $key): ?CarbonInterface
    {
        $global = $this->firstActivationAt($key);
        $branch = $this->firstActivationAtFromAudit(self::BRANCH_SWITCH_AUDIT_ENTITY, $key, null);

        if ($global === null) {
            return $branch;
        }

        if ($branch === null) {
            return $global;
        }

        return $global->lessThanOrEqualTo($branch) ? $global : $branch;
    }

    private function firstActivationAtFromAudit(string $entity, string $key, ?int $branchId): ?CarbonInterface
    {
        $rows = DB::table('sys_audit_logs')
            ->where('entity_type', $entity)
            ->where('action', self::SWITCH_AUDIT_ACTION)
            ->orderBy('performed_at')
            ->orderBy('id')
            ->get(['performed_at', 'new_values']);

        foreach ($rows as $row) {
            $values = json_decode((string) $row->new_values, true);

            if (! is_array($values) || ($values['key'] ?? null) !== $key || ($values['state'] ?? null) !== EnforcementSwitch::STATE_ACTIVE) {
                continue;
            }

            if ($branchId !== null && (int) ($values['branch_id'] ?? 0) !== $branchId) {
                continue;
            }

            return CarbonImmutable::parse((string) $row->performed_at, 'UTC');
        }

        return null;
    }

    public function visitsSince(CarbonInterface $sinceUtc, ?array $branchIds = null): array
    {
        $since = $sinceUtc->format('Y-m-d H:i:s');

        $nullLinkQuery = ClinicVisit::withTrashed()
            ->where('created_at', '>=', $since)
            ->whereNull('registration_consent_id');

        if (is_array($branchIds)) {
            $nullLinkQuery->whereIn('branch_id', $branchIds === [] ? [0] : $branchIds);
        }

        $nullLink = $nullLinkQuery
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $linkedQuery = DB::table('trx_clinic_visits as v')
            ->join('trx_rme_registration_consents as c', 'c.id', '=', 'v.registration_consent_id')
            ->where('v.created_at', '>=', $since);

        if (is_array($branchIds)) {
            $linkedQuery->whereIn('v.branch_id', $branchIds === [] ? [0] : $branchIds);
        }

        $linked = $linkedQuery
            ->select(['v.id as visit_id', 'v.patient_id', 'v.branch_id', 'v.visit_date', 'c.id as consent_id', 'c.patient_id as consent_patient_id', 'c.branch_id as consent_branch_id', 'c.signed_at'])
            ->orderBy('v.id')
            ->get();

        $mismatch = [];
        $consentIds = [];

        foreach ($linked as $row) {
            $consentIds[] = (int) $row->consent_id;
            // A stored timestamp is UTC; its clinical day comes from the clock (CG-12).
            $signedDay = $this->clock->toClinicalDateString((string) $row->signed_at);

            if ((int) $row->patient_id !== (int) $row->consent_patient_id
                || (int) $row->branch_id !== (int) $row->consent_branch_id
                || substr((string) $row->visit_date, 0, 10) !== $signedDay) {
                $mismatch[] = (int) $row->visit_id;
            }
        }

        /** @var Collection<int, RmeRegistrationConsent> $consents */
        $consents = $consentIds === []
            ? collect()
            : RmeRegistrationConsent::query()->whereKey($consentIds)->orderBy('id')->get();

        return ['null_link' => $nullLink, 'mismatch' => $mismatch, 'consents' => $consents];
    }

    /**
     * Every column, as `table.column` (prefixed with its schema when outside the
     * current one), covered by a foreign key that references trx_clinic_visits.
     * Read from pg_catalog (ForeignKeyCatalog: the answer does not depend on who
     * owns the tables), as PatientMergeOwnershipRepository does for patients.
     *
     * @return list<string>
     */
    private function visitForeignKeys(): array
    {
        $connection = DB::connection();

        if ($connection->getDriverName() === 'pgsql') {
            return collect($this->foreignKeys->referencesTo('trx_clinic_visits', $connection))
                ->map(fn (array $fk): string => ($fk['in_current_schema'] ? '' : $fk['schema'].'.').$fk['table'].'.'.$fk['column'])
                ->unique()
                ->values()
                ->all();
        }

        $references = [];

        foreach (Schema::getTables() as $table) {
            foreach (Schema::getForeignKeys($table['name']) as $foreignKey) {
                if (($foreignKey['foreign_table'] ?? null) !== 'trx_clinic_visits') {
                    continue;
                }

                foreach ($foreignKey['columns'] as $column) {
                    $references[] = $table['name'].'.'.$column;
                }
            }
        }

        return array_values(array_unique($references));
    }
}
