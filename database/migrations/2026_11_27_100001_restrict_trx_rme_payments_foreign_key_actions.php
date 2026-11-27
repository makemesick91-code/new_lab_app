<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| DMS-SPN4-READY-PILOT-1 R6-B3 follow-up N5 (owner decisions 2026-11-27:
| OD-N5-1 RESTRICT on all six keys, OD-N5-3 the check reports DRIFT, OD-N5-7
| ships in the A0 release, before R6-D).
|
| trx_rme_payments is APPEND_ONLY_WITH_COLUMNS for the runtime (patient_id and
| updated_at only; RmePayment::MUTABLE_ATTRIBUTES) and has no guard trigger. A
| referential action runs with the referencing table owner's rights, so before
| this migration:
| - a parent key change (ON UPDATE CASCADE, all six keys) rewrote branch_id,
|   rme_invoice_id, clinic_visit_id, patient_id, cashier_id or payment_method_id;
| - a hard delete of a payment method (ON DELETE SET NULL) erased the method of
|   every payment that used it;
| each on a row the runtime itself may not update (rule 189 §6, rule 188 §9).
|
| After it every key is ON UPDATE RESTRICT ON DELETE RESTRICT: a parent that a
| payment references can be neither re-keyed nor hard-deleted. No application
| path does either: parents are soft-deleted, ids never change, and patient
| merge re-points patient_id on the payment row itself, through the column
| grant. RESTRICT, not NO ACTION: NO ACTION checks at the end of the statement,
| so a statement that hands the old key to another parent row would re-attribute
| the payment without touching it.
|
| The payment method key restricting on delete encodes OD-N5-2 (provisional): a
| method that any payment used is retired by soft delete or is_active = false,
| never hard-deleted. A method no payment used can still be hard-deleted.
|
| PostgreSQL only, like rule 248 layer 1; on SQLite the create migration's keys
| stay. Additive: the same names, columns and referenced tables; only the
| actions change. No row is changed. Every name is resolved through the
| connection's search_path, as in 2026_11_23_100001, and a key counts as the
| expected one only when its referenced table is in the payments' own schema.
|
| Locks, as in 2026_11_23_100001 (rule 248 layer 1): dropping a foreign key takes
| ACCESS EXCLUSIVE on trx_rme_payments AND on the referenced table (users,
| mst_patients, ...). So, per key, each step commits on its own under a
| lock_timeout:
| 1. the swap to the new actions, NOT VALID (no scan; milliseconds);
| 2. VALIDATE CONSTRAINT (SHARE UPDATE EXCLUSIVE on the payments, ROW SHARE on
|    the parent: reads and writes go on).
| A lock that cannot be taken in time fails the migration; every step is
| idempotent, so it simply runs again (a key left NOT VALID is validated then).
| A key whose shape is neither the previous nor the target one, or a missing
| key, is refused: drift is escalated, never overwritten.
*/
return new class extends Migration
{
    /** Each step commits on its own (see Locks above). */
    public $withinTransaction = false;

    private const LOCK_TIMEOUT = '5s';

    private const TABLE = 'trx_rme_payments';

    /** @var array{0: string, 1: string} ON UPDATE, ON DELETE */
    private const TARGET = ['RESTRICT', 'RESTRICT'];

    /** @var array<string, string> referential action => pg_constraint code */
    private const CODES = ['NO ACTION' => 'a', 'RESTRICT' => 'r', 'CASCADE' => 'c', 'SET NULL' => 'n', 'SET DEFAULT' => 'd'];

    /** @var array<string, array{0: string, 1: string, 2: string, 3: string}> constraint => [column, referenced table, previous ON UPDATE, previous ON DELETE] */
    private const FOREIGN_KEYS = [
        'trx_rme_payments_branch_id_foreign' => ['branch_id', 'mst_branches', 'CASCADE', 'RESTRICT'],
        'trx_rme_payments_rme_invoice_id_foreign' => ['rme_invoice_id', 'trx_rme_invoices', 'CASCADE', 'RESTRICT'],
        'trx_rme_payments_clinic_visit_id_foreign' => ['clinic_visit_id', 'trx_clinic_visits', 'CASCADE', 'RESTRICT'],
        'trx_rme_payments_patient_id_foreign' => ['patient_id', 'mst_patients', 'CASCADE', 'RESTRICT'],
        'trx_rme_payments_cashier_id_foreign' => ['cashier_id', 'users', 'CASCADE', 'RESTRICT'],
        'trx_rme_payments_payment_method_id_foreign' => ['payment_method_id', 'mst_payment_methods', 'CASCADE', 'SET NULL'],
    ];

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::FOREIGN_KEYS as $constraint => [$column, $referenced, $previousUpdate, $previousDelete]) {
            $this->swap($constraint, $column, $referenced, [$previousUpdate, $previousDelete], self::TARGET);
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::FOREIGN_KEYS as $constraint => [$column, $referenced, $previousUpdate, $previousDelete]) {
            $this->swap($constraint, $column, $referenced, self::TARGET, [$previousUpdate, $previousDelete]);
        }
    }

    /**
     * Swaps one key from $from to $to (NOT VALID), then validates it, each in its own step.
     *
     * @param  array{0: string, 1: string}  $from
     * @param  array{0: string, 1: string}  $to
     */
    private function swap(string $constraint, string $column, string $referenced, array $from, array $to): void
    {
        $table = self::TABLE;

        $this->step(function () use ($table, $constraint, $column, $referenced, $from, $to): void {
            $shape = $this->shape($constraint);
            if ($shape === $this->expectedShape($column, $referenced, $to)) {
                return;
            }
            if ($shape !== $this->expectedShape($column, $referenced, $from)) {
                throw new RuntimeException("{$constraint} has neither the previous nor the target shape (found: ".($shape ?? 'missing').'); refusing to replace it (escalate the drift).');
            }

            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$constraint}");
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$constraint} FOREIGN KEY ({$column}) REFERENCES {$referenced} (id) ON UPDATE {$to[0]} ON DELETE {$to[1]} NOT VALID");
        });

        $this->step(function () use ($table, $constraint): void {
            DB::statement("ALTER TABLE {$table} VALIDATE CONSTRAINT {$constraint}");
        });
    }

    /** One short transaction under a lock timeout; a savepoint when already inside one (tests). */
    private function step(Closure $work): void
    {
        DB::transaction(function () use ($work): void {
            DB::statement("SET LOCAL lock_timeout = '".self::LOCK_TIMEOUT."'");
            $work();
        });
    }

    /** The key's shape from pg_catalog (independent of NOT VALID), or null when it is missing. */
    private function shape(string $constraint): ?string
    {
        $row = DB::selectOne(<<<'SQL'
            SELECT a.attname || ' -> ' || pc.relname || '(' || pa.attname || ')'
                   || ' same_schema=' || (pc.relnamespace = c.relnamespace)::text
                   || ' update=' || k.confupdtype::text || ' delete=' || k.confdeltype::text
                   || ' match=' || k.confmatchtype::text || ' deferrable=' || k.condeferrable::text
                   || ' columns=' || pg_catalog.cardinality(k.conkey)::text || '/' || pg_catalog.cardinality(k.confkey)::text AS shape
            FROM pg_catalog.pg_constraint k
            JOIN pg_catalog.pg_class c ON c.oid = k.conrelid
            JOIN pg_catalog.pg_class pc ON pc.oid = k.confrelid
            JOIN pg_catalog.pg_attribute a ON a.attrelid = k.conrelid AND a.attnum = k.conkey[1]
            JOIN pg_catalog.pg_attribute pa ON pa.attrelid = k.confrelid AND pa.attnum = k.confkey[1]
            WHERE k.contype = 'f' AND k.conname = ? AND k.conrelid = ?::regclass
            SQL, [$constraint, self::TABLE]);

        return $row === null ? null : (string) $row->shape;
    }

    /** @param  array{0: string, 1: string}  $actions */
    private function expectedShape(string $column, string $referenced, array $actions): string
    {
        return "{$column} -> {$referenced}(id) same_schema=true update=".self::CODES[$actions[0]].' delete='.self::CODES[$actions[1]].' match=s deferrable=false columns=1/1';
    }
};
