<?php

namespace App\Modules\ClinicVisit\Repositories;

use App\Modules\ClinicVisit\Interfaces\ClinicVisitRepositoryInterface;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\ClinicVisit\Support\ClinicVisitSequenceLock;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

class ClinicVisitRepository implements ClinicVisitRepositoryInterface
{
    public function paginate(int $branchId, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        return ClinicVisit::query()
            ->with(['patient', 'doctor', 'clinicRoom'])
            ->where('branch_id', $branchId)
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['visit_date'] ?? null, fn ($q, $v) => $q->whereDate('visit_date', $v))
            ->when($filters['search'] ?? null, function ($query, $search) {
                $term = '%'.mb_strtolower($search).'%';
                $query->where(function ($q) use ($term) {
                    $q->whereRaw('LOWER(visit_number) LIKE ?', [$term])
                        ->orWhereHas('patient', fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', [$term]));
                });
            })
            ->orderByDesc('visit_date')
            ->orderBy('queue_number')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function paginateForBranches(array $branchIds, array $filters = [], int $perPage = 15, ?\Closure $scope = null): LengthAwarePaginator
    {
        $query = ClinicVisit::query()
            ->with(['patient', 'doctor', 'clinicRoom', 'branch'])
            ->whereIn('branch_id', $branchIds)
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['visit_date'] ?? null, fn ($q, $v) => $q->whereDate('visit_date', $v))
            // FIX-CLINIC-OPS-BRANCH-CONTEXT-WA-1 (FIX-06) — explicit historical
            // range lookup. Applied on top of the branch scope, never instead of it.
            ->when($filters['date_from'] ?? null, fn ($q, $v) => $q->whereDate('visit_date', '>=', $v))
            ->when($filters['date_to'] ?? null, fn ($q, $v) => $q->whereDate('visit_date', '<=', $v))
            ->when($filters['search'] ?? null, function ($query, $search) {
                $term = '%'.mb_strtolower($search).'%';
                $query->where(function ($q) use ($term) {
                    $q->whereRaw('LOWER(visit_number) LIKE ?', [$term])
                        ->orWhereHas('patient', fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', [$term]));
                });
            })
            ->orderByDesc('visit_date')
            ->orderBy('queue_number');

        if ($scope !== null) {
            $query = $scope($query);
        }

        return $query->paginate($perPage)->withQueryString();
    }

    public function worklistForBranches(array $branchIds, array $filters = [], int $perPage = 20, ?\Closure $scope = null): LengthAwarePaginator
    {
        // DMS-RME-COMPREHENSIVE-CLOSURE-1 PR8 (rule 238 §2, memo M3.2) — the
        // worklist shows the planned treatment; loaded with the page, not per row.
        $query = ClinicVisit::query()
            ->with(['patient', 'doctor', 'clinicRoom', 'branch', 'medicalRecord', 'initialTreatment'])
            ->whereIn('branch_id', $branchIds)
            ->whereNotNull('clinic_room_id')
            ->whereNotIn('status', [
                ClinicVisit::STATUS_CASHIER_PENDING,
                ClinicVisit::STATUS_COMPLETED,
                ClinicVisit::STATUS_CANCELLED,
            ])
            ->when($filters['clinic_room_id'] ?? null, fn ($q, $v) => $q->where('clinic_room_id', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['search'] ?? null, function ($query, $search) {
                $term = '%'.mb_strtolower($search).'%';
                $query->where(function ($q) use ($term) {
                    $q->whereRaw('LOWER(visit_number) LIKE ?', [$term])
                        ->orWhereHas('patient', function ($p) use ($term) {
                            $p->whereRaw('LOWER(name) LIKE ?', [$term])
                                ->orWhereRaw('LOWER(medical_record_number) LIKE ?', [$term]);
                        });
                });
            })
            ->orderByDesc('visit_date')
            ->orderBy('clinic_room_id')
            ->orderBy('queue_number');

        if ($scope !== null) {
            $query = $scope($query);
        }

        return $query->paginate($perPage)->withQueryString();
    }

    public function queueForBranches(array $branchIds, array $filters = [], int $perPage = 20, ?\Closure $scope = null): LengthAwarePaginator
    {
        $query = ClinicVisit::query()
            ->with(['patient', 'doctor', 'clinicRoom', 'branch'])
            ->whereIn('branch_id', $branchIds)
            ->whereNotIn('status', [
                ClinicVisit::STATUS_CASHIER_PENDING,
                ClinicVisit::STATUS_COMPLETED,
                ClinicVisit::STATUS_CANCELLED,
            ])
            ->when(($filters['room_status'] ?? null) === 'unassigned', fn ($q) => $q->whereNull('clinic_room_id'))
            ->when(($filters['room_status'] ?? null) === 'assigned', fn ($q) => $q->whereNotNull('clinic_room_id'))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['visit_date'] ?? null, fn ($q, $v) => $q->whereDate('visit_date', $v))
            ->when($filters['search'] ?? null, function ($query, $search) {
                $term = '%'.mb_strtolower($search).'%';
                $query->where(function ($q) use ($term) {
                    $q->whereRaw('LOWER(visit_number) LIKE ?', [$term])
                        ->orWhereHas('patient', function ($p) use ($term) {
                            $p->whereRaw('LOWER(name) LIKE ?', [$term])
                                ->orWhereRaw('LOWER(medical_record_number) LIKE ?', [$term]);
                        });
                });
            })
            ->orderByDesc('visit_date')
            ->orderBy('queue_number');

        if ($scope !== null) {
            $query = $scope($query);
        }

        return $query->paginate($perPage)->withQueryString();
    }

    public function findInBranch(int $branchId, int $id): ?ClinicVisit
    {
        return ClinicVisit::query()->where('branch_id', $branchId)->find($id);
    }

    public function findForRouteKey(int $id): ?ClinicVisit
    {
        return ClinicVisit::query()->find($id);
    }

    public function lockForUpdate(int $id): ?ClinicVisit
    {
        return ClinicVisit::query()->whereKey($id)->lockForUpdate()->first();
    }

    public function lockForStatusDecision(int $id): ?ClinicVisit
    {
        return ClinicVisit::query()->whereKey($id)->lock('for no key update')->first();
    }

    public function lockVisitSequence(int $branchId): void
    {
        [$classId, $objectId] = ClinicVisitSequenceLock::keyFor($branchId);

        // A transaction-scoped advisory lock taken outside a transaction is
        // released at the end of that single statement and protects nothing.
        if (DB::transactionLevel() < 1) {
            throw new LogicException('The visit sequence lock must be taken inside a transaction.');
        }

        $connection = DB::connection();

        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }

        $connection->statement('select pg_advisory_xact_lock(?, ?)', [$classId, $objectId]);
    }

    /**
     * DMS-RME-COMPREHENSIVE-CLOSURE-1 (OD-5-5) — `pg_advisory_xact_lock(92_005,
     * patient id)`. NEVER RENUMBER this namespace — during a rolling deploy an old
     * and a new process would take different locks for the same patient.
     *
     * Advisory lock namespace inventory (every classid the application uses; each
     * belongs to exactly one lock, and a new lock takes the next unused value):
     *
     *     91_xxx  legacy document slots (LegacyDocumentSlotLock, 91_000 + type)
     *     92_001  visit sequence (ClinicVisitSequenceLock, rule 225)
     *     92_002  RME invoice number (DocumentNumberSequenceLock)
     *     92_003  RME payment number (DocumentNumberSequenceLock)
     *     92_004  visit consent number (DocumentNumberSequenceLock)
     *     92_005  patient encounter decision (this lock)
     *
     * Value, uniqueness and this inventory are pinned by
     * ClinicVisitRegistrationConcurrencyTest (OD-5-5).
     */
    public const PATIENT_ENCOUNTER_LOCK_NAMESPACE = 92_005;

    public function lockPatientEncounterDecision(int $patientId): void
    {
        if ($patientId < 1 || $patientId > ClinicVisitSequenceLock::MAX_OBJID) {
            throw new LogicException('Patient id out of range for the encounter decision lock.');
        }

        // A transaction-scoped advisory lock taken outside a transaction is
        // released at the end of that single statement and protects nothing.
        if (DB::transactionLevel() < 1) {
            throw new LogicException('The patient encounter lock must be taken inside a transaction.');
        }

        $connection = DB::connection();

        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }

        $connection->statement('select pg_advisory_xact_lock(?, ?)', [self::PATIENT_ENCOUNTER_LOCK_NAMESPACE, $patientId]);
    }

    public function nextQueueNumber(int $branchId, Carbon $visitDate): int
    {
        // R5-2 — no row lock: on the day's first registration there is no row
        // to lock, and with rows present PostgreSQL hands a waiting reader the
        // same top row back. Serialisation comes from lockVisitSequence(), which
        // the caller takes first; a FOR UPDATE here only made every same-day
        // visit row block other writers until the registration committed.
        // withTrashed(): UNIQUE(branch_id, visit_date, queue_number) still holds
        // a soft-deleted visit's number, so the MAX must see it too.
        $lastQueueNumber = ClinicVisit::withTrashed()
            ->where('branch_id', $branchId)
            ->whereDate('visit_date', $visitDate->toDateString())
            ->orderByDesc('queue_number')
            ->value('queue_number');

        return ((int) $lastQueueNumber) + 1;
    }

    public function countTodayByBranch(int $branchId, string $date): int
    {
        return ClinicVisit::query()
            ->where('branch_id', $branchId)
            ->whereDate('visit_date', $date)
            ->count();
    }

    public function countByBranchStatus(int $branchId, string $status): int
    {
        return ClinicVisit::query()
            ->where('branch_id', $branchId)
            ->where('status', $status)
            ->count();
    }

    public function countTodayByBranches(array $branchIds, string $date): int
    {
        return ClinicVisit::query()
            ->whereIn('branch_id', $branchIds)
            ->whereDate('visit_date', $date)
            ->count();
    }

    public function countByBranchesStatus(array $branchIds, string $status): int
    {
        return ClinicVisit::query()
            ->whereIn('branch_id', $branchIds)
            ->where('status', $status)
            ->count();
    }

    public function create(array $data): ClinicVisit
    {
        return ClinicVisit::create($data);
    }

    public function update(ClinicVisit $visit, array $data): ClinicVisit
    {
        $visit->update($data);

        return $visit->refresh();
    }

    public function listForPatient(array $branchIds, int $patientId, ?int $excludeVisitId = null): Collection
    {
        return ClinicVisit::query()
            ->with(['doctor', 'initialTreatment'])
            ->whereIn('branch_id', $branchIds)
            ->where('patient_id', $patientId)
            ->when($excludeVisitId !== null, fn ($query) => $query->where('id', '!=', $excludeVisitId))
            ->orderByDesc('visit_date')
            ->orderByDesc('id')
            ->get();
    }

    public function findByIdInBranches(array $branchIds, int $id): ?ClinicVisit
    {
        return ClinicVisit::query()
            ->whereIn('branch_id', $branchIds)
            ->find($id);
    }

    public function findForRegistrationLink(array $branchIds, int $id, bool $sharedLock = false): ?ClinicVisit
    {
        if ($branchIds === []) {
            return null;
        }

        return ClinicVisit::query()
            ->whereIn('branch_id', $branchIds)
            ->when($sharedLock, fn ($query) => $query->sharedLock())
            ->find($id);
    }

    /** Review LOW (DMS-RME-ADJACENT-VISITS-BRANCH-SCOPE-1) — candidates judged per arrow direction. */
    public const ADJACENT_WALK_LIMIT = 100;

    public function adjacentVisitsForPatient(
        array $branchIds,
        ClinicVisit $visit,
        bool $requireMedicalRecord = false,
        ?\Closure $accept = null,
    ): array {
        // DMS-RME-ADJACENT-VISITS-BRANCH-SCOPE-1 — with $accept, walk outward in
        // small ordered chunks and stop at the nearest visit it accepts; a
        // refused visit is skipped, never returned.
        // Review LOW — the walk is bounded: at most ADJACENT_WALK_LIMIT candidates
        // per direction are judged (each costs a policy check); past that the
        // arrow is simply not offered, never a refused visit.
        $nearest = fn ($query) => $accept === null
            ? $query->first()
            : $query->lazy(20)->take(self::ADJACENT_WALK_LIMIT)->first($accept);

        $base = fn () => ClinicVisit::query()
            ->whereIn('branch_id', $branchIds)
            ->where('patient_id', $visit->patient_id)
            ->where('id', '!=', $visit->id)
            ->when($requireMedicalRecord, fn ($query) => $query->whereHas('medicalRecord'));

        // Chronological ordering by (visit_date, id). "Previous" = the most
        // recent visit strictly before the current one; "Next" = the earliest
        // visit strictly after it. Tie-breaking on id keeps same-day visits stable.
        $previous = $base()
            ->where(function ($query) use ($visit) {
                $query->where('visit_date', '<', $visit->visit_date)
                    ->orWhere(function ($q) use ($visit) {
                        $q->where('visit_date', '=', $visit->visit_date)
                            ->where('id', '<', $visit->id);
                    });
            })
            ->orderByDesc('visit_date')
            ->orderByDesc('id');

        $next = $base()
            ->where(function ($query) use ($visit) {
                $query->where('visit_date', '>', $visit->visit_date)
                    ->orWhere(function ($q) use ($visit) {
                        $q->where('visit_date', '=', $visit->visit_date)
                            ->where('id', '>', $visit->id);
                    });
            })
            ->orderBy('visit_date')
            ->orderBy('id');

        return ['previous' => $nearest($previous), 'next' => $nearest($next)];
    }

    /**
     * LEGACY-RME-PDF-1A — the patient's EARLIEST native RME encounter.
     *
     * Excluded, on purpose:
     *  - cancelled visits (they are not a real clinical encounter, matching the
     *    canonical `total_visits` metric and the RM workspace anchor);
     *  - visits without a medical record ("earliest native RME", not "earliest
     *    visit");
     *  - soft-deleted visits and soft-deleted medical records (handled by the
     *    models' SoftDeletes).
     *
     * Legacy archive rows live in their own tables and are therefore never
     * considered here — a legacy record can never become the native reference.
     *
     * Not branch-scoped: see the interface docblock. Ordering is the repo-wide
     * chronological convention (visit_date, id) so same-day visits are stable
     * across PostgreSQL and SQLite.
     */
    public function earliestVisitWithMedicalRecordForPatient(int $patientId): ?ClinicVisit
    {
        return ClinicVisit::query()
            ->where('patient_id', $patientId)
            ->where('status', '!=', ClinicVisit::STATUS_CANCELLED)
            ->whereHas('medicalRecord')
            ->orderBy('visit_date')
            ->orderBy('id')
            ->first();
    }
}
