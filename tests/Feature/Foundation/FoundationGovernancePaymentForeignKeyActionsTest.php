<?php

/*
| DMS-SPN4-READY-PILOT-1 R6-B3 follow-up N5 (owner decisions OD-N5-1, OD-N5-3,
| 2026-11-27): the six foreign keys of trx_rme_payments are ON UPDATE RESTRICT
| ON DELETE RESTRICT (migration 2026_11_27_100001).
|
| A referential action runs with the payments owner's rights, so a CASCADE or
| SET NULL let a runtime that may update only patient_id and updated_at rewrite
| a payment's branch, invoice, visit, patient, cashier or method by re-keying
| or hard-deleting the parent. These tests pin that:
| - every key restricts, validated, with the same name, column and parent;
| - re-keying or hard-deleting a referenced parent is refused (23503, naming the
|   key) and leaves the payment row unchanged, also for a non-owner runtime role
|   holding the payment class grants (RESTRICT refuses whatever the role);
| - the normal workflows still pass: soft deletes, a branch code change, a
|   visit cancellation, a method rename, a hard delete of an unused method, a
|   new payment, and the patient-merge re-point of patient_id;
| - the migration is idempotent, recovers a half-applied key, refuses a key of
|   any other shape (or a missing key) before its first DDL statement, so no key
|   is switched, prints its DDL under --pretend without a false drift, and
|   down() restores the create migration's exact definitions.
|
| PostgreSQL only (the migration returns early on SQLite): elsewhere these cases
| SKIP with a visible reason, never pass. Synthetic rows only. Selected by the
| `FoundationGovernance` critical-gate token in both runner variants, and
| declared in critical_gate_mandatory_suites (CG-19). Helper prefix `fgpfk`.
*/

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Patient\Models\Patient;
use App\Modules\PaymentMethod\Models\PaymentMethod;
use App\Modules\RmeInvoice\Models\RmeInvoice;
use App\Support\Database\RuntimePrivilegeRegistry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\Database\NonOwnerRole;

const FGPFK_MIGRATION = '2026_11_27_100001_restrict_trx_rme_payments_foreign_key_actions';

/** constraint => [column, parent table] */
const FGPFK_KEYS = [
    'trx_rme_payments_branch_id_foreign' => ['branch_id', 'mst_branches'],
    'trx_rme_payments_cashier_id_foreign' => ['cashier_id', 'users'],
    'trx_rme_payments_clinic_visit_id_foreign' => ['clinic_visit_id', 'trx_clinic_visits'],
    'trx_rme_payments_patient_id_foreign' => ['patient_id', 'mst_patients'],
    'trx_rme_payments_payment_method_id_foreign' => ['payment_method_id', 'mst_payment_methods'],
    'trx_rme_payments_rme_invoice_id_foreign' => ['rme_invoice_id', 'trx_rme_invoices'],
];

/** The definitions the create migration (2026_06_14_200003) produced, as pg_get_constraintdef prints them. */
const FGPFK_ORIGINAL = [
    'trx_rme_payments_branch_id_foreign' => 'FOREIGN KEY (branch_id) REFERENCES mst_branches(id) ON UPDATE CASCADE ON DELETE RESTRICT',
    'trx_rme_payments_cashier_id_foreign' => 'FOREIGN KEY (cashier_id) REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT',
    'trx_rme_payments_clinic_visit_id_foreign' => 'FOREIGN KEY (clinic_visit_id) REFERENCES trx_clinic_visits(id) ON UPDATE CASCADE ON DELETE RESTRICT',
    'trx_rme_payments_patient_id_foreign' => 'FOREIGN KEY (patient_id) REFERENCES mst_patients(id) ON UPDATE CASCADE ON DELETE RESTRICT',
    'trx_rme_payments_payment_method_id_foreign' => 'FOREIGN KEY (payment_method_id) REFERENCES mst_payment_methods(id) ON UPDATE CASCADE ON DELETE SET NULL',
    'trx_rme_payments_rme_invoice_id_foreign' => 'FOREIGN KEY (rme_invoice_id) REFERENCES trx_rme_invoices(id) ON UPDATE CASCADE ON DELETE RESTRICT',
];

function fgpfkPg(): bool
{
    return DB::getDriverName() === 'pgsql';
}

function fgpfkMigration(): object
{
    return require database_path('migrations/'.FGPFK_MIGRATION.'.php');
}

/** @return array<string, string> constraint => pg_get_constraintdef (which ends in ' NOT VALID' while unvalidated) */
function fgpfkDefinitions(): array
{
    return collect(DB::select(<<<'SQL'
        SELECT conname, pg_get_constraintdef(oid) AS def
        FROM pg_constraint WHERE conrelid = 'trx_rme_payments'::regclass AND contype = 'f' ORDER BY conname
        SQL))->pluck('def', 'conname')->all();
}

/** @return array<string, string> every key restricting on update and delete, validated */
function fgpfkTarget(): array
{
    return collect(FGPFK_KEYS)->map(fn (array $key): string => "FOREIGN KEY ({$key[0]}) REFERENCES {$key[1]}(id) ON UPDATE RESTRICT ON DELETE RESTRICT")->all();
}

/** The SQLSTATE and message $statement fails with, inside a savepoint; null when it succeeds. */
function fgpfkRefusal(Closure $statement): ?array
{
    try {
        DB::transaction($statement);
    } catch (QueryException $exception) {
        return [(string) ($exception->errorInfo[0] ?? $exception->getCode()), $exception->getMessage()];
    }

    return null;
}

/** Replaces one payment key with the given definition (fixture for drift and half-applied states). */
function fgpfkReplace(string $constraint, ?string $definition): void
{
    DB::statement("ALTER TABLE trx_rme_payments DROP CONSTRAINT IF EXISTS {$constraint}");
    if ($definition !== null) {
        DB::statement("ALTER TABLE trx_rme_payments ADD CONSTRAINT {$constraint} {$definition}");
    }
}

/**
 * A synthetic payment whose six parents are referenced by this payment only, so a
 * refusal can come from no other key. Inserted through the query builder, as the
 * oversight and receivable suites do.
 *
 * @return array{0: int, 1: array<string, int>} the payment id and its parent ids by column
 */
function fgpfkPayment(): array
{
    $parents = [
        'branch_id' => Branch::factory()->create()->id,
        'rme_invoice_id' => RmeInvoice::factory()->unpaid()->create()->id,
        'clinic_visit_id' => ClinicVisit::factory()->create()->id,
        'patient_id' => Patient::factory()->create()->id,
        'cashier_id' => User::factory()->create()->id,
        'payment_method_id' => PaymentMethod::factory()->create()->id,
    ];
    $id = (int) DB::table('trx_rme_payments')->insertGetId($parents + [
        'payment_number' => 'N5-SYN-'.bin2hex(random_bytes(5)),
        'amount' => '1000.00',
        'paid_at' => now(),
        'notes' => 'N5 SYNTHETIC',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return [$id, $parents];
}

/** @return array<string, mixed> every column of the payment row */
function fgpfkRow(int $id): array
{
    return (array) DB::table('trx_rme_payments')->where('id', $id)->first();
}

/** @return array<string, array{0: string, 1: string, 2: string}> constraint => [constraint, column, parent] */
function fgpfkKeyCases(): array
{
    return collect(FGPFK_KEYS)->map(fn (array $key, string $constraint): array => [$constraint, $key[0], $key[1]])->all();
}

// --- Selection and static checks (every driver) ------------------------------------

it('is declared a critical-gate suite (CG-19)', function () {
    expect(config('ci_runner.critical_gate_mandatory_suites'))->toContain('tests/Feature/Foundation/FoundationGovernancePaymentForeignKeyActionsTest.php');
});

it('commits each step on its own and runs no privilege or role SQL', function () {
    $errors = array_filter((new RuntimePrivilegeRegistry)->forbiddenSqlErrors(), fn (string $e): bool => str_contains($e, FGPFK_MIGRATION));

    expect(fgpfkMigration()->withinTransaction)->toBeFalse()
        ->and($errors)->toBe([]);
});

// --- Catalog ------------------------------------------------------------------------

it('restricts every payment foreign key on update and on delete, validated, with the same name, column and parent', function () {
    $keys = collect(DB::select(<<<'SQL'
        SELECT conname, confupdtype::text || confdeltype::text AS actions, convalidated, condeferrable
        FROM pg_constraint WHERE conrelid = 'trx_rme_payments'::regclass AND contype = 'f' ORDER BY conname
        SQL))->keyBy('conname');

    expect(fgpfkDefinitions())->toBe(fgpfkTarget())
        ->and($keys->pluck('actions')->unique()->values()->all())->toBe(['rr'])
        ->and($keys->every(fn (object $k): bool => $k->convalidated === true && $k->condeferrable === false))->toBeTrue();
})->skip(fn () => ! fgpfkPg(), 'PostgreSQL foreign-key actions (the migration returns early on SQLite)');

// --- Refusals -----------------------------------------------------------------------

it('refuses re-keying a parent a payment references, and leaves the payment unchanged', function (string $constraint, string $column, string $parent) {
    [$id, $parents] = fgpfkPayment();
    $before = fgpfkRow($id);

    $refusal = fgpfkRefusal(fn () => DB::table($parent)->where('id', $parents[$column])->update(['id' => $parents[$column] + 900000000]));

    expect($refusal[0] ?? 'ACCEPTED')->toBe('23503')
        ->and($refusal[1] ?? '')->toContain($constraint)
        ->and(fgpfkRow($id))->toBe($before)
        ->and(DB::table($parent)->where('id', $parents[$column])->exists())->toBeTrue();
})->with(fgpfkKeyCases())->skip(fn () => ! fgpfkPg(), 'PostgreSQL foreign-key actions (the migration returns early on SQLite)');

it('refuses hard-deleting a parent a payment references, and never nulls the payment method', function (string $constraint, string $column, string $parent) {
    [$id, $parents] = fgpfkPayment();
    $before = fgpfkRow($id);

    $refusal = fgpfkRefusal(fn () => DB::table($parent)->where('id', $parents[$column])->delete());

    expect($refusal[0] ?? 'ACCEPTED')->toBe('23503')
        ->and($refusal[1] ?? '')->toContain($constraint)
        ->and(fgpfkRow($id))->toBe($before)
        ->and((int) DB::table('trx_rme_payments')->where('id', $id)->value($column))->toBe($parents[$column]);
})->with(fgpfkKeyCases())->skip(fn () => ! fgpfkPg(), 'PostgreSQL foreign-key actions (the migration returns early on SQLite)');

it('refuses the same for a non-owner runtime role holding the payment class grants, which still cannot update other payment columns', function () {
    if ($reason = NonOwnerRole::unavailableReason()) {
        $this->markTestSkipped($reason);
    }

    [$id, $parents] = fgpfkPayment();
    $before = fgpfkRow($id);
    $otherPatient = Patient::factory()->create()->id;
    $role = NonOwnerRole::create();
    // The payment class (APPEND_ONLY_WITH_COLUMNS: patient_id, updated_at), as rule 245 grants it;
    // DML on every parent, as FULL_DML grants it.
    DB::statement("REVOKE UPDATE, DELETE ON trx_rme_payments FROM \"{$role}\"");
    DB::statement("GRANT UPDATE (patient_id, updated_at) ON trx_rme_payments TO \"{$role}\"");

    $results = NonOwnerRole::run($role, function () use ($id, $parents, $otherPatient): array {
        $results = [];
        foreach (FGPFK_KEYS as $constraint => [$column, $parent]) {
            $results["re-key {$parent}"] = [$constraint, fgpfkRefusal(fn () => DB::table($parent)->where('id', $parents[$column])->update(['id' => $parents[$column] + 900000000]))];
            $results["delete {$parent}"] = [$constraint, fgpfkRefusal(fn () => DB::table($parent)->where('id', $parents[$column])->delete())];
        }
        $results['update branch_id'] = fgpfkRefusal(fn () => DB::table('trx_rme_payments')->where('id', $id)->update(['branch_id' => $parents['branch_id']]));
        $results['update payment_method_id'] = fgpfkRefusal(fn () => DB::table('trx_rme_payments')->where('id', $id)->update(['payment_method_id' => null]));
        $results['delete payment'] = fgpfkRefusal(fn () => DB::table('trx_rme_payments')->where('id', $id)->delete());
        // The patient-merge re-point (PatientMergeOwnershipRepository::reassign) through the column grant.
        $results['re-point patient_id'] = fgpfkRefusal(fn () => DB::table('trx_rme_payments')->where('id', $id)->update(['patient_id' => $otherPatient, 'updated_at' => now()]));

        return $results;
    });

    foreach (FGPFK_KEYS as $constraint => [, $parent]) {
        foreach (["re-key {$parent}", "delete {$parent}"] as $probe) {
            expect($results[$probe][1][0] ?? 'ACCEPTED')->toBe('23503', $probe)
                ->and($results[$probe][1][1] ?? '')->toContain($constraint);
        }
    }
    expect($results['update branch_id'][0] ?? 'ACCEPTED')->toBe('42501')
        ->and($results['update payment_method_id'][0] ?? 'ACCEPTED')->toBe('42501')
        ->and($results['delete payment'][0] ?? 'ACCEPTED')->toBe('42501')
        ->and($results['re-point patient_id'])->toBeNull()
        ->and(array_diff_key(fgpfkRow($id), ['patient_id' => 0, 'updated_at' => 0]))->toBe(array_diff_key($before, ['patient_id' => 0, 'updated_at' => 0]))
        ->and((int) fgpfkRow($id)['patient_id'])->toBe($otherPatient);
});

// --- Workflows that must keep working -------------------------------------------------

it('keeps soft deletes, a branch code change, a visit cancellation, a method rename, an unused method purge, a new payment and the merge re-point working', function () {
    [$id, $parents] = fgpfkPayment();
    $before = fgpfkRow($id);
    $otherPatient = Patient::factory()->create()->id;
    $unusedMethod = PaymentMethod::factory()->create();

    DB::table('mst_payment_methods')->where('id', $parents['payment_method_id'])->update(['name' => 'N5 SYNTHETIC renamed method']);
    DB::table('mst_branches')->where('id', $parents['branch_id'])->update(['code' => 'BR-N5'.strtoupper(bin2hex(random_bytes(2)))]);
    DB::table('trx_clinic_visits')->where('id', $parents['clinic_visit_id'])->update(['status' => ClinicVisit::STATUS_CANCELLED, 'cancelled_at' => now()]);

    expect(PaymentMethod::query()->findOrFail($parents['payment_method_id'])->delete())->toBeTrue()
        ->and(User::query()->findOrFail($parents['cashier_id'])->delete())->toBeTrue()
        ->and(Patient::query()->findOrFail($parents['patient_id'])->delete())->toBeTrue()
        ->and(Branch::query()->findOrFail($parents['branch_id'])->delete())->toBeTrue()
        ->and(ClinicVisit::query()->findOrFail($parents['clinic_visit_id'])->delete())->toBeTrue()
        ->and(RmeInvoice::query()->findOrFail($parents['rme_invoice_id'])->delete())->toBeTrue()
        ->and(PaymentMethod::withTrashed()->findOrFail($parents['payment_method_id'])->trashed())->toBeTrue()
        // Soft deletes and parent column changes leave the payment exactly as it was.
        ->and(fgpfkRow($id))->toBe($before)
        // A method no payment used can still be purged.
        ->and(DB::table('mst_payment_methods')->where('id', $unusedMethod->id)->delete())->toBe(1);

    // A new payment on the same parents, and the patient-merge re-point of patient_id.
    $second = (int) DB::table('trx_rme_payments')->insertGetId(array_merge(array_diff_key($before, ['id' => 0]), ['payment_number' => 'N5-SYN-'.bin2hex(random_bytes(5))]));
    $repointed = DB::table('trx_rme_payments')->where('id', $id)->update(['patient_id' => $otherPatient, 'updated_at' => now()]);

    expect($second)->toBeGreaterThan($id)
        ->and($repointed)->toBe(1)
        ->and((int) fgpfkRow($id)['patient_id'])->toBe($otherPatient);
})->skip(fn () => ! fgpfkPg(), 'PostgreSQL foreign-key actions (the migration returns early on SQLite)');

// --- The migration --------------------------------------------------------------------

it('runs again as a no-op, recovers a half-applied key, refuses any other shape, and reverses to the exact create definitions', function () {
    [$id] = fgpfkPayment();
    $before = fgpfkRow($id);
    $migration = fgpfkMigration();
    $target = fgpfkTarget();

    // Already applied by the test schema: a second run changes nothing.
    $migration->up();
    expect(fgpfkDefinitions())->toBe($target);

    // An interrupted up(): one key swapped, never validated; another still at the previous shape, NOT VALID.
    fgpfkReplace('trx_rme_payments_cashier_id_foreign', 'FOREIGN KEY (cashier_id) REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT NOT VALID');
    fgpfkReplace('trx_rme_payments_patient_id_foreign', 'FOREIGN KEY (patient_id) REFERENCES mst_patients (id) ON UPDATE CASCADE ON DELETE RESTRICT NOT VALID');
    expect(fgpfkDefinitions()['trx_rme_payments_cashier_id_foreign'])->toEndWith(' NOT VALID');
    $migration->up();
    expect(fgpfkDefinitions())->toBe($target);

    // Drift: neither the previous nor the target shape. Refused, and left exactly as found.
    $drifted = [
        'trx_rme_payments_branch_id_foreign' => 'FOREIGN KEY (branch_id) REFERENCES mst_branches(id) ON UPDATE CASCADE ON DELETE CASCADE',
        'trx_rme_payments_rme_invoice_id_foreign' => 'FOREIGN KEY (rme_invoice_id) REFERENCES trx_rme_invoices(id) ON DELETE RESTRICT',
        'trx_rme_payments_patient_id_foreign' => 'FOREIGN KEY (patient_id) REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT',
    ];
    foreach ($drifted as $constraint => $definition) {
        fgpfkReplace($constraint, $definition.' NOT VALID');
        expect(fn () => $migration->up())->toThrow(RuntimeException::class, "{$constraint} has neither the previous nor the target shape")
            ->and(fgpfkDefinitions()[$constraint])->toBe($definition.' NOT VALID');
        fgpfkReplace($constraint, $target[$constraint]);
    }

    // A missing key is refused too, never silently recreated.
    fgpfkReplace('trx_rme_payments_clinic_visit_id_foreign', null);
    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'trx_rme_payments_clinic_visit_id_foreign has neither the previous nor the target shape (found: missing)')
        ->and(fgpfkDefinitions())->not->toHaveKey('trx_rme_payments_clinic_visit_id_foreign');
    fgpfkReplace('trx_rme_payments_clinic_visit_id_foreign', $target['trx_rme_payments_clinic_visit_id_foreign']);

    // down() restores exactly what the create migration produced, and is idempotent too.
    $migration->down();
    expect(fgpfkDefinitions())->toBe(FGPFK_ORIGINAL);
    $migration->down();
    expect(fgpfkDefinitions())->toBe(FGPFK_ORIGINAL);

    $migration->up();
    expect(fgpfkDefinitions())->toBe($target)
        // No row is changed in either direction.
        ->and(fgpfkRow($id))->toBe($before);
})->skip(fn () => ! fgpfkPg(), 'PostgreSQL foreign-key actions (the migration returns early on SQLite)');

it('refuses before any DDL when a later key has drifted, so no key is switched (review #1)', function () {
    [$id] = fgpfkPayment();
    $before = fgpfkRow($id);
    $migration = fgpfkMigration();

    // Every key back at the previous shape, so a key-by-key run would switch the first three.
    $migration->down();
    // The fourth key in the migration's order drifts.
    fgpfkReplace('trx_rme_payments_patient_id_foreign', 'FOREIGN KEY (patient_id) REFERENCES mst_patients(id) ON UPDATE CASCADE ON DELETE CASCADE');
    $snapshot = fgpfkDefinitions();
    expect($snapshot['trx_rme_payments_branch_id_foreign'])->toBe(FGPFK_ORIGINAL['trx_rme_payments_branch_id_foreign']);

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'trx_rme_payments_patient_id_foreign has neither the previous nor the target shape (found: patient_id -> mst_patients(id) same_schema=true update=c delete=c');
    expect(fgpfkDefinitions())->toBe($snapshot);

    // Two drifted keys and one missing key are all named in one refusal; still nothing changes.
    fgpfkReplace('trx_rme_payments_cashier_id_foreign', null);
    fgpfkReplace('trx_rme_payments_payment_method_id_foreign', 'FOREIGN KEY (payment_method_id) REFERENCES mst_payment_methods(id) ON UPDATE RESTRICT ON DELETE SET NULL');
    $snapshot = fgpfkDefinitions();
    try {
        $migration->up();
        $message = 'NO EXCEPTION';
    } catch (RuntimeException $exception) {
        $message = $exception->getMessage();
    }
    expect($message)->toContain('trx_rme_payments_patient_id_foreign has neither')
        ->and($message)->toContain('trx_rme_payments_cashier_id_foreign has neither the previous nor the target shape (found: missing)')
        ->and($message)->toContain('trx_rme_payments_payment_method_id_foreign has neither')
        ->and($message)->toEndWith('refusing to change any key (escalate the drift).')
        ->and(fgpfkDefinitions())->toBe($snapshot);

    // down() refuses the same way.
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'refusing to change any key')
        ->and(fgpfkDefinitions())->toBe($snapshot);

    // Once the drift is repaired by hand, the same run completes.
    fgpfkReplace('trx_rme_payments_patient_id_foreign', FGPFK_ORIGINAL['trx_rme_payments_patient_id_foreign']);
    fgpfkReplace('trx_rme_payments_cashier_id_foreign', FGPFK_ORIGINAL['trx_rme_payments_cashier_id_foreign']);
    fgpfkReplace('trx_rme_payments_payment_method_id_foreign', FGPFK_ORIGINAL['trx_rme_payments_payment_method_id_foreign']);
    $migration->up();
    expect(fgpfkDefinitions())->toBe(fgpfkTarget())
        ->and(fgpfkRow($id))->toBe($before);
})->skip(fn () => ! fgpfkPg(), 'PostgreSQL foreign-key actions (the migration returns early on SQLite)');

it('prints the intended DDL under --pretend without reading the catalog or changing a key (review #2)', function () {
    $target = fgpfkTarget();

    // A pretended SELECT returns nothing; the migration must not read that as six missing keys.
    $up = collect(DB::pretend(fn () => fgpfkMigration()->up()))->pluck('query');
    $down = collect(DB::pretend(fn () => fgpfkMigration()->down()))->pluck('query');

    foreach ([[$up, 'ON UPDATE RESTRICT ON DELETE RESTRICT'], [$down, null]] as [$queries, $actions]) {
        expect($queries->filter(fn (string $q): bool => str_contains($q, 'DROP CONSTRAINT'))->count())->toBe(6)
            ->and($queries->filter(fn (string $q): bool => str_contains($q, 'ADD CONSTRAINT') && str_ends_with($q, ' NOT VALID'))->count())->toBe(6)
            ->and($queries->filter(fn (string $q): bool => str_contains($q, 'VALIDATE CONSTRAINT'))->count())->toBe(6)
            ->and($queries->filter(fn (string $q): bool => str_starts_with(ltrim($q), 'SELECT'))->count())->toBe(0);
        if ($actions !== null) {
            expect($queries->filter(fn (string $q): bool => str_contains($q, $actions))->count())->toBe(6);
        }
    }
    expect($down->contains('ALTER TABLE trx_rme_payments ADD CONSTRAINT trx_rme_payments_payment_method_id_foreign FOREIGN KEY (payment_method_id) REFERENCES mst_payment_methods (id) ON UPDATE CASCADE ON DELETE SET NULL NOT VALID'))->toBeTrue()
        ->and(fgpfkDefinitions())->toBe($target);

    // The artisan path: a pretended rollback exits 0, prints the statements and leaves the keys and the record.
    $code = Artisan::call('migrate:rollback', ['--pretend' => true, '--force' => true, '--path' => 'database/migrations/'.FGPFK_MIGRATION.'.php']);
    $output = Artisan::output();

    expect($code)->toBe(0, $output)
        ->and($output)->toContain('ALTER TABLE trx_rme_payments ADD CONSTRAINT trx_rme_payments_branch_id_foreign FOREIGN KEY (branch_id) REFERENCES mst_branches (id) ON UPDATE CASCADE ON DELETE RESTRICT NOT VALID')
        ->and($output)->not->toContain('neither the previous nor the target shape')
        ->and(fgpfkDefinitions())->toBe($target)
        ->and(DB::table('migrations')->where('migration', FGPFK_MIGRATION)->exists())->toBeTrue();
})->skip(fn () => ! fgpfkPg(), 'PostgreSQL foreign-key actions (the migration returns early on SQLite)');
