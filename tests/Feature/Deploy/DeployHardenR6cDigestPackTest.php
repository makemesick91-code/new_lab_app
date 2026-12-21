<?php

/*
| DMS-SPN4-READY-PILOT-1 R6-C (G6-R6C) — the catalog digest pack: D-cat (OD-R6-2 v20 §5.1-§5.5), the settings
| record S (§5.6) and the inventory I (§5.7).
|
| Two layers:
|  - static (always runs): every committed pack equals the rendering of its body, SHA256SUMS is current, each body
|    passes the §5.1 qualification lint and covers every §5.4 / §5.6 / §5.7 item, and the lint rejects each unsafe
|    form (a negative per rule);
|  - real PostgreSQL 16 (runs when the pgsql connection is a PostgreSQL 16 superuser, as on the GitHub-hosted
|    critical gate; skips otherwise unless R6C_DIGEST_PG_REQUIRED=1): canonical behaviour of §5.2 (no OIDs, NULL ACL
|    equals its explicit default, deterministic), temporary-namespace exclusion (L-4), drift detection for an ACL,
|    a membership, a default privilege, a password, a role setting and a large object, the in-transaction hash
|    equals the pack's output hash (A10 item 5), and the read-only/superuser preamble. Every change is made inside
|    one transaction that is rolled back. Synthetic names only (the repository is public).
|
| Named DeployHarden… so the `DeployHarden` token selects it in BOTH critical variants; declared in
| config/ci_runner.php critical_gate_mandatory_suites.
*/

require_once __DIR__.'/../../../scripts/r6c/lib/R6cDigestPack.php';

function r6cdPdo(): ?PDO
{
    $dsn = getenv('R6C_DIGEST_PG_DSN');
    $user = getenv('R6C_DIGEST_PG_USER') ?: null;
    if (! is_string($dsn) || $dsn === '') {
        $c = config('database.connections.pgsql');
        if (config('database.default') !== 'pgsql' || ! is_array($c)) {
            return null;
        }
        $host = (string) ($c['host'] ?? '');
        $dsn = 'pgsql:'.($host !== '' ? 'host='.$host.';' : '').'port='.($c['port'] ?? 5432).';dbname='.($c['database'] ?? '');
        $user = (string) ($c['username'] ?? '');
        $password = (string) ($c['password'] ?? '');
    }
    try {
        $pdo = new PDO($dsn, $user, $password ?? (getenv('R6C_DIGEST_PG_PASSWORD') ?: null), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $row = $pdo->query("select current_setting('server_version_num')::int as v, (select rolsuper from pg_roles where rolname = session_user) as s")->fetch(PDO::FETCH_ASSOC);
        if ((int) $row['v'] < 160000 || (int) $row['v'] >= 170000 || ! $row['s']) {
            return null;
        }

        return $pdo;
    } catch (Throwable) {
        return null;
    }
}

/** A PostgreSQL 16 superuser connection inside a transaction that the test rolls back, or a skip. */
function r6cdTx(): PDO
{
    $pdo = r6cdPdo();
    if ($pdo === null) {
        if (getenv('R6C_DIGEST_PG_REQUIRED') === '1') {
            throw new RuntimeException('R6C_DIGEST_PG_REQUIRED=1 but no PostgreSQL 16 superuser connection is available.');
        }
        test()->markTestSkipped('needs a PostgreSQL 16 superuser connection (GitHub-hosted critical gate, or R6C_DIGEST_PG_DSN).');
    }
    $pdo->beginTransaction();
    $pdo->exec('SET LOCAL search_path = pg_catalog, pg_temp');
    $pdo->exec('SET LOCAL standard_conforming_strings = on');
    // The inventory pack reads public.migrations; give a fresh database one (rolled back with the rest).
    $pdo->exec('CREATE TABLE IF NOT EXISTS public.migrations (id serial PRIMARY KEY, migration varchar(255) NOT NULL, batch integer NOT NULL)');
    $GLOBALS['r6cdOpen'] = $pdo;

    return $pdo;
}

/** D-cat and I run in the pinned output context (R6cDigestPack::hashContext()), as the packs do. */
function r6cdPin(PDO $pdo, string $pack): void
{
    if (in_array($pack, R6cDigestPack::PINNED_PACKS, true)) {
        foreach (R6cDigestPack::hashContext() as $statement) {
            $pdo->exec($statement);
        }
    }
}

function r6cdHash(PDO $pdo, string $pack): string
{
    r6cdPin($pdo, $pack);

    return (string) $pdo->query(R6cDigestPack::hashQuery(R6cDigestPack::default()->body($pack)))->fetchColumn();
}

/** @return list<string> the canonical lines, sorted as the pack sorts them */
function r6cdLines(PDO $pdo, string $pack): array
{
    r6cdPin($pdo, $pack);

    return r6cdRawLines($pdo, $pack);
}

/** @return list<string> the lines in whatever output context the session has (no pinning) */
function r6cdRawLines(PDO $pdo, string $pack): array
{
    $sql = 'SELECT d.line FROM ('.R6cDigestPack::default()->body($pack).') AS d ORDER BY d.line COLLATE pg_catalog."C"';

    return $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
}

/** Sets an unpinned session output context: [TimeZone, DateStyle, IntervalStyle, quote_all_identifiers]. */
function r6cdSession(PDO $pdo, array $values): void
{
    [$tz, $ds, $is, $q] = $values;
    $pdo->exec("SET LOCAL TimeZone = '{$tz}'");
    $pdo->exec("SET LOCAL DateStyle = '{$ds}'");
    $pdo->exec("SET LOCAL IntervalStyle = '{$is}'");
    $pdo->exec("SET LOCAL quote_all_identifiers = '{$q}'");
}

const R6CD_EVENT_TRIGGER = 'CREATE FUNCTION public.r6cd_e() RETURNS event_trigger LANGUAGE plpgsql AS $$ BEGIN END $$; '
    .'CREATE EVENT TRIGGER r6cd_et ON ddl_command_start EXECUTE FUNCTION public.r6cd_e()';

const R6CD_FK = 'CREATE TABLE public.r6cd_p (id int PRIMARY KEY); '
    .'CREATE TABLE public.r6cd_c (p int CONSTRAINT r6cd_c_p_fkey REFERENCES public.r6cd_p (id))';

/** ENABLE REPLICA of one internal FK trigger on the referenced table (only by name; looked up, never written down). */
const R6CD_FK_REPLICA = 'DO $r6cd$ DECLARE n text; BEGIN '
    ."SELECT t.tgname INTO n FROM pg_catalog.pg_trigger AS t WHERE t.tgrelid = 'public.r6cd_p'::regclass AND t.tgisinternal ORDER BY t.tgname LIMIT 1; "
    ."EXECUTE pg_catalog.format('ALTER TABLE public.r6cd_p ENABLE REPLICA TRIGGER %I', n); "
    .'END $r6cd$';

afterEach(function () {
    $pdo = $GLOBALS['r6cdOpen'] ?? null;
    $GLOBALS['r6cdOpen'] = null;
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
});

// ---------------------------------------------------------------- static layer

it('keeps every committed pack equal to the rendering of its body and SHA256SUMS current', function () {
    expect(R6cDigestPack::default()->check())->toBe([]);
    $sums = file_get_contents(dirname(__DIR__, 3).'/scripts/r6c/digest/SHA256SUMS');
    expect($sums)->toBe(R6cDigestPack::renderSums(R6cDigestPack::default()->sums()));
    foreach (R6cDigestPack::PACKS as $pack) {
        expect($sums)->toContain($pack.'.body.sql')->toContain($pack.'.pack.sql');
    }
});

it('reports a hand-edited pack and a stale SHA256SUMS', function () {
    $dir = tempArtifactDir('r6cd-');
    foreach (glob(dirname(__DIR__, 3).'/scripts/r6c/digest/*') as $file) {
        copy($file, $dir.'/'.basename($file));
    }
    $packs = new R6cDigestPack($dir);
    expect($packs->check())->toBe([]);
    file_put_contents($dir.'/d-cat.pack.sql', str_replace('SET LOCAL standard_conforming_strings = on;', '', file_get_contents($dir.'/d-cat.pack.sql')));
    $findings = $packs->check();
    expect($findings)->toContain('d-cat: d-cat.pack.sql differs from the rendering of d-cat.body.sql')
        ->and($findings)->toContain('SHA256SUMS is not current');
});

it('opens every pack with the §5.1 execution context in order', function (string $pack) {
    $statements = array_values(array_filter(
        explode("\n", R6cDigestPack::render($pack, R6cDigestPack::default()->body($pack))),
        fn (string $l) => $l !== '' && ! str_starts_with($l, '--') && ! str_starts_with($l, '\\'),
    ));
    expect($statements[0])->toBe('SET LOCAL search_path = pg_catalog, pg_temp;')
        ->and($statements[1])->toBe('SET LOCAL standard_conforming_strings = on;')
        ->and($statements[2])->toBe('DO $r6c_context$');
    $pack = R6cDigestPack::render($pack, R6cDigestPack::default()->body($pack));
    expect($pack)->toContain("current_setting('transaction_read_only') OPERATOR(pg_catalog.<>) 'on'")
        ->toContain('r.rolsuper FROM pg_catalog.pg_roles AS r WHERE r.rolname OPERATOR(pg_catalog.=) SESSION_USER')
        ->toContain(') AS d ORDER BY d.line COLLATE pg_catalog."C";')
        ->toContain('\set QUIET on')->toContain('\pset tuples_only on')->toContain('\pset format unaligned');
})->with(R6cDigestPack::PACKS);

it('pins UTF-8 for every pack and output settings only for D-cat and I (68sy F1, F4)', function (string $pack) {
    $rendered = R6cDigestPack::render($pack, R6cDigestPack::default()->body($pack));
    $context = R6cDigestPack::hashContext();
    expect($context)->toContain("SET LOCAL TimeZone = 'UTC';")->toContain("SET LOCAL DateStyle = 'ISO, YMD';")
        ->toContain("SET LOCAL IntervalStyle = 'postgres';")->toContain("SET LOCAL quote_all_identifiers = 'off';");
    // All three packs must produce UTF-8 after the assertion and before the SELECT.
    $after = strpos($rendered, '$r6c_context$;');
    $select = strpos($rendered, 'SELECT d.line FROM (');
    $encoding = "SET LOCAL client_encoding = 'UTF8';";
    $at = strpos($rendered, $encoding);
    expect($at)->toBeInt()->toBeGreaterThan($after)->toBeLessThan($select);
    expect(substr_count($rendered, $encoding))->toBe(1);
    foreach ($context as $statement) {
        if (in_array($pack, R6cDigestPack::PINNED_PACKS, true)) {
            $at = strpos($rendered, $statement);
            expect($at)->toBeInt()->toBeGreaterThan($after)->toBeLessThan($select);
        } else {
            // S observes these settings rather than setting them.
            expect($rendered)->not->toContain($statement);
        }
    }
})->with(R6cDigestPack::PACKS);

it('guards the inventory pack read of public.migrations against a view', function () {
    $i = R6cDigestPack::render('i', R6cDigestPack::default()->body('i'));
    expect($i)->toContain("c.relkind OPERATOR(pg_catalog.=) 'r' AND a.attname OPERATOR(pg_catalog.=) 'migration'");
    expect(R6cDigestPack::render('d-cat', 'SELECT 1'))->not->toContain('public.migrations');
});

it('embeds the body unchanged in the in-transaction hash query (§6.2 item 3)', function (string $pack) {
    $body = R6cDigestPack::default()->body($pack);
    expect(R6cDigestPack::hashQuery($body))->toContain(rtrim($body, "\n"))
        ->and(R6cDigestPack::render($pack, $body))->toContain(rtrim($body, "\n"));
})->with(R6cDigestPack::PACKS);

it('lints every committed body clean', function (string $pack) {
    expect(R6cDigestPack::lintBody(R6cDigestPack::default()->body($pack)))->toBe([]);
})->with(R6cDigestPack::PACKS);

it('covers every §5.4 item and the §5.5 rows of other databases in D-cat', function () {
    $body = R6cDigestPack::default()->body('d-cat');
    foreach (range(1, 23) as $item) {
        expect($body)->toMatch('/-- item '.$item.'\b/');
    }
    foreach (['shdep|', 'shdep-other|', 'database|', 'tablespace|', 'namespace|', 'relation|', 'sequence-link|', 'function|',
        'type|', 'default-acl|', 'init-privs|', 'large-object|', 'event-trigger|', 'extension|', 'language|', 'fdw|',
        'foreign-server|', 'user-mapping|', 'parameter|', 'policy|', 'trigger|', 'rule|', 'membership|', 'role|',
        'db-role-setting|', 'acl|'] as $tag) {
        expect($body)->toContain("'".$tag);
    }
    // §5.3: predefined roles enter only through a membership or an ACL; the bootstrap superuser is not excluded.
    expect($body)->toContain("NOT pg_catalog.starts_with(a.rolname::pg_catalog.text, 'pg_')")
        ->toContain('m.roleid OPERATOR(pg_catalog.=) a.oid')->toContain('z.grantee OPERATOR(pg_catalog.=) a.oid');
    // §5.2: a NULL ACL is replaced by acldefault() before it is exploded.
    expect(substr_count($body, 'pg_catalog.acldefault('))->toBeGreaterThanOrEqual(11);
});

it('records every §5.6 setting in S, the 16 pinned restore-session settings included', function () {
    $body = R6cDigestPack::default()->body('s');
    preg_match('/^PINS="([^"]+)"/m', file_get_contents(dirname(__DIR__, 3).'/scripts/restore-env-contract-collect.sh'), $m);
    $pins = preg_split('/\s+/', trim($m[1]));
    expect($pins)->toHaveCount(16);
    foreach ([...$pins, 'server_version_num', 'max_connections', 'max_locks_per_transaction', 'statement_timeout', 'lock_timeout',
        'idle_session_timeout', 'idle_in_transaction_session_timeout', 'default_transaction_read_only', 'search_path',
        'session_replication_role', 'server_encoding', 'shared_preload_libraries', 'log_line_prefix', 'log_error_verbosity',
        'lc_messages'] as $name) {
        expect($body)->toContain("'".$name."'");
    }
    expect($body)->toContain('d.daticulocale')->toContain('d.datcollversion')->toContain('d.datlocprovider')
        ->toContain('d.datcollate')->toContain('d.datctype');
});

it('records every §5.7 part in I', function () {
    $body = R6cDigestPack::default()->body('i');
    foreach (["'function'", "'view'", "'trigger'", "'constraint'", "'index'", "'column'", "'policy'", "'migration|", "'login|",
        "'extension|", "'large-object|", "'database-size|", "'count|relation|", "'count|function|", 'pg_catalog.pg_get_viewdef(',
        'pg_catalog.pg_get_triggerdef(', 'pg_catalog.pg_get_indexdef(', 'pg_catalog.pg_get_constraintdef(', 'p.polwithcheck'] as $needle) {
        expect($body)->toContain($needle);
    }
});

it('uses v20 typed N2 identities and refuses unresolved required names (A1 item 9)', function () {
    $dcat = R6cDigestPack::default()->body('d-cat');
    expect($dcat)->toContain("role:%I")
        ->toContain("namespace:%I")
        ->toContain("'no-namespace'")
        ->toContain("'all-databases'")
        ->toContain("'all-roles'")
        ->toContain("database:%I")
        ->not->toContain("COALESCE(dn.name, 'none')")
        ->not->toContain("COALESCE(d.datname::pg_catalog.text, 'all')")
        ->not->toContain("COALESCE(r.name, 'all')");
    expect($dcat)->toContain('OPERATOR(pg_catalog./)')
        ->not->toContain("COALESCE(dr.name, '?')");
});

it('refuses unresolved internal-trigger identity and omits generated OID-bearing names from I (A1 item 10)', function () {
    $dcat = R6cDigestPack::default()->body('d-cat');
    $inv = R6cDigestPack::default()->body('i');
    expect($dcat)->not->toContain("COALESCE((pg_catalog.pg_identify_object('pg_catalog.pg_constraint'::pg_catalog.regclass, k.oid, 0)).identity, '?')")
        ->not->toContain("COALESCE(k.contype::pg_catalog.text, '?')");
    expect($inv)->not->toContain("COALESCE((pg_catalog.pg_identify_object('pg_catalog.pg_constraint'::pg_catalog.regclass, k.oid, 0)).identity, '?')")
        ->not->toContain("COALESCE(k.contype::pg_catalog.text, '?')");
    $internal = substr($inv, (int) strpos($inv, "'internal-trigger'"));
    $internal = substr($internal, 0, (int) strpos($internal, 'UNION ALL'));
    expect($internal)->not->toContain('pg_get_triggerdef');
});

it('rejects each unsafe body form', function (string $body, string $finding) {
    expect(implode("\n", R6cDigestPack::lintBody($body)))->toContain($finding);
})->with([
    'bare operator' => ["SELECT pg_catalog.format('%s', c.relname) AS line FROM pg_catalog.pg_class AS c WHERE c.relkind = 'r'", 'unqualified operator ='],
    'bare concatenation' => ["SELECT c.relname || 'x' AS line FROM pg_catalog.pg_class AS c", 'unqualified operator ||'],
    'unqualified function' => ["SELECT format('%s', 1) AS line", 'function format() is not pg_catalog-qualified'],
    'other-schema function' => ['SELECT public.f() AS line', 'function public.f() is not pg_catalog-qualified'],
    'unqualified relation' => ['SELECT c.relname AS line FROM pg_class AS c', 'relation pg_class is not pg_catalog-qualified'],
    'user relation' => ['SELECT t.x AS line FROM public.t AS t', 'relation public.t is not pg_catalog-qualified'],
    'statement separator' => ['SELECT 1 AS line; SELECT 2', 'statement separator'],
    'write word' => ['SELECT 1 AS line FROM pg_catalog.pg_class AS c WHERE false UNION ALL SELECT 2 FROM (UPDATE x SET y OPERATOR(pg_catalog.=) 1) AS u', 'the word UPDATE'],
    'password output' => ['SELECT a.rolpassword AS line FROM pg_catalog.pg_authid AS a', 'credential column rolpassword'],
    'user mapping options' => ["SELECT pg_catalog.format('%L', u.umoptions) AS line FROM pg_catalog.pg_user_mapping AS u", 'credential column umoptions'],
    'subscription conninfo' => ["SELECT pg_catalog.format('%L', s.subconninfo) AS line FROM pg_catalog.pg_subscription AS s", 'credential column subconninfo'],
    'unqualified cast' => ['SELECT c.relname::text AS line FROM pg_catalog.pg_class AS c', 'cast to text'],
    'unqualified collation' => ['SELECT c.relname AS line FROM pg_catalog.pg_class AS c ORDER BY c.relname COLLATE "C"', 'collation'],
    'not a select' => ['DELETE FROM pg_catalog.pg_class', 'not a single SELECT'],
    'meta command' => ['\\! id', 'meta-command'],
]);

it('keeps credential columns out of every body except has_password', function () {
    foreach (R6cDigestPack::PACKS as $pack) {
        $code = strtolower(R6cDigestPack::stripLiteralsAndComments(R6cDigestPack::default()->body($pack)));
        expect($code)->not->toMatch('/\b(umoptions|srvoptions|fdwoptions|subconninfo|passwd)\b/');
        expect(preg_match_all('/\brolpassword\b/', $code))->toBe(preg_match_all('/\(\w+\.rolpassword is not null\)/', $code));
    }
});

// ---------------------------------------------------------------- real PostgreSQL 16 layer

it('is deterministic across two runs and runs read-only as the superuser', function () {
    $pdo = r6cdTx();
    foreach (R6cDigestPack::PACKS as $pack) {
        expect(r6cdHash($pdo, $pack))->toMatch('/^[0-9a-f]{64}$/')->toBe(r6cdHash($pdo, $pack));
    }
    // The preamble refuses outside a read-only transaction, and for a session user that is not a superuser.
    preg_match('/DO \$r6c_context\$.*?\$r6c_context\$;/s', R6cDigestPack::render('i', 'SELECT 1'), $m);
    $pdo->exec('SAVEPOINT r6cd_ro');
    expect(fn () => $pdo->exec($m[0]))->toThrow(PDOException::class, 'is not read-only');
    $pdo->exec('ROLLBACK TO SAVEPOINT r6cd_ro');
    $pdo->exec('CREATE ROLE r6cd_plain');
    $pdo->exec('SET LOCAL SESSION AUTHORIZATION r6cd_plain');
    $pdo->exec('SAVEPOINT r6cd_su');
    expect(fn () => $pdo->exec(str_replace("pg_catalog.current_setting('transaction_read_only') OPERATOR(pg_catalog.<>) 'on'", 'false', $m[0])))
        ->toThrow(PDOException::class, 'is not a superuser');
});

it('equals the hash of the canonical lines it outputs, each followed by LF (A10 item 5)', function () {
    $pdo = r6cdTx();
    foreach (R6cDigestPack::PACKS as $pack) {
        $lines = r6cdLines($pdo, $pack);
        expect($lines)->not->toBe([]);
        expect(r6cdHash($pdo, $pack))->toBe(hash('sha256', implode('', array_map(fn ($l) => $l."\n", $lines))));
    }
});

it('names objects, never by OID, so a re-created object leaves D-cat unchanged', function () {
    $pdo = r6cdTx();
    $pdo->exec('CREATE TABLE public.r6cd_t (a int)');
    $oid = (string) $pdo->query("SELECT 'public.r6cd_t'::regclass::oid")->fetchColumn();
    $before = r6cdHash($pdo, 'd-cat');
    $text = implode("\n", r6cdLines($pdo, 'd-cat'));
    expect($text)->toContain("'public.r6cd_t'")->not->toContain($oid);
    $pdo->exec('DROP TABLE public.r6cd_t');
    $pdo->exec('CREATE TABLE public.r6cd_t (a int)');
    expect((string) $pdo->query("SELECT 'public.r6cd_t'::regclass::oid")->fetchColumn())->not->toBe($oid);
    expect(r6cdHash($pdo, 'd-cat'))->toBe($before);
});

it('treats a NULL ACL and its explicit default as equal', function () {
    $pdo = r6cdTx();
    $pdo->exec('CREATE TABLE public.r6cd_n (a int)');
    $before = r6cdHash($pdo, 'd-cat');
    $pdo->exec('GRANT SELECT ON public.r6cd_n TO PUBLIC');
    $pdo->exec('REVOKE SELECT ON public.r6cd_n FROM PUBLIC');
    expect($pdo->query("SELECT relacl IS NOT NULL FROM pg_class WHERE oid = 'public.r6cd_n'::regclass")->fetchColumn())->toBeTrue();
    expect(r6cdHash($pdo, 'd-cat'))->toBe($before);
});

it('excludes objects in a temporary namespace (L-4)', function () {
    $pdo = r6cdTx();
    $pdo->exec('CREATE ROLE r6cd_client');
    $pdo->exec('GRANT TEMPORARY ON DATABASE '.$pdo->query('SELECT quote_ident(current_database())')->fetchColumn().' TO r6cd_client');
    $before = r6cdHash($pdo, 'd-cat');
    $pdo->exec('SET LOCAL ROLE r6cd_client');
    $pdo->exec('CREATE TEMP TABLE r6cd_tmp (a int)');
    // A policy has no schema of its own (68sy F3): it must be excluded with its temporary table.
    $pdo->exec('CREATE POLICY r6cd_tp ON r6cd_tmp TO r6cd_client USING (true)');
    $pdo->exec('RESET ROLE');
    $pdo->exec('SET LOCAL search_path = pg_catalog, pg_temp');
    // Non-vacuous: the temporary table really has an owner row in pg_shdepend.
    expect((int) $pdo->query("SELECT count(*) FROM pg_shdepend d JOIN pg_roles r ON r.oid = d.refobjid WHERE r.rolname = 'r6cd_client' AND d.deptype = 'o'")->fetchColumn())->toBeGreaterThan(0);
    expect((int) $pdo->query("SELECT count(*) FROM pg_shdepend d JOIN pg_roles r ON r.oid = d.refobjid WHERE r.rolname = 'r6cd_client' AND d.classid = 'pg_policy'::regclass")->fetchColumn())->toBe(1);
    expect(r6cdHash($pdo, 'd-cat'))->toBe($before);
    expect(implode("\n", r6cdLines($pdo, 'd-cat')))->not->toContain('r6cd_tp');
});

it('detects every kind of drift', function (string $setup, string $change, string $expectLine) {
    $pdo = r6cdTx();
    $pdo->exec('CREATE TABLE public.r6cd_d (a int)');
    $pdo->exec('CREATE ROLE r6cd_a');
    $pdo->exec('CREATE ROLE r6cd_b');
    if ($setup !== '') {
        $pdo->exec($setup);
    }
    $before = r6cdHash($pdo, 'd-cat');
    $pdo->exec($change);
    expect(r6cdHash($pdo, 'd-cat'))->not->toBe($before);
    $text = implode("\n", r6cdLines($pdo, 'd-cat'));
    str_starts_with($expectLine, '/') ? expect($text)->toMatch($expectLine) : expect($text)->toContain($expectLine);
})->with([
    'object ACL' => ['', 'GRANT SELECT ON public.r6cd_d TO r6cd_a', "acl|relation|'public.r6cd_d'|"],
    'column ACL' => ['', 'GRANT UPDATE (a) ON public.r6cd_d TO r6cd_a', "acl|column|'public.r6cd_d.a'|"],
    'grantable' => ['GRANT SELECT ON public.r6cd_d TO r6cd_a', 'GRANT SELECT ON public.r6cd_d TO r6cd_a WITH GRANT OPTION', "'r6cd_a'|'SELECT'|t"],
    'owner' => ['', 'ALTER TABLE public.r6cd_d OWNER TO r6cd_a', "relation|'r'|'public.r6cd_d'|'r6cd_a'"],
    'membership' => ['', 'GRANT r6cd_a TO r6cd_b', "membership|'r6cd_a'|'r6cd_b'|"],
    'membership option' => ['GRANT r6cd_a TO r6cd_b', 'GRANT r6cd_a TO r6cd_b WITH INHERIT FALSE', "membership|'r6cd_a'|'r6cd_b'|"],
    'predefined role membership' => ['', 'GRANT pg_read_all_data TO r6cd_b', "role|'pg_read_all_data'|"],
    'default privilege' => ['', 'ALTER DEFAULT PRIVILEGES FOR ROLE r6cd_a IN SCHEMA public GRANT SELECT ON TABLES TO r6cd_b', "default-acl|'role:r6cd_a'|'namespace:public'|'r'"],
    'global default privilege' => ['', 'ALTER DEFAULT PRIVILEGES FOR ROLE r6cd_a REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC', "default-acl|'role:r6cd_a'|'no-namespace'|'f'"],
    'role attribute' => ['', 'ALTER ROLE r6cd_a CREATEDB', "role|'r6cd_a'|f|t|f|t|"],
    'password presence' => ['', "ALTER ROLE r6cd_a PASSWORD 'syn-throwaway-r6cd'", "role|'r6cd_a'|f|t|f|f|f|f|f|-1|NULL|t"],
    'role setting' => ['', "ALTER ROLE r6cd_a SET statement_timeout = '5s'", "db-role-setting|'all-databases'|'role:r6cd_a'|"],
    'database ACL' => ['', 'REVOKE TEMPORARY ON DATABASE postgres FROM PUBLIC', "acl|database|'postgres'|"],
    'function security' => ['CREATE FUNCTION public.r6cd_f() RETURNS int LANGUAGE sql AS $$ SELECT 1 $$', 'ALTER FUNCTION public.r6cd_f() SECURITY DEFINER', "function|'f'|'public.r6cd_f()'|"],
    'row security' => ['', 'ALTER TABLE public.r6cd_d ENABLE ROW LEVEL SECURITY', "relation|'r'|'public.r6cd_d'|"],
    'policy' => ['', 'CREATE POLICY r6cd_p ON public.r6cd_d TO r6cd_a USING (true)', "policy|'r6cd_p'|'public.r6cd_d'|"],
    'large object' => ['', 'SELECT lo_create(0)', 'large-object|'],
    'built-in grant' => ['', 'GRANT EXECUTE ON FUNCTION pg_catalog.pg_read_file(text) TO r6cd_a', "acl|sys-function|'pg_catalog.pg_read_file(pg_catalog.text)'|"],
    // 68sy F5: the non-ACL attributes of items 2, 3 and 12-14, one case each.
    'database connection limit' => ['', 'ALTER DATABASE template1 CONNECTION LIMIT 5', "/^database\\|'template1'\\|'[^']*'\\|5\\|t\\|t$/m"],
    'database allow connections' => ['', 'ALTER DATABASE template1 ALLOW_CONNECTIONS false', "/^database\\|'template1'\\|'[^']*'\\|-1\\|f\\|t$/m"],
    'database is template' => ['', 'ALTER DATABASE template1 IS_TEMPLATE false', "/^database\\|'template1'\\|'[^']*'\\|-1\\|t\\|f$/m"],
    'database owner' => ['', 'ALTER DATABASE template1 OWNER TO r6cd_a', "/^database\\|'template1'\\|'r6cd_a'\\|/m"],
    'tablespace owner' => ['', 'ALTER TABLESPACE pg_default OWNER TO r6cd_a', "/^tablespace\\|'pg_default'\\|'r6cd_a'$/m"],
    'event trigger enabled' => [R6CD_EVENT_TRIGGER, 'ALTER EVENT TRIGGER r6cd_et DISABLE', "/^event-trigger\\|'r6cd_et'\\|'[^']*'\\|'D'\\|'public.r6cd_e\\(\\)'$/m"],
    'event trigger owner' => [R6CD_EVENT_TRIGGER.'; ALTER ROLE r6cd_a SUPERUSER', 'ALTER EVENT TRIGGER r6cd_et OWNER TO r6cd_a', "/^event-trigger\\|'r6cd_et'\\|'r6cd_a'\\|'O'\\|/m"],
    'extension version' => ['', "UPDATE pg_catalog.pg_extension SET extversion = '9.9' WHERE extname = 'plpgsql'", "/^extension\\|'plpgsql'\\|'[^']*'\\|'[^']*'\\|'9\\.9'$/m"],
    'extension owner' => ['', "UPDATE pg_catalog.pg_extension SET extowner = 'r6cd_a'::regrole WHERE extname = 'plpgsql'", "/^extension\\|'plpgsql'\\|'r6cd_a'\\|/m"],
    'extension schema' => ['', "UPDATE pg_catalog.pg_extension SET extnamespace = 'public'::regnamespace WHERE extname = 'plpgsql'", "/^extension\\|'plpgsql'\\|'[^']*'\\|'public'\\|/m"],
    'language owner' => ['', 'ALTER LANGUAGE plpgsql OWNER TO r6cd_a', "/^language\\|'plpgsql'\\|'r6cd_a'\\|t$/m"],
    'language trusted' => ['', "UPDATE pg_catalog.pg_language SET lanpltrusted = false WHERE lanname = 'plpgsql'", "/^language\\|'plpgsql'\\|'[^']*'\\|f$/m"],
    // 68sy F2: internal (constraint) triggers' tgenabled, identified by their constraint, never by generated name.
    'FK triggers disabled' => [R6CD_FK, 'ALTER TABLE public.r6cd_c DISABLE TRIGGER ALL', "/^trigger-internal\\|'r6cd_c_p_fkey on public.r6cd_c'\\|'f'\\|'public.r6cd_c'\\|\\d+\\|'[^']+'\\|'D'$/m"],
    'FK triggers replica' => [R6CD_FK, R6CD_FK_REPLICA, "/^trigger-internal\\|'r6cd_c_p_fkey on public.r6cd_c'\\|'f'\\|'public.r6cd_p'\\|\\d+\\|'[^']+'\\|'R'$/m"],
]);

it('records internal FK triggers OID-free and changes D-cat and I when they are disabled (68sy F2)', function (string $change) {
    $pdo = r6cdTx();
    $pdo->exec(R6CD_FK);
    // Non-vacuous: the FK really has internal triggers.
    expect((int) $pdo->query("SELECT count(*) FROM pg_trigger WHERE tgisinternal AND tgrelid IN ('public.r6cd_c'::regclass, 'public.r6cd_p'::regclass)")->fetchColumn())->toBe(4);
    $catText = implode("\n", r6cdLines($pdo, 'd-cat'));
    expect(substr_count($catText, "trigger-internal|'r6cd_c_p_fkey on public.r6cd_c'"))->toBe(4)
        ->and($catText)->not->toContain('RI_ConstraintTrigger');
    // I's database-size line moves with any catalog write, so I is compared without it.
    $inventory = fn () => array_values(array_filter(r6cdLines($pdo, 'i'), fn (string $l) => ! str_starts_with($l, 'database-size|')));
    $cat = r6cdHash($pdo, 'd-cat');
    $inv = $inventory();
    // Re-creating the constraint gives the triggers new OIDs and generated names: nothing changes.
    $pdo->exec('ALTER TABLE public.r6cd_c DROP CONSTRAINT r6cd_c_p_fkey');
    $pdo->exec('ALTER TABLE public.r6cd_c ADD CONSTRAINT r6cd_c_p_fkey FOREIGN KEY (p) REFERENCES public.r6cd_p (id)');
    expect(r6cdHash($pdo, 'd-cat'))->toBe($cat)->and($inventory())->toBe($inv);
    $pdo->exec($change);
    expect(r6cdHash($pdo, 'd-cat'))->not->toBe($cat)->and($inventory())->not->toBe($inv);
})->with([
    'DISABLE TRIGGER ALL' => ['ALTER TABLE public.r6cd_c DISABLE TRIGGER ALL'],
    'ENABLE REPLICA TRIGGER (internal)' => [R6CD_FK_REPLICA],
]);

it('keeps a global default ACL distinct from a schema named none, and a global setting distinct from a database or role named all (v20 N2)', function () {
    $pdo = r6cdTx();
    $pdo->exec('CREATE ROLE r6cd_n2');
    $pdo->exec('CREATE ROLE "all"');
    $pdo->exec('CREATE SCHEMA none');
    $pdo->exec('ALTER DEFAULT PRIVILEGES FOR ROLE r6cd_n2 REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC');
    $pdo->exec('ALTER DEFAULT PRIVILEGES FOR ROLE r6cd_n2 IN SCHEMA none GRANT SELECT ON TABLES TO r6cd_n2');
    $pdo->exec('ALTER ROLE ALL SET statement_timeout = \'7s\'');
    $pdo->exec('ALTER ROLE "all" SET statement_timeout = \'8s\'');
    $text = implode("\n", r6cdLines($pdo, 'd-cat'));
    expect($text)->toContain("default-acl|'role:r6cd_n2'|'no-namespace'|'f'")
        ->toContain("default-acl|'role:r6cd_n2'|'namespace:\"none\"'|'r'")
        ->toContain("db-role-setting|'all-databases'|'all-roles'|")
        ->toContain("db-role-setting|'all-databases'|'role:\"all\"'|")
        ->not->toContain("default-acl|'r6cd_n2'|'none'|")
        ->not->toContain("db-role-setting|'all'|'all'|");
});

it('records a named database setting as database: and refuses an unresolved default-ACL role (v20 N2)', function () {
    $admin = r6cdPdo();
    if ($admin === null) {
        if (getenv('R6C_DIGEST_PG_REQUIRED') === '1') {
            throw new RuntimeException('R6C_DIGEST_PG_REQUIRED=1 but no PostgreSQL 16 superuser connection is available.');
        }
        test()->markTestSkipped('needs a PostgreSQL 16 superuser connection (GitHub-hosted critical gate, or R6C_DIGEST_PG_DSN).');
    }
    $admin->exec('DROP DATABASE IF EXISTS "all"');
    $admin->exec('CREATE DATABASE "all"');
    try {
        $admin->exec('ALTER DATABASE "all" SET statement_timeout = \'9s\'');
        $pdo = r6cdTx();
        $text = implode("\n", r6cdLines($pdo, 'd-cat'));
        expect($text)->toContain("db-role-setting|'database:\"all\"'|'all-roles'|")
            ->not->toContain("db-role-setting|'all'|");
        $pdo->exec("INSERT INTO pg_catalog.pg_default_acl (oid, defaclrole, defaclnamespace, defaclobjtype, defaclacl) VALUES (999991, 999992, 0, 'r', '{}')");
        expect(fn () => r6cdLines($pdo, 'd-cat'))->toThrow(PDOException::class);
    } finally {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $admin->exec('DROP DATABASE IF EXISTS "all"');
    }
});

it('refuses an internal trigger whose constraint identity cannot be reconstructed (v20 MA02)', function () {
    $pdo = r6cdTx();
    $pdo->exec(R6CD_FK);
    $pdo->exec("UPDATE pg_catalog.pg_trigger SET tgconstraint = 0 WHERE tgisinternal AND tgrelid = 'public.r6cd_c'::regclass");
    expect(fn () => r6cdLines($pdo, 'd-cat'))->toThrow(PDOException::class)
        ->and(fn () => r6cdLines($pdo, 'i'))->toThrow(PDOException::class);
});

it('quotes legal N2 names stably (v20 N2)', function () {
    $pdo = r6cdTx();
    $pdo->exec('CREATE ROLE "r6cd n2"');
    $pdo->exec('CREATE SCHEMA "n2 schema"');
    $pdo->exec('ALTER DEFAULT PRIVILEGES FOR ROLE "r6cd n2" IN SCHEMA "n2 schema" GRANT SELECT ON TABLES TO "r6cd n2"');
    $text = implode("\n", r6cdLines($pdo, 'd-cat'));
    expect($text)->toContain('default-acl|\'role:"r6cd n2"\'|\'namespace:"n2 schema"\'|\'r\'');
});

it('keeps partition-parent internal-trigger identities reconstructable, preserves multiplicity, and omits generated names (v20 MA02)', function () {
    $pdo = r6cdTx();
    $pdo->exec('CREATE TABLE public.r6cd_pref (id int PRIMARY KEY)');
    $pdo->exec('CREATE TABLE public.r6cd_pchild (id int, pref int REFERENCES public.r6cd_pref(id)) PARTITION BY RANGE (id)');
    $pdo->exec('CREATE TABLE public.r6cd_pchild_1 PARTITION OF public.r6cd_pchild FOR VALUES FROM (0) TO (10)');
    expect((int) $pdo->query("SELECT count(*) FROM pg_trigger WHERE tgisinternal AND tgparentid <> 0 AND tgrelid = 'public.r6cd_pchild_1'::regclass")->fetchColumn())->toBe(2);
    $catText = implode("\n", r6cdLines($pdo, 'd-cat'));
    $invText = implode("\n", r6cdLines($pdo, 'i'));
    expect($catText)->not->toContain('RI_ConstraintTrigger')
        ->not->toContain("trigger-internal|'?'")
        ->and(substr_count($catText, "trigger-internal|'r6cd_pchild_pref_fkey on public.r6cd_pchild'|'f'|'public.r6cd_pchild'|"))->toBe(2)
        ->and(substr_count($catText, "trigger-internal|'r6cd_pchild_pref_fkey on public.r6cd_pchild_1'|'f'|'public.r6cd_pchild_1'|"))->toBe(2)
        ->and(substr_count($catText, "trigger-internal|'r6cd_pchild_pref_fkey on public.r6cd_pchild'|'f'|'public.r6cd_pref'|"))->toBe(2);
    expect($invText)->not->toContain('RI_ConstraintTrigger');
    $cat = r6cdHash($pdo, 'd-cat');
    $pdo->exec('ALTER TABLE public.r6cd_pchild DROP CONSTRAINT r6cd_pchild_pref_fkey');
    $pdo->exec('ALTER TABLE public.r6cd_pchild ADD CONSTRAINT r6cd_pchild_pref_fkey FOREIGN KEY (pref) REFERENCES public.r6cd_pref (id)');
    expect(r6cdHash($pdo, 'd-cat'))->toBe($cat);
});

it('gives identical D-cat and I under any session TimeZone, DateStyle, IntervalStyle and identifier quoting (68sy F1)', function () {
    $pdo = r6cdTx();
    $pdo->exec("CREATE ROLE r6cd_vu VALID UNTIL '2030-01-01 00:00:00+00'");
    $pdo->exec("CREATE TABLE public.r6cd_ts (a timestamptz DEFAULT '2030-01-01 00:00:00+00', b interval DEFAULT '1 day 02:00:00')");
    $utc = ['UTC', 'ISO, YMD', 'postgres', 'off'];
    $wita = ['Asia/Makassar', 'SQL, DMY', 'iso_8601', 'on'];
    foreach (['d-cat', 'i'] as $pack) {
        // Non-vacuous: without the pinned context the same state renders differently.
        r6cdSession($pdo, $utc);
        $rawUtc = r6cdRawLines($pdo, $pack);
        r6cdSession($pdo, $wita);
        expect(r6cdRawLines($pdo, $pack))->not->toBe($rawUtc);
        r6cdSession($pdo, $utc);
        $hashUtc = r6cdHash($pdo, $pack);
        $linesUtc = r6cdLines($pdo, $pack);
        r6cdSession($pdo, $wita);
        expect(r6cdHash($pdo, $pack))->toBe($hashUtc)->and(r6cdLines($pdo, $pack))->toBe($linesUtc);
    }
    expect(implode("\n", r6cdLines($pdo, 'd-cat')))->toContain("role|'r6cd_vu'|")->toContain("'2030-01-01 00:00:00+00'");
});

it('compares a built-in ACL with its initial privileges as a set, not by item order (68sy F6)', function () {
    $pdo = r6cdTx();
    $oid = $pdo->query("SELECT c.oid FROM pg_class c JOIN pg_init_privs i ON i.classoid = 'pg_class'::regclass AND i.objoid = c.oid AND i.objsubid = 0
        WHERE c.relnamespace = 'pg_catalog'::regnamespace AND c.relkind = 'r' AND c.relacl = i.initprivs AND array_length(i.initprivs, 1) >= 2
        ORDER BY c.relname LIMIT 1")->fetchColumn();
    expect($oid)->not->toBeFalse();
    $before = r6cdHash($pdo, 'd-cat');
    $pdo->exec("UPDATE pg_catalog.pg_class SET relacl = (SELECT array_agg(a ORDER BY o DESC) FROM unnest(relacl) WITH ORDINALITY AS u(a, o)) WHERE oid = {$oid}");
    // Non-vacuous: the array really differs from pg_init_privs now, as a set it does not.
    expect($pdo->query("SELECT c.relacl = i.initprivs FROM pg_class c JOIN pg_init_privs i ON i.objoid = c.oid AND i.classoid = 'pg_class'::regclass AND i.objsubid = 0 WHERE c.oid = {$oid}")->fetchColumn())->toBeFalse();
    expect(r6cdHash($pdo, 'd-cat'))->toBe($before);
});

it('never outputs a password, only has_password', function () {
    $pdo = r6cdTx();
    $pdo->exec("CREATE ROLE r6cd_pw LOGIN PASSWORD 'syn-secret-r6cd-1234'");
    $all = implode("\n", [...r6cdLines($pdo, 'd-cat'), ...r6cdLines($pdo, 'i')]);
    expect($all)->not->toContain('syn-secret-r6cd-1234')->not->toContain('SCRAM-SHA-256$')
        ->toContain("login|'r6cd_pw'|");
});

it('changes S when a recorded setting changes and keeps it otherwise', function () {
    $pdo = r6cdTx();
    $before = r6cdHash($pdo, 's');
    expect(r6cdHash($pdo, 's'))->toBe($before);
    expect(implode("\n", r6cdLines($pdo, 's')))->toContain("setting|'search_path'|")->not->toContain("setting|'search_path'|'pg_catalog, pg_temp'");
    $pdo->exec("SET LOCAL TimeZone = 'UTC'");
    $pdo->exec("SET LOCAL lock_timeout = '1234ms'");
    expect(r6cdHash($pdo, 's'))->not->toBe($before);
});

it('changes the inventory definition hash when a function body changes, and lists migrations by name', function () {
    $pdo = r6cdTx();
    $pdo->exec("INSERT INTO public.migrations (migration, batch) VALUES ('2099_01_01_000000_r6cd_synthetic', 1)");
    $pdo->exec('CREATE FUNCTION public.r6cd_g() RETURNS int LANGUAGE sql AS $$ SELECT 1 $$');
    $lines = implode("\n", r6cdLines($pdo, 'i'));
    expect($lines)->toContain("migration|'2099_01_01_000000_r6cd_synthetic'")->toContain("definition|function|'public.r6cd_g()'|");
    $before = r6cdHash($pdo, 'i');
    $pdo->exec('CREATE OR REPLACE FUNCTION public.r6cd_g() RETURNS int LANGUAGE sql AS $$ SELECT 2 $$');
    expect(r6cdHash($pdo, 'i'))->not->toBe($before);
});

it('produces through psql the same digest the transaction computes (R6C_DIGEST_PSQL)', function () {
    $psql = getenv('R6C_DIGEST_PSQL');
    if (! is_string($psql) || $psql === '') {
        $this->markTestSkipped('set R6C_DIGEST_PSQL to "<psql binary> <connection args>" to run the pack end to end.');
    }
    $pdo = r6cdPdo();
    expect($pdo)->not->toBeNull();
    foreach (R6cDigestPack::PACKS as $pack) {
        // D-cat and I from a client in another output context (68sy F1): the pack pins its own settings, so the digest
        // is the same. S records those settings, so it runs in the same context as the transaction.
        $pinned = in_array($pack, R6cDigestPack::PINNED_PACKS, true);
        $command = ($pinned ? 'PGTZ=Asia/Makassar PGDATESTYLE='.escapeshellarg('SQL, DMY').' ' : '')
            .'PGOPTIONS='.escapeshellarg('-c default_transaction_read_only=on'.($pinned ? ' -c IntervalStyle=iso_8601' : '')).' '.$psql
            .' -X -v ON_ERROR_STOP=1 --single-transaction -f - < '.escapeshellarg(R6cDigestPack::default()->packPath($pack));
        exec($command.' 2>&1', $out, $rc);
        expect($rc)->toBe(0);
        $output = implode('', array_map(fn ($l) => $l."\n", $out));
        $out = [];
        $pdo->exec('SET default_transaction_read_only = on');
        $pdo->exec('BEGIN TRANSACTION READ ONLY');
        $pdo->exec('SET LOCAL search_path = pg_catalog, pg_temp');
        $pdo->exec('SET LOCAL standard_conforming_strings = on');
        expect(hash('sha256', $output))->toBe(r6cdHash($pdo, $pack));
        $pdo->exec('ROLLBACK');
    }
});
