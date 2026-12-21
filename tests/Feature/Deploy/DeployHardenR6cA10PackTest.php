<?php

/*
| DMS-SPN4-READY-PILOT-1 R6-C (G6-R6C) — A10 independent verification pack
| (OD-R6-2 v20 A10). Committed, checksummed, read-only SQL over the superuser
| path; no application code at execution. Synthetic names only.
|
| Named DeployHarden… so the `DeployHarden` token selects it in BOTH critical
| variants; declared in config/ci_runner.php critical_gate_mandatory_suites.
*/

require_once __DIR__.'/../../../scripts/r6c/lib/R6cA10Pack.php';
require_once __DIR__.'/../../../scripts/r6c/lib/R6cDigestPack.php';

function r6ca10Pdo(): ?PDO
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

function r6ca10Tx(): PDO
{
    $pdo = r6ca10Pdo();
    if ($pdo === null) {
        if (getenv('R6C_DIGEST_PG_REQUIRED') === '1') {
            throw new RuntimeException('R6C_DIGEST_PG_REQUIRED=1 but no PostgreSQL 16 superuser connection is available.');
        }
        test()->markTestSkipped('needs a PostgreSQL 16 superuser connection (GitHub-hosted critical gate, or R6C_DIGEST_PG_DSN).');
    }
    $pdo->exec('SET search_path = pg_catalog, pg_temp');
    $pdo->exec('CREATE TABLE IF NOT EXISTS public.migrations (id serial PRIMARY KEY, migration varchar(255) NOT NULL, batch integer NOT NULL)');

    return $pdo;
}

function r6ca10Cleanup(PDO $pdo): void
{
    foreach (['syn_runtime', 'syn_owner', 'syn_super'] as $role) {
        $pdo->exec('DROP ROLE IF EXISTS '.$role);
    }
    $pdo->exec('DROP TABLE IF EXISTS public.r6ca10_t');
}

/** @return list<string> */
function r6ca10Run(PDO $pdo, array $bind): array
{
    $sql = R6cA10Pack::render($bind);
    $file = tempnam(sys_get_temp_dir(), 'r6ca10');
    file_put_contents($file, $sql);
    $db = (string) $pdo->query('SELECT current_database()')->fetchColumn();
    $host = '127.0.0.1';
    $port = '5432';
    $user = (string) $pdo->query('SELECT session_user')->fetchColumn();
    $dsn = getenv('R6C_DIGEST_PG_DSN');
    if (is_string($dsn) && $dsn !== '') {
        if (preg_match('/host=([^;]+)/', $dsn, $m) === 1) {
            $host = $m[1];
        }
        if (preg_match('/port=([^;]+)/', $dsn, $m) === 1) {
            $port = $m[1];
        }
        $user = getenv('R6C_DIGEST_PG_USER') ?: $user;
        if (preg_match('/dbname=([^;]+)/', $dsn, $m) === 1) {
            $db = $m[1];
        }
    } else {
        $c = config('database.connections.pgsql');
        if (is_array($c)) {
            $host = (string) ($c['host'] ?? $host);
            $port = (string) ($c['port'] ?? $port);
            $user = (string) ($c['username'] ?? $user);
            $db = (string) ($c['database'] ?? $db);
            if (! empty($c['password'])) {
                putenv('PGPASSWORD='.$c['password']);
            }
        }
    }
    $psql = getenv('R6C_A10_PSQL') ?: 'psql';
    $cmd = 'PGOPTIONS='.escapeshellarg('-c default_transaction_read_only=on')
        .' '.escapeshellcmd($psql).' -h '.escapeshellarg($host).' -p '.escapeshellarg($port)
        .' -U '.escapeshellarg($user).' -d '.escapeshellarg($db)
        .' -X -v ON_ERROR_STOP=1 --single-transaction -f '.escapeshellarg($file).' 2>&1';
    exec($cmd, $out, $code);
    @unlink($file);
    if ($code !== 0) {
        throw new RuntimeException(implode("\n", $out));
    }

    return array_values(array_filter($out, fn (string $line): bool => $line !== '' && ! str_starts_with($line, 'BEGIN') && $line !== 'COMMIT' && $line !== 'ROLLBACK'));
}

it('keeps the committed A10 pack, SHA256SUMS and --check current', function () {
    expect(R6cA10Pack::default()->check())->toBe([]);
    $cli = escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('scripts/r6c/a10-pack.php')).' --check';
    exec($cli.' 2>&1', $out, $code);
    expect($code)->toBe(0)->and(implode("\n", $out))->toContain('R6C A10 PACK: PASS');
});

it('renders only plain identifiers and refuses a non-plain role', function () {
    $sql = R6cA10Pack::render([
        'runtime' => 'syn_runtime',
        'owner' => 'syn_owner',
        'bootstrap' => 'syn_super',
        'application_database' => 'syn_app',
    ]);
    expect($sql)->toContain("'syn_runtime'")
        ->and($sql)->toContain('has_table_privilege')
        ->and($sql)->toContain('pg_default_acl')
        ->and(fn () => R6cA10Pack::render([
            'runtime' => 'syn-runtime',
            'owner' => 'syn_owner',
            'bootstrap' => 'syn_super',
            'application_database' => 'syn_app',
        ]))->toThrow(InvalidArgumentException::class);
});

it('reports D-cat, rule 245 facts, A21 facts and default ACL count, and repeats the same output hash', function () {
    $pdo = r6ca10Tx();
    try {
        $pdo->exec('CREATE ROLE syn_super SUPERUSER LOGIN');
        $pdo->exec('CREATE ROLE syn_owner NOLOGIN');
        $pdo->exec('CREATE ROLE syn_runtime LOGIN');
        $bind = [
            'runtime' => 'syn_runtime',
            'owner' => 'syn_owner',
            'bootstrap' => 'syn_super',
            'application_database' => (string) $pdo->query('SELECT current_database()')->fetchColumn(),
        ];
        $first = r6ca10Run($pdo, $bind);
        $second = r6ca10Run($pdo, $bind);
        $text = implode("\n", $first)."\n";
        expect($first)->not->toBe([])
            ->and(hash('sha256', implode("\n", $first)."\n"))->toBe(hash('sha256', implode("\n", $second)."\n"))
            ->and($text)->toContain('dcat|')
            ->and($text)->toContain('r245|runtime_owns|')
            ->and($text)->toContain('a21|runtime_read_all_stats|')
            ->and($text)->toContain('defacl|');
        foreach (R6cDigestPack::hashContext() as $statement) {
            $pdo->exec($statement);
        }
        $packHash = (string) $pdo->query(R6cDigestPack::hashQuery(R6cDigestPack::default()->body('d-cat')))->fetchColumn();
        expect($text)->toContain('dcat|'.$packHash);
    } finally {
        r6ca10Cleanup($pdo);
    }
});

it('reports an injected ACL drift and an injected membership drift', function () {
    $pdo = r6ca10Tx();
    try {
        $pdo->exec('CREATE ROLE syn_super SUPERUSER LOGIN');
        $pdo->exec('CREATE ROLE syn_owner NOLOGIN');
        $pdo->exec('CREATE ROLE syn_runtime LOGIN');
        $pdo->exec('CREATE TABLE public.r6ca10_t (id int)');
        $bind = [
            'runtime' => 'syn_runtime',
            'owner' => 'syn_owner',
            'bootstrap' => 'syn_super',
            'application_database' => (string) $pdo->query('SELECT current_database()')->fetchColumn(),
        ];
        $before = implode("\n", r6ca10Run($pdo, $bind));
        $pdo->exec('GRANT SELECT ON TABLE public.r6ca10_t TO syn_runtime');
        $acl = implode("\n", r6ca10Run($pdo, $bind));
        $pdo->exec('REVOKE SELECT ON TABLE public.r6ca10_t FROM syn_runtime');
        $pdo->exec('GRANT syn_owner TO syn_runtime');
        $member = implode("\n", r6ca10Run($pdo, $bind));
        expect($acl)->not->toBe($before)
            ->and($member)->not->toBe($before)
            ->and($member)->toContain('r245|runtime_member_of_owner|true');
    } finally {
        r6ca10Cleanup($pdo);
    }
});
