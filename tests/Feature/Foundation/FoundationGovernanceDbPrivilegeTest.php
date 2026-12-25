<?php

/*
| DMS-SPN4-READY-PILOT-1 R6-B3 (rule 245 #6; owner decision D-Q3-b; Design Lock
| §12.5 and §13.4 N-9): foundation:db-privilege-apply (per-deploy runtime grants,
| dry run by default, --print-sql, --apply on pgsql_migrate only) and the
| read-only foundation:db-privilege-check.
|
| Group A runs everywhere: the SQL the plan prints, its determinism, its exact
| rollback, every refusal, and (on PostgreSQL) the dry run and --print-sql.
|
| Group B needs the private PostgreSQL 16 role-test cluster (R6_ROLE_TEST_*,
| plus R6_ROLE_TEST_SUPERUSER for the drift injections). No CI job provides it
| until PB-7, so in CI group B SKIPS and is never reported as a pass.
|
| R6-B3c (pack 63c §1): the check also compares the runtime's exact privilege
| surface with the expected set (the pinned PostgreSQL 16 baseline fixture plus
| the registry and the layout). Group A pins the fixture and the comparison;
| group B regenerates the fixture byte for byte from a fresh database and shows
| that privilege kinds no R6-B3 rule enumerates are extra items.
*/

use App\Support\Database\DatabasePrivilegeCheck;
use App\Support\Database\RuntimeGrantPlan;
use App\Support\Database\RuntimePrivilegeClass;
use App\Support\Database\RuntimePrivilegeRegistry;
use App\Support\Database\RuntimePrivilegeSurface;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\PostgresConnection;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

function fgdpRoles(?string $runtime = 'fgdp_runtime', ?string $owner = 'fgdp_owner'): void
{
    config(['runtime_privilege_classes.roles' => ['runtime' => $runtime, 'owner' => $owner]]);
}

/** @return array{0: int, 1: string} exit code and output */
function fgdpRun(string $command, array $options = []): array
{
    $code = Artisan::call($command, $options);

    return [$code, Artisan::output()];
}

function fgdpEntries(): array
{
    return [
        'zz_full' => ['class' => RuntimePrivilegeClass::FULL_DML, 'columns' => []],
        'aa_ledger' => ['class' => RuntimePrivilegeClass::APPEND_ONLY_WITH_COLUMNS, 'columns' => ['updated_at', 'batch_id']],
        'mm_append' => ['class' => RuntimePrivilegeClass::APPEND_ONLY, 'columns' => []],
        'migrations' => ['class' => RuntimePrivilegeClass::READ_ONLY_RUNTIME, 'columns' => []],
    ];
}

// ---------------------------------------------------------------- Group A

it('prints exactly the class grants, sorted, quoted and table by table', function () {
    expect(RuntimeGrantPlan::forwardStatements(fgdpEntries(), ['zz_full_id_seq', 'aa_ledger_id_seq'], 'fgdp_runtime'))->toBe([
        'REVOKE ALL ON TABLE public."aa_ledger" FROM "fgdp_runtime"',
        'GRANT SELECT, INSERT ON TABLE public."aa_ledger" TO "fgdp_runtime"',
        'GRANT UPDATE ("batch_id", "updated_at") ON TABLE public."aa_ledger" TO "fgdp_runtime"',
        'REVOKE ALL ON TABLE public."migrations" FROM "fgdp_runtime"',
        'GRANT SELECT ON TABLE public."migrations" TO "fgdp_runtime"',
        'REVOKE ALL ON TABLE public."mm_append" FROM "fgdp_runtime"',
        'GRANT SELECT, INSERT ON TABLE public."mm_append" TO "fgdp_runtime"',
        'REVOKE ALL ON TABLE public."zz_full" FROM "fgdp_runtime"',
        'GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public."zz_full" TO "fgdp_runtime"',
        'REVOKE ALL ON SEQUENCE public."aa_ledger_id_seq" FROM "fgdp_runtime"',
        'GRANT USAGE, SELECT ON SEQUENCE public."aa_ledger_id_seq" TO "fgdp_runtime"',
        'REVOKE ALL ON SEQUENCE public."zz_full_id_seq" FROM "fgdp_runtime"',
        'GRANT USAGE, SELECT ON SEQUENCE public."zz_full_id_seq" TO "fgdp_runtime"',
    ]);
});

it('never grants a sequence UPDATE, a table TRUNCATE, REFERENCES or TRIGGER, or DELETE outside FULL_DML', function () {
    $sql = implode("\n", RuntimeGrantPlan::forwardStatements(fgdpEntries(), ['zz_full_id_seq'], 'fgdp_runtime'));

    expect($sql)->not->toContain('TRUNCATE')
        ->and($sql)->not->toContain('REFERENCES')
        ->and($sql)->not->toContain('TRIGGER')
        ->and($sql)->not->toMatch('/GRANT [^\n]*UPDATE[^\n]*SEQUENCE/')
        ->and(substr_count($sql, 'DELETE'))->toBe(1);
});

it('prints the same SQL whatever order its inputs come in', function () {
    $entries = fgdpEntries();
    $reversed = array_reverse($entries, true);

    expect(RuntimeGrantPlan::forwardStatements($reversed, ['b_seq', 'a_seq', 'a_seq'], 'fgdp_runtime'))
        ->toBe(RuntimeGrantPlan::forwardStatements($entries, ['a_seq', 'b_seq'], 'fgdp_runtime'));
});

it('refuses any name that is not a plain lower-case identifier', function (string $name) {
    expect(fn () => RuntimeGrantPlan::forwardStatements(fgdpEntries(), [], $name))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RuntimeGrantPlan::forwardStatements([$name => ['class' => 'FULL_DML', 'columns' => []]], [], 'fgdp_runtime'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => RuntimeGrantPlan::script([], $name, 'forward'))->toThrow(InvalidArgumentException::class);
})->with(['Runtime', 'a-b', 'x"; drop table users; --', '', str_repeat('a', 64), '1abc', 'a b', "a\nb"]);

it('wraps the SQL in one transaction behind an owner-role guard, with no timestamp', function () {
    $script = RuntimeGrantPlan::script(['GRANT SELECT ON TABLE public."t" TO "r"'], 'fgdp_owner', 'forward');

    expect($script)->toStartWith('-- foundation:db-privilege-apply forward SQL')
        ->and($script)->toContain("BEGIN;\nSET LOCAL lock_timeout = '5s';\nSET LOCAL statement_timeout = '120s';")
        ->and($script)->toContain("IF current_user <> 'fgdp_owner' THEN RAISE EXCEPTION")
        ->and($script)->toEndWith("GRANT SELECT ON TABLE public.\"t\" TO \"r\";\nCOMMIT;\n")
        ->and($script)->not->toMatch('/20\d\d-\d\d-\d\d/')
        ->and(hash('sha256', $script))->toBe(hash('sha256', RuntimeGrantPlan::script(['GRANT SELECT ON TABLE public."t" TO "r"'], 'fgdp_owner', 'forward')));
});

it('builds the exact rollback of the runtime grants, grant option and columns included', function () {
    $current = [
        'zz_full' => ['table' => ['SELECT' => false, 'DELETE' => false, 'UPDATE' => true], 'columns' => []],
        'aa_ledger' => ['table' => ['SELECT' => false], 'columns' => ['updated_at' => ['UPDATE' => false], 'batch_id' => ['UPDATE' => false, 'REFERENCES' => true]]],
        'zz_full_id_seq' => ['table' => ['USAGE' => false, 'SELECT' => false], 'columns' => []],
    ];

    expect(RuntimeGrantPlan::rollbackStatements(fgdpEntries(), ['zz_full_id_seq'], $current, 'fgdp_runtime'))->toBe([
        'REVOKE ALL ON TABLE public."aa_ledger" FROM "fgdp_runtime"',
        'GRANT SELECT ON TABLE public."aa_ledger" TO "fgdp_runtime"',
        'GRANT UPDATE ("batch_id") ON TABLE public."aa_ledger" TO "fgdp_runtime"',
        'GRANT REFERENCES ("batch_id") ON TABLE public."aa_ledger" TO "fgdp_runtime" WITH GRANT OPTION',
        'GRANT UPDATE ("updated_at") ON TABLE public."aa_ledger" TO "fgdp_runtime"',
        'REVOKE ALL ON TABLE public."migrations" FROM "fgdp_runtime"',
        'REVOKE ALL ON TABLE public."mm_append" FROM "fgdp_runtime"',
        'REVOKE ALL ON TABLE public."zz_full" FROM "fgdp_runtime"',
        'GRANT SELECT, DELETE ON TABLE public."zz_full" TO "fgdp_runtime"',
        'GRANT UPDATE ON TABLE public."zz_full" TO "fgdp_runtime" WITH GRANT OPTION',
        'REVOKE ALL ON SEQUENCE public."zz_full_id_seq" FROM "fgdp_runtime"',
        'GRANT SELECT, USAGE ON SEQUENCE public."zz_full_id_seq" TO "fgdp_runtime"',
    ]);
});

it('refuses a rollback it could not make exact', function () {
    $current = ['zz_full' => ['table' => ['SOMETHING_NEW' => false], 'columns' => []]];

    expect(fn () => RuntimeGrantPlan::rollbackStatements(fgdpEntries(), [], $current, 'fgdp_runtime'))
        ->toThrow(RuntimeException::class, 'cannot restore exactly');
});

it('changes only the objects whose runtime grants differ from their class', function () {
    $entries = fgdpEntries();
    $expected = RuntimeGrantPlan::expectedGrants($entries, ['zz_full_id_seq']);
    $current = $expected;
    $current['mm_append']['table']['UPDATE'] = false;      // one privilege too many
    unset($current['zz_full_id_seq']);                     // nothing granted yet
    $current['aa_ledger']['columns']['batch_id'] = [];     // a listed column without its grant

    $changed = RuntimeGrantPlan::changedObjects($expected, $current);
    expect($changed)->toBe(['aa_ledger', 'mm_append', 'zz_full_id_seq']);

    $statements = RuntimeGrantPlan::statementsFor(RuntimeGrantPlan::forwardStatements($entries, ['zz_full_id_seq'], 'fgdp_runtime'), $changed);
    expect($statements)->toHaveCount(7)
        ->and(implode("\n", $statements))->not->toContain('"zz_full"')
        ->and(implode("\n", $statements))->not->toContain('"migrations"')
        ->and(RuntimeGrantPlan::changedObjects($expected, $expected))->toBe([]);
});

it('refuses conflicting or unsafe options before it reads anything', function (array $options, string $reason) {
    fgdpRoles();
    [$code, $output] = fgdpRun('foundation:db-privilege-apply', $options);

    expect($code)->toBe(1)->and($output)->toContain($reason);
})->with([
    'apply with print-sql' => [['--apply' => true, '--print-sql' => true], '--apply and --print-sql exclude each other'],
    'rollback alone' => [['--rollback' => true], '--rollback only prints'],
    'apply elsewhere' => [['--apply' => true, '--database' => 'pgsql'], '--apply runs only on pgsql_migrate'],
]);

it('refuses unconfigured, malformed or identical roles without echoing them', function (?string $runtime, ?string $owner, string $reason) {
    fgdpRoles($runtime, $owner);
    [$code, $output] = fgdpRun('foundation:db-privilege-apply');

    expect($code)->toBe(1)->and($output)->toContain($reason);
    foreach (array_filter([$runtime, $owner]) as $value) {
        expect($output)->not->toContain($value);
    }
})->with([
    'no runtime' => [null, 'fgdp_owner', 'the runtime role is not configured'],
    'no owner' => ['fgdp_runtime', null, 'the owner role is not configured'],
    'malformed runtime' => ['Fgdp-Runtime', 'fgdp_owner', 'the runtime role is not configured'],
    'malformed owner' => ['fgdp_runtime', 'x"; drop', 'the owner role is not configured'],
    'identical' => ['fgdp_same', 'fgdp_same', 'must differ'],
    'PUBLIC as the runtime (review round 1, finding 12)' => ['public', 'fgdp_owner', 'the runtime role is not configured'],
    'the bootstrap superuser as the runtime' => ['postgres', 'fgdp_owner', 'the runtime role is not configured'],
    'a predefined role as the runtime' => ['pg_monitor', 'fgdp_owner', 'the runtime role is not configured'],
    'a reserved owner' => ['fgdp_runtime', 'none', 'the owner role is not configured'],
]);

it('cannot verify without plain owner and runtime roles or a resolvable connection, and never echoes a role', function (?string $runtime, ?string $owner, array $options, string $reason) {
    fgdpRoles($runtime, $owner);
    [$code, $output] = fgdpRun('foundation:db-privilege-check', $options);

    expect($code)->toBe(DatabasePrivilegeCheck::CANNOT_VERIFY)
        ->and($output)->toContain('DB PRIVILEGE CHECK: CANNOT VERIFY')
        ->and($output)->toContain($reason);
    foreach (array_filter([$runtime, $owner]) as $value) {
        expect($output)->not->toContain($value);
    }
})->with([
    'no owner' => ['fgdp_runtime', null, [], 'the owner role is not configured'],
    'a reserved owner' => ['fgdp_runtime', 'public', [], 'the owner role is not configured'],
    'no runtime (review round 1, finding 11)' => [null, 'fgdp_owner', [], 'the runtime role is not configured'],
    'an empty runtime (finding 11)' => ['', 'fgdp_owner', [], 'the runtime role is not configured'],
    'a predefined runtime' => ['pg_monitor', 'fgdp_owner', [], 'the runtime role is not configured'],
    'an unknown connection (finding 10)' => ['fgdp_runtime', 'fgdp_owner', ['--database' => 'fgdp_no_such_connection'], 'the catalog could not be read'],
]);

it('cannot verify a database that is not PostgreSQL', function () {
    config(['database.connections.fgdp_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    fgdpRoles('fgdp_runtime', 'fgdp_owner');
    [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_sqlite']);

    expect($code)->toBe(DatabasePrivilegeCheck::CANNOT_VERIFY)->and($output)->toContain('the database is not PostgreSQL');
});

it('flags owner-rights and trigger-switch SQL in a migration as a first line (review round 1, findings 1-3)', function (string $line) {
    $flagged = array_filter(RuntimePrivilegeRegistry::FORBIDDEN_MIGRATION_SQL, fn (string $pattern): bool => preg_match($pattern, $line) === 1);

    expect($flagged)->not->toBe([]);
})->with([
    'SECURITY DEFINER' => ["DB::statement('CREATE FUNCTION f() RETURNS int LANGUAGE sql SECURITY DEFINER AS \$\$ select 1 \$\$');"],
    'a rewrite rule' => ["DB::statement('CREATE OR REPLACE RULE r AS ON INSERT TO cache DO ALSO NOTHING');"],
    'a view' => ["DB::statement('CREATE VIEW v AS SELECT 1');"],
    'a materialized view' => ["DB::statement('create materialized view mv as select 1');"],
    'a replaced view' => ["DB::statement('CREATE OR REPLACE VIEW v AS SELECT 1');"],
    'a disabled trigger' => ["DB::statement('ALTER TABLE t DISABLE TRIGGER g');"],
    'a replica-only trigger' => ["DB::statement('ALTER TABLE t ENABLE REPLICA TRIGGER g');"],
    'session_replication_role' => ["DB::statement('SET session_replication_role = replica');"],
]);

it('dry-runs on PostgreSQL: executes nothing, reports the plan and that apply would refuse before provisioning', function () {
    fgdpRoles('fgdp_runtime', 'fgdp_no_such_owner_role');
    $before = DB::selectOne("select count(*) as n from pg_catalog.pg_class c join pg_catalog.pg_namespace n on n.oid = c.relnamespace where n.nspname = 'public' and c.relacl is not null")->n;

    [$code, $output] = fgdpRun('foundation:db-privilege-apply', ['--json' => true]);
    $report = json_decode($output, true);

    expect($code)->toBe(0)
        ->and($report['mode'])->toBe('dry-run')
        ->and($report['tables'])->toBeGreaterThanOrEqual(186)
        ->and($report['classes']['APPEND_ONLY_WITH_COLUMNS'] ?? 0)->toBe(4)
        ->and($report['apply_would_refuse'])->toBeTrue()
        ->and($report['objects_to_change'])->toBe($report['tables'] + $report['sequences'])
        ->and(DB::selectOne("select count(*) as n from pg_catalog.pg_class c join pg_catalog.pg_namespace n on n.oid = c.relnamespace where n.nspname = 'public' and c.relacl is not null")->n)->toBe($before);
})->skip(fn () => DB::connection()->getDriverName() !== 'pgsql', 'needs PostgreSQL as the test database');

it('prints a stable forward SQL, and the dry run reports only the role-free template SHA-256 (review round 1, finding 7)', function () {
    fgdpRoles('fgdp_runtime', 'fgdp_owner');

    [$c1, $first] = fgdpRun('foundation:db-privilege-apply', ['--print-sql' => true]);
    [$c2, $second] = fgdpRun('foundation:db-privilege-apply', ['--print-sql' => true]);
    [, $dry] = fgdpRun('foundation:db-privilege-apply', ['--json' => true]);
    $report = json_decode($dry, true);

    expect($c1)->toBe(0)->and($c2)->toBe(0)
        ->and(hash('sha256', $first))->toBe(hash('sha256', $second))
        ->and($report)->not->toHaveKey('forward_sha256')
        ->and($report['template_sha256'])->not->toBe(hash('sha256', $first))
        ->and($dry)->not->toContain('fgdp_runtime')
        ->and($dry)->not->toContain('fgdp_owner')
        ->and($first)->toContain('GRANT UPDATE ("inventory_batch_id", "updated_at") ON TABLE public."trx_inventory_movements" TO "fgdp_runtime";')
        ->and($first)->toContain('GRANT SELECT ON TABLE public."migrations" TO "fgdp_runtime";');

    // With the template's placeholder roles, the printed SQL hashes to exactly the template SHA-256.
    fgdpRoles(RuntimeGrantPlan::TEMPLATE_RUNTIME, RuntimeGrantPlan::TEMPLATE_OWNER);
    [, $template] = fgdpRun('foundation:db-privilege-apply', ['--print-sql' => true]);
    expect(hash('sha256', $template))->toBe($report['template_sha256']);
})->skip(fn () => DB::connection()->getDriverName() !== 'pgsql', 'needs PostgreSQL as the test database');

it('lists exactly the guard triggers of the migrated schema (review round 1, finding 6)', function () {
    $live = array_map(fn (object $row): string => (string) $row->def, DB::select(
        'select pg_get_triggerdef(t.oid) as def from pg_trigger t join pg_class c on c.oid = t.tgrelid join pg_namespace n on n.oid = c.relnamespace where n.nspname = current_schema() and not t.tgisinternal'
    ));
    $expected = (array) config('runtime_privilege_classes.guard_triggers');
    sort($live);
    sort($expected);

    expect($expected)->toHaveCount(31)->and($live)->toBe($expected);
})->skip(fn () => DB::connection()->getDriverName() !== 'pgsql', 'needs PostgreSQL as the test database');

it('pins exactly the guard function bodies of the migrated schema (review round 2, N4)', function () {
    $live = [];
    foreach (DB::select(
        "select p.proname, encode(sha256(convert_to(p.prosrc, 'UTF8')), 'hex') as body from pg_proc p where p.oid in (select t.tgfoid from pg_trigger t join pg_class c on c.oid = t.tgrelid join pg_namespace n on n.oid = c.relnamespace where n.nspname = current_schema() and not t.tgisinternal)"
    ) as $row) {
        $live[(string) $row->proname] = (string) $row->body;
    }
    ksort($live);
    $pinned = (array) config('runtime_privilege_classes.guard_functions');
    ksort($pinned);

    expect($pinned)->toHaveCount(10)->and($live)->toBe($pinned);
})->skip(fn () => DB::connection()->getDriverName() !== 'pgsql', 'needs PostgreSQL as the test database');

it('is declared a critical-gate suite (CG-19)', function () {
    expect(config('ci_runner.critical_gate_mandatory_suites'))->toContain('tests/Feature/Foundation/FoundationGovernanceDbPrivilegeTest.php');
});

// R6-B3c (pack 63c, C2): the repo-pinned PostgreSQL 16 baseline. Re-pinning it is a reviewed change of this
// literal, of config/runtime_privilege_classes.php and of the fixture, in one PR.
const FGDP_BASELINE_SHA256 = '178dad6499b5f8fc1028860364408049e5927db567b83ad4b778415e95497bce';

it('pins the PostgreSQL 16 baseline fixture by SHA-256 and keeps it canonical (R6-B3c, C2)', function () {
    $relative = 'tests/Fixtures/r6/pg16-runtime-baseline.txt';
    $text = (string) file_get_contents(base_path($relative));
    $lines = RuntimePrivilegeSurface::documentLines($text);
    $canonical = array_values(array_unique($lines));
    sort($canonical, SORT_STRING);

    expect(hash('sha256', $text))->toBe(FGDP_BASELINE_SHA256)
        ->and(config('runtime_privilege_classes.baseline'))->toBe(['path' => $relative, 'sha256' => FGDP_BASELINE_SHA256])
        ->and(RuntimePrivilegeSurface::baseline(160015))->toMatchArray(['lines' => $lines, 'optional' => [], 'sha256' => FGDP_BASELINE_SHA256])
        ->and($text)->toMatch('/^# Server: PostgreSQL 16$/m')
        ->and($text)->toContain("\n# Items: ".count($lines)."\n")
        ->and($lines)->toBe($canonical)
        ->and(count($lines))->toBeGreaterThan(3000);
    foreach ($lines as $line) {
        // Exactly five fields, no control byte, no OID-bearing name, PUBLIC or a predefined role as the grantee.
        expect(preg_match('/\A[^|\x00-\x1F]+(\|[^|\x00-\x1F]+){3}\|(YES|NO)\z/', $line))->toBe(1, $line);
        [$kind, $identity, , $via] = explode('|', $line);
        expect(in_array($kind, RuntimePrivilegeSurface::LAYOUT_KINDS, true))->toBeFalse($line)
            ->and($via === 'PUBLIC' || str_starts_with($via, 'pg_'))->toBeTrue($line)
            ->and(preg_match('/pg_(toast|temp)_\d/', $identity))->toBe(0, $line);
    }
});

it('escapes every field of a surface line, so no object name can forge a separator or a line (R6-B3c)', function () {
    $line = RuntimePrivilegeSurface::line('table', "public.a|SELECT|RUNTIME|NO\ntable|public.b\\c", 'SELECT', 'RUNTIME', false);

    expect($line)->toBe('table|public.a\x7CSELECT\x7CRUNTIME\x7CNO\x0Atable\x7Cpublic.b\x5Cc|SELECT|RUNTIME|NO')
        ->and(substr_count($line, '|'))->toBe(4)
        ->and($line)->not->toContain("\n")
        ->and(RuntimePrivilegeSurface::line('schema', "caf\u{E9}", 'USAGE', 'PUBLIC', true))->toBe('schema|caf\xC3\xA9|USAGE|PUBLIC|YES');
});

it('withholds role names in one pass, longest first, as written, escaped or quoted, in any case (R6-B3c, review round 2, N4/N5)', function () {
    $withhold = fn (string $text, array $roles): string => DatabasePrivilegeCheck::withholdRoleNames($text, $roles);

    // A name inside a longer one, and a name inside another's escaped form, no longer split it.
    expect($withhold('schema|zz_owner_ops|USAGE', ['zz_owner', 'zz_owner_ops']))->toBe('schema|<name withheld>|USAGE')
        ->and($withhold('schema|"r\xC3\xB4le_x"|USAGE', ['xC3', "r\u{F4}le_x"]))->toBe('schema|"<name withheld>"|USAGE')
        // Upper- and lower-case non-ASCII letters mixed differently from the role name.
        ->and($withhold('schema|"\xC3\xA9t\xC3\x89_role"|USAGE', ["\u{C9}t\u{C9}_role"]))->toBe('schema|"<name withheld>"|USAGE')
        ->and($withhold("\u{E9}T\u{C9}_ROLE owns it", ["\u{C9}t\u{C9}_role"]))->toBe('<name withheld> owns it')
        ->and($withhold('schema|"ops\x7Cadmin"|USAGE, also ops|admin', ['ops|admin']))->toBe('schema|"<name withheld>"|USAGE, also <name withheld>')
        ->and($withhold('schema|"qu""ote"|USAGE', ['qu"ote']))->toBe('schema|"<name withheld>"|USAGE')
        ->and($withhold('schema|"back\x5Cslash"|USAGE', ['back\\slash']))->toBe('schema|"<name withheld>"|USAGE')
        // R6-B3 behaviour kept: caseless, inside longer names.
        ->and($withhold('the runtime can CREATE in schema ZZ_RUNTIME_data', ['zz_runtime']))->toBe('the runtime can CREATE in schema <name withheld>_data')
        // A name that is not valid UTF-8 falls back to a byte-wise replacement instead of failing.
        ->and($withhold("schema|\xFF|USAGE and schema|\\xFF|USAGE", ["\xFF"]))->toBe('schema|<name withheld>|USAGE and schema|<name withheld>|USAGE');
});

it('compares exactly: an extra or a missing item is DRIFT, a permitted item is neither (R6-B3c, C4)', function () {
    $required = ['table|public.t|SELECT|RUNTIME|NO', 'type|public.t|USAGE|PUBLIC|NO'];
    $permitted = ['schema|public|USAGE|PUBLIC|NO'];

    expect(RuntimePrivilegeSurface::compare($required, $required, $permitted))->toBe(['extra' => [], 'missing' => []])
        ->and(RuntimePrivilegeSurface::compare([...$required, ...$permitted], $required, $permitted))->toBe(['extra' => [], 'missing' => []])
        ->and(RuntimePrivilegeSurface::compare(['table|public.t|SELECT|RUNTIME|NO', 'table|public.t|TRIGGER|RUNTIME|NO'], $required, $permitted))
        ->toBe(['extra' => ['table|public.t|TRIGGER|RUNTIME|NO'], 'missing' => ['type|public.t|USAGE|PUBLIC|NO']])
        // A grant option is a different item, never the same one.
        ->and(RuntimePrivilegeSurface::compare(['table|public.t|SELECT|RUNTIME|YES', 'type|public.t|USAGE|PUBLIC|NO'], $required, $permitted))
        ->toBe(['extra' => ['table|public.t|SELECT|RUNTIME|YES'], 'missing' => ['table|public.t|SELECT|RUNTIME|NO']]);
});

it('permits only the closed, reviewed set of optional items (R6-B3c)', function () {
    expect(RuntimePrivilegeSurface::permitted())->toBe([
        'database|CURRENT_DATABASE|CONNECT|PUBLIC|NO',
        'database|template0|CONNECT|PUBLIC|NO',
        'default privilege|OWNER in every schema: sequences|SELECT|RUNTIME|NO',
        'default privilege|OWNER in every schema: sequences|USAGE|RUNTIME|NO',
        'default privilege|OWNER in every schema: tables|SELECT|RUNTIME|NO',
        'default privilege|OWNER in schema public: sequences|SELECT|RUNTIME|NO',
        'default privilege|OWNER in schema public: sequences|USAGE|RUNTIME|NO',
        'default privilege|OWNER in schema public: tables|SELECT|RUNTIME|NO',
        'membership|pg_read_all_settings|SET|RUNTIME|NO',
        'membership|pg_read_all_stats|SET|RUNTIME|NO',
        'role setting|ANY_DATABASE|SET lo_compat_privileges=off|PUBLIC|NO',
        'role setting|ANY_DATABASE|SET lo_compat_privileges=off|RUNTIME|NO',
        'role setting|ANY_DATABASE|SET session_replication_role=origin|PUBLIC|NO',
        'role setting|ANY_DATABASE|SET session_replication_role=origin|RUNTIME|NO',
        'role setting|ANY_DATABASE|SET standard_conforming_strings=on|PUBLIC|NO',
        'role setting|ANY_DATABASE|SET standard_conforming_strings=on|RUNTIME|NO',
        'role setting|CURRENT_DATABASE|SET lo_compat_privileges=off|PUBLIC|NO',
        'role setting|CURRENT_DATABASE|SET lo_compat_privileges=off|RUNTIME|NO',
        'role setting|CURRENT_DATABASE|SET session_replication_role=origin|PUBLIC|NO',
        'role setting|CURRENT_DATABASE|SET session_replication_role=origin|RUNTIME|NO',
        'role setting|CURRENT_DATABASE|SET standard_conforming_strings=on|PUBLIC|NO',
        'role setting|CURRENT_DATABASE|SET standard_conforming_strings=on|RUNTIME|NO',
        'schema|extension:pg_stat_statements|USAGE|RUNTIME|NO',
        'schema|public|USAGE|PUBLIC|NO',
    ]);
});

it('refuses a baseline fixture that is missing or does not match its pin (R6-B3c, C2)', function () {
    config(['runtime_privilege_classes.baseline.sha256' => str_repeat('0', 64)]);
    expect(fn () => RuntimePrivilegeSurface::baseline(160015))->toThrow(RuntimeException::class, 'does not match its pinned SHA-256');

    config(['runtime_privilege_classes.baseline' => ['path' => 'tests/Fixtures/r6/fgdp-no-such-baseline.txt', 'sha256' => FGDP_BASELINE_SHA256]]);
    expect(fn () => RuntimePrivilegeSurface::baseline(160015))->toThrow(RuntimeException::class, 'is missing');
});

// R6-B3c (PR #716 CI on PostgreSQL 16.16): the reviewed per-minor deltas to the base. Re-pinning them is a reviewed
// change of this literal, of config/runtime_privilege_classes.php and of the delta file, in one PR.
const FGDP_BASELINE_DELTAS_SHA256 = '2668ae2f455932d28b585cb4497f16539cbe00dac19f9be3edb99c487761fa62';
const FGDP_PG1616_ITEM = 'function|pg_catalog.binary_upgrade_set_next_attribute_versions(pg_lsn[])|EXECUTE|PUBLIC|NO';
const FGDP_DELTA_OBJECT = "an item's object is outside pg_catalog, information_schema and the allowlisted extensions";

/**
 * The baseline document a fresh initdb of minor $version prints: the base with every reviewed delta up to that minor
 * applied ('+' added, '-' removed) and its item count updated. On the base minor it is the base, byte for byte.
 */
function fgdpFreshDocument(int $version): string
{
    $text = (string) file_get_contents(base_path('tests/Fixtures/r6/pg16-runtime-baseline.txt'));
    $lines = RuntimePrivilegeSurface::documentLines($text);
    foreach (RuntimePrivilegeSurface::baselineDeltas($lines)['items'] as $item) {
        if ($item['version'] <= $version) {
            $lines = $item['sign'] === '+' ? [...$lines, $item['line']] : array_values(array_diff($lines, [$item['line']]));
        }
    }
    sort($lines, SORT_STRING);
    $header = array_values(array_filter(explode("\n", $text), fn (string $line): bool => str_starts_with($line, '#')));
    $header = array_map(fn (string $line): string => str_starts_with($line, '# Items: ') ? '# Items: '.count($lines) : $line, $header);

    return implode("\n", [...$header, ...$lines])."\n";
}

/** The server's own minor, read as the superuser. */
function fgdpServerVersion(): int
{
    return (int) fgdpSuper()->query("select pg_catalog.current_setting('server_version_num')")->fetchColumn();
}

/**
 * Runs $body with the delta file replaced by $text, pinned to its own hash; the committed pin is restored and the
 * test-only file removed afterwards, whatever happens.
 */
function fgdpWithDeltaFile(string $text, Closure $body): void
{
    $committed = config('runtime_privilege_classes.baseline_deltas');
    $relative = 'storage/framework/testing/fgdp-deltas-'.bin2hex(random_bytes(6)).'.txt';
    file_put_contents(base_path($relative), $text);
    try {
        config(['runtime_privilege_classes.baseline_deltas' => ['path' => $relative, 'sha256' => hash('sha256', $text)]]);
        $body();
    } finally {
        config(['runtime_privilege_classes.baseline_deltas' => $committed]);
        @unlink(base_path($relative));
    }
}

it('pins the reviewed per-minor baseline deltas: 16.16 adds one pg_upgrade function, optional from 16.16 on (R6-B3c)', function () {
    $relative = 'tests/Fixtures/r6/pg16-runtime-baseline-deltas.txt';
    $text = (string) file_get_contents(base_path($relative));
    $base = RuntimePrivilegeSurface::documentLines((string) file_get_contents(base_path('tests/Fixtures/r6/pg16-runtime-baseline.txt')));

    expect(hash('sha256', $text))->toBe(FGDP_BASELINE_DELTAS_SHA256)
        ->and(config('runtime_privilege_classes.baseline_deltas'))->toBe(['path' => $relative, 'sha256' => FGDP_BASELINE_DELTAS_SHA256])
        ->and(RuntimePrivilegeSurface::baselineDeltas($base))->toBe([
            'items' => [['version' => 160016, 'sign' => '+', 'line' => FGDP_PG1616_ITEM]],
            'base' => 160015, 'reviewed_through' => 160016, 'sha256' => FGDP_BASELINE_DELTAS_SHA256,
        ])
        // The upstream evidence is cited next to the item.
        ->and($text)->toContain('0c8ffa1ad2f44be4b058a3ec96d9cb0c71f2593f')
        ->and($text)->toContain('202307071');

    // Below the delta's minor the item keeps its base state (absent, so extra); at or above it, it is optional,
    // never required; an unknown newer minor gets the latest known set. Nothing is removed from the required base.
    foreach ([160014 => [], 160015 => [], 160016 => [FGDP_PG1616_ITEM], 160017 => [FGDP_PG1616_ITEM], 169999 => [FGDP_PG1616_ITEM]] as $version => $optional) {
        expect(RuntimePrivilegeSurface::baseline($version))->toBe([
            'lines' => $base, 'optional' => $optional, 'sha256' => FGDP_BASELINE_SHA256, 'delta_sha256' => FGDP_BASELINE_DELTAS_SHA256,
            'server_version_num' => $version, 'base_version_num' => 160015, 'reviewed_through' => 160016,
        ]);
    }

    // A fresh initdb of the base minor prints the base byte for byte; one of 16.16 prints it with the one item more.
    $expected = [...$base, FGDP_PG1616_ITEM];
    sort($expected, SORT_STRING);
    $sixteen = fgdpFreshDocument(160016);
    expect(fgdpFreshDocument(160015))->toBe((string) file_get_contents(base_path('tests/Fixtures/r6/pg16-runtime-baseline.txt')))
        ->and(hash('sha256', fgdpFreshDocument(160015)))->toBe(FGDP_BASELINE_SHA256)
        ->and(RuntimePrivilegeSurface::documentLines($sixteen))->toBe($expected)
        ->and($sixteen)->toContain("\n# Items: ".count($expected)."\n");
});

it('refuses a baseline delta file that is missing, unpinned or malformed (R6-B3c)', function (?string $text, string $message) {
    if ($text === null) {
        config(['runtime_privilege_classes.baseline_deltas.sha256' => str_repeat('0', 64)]);
        expect(fn () => RuntimePrivilegeSurface::baseline(160016))->toThrow(RuntimeException::class, 'the PostgreSQL 16 baseline delta file does not match its pinned SHA-256');

        config(['runtime_privilege_classes.baseline_deltas' => ['path' => 'tests/Fixtures/r6/fgdp-no-such-deltas.txt', 'sha256' => FGDP_BASELINE_DELTAS_SHA256]]);
        expect(fn () => RuntimePrivilegeSurface::baseline(160016))->toThrow(RuntimeException::class, 'the PostgreSQL 16 baseline delta file is missing');

        return;
    }
    fgdpWithDeltaFile($text, function () use ($message): void {
        expect(fn () => RuntimePrivilegeSurface::baseline(160016))->toThrow(RuntimeException::class, "the PostgreSQL 16 baseline delta file is malformed: {$message}");
    });
})->with([
    'altered or missing' => [null, ''],
    'a pattern instead of an exact line' => ["base|160015\nreviewed-through|160016\n160016|+|function|pg_catalog.binary_upgrade_*|EXECUTE|PUBLIC\n", 'an item is not a baseline line'],
    'a layout kind' => ["base|160015\nreviewed-through|160016\n160016|+|membership|pg_monitor|MEMBER|RUNTIME|NO\n", 'an item is not a baseline line'],
    'a grant to the runtime, which no initdb makes' => ["base|160015\nreviewed-through|160016\n160016|+|table|pg_catalog.pg_authid|SELECT|RUNTIME|NO\n", 'an item is not a baseline line'],
    // Review of a3c54af9, finding 3: only objects initdb or an allowlisted extension creates.
    'an object in public' => ["base|160015\nreviewed-through|160016\n160016|+|function|public.fgdp_f()|EXECUTE|PUBLIC|NO\n", FGDP_DELTA_OBJECT],
    'an object in another schema' => ["base|160015\nreviewed-through|160016\n160016|+|table|fgdp_ext.fgdp_t|SELECT|PUBLIC|NO\n", FGDP_DELTA_OBJECT],
    'a schema name that only looks like the catalog' => ["base|160015\nreviewed-through|160016\n160016|+|function|pg_catalogx.fgdp_f()|EXECUTE|PUBLIC|NO\n", FGDP_DELTA_OBJECT],
    'a member of an extension that is not allowlisted' => ["base|160015\nreviewed-through|160016\n160016|+|function|extension:dblink.dblink(text)|EXECUTE|PUBLIC|NO\n", FGDP_DELTA_OBJECT],
    'the public schema' => ["base|160015\nreviewed-through|160016\n160016|+|schema|public|USAGE|PUBLIC|NO\n", FGDP_DELTA_OBJECT],
    'a language initdb does not create' => ["base|160015\nreviewed-through|160016\n160016|+|language|plperl|USAGE|PUBLIC|NO\n", FGDP_DELTA_OBJECT],
    'a tablespace' => ["base|160015\nreviewed-through|160016\n160016|+|tablespace|pg_default|CREATE|PUBLIC|NO\n", FGDP_DELTA_OBJECT],
    'a + item the base already has' => ["base|160015\nreviewed-through|160016\n160016|+|function|pg_catalog.binary_upgrade_set_missing_value(oid,text,text)|EXECUTE|PUBLIC|NO\n", "an item's sign contradicts the base"],
    'a - item the base does not have' => ["base|160015\nreviewed-through|160016\n160016|-|".FGDP_PG1616_ITEM."\n", "an item's sign contradicts the base"],
    'an item listed twice' => ["base|160015\nreviewed-through|160017\n160016|+|".FGDP_PG1616_ITEM."\n160017|+|".FGDP_PG1616_ITEM."\n", 'an item is listed twice'],
    'an item beyond the reviewed minor' => ["base|160015\nreviewed-through|160016\n160017|+|".FGDP_PG1616_ITEM."\n", 'an item is keyed outside the reviewed range'],
    'an item at the base minor' => ["base|160015\nreviewed-through|160016\n160015|+|".FGDP_PG1616_ITEM."\n", 'an item is keyed outside the reviewed range'],
    'another major' => ["base|160015\nreviewed-through|160016\n170000|+|".FGDP_PG1616_ITEM."\n", 'a line is neither a version line nor an item line'],
    'no reviewed-through line' => ["base|160015\n160016|+|".FGDP_PG1616_ITEM."\n", 'the base and reviewed-through minors are missing or out of order'],
    'two base lines' => ["base|160015\nbase|160014\nreviewed-through|160016\n", 'a base line'],
    'an unknown directive' => ["base|160015\nreviewed-through|160016\nignore|binary_upgrade_\n", 'a line is neither a version line nor an item line'],
]);

it('cannot verify when the baseline delta file does not match its pin (R6-B3c)', function () {
    fgdpRoles('fgdp_runtime', 'fgdp_owner');
    // A fake PostgreSQL 16.16 session: every session assertion holds; the altered delta file stops the check.
    $fake = Mockery::mock(PostgresConnection::class)->shouldIgnoreMissing();
    $fake->shouldReceive('setReadWriteType')->andReturnSelf();
    $fake->shouldReceive('getDriverName')->andReturn('pgsql');
    $fake->shouldReceive('transactionLevel')->andReturn(1);
    $fake->shouldReceive('selectOne')->andReturnUsing(fn (string $sql): object => match (true) {
        str_contains($sql, 'transaction_read_only') => (object) ['ro' => 'on'],
        str_contains($sql, 'session_user as ses') => (object) ['ses' => 'fgdp_runtime', 'cur' => 'fgdp_runtime', 'sch' => 'public'],
        str_contains($sql, 'from pg_catalog.pg_roles where rolname = ?') => (object) ['n' => 1],
        str_contains($sql, 'server_version_num') => (object) ['v' => '160016'],
        default => (object) ['v' => 'origin'],
    });
    config(['database.connections.fgdp_fake' => ['driver' => 'fgdp_fake'], 'runtime_privilege_classes.baseline_deltas.sha256' => str_repeat('0', 64)]);
    DB::extend('fgdp_fake', fn () => $fake);
    try {
        [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_fake']);
    } finally {
        DB::purge('fgdp_fake');
    }

    expect($code)->toBe(DatabasePrivilegeCheck::CANNOT_VERIFY)
        ->and($output)->toContain('ERROR the PostgreSQL 16 baseline delta file does not match its pinned SHA-256.');
    $fake->shouldNotHaveReceived('select');
});

it('cannot verify, and generates no baseline, on a server that is not PostgreSQL 16 (R6-B3c, review round 1, #5d)', function () {
    fgdpRoles('fgdp_runtime', 'fgdp_owner');
    // A fake PostgreSQL 17 session: every session assertion holds, only the major version differs.
    $fake = Mockery::mock(PostgresConnection::class)->shouldIgnoreMissing();
    $fake->shouldReceive('setReadWriteType')->andReturnSelf();
    $fake->shouldReceive('getDriverName')->andReturn('pgsql');
    $fake->shouldReceive('transactionLevel')->andReturn(1);
    $fake->shouldReceive('selectOne')->andReturnUsing(fn (string $sql): object => match (true) {
        str_contains($sql, 'transaction_read_only') => (object) ['ro' => 'on'],
        str_contains($sql, 'session_user as ses') => (object) ['ses' => 'fgdp_runtime', 'cur' => 'fgdp_runtime', 'sch' => 'public'],
        str_contains($sql, 'from pg_catalog.pg_roles where rolname = ?') => (object) ['n' => 1],
        str_contains($sql, 'server_version_num') => (object) ['v' => '170002'],
        default => (object) ['v' => 'origin'],
    });
    config(['database.connections.fgdp_fake' => ['driver' => 'fgdp_fake']]);
    DB::extend('fgdp_fake', fn () => $fake);
    try {
        [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_fake']);
        [$generated, $document] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_fake', '--print-baseline' => true]);
    } finally {
        DB::purge('fgdp_fake');
    }

    expect($code)->toBe(DatabasePrivilegeCheck::CANNOT_VERIFY)
        ->and($output)->toContain('ERROR the server is not PostgreSQL 16, the major version the privilege baseline is pinned for.')
        ->and($generated)->toBe(DatabasePrivilegeCheck::CANNOT_VERIFY)
        ->and($document)->toContain('ERROR the server is not PostgreSQL 16.');
    // Neither reached the enumeration: the gate comes before any catalog read beyond the session's own.
    $fake->shouldNotHaveReceived('select');
});

// ---------------------------------------------------------------- Group B

function fgdpEnv(string $key): ?string
{
    $value = getenv('R6_ROLE_TEST_'.$key);

    return $value === false || $value === '' ? null : $value;
}

function fgdpClusterConfigured(): bool
{
    foreach (['SOCKET_DIR', 'PORT', 'DATABASE', 'MIGRATOR', 'OWNER', 'RUNTIME', 'RUNTIME_PASSWORD', 'SUPERUSER'] as $key) {
        if (fgdpEnv($key) === null) {
            return false;
        }
    }

    return true;
}

/** Points pgsql_migrate, a runtime connection and the role config at the private cluster. */
function fgdpUseCluster(): void
{
    $base = [
        'driver' => 'pgsql', 'host' => fgdpEnv('SOCKET_DIR'), 'port' => fgdpEnv('PORT'), 'database' => fgdpEnv('DATABASE'),
        'charset' => 'utf8', 'prefix' => '', 'prefix_indexes' => true, 'search_path' => 'public', 'sslmode' => 'disable',
    ];
    config([
        'database.connections.pgsql_migrate' => $base + ['username' => fgdpEnv('MIGRATOR'), 'password' => '', 'server_options' => ['role' => fgdpEnv('OWNER')]],
        'database.connections.fgdp_runtime' => $base + ['username' => fgdpEnv('RUNTIME'), 'password' => fgdpEnv('RUNTIME_PASSWORD')],
    ]);
    DB::purge('pgsql_migrate');
    DB::purge('fgdp_runtime');
    fgdpRoles(fgdpEnv('RUNTIME'), fgdpEnv('OWNER'));
}

function fgdpPdo(string $user, string $password = ''): PDO
{
    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', fgdpEnv('SOCKET_DIR'), fgdpEnv('PORT'), fgdpEnv('DATABASE'));

    return new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

function fgdpSuper(): PDO
{
    return fgdpPdo(fgdpEnv('SUPERUSER'));
}

function fgdpRuntimePdo(): PDO
{
    return fgdpPdo(fgdpEnv('RUNTIME'), (string) fgdpEnv('RUNTIME_PASSWORD'));
}

/** SQLSTATE of $sql on $pdo, or 'ok'. */
function fgdpState(PDO $pdo, string $sql): string
{
    try {
        $pdo->exec($sql);

        return 'ok';
    } catch (PDOException $e) {
        return (string) $e->getCode();
    }
}

/** $sql with the design role names substituted (:runtime, :owner, :db, :super). */
function fgdpSql(string $sql): string
{
    return strtr($sql, [':RUNTIMEUPPER' => strtoupper((string) fgdpEnv('RUNTIME')), ':runtime' => fgdpEnv('RUNTIME'), ':owner' => fgdpEnv('OWNER'), ':db' => fgdpEnv('DATABASE'), ':super' => fgdpEnv('SUPERUSER')]);
}

/**
 * The catalog digest (ownership, normalised ACLs of every relation, column,
 * schema and the database, memberships, the runtime's attributes, function
 * owners and settings, trigger states), read as the superuser.
 */
function fgdpDigest(): string
{
    $rows = fgdpSuper()->query(<<<'SQL'
        select 'rel|' || c.relname || '|' || c.relkind::text || '|' || pg_get_userbyid(c.relowner) || '|' ||
               coalesce((select string_agg(pg_get_userbyid(a.grantor) || '>' || case when a.grantee = 0 then 'PUBLIC' else pg_get_userbyid(a.grantee) end || ':' || a.privilege_type || ':' || a.is_grantable, ',' order by 1)
                         from aclexplode(coalesce(c.relacl, acldefault((case when c.relkind = 'S' then 's' else 'r' end)::"char", c.relowner))) a), '')
          from pg_class c join pg_namespace n on n.oid = c.relnamespace where n.nspname = 'public'
        union all
        select 'col|' || c.relname || '.' || att.attname || '|' ||
               (select string_agg(case when a.grantee = 0 then 'PUBLIC' else pg_get_userbyid(a.grantee) end || ':' || a.privilege_type || ':' || a.is_grantable, ',' order by 1) from aclexplode(att.attacl) a)
          from pg_attribute att join pg_class c on c.oid = att.attrelid join pg_namespace n on n.oid = c.relnamespace
         where n.nspname = 'public' and att.attacl is not null
        union all
        select 'nsp|' || pg_get_userbyid(nspowner) || '|' || coalesce(array_to_string(nspacl, ','), '') from pg_namespace where nspname = 'public'
        union all
        select 'db|' || pg_get_userbyid(datdba) || '|' || coalesce(array_to_string(datacl, ','), '') from pg_database where datname = current_database()
        union all
        select 'mem|' || pg_get_userbyid(roleid) || '>' || pg_get_userbyid(member) || '|' || admin_option || inherit_option || set_option from pg_auth_members
        union all
        select 'role|' || rolname || '|' || rolsuper || rolcreaterole || rolcreatedb || rolbypassrls || rolreplication || rolcanlogin from pg_roles where rolname not like 'pg\_%'
        union all
        select 'fn|' || p.proname || '|' || pg_get_userbyid(p.proowner) || '|' || p.prosecdef || '|' || coalesce(array_to_string(p.proconfig, ','), '') || '|' || coalesce(array_to_string(p.proacl, ','), '')
          from pg_proc p join pg_namespace n on n.oid = p.pronamespace where n.nspname = 'public'
        union all
        select 'trg|' || c.relname || '.' || t.tgname || '|' || t.tgenabled::text from pg_trigger t join pg_class c on c.oid = t.tgrelid join pg_namespace n on n.oid = c.relnamespace where n.nspname = 'public' and not t.tgisinternal
        order by 1
        SQL)->fetchAll(PDO::FETCH_COLUMN);

    return hash('sha256', implode("\n", $rows));
}

/** The schema migrated as the owner role (once); returns nothing. */
function fgdpMigrated(): void
{
    expect(Artisan::call('migrate', ['--database' => 'pgsql_migrate', '--force' => true]))->toBe(0);
}

/**
 * The state before any R6-B3 grant: the runtime holds only SELECT on every
 * table, as the cluster's default privileges gave it.
 */
function fgdpUngranted(): void
{
    $super = fgdpSuper();
    $super->exec(fgdpSql('REVOKE ALL ON ALL TABLES IN SCHEMA public FROM ":runtime"; REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM ":runtime"; GRANT SELECT ON ALL TABLES IN SCHEMA public TO ":runtime"'));
}

/**
 * The state after provisioning (R6-D does this with psql as the superuser):
 * every trigger function pins search_path; pg_stat_statements is installed;
 * then the per-deploy grants are applied.
 */
function fgdpProvisionedAndGranted(): void
{
    $super = fgdpSuper();
    foreach ($super->query("select distinct p.oid::regprocedure::text from pg_trigger t join pg_class c on c.oid = t.tgrelid join pg_namespace n on n.oid = c.relnamespace join pg_proc p on p.oid = t.tgfoid where n.nspname = 'public' and not t.tgisinternal")->fetchAll(PDO::FETCH_COLUMN) as $function) {
        // These trigger functions reference no table (they only raise or compare
        // NEW and OLD), so pinning pg_catalog is safe for every one of them.
        $super->exec("ALTER FUNCTION {$function} SET search_path = pg_catalog, pg_temp");
    }
    // Its own schema, as an administrator would install it: in `public` its views
    // would be objects the owner role does not own.
    $super->exec(fgdpSql('CREATE SCHEMA IF NOT EXISTS fgdp_ext; CREATE EXTENSION IF NOT EXISTS pg_stat_statements SCHEMA fgdp_ext; GRANT USAGE ON SCHEMA fgdp_ext TO ":runtime"'));
    // The production design (D-Q1): the runtime holds exactly the two monitoring roles.
    $super->exec(fgdpSql('GRANT pg_read_all_stats, pg_read_all_settings TO ":runtime"'));
    // Round 3, finding 7: PUBLIC loses CONNECT and TEMPORARY on every other database (an R6-D provisioning step).
    $super->exec('REVOKE CONNECT, TEMPORARY ON DATABASE postgres FROM PUBLIC; REVOKE CONNECT, TEMPORARY ON DATABASE template1 FROM PUBLIC');
    [$code, $output] = fgdpRun('foundation:db-privilege-apply', ['--apply' => true]);
    expect($code)->toBe(0, $output);
}

// PB-7 (D4): where the role-test cluster is required (R6_ROLE_TEST_REQUIRED=1, set only by the CI step that
// starts it), group B never skips: a missing cluster fails here and in every group B test, so it can never
// silently turn into skips again (CG-17).
function fgdpClusterRequired(): bool
{
    return getenv('R6_ROLE_TEST_REQUIRED') === '1';
}

$fgdpSkip = fn () => ! fgdpClusterConfigured() && ! fgdpClusterRequired();
$fgdpSkipReason = 'needs the private PostgreSQL 16 role-test cluster (R6_ROLE_TEST_*, with SUPERUSER); no CI job provides it until PB-7';

it('fails closed when the role-test cluster is required but not configured (PB-7, D4)', function () {
    expect(! fgdpClusterRequired() || fgdpClusterConfigured())
        ->toBeTrue('R6_ROLE_TEST_REQUIRED=1 but the role-test cluster (R6_ROLE_TEST_*, with SUPERUSER) is not configured');
});

afterEach(function () {
    DB::purge('pgsql_migrate');
    DB::purge('fgdp_runtime');
});

it('reports drift before any grant, as the runtime, and names no role', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpUngranted();

    [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime']);

    expect($code)->toBe(DatabasePrivilegeCheck::DRIFT)
        ->and($output)->toContain('FAIL  table users (FULL_DML): the runtime lacks INSERT')
        ->and($output)->toContain('FAIL  table trx_inventory_movements: the runtime cannot UPDATE column inventory_batch_id')
        ->and($output)->toContain('PASS  the runtime holds no elevated attribute')
        ->and($output)->toContain('PASS  the database is owned by a superuser (N-9)')
        ->and($output)->toContain('DB PRIVILEGE CHECK: DRIFT')
        ->and($output)->not->toContain(fgdpEnv('RUNTIME'))
        ->and($output)->not->toContain(fgdpEnv('OWNER'));
})->skip($fgdpSkip, $fgdpSkipReason);

it('dry-runs on the cluster without changing the catalog', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpUngranted();
    $before = fgdpDigest();

    [$code, $output] = fgdpRun('foundation:db-privilege-apply', ['--database' => 'pgsql_migrate', '--json' => true]);
    $report = json_decode($output, true);

    expect($code)->toBe(0)
        ->and($report['apply_would_refuse'])->toBeFalse()
        // Every object differs except the read-only table: the runtime already holds
        // exactly SELECT there, which is its class.
        ->and($report['objects_to_change'])->toBe($report['tables'] + $report['sequences'] - $report['classes']['READ_ONLY_RUNTIME'])
        ->and($report['changed'])->not->toContain('migrations')
        ->and(fgdpDigest())->toBe($before);
})->skip($fgdpSkip, $fgdpSkipReason);

it('applies idempotently and its printed rollback restores the pre-state digest exactly', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpUngranted();
    // Review round 1, T3: a pre-state with a column grant, a grant option, a
    // sequence UPDATE and a missing SELECT, so every path of the rollback runs.
    fgdpSuper()->exec(fgdpSql('GRANT UPDATE (expiration) ON public.cache TO ":runtime"; GRANT SELECT ON public.users TO ":runtime" WITH GRANT OPTION; GRANT UPDATE ON SEQUENCE public.users_id_seq TO ":runtime"; REVOKE SELECT ON public.mst_branches FROM ":runtime"'));
    $pre = fgdpDigest();

    [, $rollback] = fgdpRun('foundation:db-privilege-apply', ['--database' => 'pgsql_migrate', '--print-sql' => true, '--rollback' => true]);
    expect($rollback)->toContain('GRANT SELECT ON TABLE public."users" TO "'.fgdpEnv('RUNTIME').'" WITH GRANT OPTION;')
        ->and($rollback)->toContain('GRANT UPDATE ("expiration") ON TABLE public."cache" TO "'.fgdpEnv('RUNTIME').'";')
        ->and($rollback)->toContain('GRANT UPDATE ON SEQUENCE public."users_id_seq" TO "'.fgdpEnv('RUNTIME').'";');
    expect(fgdpDigest())->toBe($pre);

    [$code, $output] = fgdpRun('foundation:db-privilege-apply', ['--apply' => true]);
    expect($code)->toBe(0, $output)->and($output)->toContain('APPLIED:');
    $granted = fgdpDigest();
    expect($granted)->not->toBe($pre);

    // Idempotent: a second run changes no object and leaves the same digest.
    [$again, $againOutput] = fgdpRun('foundation:db-privilege-apply', ['--apply' => true]);
    expect($again)->toBe(0)->and($againOutput)->toContain('APPLIED: 0 statement(s) for 0 object(s)')
        ->and(fgdpDigest())->toBe($granted);

    // The printed rollback, run as the owner role, restores the pre-state exactly.
    DB::connection('pgsql_migrate')->unprepared($rollback);
    expect(fgdpDigest())->toBe($pre);

    // Forward again reaches the same granted state.
    expect(fgdpRun('foundation:db-privilege-apply', ['--apply' => true])[0])->toBe(0)
        ->and(fgdpDigest())->toBe($granted);
})->skip($fgdpSkip, $fgdpSkipReason);

it('matches once provisioned and granted, with every payment foreign key restricting (round 2, N5; OD-N5-1, OD-N5-3)', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();

    [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime']);

    expect($code)->toBe(DatabasePrivilegeCheck::MATCH, $output)
        ->and($output)->toContain('DB PRIVILEGE CHECK: MATCH')
        ->and($output)->not->toContain('FAIL')
        ->and($output)->not->toContain('NOTE  foreign key')
        ->and($output)->toContain('PASS  every foreign key of a table that is not FULL_DML and has no guard trigger is RESTRICT or NO ACTION on update and on delete (round 2, N5; OD-N5-3)');
})->skip($fgdpSkip, $fgdpSkipReason);

it('fails on each injected drift and matches again once it is undone', function (string $inject, string $undo, string $expected) {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();
    $super = fgdpSuper();

    $super->exec(fgdpSql($inject));
    try {
        [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime']);
        expect($code)->toBe(DatabasePrivilegeCheck::DRIFT, $output)
            ->and($output)->toContain($expected)
            // Round 3, finding 4: no role name in any case, not even inside a longer name.
            ->and(stripos($output, (string) fgdpEnv('RUNTIME')))->toBeFalse()
            ->and(stripos($output, (string) fgdpEnv('OWNER')))->toBeFalse();
    } finally {
        $super->exec(fgdpSql($undo));
    }

    DB::purge('fgdp_runtime');
    expect(fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime'])[0])->toBe(DatabasePrivilegeCheck::MATCH);
})->with([
    'UPDATE on an append-only table' => ['GRANT UPDATE ON public.trx_rme_record_versions TO ":runtime"', 'REVOKE UPDATE ON public.trx_rme_record_versions FROM ":runtime"', 'table trx_rme_record_versions (APPEND_ONLY): the runtime holds UPDATE'],
    'DELETE on an append-only table through PUBLIC' => ['GRANT DELETE ON public.trx_rme_record_versions TO PUBLIC', 'REVOKE DELETE ON public.trx_rme_record_versions FROM PUBLIC', 'the runtime holds DELETE'],
    'TRUNCATE on a FULL_DML table' => ['GRANT TRUNCATE ON public.users TO ":runtime"', 'REVOKE TRUNCATE ON public.users FROM ":runtime"', 'table users (FULL_DML): the runtime holds TRUNCATE'],
    'a missing FULL_DML privilege' => ['REVOKE INSERT ON public.users FROM ":runtime"', 'GRANT INSERT ON public.users TO ":runtime"', 'table users (FULL_DML): the runtime lacks INSERT'],
    'INSERT on the read-only table' => ['GRANT INSERT ON public.migrations TO ":runtime"', 'REVOKE INSERT ON public.migrations FROM ":runtime"', 'table migrations (READ_ONLY_RUNTIME): the runtime holds INSERT'],
    'an unlisted column UPDATE' => ['GRANT UPDATE (id) ON public.trx_inventory_movements TO ":runtime"', 'REVOKE UPDATE (id) ON public.trx_inventory_movements FROM ":runtime"', 'table trx_inventory_movements: the runtime can UPDATE column id'],
    'a column UPDATE on an append-only table' => ['GRANT UPDATE (id) ON public.trx_rme_record_versions TO ":runtime"', 'REVOKE UPDATE (id) ON public.trx_rme_record_versions FROM ":runtime"', 'the runtime holds UPDATE on a column'],
    'a sequence setval' => ['GRANT UPDATE ON SEQUENCE public.users_id_seq TO ":runtime"', 'REVOKE UPDATE ON SEQUENCE public.users_id_seq FROM ":runtime"', 'sequence users_id_seq: the runtime holds UPDATE (setval)'],
    'CREATE on public' => ['GRANT CREATE ON SCHEMA public TO ":runtime"', 'REVOKE CREATE ON SCHEMA public FROM ":runtime"', 'the runtime can CREATE in schema public'],
    'CREATE on the database' => ['GRANT CREATE ON DATABASE ":db" TO ":runtime"', 'REVOKE CREATE ON DATABASE ":db" FROM ":runtime"', 'the runtime can CREATE in the database'],
    'an elevated attribute' => ['ALTER ROLE ":runtime" CREATEDB', 'ALTER ROLE ":runtime" NOCREATEDB', 'the runtime holds CREATEDB'],
    'membership of the owner role' => ['GRANT ":owner" TO ":runtime"', 'REVOKE ":owner" FROM ":runtime"', 'the runtime is a member of the owner role'],
    'all of pg_monitor' => ['GRANT pg_monitor TO ":runtime"', 'REVOKE pg_monitor FROM ":runtime"', 'the runtime is a member of pg_monitor'],
    'server file writes' => ['GRANT pg_write_server_files TO ":runtime"', 'REVOKE pg_write_server_files FROM ":runtime"', 'the runtime is a member of pg_write_server_files'],
    'an object the runtime owns' => ['CREATE FUNCTION public.fgdp_owned() RETURNS int LANGUAGE sql AS $$ select 1 $$; ALTER FUNCTION public.fgdp_owned() OWNER TO ":runtime"', 'DROP FUNCTION public.fgdp_owned()', 'the runtime or a role it reaches owns 1 object(s) in this database'],
    'a disabled guard trigger' => ['ALTER TABLE public.trx_rme_record_versions DISABLE TRIGGER trx_rme_record_versions_immutable', 'ALTER TABLE public.trx_rme_record_versions ENABLE TRIGGER trx_rme_record_versions_immutable', 'trigger trx_rme_record_versions_immutable on trx_rme_record_versions does not fire'],
    'an unpinned trigger function' => ['ALTER FUNCTION public.trx_rme_record_versions_immutable() RESET search_path', 'ALTER FUNCTION public.trx_rme_record_versions_immutable() SET search_path = pg_catalog, pg_temp', 'trigger function trx_rme_record_versions_immutable does not pin search_path with pg_temp last'],
    'a SECURITY DEFINER trigger function' => ['ALTER FUNCTION public.trx_rme_record_versions_immutable() SECURITY DEFINER', 'ALTER FUNCTION public.trx_rme_record_versions_immutable() SECURITY INVOKER', 'trigger function trx_rme_record_versions_immutable is SECURITY DEFINER'],
    'a trigger function another role owns' => ['ALTER FUNCTION public.trx_rme_record_versions_immutable() OWNER TO ":super"', 'ALTER FUNCTION public.trx_rme_record_versions_immutable() OWNER TO ":owner"', 'trigger function trx_rme_record_versions_immutable is not owned by the owner role'],
    'a database owned by a non-superuser (N-9)' => ['ALTER DATABASE ":db" OWNER TO ":owner"', 'ALTER DATABASE ":db" OWNER TO ":super"', 'the database owner is not a superuser (N-9)'],
    'a statistics reset' => ['GRANT EXECUTE ON FUNCTION fgdp_ext.pg_stat_statements_reset(oid, oid, bigint) TO ":runtime"', 'REVOKE EXECUTE ON FUNCTION fgdp_ext.pg_stat_statements_reset(oid, oid, bigint) FROM ":runtime"', 'pg_stat_statements_reset'],
    'a server-file export' => ['GRANT EXECUTE ON FUNCTION pg_catalog.lo_export(oid, text) TO ":runtime"', 'REVOKE EXECUTE ON FUNCTION pg_catalog.lo_export(oid, text) FROM ":runtime"', 'the runtime can EXECUTE lo_export(oid,text)'],
    'switching triggers off' => ['GRANT SET ON PARAMETER session_replication_role TO ":runtime"', 'REVOKE SET ON PARAMETER session_replication_role FROM ":runtime"', 'the runtime holds SET on parameter session_replication_role'],
    // Review round 1, finding 1: triggers switched off by a default, not by the runtime.
    'a role default switches triggers off' => ['ALTER ROLE ":runtime" SET session_replication_role = replica', 'ALTER ROLE ":runtime" RESET session_replication_role', 'session_replication_role is not origin in the runtime session'],
    'a database default switches triggers off' => ['ALTER DATABASE ":db" SET session_replication_role = replica', 'ALTER DATABASE ":db" RESET session_replication_role', 'a default sets session_replication_role for every role in this database'],
    'a role-in-database default switches triggers off' => ['ALTER ROLE ":runtime" IN DATABASE ":db" SET session_replication_role = replica', 'ALTER ROLE ":runtime" IN DATABASE ":db" RESET session_replication_role', 'a default sets session_replication_role for the runtime role in this database'],
    // Finding 2: owner rights through a SECURITY DEFINER function or a rewrite rule.
    'a SECURITY DEFINER function the runtime can run' => ['CREATE FUNCTION public.fgdp_definer() RETURNS int LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$ select 1 $$; ALTER FUNCTION public.fgdp_definer() OWNER TO ":owner"', 'DROP FUNCTION public.fgdp_definer()', 'SECURITY DEFINER function public.fgdp_definer() exists'],
    'a rewrite rule on a table' => ['CREATE RULE fgdp_rule AS ON INSERT TO public.cache DO ALSO NOTHING', 'DROP RULE fgdp_rule ON public.cache', 'table cache carries rewrite rule fgdp_rule'],
    // Finding 3: a writable view.
    'an owner-owned updatable view' => ['CREATE VIEW public.fgdp_view AS SELECT * FROM public.migrations; ALTER VIEW public.fgdp_view OWNER TO ":owner"; GRANT UPDATE ON public.fgdp_view TO ":runtime"', 'DROP VIEW public.fgdp_view', 'relation public.fgdp_view (kind v): the runtime can write to it outside the table registry'],
    // Finding 4: a restricted built-in.
    'reading server files' => ['GRANT EXECUTE ON FUNCTION pg_catalog.pg_read_binary_file(text) TO ":runtime"', 'REVOKE EXECUTE ON FUNCTION pg_catalog.pg_read_binary_file(text) FROM ":runtime"', 'the runtime can EXECUTE pg_read_binary_file(text) beyond its initial privileges (granted to the runtime)'],
    'resetting statistics' => ['GRANT EXECUTE ON FUNCTION pg_catalog.pg_stat_reset() TO ":runtime"', 'REVOKE EXECUTE ON FUNCTION pg_catalog.pg_stat_reset() FROM ":runtime"', 'the runtime can EXECUTE pg_stat_reset() beyond its initial privileges (granted to the runtime)'],
    // Finding 5: parameter privileges.
    'ALTER SYSTEM on a parameter' => ['GRANT ALTER SYSTEM ON PARAMETER archive_command TO ":runtime"', 'REVOKE ALTER SYSTEM ON PARAMETER archive_command FROM ":runtime"', 'the runtime holds ALTER SYSTEM on parameter archive_command'],
    'SET on a superuser parameter' => ['GRANT SET ON PARAMETER log_statement TO ":runtime"', 'REVOKE SET ON PARAMETER log_statement FROM ":runtime"', 'the runtime holds SET on parameter log_statement'],
    // Finding 6: a missing or an unexpected trigger.
    'a dropped guard trigger' => ['DROP TRIGGER trx_rme_record_versions_immutable ON public.trx_rme_record_versions', 'CREATE TRIGGER trx_rme_record_versions_immutable BEFORE UPDATE OR DELETE ON public.trx_rme_record_versions FOR EACH ROW EXECUTE FUNCTION trx_rme_record_versions_immutable()', 'an expected guard trigger is missing or changed: trx_rme_record_versions_immutable on public.trx_rme_record_versions'],
    'an unexpected trigger' => ['CREATE TRIGGER fgdp_extra AFTER INSERT ON public.cache FOR EACH STATEMENT EXECUTE FUNCTION trx_prpcr_refuse_change()', 'DROP TRIGGER fgdp_extra ON public.cache', 'a trigger that is not in the expected list exists: fgdp_extra on public.cache'],
    // Finding 8: a grant option.
    'a grant option' => ['GRANT SELECT ON public.users TO ":runtime" WITH GRANT OPTION', 'REVOKE GRANT OPTION FOR SELECT ON public.users FROM ":runtime"', 'the runtime or a role it reaches holds a grant option (SELECT) on relation users'],
    // Finding 9: TEMPORARY, and a search_path without pg_temp last.
    'TEMPORARY on the database' => ['GRANT TEMPORARY ON DATABASE ":db" TO ":runtime"', 'REVOKE TEMPORARY ON DATABASE ":db" FROM ":runtime"', 'the runtime can create TEMPORARY objects in the database'],
    'a trigger function pinned without pg_temp' => ['ALTER FUNCTION public.trx_rme_amendments_guard() SET search_path = public', 'ALTER FUNCTION public.trx_rme_amendments_guard() SET search_path = pg_catalog, pg_temp', 'trigger function trx_rme_amendments_guard does not pin search_path with pg_temp last'],
    // Finding 13: default privileges.
    // Review round 2 (fix verification), N1: a restricted built-in granted to PUBLIC or to a monitoring role.
    'a restricted built-in granted to PUBLIC' => ['GRANT EXECUTE ON FUNCTION pg_catalog.pg_read_binary_file(text) TO PUBLIC', 'REVOKE EXECUTE ON FUNCTION pg_catalog.pg_read_binary_file(text) FROM PUBLIC', 'the runtime can EXECUTE pg_read_binary_file(text) beyond its initial privileges (granted to PUBLIC)'],
    'a restricted built-in granted to a monitoring role' => ['GRANT EXECUTE ON FUNCTION pg_catalog.pg_stat_reset() TO pg_read_all_stats', 'REVOKE EXECUTE ON FUNCTION pg_catalog.pg_stat_reset() FROM pg_read_all_stats', 'the runtime can EXECUTE pg_stat_reset() beyond its initial privileges (granted to pg_read_all_stats)'],
    // N2: SECURITY DEFINER in pg_catalog, and an event trigger.
    'a SECURITY DEFINER function in pg_catalog' => ['CREATE FUNCTION pg_catalog.fgdp_cat_definer() RETURNS int LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$ select 1 $$', 'DROP FUNCTION pg_catalog.fgdp_cat_definer()', 'SECURITY DEFINER function fgdp_cat_definer() exists'],
    'an event trigger' => ['CREATE FUNCTION public.fgdp_evt() RETURNS event_trigger LANGUAGE plpgsql AS $$ BEGIN END $$; CREATE EVENT TRIGGER fgdp_evt ON ddl_command_end EXECUTE FUNCTION public.fgdp_evt()', 'DROP EVENT TRIGGER fgdp_evt; DROP FUNCTION public.fgdp_evt()', 'event trigger fgdp_evt exists'],
    // N3: table inheritance.
    'table inheritance' => ['CREATE TABLE public.fgdp_parent (key varchar(255)); ALTER TABLE public.cache INHERIT public.fgdp_parent', 'ALTER TABLE public.cache NO INHERIT public.fgdp_parent; DROP TABLE public.fgdp_parent', 'table cache inherits from fgdp_parent'],
    // N6: an object named after a role never prints the role name.
    'a schema named after the runtime' => ['CREATE SCHEMA ":runtime"; GRANT CREATE ON SCHEMA ":runtime" TO ":runtime"', 'DROP SCHEMA ":runtime"', 'the runtime can CREATE in schema <name withheld>'],
    // N7: grant options and ADMIN OPTION held through a reached role, and on a language.
    'a grant option held by a monitoring role' => ['GRANT SELECT ON public.users TO pg_read_all_stats WITH GRANT OPTION', 'REVOKE SELECT ON public.users FROM pg_read_all_stats', 'the runtime or a role it reaches holds a grant option (SELECT) on relation users'],
    'ADMIN OPTION on a monitoring role' => ['GRANT pg_read_all_stats TO ":runtime" WITH ADMIN OPTION', 'REVOKE ADMIN OPTION FOR pg_read_all_stats FROM ":runtime"', 'the runtime or a role it reaches holds ADMIN OPTION on pg_read_all_stats'],
    'a grant option on a language' => ['GRANT USAGE ON LANGUAGE plpgsql TO ":runtime" WITH GRANT OPTION', 'REVOKE USAGE ON LANGUAGE plpgsql FROM ":runtime"', 'holds a grant option (USAGE) on language plpgsql'],
    // N8: ownership and defaults through a reached role; a sequence outside public.
    'an object owned by a monitoring role' => ['CREATE FUNCTION public.fgdp_stats_owned() RETURNS int LANGUAGE sql AS $$ select 1 $$; ALTER FUNCTION public.fgdp_stats_owned() OWNER TO pg_read_all_stats', 'DROP FUNCTION public.fgdp_stats_owned()', 'a built-in role the runtime reaches owns 1 object(s)'],
    'a default privilege for a monitoring role' => ['ALTER DEFAULT PRIVILEGES FOR ROLE ":owner" IN SCHEMA public GRANT ALL ON TABLES TO pg_read_all_stats', 'ALTER DEFAULT PRIVILEGES FOR ROLE ":owner" IN SCHEMA public REVOKE ALL ON TABLES FROM pg_read_all_stats', 'a default privilege gives pg_read_all_stats'],
    'a sequence outside public' => ['CREATE SEQUENCE fgdp_ext.fgdp_seq; GRANT UPDATE ON SEQUENCE fgdp_ext.fgdp_seq TO ":runtime"', 'DROP SEQUENCE fgdp_ext.fgdp_seq', 'sequence fgdp_ext.fgdp_seq: the runtime holds UPDATE (setval)'],
    // T4: a writable partition.
    'a writable partition' => ['CREATE TABLE public.fgdp_part (id int) PARTITION BY RANGE (id); CREATE TABLE public.fgdp_part_1 PARTITION OF public.fgdp_part FOR VALUES FROM (0) TO (10); GRANT INSERT ON public.fgdp_part_1 TO ":runtime"', 'DROP TABLE public.fgdp_part', 'relation public.fgdp_part_1 (kind r): the runtime can write to it outside the table registry'],
    // Review round 3 (verification), finding 1c: the round-1 current-ACL rule, kept.
    'a withheld function granted to the runtime' => ['CREATE FUNCTION pg_catalog.fgdp_restricted() RETURNS int LANGUAGE sql AS $$ select 1 $$; REVOKE EXECUTE ON FUNCTION pg_catalog.fgdp_restricted() FROM PUBLIC; GRANT EXECUTE ON FUNCTION pg_catalog.fgdp_restricted() TO ":runtime"', 'DROP FUNCTION pg_catalog.fgdp_restricted()', 'the runtime can EXECUTE fgdp_restricted(), which PUBLIC may not'],
    // Finding 2: code the runtime runs without a grant.
    'an internal alias of a restricted built-in' => ["CREATE FUNCTION fgdp_ext.fgdp_rd(text) RETURNS bytea LANGUAGE internal STRICT AS 'pg_read_binary_file_all'", 'DROP FUNCTION fgdp_ext.fgdp_rd(text)', 'is internal or C code added after initdb, outside an extension'],
    'an aggregate whose final function is restricted' => ['CREATE AGGREGATE public.fgdp_agg(text) (sfunc = textcat, stype = text, finalfunc = pg_catalog.pg_read_file)', 'DROP AGGREGATE public.fgdp_agg(text)', 'aggregate public.fgdp_agg(text) runs a support function the runtime may not execute'],
    'an extension outside the allowlist' => ['CREATE EXTENSION IF NOT EXISTS pgcrypto SCHEMA fgdp_ext', 'DROP EXTENSION pgcrypto', 'extension pgcrypto is not on the allowlist'],
    // Finding 3: reads outside the registry.
    'a readable credential catalog' => ['GRANT SELECT ON pg_catalog.pg_authid TO PUBLIC', 'REVOKE SELECT ON pg_catalog.pg_authid FROM PUBLIC', 'the runtime can reach system relation pg_authid beyond its initial privileges'],
    'a readable credential column' => ['GRANT SELECT (rolpassword) ON pg_catalog.pg_authid TO pg_read_all_stats', 'REVOKE SELECT (rolpassword) ON pg_catalog.pg_authid FROM pg_read_all_stats', 'the runtime can reach system relation pg_authid (a column) beyond its initial privileges'],
    'a readable view outside the registry' => ['CREATE VIEW fgdp_ext.fgdp_auth AS SELECT rolname FROM pg_catalog.pg_authid; GRANT SELECT ON fgdp_ext.fgdp_auth TO PUBLIC', 'DROP VIEW fgdp_ext.fgdp_auth', 'the runtime can read relation fgdp_ext.fgdp_auth (kind v) outside the table registry'],
    'a privilege on a large object' => ['SELECT lo_create(424242); GRANT SELECT ON LARGE OBJECT 424242 TO ":runtime"', 'SELECT lo_unlink(424242)', 'holds a privilege on 1 large object(s)'],
    // Finding 4: withholding is case-insensitive and inside longer names.
    'a schema whose name contains the runtime name' => ['CREATE SCHEMA ":runtime_data"; GRANT CREATE ON SCHEMA ":runtime_data" TO ":runtime"', 'DROP SCHEMA ":runtime_data"', 'the runtime can CREATE in schema <name withheld>_data'],
    'a schema named after the runtime in upper case' => ['CREATE SCHEMA ":RUNTIMEUPPER"; GRANT CREATE ON SCHEMA ":RUNTIMEUPPER" TO ":runtime"', 'DROP SCHEMA ":RUNTIMEUPPER"', 'the runtime can CREATE in schema <name withheld>'],
    // Finding 5: a guard's search_path widened without touching its body.
    'a guard whose search_path lets public shadow pg_catalog' => ['ALTER FUNCTION public.dms_inventory_ledger_guard() SET search_path = public, pg_catalog, pg_temp', 'ALTER FUNCTION public.dms_inventory_ledger_guard() SET search_path = pg_catalog, pg_temp', 'guard function dms_inventory_ledger_guard settings are not exactly search_path=pg_catalog, pg_temp'],
    'a guard pinned with public after pg_catalog' => ['ALTER FUNCTION public.dms_inventory_ledger_guard() SET search_path = pg_catalog, public, pg_temp', 'ALTER FUNCTION public.dms_inventory_ledger_guard() SET search_path = pg_catalog, pg_temp', 'guard function dms_inventory_ledger_guard settings are not exactly search_path=pg_catalog, pg_temp'],
    // Finding 6: ownership of a language or another database by a reached built-in role.
    'a language owned by a monitoring role' => ['ALTER LANGUAGE plpgsql OWNER TO pg_read_all_stats', 'ALTER LANGUAGE plpgsql OWNER TO ":super"', 'a built-in role the runtime reaches owns 1 object(s)'],
    'another database owned by a monitoring role' => ['ALTER DATABASE postgres OWNER TO pg_read_all_stats', 'ALTER DATABASE postgres OWNER TO ":super"', 'a built-in role the runtime reaches owns 1 object(s)'],
    // Finding 7: another database reachable.
    'CONNECT on another database' => ['GRANT CONNECT ON DATABASE postgres TO PUBLIC', 'REVOKE CONNECT ON DATABASE postgres FROM PUBLIC', 'the runtime can connect to or create in 1 other database(s)'],
    // Finding 9: large-object ACL checks switched off by a default.
    'lo_compat_privileges switched on by a role default' => ['ALTER ROLE ":runtime" SET lo_compat_privileges = on', 'ALTER ROLE ":runtime" RESET lo_compat_privileges', 'lo_compat_privileges is not off in the runtime session'],
    // Review round 4, N1: the check runs with only pg_catalog searched, and public holds nothing unexpected.
    'a shadowing operator in public' => ['CREATE FUNCTION public.fgdp_oideq(oid, integer) RETURNS boolean LANGUAGE sql AS $$ select false $$; CREATE OPERATOR public.= (leftarg = oid, rightarg = integer, function = public.fgdp_oideq)', 'DROP OPERATOR public.= (oid, integer); DROP FUNCTION public.fgdp_oideq(oid, integer)', 'public holds operator public.=(oid,integer)'],
    'a shadowing operator does not hide a real drift' => ['CREATE FUNCTION public.fgdp_oideq(oid, integer) RETURNS boolean LANGUAGE sql AS $$ select false $$; CREATE OPERATOR public.= (leftarg = oid, rightarg = integer, function = public.fgdp_oideq); GRANT SELECT ON pg_catalog.pg_authid TO PUBLIC', 'REVOKE SELECT ON pg_catalog.pg_authid FROM PUBLIC; DROP OPERATOR public.= (oid, integer); DROP FUNCTION public.fgdp_oideq(oid, integer)', 'the runtime can reach system relation pg_authid beyond its initial privileges'],
    'a shadowing function in public' => ['CREATE FUNCTION public.convert_to(text, text) RETURNS bytea LANGUAGE sql AS $$ select null::bytea $$', 'DROP FUNCTION public.convert_to(text, text)', 'public holds function public.convert_to(text,text), which is not a pinned guard function'],
    'a type in public' => ['CREATE TYPE public.fgdp_mood AS ENUM (\'a\')', 'DROP TYPE public.fgdp_mood', 'public holds type fgdp_mood'],
    // N2: a runtime default turning standard_conforming_strings off, alone and hiding a schema.
    'standard_conforming_strings off by a role default' => ['ALTER ROLE ":runtime" SET standard_conforming_strings = off', 'ALTER ROLE ":runtime" RESET standard_conforming_strings', 'standard_conforming_strings is not on in the runtime session'],
    'a schema LIKE-escapes would have hidden' => ['ALTER ROLE ":runtime" SET standard_conforming_strings = off; CREATE SCHEMA pgxtempxx; GRANT CREATE ON SCHEMA pgxtempxx TO ":runtime"', 'DROP SCHEMA pgxtempxx; ALTER ROLE ":runtime" RESET standard_conforming_strings', 'the runtime can CREATE in schema pgxtempxx'],
    // N4: an information_schema relation initdb left without an ACL.
    'an information_schema relation granted to PUBLIC' => ['GRANT SELECT ON information_schema._pg_user_mappings TO PUBLIC', 'REVOKE SELECT ON information_schema._pg_user_mappings FROM PUBLIC', 'system relation information_schema._pg_user_mappings beyond its initial privileges'],
    // N5: any privilege on a sequence outside public.
    'USAGE on a sequence outside public' => ['CREATE SEQUENCE fgdp_ext.fgdp_useq; GRANT USAGE ON SEQUENCE fgdp_ext.fgdp_useq TO ":runtime"', 'DROP SEQUENCE fgdp_ext.fgdp_useq', 'sequence fgdp_ext.fgdp_useq: the runtime holds a privilege on a sequence outside public'],
    // Review round 5, F1: a monitoring membership usable through SET ROLE but not inherited.
    'a non-inherited monitoring membership' => ['REVOKE pg_read_all_stats FROM ":runtime"; GRANT pg_read_all_stats TO ":runtime" WITH INHERIT FALSE, SET TRUE', 'REVOKE pg_read_all_stats FROM ":runtime"; GRANT pg_read_all_stats TO ":runtime"', 'the runtime can SET ROLE to pg_read_all_stats without inheriting it'],
    'a non-inherited membership hiding a table grant' => ['REVOKE pg_read_all_stats FROM ":runtime"; GRANT pg_read_all_stats TO ":runtime" WITH INHERIT FALSE, SET TRUE; GRANT DELETE ON public.trx_rme_record_versions TO pg_read_all_stats', 'REVOKE DELETE ON public.trx_rme_record_versions FROM pg_read_all_stats; REVOKE pg_read_all_stats FROM ":runtime"; GRANT pg_read_all_stats TO ":runtime"', 'the runtime can SET ROLE to pg_read_all_stats without inheriting it'],
    // F3: the rest of the public inventory.
    'a standalone composite type in public' => ['CREATE TYPE public.fgdp_pair AS (a int, b int)', 'DROP TYPE public.fgdp_pair', 'public holds relation fgdp_pair (kind c) outside the table registry'],
    'a text search configuration in public' => ['CREATE TEXT SEARCH CONFIGURATION public.fgdp_ts (COPY = pg_catalog.simple)', 'DROP TEXT SEARCH CONFIGURATION public.fgdp_ts', 'public holds text search configuration fgdp_ts'],
    'a statistics object in public' => ['CREATE STATISTICS public.fgdp_stx ON key, expiration FROM public.cache', 'DROP STATISTICS public.fgdp_stx', 'public holds statistics object fgdp_stx'],
    'an overload of a guard function name' => ['CREATE FUNCTION public.dms_append_only_guard(integer) RETURNS integer LANGUAGE sql AS $$ select 1 $$', 'DROP FUNCTION public.dms_append_only_guard(integer)', 'public holds function public.dms_append_only_guard(integer), which is not a pinned guard function'],
    // Round 2, N5 (OD-N5-3): a foreign-key action that changes rows of a table that is
    // not FULL_DML and has no guard trigger is DRIFT, on the payments and on any such table.
    'a cascading key on the payments' => ['ALTER TABLE public.trx_rme_payments DROP CONSTRAINT trx_rme_payments_branch_id_foreign; ALTER TABLE public.trx_rme_payments ADD CONSTRAINT trx_rme_payments_branch_id_foreign FOREIGN KEY (branch_id) REFERENCES public.mst_branches (id) ON UPDATE CASCADE ON DELETE RESTRICT', 'ALTER TABLE public.trx_rme_payments DROP CONSTRAINT trx_rme_payments_branch_id_foreign; ALTER TABLE public.trx_rme_payments ADD CONSTRAINT trx_rme_payments_branch_id_foreign FOREIGN KEY (branch_id) REFERENCES public.mst_branches (id) ON UPDATE RESTRICT ON DELETE RESTRICT', 'foreign key trx_rme_payments_branch_id_foreign on trx_rme_payments (not FULL_DML, no guard trigger) has ON UPDATE c / ON DELETE r'],
    'a SET NULL key on the payments' => ['ALTER TABLE public.trx_rme_payments DROP CONSTRAINT trx_rme_payments_payment_method_id_foreign; ALTER TABLE public.trx_rme_payments ADD CONSTRAINT trx_rme_payments_payment_method_id_foreign FOREIGN KEY (payment_method_id) REFERENCES public.mst_payment_methods (id) ON UPDATE RESTRICT ON DELETE SET NULL', 'ALTER TABLE public.trx_rme_payments DROP CONSTRAINT trx_rme_payments_payment_method_id_foreign; ALTER TABLE public.trx_rme_payments ADD CONSTRAINT trx_rme_payments_payment_method_id_foreign FOREIGN KEY (payment_method_id) REFERENCES public.mst_payment_methods (id) ON UPDATE RESTRICT ON DELETE RESTRICT', 'foreign key trx_rme_payments_payment_method_id_foreign on trx_rme_payments (not FULL_DML, no guard trigger) has ON UPDATE r / ON DELETE n'],
    'a cascading key on another append-only table without a guard' => ['ALTER TABLE public.trx_rme_receipt_snapshots DROP CONSTRAINT trx_rme_receipt_snapshots_issued_by_foreign; ALTER TABLE public.trx_rme_receipt_snapshots ADD CONSTRAINT trx_rme_receipt_snapshots_issued_by_foreign FOREIGN KEY (issued_by) REFERENCES public.users (id) ON DELETE CASCADE', 'ALTER TABLE public.trx_rme_receipt_snapshots DROP CONSTRAINT trx_rme_receipt_snapshots_issued_by_foreign; ALTER TABLE public.trx_rme_receipt_snapshots ADD CONSTRAINT trx_rme_receipt_snapshots_issued_by_foreign FOREIGN KEY (issued_by) REFERENCES public.users (id) ON DELETE RESTRICT', 'foreign key trx_rme_receipt_snapshots_issued_by_foreign on trx_rme_receipt_snapshots (not FULL_DML, no guard trigger) has ON UPDATE a / ON DELETE c'],
    'a wide default privilege' => ['ALTER DEFAULT PRIVILEGES FOR ROLE ":owner" IN SCHEMA public GRANT ALL ON TABLES TO ":runtime"', 'ALTER DEFAULT PRIVILEGES FOR ROLE ":owner" IN SCHEMA public REVOKE ALL ON TABLES FROM ":runtime"; ALTER DEFAULT PRIVILEGES FOR ROLE ":owner" IN SCHEMA public GRANT SELECT ON TABLES TO ":runtime"', 'a default privilege gives the runtime INSERT on new objects of type r'],
])->skip($fgdpSkip, $fgdpSkipReason);

it('denies the runtime everything outside its class (42501)', function (string $sql) {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();

    expect(fgdpState(fgdpRuntimePdo(), fgdpSql($sql)))->toBe('42501');
})->with([
    'UPDATE an append-only table' => ['UPDATE public.trx_rme_record_versions SET id = id WHERE false'],
    'DELETE from an append-only table' => ['DELETE FROM public.trx_rme_record_versions WHERE false'],
    'TRUNCATE a FULL_DML table' => ['TRUNCATE public.cache'],
    'UPDATE an unlisted column' => ['UPDATE public.trx_inventory_movements SET id = id WHERE false'],
    'DELETE from a column-limited table' => ['DELETE FROM public.trx_inventory_movements WHERE false'],
    'INSERT into migrations' => ["INSERT INTO public.migrations (migration, batch) VALUES ('fgdp', 0)"],
    'setval' => ["SELECT setval('public.users_id_seq', 1)"],
    'CREATE TABLE' => ['CREATE TABLE public.fgdp_runtime_table (id int)'],
    'CREATE SCHEMA' => ['CREATE SCHEMA fgdp_runtime_schema'],
    'reset statistics' => ['SELECT fgdp_ext.pg_stat_statements_reset()'],
    'export a server file' => ["SELECT lo_export(0, '/tmp/fgdp')"],
    'switch triggers off' => ['SET session_replication_role = replica'],
    'assume the owner role' => ['SET ROLE ":owner"'],
    'row-lock an append-only table' => ['SELECT 1 FROM public.trx_rme_record_versions FOR UPDATE'],
])->skip($fgdpSkip, $fgdpSkipReason);

it('lets the runtime row-lock every table that keeps UPDATE, and update the listed columns', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();
    $runtime = fgdpRuntimePdo();
    $failures = [];

    [$entries] = (new RuntimePrivilegeRegistry)->expected();
    foreach ($entries as $table => $entry) {
        if (! in_array($entry['class'], ['FULL_DML', 'APPEND_ONLY_WITH_COLUMNS'], true)) {
            continue;
        }
        foreach (['FOR UPDATE', 'FOR NO KEY UPDATE'] as $lock) {
            $runtime->beginTransaction();
            $state = fgdpState($runtime, "SELECT 1 FROM public.\"{$table}\" {$lock}");
            $runtime->rollBack();
            if ($state !== 'ok') {
                $failures[] = "{$table} {$lock}: {$state}";
            }
        }
        foreach ($entry['columns'] as $column) {
            $state = fgdpState($runtime, "UPDATE public.\"{$table}\" SET \"{$column}\" = \"{$column}\" WHERE false");
            if ($state !== 'ok') {
                $failures[] = "{$table}.{$column} UPDATE: {$state}";
            }
        }
    }

    expect($failures)->toBe([]);
})->skip($fgdpSkip, $fgdpSkipReason);

it('refuses to apply before provisioning and changes nothing', function () {
    fgdpUseCluster();
    fgdpMigrated();
    $super = fgdpSuper();
    $super->exec(fgdpSql('ALTER TABLE public.cache OWNER TO ":super"'));
    try {
        $before = fgdpDigest();
        [$code, $output] = fgdpRun('foundation:db-privilege-apply', ['--apply' => true]);

        expect($code)->toBe(1)
            ->and($output)->toContain('not owned by the owner role: provisioning (R6-D) comes first')
            ->and(fgdpDigest())->toBe($before);
    } finally {
        $super->exec(fgdpSql('ALTER TABLE public.cache OWNER TO ":owner"'));
    }
})->skip($fgdpSkip, $fgdpSkipReason);

it('rolls the whole apply back when the result still differs from the classes', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();
    $super = fgdpSuper();
    // One object to change, and a PUBLIC grant the apply never touches.
    $super->exec(fgdpSql('REVOKE INSERT ON public.users FROM ":runtime"; GRANT DELETE ON public.trx_rme_record_versions TO PUBLIC'));
    try {
        $before = fgdpDigest();
        [$code, $output] = fgdpRun('foundation:db-privilege-apply', ['--apply' => true]);

        expect($code)->toBe(1)
            ->and($output)->toContain('nothing was changed: after the grants the runtime still differs from its classes')
            ->and($output)->toContain('trx_rme_record_versions')
            ->and(fgdpDigest())->toBe($before);
    } finally {
        $super->exec(fgdpSql('REVOKE DELETE ON public.trx_rme_record_versions FROM PUBLIC; GRANT INSERT ON public.users TO ":runtime"'));
    }
})->skip($fgdpSkip, $fgdpSkipReason);

it('refuses to check from any session but the runtime itself', function () {
    fgdpUseCluster();
    fgdpMigrated();

    [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'pgsql_migrate']);

    expect($code)->toBe(DatabasePrivilegeCheck::CANNOT_VERIFY)
        ->and($output)->toContain('not under SET ROLE');
})->skip($fgdpSkip, $fgdpSkipReason);

it('cannot verify, as the runtime, when the configured owner role does not exist (review round 1, T1)', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpRoles(fgdpEnv('RUNTIME'), 'fgdp_no_such_owner');

    [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime']);

    expect($code)->toBe(DatabasePrivilegeCheck::CANNOT_VERIFY)
        ->and($output)->toContain('the configured owner role does not exist')
        ->and($output)->not->toContain(fgdpEnv('RUNTIME'));
})->skip($fgdpSkip, $fgdpSkipReason);

it('reads only, in a read-only transaction, for the check and the dry run (review round 1, T2)', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();
    $seen = [];
    DB::listen(function (QueryExecuted $query) use (&$seen): void {
        $seen[$query->connectionName][] = trim($query->sql);
    });

    expect(fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime'])[0])->toBe(DatabasePrivilegeCheck::MATCH)
        ->and(fgdpRun('foundation:db-privilege-apply', ['--database' => 'pgsql_migrate'])[0])->toBe(0);

    // Round 4, N1/N2: besides reads, the only statements are the two session pins.
    $pins = ['SET LOCAL search_path = pg_catalog', 'SET LOCAL standard_conforming_strings = on'];
    foreach (['fgdp_runtime', 'pgsql_migrate'] as $name) {
        expect($seen[$name][0] ?? null)->toBe('SET TRANSACTION READ ONLY')
            ->and(array_values(array_intersect($seen[$name], $pins)))->toBe($pins);
        foreach (array_slice($seen[$name], 1) as $sql) {
            if (in_array($sql, $pins, true)) {
                continue;
            }
            expect(preg_match('/^(select|with)\b/i', $sql))->toBe(1, "{$name} ran a statement that is not a read: {$sql}");
        }
    }
})->skip($fgdpSkip, $fgdpSkipReason);

it('catches a replaced guard function body that keeps its owner, pin and trigger (review round 2, N4)', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();
    $super = fgdpSuper();
    $original = (string) $super->query("select pg_get_functiondef('public.trx_rme_amendments_guard()'::regprocedure)")->fetchColumn();

    $super->exec('CREATE OR REPLACE FUNCTION public.trx_rme_amendments_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $f$ BEGIN RETURN NEW; END $f$');
    try {
        [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime']);
        expect($code)->toBe(DatabasePrivilegeCheck::DRIFT, $output)
            ->and($output)->toContain('guard function trx_rme_amendments_guard body differs from its pinned SHA-256')
            ->and($output)->not->toContain('does not pin search_path')
            ->and($output)->not->toContain('missing or changed');
    } finally {
        $super->exec($original);
    }

    DB::purge('fgdp_runtime');
    expect(fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime'])[0])->toBe(DatabasePrivilegeCheck::MATCH);
})->skip($fgdpSkip, $fgdpSkipReason);

it('withholds every role name in the apply and dry-run output (review round 4, N3)', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();
    $super = fgdpSuper();
    $noLeak = function (string $output): void {
        expect(stripos($output, (string) fgdpEnv('RUNTIME')))->toBeFalse($output)
            ->and(stripos($output, (string) fgdpEnv('OWNER')))->toBeFalse($output)
            ->and(stripos($output, (string) fgdpEnv('MIGRATOR')))->toBeFalse($output);
    };

    // A public table named after a role: the dry run refuses with the registry error, name withheld.
    $super->exec(fgdpSql('CREATE TABLE public.":runtime_notes" (id int)'));
    try {
        [$code, $output] = fgdpRun('foundation:db-privilege-apply', ['--database' => 'pgsql_migrate']);
        expect($code)->toBe(1)->and($output)->toContain('<name withheld>_notes');
        $noLeak($output);
    } finally {
        $super->exec(fgdpSql('DROP TABLE public.":runtime_notes"'));
    }

    // A writable relation in a schema named after a role: the apply's re-check refuses, name withheld.
    $super->exec(fgdpSql('CREATE SCHEMA ":runtime_x"; CREATE TABLE ":runtime_x".t (id int); GRANT USAGE ON SCHEMA ":runtime_x" TO ":runtime"; GRANT INSERT ON ":runtime_x".t TO ":runtime"'));
    try {
        [$code, $output] = fgdpRun('foundation:db-privilege-apply', ['--apply' => true]);
        expect($code)->toBe(1)->and($output)->toContain('<name withheld>_x');
        $noLeak($output);
    } finally {
        $super->exec(fgdpSql('DROP SCHEMA ":runtime_x" CASCADE'));
    }
})->skip($fgdpSkip, $fgdpSkipReason);

it('accepts a default that sets a protected setting to its safe value (review round 5, F2)', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();
    $super = fgdpSuper();
    $super->exec(fgdpSql('ALTER DATABASE ":db" SET standard_conforming_strings = on; ALTER ROLE ":runtime" SET session_replication_role = origin'));
    try {
        DB::purge('fgdp_runtime');
        [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime']);
        expect($code)->toBe(DatabasePrivilegeCheck::MATCH, $output);
    } finally {
        $super->exec(fgdpSql('ALTER DATABASE ":db" RESET standard_conforming_strings; ALTER ROLE ":runtime" RESET session_replication_role'));
    }
})->skip($fgdpSkip, $fgdpSkipReason);

it('reports the split state read-only: not split where the login owns every table (R6-B4)', function () {
    [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--split-state' => true]);

    expect($code)->toBe(0)->and(trim($output))->toBe('split=0');
})->skip(fn () => DB::connection()->getDriverName() !== 'pgsql', 'needs PostgreSQL as the test database');

it('reports the split state read-only as the runtime: split, and unknown when ownership is mixed (R6-B4)', function () {
    fgdpUseCluster();
    fgdpMigrated();

    [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime', '--split-state' => true]);
    expect($code)->toBe(0)->and(trim($output))->toBe('split=1');

    $super = fgdpSuper();
    $super->exec(fgdpSql('ALTER TABLE public.cache OWNER TO ":runtime"'));
    try {
        DB::purge('fgdp_runtime');
        [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime', '--split-state' => true]);
        expect($code)->toBe(DatabasePrivilegeCheck::CANNOT_VERIFY)->and(trim($output))->toBe('split=unknown');
    } finally {
        // An ownership round trip folds the runtime's explicit grants into owner rights;
        // restore its FULL_DML class grant too, as the per-deploy apply would.
        $super->exec(fgdpSql('ALTER TABLE public.cache OWNER TO ":owner"; GRANT SELECT, INSERT, UPDATE, DELETE ON public.cache TO ":runtime"'));
    }
})->skip($fgdpSkip, $fgdpSkipReason);

/** The deploy preflight's application-code-free probe (scripts/lib/r6-migrate.sh), run on a PDO session. */
function fgdpShellSplitProbe(PDO $pdo): string
{
    $lib = (string) file_get_contents(base_path('scripts/lib/r6-migrate.sh'));
    preg_match("/^_dms_r6_split_sql\\(\\) \\{\\n  cat <<'SQL'\\n(.*?)\\nSQL\\n\\}/ms", $lib, $m);
    expect($m)->toHaveKey(1);

    return (string) $pdo->query($m[1])->fetchColumn();
}

it('gives the same unsplit state from the preflight probe as from the command where the login owns every table (production today; R6-B4, OD-R6-2 v6)', function () {
    $pdo = DB::connection()->getPdo();

    expect(fgdpShellSplitProbe($pdo))->toBe('0')
        ->and(app(DatabasePrivilegeCheck::class)->splitState(null))->toBeFalse();
})->skip(fn () => DB::connection()->getDriverName() !== 'pgsql', 'needs PostgreSQL as the test database');

it('gives the same split state from the preflight probe without application code as from the command (R6-B4, OD-R6-2 v5 A4)', function () {
    fgdpUseCluster();
    fgdpMigrated();

    // Split: the runtime owns no table.
    expect(fgdpShellSplitProbe(fgdpRuntimePdo()))->toBe('1')
        ->and(trim(fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime', '--split-state' => true])[1]))->toBe('split=1');

    // Mixed ownership: both say unknown.
    $super = fgdpSuper();
    $super->exec(fgdpSql('ALTER TABLE public.cache OWNER TO ":runtime"'));
    try {
        DB::purge('fgdp_runtime');
        expect(fgdpShellSplitProbe(fgdpRuntimePdo()))->toBe('unknown')
            ->and(trim(fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime', '--split-state' => true])[1]))->toBe('split=unknown');
    } finally {
        $super->exec(fgdpSql('ALTER TABLE public.cache OWNER TO ":owner"; GRANT SELECT, INSERT, UPDATE, DELETE ON public.cache TO ":runtime"'));
    }
})->skip($fgdpSkip, $fgdpSkipReason);

it('reports an empty database as split only when the login neither owns public nor may create in it (R6-B4 review #11)', function () {
    fgdpUseCluster();
    $super = fgdpSuper();
    $db = 'fgdp_empty_'.bin2hex(random_bytes(3));
    $super->exec("CREATE DATABASE {$db}");
    try {
        $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', fgdpEnv('SOCKET_DIR'), fgdpEnv('PORT'), $db);
        $runtime = fn () => new PDO($dsn, fgdpEnv('RUNTIME'), (string) fgdpEnv('RUNTIME_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        config(['database.connections.fgdp_empty' => config('database.connections.fgdp_runtime'), 'database.connections.fgdp_empty.database' => $db]);
        DB::purge('fgdp_empty');

        // A fresh database: public belongs to pg_database_owner (the superuser here) and PUBLIC may not create in it.
        expect(fgdpShellSplitProbe($runtime()))->toBe('1')
            ->and(app(DatabasePrivilegeCheck::class)->splitState('fgdp_empty'))->toBeTrue();

        // The login owns public: not split.
        $owner = new PDO($dsn, fgdpEnv('SUPERUSER'), '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $owner->exec(fgdpSql('ALTER SCHEMA public OWNER TO ":runtime"'));
        $owner = null;
        DB::purge('fgdp_empty');
        expect(fgdpShellSplitProbe($runtime()))->toBe('0')
            ->and(app(DatabasePrivilegeCheck::class)->splitState('fgdp_empty'))->toBeFalse();
    } finally {
        DB::purge('fgdp_empty');
        $super->exec("DROP DATABASE IF EXISTS {$db} WITH (FORCE)");
    }
})->skip($fgdpSkip, $fgdpSkipReason);

it('prints the same identity digest for two sessions on one database, a different one for another database, and no value (R6-B4 review #2)', function () {
    fgdpUseCluster();
    fgdpMigrated();

    [$codeM, $outM] = fgdpRun('foundation:db-privilege-check', ['--database' => 'pgsql_migrate', '--identity' => true]);
    [$codeR, $outR] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime', '--identity' => true]);
    expect($codeM)->toBe(0, $outM)->and($codeR)->toBe(0, $outR)
        ->and(trim($outM))->toMatch('/^identity=[0-9a-f]{64}$/')->and(trim($outM))->toBe(trim($outR))
        ->and($outR)->not->toContain((string) fgdpEnv('DATABASE'));

    config(['database.connections.fgdp_other' => config('database.connections.fgdp_runtime'), 'database.connections.fgdp_other.database' => 'postgres']);
    DB::purge('fgdp_other');
    [$codeO, $outO] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_other', '--identity' => true]);
    expect(trim($outO))->not->toBe(trim($outR))
        ->and($codeO === 0 ? trim($outO) : 'identity=unknown')->toMatch('/^identity=([0-9a-f]{64}|unknown)$/');
})->skip($fgdpSkip, $fgdpSkipReason);

it('answers identity=unknown with exit 2 when it cannot tell (R6-B4)', function () {
    config(['database.connections.fgdp_nowhere' => ['driver' => 'pgsql', 'host' => '/nonexistent-r6-socket', 'port' => '1', 'database' => 'x', 'username' => 'x', 'password' => '']]);
    [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_nowhere', '--identity' => true]);

    expect($code)->toBe(DatabasePrivilegeCheck::CANNOT_VERIFY)->and(trim($output))->toBe('identity=unknown');
});

// ---------------------------------------------------------------- Group B, R6-B3c (pack 63c §1)

/** The restricted built-in's initial privilege as initdb records it: EXECUTE for the bootstrap superuser only. */
const FGDP_RESTORE_INIT_PRIVS = "INSERT INTO pg_catalog.pg_init_privs SELECT 'pg_catalog.pg_read_binary_file(text)'::regprocedure, 'pg_catalog.pg_proc'::regclass, 0, 'i', ARRAY[pg_catalog.makeaclitem(10, 10, 'EXECUTE', false)] WHERE NOT EXISTS (SELECT 1 FROM pg_catalog.pg_init_privs WHERE objoid = 'pg_catalog.pg_read_binary_file(text)'::regprocedure AND classoid = 'pg_catalog.pg_proc'::regclass)";

/**
 * The structural comparison alone, as the runtime, in a pinned read-only transaction: no R6-B3 rule runs. The
 * baseline is the one for the server's own minor, or for $version when a test simulates another minor.
 */
function fgdpSurfaceDifference(?int $version = null): array
{
    DB::purge('fgdp_runtime');
    $runtime = DB::connection('fgdp_runtime');
    $runtime->beginTransaction();
    try {
        $runtime->statement('SET TRANSACTION READ ONLY');
        RuntimeGrantPlan::pinSession($runtime);
        $surface = RuntimePrivilegeSurface::enumerate($runtime, fgdpEnv('OWNER'));
        $baseline = RuntimePrivilegeSurface::baseline($version ?? (int) $runtime->selectOne("select pg_catalog.current_setting('server_version_num') as v")->v);
        $expected = (new RuntimePrivilegeSurface(new RuntimePrivilegeRegistry))->expected($runtime, $baseline['lines'], $baseline['optional']);

        return RuntimePrivilegeSurface::compare($surface, $expected['required'], $expected['permitted']);
    } finally {
        $runtime->rollBack();
    }
}

/**
 * No configured role name of the cluster, in any case, anywhere in $output. The bootstrap superuser may be
 * called postgres, which the built-in postgresql_fdw_validator contains: a raw baseline is checked without it
 * (the generator itself refuses a role that is a whole identifier of a line).
 */
function fgdpNoRoleName(string $output, bool $withSuperuser = true): void
{
    foreach (array_filter([fgdpEnv('RUNTIME'), fgdpEnv('OWNER'), fgdpEnv('MIGRATOR'), $withSuperuser ? fgdpEnv('SUPERUSER') : null, fgdpEnv('NON_MEMBER')]) as $role) {
        expect(stripos($output, $role))->toBeFalse("a role name appears in the output: {$output}");
    }
}

/** $alter (an ALTER … prefix) OWNER TO the bootstrap superuser, OID 10, whatever the cluster calls it. */
function fgdpToBootstrap(string $alter): string
{
    return "DO \$fgdp\$ BEGIN EXECUTE pg_catalog.format('{$alter} OWNER TO %I', (SELECT rolname FROM pg_catalog.pg_roles WHERE oid = 10)); END \$fgdp\$";
}

/**
 * A fresh database with the allowlisted extensions, reachable as the runtime through the `fgdp_fresh`
 * connection; the runtime is then a plain login holding exactly the two monitoring roles WITH INHERIT TRUE
 * (the provisioning). Dropped afterwards whatever happens. $body receives a superuser handle on it.
 *
 * Review round 1, #5a: the database is copied from template0, which accepts no connection and so still
 * holds initdb's catalogs exactly, however the drift cases changed the role-test database or template1.
 * The shared catalogs (roles, memberships, databases, tablespaces, parameter ACLs) cannot be made fresh
 * inside a shared cluster; the generator refuses them when they differ (round 1, #3), and a truly fresh
 * initdb is PB-7's CI step (`--print-baseline`, then a byte comparison with the fixture).
 */
function fgdpWithFreshDatabase(Closure $body): void
{
    $super = fgdpSuper();
    $super->exec('DROP DATABASE IF EXISTS fgdp_fresh WITH (FORCE)');
    $super->exec('CREATE DATABASE fgdp_fresh TEMPLATE template0');
    try {
        $fresh = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=fgdp_fresh', fgdpEnv('SOCKET_DIR'), fgdpEnv('PORT')), fgdpEnv('SUPERUSER'), '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $fresh->exec('CREATE EXTENSION pg_stat_statements');
        config(['database.connections.fgdp_fresh' => array_merge((array) config('database.connections.fgdp_runtime'), ['database' => 'fgdp_fresh'])]);
        DB::purge('fgdp_fresh');
        $body($fresh);
        $fresh = null;
    } finally {
        DB::purge('fgdp_fresh');
        $super->exec('DROP DATABASE IF EXISTS fgdp_fresh WITH (FORCE)');
    }
}

it('regenerates the pinned baseline, with the reviewed deltas up to the server\'s minor, byte for byte from a fresh database (R6-B3c, C3)', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();
    $version = fgdpServerVersion();

    fgdpWithFreshDatabase(function () use ($version): void {
        [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_fresh', '--print-baseline' => true]);

        // The cluster is a fresh initdb of the running minor (PB-7's step), so the fresh database must print the
        // base adjusted by every reviewed delta up to that minor: the base itself on 16.15, plus one line on 16.16.
        // A difference in a newer minor fails here until a reviewed PR adds its delta.
        expect($code)->toBe(0, $output)
            ->and($output)->toBe(fgdpFreshDocument($version));
        if ($version <= RuntimePrivilegeSurface::baseline($version)['base_version_num']) {
            expect(hash('sha256', $output))->toBe(FGDP_BASELINE_SHA256);
        }
        fgdpNoRoleName($output, false);
    });
})->skip($fgdpSkip, $fgdpSkipReason);

it('generates the baseline beside a role whose name is part of a built-in name, and refuses one equal to a built-in name (R6-B3c, C3)', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();
    $super = fgdpSuper();

    fgdpWithFreshDatabase(function () use ($super): void {
        // Part of postgresql_fdw_validator, as a bootstrap superuser called postgres would be.
        $super->exec('CREATE ROLE fdw_validator NOLOGIN');
        try {
            [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_fresh', '--print-baseline' => true]);
            expect($code)->toBe(0, $output)->and($output)->toBe(fgdpFreshDocument(fgdpServerVersion()));
        } finally {
            $super->exec('DROP ROLE fdw_validator');
        }

        // Equal to the built-in function abs: the line would name the role, so nothing is printed.
        $super->exec('CREATE ROLE abs NOLOGIN');
        try {
            [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_fresh', '--print-baseline' => true]);
            expect($code)->toBe(DatabasePrivilegeCheck::CANNOT_VERIFY)
                ->and($output)->toContain('ERROR a baseline line names a role of this cluster')
                ->and($output)->not->toContain('pg_catalog.abs(');
        } finally {
            $super->exec('DROP ROLE abs');
        }
    });
})->skip($fgdpSkip, $fgdpSkipReason);

it('refuses to generate a baseline when an initial privilege was changed, and generates it again once undone (R6-B3c, review round 1, #3)', function (string $inject, string $undo, string $reason) {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();

    fgdpWithFreshDatabase(function (PDO $fresh) use ($inject, $undo, $reason): void {
        $fresh->exec(fgdpSql($inject));
        try {
            [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_fresh', '--print-baseline' => true]);
            expect($code)->toBe(DatabasePrivilegeCheck::CANNOT_VERIFY, $output)
                ->and($output)->toMatch('/^ERROR the (database|cluster) is not fresh: /m')
                ->and($output)->toContain($reason)
                ->and($output)->toContain('DB PRIVILEGE BASELINE: CANNOT GENERATE');
            fgdpNoRoleName($output);
        } finally {
            $fresh->exec(fgdpSql($undo));
        }
        DB::purge('fgdp_fresh');
        [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_fresh', '--print-baseline' => true]);
        expect($code)->toBe(0, $output)->and($output)->toBe(fgdpFreshDocument(fgdpServerVersion()));
    });
})->with([
    'a catalog readable by PUBLIC' => ['GRANT SELECT ON pg_catalog.pg_authid TO PUBLIC', 'REVOKE SELECT ON pg_catalog.pg_authid FROM PUBLIC', 'the database is not fresh: 1 object(s) carry privileges that differ from their initial privileges'],
    'a catalog column readable by PUBLIC' => ['GRANT SELECT (subconninfo) ON pg_catalog.pg_subscription TO PUBLIC', 'REVOKE SELECT (subconninfo) ON pg_catalog.pg_subscription FROM PUBLIC', 'the database is not fresh: 1 object(s) carry privileges'],
    'a restricted built-in executable by PUBLIC' => ['GRANT EXECUTE ON FUNCTION pg_catalog.pg_read_binary_file(text) TO PUBLIC', 'REVOKE EXECUTE ON FUNCTION pg_catalog.pg_read_binary_file(text) FROM PUBLIC', 'the database is not fresh: 1 object(s) carry privileges'],
    'an information_schema view revoked from PUBLIC' => ['REVOKE SELECT ON information_schema.tables FROM PUBLIC', 'GRANT SELECT ON information_schema.tables TO PUBLIC', 'the database is not fresh: 1 object(s) carry privileges'],
    'an extension member beyond its extension\'s initial privilege' => ['GRANT EXECUTE ON FUNCTION public.pg_stat_statements_reset(oid, oid, bigint) TO PUBLIC', 'REVOKE EXECUTE ON FUNCTION public.pg_stat_statements_reset(oid, oid, bigint) FROM PUBLIC', 'the database is not fresh: 1 object(s) carry privileges'],
    'a tablespace grant' => ['GRANT CREATE ON TABLESPACE pg_default TO PUBLIC', 'REVOKE CREATE ON TABLESPACE pg_default FROM PUBLIC', 'the database is not fresh: 1 object(s) carry privileges'],
    'a parameter ACL' => ['GRANT SET ON PARAMETER log_statement TO PUBLIC', 'REVOKE SET ON PARAMETER log_statement FROM PUBLIC', 'the cluster is not fresh: pg_parameter_acl holds 1 row(s)'],
    // Review round 2, N2: a new owner's default ACL is not an initial privilege.
    'a built-in function owned by the login' => ['ALTER FUNCTION pg_catalog.pg_sleep(double precision) OWNER TO ":runtime"', fgdpToBootstrap('ALTER FUNCTION pg_catalog.pg_sleep(double precision)'), 'object(s) created by initdb are no longer owned by the bootstrap superuser'],
    'a built-in type owned by a monitoring role' => ['ALTER TYPE pg_catalog.int4 OWNER TO pg_read_all_stats', fgdpToBootstrap('ALTER TYPE pg_catalog.int4'), 'object(s) created by initdb are no longer owned by the bootstrap superuser'],
    'the information_schema schema owned by the login' => ['ALTER SCHEMA information_schema OWNER TO ":runtime"', fgdpToBootstrap('ALTER SCHEMA information_schema'), 'object(s) created by initdb are no longer owned by the bootstrap superuser'],
    'an information_schema view owned by a monitoring role' => ['ALTER VIEW information_schema.tables OWNER TO pg_read_all_stats', fgdpToBootstrap('ALTER VIEW information_schema.tables'), 'object(s) created by initdb are no longer owned by the bootstrap superuser'],
    // Review round 2, N3: a member added outside its extension's schema is an object beyond the extension.
    'a function added to pg_stat_statements from pg_catalog' => ["CREATE FUNCTION pg_catalog.zz_probe() RETURNS integer LANGUAGE sql AS 'select 1'; ALTER EXTENSION pg_stat_statements ADD FUNCTION pg_catalog.zz_probe()", 'ALTER EXTENSION pg_stat_statements DROP FUNCTION pg_catalog.zz_probe(); DROP FUNCTION pg_catalog.zz_probe()', 'the database is not fresh: 1 object(s) or default(s) exist beyond initdb and the allowlisted extensions'],
    // Review round 2, N6: a column whose initial grant was revoked entirely has a NULL ACL again.
    'a catalog column grant revoked from PUBLIC' => ['REVOKE SELECT (subname) ON pg_catalog.pg_subscription FROM PUBLIC', 'GRANT SELECT (subname) ON pg_catalog.pg_subscription TO PUBLIC', 'the database is not fresh: 1 object(s) carry privileges that differ from their initial privileges'],
])->skip($fgdpSkip, $fgdpSkipReason);

it('refuses to generate a baseline from a database that is not fresh, and names no role (R6-B3c, C3)', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();

    [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime', '--print-baseline' => true]);

    expect($code)->toBe(DatabasePrivilegeCheck::CANNOT_VERIFY)
        ->and($output)->toContain('ERROR the database is not fresh')
        ->and($output)->toContain('DB PRIVILEGE BASELINE: CANNOT GENERATE');
    fgdpNoRoleName($output);
})->skip($fgdpSkip, $fgdpSkipReason);

it('cannot verify, as the runtime, against a baseline that does not match its pin (R6-B3c, C2)', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();
    config(['runtime_privilege_classes.baseline.sha256' => str_repeat('a', 64)]);

    [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime', '--json' => true]);
    $report = json_decode($output, true);

    expect($code)->toBe(DatabasePrivilegeCheck::CANNOT_VERIFY)
        ->and($report['verdict'])->toBe('CANNOT VERIFY')
        ->and($report['problems'])->toBe(['the PostgreSQL 16 baseline fixture does not match its pinned SHA-256.'])
        ->and($report)->toHaveKeys(['status', 'problems', 'passed', 'notes', 'surface'])
        ->and($report['surface'])->toBeNull();
})->skip($fgdpSkip, $fgdpSkipReason);

it('matches structurally on the provisioned layout, with the JSON shape kept and extended (R6-B3c, C4)', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();

    [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime', '--json' => true]);
    $report = json_decode($output, true);

    expect($code)->toBe(DatabasePrivilegeCheck::MATCH, $output)
        ->and(array_keys($report))->toBe(['verdict', 'status', 'problems', 'passed', 'notes', 'surface'])
        ->and($report['surface']['verdict'])->toBe('MATCH')
        ->and($report['surface']['extra'])->toBe([])
        ->and($report['surface']['missing'])->toBe([])
        ->and($report['surface']['baseline_sha256'])->toBe(FGDP_BASELINE_SHA256)
        ->and($report['surface']['baseline_delta_sha256'])->toBe(FGDP_BASELINE_DELTAS_SHA256)
        ->and($report['surface']['server_version_num'])->toBe(fgdpServerVersion())
        ->and($report['surface']['items'])->toBe($report['surface']['required'] + $report['surface']['permitted_present'])
        ->and($report['passed'])->toContain("the runtime's privilege surface equals the expected set exactly: the pinned PostgreSQL 16 baseline, the registry and the layout (R6-B3c)")
        ->and(fgdpSurfaceDifference())->toBe(['extra' => [], 'missing' => []]);
    fgdpNoRoleName($output);
})->skip($fgdpSkip, $fgdpSkipReason);

/**
 * $sql as the superuser. A string runs in one call on $super. A list runs one statement per call, because CREATE
 * and DROP DATABASE cannot run inside a multi-statement string; a [database, statement] pair runs on that database.
 */
function fgdpSuperExec(PDO $super, string|array $sql): void
{
    foreach (is_string($sql) ? [$sql] : $sql as $step) {
        if (is_array($step)) {
            [$database, $statement] = $step;
            $other = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', fgdpEnv('SOCKET_DIR'), fgdpEnv('PORT'), $database), fgdpEnv('SUPERUSER'), '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $other->exec(fgdpSql($statement));
            $other = null;

            continue;
        }
        $super->exec(fgdpSql($step));
    }
}

it('reports a privilege no R6-B3 rule enumerates as an extra surface item, and matches once it is undone (R6-B3c)', function (string|array $inject, string|array $undo, string $line, bool $exactly = false) {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();
    $super = fgdpSuper();

    fgdpSuperExec($super, $inject);
    try {
        [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime']);
        $failures = array_values(array_filter(explode("\n", $output), fn (string $l): bool => str_starts_with($l, 'FAIL  ')));

        expect($code)->toBe(DatabasePrivilegeCheck::DRIFT, $output)
            ->and($output)->toContain("FAIL  surface: extra {$line}\n")
            // No R6-B3 rule sees it: every failure is a structural one.
            ->and(array_values(array_filter($failures, fn (string $l): bool => ! str_starts_with($l, 'FAIL  surface: '))))->toBe([]);
        if ($exactly) {
            expect($failures)->toBe(["FAIL  surface: extra {$line}"]);
        }
        fgdpNoRoleName($output);
    } finally {
        fgdpSuperExec($super, $undo);
    }

    DB::purge('fgdp_runtime');
    expect(fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime'])[0])->toBe(DatabasePrivilegeCheck::MATCH);
})->with([
    'USAGE on a new type outside public' => ["CREATE TYPE fgdp_ext.fgdp_kind AS ENUM ('a'); GRANT USAGE ON TYPE fgdp_ext.fgdp_kind TO \":runtime\"", 'DROP TYPE fgdp_ext.fgdp_kind', 'type|fgdp_ext.fgdp_kind|USAGE|RUNTIME|NO'],
    'USAGE on a foreign-data wrapper' => ['CREATE FOREIGN DATA WRAPPER fgdp_fdw; GRANT USAGE ON FOREIGN DATA WRAPPER fgdp_fdw TO ":runtime"', 'DROP FOREIGN DATA WRAPPER fgdp_fdw', 'foreign-data wrapper|fgdp_fdw|USAGE|RUNTIME|NO'],
    'CREATE on a tablespace' => ['GRANT CREATE ON TABLESPACE pg_default TO ":runtime"', 'REVOKE CREATE ON TABLESPACE pg_default FROM ":runtime"', 'tablespace|pg_default|CREATE|RUNTIME|NO'],
    'USAGE on a language, granted to the runtime itself' => ['GRANT USAGE ON LANGUAGE plpgsql TO ":runtime"', 'REVOKE USAGE ON LANGUAGE plpgsql FROM ":runtime"', 'language|plpgsql|USAGE|RUNTIME|NO'],
    // Review round 4 residual: the catalog TOAST tables (here pg_authid's, which holds rolpassword).
    'a readable catalog TOAST table' => ['GRANT SELECT ON pg_toast.pg_toast_1260 TO PUBLIC', 'REVOKE SELECT ON pg_toast.pg_toast_1260 FROM PUBLIC', 'toast table|toast of pg_catalog.pg_authid|SELECT|PUBLIC|NO'],
    // Review round 3, findings 1a/1b: the initial-privilege baseline lived in a mutable catalog.
    'a restricted built-in whose initial privilege was erased (round 3, 1a)' => ['GRANT EXECUTE ON FUNCTION pg_catalog.pg_read_binary_file(text) TO pg_read_all_stats; ALTER EXTENSION plpgsql ADD FUNCTION pg_catalog.pg_read_binary_file(text); ALTER EXTENSION plpgsql DROP FUNCTION pg_catalog.pg_read_binary_file(text)', 'REVOKE EXECUTE ON FUNCTION pg_catalog.pg_read_binary_file(text) FROM pg_read_all_stats; '.FGDP_RESTORE_INIT_PRIVS, 'function|pg_catalog.pg_read_binary_file(text)|EXECUTE|pg_read_all_stats|NO'],
    'a restricted built-in whose initial privilege was forged (round 3, 1b)' => ['GRANT EXECUTE ON FUNCTION pg_catalog.pg_read_binary_file(text) TO pg_read_all_stats; ALTER EXTENSION plpgsql ADD FUNCTION pg_catalog.pg_read_binary_file(text)', 'ALTER EXTENSION plpgsql DROP FUNCTION pg_catalog.pg_read_binary_file(text); REVOKE EXECUTE ON FUNCTION pg_catalog.pg_read_binary_file(text) FROM pg_read_all_stats; '.FGDP_RESTORE_INIT_PRIVS, 'function|extension:plpgsql.pg_read_binary_file(text)|EXECUTE|pg_read_all_stats|NO'],
    // Review round 4 residual: a readable view moved into an allowlisted extension.
    'a credential view moved into an allowlisted extension' => ['CREATE VIEW fgdp_ext.fgdp_authview AS SELECT rolname FROM pg_catalog.pg_authid; GRANT SELECT ON fgdp_ext.fgdp_authview TO PUBLIC; ALTER EXTENSION pg_stat_statements ADD VIEW fgdp_ext.fgdp_authview', 'ALTER EXTENSION pg_stat_statements DROP VIEW fgdp_ext.fgdp_authview; DROP VIEW fgdp_ext.fgdp_authview', 'view|extension:pg_stat_statements.fgdp_authview|SELECT|PUBLIC|NO'],
    // R6-B3c review round 1, #1: a member added outside its extension's schema under a real member's name
    // keeps its real schema, so it cannot reproduce the baseline's line for that member.
    'a credential view named like a member, added to the extension from public' => ['CREATE VIEW public.pg_stat_statements AS SELECT rolname, rolpassword FROM pg_catalog.pg_authid; GRANT SELECT ON public.pg_stat_statements TO PUBLIC; ALTER EXTENSION pg_stat_statements ADD VIEW public.pg_stat_statements', 'ALTER EXTENSION pg_stat_statements DROP VIEW public.pg_stat_statements; DROP VIEW public.pg_stat_statements', 'view|public.pg_stat_statements|SELECT|PUBLIC|NO'],
    'a function named like a member, added to the extension from pg_catalog' => ["CREATE FUNCTION pg_catalog.pg_stat_statements(boolean) RETURNS integer LANGUAGE sql AS 'select 1'; ALTER EXTENSION pg_stat_statements ADD FUNCTION pg_catalog.pg_stat_statements(boolean)", 'ALTER EXTENSION pg_stat_statements DROP FUNCTION pg_catalog.pg_stat_statements(boolean); DROP FUNCTION pg_catalog.pg_stat_statements(boolean)', 'function|pg_catalog.pg_stat_statements(boolean)|EXECUTE|PUBLIC|NO'],
    // Review of the N1 fix, #1: PB-7's acceptance no longer leaves the suites' database behind, so this case keeps the
    // pg_shdepend branch for other databases covered: a grant in a database the runtime cannot even connect to.
    'USAGE on a schema in another database the runtime cannot connect to' => [
        ['DROP DATABASE IF EXISTS fgdp_side WITH (FORCE)', 'CREATE DATABASE fgdp_side TEMPLATE template0', 'REVOKE CONNECT, TEMPORARY ON DATABASE fgdp_side FROM PUBLIC', ['fgdp_side', 'GRANT USAGE ON SCHEMA public TO ":runtime"']],
        ['DROP DATABASE IF EXISTS fgdp_side WITH (FORCE)'],
        'object in another database|OTHER_DATABASE pg_namespace|PRIVILEGE|RUNTIME|NO',
        true, // that line and nothing else
    ],
])->skip($fgdpSkip, $fgdpSkipReason);

it('matches with pg_stat_statements in public as well as in its own schema (R6-B3c, review round 1, #1)', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();
    $super = fgdpSuper();

    // PB-8 §5: production keeps the extension in `public`; the runtime then needs no USAGE on another schema.
    $super->exec(fgdpSql('ALTER EXTENSION pg_stat_statements SET SCHEMA public; REVOKE USAGE ON SCHEMA fgdp_ext FROM ":runtime"'));
    try {
        DB::purge('fgdp_runtime');
        [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime']);
        expect($code)->toBe(DatabasePrivilegeCheck::MATCH, $output)
            ->and(fgdpSurfaceDifference())->toBe(['extra' => [], 'missing' => []]);
    } finally {
        $super->exec(fgdpSql('ALTER EXTENSION pg_stat_statements SET SCHEMA fgdp_ext; GRANT USAGE ON SCHEMA fgdp_ext TO ":runtime"'));
    }

    DB::purge('fgdp_runtime');
    expect(fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime'])[0])->toBe(DatabasePrivilegeCheck::MATCH);
})->skip($fgdpSkip, $fgdpSkipReason);

/**
 * The test seam for a minor this cluster does not run: the runtime connection, as `fgdp_sim`, on which only the
 * server_version_num read answers $version. Every other query reaches the real cluster; no production path reads it.
 */
function fgdpSimulatedMinor(int $version): string
{
    config(['database.connections.fgdp_sim' => config('database.connections.fgdp_runtime')]);
    DB::purge('fgdp_sim');
    DB::extend('fgdp_sim', fn (array $config): PostgresConnection => new class((new PostgresConnector)->connect($config), (string) $config['database'], '', $config, $version) extends PostgresConnection
    {
        public function __construct($pdo, string $database, string $prefix, array $config, private readonly int $simulated)
        {
            parent::__construct($pdo, $database, $prefix, $config);
        }

        public function selectOne($query, $bindings = [], $useReadPdo = true)
        {
            $row = parent::selectOne($query, $bindings, $useReadPdo);
            if (is_string($query) && str_contains($query, "current_setting('server_version_num')") && is_object($row)) {
                $row->v = (string) $this->simulated;
            }

            return $row;
        }
    });

    return 'fgdp_sim';
}

/** Whether the cluster's own initdb created the 16.16 function (a fresh initdb of 16.16 or later, as PB-7's CI is). */
function fgdpHasPg1616Function(): bool
{
    return (bool) fgdpSuper()->query("select pg_catalog.to_regprocedure('pg_catalog.binary_upgrade_set_next_attribute_versions(pg_lsn[])') is not null")->fetchColumn();
}

/** The 16.16 function as a fresh 16.16 initdb has it (upstream 0c8ffa1a, pg_proc oid 4551), made by the superuser. */
const FGDP_PG1616_CREATE = "CREATE FUNCTION pg_catalog.binary_upgrade_set_next_attribute_versions(pg_lsn[]) RETURNS void LANGUAGE sql AS 'select 1'";
const FGDP_PG1616_DROP = 'DROP FUNCTION pg_catalog.binary_upgrade_set_next_attribute_versions(pg_lsn[])';

/**
 * Runs $body with PUBLIC EXECUTE revoked from $function (a built-in, or one made here), then restores its ACL exactly:
 * a NULL (default) ACL is NULL again, not an equivalent explicit one.
 */
function fgdpWithoutPublicExecute(PDO $super, string $function, Closure $body): void
{
    $acl = fn (): mixed => $super->query("select proacl::text from pg_catalog.pg_proc where oid = '{$function}'::pg_catalog.regprocedure")->fetchColumn();
    $before = $acl();
    $super->exec("REVOKE EXECUTE ON FUNCTION {$function} FROM PUBLIC");
    try {
        $body();
    } finally {
        $super->exec("GRANT EXECUTE ON FUNCTION {$function} TO PUBLIC");
        if ($before === null) {
            $super->exec("UPDATE pg_catalog.pg_proc SET proacl = NULL WHERE oid = '{$function}'::pg_catalog.regprocedure");
        }
        expect($acl())->toBe($before);
    }
}

/** @return list<string> the FAIL lines of a check's output */
function fgdpFailures(string $output): array
{
    return array_values(array_filter(explode("\n", $output), fn (string $l): bool => str_starts_with($l, 'FAIL  ')));
}

it('checks a 16.16 server against the base and the reviewed delta: the new function matches there, and is extra below 16.16 or without the delta (R6-B3c, PR #716 CI)', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();
    $super = fgdpSuper();
    $extra = ['FAIL  surface: extra '.FGDP_PG1616_ITEM];
    $check = fn (int $version): array => fgdpRun('foundation:db-privilege-check', ['--database' => fgdpSimulatedMinor($version)]);
    // On a 16.15 cluster the function is made here; a 16.16 cluster (PB-7 in CI) already has it from initdb.
    $native = fgdpHasPg1616Function();

    if (! $native) {
        // A cluster updated in place to 16.16 keeps its 16.15 catalog, without the function: that matches too.
        [$code, $output] = $check(160016);
        expect($code)->toBe(DatabasePrivilegeCheck::MATCH, $output)
            ->and($output)->not->toContain("NOTE  the server's minor");
        $super->exec(FGDP_PG1616_CREATE);
    }
    try {
        [$code, $output] = $check(160016);
        expect($code)->toBe(DatabasePrivilegeCheck::MATCH, $output)
            ->and(fgdpSurfaceDifference(160016))->toBe(['extra' => [], 'missing' => []]);

        // Below 16.16 the item keeps its base state: exactly that extra line, and no R6-B3 rule sees it.
        [$code, $output] = $check(160015);
        expect($code)->toBe(DatabasePrivilegeCheck::DRIFT, $output)->and(fgdpFailures($output))->toBe($extra);

        // Without the reviewed delta, a 16.16 server reports it as well.
        fgdpWithDeltaFile("base|160015\nreviewed-through|160016\n", function () use ($check, $extra): void {
            [$code, $output] = $check(160016);
            expect($code)->toBe(DatabasePrivilegeCheck::DRIFT, $output)->and(fgdpFailures($output))->toBe($extra);
        });

        // Optional, never required (review of a3c54af9, finding 1): with the function present but its PUBLIC EXECUTE
        // revoked, the item is absent from the surface, and 16.16 still matches. This runs on a native 16.16 cluster
        // too, where the block above that checks an absent function cannot.
        fgdpWithoutPublicExecute($super, 'pg_catalog.binary_upgrade_set_next_attribute_versions(pg_lsn[])', function () use ($check): void {
            [$code, $output] = $check(160016);
            expect($code)->toBe(DatabasePrivilegeCheck::MATCH, $output);
        });
    } finally {
        if (! $native) {
            $super->exec(FGDP_PG1616_DROP);
        }
    }

    DB::purge('fgdp_runtime');
    expect(fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime'])[0])->toBe(DatabasePrivilegeCheck::MATCH);
})->skip($fgdpSkip, $fgdpSkipReason);

it('treats a reviewed "-" delta as optional from its minor on: a built-in grant a newer initdb drops may be absent there, and is missing below it (R6-B3c, review of a3c54af9, finding 2)', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();
    $super = fgdpSuper();
    $check = fn (int $version): array => fgdpRun('foundation:db-privilege-check', ['--database' => fgdpSimulatedMinor($version)]);
    $function = 'pg_catalog.binary_upgrade_set_missing_value(oid,text,text)';
    $item = "function|{$function}|EXECUTE|PUBLIC|NO";
    // A 16.16 cluster (PB-7 in CI) also has the 16.16 function from initdb, which is extra below 16.16.
    $below = fgdpHasPg1616Function() ? ['FAIL  surface: extra '.FGDP_PG1616_ITEM, "FAIL  surface: missing {$item}"] : ["FAIL  surface: missing {$item}"];
    $committed = config('runtime_privilege_classes.baseline_deltas');

    // A temporary delta file: the committed 16.16 item, and a hypothetical 16.16 initdb that no longer grants PUBLIC
    // EXECUTE on a base function.
    fgdpWithDeltaFile("base|160015\nreviewed-through|160016\n160016|+|".FGDP_PG1616_ITEM."\n160016|-|{$item}\n", function () use ($super, $check, $function, $below): void {
        fgdpWithoutPublicExecute($super, $function, function () use ($check, $below): void {
            [$code, $output] = $check(160016);
            expect($code)->toBe(DatabasePrivilegeCheck::MATCH, $output);

            // Below its minor the item keeps its base state: required, so exactly that missing line.
            [$code, $output] = $check(160015);
            expect($code)->toBe(DatabasePrivilegeCheck::DRIFT, $output)->and(fgdpFailures($output))->toBe($below);
        });

        // Restored: the grant is back, and 16.16 still matches (an in-place-updated cluster keeps it).
        [$code, $output] = $check(160016);
        expect($code)->toBe(DatabasePrivilegeCheck::MATCH, $output);
    });

    expect(config('runtime_privilege_classes.baseline_deltas'))->toBe($committed);
    DB::purge('fgdp_runtime');
    expect(fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime'])[0])->toBe(DatabasePrivilegeCheck::MATCH);
})->skip($fgdpSkip, $fgdpSkipReason);

it('checks an unknown newer minor against the latest known set: a further new item is DRIFT, with a NOTE; an older minor gets the base (R6-B3c)', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();
    $super = fgdpSuper();
    $check = fn (int $version): array => fgdpRun('foundation:db-privilege-check', ['--database' => fgdpSimulatedMinor($version)]);
    $newer = "NOTE  the server's minor is 16.17, newer than the last reviewed minor (16.16)";
    $native = fgdpHasPg1616Function();

    if (! $native) {
        $super->exec(FGDP_PG1616_CREATE);
    }
    try {
        // 16.17 is not reviewed: it is compared with the 16.16 set, so the 16.16 item matches ...
        [$code, $output] = $check(160017);
        expect($code)->toBe(DatabasePrivilegeCheck::MATCH, $output)->and($output)->toContain($newer);

        // ... and anything a 16.17 initdb might add is DRIFT until a reviewed PR adds its delta.
        $super->exec("CREATE FUNCTION pg_catalog.fgdp_minor_builtin() RETURNS integer LANGUAGE sql AS 'select 1'");
        try {
            [$code, $output] = $check(160017);
            expect($code)->toBe(DatabasePrivilegeCheck::DRIFT, $output)
                ->and(fgdpFailures($output))->toBe(['FAIL  surface: extra function|pg_catalog.fgdp_minor_builtin()|EXECUTE|PUBLIC|NO'])
                ->and($output)->toContain($newer);
        } finally {
            $super->exec('DROP FUNCTION pg_catalog.fgdp_minor_builtin()');
        }

        // An older minor than the base is compared with the base: the 16.16 item is extra there.
        [$code, $output] = $check(160014);
        expect($code)->toBe(DatabasePrivilegeCheck::DRIFT, $output)
            ->and(fgdpFailures($output))->toBe(['FAIL  surface: extra '.FGDP_PG1616_ITEM])
            ->and($output)->toContain("NOTE  the server's minor is 16.14, older than the baseline's minor (16.15)");
    } finally {
        if (! $native) {
            $super->exec(FGDP_PG1616_DROP);
        }
    }

    DB::purge('fgdp_runtime');
    expect(fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime'])[0])->toBe(DatabasePrivilegeCheck::MATCH);
})->skip($fgdpSkip, $fgdpSkipReason);

it('finds an unenumerated kind and a missing item with the structural comparison alone, no R6-B3 rule involved (R6-B3c)', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();
    $super = fgdpSuper();
    expect(fgdpSurfaceDifference())->toBe(['extra' => [], 'missing' => []]);

    // A parameter ACL and a type grant: exactly these two items, nothing else.
    $super->exec(fgdpSql("GRANT SET ON PARAMETER log_statement TO PUBLIC; CREATE TYPE fgdp_ext.fgdp_level AS ENUM ('a'); REVOKE USAGE ON TYPE fgdp_ext.fgdp_level FROM PUBLIC; GRANT USAGE ON TYPE fgdp_ext.fgdp_level TO \":runtime\""));
    try {
        expect(fgdpSurfaceDifference())->toBe(['extra' => ['parameter|log_statement|SET|PUBLIC|NO', 'type|fgdp_ext.fgdp_level|USAGE|RUNTIME|NO'], 'missing' => []]);
    } finally {
        $super->exec('REVOKE SET ON PARAMETER log_statement FROM PUBLIC; DROP TYPE fgdp_ext.fgdp_level');
    }

    // A class privilege taken away is a missing item.
    $super->exec(fgdpSql('REVOKE INSERT ON public.users FROM ":runtime"'));
    try {
        expect(fgdpSurfaceDifference())->toBe(['extra' => [], 'missing' => ['table|public.users|INSERT|RUNTIME|NO']]);
    } finally {
        $super->exec(fgdpSql('GRANT INSERT ON public.users TO ":runtime"'));
    }

    // Review round 1, #5f: missing items of other kinds. A monitoring membership dropped (no R6-B3 rule
    // asks for it), and a baseline function revoked from PUBLIC (a hardening the exact set also reports).
    $super->exec(fgdpSql('REVOKE pg_read_all_settings FROM ":runtime"; REVOKE EXECUTE ON FUNCTION pg_catalog.pg_sleep(double precision) FROM PUBLIC'));
    try {
        expect(fgdpSurfaceDifference())->toBe(['extra' => [], 'missing' => [
            'function|pg_catalog.pg_sleep(double precision)|EXECUTE|PUBLIC|NO',
            'membership|pg_read_all_settings|INHERIT|RUNTIME|NO',
            'membership|pg_read_all_settings|MEMBER|RUNTIME|NO',
        ]]);
    } finally {
        $super->exec(fgdpSql('GRANT pg_read_all_settings TO ":runtime"; GRANT EXECUTE ON FUNCTION pg_catalog.pg_sleep(double precision) TO PUBLIC'));
    }
    expect(fgdpSurfaceDifference())->toBe(['extra' => [], 'missing' => []]);
})->skip($fgdpSkip, $fgdpSkipReason);

it('never prints a role name: not in the surface lines, the JSON or the capped text (R6-B3c)', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();
    $super = fgdpSuper();
    // A schema named after the runtime, and the owner role reached: hundreds of extra items. Review round 1,
    // #4: two more roles, one with a non-ASCII byte and one with `|`, each owning a schema the runtime can use,
    // whose names a surface line prints escaped and quoted.
    $unusual = ["fgdp_r\u{F4}le_x", 'fgdp_ops|admin'];
    $super->exec(fgdpSql('CREATE SCHEMA ":runtime_s"; GRANT USAGE ON SCHEMA ":runtime_s" TO ":runtime"; GRANT ":owner" TO ":runtime"'));
    foreach ($unusual as $role) {
        $super->exec(fgdpSql("CREATE ROLE \"{$role}\" NOLOGIN; CREATE SCHEMA AUTHORIZATION \"{$role}\"; GRANT USAGE ON SCHEMA \"{$role}\" TO \":runtime\""));
    }
    try {
        [$code, $json] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime', '--json' => true]);
        [, $text] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime']);
        $report = json_decode($json, true);
        $printed = implode("\n", [$text, ...$report['problems'], ...$report['surface']['extra'], ...$report['surface']['missing']]);
        foreach ($unusual as $role) {
            foreach ([$role, RuntimePrivilegeSurface::escape($role)] as $form) {
                expect(stripos($printed, $form))->toBeFalse("role name printed as {$form}");
            }
        }

        expect($code)->toBe(DatabasePrivilegeCheck::DRIFT)
            ->and($report['surface']['verdict'])->toBe('DRIFT')
            ->and($report['surface']['extra'])->toContain('schema|"<name withheld>"|USAGE|RUNTIME|NO')
            ->and($report['surface']['extra'])->toContain('schema|<name withheld>_s|USAGE|RUNTIME|NO')
            ->and($report['surface']['extra'])->toContain('membership|OWNER|MEMBER|RUNTIME|NO')
            ->and($report['surface']['extra'])->toContain('ownership|table public.users|OWNER|OWNER|NO')
            ->and(count($report['surface']['extra']))->toBeGreaterThan(RuntimePrivilegeSurface::PRINTED_DIFFERENCES)
            ->and(substr_count($text, 'FAIL  surface: extra '))->toBe(RuntimePrivilegeSurface::PRINTED_DIFFERENCES)
            ->and($text)->toContain('more extra item(s) not listed here');
        fgdpNoRoleName($json);
        fgdpNoRoleName($text);
    } finally {
        $super->exec(fgdpSql('REVOKE ":owner" FROM ":runtime"; DROP SCHEMA ":runtime_s"'));
        foreach ($unusual as $role) {
            $super->exec("DROP SCHEMA \"{$role}\"; DROP ROLE \"{$role}\"");
        }
    }
})->skip($fgdpSkip, $fgdpSkipReason);

// ── F-PB8-2 (OD-R6-2 v11 §4.2 item 16; R6-B4 follow-up): the switch file's runtime role must be the
// application's ACTUAL database login acting as itself before any grant ──────────────────────────────

it('prints the session-identity digest of the login acting as itself, a different one under SET ROLE or a role default, and no value (F-PB8-2)', function () {
    fgdpUseCluster();
    $runtime = (string) fgdpEnv('RUNTIME');

    [$codeR, $outR] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime', '--session-identity' => true]);
    expect($codeR)->toBe(0, $outR)
        ->and(trim($outR))->toBe('session_identity='.DatabasePrivilegeCheck::sessionIdentityDigest($runtime, $runtime))
        ->and($outR)->not->toContain($runtime);

    // The migration connection logs in as the migration login and acts as the owner role (SET ROLE at connection start).
    [$codeM, $outM] = fgdpRun('foundation:db-privilege-check', ['--database' => 'pgsql_migrate', '--session-identity' => true]);
    expect($codeM)->toBe(0, $outM)
        ->and(trim($outM))->toBe('session_identity='.DatabasePrivilegeCheck::sessionIdentityDigest((string) fgdpEnv('MIGRATOR'), (string) fgdpEnv('OWNER')))
        ->and(trim($outM))->not->toBe('session_identity='.DatabasePrivilegeCheck::sessionIdentityDigest((string) fgdpEnv('OWNER'), (string) fgdpEnv('OWNER')));

    // A per-role `role` default: the runtime login silently acts as another role.
    $super = fgdpSuper();
    $other = 'fgdp_actas_'.bin2hex(random_bytes(3));
    $super->exec("CREATE ROLE {$other} NOLOGIN");
    try {
        $super->exec(fgdpSql("GRANT {$other} TO \":runtime\" WITH INHERIT FALSE, SET TRUE; ALTER ROLE \":runtime\" SET role = '{$other}'"));
        DB::purge('fgdp_runtime');
        [$codeA, $outA] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_runtime', '--session-identity' => true]);
        expect($codeA)->toBe(0, $outA)
            ->and(trim($outA))->toBe('session_identity='.DatabasePrivilegeCheck::sessionIdentityDigest($runtime, $other))
            ->and(trim($outA))->not->toBe(trim($outR));
    } finally {
        DB::purge('fgdp_runtime');
        $super->exec(fgdpSql("ALTER ROLE \":runtime\" RESET role; REVOKE {$other} FROM \":runtime\"; DROP ROLE {$other}"));
    }
})->skip($fgdpSkip, $fgdpSkipReason);

it('reports only whether the effective configuration gives the database connection a URL, never the value (D-16)', function (?string $connection, ?string $url, string $line, int $exit) {
    // Only URL values change; the default connection stays what the test run uses (SQLite, or PostgreSQL in PB-7).
    config(['database.connections.pgsql.url' => null, 'database.connections.'.config('database.default').'.url' => null]);
    if ($connection !== null) {
        config(['database.connections.'.($connection === 'default' ? config('database.default') : $connection).'.url' => $url]);
    }
    [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--url-state' => true]);

    expect($code)->toBe($exit)->and(trim($output))->toBe($line)
        ->and($output)->not->toContain('fgdp-url-secret');
})->with([
    'no URL (an ordinary release)' => [null, null, 'url_state=empty', DatabasePrivilegeCheck::MATCH],
    'an empty URL' => ['pgsql', '', 'url_state=empty', DatabasePrivilegeCheck::MATCH],
    'a pgsql URL' => ['pgsql', 'pgsql://u:fgdp-url-secret@h/d', 'url_state=set', DatabasePrivilegeCheck::DRIFT],
    'the default connection\'s URL' => ['default', 'pgsql://u:fgdp-url-secret@h/d', 'url_state=set', DatabasePrivilegeCheck::DRIFT],
    'a separate read replica URL is not this connection\'s' => ['pgsql_read', 'pgsql://u:fgdp-url-secret@h/d', 'url_state=empty', DatabasePrivilegeCheck::MATCH],
]);

it('reads DB_URL through a real environment file into --url-state, as the deploy\'s config step resolves it (D-16, review LOW-3)', function (string $line, array $processEnv, string $expected, int $exit) {
    // The real application in a shadow directory; its compiled configuration is redirected (the planted live
    // one throws), so the answer is the uncached resolution: the process environment, then phpdotenv.
    $s1 = fgdpS1App();
    try {
        $env = (string) file_get_contents($s1['app'].'/.env');
        file_put_contents($s1['app'].'/.env', str_starts_with($line, "\xEF\xBB\xBF") ? $line.$env : $env.$line);
        $proc = proc_open(['php', 'artisan', 'foundation:db-privilege-check', '--url-state'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $s1['app'], $processEnv + [
            'PATH' => (string) getenv('PATH'), 'HOME' => '/nonexistent', 'LOG_CHANNEL' => 'stderr',
            'APP_CONFIG_CACHE' => $s1['dir'].'/e2e-config.php', 'APP_SERVICES_CACHE' => $s1['dir'].'/e2e-services.php', 'APP_PACKAGES_CACHE' => $s1['dir'].'/e2e-packages.php',
        ]);
        $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        expect(proc_close($proc))->toBe($exit, $out)->and(trim($out))->toBe($expected)
            ->and($out)->not->toContain('fgdp-url-secret')
            ->and(file_exists($s1['dir'].'/live-cache-loaded'))->toBeFalse();
    } finally {
        (new Filesystem)->deleteDirectory($s1['dir']);
    }
})->with([
    'no DB_URL (an ordinary release)' => ['', [], 'url_state=empty', DatabasePrivilegeCheck::MATCH],
    'a bare empty DB_URL=' => ["DB_URL=\n", [], 'url_state=empty', DatabasePrivilegeCheck::MATCH],
    'a plain DB_URL line' => ["DB_URL=pgsql://u:fgdp-url-secret@h/d\n", [], 'url_state=set', DatabasePrivilegeCheck::DRIFT],
    'spaces around =' => ["DB_URL = pgsql://u:fgdp-url-secret@h/d\n", [], 'url_state=set', DatabasePrivilegeCheck::DRIFT],
    'a double-quoted name' => ["\"DB_URL\"=pgsql://u:fgdp-url-secret@h/d\n", [], 'url_state=set', DatabasePrivilegeCheck::DRIFT],
    'a single-quoted name' => ["'DB_URL'=pgsql://u:fgdp-url-secret@h/d\n", [], 'url_state=set', DatabasePrivilegeCheck::DRIFT],
    'DB_URL in the process environment' => ['', ['DB_URL' => 'pgsql://u:fgdp-url-secret@h/d'], 'url_state=set', DatabasePrivilegeCheck::DRIFT],
    'a byte-order mark before DB_URL on line 1' => ["\xEF\xBB\xBFDB_URL=pgsql://u:fgdp-url-secret@h/d\n", [], 'url_state=set', DatabasePrivilegeCheck::DRIFT],
    'a quote mismatch the shell sources cleanly' => ["APP_NAME=it's\n\"DB_URL\"=pgsql://u:fgdp-url-secret@h/d\nAPP_TAG=v1'\n", [], 'url_state=set', DatabasePrivilegeCheck::DRIFT],
]);

it('answers session_identity=unknown with exit 2 when it cannot tell (F-PB8-2)', function () {
    config(['database.connections.fgdp_nowhere' => ['driver' => 'pgsql', 'host' => '/nonexistent-r6-socket', 'port' => '1', 'database' => 'x', 'username' => 'x', 'password' => '']]);
    [$code, $output] = fgdpRun('foundation:db-privilege-check', ['--database' => 'fgdp_nowhere', '--session-identity' => true]);

    expect($code)->toBe(DatabasePrivilegeCheck::CANNOT_VERIFY)->and(trim($output))->toBe('session_identity=unknown');
});

/**
 * The deploy's real migrate step (scripts/lib/r6-migrate.sh dms_r6_migrate, switch 1) against the role-test
 * cluster: the runtime is this OS user, running the real `php artisan` as the runtime login; the migration
 * account's hop runs the real `php artisan` directly with only its allowlist (peer authentication maps this OS
 * user to the migration login; runuser needs root). Only the OS-account checks are stood in for.
 *
 * @return array{0: int, 1: string}
 */
function fgdpDeployMigrateStep(string $switchRuntimeRole): array
{
    $cache = sys_get_temp_dir().'/fgdp-r6-'.bin2hex(random_bytes(4));
    mkdir($cache, 0700);
    $q = fn (?string $v) => escapeshellarg((string) $v);
    $script = implode("\n", [
        'set -euo pipefail',
        '. '.$q(base_path('scripts/lib/runtime-privsep.sh')),
        '. '.$q(base_path('scripts/lib/r6-migrate.sh')),
        '_dms_r6_cache_root() { printf "%s\n" '.$q($cache).'; }',
        'dms_r6_switch_read() { DMS_R6_MIGRATOR=1; DMS_R6_MIGRATION_OS_USER="$(id -un)"; DMS_MIGRATE_SOCKET_DIR='.$q(fgdpEnv('SOCKET_DIR')).'; DMS_MIGRATE_PORT='.$q(fgdpEnv('PORT')).';',
        '  DMS_MIGRATE_DATABASE='.$q(fgdpEnv('DATABASE')).'; DMS_MIGRATE_USERNAME='.$q(fgdpEnv('MIGRATOR')).'; DMS_MIGRATE_OWNER_ROLE='.$q(fgdpEnv('OWNER')).'; DMS_PRIVILEGE_RUNTIME_ROLE='.$q($switchRuntimeRole).'; }',
        '_dms_r6_socket_check() { return 0; }',
        '_dms_r6_migrator_isolated() { return 0; }',
        '_dms_r6_no_migrator_process() { return 0; }',
        'chown() { :; }',
        '_dms_r6_as_migrator() { shift; ( cd '.$q(base_path()).' && exec env -i "${_DMS_R6_ALLOW[@]}" "$@" ) </dev/null 2>&1 | cat; return "${PIPESTATUS[0]}"; }',
        'rc=0; dms_r6_migrate "$(id -un)" "$(id -gn)" "" "" php artisan migrate --force || rc=$?; echo "EXIT=$rc"',
    ]);
    // The runtime's own environment: its login, through the default connection, uncached.
    $env = [
        'PATH' => (string) getenv('PATH'), 'HOME' => (string) getenv('HOME'), 'APP_ENV' => 'testing', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'LOG_CHANNEL' => 'stderr',
        'DB_CONNECTION' => 'pgsql', 'DB_HOST' => (string) fgdpEnv('SOCKET_DIR'), 'DB_PORT' => (string) fgdpEnv('PORT'), 'DB_DATABASE' => (string) fgdpEnv('DATABASE'),
        'DB_USERNAME' => (string) fgdpEnv('RUNTIME'), 'DB_PASSWORD' => (string) fgdpEnv('RUNTIME_PASSWORD'),
        'APP_CONFIG_CACHE' => $cache.'/rt-config.php', 'APP_SERVICES_CACHE' => $cache.'/rt-services.php', 'APP_PACKAGES_CACHE' => $cache.'/rt-packages.php',
        'APP_ROUTES_CACHE' => $cache.'/rt-routes.php', 'APP_EVENTS_CACHE' => $cache.'/rt-events.php',
    ];
    try {
        $proc = proc_open(['bash', '-c', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
        $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
    } finally {
        (new Filesystem)->deleteDirectory($cache);
    }
    preg_match('/EXIT=(\d+)/', (string) $out, $m);

    return [isset($m[1]) ? (int) $m[1] : -1, (string) $out];
}

it('stops the real switch-1 migrate step before migrating and before any grant when the switch file names a wrong but plain runtime role: zero grants (F-PB8-2)', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpUngranted();
    $super = fgdpSuper();
    // A wrong but plain, existing, login-capable role that is not a superuser and cannot reach the owner:
    // exactly what foundation:db-privilege-apply's own guard would accept as a grantee.
    $wrong = 'fgdp_wrong_'.bin2hex(random_bytes(3));
    $super->exec("CREATE ROLE {$wrong} LOGIN");
    try {
        $before = fgdpDigest();
        [$code, $out] = fgdpDeployMigrateStep($wrong);

        expect($code)->toBe(1, $out)
            ->and($out)->toContain('the switch file\'s runtime role (DMS_PRIVILEGE_RUNTIME_ROLE) is not the application\'s actual database login acting as itself')
            ->and($out)->toContain('refused before migrating and before any grant')
            ->and($out)->not->toContain('== R6-B4 migrate')->and($out)->not->toContain('== R6-B4 runtime grants')
            ->and($out)->not->toContain($wrong)->and($out)->not->toContain((string) fgdpEnv('RUNTIME_PASSWORD'))
            // Zero grants and zero migrations: the catalog digest (ownership, every ACL, memberships) is unchanged,
            // and the wrong role holds nothing on any public table.
            ->and(fgdpDigest())->toBe($before)
            ->and((int) $super->query("select count(*) from pg_class c join pg_namespace n on n.oid = c.relnamespace, aclexplode(c.relacl) a where n.nspname = 'public' and a.grantee = '{$wrong}'::regrole")->fetchColumn())->toBe(0);

        // Control: with the switch file naming the actual login, the same step passes the identity gate and grants.
        [$code, $out] = fgdpDeployMigrateStep((string) fgdpEnv('RUNTIME'));
        expect($out)->toContain('== R6-B4 migrate')->and($out)->toContain('== R6-B4 runtime grants')
            ->and($out)->not->toContain('is not the application\'s actual database login')
            ->and(fgdpDigest())->not->toBe($before);
    } finally {
        $super->exec("DROP ROLE IF EXISTS {$wrong}");
        fgdpUngranted();
    }
})->skip($fgdpSkip, $fgdpSkipReason);

// ── F-PB8-1 design S1 §4 (review M-1): the standalone verification, end to end, on the role-test cluster ──

/**
 * A shadow application directory for scripts/r6-privilege-verify.sh's library function: real copies of
 * artisan and bootstrap/*.php (so Laravel's base path is the shadow), the code symlinked, its own storage, a
 * temporary environment file the runtime reads itself (the runtime login of the cluster), and a planted LIVE
 * bootstrap/cache/config.php that throws if it is ever loaded.
 *
 * @return array{dir: string, app: string, live: string, cacheRoot: string, switch: string}
 */
function fgdpS1App(): array
{
    $dir = sys_get_temp_dir().'/fgdp-s1-'.bin2hex(random_bytes(4));
    $app = $dir.'/app';
    mkdir($app.'/bootstrap/cache', 0755, true);
    chmod($dir, 0700);
    chmod($app, 0755);
    copy(base_path('artisan'), $app.'/artisan');
    copy(base_path('bootstrap/app.php'), $app.'/bootstrap/app.php');
    copy(base_path('bootstrap/providers.php'), $app.'/bootstrap/providers.php');
    // The deployed tree is a full checkout: with R6-B3c the check also reads its PostgreSQL 16 baseline
    // fixtures from tests/Fixtures/r6 through the base path, so the shadow carries tests/ too.
    foreach (['app', 'config', 'database', 'lang', 'public', 'resources', 'routes', 'tests', 'vendor', 'composer.json', 'composer.lock', 'package.json'] as $entry) {
        if (file_exists(base_path($entry))) {
            symlink(base_path($entry), $app.'/'.$entry);
        }
    }
    foreach (['app', 'framework/cache/data', 'framework/sessions', 'framework/views', 'framework/testing', 'logs'] as $sub) {
        mkdir($app.'/storage/'.$sub, 0700, true);
    }
    file_put_contents($app.'/.env', implode("\n", [
        'APP_NAME=fgdp-s1', 'APP_ENV=production', 'APP_DEBUG=false', 'APP_KEY=base64:'.base64_encode(random_bytes(32)),
        'LOG_CHANNEL=single', 'CACHE_STORE=array', 'SESSION_DRIVER=array', 'QUEUE_CONNECTION=sync',
        'DB_CONNECTION=pgsql', 'DB_HOST='.fgdpEnv('SOCKET_DIR'), 'DB_PORT='.fgdpEnv('PORT'), 'DB_DATABASE='.fgdpEnv('DATABASE'),
        'DB_USERNAME='.fgdpEnv('RUNTIME'), 'DB_PASSWORD='.fgdpEnv('RUNTIME_PASSWORD'),
    ])."\n");
    chmod($app.'/.env', 0640);
    $live = $app.'/bootstrap/cache/config.php';
    // Loading it leaves a marker outside the cache, then fails: the marker is the proof either way.
    // Loaded by the APPLICATION (artisan defines LARAVEL_START) it leaves a marker and fails. Read by the
    // D-16 guard's inline reader (no LARAVEL_START) it is a configuration without a database URL.
    file_put_contents($live, "<?php\nif (defined('LARAVEL_START') || class_exists('Illuminate\\Foundation\\Application', false)) {\n    file_put_contents(".var_export($dir.'/live-cache-loaded', true).", '1');\n    throw new RuntimeException('fgdp-s1: the live configuration cache was loaded');\n}\nreturn ['database' => ['default' => 'pgsql', 'connections' => ['pgsql' => ['url' => null]]]];\n");
    touch($live, 1700000000);
    mkdir($dir.'/cacheroot', 0700);

    return ['dir' => $dir, 'app' => $app, 'live' => $live, 'cacheRoot' => $dir.'/cacheroot', 'switch' => $dir.'/migrator.conf'];
}

/** The switch file as R6-D's provisioning writes it (root's in production; the test user's here). */
function fgdpS1Switch(array $s1, ?string $runtimeRole, ?string $ownerRole = null): void
{
    if ($runtimeRole === null) {
        @unlink($s1['switch']);

        return;
    }
    file_put_contents($s1['switch'], implode("\n", [
        'DMS_R6_MIGRATOR=1', 'DMS_R6_MIGRATION_OS_USER=fgdp-mig', 'DMS_MIGRATE_SOCKET_DIR=/run/fgdp-socket', 'DMS_MIGRATE_PORT=5432',
        'DMS_MIGRATE_DATABASE='.(fgdpEnv('DATABASE') ?? 'fgdp_s1_db'), 'DMS_MIGRATE_USERNAME='.(fgdpEnv('MIGRATOR') ?? 'fgdp_s1_migrator'), 'DMS_MIGRATE_OWNER_ROLE='.($ownerRole ?? fgdpEnv('OWNER')),
        'DMS_PRIVILEGE_RUNTIME_ROLE='.$runtimeRole,
    ])."\n");
    chmod($s1['switch'], 0600);
}

/**
 * The REAL dms_r6_privilege_verify (scripts/lib/r6-migrate.sh) with the real Laravel application as the
 * runtime. Root's uid switch needs root, so the runtime hop is an `env -i` stand-in that passes exactly the
 * function's allowlist (PATH, HOME, the five cache paths, the two role names) to this OS user; the application
 * reads the shadow's environment file itself. The fixed values point at the shadow, the switch file and the
 * cache root.
 *
 * @return array{0: int, 1: string}
 */
function fgdpS1Verify(array $s1): array
{
    $q = fn (string $v) => escapeshellarg($v);
    $script = implode("\n", [
        'set -euo pipefail',
        '. '.$q(base_path('scripts/lib/runtime-privsep.sh')),
        '. '.$q(base_path('scripts/lib/r6-migrate.sh')),
        '_dms_r6_trusted_uid() { id -u; }',
        '_dms_r6_switch_file() { printf "%s\n" '.$q($s1['switch']).'; }',
        '_dms_r6_cache_root() { printf "%s\n" '.$q($s1['cacheRoot']).'; }',
        '_dms_r6_as_migrator() { shift; ( exec env -i "${_DMS_R6_ALLOW[@]}" "$@" ) </dev/null 2>&1 | cat; return "${PIPESTATUS[0]}"; }',
        'dms_r6_lock_constants',
        'rc=0; dms_r6_privilege_verify "$(id -un)" || rc=$?; echo "EXIT=$rc"',
    ]);
    $proc = proc_open(['bash', '-c', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $s1['app'], ['PATH' => (string) getenv('PATH')]);
    $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    preg_match('/EXIT=(\d+)/', (string) $out, $m);

    return [isset($m[1]) ? (int) $m[1] : -1, (string) $out];
}

it('verifies with the real application outside a deploy: MATCH, DRIFT, CANNOT VERIFY, a wrong role and a role default, never loading or touching the live cache (F-PB8-1 S1 §4; review M-1)', function () {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();
    $super = fgdpSuper();
    $s1 = fgdpS1App();
    $runtime = (string) fgdpEnv('RUNTIME');
    $liveBefore = [hash_file('sha256', $s1['live']), filemtime($s1['live'])];
    $other = 'fgdp_s1_'.bin2hex(random_bytes(3));
    $super->exec("CREATE ROLE {$other} NOLOGIN");
    $after = function (string $out) use ($s1, &$liveBefore, $runtime) {
        // The live compiled configuration is neither loaded (it throws) nor modified; nothing else lands
        // in the live cache; the private directory is gone; no role name or credential is printed.
        expect([hash_file('sha256', $s1['live']), filemtime($s1['live'])])->toBe($liveBefore)
            ->and(glob($s1['app'].'/bootstrap/cache/*'))->toBe([$s1['live']])
            ->and(glob($s1['cacheRoot'].'/*'))->toBe([])
            ->and(file_exists($s1['dir'].'/live-cache-loaded'))->toBeFalse()
            ->and($out)->not->toContain('the live configuration cache was loaded')
            ->and($out)->not->toContain($runtime)->and($out)->not->toContain((string) fgdpEnv('OWNER'))
            ->and($out)->not->toContain((string) fgdpEnv('RUNTIME_PASSWORD'));
    };

    try {
        // Control: the planted file IS the shadow's live cache — without the private path it would be loaded.
        $proc = proc_open(['php', 'artisan', 'foundation:db-privilege-check', '--session-identity'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $s1['app'], ['PATH' => (string) getenv('PATH'), 'HOME' => '/nonexistent']);
        $control = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($proc))->not->toBe(0, $control)->and(file_exists($s1['dir'].'/live-cache-loaded'))->toBeTrue();
        unlink($s1['dir'].'/live-cache-loaded');
        touch($s1['live'], 1700000000);
        $liveBefore = [hash_file('sha256', $s1['live']), filemtime($s1['live'])];

        // MATCH on the split, provisioned and granted database: exit 0.
        fgdpS1Switch($s1, $runtime);
        [$code, $out] = fgdpS1Verify($s1);
        expect($code)->toBe(0, $out)->and($out)->toContain('RUNTIME IDENTITY: MATCH')
            ->and($out)->toContain('DB PRIVILEGE CHECK: MATCH')->and($out)->toContain('R6 PRIVILEGE VERIFY: MATCH');
        $after($out);

        // DRIFT after an injected grant: exit 1.
        $super->exec(fgdpSql('GRANT TRUNCATE ON public.users TO ":runtime"'));
        try {
            [$code, $out] = fgdpS1Verify($s1);
            expect($code)->toBe(1, $out)->and($out)->toContain('FAIL  table users (FULL_DML): the runtime holds TRUNCATE')
                ->and($out)->toContain('R6 PRIVILEGE VERIFY: DRIFT');
            $after($out);
        } finally {
            $super->exec(fgdpSql('REVOKE TRUNCATE ON public.users FROM ":runtime"'));
        }

        // CANNOT VERIFY with the switch file absent: exit 2, no hop.
        fgdpS1Switch($s1, null);
        [$code, $out] = fgdpS1Verify($s1);
        expect($code)->toBe(2, $out)->and($out)->toContain('CANNOT VERIFY: the migrator switch file is absent')
            ->and($out)->not->toContain('RUNTIME IDENTITY')->and($out)->toContain('R6 PRIVILEGE VERIFY: CANNOT VERIFY');
        $after($out);

        // A wrong but plain role in the switch file: exit 2, the check is not run.
        fgdpS1Switch($s1, $other);
        [$code, $out] = fgdpS1Verify($s1);
        expect($code)->toBe(2, $out)->and($out)->toContain('RUNTIME IDENTITY: MISMATCH')
            ->and($out)->not->toContain('DB PRIVILEGE CHECK')->and($out)->toContain('R6 PRIVILEGE VERIFY: CANNOT VERIFY')
            ->and($out)->not->toContain($other);
        $after($out);

        // The right name, but the login acts as another role through a role default: exit 2.
        fgdpS1Switch($s1, $runtime);
        $super->exec(fgdpSql("GRANT {$other} TO \":runtime\" WITH INHERIT FALSE, SET TRUE; ALTER ROLE \":runtime\" SET role = '{$other}'"));
        try {
            [$code, $out] = fgdpS1Verify($s1);
            expect($code)->toBe(2, $out)->and($out)->toContain('RUNTIME IDENTITY: MISMATCH')
                ->and($out)->not->toContain('DB PRIVILEGE CHECK')->and($out)->toContain('R6 PRIVILEGE VERIFY: CANNOT VERIFY');
            $after($out);
        } finally {
            $super->exec(fgdpSql("ALTER ROLE \":runtime\" RESET role; REVOKE {$other} FROM \":runtime\""));
        }
    } finally {
        $super->exec("DROP ROLE IF EXISTS {$other}");
        (new Filesystem)->deleteDirectory($s1['dir']);
    }
})->skip($fgdpSkip, $fgdpSkipReason);

it('writes nothing to the live storage/logs when an exception reaches Laravel\'s handler during the verification, and answers CANNOT VERIFY (owner decision D-15)', function () {
    // No database is needed: the shadow application fails while booting, before any connection.
    $s1 = fgdpS1App();
    $bootstrap = $s1['app'].'/bootstrap/app.php';
    $src = (string) file_get_contents($bootstrap);
    $src = str_replace('return Application::configure(', '$fgdpS1App = Application::configure(', $src);
    $src = (string) preg_replace('/\)->create\(\);\s*\z/', ")->create();\n\$fgdpS1App->booted(function () {\n    throw new RuntimeException('fgdp-s1 boot failure (D-15 test)');\n});\n\nreturn \$fgdpS1App;\n", $src);
    file_put_contents($bootstrap, $src);
    $logs = $s1['app'].'/storage/logs';
    fgdpS1Switch($s1, 'fgdp_d15_runtime', 'fgdp_d15_owner');

    try {
        // Control: without the pin, the shadow's own channel (single) writes the report to storage/logs.
        $proc = proc_open(['php', 'artisan', 'foundation:db-privilege-check', '--session-identity'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $s1['app'],
            ['PATH' => (string) getenv('PATH'), 'HOME' => '/nonexistent', 'APP_CONFIG_CACHE' => $s1['dir'].'/ctl-config.php', 'APP_SERVICES_CACHE' => $s1['dir'].'/ctl-services.php', 'APP_PACKAGES_CACHE' => $s1['dir'].'/ctl-packages.php']);
        $control = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($proc))->not->toBe(0, $control)
            ->and(glob($logs.'/*'))->not->toBe([])
            ->and((string) file_get_contents($logs.'/laravel.log'))->toContain('fgdp-s1 boot failure');
        (new Filesystem)->cleanDirectory($logs);

        // The verification: the same exception reaches the handler in its hop; nothing lands in storage/logs.
        [$code, $out] = fgdpS1Verify($s1);
        // The first hop (D-16's --url-state) already fails while booting: CANNOT VERIFY, no check — and the
        // live compiled configuration was never loaded by it (a second M-1 detector; verify review, INFO 3).
        expect($code)->toBe(2, $out)->and($out)->toContain('cannot be determined (D-16); the check is not run')
            ->and(file_exists($s1['dir'].'/live-cache-loaded'))->toBeFalse()
            ->and($out)->toContain('R6 PRIVILEGE VERIFY: CANNOT VERIFY')
            ->and(glob($logs.'/*'))->toBe([])
            // The report went to the hop's stderr, which the verification withholds.
            ->and($out)->not->toContain('fgdp-s1 boot failure')
            ->and(glob($s1['cacheRoot'].'/*'))->toBe([]);
    } finally {
        (new Filesystem)->deleteDirectory($s1['dir']);
    }
});

it('compares the runtime role in SQL on the real preflight probe: only the runtime login acting as itself passes, a newline login is refused (review L-1)', function (string $case, bool $passes) {
    fgdpUseCluster();
    $dir = sys_get_temp_dir().'/fgdp-nl-'.bin2hex(random_bytes(4));
    mkdir($dir.'/bin', 0700, true);
    $runtime = (string) fgdpEnv('RUNTIME');
    $quote = fn (string $role) => '"'.str_replace('"', '""', $role).'"';
    $login = "{$runtime}\nX";
    $other = 'fgdp_l1_'.bin2hex(random_bytes(3));
    $super = fgdpSuper();
    $super->exec('CREATE ROLE '.$quote($login).' LOGIN');
    $super->exec("CREATE ROLE {$other} NOLOGIN");
    try {
        $super->exec(fgdpSql('GRANT ":runtime" TO '.$quote($login)."; GRANT {$other} TO \":runtime\""));
        // The root-run probe connects as the cluster's superuser (peer) with the environment file's values; the
        // pinned-client stand-in first becomes the session the case describes (what a login, a role default or
        // SET ROLE would give), then runs the probe's own script unchanged.
        $prelude = match ($case) {
            'a login whose name holds a newline, acting as the runtime role' => 'SET SESSION AUTHORIZATION '.$quote($login).'; SET ROLE '.$quote($runtime).';',
            'another plain login, acting as itself' => 'SET SESSION AUTHORIZATION '.$quote((string) fgdpEnv('MIGRATOR')).';',
            'the runtime login, acting as another role' => 'SET SESSION AUTHORIZATION '.$quote($runtime)."; SET ROLE {$other};",
            'the runtime login, acting as itself' => 'SET SESSION AUTHORIZATION '.$quote($runtime).';',
        };
        file_put_contents($dir.'/bin/psql', "#!/bin/bash\nif [ \"\$1\" = --version ]; then exec /usr/lib/postgresql/16/bin/psql --version; fi\n{ printf '%s\\n' ".escapeshellarg($prelude)."; cat; } | /usr/lib/postgresql/16/bin/psql \"\$@\"\n");
        chmod($dir.'/bin/psql', 0755);
        file_put_contents($dir.'/.env', 'DB_HOST='.fgdpEnv('SOCKET_DIR')."\nDB_PORT=".fgdpEnv('PORT')."\nDB_DATABASE=".fgdpEnv('DATABASE')."\nDB_USERNAME=".fgdpEnv('SUPERUSER')."\nDB_PASSWORD=\n");
        chmod($dir.'/.env', 0640);
        $q = fn (string $v) => escapeshellarg($v);
        $script = implode("\n", [
            'set -uo pipefail',
            '. '.$q(base_path('scripts/lib/runtime-privsep.sh')),
            '. '.$q(base_path('scripts/lib/r6-migrate.sh')),
            '_dms_r6_trusted_uid() { id -u; }',
            '_dms_r6_pg_bindir() { printf "%s\n" '.$q($dir.'/bin').'; }',
            'DMS_PRIVILEGE_RUNTIME_ROLE='.$q($runtime),
            // What the earlier shell-side parse saw: the first line of the identity row.
            'IFS="|" read -r _ _ _ c s <<<"$(_dms_r6_root_psql "$(_dms_r6_identity_sql)")"; echo "OLD_PARSE=$([ "$s" = "$DMS_PRIVILEGE_RUNTIME_ROLE" ] && [ "$c" = "$s" ] && echo pass || echo refuse)"',
            'rc=0; _dms_r6_runtime_role_check || rc=$?; echo "EXIT=$rc"',
        ]);
        $proc = proc_open(['bash', '-c', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir, ['PATH' => (string) getenv('PATH')]);
        $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);

        if ($passes) {
            expect($out)->toContain('EXIT=0');
        } else {
            expect($out)->toContain('EXIT=1')->and($out)->toContain('is not the runtime\'s actual database login acting as itself')
                ->and($out)->not->toContain($runtime);
        }
        if ($case === 'a login whose name holds a newline, acting as the runtime role') {
            // The attack is real: the earlier shell-side parse would have passed it.
            expect($out)->toContain('OLD_PARSE=pass');
        }
    } finally {
        $super->exec(fgdpSql("REVOKE {$other} FROM \":runtime\""));
        $super->exec('DROP ROLE IF EXISTS '.$quote($login));
        $super->exec("DROP ROLE IF EXISTS {$other}");
        (new Filesystem)->deleteDirectory($dir);
    }
})->with([
    'a login whose name holds a newline, acting as the runtime role' => ['a login whose name holds a newline, acting as the runtime role', false],
    'another plain login, acting as itself' => ['another plain login, acting as itself', false],
    'the runtime login, acting as another role' => ['the runtime login, acting as another role', false],
    'the runtime login, acting as itself' => ['the runtime login, acting as itself', true],
])->skip($fgdpSkip, $fgdpSkipReason);

it('refuses, before any check runs, a DB_URL in the environment file that points the application at another database (D-16, verify path)', function (string $line) {
    fgdpUseCluster();
    fgdpMigrated();
    fgdpProvisionedAndGranted();
    $s1 = fgdpS1App();
    try {
        fgdpS1Switch($s1, (string) fgdpEnv('RUNTIME'));
        // The same login, but another database of the cluster: F-PB8-2 alone would pass the login.
        $url = 'pgsql://'.fgdpEnv('RUNTIME').':'.fgdpEnv('RUNTIME_PASSWORD').'@localhost/postgres?host='.fgdpEnv('SOCKET_DIR').'&port='.fgdpEnv('PORT');
        file_put_contents($s1['app'].'/.env', (string) file_get_contents($s1['app'].'/.env').sprintf($line, $url)."\n");
        [$code, $out] = fgdpS1Verify($s1);

        expect($code)->toBe(2, $out)->and($out)->toContain('CANNOT VERIFY: a database URL is set (D-16); the check is not run')
            ->and($out)->not->toContain('DB PRIVILEGE CHECK')->and($out)->not->toContain('RUNTIME IDENTITY')
            ->and($out)->not->toContain((string) fgdpEnv('RUNTIME_PASSWORD'))->and($out)->not->toContain('postgres?host')
            ->and(glob($s1['cacheRoot'].'/*'))->toBe([])
            ->and(file_exists($s1['dir'].'/live-cache-loaded'))->toBeFalse();

        // Control: the same shadow without the line verifies MATCH.
        file_put_contents($s1['app'].'/.env', str_replace(sprintf($line, $url)."\n", '', (string) file_get_contents($s1['app'].'/.env')));
        [$code, $out] = fgdpS1Verify($s1);
        expect($code)->toBe(0, $out)->and($out)->toContain('R6 PRIVILEGE VERIFY: MATCH');
    } finally {
        (new Filesystem)->deleteDirectory($s1['dir']);
    }
})->with(['a plain line' => ['DB_URL=%s'], 'a quoted name with spaces' => ['"DB_URL" = %s']])->skip($fgdpSkip, $fgdpSkipReason);
