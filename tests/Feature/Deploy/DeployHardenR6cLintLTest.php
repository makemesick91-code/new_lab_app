<?php

/*
| DMS-SPN4-READY-PILOT-1 R6-C (G6-R6C) — lint L, OD-R6-2 v19 §6.5 (row A3 item 1).
|
| The lint is an allowlist: every negative test of §6.5 must FAIL, and the
| positive tests (F, T, F-held, T-held built from a synthetic IAR-0, the
| extracted R6-B3 lines with the column-list form, a synthetic narrowing
| default-privilege row) must PASS. Synthetic role and database names only; no
| production identifier (the repository is public).
|
| Named DeployHarden… so the `DeployHarden` token selects it in BOTH critical
| variants; declared in config/ci_runner.php critical_gate_mandatory_suites.
*/

use App\Support\Database\RuntimeGrantPlan;
use App\Support\Database\RuntimePrivilegeClass;

require_once __DIR__.'/../../../scripts/r6c/lib/R6cLintL.php';

const R6CL_PRE = "\nBEGIN\n  IF pg_catalog.current_setting('transaction_read_only') <> 'on' THEN RAISE EXCEPTION 'precondition'; END IF;\nEND\n";
const R6CL_POST = "\nBEGIN\n  IF pg_catalog.current_setting('transaction_read_only') <> 'on' THEN RAISE EXCEPTION 'postcondition'; END IF;\nEND\n";
const R6CL_GUARD = "\nBEGIN\n  IF EXISTS (SELECT 1 FROM pg_catalog.pg_shdepend d WHERE d.refobjid = 0) THEN RAISE EXCEPTION 'guard'; END IF;\nEND\n";

/** A synthetic IAR-0 / change-set context. */
function r6clContext(array $override = []): array
{
    $context = [
        'schema' => R6cLintL::CONTEXT_SCHEMA,
        'roles' => ['owner' => 'syn_owner', 'runtime' => 'syn_runtime', 'bootstrap_superuser' => 'syn_super', 'migration_login' => 'syn_migrator'],
        'application_database' => 'syn_app',
        'assertion_bodies' => [
            'precondition' => [hash('sha256', R6CL_PRE)],
            'postcondition' => [hash('sha256', R6CL_POST)],
            't2_guard' => [hash('sha256', R6CL_GUARD)],
        ],
        'iar0' => [
            'objects' => [
                'TABLE' => ['public.patients', 'public.audit_events'],
                'VIEW' => ['public.patient_view'],
                'SEQUENCE' => ['public.patients_id_seq'],
                'FUNCTION' => ['public.audit_guard()', 'public.calc(integer, text)'],
                'SCHEMA' => ['public'],
            ],
            'columns' => ['public.patients' => ['id', 'name', 'status'], 'public.audit_events' => ['id', 'note']],
            'owners' => ['syn_runtime', 'syn_super'],
            'grantees' => ['syn_runtime', 'syn_reader'],
            'grant_option_entries' => ['TABLE public.patients SELECT syn_reader'],
            'databases' => ['syn_app', 'syn_other'],
            'database_owner' => 'syn_runtime',
            'roles' => [
                'syn_runtime' => ['LOGIN' => true, 'INHERIT' => true, 'CREATEDB' => false, 'CREATEROLE' => false, 'SUPERUSER' => false, 'REPLICATION' => false, 'BYPASSRLS' => false, 'CONNECTION_LIMIT' => -1],
                'syn_super' => ['LOGIN' => true, 'INHERIT' => true, 'CREATEDB' => true, 'CREATEROLE' => true, 'SUPERUSER' => true, 'REPLICATION' => true, 'BYPASSRLS' => true, 'CONNECTION_LIMIT' => -1],
            ],
            'memberships' => [['role' => 'syn_reader', 'member' => 'syn_runtime', 'inherit' => true, 'set' => true]],
            'default_acl' => [
                // adds SELECT, INSERT on tables to the runtime (the superuser's DML defaults, Design Lock §12.3)
                ['role' => 'syn_super', 'schema' => 'public', 'objtype' => 'TABLES', 'entries' => [
                    ['grantee' => 'syn_runtime', 'privilege' => 'SELECT', 'grantable' => false],
                    ['grantee' => 'syn_runtime', 'privilege' => 'INSERT', 'grantable' => false],
                ]],
                // a schema-less row that NARROWS the built-in default (EXECUTE revoked from PUBLIC)
                ['role' => 'syn_super', 'schema' => null, 'objtype' => 'FUNCTIONS', 'entries' => [
                    ['grantee' => 'syn_super', 'privilege' => 'EXECUTE', 'grantable' => false],
                ]],
            ],
            'function_settings' => ['public.calc(integer, text)' => ['work_mem' => "'4MB'"]],
            'triggers_enabled_origin' => ['public.audit_events audit_events_guard'],
            'role_settings' => [['role' => 'syn_runtime', 'database' => null, 'param' => 'statement_timeout', 'value' => "'30s'"]],
        ],
        'change_set' => [
            'created_roles' => ['syn_owner', 'syn_migrator'],
            'grantees' => ['syn_owner', 'syn_runtime', 'syn_migrator'],
            'memberships' => [
                ['role' => 'syn_owner', 'member' => 'syn_migrator', 'inherit' => false, 'set' => true],
                ['role' => 'pg_read_all_stats', 'member' => 'syn_runtime', 'inherit' => true, 'set' => null],
                ['role' => 'pg_read_all_settings', 'member' => 'syn_runtime', 'inherit' => true, 'set' => false],
            ],
            'role_settings' => [],
            'guard_functions' => ['public.audit_guard()'],
        ],
    ];

    return array_replace_recursive($context, $override);
}

function r6clDo(string $body, string $tag = 'r6c'): string
{
    return 'DO $'.$tag.'$'.$body.'$'.$tag.'$;';
}

/** A file in the requested variant around the given body statements. */
function r6clFile(array $body, string $variant = 'F'): string
{
    $held = str_ends_with($variant, '-held');
    $lines = $held ? ['BEGIN;'] : ['\\restrict Abc123Key'];
    $lines[] = "SET LOCAL lock_timeout = '5s';";
    $lines[] = "SET LOCAL statement_timeout = '120s';";
    $lines[] = 'SET LOCAL search_path = pg_catalog, pg_temp;';
    $lines[] = r6clDo(R6CL_PRE);
    foreach ($body as $statement) {
        $lines[] = str_ends_with($statement, ';') ? $statement : $statement.';';
    }
    $lines[] = r6clDo(R6CL_POST);
    if ($held) {
        $lines[] = 'COMMIT;';
    }

    return implode("\n", $lines)."\n";
}

/** The canonical forward body. */
function r6clForwardBody(): array
{
    return [
        'CREATE ROLE "syn_owner" NOLOGIN NOINHERIT NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS',
        'CREATE ROLE "syn_migrator" LOGIN NOINHERIT NOSUPERUSER CONNECTION LIMIT 2',
        'GRANT "syn_owner" TO "syn_migrator" WITH INHERIT FALSE, SET TRUE, ADMIN FALSE',
        'GRANT "pg_read_all_stats" TO "syn_runtime" WITH INHERIT TRUE, SET FALSE, ADMIN FALSE',
        'ALTER TABLE public."patients" OWNER TO "syn_owner"',
        'ALTER SEQUENCE public."patients_id_seq" OWNER TO "syn_owner"',
        'ALTER VIEW public."patient_view" OWNER TO "syn_owner"',
        'ALTER FUNCTION public.calc(integer, text) OWNER TO "syn_owner"',
        'ALTER FUNCTION public.audit_guard() SET search_path = pg_catalog, pg_temp',
        'ALTER TABLE public."audit_events" ENABLE TRIGGER "audit_events_guard"',
        'REVOKE ALL ON TABLE public."patients" FROM "syn_runtime"',
        'GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public."patients" TO "syn_runtime"',
        'GRANT UPDATE ("status") ON TABLE public."patients" TO "syn_runtime"',
        'GRANT USAGE ON SCHEMA public TO "syn_runtime"',
        'GRANT EXECUTE ON FUNCTION public.calc(integer, text) TO "syn_runtime"',
        'ALTER DEFAULT PRIVILEGES FOR ROLE "syn_super" IN SCHEMA public REVOKE SELECT, INSERT ON TABLES FROM "syn_runtime"',
        'ALTER DEFAULT PRIVILEGES FOR ROLE "syn_super" GRANT EXECUTE ON FUNCTIONS TO PUBLIC',
        'ALTER DATABASE "syn_app" OWNER TO "syn_super"',
        'REVOKE CONNECT, TEMPORARY ON DATABASE "syn_app" FROM PUBLIC',
        'ALTER ROLE "syn_runtime" NOSUPERUSER NOCREATEDB',
        'ALTER ROLE "syn_runtime" SET statement_timeout = \'30s\'',
    ];
}

/** The canonical inverse body. */
function r6clInverseBody(): array
{
    return [
        'ALTER TABLE public."patients" OWNER TO "syn_runtime"',
        'ALTER DATABASE "syn_app" OWNER TO "syn_runtime"',
        'GRANT CONNECT, TEMPORARY ON DATABASE "syn_app" TO PUBLIC',
        'ALTER DEFAULT PRIVILEGES FOR ROLE "syn_super" IN SCHEMA public GRANT SELECT, INSERT ON TABLES TO "syn_runtime"',
        'ALTER DEFAULT PRIVILEGES FOR ROLE "syn_super" REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC',
        'ALTER FUNCTION public.audit_guard() RESET search_path',
        'REVOKE "syn_owner" FROM "syn_migrator"',
        'GRANT "syn_reader" TO "syn_runtime" WITH INHERIT TRUE, SET TRUE, ADMIN FALSE',
        r6clDo(R6CL_GUARD, 'guard_role'),
        'DROP ROLE "syn_migrator"',
        r6clDo(R6CL_GUARD, 'guard_role'),
        'DROP ROLE "syn_owner"',
    ];
}

function r6clLint(string $sql, string $variant = 'F', array $override = []): array
{
    return (new R6cLintL(r6clContext($override)))->lint($sql, $variant);
}

it('accepts F, T, F-held and T-held built from the synthetic IAR-0 (A3 item 1 positive)', function () {
    expect(r6clLint(r6clFile(r6clForwardBody(), 'F'), 'F'))->toBe([])
        ->and(r6clLint(r6clFile(r6clForwardBody(), 'F-held'), 'F-held'))->toBe([])
        ->and(r6clLint(r6clFile(r6clInverseBody(), 'T'), 'T'))->toBe([])
        ->and(r6clLint(r6clFile(r6clInverseBody(), 'T-held'), 'T-held'))->toBe([]);
});

it('accepts the extracted R6-B3 lines, column-list form included, and rejects the full --print-sql output (§6.1, M-8)', function () {
    $statements = RuntimeGrantPlan::forwardStatements([
        'patients' => ['class' => RuntimePrivilegeClass::FULL_DML, 'columns' => []],
        'audit_events' => ['class' => RuntimePrivilegeClass::APPEND_ONLY_WITH_COLUMNS, 'columns' => ['note']],
    ], ['patients_id_seq'], 'syn_runtime');
    $full = RuntimeGrantPlan::script($statements, 'syn_owner', 'forward');

    // The six line kinds that are never embedded.
    $extracted = array_values(array_filter(explode("\n", trim($full)), fn (string $line): bool => ! str_starts_with($line, '-- ')
        && $line !== 'BEGIN;' && $line !== 'COMMIT;' && ! str_starts_with($line, 'SET LOCAL ') && ! str_starts_with($line, 'DO $guard$')));
    expect($extracted)->toHaveCount(count($statements))
        ->and(implode('', $extracted))->toContain('GRANT UPDATE ("note") ON TABLE public."audit_events"');

    expect(r6clLint(r6clFile($extracted), 'F'))->toBe([]);

    // Verbatim embedding is refused: the comment, BEGIN/COMMIT, the two SET LOCAL lines and the guard.
    $verbatim = implode("\n", array_merge(['\\restrict Abc123Key', "SET LOCAL lock_timeout = '5s';", "SET LOCAL statement_timeout = '120s';", 'SET LOCAL search_path = pg_catalog, pg_temp;', r6clDo(R6CL_PRE)], explode("\n", trim($full)), [r6clDo(R6CL_POST)]))."\n";
    expect(r6clLint($verbatim, 'F'))->not->toBe([]);
});

it('accepts the restoring grant in F and the re-creating revoke in T for a synthetic narrowing row', function () {
    $restore = 'ALTER DEFAULT PRIVILEGES FOR ROLE "syn_super" GRANT EXECUTE ON FUNCTIONS TO PUBLIC';
    $recreate = 'ALTER DEFAULT PRIVILEGES FOR ROLE "syn_super" REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC';
    expect(r6clLint(r6clFile([$restore]), 'F'))->toBe([])
        ->and(r6clLint(r6clFile([$recreate]), 'T'))->toBe([])
        // the same statements in the opposite artefact are not allowed
        ->and(r6clLint(r6clFile([$recreate]), 'F'))->not->toBe([])
        ->and(r6clLint(r6clFile([$restore]), 'T'))->not->toBe([]);
});

dataset('rejected body statements', [
    'DELETE' => ['DELETE FROM public."patients"'],
    'INSERT' => ['INSERT INTO public."patients" VALUES (1)'],
    'UPDATE' => ['UPDATE public."patients" SET name = 1'],
    'TRUNCATE' => ['TRUNCATE public."patients"'],
    'COPY TO PROGRAM' => ["COPY public.\"patients\" TO PROGRAM 'id'"],
    'ALTER ROLE SUPERUSER' => ['ALTER ROLE "syn_runtime" SUPERUSER'],
    'ALTER ROLE PASSWORD' => ["ALTER ROLE \"syn_runtime\" PASSWORD 'x'"],
    'ALTER ROLE to a non-IAR-0 value' => ['ALTER ROLE "syn_runtime" CREATEDB'],
    'CREATE ROLE with PASSWORD' => ["CREATE ROLE \"syn_owner\" LOGIN PASSWORD 'x'"],
    'CREATE ROLE SUPERUSER' => ['CREATE ROLE "syn_owner" NOLOGIN SUPERUSER'],
    'CREATE ROLE BYPASSRLS' => ['CREATE ROLE "syn_owner" NOLOGIN BYPASSRLS'],
    'CREATE ROLE REPLICATION' => ['CREATE ROLE "syn_owner" NOLOGIN REPLICATION'],
    'CREATE ROLE CREATEDB' => ['CREATE ROLE "syn_owner" NOLOGIN CREATEDB'],
    'CREATE ROLE IN ROLE' => ['CREATE ROLE "syn_owner" NOLOGIN IN ROLE "syn_runtime"'],
    'CREATE ROLE not in the change set' => ['CREATE ROLE "syn_stranger" NOLOGIN'],
    'session SET' => ["SET statement_timeout = '0'"],
    'later SET LOCAL lock_timeout' => ["SET LOCAL lock_timeout = '0'"],
    'later SET LOCAL statement_timeout' => ["SET LOCAL statement_timeout = '0'"],
    'SET SESSION' => ["SET SESSION work_mem = '1GB'"],
    'RESET' => ['RESET ALL'],
    'SET ROLE' => ['SET ROLE "syn_runtime"'],
    'SET SESSION AUTHORIZATION' => ['SET SESSION AUTHORIZATION "syn_runtime"'],
    'session_replication_role' => ["SET LOCAL session_replication_role = 'replica'"],
    'BEGIN in F' => ['BEGIN'],
    'COMMIT in F' => ['COMMIT'],
    'SAVEPOINT' => ['SAVEPOINT s'],
    'grant to an unlisted role' => ['GRANT SELECT ON TABLE public."patients" TO "syn_stranger"'],
    'grant on an object not in IAR-0' => ['GRANT SELECT ON TABLE public."ghost" TO "syn_runtime"'],
    'column not in IAR-0' => ['GRANT UPDATE ("ghost") ON TABLE public."patients" TO "syn_runtime"'],
    'ALL IN SCHEMA' => ['GRANT SELECT ON ALL TABLES IN SCHEMA public TO "syn_runtime"'],
    'GRANT ALL' => ['GRANT ALL ON TABLE public."patients" TO "syn_runtime"'],
    'GRANTED BY' => ['GRANT SELECT ON TABLE public."patients" TO "syn_runtime" GRANTED BY "syn_super"'],
    'WITH GRANT OPTION not in IAR-0' => ['GRANT SELECT ON TABLE public."patients" TO "syn_runtime" WITH GRANT OPTION'],
    'unqualified object' => ['GRANT SELECT ON TABLE patients TO "syn_runtime"'],
    'quoted identifier with upper case' => ['GRANT SELECT ON TABLE public."Patients" TO "syn_runtime"'],
    'membership naming two roles' => ['GRANT "syn_owner", "syn_reader" TO "syn_migrator"'],
    'membership with ADMIN TRUE' => ['GRANT "syn_owner" TO "syn_migrator" WITH INHERIT FALSE, SET TRUE, ADMIN TRUE'],
    'membership with wrong INHERIT' => ['GRANT "syn_owner" TO "syn_migrator" WITH INHERIT TRUE, SET TRUE, ADMIN FALSE'],
    'membership not in the change set' => ['GRANT "syn_owner" TO "syn_runtime" WITH INHERIT FALSE, SET TRUE, ADMIN FALSE'],
    'membership with GRANTED BY' => ['GRANT "syn_owner" TO "syn_migrator" WITH INHERIT FALSE, SET TRUE, ADMIN FALSE GRANTED BY "syn_super"'],
    'default-privilege GRANT in F that is not built-in-restoring' => ['ALTER DEFAULT PRIVILEGES FOR ROLE "syn_super" IN SCHEMA public GRANT SELECT ON TABLES TO "syn_runtime"'],
    'default-privilege GRANT in F over-restoring' => ['ALTER DEFAULT PRIVILEGES FOR ROLE "syn_super" GRANT USAGE ON TYPES TO PUBLIC'],
    'owner to an unlisted role' => ['ALTER TABLE public."patients" OWNER TO "syn_stranger"'],
    'pg_database_owner on a table' => ['ALTER TABLE public."patients" OWNER TO pg_database_owner'],
    'database owner in F not the superuser' => ['ALTER DATABASE "syn_app" OWNER TO "syn_owner"'],
    'other database owner' => ['ALTER DATABASE "syn_other" OWNER TO "syn_super"'],
    'DISABLE TRIGGER' => ['ALTER TABLE public."audit_events" DISABLE TRIGGER "audit_events_guard"'],
    'ENABLE TRIGGER not origin in IAR-0' => ['ALTER TABLE public."patients" ENABLE TRIGGER "audit_events_guard"'],
    'guard function with another search_path' => ['ALTER FUNCTION public.audit_guard() SET search_path = public'],
    'function setting not the IAR-0 value' => ["ALTER FUNCTION public.calc(integer, text) SET work_mem = '1GB'"],
    'function SECURITY DEFINER' => ['ALTER FUNCTION public.calc(integer, text) SECURITY DEFINER'],
    'DROP ROLE in F' => ['DROP ROLE "syn_owner"'],
    'DROP TABLE' => ['DROP TABLE public."patients"'],
    'DROP OWNED' => ['DROP OWNED BY "syn_runtime"'],
    'REASSIGN OWNED' => ['REASSIGN OWNED BY "syn_runtime" TO "syn_owner"'],
    'ALTER SYSTEM' => ["ALTER SYSTEM SET work_mem = '1GB'"],
    'LOAD' => ["LOAD 'plpgsql'"],
    'CREATE FUNCTION' => ['CREATE FUNCTION public.x() RETURNS int LANGUAGE sql AS $f$ SELECT 1 $f$'],
    'CREATE EXTENSION' => ['CREATE EXTENSION pg_stat_statements'],
    'CREATE SCHEMA' => ['CREATE SCHEMA ext'],
    'ALTER EXTENSION' => ['ALTER EXTENSION pg_stat_statements SET SCHEMA ext'],
    'role setting not recorded' => ["ALTER ROLE \"syn_runtime\" SET work_mem = '1GB'"],
    'database grant on unknown database' => ['GRANT CONNECT ON DATABASE "syn_ghost" TO PUBLIC'],
    'database grant CREATE' => ['GRANT CREATE ON DATABASE "syn_app" TO "syn_runtime"'],
]);

it('rejects every §6.5 forbidden form in the body', function (string $statement) {
    expect(r6clLint(r6clFile(array_merge(r6clForwardBody(), [$statement])), 'F'))->not->toBe([]);
})->with('rejected body statements');

dataset('rejected inverse statements', [
    'default-privilege REVOKE in T that is not a narrowing re-creation' => ['ALTER DEFAULT PRIVILEGES FOR ROLE "syn_super" IN SCHEMA public REVOKE SELECT ON TABLES FROM "syn_runtime"'],
    'default-privilege GRANT in T with an invented grant option' => ['ALTER DEFAULT PRIVILEGES FOR ROLE "syn_super" IN SCHEMA public GRANT SELECT ON TABLES TO "syn_runtime" WITH GRANT OPTION'],
    'database owner in T not the IAR-0 owner' => ['ALTER DATABASE "syn_app" OWNER TO "syn_super"'],
    'DROP ROLE without a guard' => ['DROP ROLE "syn_owner"'],
    'DROP ROLE of a role the change set did not create' => [r6clDo(R6CL_GUARD), 'DROP ROLE "syn_runtime"'],
]);

it('rejects the inverse-only forbidden forms', function (string ...$statements) {
    expect(r6clLint(r6clFile(array_merge(r6clInverseBody(), $statements)), 'T'))->not->toBe([]);
})->with('rejected inverse statements');

it('rejects DO bodies outside the reviewed set: the R3-5 bypasses, EXECUTE and the R6-B3 guard', function (string $body) {
    expect(r6clLint(r6clFile([r6clDo($body)]), 'F'))->not->toBe([]);
})->with([
    'DELETE body' => ["\nBEGIN DELETE FROM public.\"patients\"; END\n"],
    'ALTER ROLE SUPERUSER body' => ["\nBEGIN ALTER ROLE \"syn_runtime\" SUPERUSER; END\n"],
    'COPY PROGRAM body' => ["\nBEGIN COPY public.\"patients\" TO PROGRAM 'id'; END\n"],
    'EXECUTE body' => ["\nBEGIN EXECUTE 'DROP TABLE public.patients'; END\n"],
    'R6-B3 guard body' => [" BEGIN IF current_user <> 'syn_owner' THEN RAISE EXCEPTION 'R6-B3 grants run only as the owner role'; END IF; END "],
]);

it('rejects a pinned body that carries a forbidden word even when its hash is listed (defence in depth)', function () {
    $body = "\nBEGIN EXECUTE 'SELECT 1'; END\n";
    $sql = str_replace(r6clDo(R6CL_PRE), r6clDo($body), r6clFile(r6clForwardBody()));
    $findings = r6clLint($sql, 'F', ['assertion_bodies' => ['precondition' => [hash('sha256', $body)]]]);
    expect(implode("\n", $findings))->toContain('a pinned DO body uses a forbidden word');
});

it('rejects the R6-B3 DO $guard$ block verbatim', function () {
    $guard = "DO \$guard\$ BEGIN IF current_user <> 'syn_owner' THEN RAISE EXCEPTION 'R6-B3 grants run only as the owner role'; END IF; END \$guard\$;";
    expect(r6clLint(r6clFile([$guard]), 'F'))->not->toBe([]);
});

it('requires the three SET LOCAL lines first, in order, once each', function (string $sql) {
    expect(r6clLint($sql, 'F'))->not->toBe([]);
})->with([
    'missing timeouts' => ["\\restrict Abc123Key\nSET LOCAL search_path = pg_catalog, pg_temp;\n".r6clDo(R6CL_PRE)."\n".r6clDo(R6CL_POST)."\n"],
    'misplaced order' => ["\\restrict Abc123Key\nSET LOCAL statement_timeout = '120s';\nSET LOCAL lock_timeout = '5s';\nSET LOCAL search_path = pg_catalog, pg_temp;\n".r6clDo(R6CL_PRE)."\n".r6clDo(R6CL_POST)."\n"],
    'wrong search_path' => ["\\restrict Abc123Key\nSET LOCAL lock_timeout = '5s';\nSET LOCAL statement_timeout = '120s';\nSET LOCAL search_path = public, pg_catalog;\n".r6clDo(R6CL_PRE)."\n".r6clDo(R6CL_POST)."\n"],
    'session SET instead of SET LOCAL' => ["\\restrict Abc123Key\nSET lock_timeout = '5s';\nSET LOCAL statement_timeout = '120s';\nSET LOCAL search_path = pg_catalog, pg_temp;\n".r6clDo(R6CL_PRE)."\n".r6clDo(R6CL_POST)."\n"],
    'repeated timeout after the three' => [r6clFile(["SET LOCAL lock_timeout = '5s'"])],
]);

it('requires the precondition first and the postcondition last', function () {
    $swapped = str_replace([r6clDo(R6CL_PRE), r6clDo(R6CL_POST)], ['@@PRE@@', '@@POST@@'], r6clFile(r6clForwardBody()));
    $swapped = str_replace(['@@PRE@@', '@@POST@@'], [r6clDo(R6CL_POST), r6clDo(R6CL_PRE)], $swapped);
    expect(r6clLint($swapped, 'F'))->not->toBe([])
        ->and(r6clLint(r6clFile(array_merge(r6clForwardBody(), [r6clDo(R6CL_PRE)])), 'F'))->not->toBe([]);
});

it('enforces the backslash, transaction-control and quoting rules of the file', function (string $sql, string $variant) {
    expect(r6clLint($sql, $variant))->not->toBe([]);
})->with([
    'no \\restrict on line 1 of F' => [implode("\n", array_slice(explode("\n", r6clFile(r6clForwardBody())), 1)), 'F'],
    '\\unrestrict' => [r6clFile(r6clForwardBody())."\\unrestrict Abc123Key\n", 'F'],
    '\\! in the body' => [str_replace("SET LOCAL search_path = pg_catalog, pg_temp;\n", "SET LOCAL search_path = pg_catalog, pg_temp;\n\\! id\n", r6clFile([])), 'F'],
    '\\gexec' => [r6clFile([])."\\gexec\n", 'F'],
    '\\restrict in a held variant' => ["\\restrict Abc123Key\n".r6clFile([], 'F-held'), 'F-held'],
    'held without BEGIN' => [str_replace("BEGIN;\n", '', r6clFile([], 'T-held')), 'T-held'],
    'held without COMMIT' => [str_replace("COMMIT;\n", '', r6clFile([], 'T-held')), 'T-held'],
    'held with two COMMITs' => [r6clFile(['COMMIT'], 'F-held'), 'F-held'],
    'carried-over comment' => [str_replace("SET LOCAL search_path = pg_catalog, pg_temp;\n", "SET LOCAL search_path = pg_catalog, pg_temp;\n-- foundation:db-privilege-apply forward SQL\n", r6clFile([])), 'F'],
    'block comment' => [r6clFile(['/* x */ GRANT USAGE ON SCHEMA public TO "syn_runtime"']), 'F'],
    'CRLF line endings' => [str_replace("\n", "\r\n", r6clFile([])), 'F'],
    'backslash in a literal' => [r6clFile(["ALTER ROLE \"syn_runtime\" SET statement_timeout = E'30\\s'"]), 'F'],
    'escaped double-quote identifier' => [r6clFile(['GRANT SELECT ON TABLE public."pat""ients" TO "syn_runtime"']), 'F'],
    'text after the last terminator' => [r6clFile([])."GRANT USAGE ON SCHEMA public TO \"syn_runtime\"\n", 'F'],
]);

it('fails closed on an incomplete context', function () {
    $context = r6clContext();
    unset($context['iar0']['default_acl']);
    expect(fn () => new R6cLintL($context))->toThrow(InvalidArgumentException::class);

    $wrongShape = r6clContext();
    $wrongShape['change_set']['memberships'][] = ['role' => 'pg_write_server_files', 'member' => 'syn_runtime', 'inherit' => true, 'set' => true];
    expect(fn () => new R6cLintL($wrongShape))->toThrow(InvalidArgumentException::class);
});

it('runs as a standalone CLI: PASS 0, FAIL 1, usage 2, and never prints statement text', function () {
    $dir = sys_get_temp_dir().'/r6cl-'.bin2hex(random_bytes(5));
    mkdir($dir, 0700);
    try {
        file_put_contents($dir.'/context.json', json_encode(r6clContext()));
        file_put_contents($dir.'/f.sql', r6clFile(r6clForwardBody()));
        file_put_contents($dir.'/bad.sql', r6clFile(['DELETE FROM public."patients"']));
        $cli = escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('scripts/r6c/lint-l.php'));

        exec($cli.' --variant=F --context='.escapeshellarg($dir.'/context.json').' '.escapeshellarg($dir.'/f.sql').' 2>&1', $ok, $okCode);
        exec($cli.' --variant=F --context='.escapeshellarg($dir.'/context.json').' '.escapeshellarg($dir.'/bad.sql').' 2>&1', $bad, $badCode);
        exec($cli.' --variant=X --context='.escapeshellarg($dir.'/context.json').' '.escapeshellarg($dir.'/f.sql').' 2>&1', $usage, $usageCode);

        expect($okCode)->toBe(0)->and(end($ok))->toBe('R6C LINT L: PASS')
            ->and($badCode)->toBe(1)->and(implode("\n", $bad))->not->toContain('patients')
            ->and($usageCode)->toBe(2);
    } finally {
        array_map('unlink', glob($dir.'/*') ?: []);
        rmdir($dir);
    }
});

it('does not load the application: no Composer autoload, no Laravel class, no environment file', function () {
    foreach (['scripts/r6c/lint-l.php', 'scripts/r6c/lib/R6cLintL.php'] as $file) {
        $source = (string) file_get_contents(base_path($file));
        expect($source)->not->toContain('vendor/autoload')
            ->and($source)->not->toContain('Illuminate\\')
            ->and($source)->not->toContain('bootstrap/app')
            ->and($source)->not->toMatch('/\benv\(/')
            ->and($source)->not->toMatch('/\b(?:pg_connect|new PDO|exec|shell_exec|proc_open|system|passthru)\s*\(/');
    }
});

it('names the rule a finding breaks: row 3 for a later SET, transaction control, the comment rule', function () {
    foreach (["SET statement_timeout = '0'", "SET LOCAL lock_timeout = '0'", 'RESET ALL', 'set local work_mem = 1'] as $statement) {
        expect(implode("\n", r6clLint(r6clFile(array_merge(r6clForwardBody(), [$statement])), 'F')))->toContain('[row 3]');
    }
    foreach (['BEGIN', 'COMMIT', 'SAVEPOINT s', 'ROLLBACK'] as $statement) {
        expect(implode("\n", r6clLint(r6clFile(array_merge(r6clForwardBody(), [$statement])), 'F')))->toContain('transaction control outside row 2');
    }
    $commented = str_replace("SET LOCAL search_path = pg_catalog, pg_temp;\n", "SET LOCAL search_path = pg_catalog, pg_temp;\n-- foundation:db-privilege-apply forward SQL\n", r6clFile([]));
    expect(implode("\n", r6clLint($commented, 'F')))->toContain('SQL comments are not allowed');
});
