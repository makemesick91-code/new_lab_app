<?php

/*
| DMS-SPN4-READY-PILOT-1 R6-C (G6-R6C) — A10 independent verification pack
| (OD-R6-2 v20, sha256 cbb6b14a155b3ca72ada3d99bc36a319759b29dc83afc79cee488872b26c19d0).
|
| Two layers:
|  - static (always runs): the committed pack equals the rendering of its body,
|    SHA256SUMS is current, the §5.1 execution context is present, the body
|    reuses the committed PR-2 D-cat digest (never a second digest), the runtime
|    class registry is the existing RuntimePrivilegeClass registry, rule 245
|    facts, A21 facts and the pg_default_acl count are present, and the lint
|    rejects each unsafe form;
|  - real PostgreSQL 16 (GitHub-hosted critical gate via Laravel pgsql /
|    R6C_DIGEST_PG_DSN, or isolated cluster 127.0.0.1:55472): two consecutive
|    runs give the same output hash, injected ACL drift and membership drift
|    are reported, a class mismatch emits a drift row, and the D-cat hash
|    equals the digest pack hash on the same state (A10 item 5). FAC 55461 is
|    refused. Skips unless the connection is a PostgreSQL 16 superuser, unless
|    R6C_DIGEST_PG_REQUIRED=1. Synthetic names only. This suite does not claim
|    formal A10 PASS or SYN-C1 execution, and does not rehearse W2 R6-A/R1-S packs.
|
| Named DeployHarden… so the `DeployHarden` token selects it in BOTH critical
| variants; declared in config/ci_runner.php critical_gate_mandatory_suites.
*/

use App\Support\Database\RuntimeGrantPlan;
use App\Support\Database\RuntimePrivilegeClass;
use App\Support\Database\RuntimePrivilegeRegistry;

require_once __DIR__.'/../../../scripts/r6c/lib/R6cDigestPack.php';
require_once __DIR__.'/../../../scripts/r6c/lib/R6cA10Pack.php';

const R6CA10_V20 = 'cbb6b14a155b3ca72ada3d99bc36a319759b29dc83afc79cee488872b26c19d0';
const R6CA10_RUNTIME = 'r6ca10_runtime';
const R6CA10_OWNER = 'r6ca10_owner';
const R6CA10_HOST = '127.0.0.1';
const R6CA10_PORT = '55472';
const R6CA10_USER = 'r6c_eng';
const R6CA10_DB = 'r6c_pr6';
const R6CA10_PSQL = '/usr/lib/postgresql/16/bin/psql';

function r6ca10Root(): string
{
    return dirname(__DIR__, 3);
}

function r6ca10ForbiddenPort(?string $value): bool
{
    if (! is_string($value) || $value === '') {
        return false;
    }

    return preg_match('/(?:^|[^\d])55461(?:[^\d]|$)/', $value) === 1;
}

function r6ca10RefuseFac(): void
{
    if (getenv('R6C_DIGEST_PG_REQUIRED') === '1') {
        throw new RuntimeException('A10 live tests refuse FAC port 55461.');
    }
    test()->markTestSkipped('A10 live tests refuse FAC port 55461.');
}

function r6ca10Pdo(): ?PDO
{
    $dsn = getenv('R6C_DIGEST_PG_DSN');
    $user = getenv('R6C_DIGEST_PG_USER') ?: null;
    $password = getenv('R6C_DIGEST_PG_PASSWORD') ?: null;
    $host = R6CA10_HOST;
    $port = R6CA10_PORT;
    $db = R6CA10_DB;
    if (r6ca10ForbiddenPort(is_string($dsn) ? $dsn : '') || r6ca10ForbiddenPort((string) getenv('PGPORT')) || r6ca10ForbiddenPort((string) getenv('DB_PORT'))) {
        r6ca10RefuseFac();
    }
    if (! is_string($dsn) || $dsn === '') {
        $c = config('database.connections.pgsql');
        if (config('database.default') === 'pgsql' && is_array($c)) {
            $host = (string) ($c['host'] ?? '');
            $port = (string) ($c['port'] ?? 5432);
            $db = (string) ($c['database'] ?? '');
            if (r6ca10ForbiddenPort($port) || r6ca10ForbiddenPort($host)) {
                r6ca10RefuseFac();
            }
            $dsn = 'pgsql:'.($host !== '' ? 'host='.$host.';' : '').'port='.$port.';dbname='.$db;
            $user = (string) ($c['username'] ?? '');
            $password = (string) ($c['password'] ?? '');
        } else {
            $dsn = 'pgsql:host='.R6CA10_HOST.';port='.R6CA10_PORT.';dbname='.R6CA10_DB;
            $user = R6CA10_USER;
            $host = R6CA10_HOST;
            $port = R6CA10_PORT;
            $db = R6CA10_DB;
        }
    } else {
        if (preg_match('/host=([^;]+)/', $dsn, $m) === 1) {
            $host = $m[1];
        }
        if (preg_match('/port=([^;]+)/', $dsn, $m) === 1) {
            $port = $m[1];
        }
        if (preg_match('/dbname=([^;]+)/', $dsn, $m) === 1) {
            $db = $m[1];
        }
        $user = $user ?: R6CA10_USER;
    }
    try {
        $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $row = $pdo->query("select current_setting('server_version_num')::int as v, (select rolsuper from pg_roles where rolname = session_user) as s, inet_server_port() as p, current_database() as d, session_user as u")->fetch(PDO::FETCH_ASSOC);
        if ((int) $row['v'] < 160000 || (int) $row['v'] >= 170000 || ! $row['s']) {
            return null;
        }
        if ((int) $row['p'] === 55461) {
            r6ca10RefuseFac();
        }
        $GLOBALS['r6ca10Conn'] = [
            'host' => $host !== '' ? $host : R6CA10_HOST,
            'port' => (string) $row['p'],
            'db' => (string) $row['d'],
            'user' => (string) ($user ?: $row['u']),
            'password' => $password,
        ];

        return $pdo;
    } catch (RuntimeException $e) {
        throw $e;
    } catch (Throwable) {
        return null;
    }
}

/** A PostgreSQL 16 superuser connection inside a transaction that the test rolls back, or a skip. */
function r6ca10Tx(): PDO
{
    $pdo = r6ca10Pdo();
    if ($pdo === null) {
        if (getenv('R6C_DIGEST_PG_REQUIRED') === '1') {
            throw new RuntimeException('R6C_DIGEST_PG_REQUIRED=1 but no PostgreSQL 16 superuser connection is available.');
        }
        test()->markTestSkipped('needs a PostgreSQL 16 superuser connection (GitHub-hosted critical gate, R6C_DIGEST_PG_DSN, or 127.0.0.1:55472).');
    }
    $pdo->beginTransaction();
    $pdo->exec('SET LOCAL search_path = pg_catalog, pg_temp');
    $pdo->exec('SET LOCAL standard_conforming_strings = on');
    $pdo->exec("SELECT pg_catalog.set_config('r6c.runtime_role', '".R6CA10_RUNTIME."', true)");
    $pdo->exec("SELECT pg_catalog.set_config('r6c.owner_role', '".R6CA10_OWNER."', true)");
    $pdo->exec("SELECT pg_catalog.set_config('r6c.bootstrap_role', (SELECT session_user), true)");
    $GLOBALS['r6ca10Open'] = $pdo;

    return $pdo;
}

function r6ca10Pin(PDO $pdo): void
{
    foreach (R6cDigestPack::hashContext() as $statement) {
        $pdo->exec($statement);
    }
}

/** @return list<string> */
function r6ca10Lines(PDO $pdo): array
{
    r6ca10Pin($pdo);
    $sql = 'SELECT d.line FROM ('.R6cA10Pack::default()->body().') AS d ORDER BY d.line COLLATE pg_catalog."C"';

    return $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
}

function r6ca10OutputHash(PDO $pdo): string
{
    return hash('sha256', implode('', array_map(fn ($l) => $l."\n", r6ca10Lines($pdo))));
}

function r6ca10DcatHashFromPack(PDO $pdo): string
{
    foreach (r6ca10Lines($pdo) as $line) {
        if (str_starts_with($line, 'd-cat-hash|')) {
            return substr($line, strlen('d-cat-hash|'));
        }
    }

    throw new RuntimeException('A10 pack output has no d-cat-hash line.');
}

function r6ca10DigestPackHash(PDO $pdo): string
{
    r6ca10Pin($pdo);

    return (string) $pdo->query(R6cDigestPack::hashQuery(R6cDigestPack::default()->body('d-cat')))->fetchColumn();
}

/** Synthetic roles on the isolated cluster; existing migrated tables stay in the transaction. */
function r6ca10SyntheticRoles(PDO $pdo): void
{
    $pdo->exec('DROP ROLE IF EXISTS '.R6CA10_RUNTIME);
    $pdo->exec('DROP ROLE IF EXISTS '.R6CA10_OWNER);
    $pdo->exec('CREATE ROLE '.R6CA10_OWNER.' NOLOGIN');
    $pdo->exec('CREATE ROLE '.R6CA10_RUNTIME.' LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS');
    $pdo->exec('GRANT pg_read_all_stats TO '.R6CA10_RUNTIME.' WITH INHERIT TRUE, ADMIN FALSE');
    $pdo->exec('GRANT pg_read_all_settings TO '.R6CA10_RUNTIME.' WITH INHERIT TRUE, ADMIN FALSE');
}

afterEach(function () {
    $pdo = $GLOBALS['r6ca10Open'] ?? null;
    $GLOBALS['r6ca10Open'] = null;
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
});

// ---------------------------------------------------------------- static layer

it('cites OD-R6-2 v20 and the successor hash', function () {
    $test = file_get_contents(__FILE__);
    $lib = file_get_contents(r6ca10Root().'/scripts/r6c/lib/R6cA10Pack.php');
    $cli = file_get_contents(r6ca10Root().'/scripts/r6c/a10-pack.php');
    foreach ([$test, $lib, $cli] as $text) {
        expect($text)->toContain('OD-R6-2 v20')->toContain(R6CA10_V20);
    }
});

it('registers this suite and preserves the existing R6-C suites', function () {
    $suites = config('ci_runner.critical_gate_mandatory_suites');
    expect($suites)->toContain('tests/Feature/Deploy/DeployHardenR6cA10PackTest.php')
        ->toContain('tests/Feature/Deploy/DeployHardenR6cSnapshotTest.php')
        ->toContain('tests/Feature/Deploy/DeployHardenR6cLintLTest.php')
        ->toContain('tests/Feature/Deploy/DeployHardenR6cDigestPackTest.php')
        ->toContain('tests/Feature/Deploy/DeployHardenR6cHostScriptsTest.php');
});

it('keeps the committed pack equal to the rendering of its body and SHA256SUMS current', function () {
    expect(R6cA10Pack::default()->check())->toBe([]);
    $sums = file_get_contents(r6ca10Root().'/scripts/r6c/a10/SHA256SUMS');
    expect($sums)->toBe(R6cA10Pack::renderSums(R6cA10Pack::default()->sums()));
    expect($sums)->toContain('a10.body.sql')->toContain('a10.pack.sql');
});

it('reports a hand-edited pack and a stale SHA256SUMS', function () {
    $dir = tempArtifactDir('r6ca10-');
    foreach (glob(r6ca10Root().'/scripts/r6c/a10/*') as $file) {
        copy($file, $dir.'/'.basename($file));
    }
    $packs = new R6cA10Pack($dir);
    expect($packs->check())->toBe([]);
    file_put_contents($dir.'/a10.pack.sql', str_replace('SET LOCAL standard_conforming_strings = on;', '', file_get_contents($dir.'/a10.pack.sql')));
    $findings = $packs->check();
    expect($findings)->toContain('a10: a10.pack.sql differs from the rendering of a10.body.sql')
        ->and($findings)->toContain('SHA256SUMS is not current');
});

it('passes --check on the committed pack', function () {
    $php = PHP_BINARY;
    $script = r6ca10Root().'/scripts/r6c/a10-pack.php';
    exec(escapeshellarg($php).' '.escapeshellarg($script).' --check 2>&1', $out, $rc);
    expect($rc)->toBe(0);
    expect(implode("\n", $out))->toContain('R6C A10 PACK: PASS');
});

it('opens the pack with the §5.1 execution context in order', function () {
    $rendered = R6cA10Pack::render(R6cA10Pack::default()->body());
    $statements = array_values(array_filter(
        explode("\n", $rendered),
        fn (string $l) => $l !== '' && ! str_starts_with($l, '--') && ! str_starts_with($l, '\\'),
    ));
    expect($statements[0])->toBe('SET LOCAL search_path = pg_catalog, pg_temp;')
        ->and($statements[1])->toBe('SET LOCAL standard_conforming_strings = on;')
        ->and($statements[2])->toBe('DO $r6c_context$');
    expect($rendered)->toContain("current_setting('transaction_read_only') OPERATOR(pg_catalog.<>) 'on'")
        ->toContain('r.rolsuper FROM pg_catalog.pg_roles AS r WHERE r.rolname OPERATOR(pg_catalog.=) SESSION_USER')
        ->toContain(') AS d ORDER BY d.line COLLATE pg_catalog."C";')
        ->toContain('\set QUIET on')->toContain('\pset tuples_only on')->toContain('\pset format unaligned')
        ->toContain("SET LOCAL client_encoding = 'UTF8';");
    foreach (R6cDigestPack::hashContext() as $statement) {
        expect($rendered)->toContain($statement);
    }
    expect($rendered)->toContain('<pg16 bin>/psql')
        ->toContain("PGOPTIONS='-c default_transaction_read_only=on'")
        ->not->toContain('{{RUNTIME}}')
        ->not->toContain('{{OWNER}}')
        ->not->toContain('{{BOOTSTRAP}}')
        ->not->toContain('{{APP_DB}}');
});

it('is a read-only SQL pack with no application code and no unbound placeholders', function () {
    $pack = R6cA10Pack::default()->pack();
    $body = R6cA10Pack::default()->body();
    expect($pack)->not->toContain('<?php')->not->toContain('Illuminate\\')
        ->and($body)->not->toContain('<?php')
        ->and($pack)->not->toContain('{{')
        ->and($body)->not->toContain('{{');
    expect(R6cA10Pack::lintBody($body))->toBe([]);
});

it('reuses the committed PR-2 D-cat body and hash method', function () {
    $dcat = R6cDigestPack::default()->body('d-cat');
    $body = R6cA10Pack::default()->body();
    expect($body)->toContain(rtrim($dcat, "\n"));
    expect($body)->toContain('d-cat-hash|');
    expect(R6cA10Pack::dcatHashQuery())->toBe(R6cDigestPack::hashQuery($dcat));
    expect(substr_count($body, rtrim($dcat, "\n")))->toBe(1);
});

it('checks the runtime class registry with the four has_*_privilege functions', function () {
    $body = R6cA10Pack::default()->body();
    expect($body)->toContain('pg_catalog.has_table_privilege(')
        ->toContain('pg_catalog.has_column_privilege(')
        ->toContain('pg_catalog.has_sequence_privilege(')
        ->toContain('pg_catalog.has_function_privilege(')
        ->toContain('drift|table|')
        ->toContain('drift|col|')
        ->toContain('drift|seq|')
        ->toContain('drift|fn|');
    [$entries] = (new RuntimePrivilegeRegistry)->expected();
    expect($entries)->not->toBe([]);
    foreach ($entries as $table => $entry) {
        expect($body)->toContain("'".$table."'");
        $class = $entry['class'];
        expect(RuntimePrivilegeClass::CLASSES)->toContain($class);
        expect($body)->toContain("'".$class."'");
        foreach (RuntimeGrantPlan::TABLE_PRIVILEGES[$class] as $privilege) {
            expect($body)->toContain("'".$privilege."'");
        }
        foreach ($entry['columns'] as $column) {
            expect($body)->toContain("'".$column."'");
        }
    }
    foreach (RuntimePrivilegeClass::CLASSES as $class) {
        expect($body)->toContain($class);
    }
});

it('records the rule 245 facts A10 lists', function () {
    $body = R6cA10Pack::default()->body();
    foreach ([
        'rule245|runtime-owned|',
        'rule245|runtime-member-of-owner|',
        'rule245|append-only-write|',
        'rule245|guard-trigger|',
        'rule245|elevated-role|',
        'rule245|database-owner|',
    ] as $tag) {
        expect($body)->toContain($tag);
    }
    $triggers = (array) config('runtime_privilege_classes.guard_triggers', []);
    expect($triggers)->not->toBe([]);
    foreach ($triggers as $definition) {
        expect($definition)->toBeString();
        preg_match('/CREATE TRIGGER ([a-z0-9_]+)/', $definition, $m);
        expect($body)->toContain("'".$m[1]."'");
    }
});

it('records the A21 facts A10 confirms', function () {
    $body = R6cA10Pack::default()->body();
    foreach ([
        'a21|membership|pg_read_all_stats|',
        'a21|membership|pg_read_all_settings|',
        'a21|guard-search-path|',
        'a21|other-db-public-connect|',
        'a21|other-db-public-temp|',
        'a21|pg-stat-statements-schema|',
        'a21|pg-stat-statements-member|',
    ] as $tag) {
        expect($body)->toContain($tag);
    }
    foreach (array_keys((array) config('runtime_privilege_classes.guard_functions', [])) as $function) {
        expect($body)->toContain("'".$function."'");
    }
});

it('counts pg_default_acl rows', function () {
    expect(R6cA10Pack::default()->body())->toContain('default-acl-count|')
        ->toContain('pg_catalog.pg_default_acl');
});

it('lints the committed body clean and rejects each unsafe form', function (string $body, string $finding) {
    expect(implode("\n", R6cA10Pack::lintBody($body)))->toContain($finding);
})->with([
    'bare operator' => ["SELECT pg_catalog.format('%s', c.relname) AS line FROM pg_catalog.pg_class AS c WHERE c.relkind = 'r'", 'unqualified operator ='],
    'unqualified function' => ["SELECT format('%s', 1) AS line", 'function format() is not pg_catalog-qualified'],
    'unqualified relation' => ['SELECT c.relname AS line FROM pg_class AS c', 'relation pg_class is not pg_catalog-qualified'],
    'write word' => ['SELECT 1 AS line FROM pg_catalog.pg_class AS c WHERE false UNION ALL SELECT 2 FROM (UPDATE x SET y OPERATOR(pg_catalog.=) 1) AS u', 'the word UPDATE'],
    'not a select' => ['DELETE FROM pg_catalog.pg_class', 'not a single SELECT'],
]);

it('does not embed production role names', function () {
    $text = R6cA10Pack::default()->pack().R6cA10Pack::default()->body();
    expect($text)->not->toContain('DB_USERNAME')
        ->toContain("current_setting('r6c.runtime_role'")
        ->toContain("current_setting('r6c.owner_role'");
});

it('does not hard-refuse CI PostgreSQL 5432 and still refuses FAC 55461', function () {
    expect(r6ca10ForbiddenPort('pgsql:host=127.0.0.1;port=5432;dbname=testing'))->toBeFalse()
        ->and(r6ca10ForbiddenPort('pgsql:host=127.0.0.1;port=55461;dbname=r6c_pr6'))->toBeTrue()
        ->and(r6ca10ForbiddenPort('pgsql:host=127.0.0.1;port=55472;dbname=r6c_pr6'))->toBeFalse();
    $src = file_get_contents(__FILE__);
    expect($src)->toContain("config('database.connections.pgsql')")
        ->and($src)->toContain("config('database.default') === 'pgsql'");
});

// ---------------------------------------------------------------- real PostgreSQL 16 layer

it('gives the same output hash on two consecutive runs', function () {
    $pdo = r6ca10Tx();
    r6ca10SyntheticRoles($pdo);
    $first = r6ca10OutputHash($pdo);
    $second = r6ca10OutputHash($pdo);
    expect($first)->toMatch('/^[0-9a-f]{64}$/')->toBe($second);
    expect(r6ca10Lines($pdo))->not->toBe([]);
});

it('reports injected ACL drift', function () {
    $pdo = r6ca10Tx();
    r6ca10SyntheticRoles($pdo);
    $before = r6ca10OutputHash($pdo);
    $beforeText = implode("\n", r6ca10Lines($pdo));
    $pdo->exec('GRANT UPDATE ON TABLE public.sys_audit_logs TO '.R6CA10_RUNTIME);
    $afterText = implode("\n", r6ca10Lines($pdo));
    expect(r6ca10OutputHash($pdo))->not->toBe($before);
    expect($afterText)->not->toBe($beforeText);
    expect($afterText)->toMatch('/rule245\|append-only-write\|sys_audit_logs\|UPDATE\|(1|t|true)/');
});

it('emits a class drift row when a runtime table privilege disagrees with the class grant plan', function () {
    $pdo = r6ca10Tx();
    r6ca10SyntheticRoles($pdo);
    $beforeText = implode("\n", r6ca10Lines($pdo));
    expect($beforeText)->not->toMatch('/^drift\|table\|sys_audit_logs\|UPDATE\|/m');
    $pdo->exec('GRANT UPDATE ON TABLE public.sys_audit_logs TO '.R6CA10_RUNTIME);
    $afterText = implode("\n", r6ca10Lines($pdo));
    expect($afterText)->toMatch('/^drift\|table\|sys_audit_logs\|UPDATE\|expected\|(f|false)\|actual\|(t|true)$/m');
});

it('reports injected membership drift', function () {
    $pdo = r6ca10Tx();
    r6ca10SyntheticRoles($pdo);
    $beforeText = implode("\n", r6ca10Lines($pdo));
    expect($beforeText)->toMatch('/rule245\|runtime-member-of-owner\|(f|false)/');
    $pdo->exec('GRANT '.R6CA10_OWNER.' TO '.R6CA10_RUNTIME);
    $afterText = implode("\n", r6ca10Lines($pdo));
    expect($afterText)->toMatch('/rule245\|runtime-member-of-owner\|(t|true)/')
        ->and($afterText)->not->toBe($beforeText);
});

it('equals the digest pack D-cat hash on the same state (A10 item 5)', function () {
    $pdo = r6ca10Tx();
    r6ca10SyntheticRoles($pdo);
    $digest = r6ca10DigestPackHash($pdo);
    expect($digest)->toMatch('/^[0-9a-f]{64}$/');
    expect(r6ca10DcatHashFromPack($pdo))->toBe($digest);
    $pdo->exec('CREATE TABLE public.r6ca10_d (id int)');
    expect(r6ca10DcatHashFromPack($pdo))->toBe(r6ca10DigestPackHash($pdo))
        ->and(r6ca10DigestPackHash($pdo))->not->toBe($digest);
});

it('runs read-only as the superuser and refuses otherwise', function () {
    $pdo = r6ca10Tx();
    preg_match('/DO \$r6c_context\$.*?\$r6c_context\$;/s', R6cA10Pack::render('SELECT 1 AS line'), $m);
    $pdo->exec('SAVEPOINT r6ca10_ro');
    expect(fn () => $pdo->exec($m[0]))->toThrow(PDOException::class, 'is not read-only');
    $pdo->exec('ROLLBACK TO SAVEPOINT r6ca10_ro');
    $pdo->exec('DROP ROLE IF EXISTS r6ca10_plain');
    $pdo->exec('CREATE ROLE r6ca10_plain');
    $pdo->exec('SET LOCAL SESSION AUTHORIZATION r6ca10_plain');
    $pdo->exec('SAVEPOINT r6ca10_su');
    expect(fn () => $pdo->exec(str_replace("pg_catalog.current_setting('transaction_read_only') OPERATOR(pg_catalog.<>) 'on'", 'false', $m[0])))
        ->toThrow(PDOException::class, 'is not a superuser');
});

it('records class privileges, rule 245 facts, A21 facts and the default-ACL count', function () {
    $pdo = r6ca10Tx();
    r6ca10SyntheticRoles($pdo);
    $text = implode("\n", r6ca10Lines($pdo));
    expect($text)->toContain('rule245|runtime-owned|0')
        ->toMatch('/rule245\|runtime-member-of-owner\|(f|false)/')
        ->toContain('a21|membership|pg_read_all_stats|')
        ->toContain('a21|membership|pg_read_all_settings|')
        ->toContain('default-acl-count|');
    expect($text)->toMatch('/^d-cat-hash\|[0-9a-f]{64}$/m');
    expect($text)->toMatch('/^default-acl-count\|\d+$/m');
    expect($text)->toContain('class-table|');
});

it('produces through pg16 psql the same output hash the transaction computes', function () {
    $pdo = r6ca10Pdo();
    if ($pdo === null) {
        if (getenv('R6C_DIGEST_PG_REQUIRED') === '1') {
            throw new RuntimeException('R6C_DIGEST_PG_REQUIRED=1 but no PostgreSQL 16 superuser connection is available.');
        }
        test()->markTestSkipped('needs a PostgreSQL 16 superuser connection (GitHub-hosted critical gate, R6C_DIGEST_PG_DSN, or 127.0.0.1:55472).');
    }
    $pdo->exec('DROP ROLE IF EXISTS '.R6CA10_RUNTIME);
    $pdo->exec('DROP ROLE IF EXISTS '.R6CA10_OWNER);
    r6ca10SyntheticRoles($pdo);
    try {
        $pdo->beginTransaction();
        $GLOBALS['r6ca10Open'] = $pdo;
        $pdo->exec("SELECT pg_catalog.set_config('r6c.runtime_role', '".R6CA10_RUNTIME."', true)");
        $pdo->exec("SELECT pg_catalog.set_config('r6c.owner_role', '".R6CA10_OWNER."', true)");
        $pdo->exec("SELECT pg_catalog.set_config('r6c.bootstrap_role', (SELECT session_user), true)");
        $expected = r6ca10OutputHash($pdo);
        $pdo->rollBack();
        $GLOBALS['r6ca10Open'] = null;

        $pack = R6cA10Pack::default()->packPath();
        $conn = $GLOBALS['r6ca10Conn'] ?? [
            'host' => R6CA10_HOST,
            'port' => R6CA10_PORT,
            'db' => R6CA10_DB,
            'user' => R6CA10_USER,
            'password' => null,
        ];
        if (is_string($conn['password'] ?? null) && $conn['password'] !== '') {
            putenv('PGPASSWORD='.$conn['password']);
        }
        $command = 'PGOPTIONS='.escapeshellarg('-c default_transaction_read_only=on -c r6c.runtime_role='.R6CA10_RUNTIME.' -c r6c.owner_role='.R6CA10_OWNER).' '
            .escapeshellarg(R6CA10_PSQL)
            .' -h '.escapeshellarg((string) $conn['host']).' -p '.escapeshellarg((string) $conn['port'])
            .' -U '.escapeshellarg((string) $conn['user']).' -d '.escapeshellarg((string) $conn['db'])
            .' -X -v ON_ERROR_STOP=1 --single-transaction'
            .' -f '.escapeshellarg($pack);
        exec($command.' 2>&1', $out, $rc);
        expect($rc)->toBe(0);
        $output = implode('', array_map(fn ($l) => $l."\n", $out));
        expect(hash('sha256', $output))->toBe($expected);
    } finally {
        $pdo->exec('DROP ROLE IF EXISTS '.R6CA10_RUNTIME);
        $pdo->exec('DROP ROLE IF EXISTS '.R6CA10_OWNER);
    }
});
