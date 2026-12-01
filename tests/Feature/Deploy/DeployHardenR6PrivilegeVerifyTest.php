<?php

/*
| DMS-SPN4-READY-PILOT-1 R6-B4 follow-ups F-PB8-1 (design S1, owner decision
| D-13) and F-PB8-2 (OD-R6-2 v11 §4.2 items 15 and 16): the standalone,
| read-only privilege verification outside a deploy (scripts/r6-privilege-verify.sh
| and dms_r6_privilege_verify in scripts/lib/r6-migrate.sh).
|
| Everything here runs as the unprivileged test user. The library's fixed values
| are functions, redefined after sourcing (it takes none from the environment):
| the trusted uid is the test user, the switch file and the cache root are
| temporary. The runtime account is the test user itself; the hop runs through
| the library's real empty-environment hop into a fake `runuser` on PATH, which
| records what it receives and answers as `php artisan
| foundation:db-privilege-check` would. The real command's answers on a real
| PostgreSQL 16 role layout are proven in FoundationGovernanceDbPrivilegeTest
| (PB-7). Root-only behaviour of the entry script (the real uid switch) is for
| the disposable-VM step.
|
| Named DeployHarden… so the `DeployHarden` token selects it in BOTH critical
| variants (CG-19); declared in config/ci_runner.php critical_gate_mandatory_suites.
*/

use App\Support\Database\DatabasePrivilegeCheck;
use Illuminate\Filesystem\Filesystem;

const R6V_SCRIPT = 'scripts/r6-privilege-verify.sh';

/** Every temporary directory a test makes; afterEach removes them (CG-20). */
function r6vTmp(): string
{
    $dir = sys_get_temp_dir().'/r6v-'.bin2hex(random_bytes(5));
    mkdir($dir, 0700, true);
    chmod($dir, 0700);
    $GLOBALS['r6vTmpDirs'][] = $dir;

    return $dir;
}

afterEach(function () {
    foreach ($GLOBALS['r6vTmpDirs'] ?? [] as $dir) {
        // A test may leave a directory without write permission; restore it first.
        @chmod($dir, 0700);
        if (is_dir($dir.'/app')) {
            @chmod($dir.'/app', 0700);
        }
        (new Filesystem)->deleteDirectory($dir);
    }
    $GLOBALS['r6vTmpDirs'] = [];
});

function r6vUid(): string
{
    return trim((string) shell_exec('id -u'));
}

function r6vUser(): string
{
    return trim((string) shell_exec('id -un'));
}

/** The digest `--session-identity` prints for a login acting as a role. */
function r6vSession(string $login, ?string $acting = null): string
{
    return 'session_identity='.DatabasePrivilegeCheck::sessionIdentityDigest($login, $acting ?? $login);
}

/**
 * A fixture: an application directory (artisan, a trusted environment file, a
 * LIVE compiled configuration that must never change), a switch file, a cache
 * root and a fake runuser. Returns the paths.
 *
 * @return array{dir: string, app: string, switch: string, cacheRoot: string, path: string, live: string}
 */
function r6vFixture(array $switch = [], int $switchMode = 0600): array
{
    $dir = r6vTmp();
    $app = $dir.'/app';
    mkdir($app.'/bootstrap/cache', 0700, true);
    file_put_contents($app.'/artisan', "<?php\n");
    file_put_contents($app.'/.env', "APP_KEY=base64:r6v-secret-app-key\nDB_USERNAME=r6v_runtime\nDB_PASSWORD=r6v-secret-password\n");
    chmod($app.'/.env', 0640);
    file_put_contents($app.'/bootstrap/cache/config.php', "<?php return ['live' => true, 'database' => ['default' => 'pgsql', 'connections' => ['pgsql' => ['url' => null]]]];\n");
    touch($app.'/bootstrap/cache/config.php', 1700000000);
    mkdir($dir.'/cacheroot', 0700);
    mkdir($dir.'/hop', 0700);

    $values = array_replace([
        'DMS_R6_MIGRATOR' => '1',
        'DMS_R6_MIGRATION_OS_USER' => 'r6v-mig',
        'DMS_MIGRATE_SOCKET_DIR' => '/run/r6v-socket',
        'DMS_MIGRATE_PORT' => '5432',
        'DMS_MIGRATE_DATABASE' => 'r6v_db',
        'DMS_MIGRATE_USERNAME' => 'r6v_migrator',
        'DMS_MIGRATE_OWNER_ROLE' => 'r6v_owner',
        'DMS_PRIVILEGE_RUNTIME_ROLE' => 'r6v_runtime',
    ], $switch);
    $content = '';
    foreach ($values as $k => $v) {
        if ($v !== null) {
            $content .= "{$k}={$v}\n";
        }
    }
    file_put_contents($dir.'/migrator.conf', $content);
    chmod($dir.'/migrator.conf', $switchMode);

    // The fake runuser: records environment, arguments, working directory and the
    // private directory's mode; writes what Laravel would cache there; answers.
    $hop = $dir.'/hop';
    mkdir($dir.'/bin', 0700);
    file_put_contents($dir.'/bin/runuser', implode("\n", [
        '#!/bin/bash',
        'h='.escapeshellarg($hop),
        'n=$(cat "$h/n" 2>/dev/null || echo 0); n=$((n + 1)); echo "$n" > "$h/n"',
        'env | LC_ALL=C sort > "$h/env.$n"',
        'printf "%s\n" "$@" > "$h/argv.$n"',
        'pwd > "$h/cwd.$n"',
        'c="$(dirname -- "${APP_CONFIG_CACHE:-/nonexistent/x}")"',
        'stat -c "%a" -- "$c" > "$h/cache.$n" 2>/dev/null || echo missing > "$h/cache.$n"',
        'echo "<?php return [];" > "$c/packages.php" 2>/dev/null || true',
        'case "$*" in',
        '  *--url-state*) cat "$h/urlstate" 2>/dev/null || echo url_state=empty; exit "$(cat "$h/urlstate.rc" 2>/dev/null || echo 0)" ;;',
        '  *--session-identity*) cat "$h/session"; exit "$(cat "$h/session.rc" 2>/dev/null || echo 0)" ;;',
        '  *) cat "$h/check"; exit "$(cat "$h/check.rc" 2>/dev/null || echo 0)" ;;',
        'esac',
    ])."\n");
    chmod($dir.'/bin/runuser', 0755);
    r6vAnswer($dir, r6vSession('r6v_runtime'), "PASS  the runtime holds no elevated attribute\nDB PRIVILEGE CHECK: MATCH\n", 0);

    return [
        'dir' => $dir, 'app' => $app, 'switch' => $dir.'/migrator.conf', 'cacheRoot' => $dir.'/cacheroot',
        'path' => $dir.'/bin:'.getenv('PATH'), 'live' => $app.'/bootstrap/cache/config.php',
    ];
}

function r6vAnswer(string $dir, string $session, string $check, int $checkExit, int $sessionExit = 0): void
{
    file_put_contents($dir.'/hop/session', $session === '' ? '' : $session."\n");
    file_put_contents($dir.'/hop/session.rc', (string) $sessionExit);
    file_put_contents($dir.'/hop/check', $check);
    file_put_contents($dir.'/hop/check.rc', (string) $checkExit);
}

/** The number of hops the fake runuser saw. */
function r6vHops(array $f): int
{
    return is_file($f['dir'].'/hop/n') ? (int) trim((string) file_get_contents($f['dir'].'/hop/n')) : 0;
}

/**
 * Runs dms_r6_privilege_verify as the test user with the libraries sourced and
 * the fixed values redefined; root's environment carries planted secrets.
 *
 * @return array{0: int, 1: string}
 */
function r6vVerify(array $f, array $define = [], ?string $runtime = null, ?string $cwd = null, string $rootEnv = ''): array
{
    $define += [
        '_dms_r6_trusted_uid' => r6vUid(), '_dms_r6_switch_file' => $f['switch'], '_dms_r6_cache_root' => $f['cacheRoot'],
    ];
    $lines = [
        'set -euo pipefail',
        '. '.escapeshellarg(base_path('scripts/lib/runtime-privsep.sh')),
        '. '.escapeshellarg(base_path('scripts/lib/r6-migrate.sh')),
    ];
    foreach ($define as $function => $value) {
        $lines[] = $function.'() { printf \'%s\n\' '.escapeshellarg((string) $value).'; }';
    }
    $lines[] = 'dms_r6_lock_constants';
    $lines[] = 'export APP_KEY=base64:r6v-secret-root-key DB_PASSWORD=r6v-secret-root-password R6V_ROOT_ONLY=x';
    $lines[] = $rootEnv;
    $lines[] = 'rc=0; dms_r6_privilege_verify '.escapeshellarg($runtime ?? r6vUser()).' || rc=$?; echo "EXIT=$rc"';
    $proc = proc_open(['bash', '-c', implode("\n", $lines)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd ?? $f['app'], ['PATH' => $f['path']]);
    $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    preg_match('/EXIT=(\d+)/', (string) $out, $m);

    return [isset($m[1]) ? (int) $m[1] : -1, (string) $out];
}

function r6vNoValue(string $out): void
{
    expect($out)->not->toContain('r6v_owner')->and($out)->not->toContain('r6v_runtime')
        ->and($out)->not->toContain('r6v_migrator')->and($out)->not->toContain('r6v-secret');
}

// ── The verified path ───────────────────────────────────────────────────────

it('verifies MATCH outside a deploy: the runtime identity first, then the check, with only the allowlist and a private configuration path (F-PB8-1 S1)', function () {
    $f = r6vFixture();
    $liveBefore = [hash_file('sha256', $f['live']), filemtime($f['live']), fileperms($f['live'])];
    [$code, $out] = r6vVerify($f);

    expect($code)->toBe(0, $out)
        ->and($out)->toContain('RUNTIME IDENTITY: MATCH')
        ->and($out)->toContain('  PASS  the runtime holds no elevated attribute')
        ->and($out)->toContain('DB PRIVILEGE CHECK: MATCH')
        ->and($out)->toContain('R6 PRIVILEGE VERIFY: MATCH')
        ->and(r6vHops($f))->toBe(3);
    r6vNoValue($out);

    foreach ([1, 2, 3] as $n) {
        $env = (string) file_get_contents($f['dir']."/hop/env.{$n}");
        // PWD and SHLVL are added by the bash stand-in itself when it starts.
        $names = array_values(array_diff(array_map(fn (string $l) => explode('=', $l, 2)[0], explode("\n", trim($env))), ['_', 'PWD', 'SHLVL']));
        // Exactly the allowlist: no root secret, no root-only variable, no function.
        expect($names)->toBe(['APP_CONFIG_CACHE', 'APP_EVENTS_CACHE', 'APP_PACKAGES_CACHE', 'APP_ROUTES_CACHE', 'APP_SERVICES_CACHE',
            'DB_MIGRATE_OWNER_ROLE', 'DB_PRIVILEGE_RUNTIME_ROLE', 'HOME', 'LOG_CHANNEL', 'PATH'])
            // D-15: an exception reaching Laravel's handler goes to stderr, never to the live storage/logs.
            ->and($env)->toContain('LOG_CHANNEL=stderr')
            ->and($env)->toContain('DB_MIGRATE_OWNER_ROLE=r6v_owner')->and($env)->toContain('DB_PRIVILEGE_RUNTIME_ROLE=r6v_runtime')
            ->and($env)->not->toContain('r6v-secret')->and($env)->not->toContain('R6V_ROOT_ONLY')->and($env)->not->toContain('BASH_FUNC');
        // Every cache path points into one private directory under the cache root, 0700 while the hop runs.
        preg_match('/^APP_CONFIG_CACHE=(.*)$/m', $env, $m);
        expect(dirname($m[1]))->toStartWith($f['cacheRoot'].'/dms-r6-verify.')
            ->and($env)->toContain('APP_SERVICES_CACHE='.dirname($m[1]).'/services.php')
            ->and($env)->toContain('APP_PACKAGES_CACHE='.dirname($m[1]).'/packages.php')
            ->and($env)->toContain('APP_ROUTES_CACHE='.dirname($m[1]).'/routes.php')
            ->and($env)->toContain('APP_EVENTS_CACHE='.dirname($m[1]).'/events.php')
            ->and(trim((string) file_get_contents($f['dir']."/hop/cache.{$n}")))->toBe('700')
            ->and(trim((string) file_get_contents($f['dir']."/hop/cwd.{$n}")))->toBe($f['app']);
    }
    // The values travel in the environment, never on a command line.
    expect(explode("\n", trim((string) file_get_contents($f['dir'].'/hop/argv.1'))))->toBe(['-u', r6vUser(), '--', 'php', 'artisan', 'foundation:db-privilege-check', '--url-state'])
        ->and(explode("\n", trim((string) file_get_contents($f['dir'].'/hop/argv.2'))))->toBe(['-u', r6vUser(), '--', 'php', 'artisan', 'foundation:db-privilege-check', '--session-identity'])
        ->and(explode("\n", trim((string) file_get_contents($f['dir'].'/hop/argv.3'))))->toBe(['-u', r6vUser(), '--', 'php', 'artisan', 'foundation:db-privilege-check']);

    // The live compiled configuration is untouched, and nothing is left behind.
    expect([hash_file('sha256', $f['live']), filemtime($f['live']), fileperms($f['live'])])->toBe($liveBefore)
        ->and(glob($f['app'].'/bootstrap/cache/*'))->toBe([$f['live']])
        ->and(glob($f['cacheRoot'].'/*'))->toBe([]);
});

it('maps the check\'s verdict and exit code, and never reports an unexpected failure as drift', function (string $check, int $exit, int $expected, string $verdict) {
    $f = r6vFixture();
    r6vAnswer($f['dir'], r6vSession('r6v_runtime'), $check, $exit);
    [$code, $out] = r6vVerify($f);

    expect($code)->toBe($expected, $out)->and($out)->toContain('R6 PRIVILEGE VERIFY: '.$verdict)
        ->and(glob($f['cacheRoot'].'/*'))->toBe([]);
    r6vNoValue($out);
})->with([
    'drift' => ["FAIL  table users (FULL_DML): the runtime lacks INSERT\nDB PRIVILEGE CHECK: DRIFT\n", 1, 1, 'DRIFT'],
    'the check cannot verify' => ["ERROR the catalog could not be read (QueryException).\nDB PRIVILEGE CHECK: CANNOT VERIFY\n", 2, 2, 'CANNOT VERIFY'],
    'a PHP exception (exit 1, no verdict line)' => ["In Connection.php line 825:\n  SQLSTATE[08006] connection for user r6v_runtime failed\n", 1, 2, 'CANNOT VERIFY'],
    'exit 0 without a verdict line' => ["PASS  something\n", 0, 2, 'CANNOT VERIFY'],
    'a verdict that disagrees with the exit code' => ["DB PRIVILEGE CHECK: MATCH\n", 1, 2, 'CANNOT VERIFY'],
    'a hop that cannot start' => ['', 126, 2, 'CANNOT VERIFY'],
    'a PHP fatal error' => ["PHP Fatal error: r6v-secret-password\n", 255, 2, 'CANNOT VERIFY'],
]);

it('prints only the check\'s own result lines and withholds every other line (F-PB8-1 S1)', function () {
    $f = r6vFixture();
    r6vAnswer($f['dir'], r6vSession('r6v_runtime'), "PHP Warning: connected as r6v_runtime with r6v-secret-password\nPASS  the runtime holds no elevated attribute\nNOTE  a note\nDB PRIVILEGE CHECK: MATCH\n", 0);
    [$code, $out] = r6vVerify($f);

    expect($code)->toBe(0, $out)->and($out)->toContain('(1 other output line(s) of the check withheld)')
        ->and($out)->toContain('  NOTE  a note');
    r6vNoValue($out);
});

// ── F-PB8-2: the switch file's runtime role is the application's actual login ─

it('refuses as CANNOT VERIFY, without running the check, when the runtime identity is not the switch file\'s runtime role (F-PB8-2)', function (string $session, int $sessionExit, string $state, string $reason) {
    $f = r6vFixture();
    r6vAnswer($f['dir'], $session, "DB PRIVILEGE CHECK: MATCH\n", 0, $sessionExit);
    [$code, $out] = r6vVerify($f);

    expect($code)->toBe(2, $out)->and($out)->toContain('RUNTIME IDENTITY: '.$state)->and($out)->toContain($reason)
        ->and($out)->toContain('R6 PRIVILEGE VERIFY: CANNOT VERIFY')->and($out)->not->toContain('DB PRIVILEGE CHECK')
        // Only the URL hop and the identity hop ran.
        ->and(r6vHops($f))->toBe(2)
        ->and(glob($f['cacheRoot'].'/*'))->toBe([]);
    r6vNoValue($out);
})->with([
    'another login' => [r6vSession('r6v_other'), 0, 'MISMATCH', 'is not the application\'s actual database login acting as itself'],
    'the runtime login under SET ROLE' => [r6vSession('r6v_runtime', 'r6v_owner'), 0, 'MISMATCH', 'is not the application\'s actual database login acting as itself'],
    'the switch role reached through SET ROLE' => [r6vSession('r6v_other', 'r6v_runtime'), 0, 'MISMATCH', 'is not the application\'s actual database login acting as itself'],
    'unknown' => ['session_identity=unknown', 2, 'UNKNOWN', 'cannot be determined'],
    'no answer' => ['', 1, 'UNKNOWN', 'cannot be determined'],
]);

// ── Fail closed before any hop ─────────────────────────────────────────────

it('answers CANNOT VERIFY before any hop when the switch file is absent, untrusted, malformed or off, or a name is missing', function (string $case, ?string $reason) {
    $f = match ($case) {
        'group-readable (0640 is the limit; 0644 is not)' => r6vFixture([], 0644),
        'group-writable' => r6vFixture([], 0660),
        'switch off' => r6vFixture(['DMS_R6_MIGRATOR' => '0']),
        'runtime role missing' => r6vFixture(['DMS_PRIVILEGE_RUNTIME_ROLE' => null]),
        'owner role missing' => r6vFixture(['DMS_MIGRATE_OWNER_ROLE' => null]),
        'a value outside the plain class' => r6vFixture(['DMS_PRIVILEGE_RUNTIME_ROLE' => 'r6v runtime;x']),
        default => r6vFixture(),
    };
    if ($case === 'absent') {
        unlink($f['switch']);
    } elseif ($case === 'a symlink') {
        rename($f['switch'], $f['switch'].'.real');
        symlink($f['switch'].'.real', $f['switch']);
    } elseif ($case === 'a directory') {
        unlink($f['switch']);
        mkdir($f['switch'], 0700);
    } elseif ($case === 'a malformed line') {
        file_put_contents($f['switch'], "DMS_R6_MIGRATOR=1\nnot a key value line\n");
    } elseif ($case === 'a duplicated key') {
        file_put_contents($f['switch'], (string) file_get_contents($f['switch'])."DMS_PRIVILEGE_RUNTIME_ROLE=r6v_other\n");
    } elseif ($case === 'an unknown key') {
        file_put_contents($f['switch'], (string) file_get_contents($f['switch'])."DMS_R6_EXTRA=1\n");
    }
    // The owner refusal of the same reader is proven in DeployHardenR6MigratorSwitchTest
    // ('refuses a switch file it must not trust'): here the trusted uid is the test user's.
    [$code, $out] = r6vVerify($f);

    expect($code)->toBe(2, $out)->and($out)->toContain('CANNOT VERIFY')->and($out)->toContain('R6 PRIVILEGE VERIFY: CANNOT VERIFY')
        ->and(r6vHops($f))->toBe(0)->and(glob($f['cacheRoot'].'/*'))->toBe([]);
    if ($reason !== null) {
        expect($out)->toContain($reason);
    }
    r6vNoValue($out);
})->with([
    'absent' => ['absent', 'the migrator switch file is absent (the role layout is not provisioned)'],
    'group-readable (0640 is the limit; 0644 is not)' => ['group-readable (0640 is the limit; 0644 is not)', 'writable by nobody else'],
    'group-writable' => ['group-writable', 'writable by nobody else'],
    'a symlink' => ['a symlink', 'is not a regular file'],
    'a directory' => ['a directory', 'is not a regular file'],
    'a malformed line' => ['a malformed line', 'unknown or malformed line'],
    'a duplicated key' => ['a duplicated key', 'sets DMS_PRIVILEGE_RUNTIME_ROLE twice'],
    'an unknown key' => ['an unknown key', 'unknown or malformed line'],
    'a value outside the plain class' => ['a value outside the plain class', 'outside the plain character class'],
    'switch off' => ['switch off', 'the migrator switch is off'],
    'runtime role missing' => ['runtime role missing', 'DMS_PRIVILEGE_RUNTIME_ROLE is missing'],
    'owner role missing' => ['owner role missing', 'DMS_MIGRATE_OWNER_ROLE is missing'],
]);

it('answers CANNOT VERIFY before any hop when the caller, the runtime account, the directory, the environment file or the private directory is wrong', function (string $case, string $reason) {
    $f = r6vFixture();
    $define = [];
    $runtime = null;
    $cwd = null;
    switch ($case) {
        case 'not root':
            $define['_dms_r6_trusted_uid'] = '0';
            break;
        case 'no such runtime account':
            $runtime = 'r6v-no-such-account';
            break;
        case 'the runtime account is root':
            $runtime = 'root';
            break;
        case 'not the application directory':
            $cwd = $f['dir'];
            break;
        case 'an application directory another account can write':
            chmod($f['app'], 0770);
            break;
        case 'an environment file others can write':
            chmod($f['app'].'/.env', 0666);
            break;
        case 'an environment file that is a symlink':
            rename($f['app'].'/.env', $f['app'].'/.env.real');
            symlink($f['app'].'/.env.real', $f['app'].'/.env');
            break;
        case 'no environment file':
            unlink($f['app'].'/.env');
            break;
        case 'no private directory can be made':
            $define['_dms_r6_cache_root'] = $f['dir'].'/no-such-root';
            break;
    }
    [$code, $out] = r6vVerify($f, $define, $runtime, $cwd);

    expect($code)->toBe(2, $out)->and($out)->toContain('CANNOT VERIFY: '.$reason)->and($out)->toContain('R6 PRIVILEGE VERIFY: CANNOT VERIFY')
        ->and(r6vHops($f))->toBe(0)->and(glob($f['cacheRoot'].'/*'))->toBe([]);
    r6vNoValue($out);
})->with([
    'not root' => ['not root', 'run it as root'],
    'no such runtime account' => ['no such runtime account', 'the runtime account is not an existing unprivileged account'],
    'the runtime account is root' => ['the runtime account is root', 'the runtime account is not an existing unprivileged account'],
    'not the application directory' => ['not the application directory', 'run it from the application directory'],
    'an application directory another account can write' => ['an application directory another account can write', 'run it from the application directory'],
    'an environment file others can write' => ['an environment file others can write', 'the environment file must not be trusted'],
    'an environment file that is a symlink' => ['an environment file that is a symlink', 'the environment file must not be trusted'],
    'no environment file' => ['no environment file', 'the environment file must not be trusted'],
    'no private directory can be made' => ['no private directory can be made', 'no private configuration directory'],
]);

// ── The entry script ────────────────────────────────────────────────────────

/** @return array{0: int, 1: string} */
function r6vEntry(array $args = [], ?string $cwd = null): array
{
    $proc = proc_open(array_merge(['bash', base_path(R6V_SCRIPT)], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd ?? base_path(), ['PATH' => (string) getenv('PATH')]);
    $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($proc), (string) $out];
}

it('refuses an argument and a caller that is not root, as CANNOT VERIFY (exit 2), touching nothing', function (array $args, string $reason) {
    $live = base_path('bootstrap/cache/config.php');
    $before = is_file($live) ? hash_file('sha256', $live) : null;
    [$code, $out] = r6vEntry($args);

    expect($code)->toBe(2, $out)->and($out)->toContain('CANNOT VERIFY: '.$reason)->and($out)->toContain('R6 PRIVILEGE VERIFY: CANNOT VERIFY')
        ->and(is_file($live) ? hash_file('sha256', $live) : null)->toBe($before);
})->with([
    'an argument' => [['--switch-file=/tmp/x'], 'it takes no argument'],
    'not root' => [[], 'run it as root'],
])->skip(fn () => r6vUid() === '0', 'runs as root: the non-root refusal cannot be observed (CI never runs tests as root, AIR-CIT-06)');

/**
 * r6v_main run past its root check in a controlled way (review L-3): a copy of the
 * application tree the script trusts (the script, both libraries, the identity
 * authority, artisan) and stand-ins on PATH, set AFTER the script is sourced (it
 * pins its own PATH): `id -u` answers 0, and `stat` reports the test user's files
 * as root's. Every other behaviour is the real script's.
 *
 * @return array{0: int, 1: string, 2: string} exit code, output, the copy's root
 */
function r6vMain(string $identity, int $identityMode = 0644, ?callable $tamper = null): array
{
    $dir = r6vTmp();
    $app = $dir.'/app';
    mkdir($app.'/scripts/lib', 0755, true);
    mkdir($app.'/deploy', 0755, true);
    chmod($app, 0755);
    copy(base_path(R6V_SCRIPT), $app.'/scripts/r6-privilege-verify.sh');
    copy(base_path('scripts/lib/runtime-privsep.sh'), $app.'/scripts/lib/runtime-privsep.sh');
    copy(base_path('scripts/lib/r6-migrate.sh'), $app.'/scripts/lib/r6-migrate.sh');
    file_put_contents($app.'/artisan', "<?php\n");
    file_put_contents($app.'/deploy/runtime-identity.conf', $identity);
    foreach (['scripts/r6-privilege-verify.sh', 'scripts/lib/runtime-privsep.sh', 'scripts/lib/r6-migrate.sh', 'artisan'] as $f) {
        chmod($app.'/'.$f, 0644);
    }
    chmod($app.'/deploy/runtime-identity.conf', $identityMode);
    if ($tamper !== null) {
        $tamper($app);
    }
    mkdir($dir.'/bin', 0700);
    file_put_contents($dir.'/bin/id', "#!/bin/bash\nif [ \"\$#\" = 1 ] && [ \"\$1\" = -u ]; then echo 0; else exec /usr/bin/id \"\$@\"; fi\n");
    file_put_contents($dir.'/bin/stat', "#!/bin/bash\nout=\"\$(/usr/bin/stat \"\$@\")\" || exit \$?\nprintf '%s\\n' \"\$out\" | sed -E 's/^".r6vUid()." /0 /'\n");
    chmod($dir.'/bin/id', 0755);
    chmod($dir.'/bin/stat', 0755);

    $script = '. '.escapeshellarg($app.'/scripts/r6-privilege-verify.sh').'; PATH='.escapeshellarg($dir.'/bin').':$PATH; r6v_main';
    $proc = proc_open(['bash', '-c', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $app, ['PATH' => (string) getenv('PATH')]);
    $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($proc), (string) $out, $dir];
}

it('reaches the verification only with a trusted identity authority that declares an allowed runtime user (review L-3)', function () {
    [$code, $out] = r6vMain('DMS_RUNTIME_USER='.r6vUser()."\nDMS_FORBIDDEN_RUNTIME_USERS=\"root www-data\"\n");

    // The control: past the root check, the trust loop and the authority, into the library
    // (which then answers CANNOT VERIFY: this host has no switch file at its fixed path).
    expect($out)->toContain('== R6 privilege verification')->and($code)->toBe(2, $out);
});

it('refuses a forbidden runtime user before the verification (review L-3, M5)', function (string $identity, string $reason) {
    [$code, $out] = r6vMain($identity);

    expect($code)->toBe(2, $out)->and($out)->toContain('CANNOT VERIFY: '.$reason)->and($out)->toContain('R6 PRIVILEGE VERIFY: CANNOT VERIFY')
        ->and($out)->not->toContain('== R6 privilege verification');
})->with([
    'a user the authority forbids' => ['DMS_RUNTIME_USER='.r6vUser()."\nDMS_FORBIDDEN_RUNTIME_USERS=\"root ".r6vUser()."\"\n", 'the declared runtime user is forbidden'],
    'root, even when the authority leaves it out' => ["DMS_RUNTIME_USER=root\nDMS_FORBIDDEN_RUNTIME_USERS=\"www-data\"\n", 'the declared runtime user is forbidden'],
    'no runtime user' => ["DMS_FORBIDDEN_RUNTIME_USERS=\"root\"\n", 'the identity authority declares no runtime user'],
]);

it('refuses an identity authority that cannot be loaded, before the verification (review N-3)', function () {
    // Trusted, and it declares an allowed user, but sourcing it fails: never carry on with what it set.
    [$code, $out] = r6vMain('DMS_RUNTIME_USER='.r6vUser()."\nfalse\n");

    expect($code)->toBe(2, $out)->and($out)->toContain('CANNOT VERIFY: the identity authority could not be loaded')
        ->and($out)->not->toContain('== R6 privilege verification');
});

it('keeps the answers 0, 1 and 2 of the verification and maps anything else to 2 (review N-2)', function (int $status, int $expected) {
    $script = '. '.escapeshellarg(base_path(R6V_SCRIPT)).'; trap r6v_exit_map EXIT; exit '.$status;
    $proc = proc_open(['bash', '-c', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), ['PATH' => (string) getenv('PATH')]);
    $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    expect(proc_close($proc))->toBe($expected, (string) $out);
    if ($expected !== $status) {
        expect((string) $out)->toContain('CANNOT VERIFY: an unexpected failure (exit '.$status.')')->toContain('R6 PRIVILEGE VERIFY: CANNOT VERIFY');
    }
})->with(['MATCH 0' => [0, 0], 'DRIFT 1' => [1, 1], 'CANNOT VERIFY 2' => [2, 2], 'command not found 127' => [127, 2], 'a signal 143' => [143, 2], '3' => [3, 2]]);

it('never sources an identity authority another account could have written (review L-3, M6)', function (int $mode) {
    $marker = sys_get_temp_dir().'/r6v-sourced-'.bin2hex(random_bytes(4));
    try {
        [$code, $out] = r6vMain('touch '.escapeshellarg($marker)."\nDMS_RUNTIME_USER=".r6vUser()."\n", $mode);

        expect($code)->toBe(2, $out)->and($out)->toContain('deploy/runtime-identity.conf or a directory above it could have been written by another account')
            ->and($out)->not->toContain('== R6 privilege verification')
            ->and(file_exists($marker))->toBeFalse();
    } finally {
        // Removed even when an expectation fails (CG-20; review N-4).
        @unlink($marker);
    }
})->with(['group-writable' => [0664], 'world-writable' => [0646]]);

it('answers CANNOT VERIFY (exit 2, never 127) when a library cannot be loaded or locked (review L-5)', function (string $case, string $reason) {
    [$code, $out] = r6vMain('DMS_RUNTIME_USER='.r6vUser()."\n", 0644, function (string $app) use ($case) {
        $lib = $app.'/scripts/lib/'.($case === 'runtime-privsep fails to load' ? 'runtime-privsep.sh' : 'r6-migrate.sh');
        $src = (string) file_get_contents($lib);
        $src = match ($case) {
            'runtime-privsep fails to load', 'r6-migrate fails to load' => $src."\nreturn 3\n",
            'the lock function is missing' => (string) preg_replace('/^dms_r6_lock_constants\(\) \{.*?^\}\n/ms', '', $src),
            // A fatal shell error no `||` can catch: an unset variable under set -u exits 127 (review N-2).
            'an unset variable while loading' => $src."\n: \"\${R6V_UNSET_FOR_THIS_TEST}\"\n",
        };
        file_put_contents($lib, $src);
        chmod($lib, 0644);
    });

    expect($code)->toBe(2, $out)->and($out)->toContain('CANNOT VERIFY: '.$reason)->and($out)->not->toContain('== R6 privilege verification')
        ->and($out)->toContain('R6 PRIVILEGE VERIFY: CANNOT VERIFY');
})->with([
    'an unset variable while loading (N-2: never 127)' => ['an unset variable while loading', 'an unexpected failure (exit 127)'],
    'runtime-privsep fails to load' => ['runtime-privsep fails to load', 'scripts/lib/runtime-privsep.sh could not be loaded'],
    'r6-migrate fails to load' => ['r6-migrate fails to load', 'scripts/lib/r6-migrate.sh could not be loaded'],
    'the lock function is missing' => ['the lock function is missing', 'the library\'s fixed values could not be locked'],
]);

it('sources only trusted files: regular, owned by the trusted uid, writable by nobody else, in a directory chain nobody else can write', function (string $case, bool $trusted) {
    $dir = r6vTmp();
    mkdir($dir.'/lib', 0700);
    $file = $dir.'/lib/x.sh';
    file_put_contents($file, "true\n");
    chmod($file, 0644);
    $uid = r6vUid();
    match ($case) {
        'group-writable file' => chmod($file, 0664),
        'world-writable file' => chmod($file, 0646),
        'a symlink' => (function () use ($file) {
            rename($file, $file.'.real');
            symlink($file.'.real', $file);
        })(),
        'a group-writable directory' => chmod($dir.'/lib', 0770),
        'another owner' => $uid = (string) (((int) $uid) + 1),
        'missing' => unlink($file),
        default => null,
    };
    $script = '. '.escapeshellarg(base_path(R6V_SCRIPT)).'; r6v_trusted_source '.escapeshellarg($uid).' '.escapeshellarg($file).'; echo "RC=$?"';
    $out = (string) shell_exec('bash -c '.escapeshellarg($script).' 2>&1');

    expect($out)->toContain($trusted ? 'RC=0' : 'RC=1');
})->with([
    'trusted' => ['trusted', true],
    'group-writable file' => ['group-writable file', false],
    'world-writable file' => ['world-writable file', false],
    'a symlink' => ['a symlink', false],
    'a group-writable directory' => ['a group-writable directory', false],
    'another owner' => ['another owner', false],
    'missing' => ['missing', false],
]);

it('wires the entry script: trust checks before sourcing, the constants locked, the identity authority, then the library function and its exit code', function () {
    $src = (string) file_get_contents(base_path(R6V_SCRIPT));
    $pos = fn (string $needle) => strpos($src, $needle);

    $syntax = (int) trim((string) shell_exec('bash -n '.escapeshellarg(base_path(R6V_SCRIPT)).' >/dev/null 2>&1; echo $?'));
    expect($syntax)->toBe(0)
        ->and($pos('r6v_trusted_source 0 "${app_dir}/${f}"'))->toBeInt()
        ->and($pos('r6v_trusted_source 0 "${app_dir}/${f}"'))->toBeLessThan($pos('. "${app_dir}/scripts/lib/runtime-privsep.sh"'))
        ->and($pos('. "${app_dir}/scripts/lib/r6-migrate.sh"'))->toBeLessThan($pos('dms_r6_lock_constants'))
        ->and($pos('dms_r6_lock_constants'))->toBeLessThan($pos('. "${app_dir}/deploy/runtime-identity.conf"'))
        ->and($pos('. "${app_dir}/deploy/runtime-identity.conf"'))->toBeLessThan($pos('dms_r6_privilege_verify "$runtime_user"'))
        ->and($src)->toContain("dms_r6_privilege_verify \"\$runtime_user\"\n  exit \$?")
        ->and($src)->toContain('[ "$(id -u)" = 0 ] || r6v_cannot')
        // Read-only: never a cache rebuild or clear, never tinker, nothing written to the live tree.
        ->and($src)->not->toMatch('/config:cache|optimize|cache:clear|config:clear|tinker|setfacl|chown|chmod/')
        // Every file it sources is trust-checked first, itself included.
        ->and($src)->toContain('for f in scripts/r6-privilege-verify.sh scripts/lib/runtime-privsep.sh scripts/lib/r6-migrate.sh deploy/runtime-identity.conf; do');
});

it('keeps the library\'s verification read-only: no cache rebuild, no clear, no grant, no write to the live tree', function () {
    $lib = (string) file_get_contents(base_path('scripts/lib/r6-migrate.sh'));
    preg_match('/^dms_r6_privilege_verify\(\) \{.*\z/ms', $lib, $m);
    expect($m)->toHaveKey(0);

    expect($m[0])->not->toMatch('/config:cache|optimize|cache:clear|config:clear|db-privilege-apply|migrate |tinker|bootstrap\/cache/')
        ->and($m[0])->toContain('trap "rm -rf -- \'${cache}\'" EXIT');
});

// ── D-16 in the verify path: no database URL, before and after the hop ──────

it('answers CANNOT VERIFY before any hop when a database URL is set, in any form, and prints nothing of it (D-16)', function (string $envLine, string $rootEnv, ?string $liveConfig) {
    $f = r6vFixture();
    $env = (string) file_get_contents($f['app'].'/.env');
    file_put_contents($f['app'].'/.env', str_starts_with($envLine, "\xEF\xBB\xBF") ? $envLine.$env : $env.$envLine);
    if ($liveConfig !== null) {
        file_put_contents($f['live'], $liveConfig);
    }
    [$code, $out] = r6vVerify($f, [], null, null, $rootEnv);

    expect($code)->toBe(2, $out)->and($out)->toContain('CANNOT VERIFY: a database URL is set (D-16); the check is not run')
        ->and($out)->toContain('R6 PRIVILEGE VERIFY: CANNOT VERIFY')
        // The guard speaks the verification's language here, not the deploy's (verify review, LOW-3).
        ->and($out)->not->toContain('NOT GO')
        ->and(r6vHops($f))->toBe(0)->and(glob($f['cacheRoot'].'/*'))->toBe([])
        ->and($out)->not->toContain('r6v-url-secret')->and($out)->not->toContain('pgsql://');
    r6vNoValue($out);
})->with(function () {
    $u = 'pgsql://u:r6v-url-secret@h/other';

    return [
        'a plain line' => ["DB_URL={$u}\n", '', null],
        'spaces around =' => ["DB_URL = {$u}\n", '', null],
        'a quoted name' => ["\"DB_URL\"={$u}\n", '', null],
        'a byte-order mark on line 1' => ["\xEF\xBB\xBFDB_URL={$u}\n", '', null],
        'a quote mismatch the shell sources cleanly' => ["APP_NAME=it's\n\"DB_URL\"={$u}\nAPP_TAG=v1'\n", '', null],
        'a shell-only assignment' => ["FOO=1 DB_URL={$u}\n", '', null],
        'a DB_URL after a bare carriage return' => ["APP_X=1\rDB_URL={$u}\n", '', null],
        'the root process environment' => ['', "export DB_URL='{$u}'\n", null],
        'the live compiled configuration' => ['', '', "<?php return ['database' => ['default' => 'pgsql', 'connections' => ['pgsql' => ['url' => '{$u}']]]];\n"],
    ];
});

it('answers CANNOT VERIFY after the first hop when the hop\'s effective configuration has a database URL or cannot tell (D-16)', function (string $answer, int $exit) {
    $f = r6vFixture();
    file_put_contents($f['dir'].'/hop/urlstate', $answer."\n");
    file_put_contents($f['dir'].'/hop/urlstate.rc', (string) $exit);
    [$code, $out] = r6vVerify($f);

    expect($code)->toBe(2, $out)->and($out)->toContain('carries a database URL, or it cannot be determined (D-16); the check is not run')
        ->and($out)->not->toContain('RUNTIME IDENTITY')->and($out)->not->toContain('DB PRIVILEGE CHECK')
        // Only the URL hop ran.
        ->and(r6vHops($f))->toBe(1)->and(glob($f['cacheRoot'].'/*'))->toBe([]);
    r6vNoValue($out);
})->with([
    'set' => ['url_state=set', 1],
    'unknown' => ['url_state=unknown', 2],
    'empty, but the command failed' => ['url_state=empty', 2],
    'an error line' => ['In Connection.php line 1:', 1],
]);

it('never prints the output of a command inside an environment-file value while it reads the file (verify review, LOW-2)', function () {
    $f = r6vFixture();
    file_put_contents($f['app'].'/.env', (string) file_get_contents($f['app'].'/.env')."APP_X=1 echo r6v-url-secret-from-a-value\n");
    [$code, $out] = r6vVerify($f);

    expect($code)->toBe(0, $out)->and($out)->toContain('R6 PRIVILEGE VERIFY: MATCH')
        ->and($out)->not->toContain('r6v-url-secret-from-a-value');
});
