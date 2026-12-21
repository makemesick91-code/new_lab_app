<?php

/*
| DMS-SPN4-READY-PILOT-1 R6-C (G6-R6C) — pinned D-cat assertion bodies and T2
| guards (OD-R6-2 v20 §6.2 items 3 and 5, §6.4, §6.5 row 4, A10 item 5).
| Effective successor sha256
| cbb6b14a155b3ca72ada3d99bc36a319759b29dc83afc79cee488872b26c19d0.
|
| Static: templates instantiate from the committed D-cat body; SHA256SUMS is
| current; the reconstructed bodies embed that body unchanged; T2 guards do
| not call set_config. Live PostgreSQL runs on a PostgreSQL 16 superuser:
| the Laravel pgsql connection and/or R6C_DIGEST_PG_DSN (GitHub-hosted
| critical gate on 5432), or the isolated cluster 127.0.0.1:55472 as r6c_eng
| against database r6c_pr3 when that cluster is present. FAC port 55461 is
| refused. Skip unless a usable superuser is available, unless
| R6C_DIGEST_PG_REQUIRED=1. Synthetic names only.
|
| Named DeployHarden… so the `DeployHarden` token selects it in BOTH critical
| variants; declared in config/ci_runner.php critical_gate_mandatory_suites.
*/

require_once __DIR__.'/../../../scripts/r6c/lib/R6cAssertionBodies.php';
require_once __DIR__.'/../../../scripts/r6c/lib/R6cDigestPack.php';

const R6CA_PRE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const R6CA_POST = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
const R6CA_OD_HASH = 'cbb6b14a155b3ca72ada3d99bc36a319759b29dc83afc79cee488872b26c19d0';

function r6caRefuseForbiddenPorts(): void
{
    foreach (['R6C_DIGEST_PG_DSN', 'R6C_PR3_PG_DSN'] as $key) {
        $value = getenv($key);
        if (is_string($value) && str_contains($value, '55461')) {
            throw new RuntimeException('PR-3 live tests refuse FAC port 55461.');
        }
    }
    if (config('database.default') === 'pgsql') {
        $c = config('database.connections.pgsql');
        if (is_array($c) && (string) ($c['port'] ?? '') === '55461') {
            throw new RuntimeException('PR-3 live tests refuse FAC port 55461.');
        }
    }
}

function r6caPg16Superuser(PDO $pdo): bool
{
    $row = $pdo->query("select current_setting('server_version_num')::int as v, (select rolsuper from pg_catalog.pg_roles where rolname = session_user) as s, inet_server_port() as p")->fetch(PDO::FETCH_ASSOC);
    if ((int) $row['p'] === 55461) {
        throw new RuntimeException('PR-3 live tests refuse FAC port 55461.');
    }

    return (int) $row['v'] >= 160000 && (int) $row['v'] < 170000 && (bool) $row['s'];
}

function r6caPdo(): ?PDO
{
    r6caRefuseForbiddenPorts();
    $dsn = getenv('R6C_DIGEST_PG_DSN');
    $user = getenv('R6C_DIGEST_PG_USER') ?: null;
    $password = getenv('R6C_DIGEST_PG_PASSWORD') ?: null;
    if (! is_string($dsn) || $dsn === '') {
        $c = config('database.connections.pgsql');
        if (config('database.default') === 'pgsql' && is_array($c)) {
            $host = (string) ($c['host'] ?? '');
            $dsn = 'pgsql:'.($host !== '' ? 'host='.$host.';' : '').'port='.($c['port'] ?? 5432).';dbname='.($c['database'] ?? '');
            $user = (string) ($c['username'] ?? '');
            $password = (string) ($c['password'] ?? '');
        }
    }
    if (is_string($dsn) && $dsn !== '') {
        try {
            $pdo = new PDO($dsn, $user, $password ?? (getenv('R6C_DIGEST_PG_PASSWORD') ?: null), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            if (r6caPg16Superuser($pdo)) {
                return $pdo;
            }
        } catch (RuntimeException $e) {
            throw $e;
        } catch (Throwable) {
            // Fall through to the isolated cluster when the CI/DSN path is absent.
        }
    }

    try {
        $admin = new PDO('pgsql:host=127.0.0.1;port=55472;dbname=postgres', 'r6c_eng', null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $row = $admin->query("select current_setting('server_version_num')::int as v, (select rolsuper from pg_catalog.pg_roles where rolname = session_user) as s, inet_server_port() as p")->fetch(PDO::FETCH_ASSOC);
        if ((int) $row['p'] === 55461) {
            throw new RuntimeException('PR-3 live tests refuse FAC port 55461.');
        }
        if ((int) $row['v'] < 160000 || (int) $row['v'] >= 170000 || ! $row['s'] || (int) $row['p'] !== 55472) {
            return null;
        }
        $exists = $admin->query("select 1 from pg_catalog.pg_database where datname = 'r6c_pr3'")->fetchColumn();
        if ($exists === false) {
            $admin->exec('CREATE DATABASE r6c_pr3');
        }
        $pdo = new PDO('pgsql:host=127.0.0.1;port=55472;dbname=r6c_pr3', 'r6c_eng', null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        if ((int) $pdo->query('select inet_server_port()')->fetchColumn() === 55461) {
            throw new RuntimeException('PR-3 live tests refuse FAC port 55461.');
        }
        if ((int) $pdo->query('select inet_server_port()')->fetchColumn() !== 55472) {
            return null;
        }

        return $pdo;
    } catch (RuntimeException $e) {
        throw $e;
    } catch (Throwable) {
        return null;
    }
}

function r6caTx(): PDO
{
    $pdo = r6caPdo();
    if ($pdo === null) {
        if (getenv('R6C_DIGEST_PG_REQUIRED') === '1') {
            throw new RuntimeException('R6C_DIGEST_PG_REQUIRED=1 but no PostgreSQL 16 superuser connection is available.');
        }
        test()->markTestSkipped('needs a PostgreSQL 16 superuser connection (GitHub-hosted critical gate, R6C_DIGEST_PG_DSN, or isolated 127.0.0.1:55472).');
    }
    $pdo->beginTransaction();
    $pdo->exec('SET LOCAL search_path = pg_catalog, pg_temp');
    $pdo->exec('SET LOCAL standard_conforming_strings = on');
    $pdo->exec('CREATE TABLE IF NOT EXISTS public.migrations (id serial PRIMARY KEY, migration varchar(255) NOT NULL, batch integer NOT NULL)');

    return $pdo;
}

it('cites OD-R6-2 v20 and the effective successor hash', function () {
    $files = [
        __FILE__,
        base_path('scripts/r6c/lib/R6cAssertionBodies.php'),
        base_path('scripts/r6c/lib/R6cLintL.php'),
        base_path('scripts/r6c/assertion-bodies.php'),
    ];
    foreach ($files as $file) {
        $text = (string) file_get_contents($file);
        expect($text)->toContain('OD-R6-2 v20')->toContain(R6CA_OD_HASH);
    }
});

it('covers the complete save/pin/query/restore/assert sequence in the body hash', function () {
    $body = R6cAssertionBodies::precondition(R6CA_PRE);
    $full = hash('sha256', $body);
    $withoutRestore = preg_replace("/pg_catalog\\.set_config\\('TimeZone', v_timezone, true\\)/", "pg_catalog.set_config('TimeZone', 'UTC', true)", $body, 1);
    $withoutQuery = str_replace(rtrim(R6cDigestPack::default()->body('d-cat'), "\n"), 'SELECT 1 AS line', $body);
    expect($withoutRestore)->not->toBe($body)
        ->and(hash('sha256', (string) $withoutRestore))->not->toBe($full)
        ->and(hash('sha256', $withoutQuery))->not->toBe($full)
        ->and($body)->toContain("pg_catalog.current_setting('TimeZone')")
        ->and($body)->toContain("pg_catalog.set_config('TimeZone', 'UTC', true)")
        ->and($body)->toContain('r6c d-cat assertion restore failed');
});

it('uses the CI pgsql service for live proofs and still refuses FAC port 55461', function () {
    $pdoFn = new ReflectionFunction('r6caPdo');
    $refuseFn = new ReflectionFunction('r6caRefuseForbiddenPorts');
    $lines = file(__FILE__);
    $pdoSource = implode('', array_slice($lines, $pdoFn->getStartLine() - 1, $pdoFn->getEndLine() - $pdoFn->getStartLine() + 1));
    $refuseSource = implode('', array_slice($lines, $refuseFn->getStartLine() - 1, $refuseFn->getEndLine() - $refuseFn->getStartLine() + 1));

    expect($pdoSource)->toContain("config('database.connections.pgsql')")
        ->toContain('R6C_DIGEST_PG_DSN')
        ->toContain("port='.(\$c['port'] ?? 5432)")
        ->toContain('127.0.0.1;port=55472')
        ->toContain('dbname=r6c_pr3')
        ->toContain('r6c_eng')
        ->not->toContain('refuse any port other than 55472');
    expect($refuseSource)->toContain('55461')
        ->not->toContain('5432');

    $previousDigest = getenv('R6C_DIGEST_PG_DSN');
    $previousPr3 = getenv('R6C_PR3_PG_DSN');
    try {
        putenv('R6C_PR3_PG_DSN');
        putenv('R6C_DIGEST_PG_DSN=pgsql:host=127.0.0.1;port=5432;dbname=testing');
        r6caRefuseForbiddenPorts();

        putenv('R6C_DIGEST_PG_DSN=pgsql:host=127.0.0.1;port=55461;dbname=testing');
        expect(fn () => r6caRefuseForbiddenPorts())->toThrow(RuntimeException::class);
    } finally {
        if ($previousDigest === false) {
            putenv('R6C_DIGEST_PG_DSN');
        } else {
            putenv('R6C_DIGEST_PG_DSN='.$previousDigest);
        }
        if ($previousPr3 === false) {
            putenv('R6C_PR3_PG_DSN');
        } else {
            putenv('R6C_PR3_PG_DSN='.$previousPr3);
        }
    }
});

it('keeps committed templates, SHA256SUMS and --check current', function () {
    expect(R6cAssertionBodies::check())->toBe([]);
    $cli = escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('scripts/r6c/assertion-bodies.php')).' --check';
    exec($cli.' 2>&1', $out, $code);
    expect($code)->toBe(0)->and(implode("\n", $out))->toContain('R6C ASSERTION BODIES: PASS');
});

it('embeds the committed D-cat body unchanged and pins the seven parameters', function () {
    $body = rtrim(R6cDigestPack::default()->body('d-cat'), "\n");
    $pre = R6cAssertionBodies::precondition(R6CA_PRE);
    $post = R6cAssertionBodies::postcondition(R6CA_POST);
    expect($pre)->toContain($body)
        ->and($post)->toContain($body)
        ->and($pre)->toContain(R6cDigestPack::hashQuery(R6cDigestPack::default()->body('d-cat')))
        ->and($pre)->toContain(R6CA_PRE)
        ->and($post)->toContain(R6CA_POST)
        ->and($post)->toContain('r6c d-cat postcondition failed')
        ->and($pre)->toContain('r6c d-cat precondition failed');
    foreach (R6cAssertionBodies::PINNED as $name => $value) {
        expect($pre)->toContain("pg_catalog.set_config('{$name}', '{$value}', true)")
            ->and($post)->toContain("pg_catalog.set_config('{$name}', '{$value}', true)");
    }
    expect(preg_match('/[^\x0A\x20-\x7E]/', $pre.$post))->toBe(0);
});

it('instantiates a T2 guard for one role without set_config', function () {
    $guard = R6cAssertionBodies::t2Guard('syn_owner');
    expect($guard)->toContain("'syn_owner'")
        ->and($guard)->toContain('pg_catalog.pg_shdepend')
        ->and($guard)->toContain('pg_catalog.pg_auth_members')
        ->and($guard)->not->toContain('set_config')
        ->and(fn () => R6cAssertionBodies::t2Guard('Syn-Owner'))->toThrow(InvalidArgumentException::class);
});

it('refuses a non-hex expected hash', function () {
    expect(fn () => R6cAssertionBodies::precondition('not-a-hash'))->toThrow(InvalidArgumentException::class);
});

it('computes the same D-cat hash as the digest pack and restores the seven parameters', function () {
    $pdo = r6caTx();
    try {
        $pdo->exec("SET LOCAL TimeZone = 'Pacific/Honolulu'");
        $pdo->exec("SET LOCAL DateStyle = 'SQL, DMY'");
        $pdo->exec("SET LOCAL IntervalStyle = 'sql_standard'");
        $pdo->exec('SET LOCAL extra_float_digits = 0');
        $pdo->exec("SET LOCAL bytea_output = 'escape'");
        $pdo->exec('SET LOCAL quote_all_identifiers = on');
        foreach (R6cDigestPack::hashContext() as $statement) {
            $pdo->exec($statement);
        }
        $packHash = (string) $pdo->query(R6cDigestPack::hashQuery(R6cDigestPack::default()->body('d-cat')))->fetchColumn();
        $pdo->exec("SET LOCAL TimeZone = 'Pacific/Honolulu'");
        $pdo->exec("SET LOCAL DateStyle = 'SQL, DMY'");
        $pdo->exec("SET LOCAL IntervalStyle = 'sql_standard'");
        $pdo->exec('SET LOCAL extra_float_digits = 0');
        $pdo->exec("SET LOCAL bytea_output = 'escape'");
        $pdo->exec('SET LOCAL quote_all_identifiers = on');
        $pdo->exec('SET LOCAL standard_conforming_strings = off');
        $before = [];
        foreach (array_keys(R6cAssertionBodies::PINNED) as $name) {
            $before[$name] = (string) $pdo->query("SELECT pg_catalog.current_setting('{$name}')")->fetchColumn();
        }
        $pdo->exec('DO $r6c_pre$'.R6cAssertionBodies::precondition($packHash).'$r6c_pre$');
        foreach ($before as $name => $value) {
            expect((string) $pdo->query("SELECT pg_catalog.current_setting('{$name}')")->fetchColumn())->toBe($value);
        }
        $pdo->exec('DO $r6c_post$'.R6cAssertionBodies::postcondition($packHash).'$r6c_post$');
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
});

it('aborts when restore verification fails after a hostile session', function () {
    $pdo = r6caTx();
    try {
        $pdo->exec("SET LOCAL TimeZone = 'Pacific/Honolulu'");
        foreach (R6cDigestPack::hashContext() as $statement) {
            $pdo->exec($statement);
        }
        $packHash = (string) $pdo->query(R6cDigestPack::hashQuery(R6cDigestPack::default()->body('d-cat')))->fetchColumn();
        $pdo->exec("SET LOCAL TimeZone = 'Pacific/Honolulu'");
        $body = R6cAssertionBodies::precondition($packHash);
        $broken = preg_replace(
            "/pg_catalog\\.set_config\\('TimeZone', v_timezone, true\\)/",
            "pg_catalog.set_config('TimeZone', 'UTC', true)",
            $body,
            1,
            $count
        );
        expect($count)->toBe(1);
        $pdo->exec('SAVEPOINT r6ca_restore');
        expect(fn () => $pdo->exec('DO $r6c_pre$'.$broken.'$r6c_pre$'))->toThrow(PDOException::class);
        $pdo->exec('ROLLBACK TO SAVEPOINT r6ca_restore');
        expect((string) $pdo->query("SELECT pg_catalog.current_setting('TimeZone')")->fetchColumn())->toBe('Pacific/Honolulu');
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
});

it('raises and keeps the transaction abortable when the expected D-cat hash mismatches', function () {
    $pdo = r6caTx();
    try {
        expect(fn () => $pdo->exec('DO $r6c_pre$'.R6cAssertionBodies::precondition(R6CA_PRE).'$r6c_pre$'))
            ->toThrow(PDOException::class);
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
});

it('raises the T2 guard when the role still has a membership', function () {
    $pdo = r6caTx();
    try {
        $pdo->exec('CREATE ROLE r6ca_owner NOLOGIN');
        $pdo->exec('CREATE ROLE r6ca_member NOLOGIN');
        $pdo->exec('GRANT r6ca_owner TO r6ca_member');
        $pdo->exec('SAVEPOINT r6ca_t2');
        expect(fn () => $pdo->exec('DO $r6c_t2$'.R6cAssertionBodies::t2Guard('r6ca_owner').'$r6c_t2$'))
            ->toThrow(PDOException::class);
        $pdo->exec('ROLLBACK TO SAVEPOINT r6ca_t2');
        $pdo->exec('REVOKE r6ca_owner FROM r6ca_member');
        $pdo->exec('DO $r6c_t2$'.R6cAssertionBodies::t2Guard('r6ca_owner').'$r6c_t2$');
        $pdo->exec('DROP ROLE r6ca_member');
        $pdo->exec('DROP ROLE r6ca_owner');
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
});
