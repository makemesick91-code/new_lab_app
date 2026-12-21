<?php

/*
| DMS-SPN4-READY-PILOT-1 R6-C (G6-R6C) — pinned D-cat assertion bodies and T2
| guards (OD-R6-2 v20 §6.2 items 3 and 5, §6.4, §6.5 row 4).
|
| Static: templates instantiate from the committed D-cat body; SHA256SUMS is
| current; the reconstructed bodies embed that body unchanged; T2 guards do
| not call set_config. PostgreSQL 16: the seven parameters are saved, pinned,
| restored and verified; a D-cat mismatch raises; the in-transaction hash
| equals the digest pack hash (A10 item 5). Synthetic names only.
|
| Named DeployHarden… so the `DeployHarden` token selects it in BOTH critical
| variants; declared in config/ci_runner.php critical_gate_mandatory_suites.
*/

require_once __DIR__.'/../../../scripts/r6c/lib/R6cAssertionBodies.php';
require_once __DIR__.'/../../../scripts/r6c/lib/R6cDigestPack.php';

const R6CA_PRE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const R6CA_POST = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

function r6caPdo(): ?PDO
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

function r6caTx(): PDO
{
    $pdo = r6caPdo();
    if ($pdo === null) {
        if (getenv('R6C_DIGEST_PG_REQUIRED') === '1') {
            throw new RuntimeException('R6C_DIGEST_PG_REQUIRED=1 but no PostgreSQL 16 superuser connection is available.');
        }
        test()->markTestSkipped('needs a PostgreSQL 16 superuser connection (GitHub-hosted critical gate, or R6C_DIGEST_PG_DSN).');
    }
    $pdo->beginTransaction();
    $pdo->exec('SET LOCAL search_path = pg_catalog, pg_temp');
    $pdo->exec('SET LOCAL standard_conforming_strings = on');
    $pdo->exec('CREATE TABLE IF NOT EXISTS public.migrations (id serial PRIMARY KEY, migration varchar(255) NOT NULL, batch integer NOT NULL)');

    return $pdo;
}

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
        $pdo->exec('SET LOCAL standard_conforming_strings = on');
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
