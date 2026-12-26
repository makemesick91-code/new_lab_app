<?php

/*
| DMS-SPN4-READY-PILOT-1 R6-B4 (rule 245; Design Lock §13.4 row R6-B4; OD-R6-1;
| F1-B; OD-R6-2 v5 A4/A12): the deploy's migrate step behind the host switch for
| the migrator (scripts/lib/r6-migrate.sh), its preflight before the first
| mutation, the rollback guard, and the isolation gate and normalisation fixes.
|
| Everything here runs as the unprivileged test user. The library's fixed values
| are functions, redefined here after sourcing (it takes none from the
| environment); the switch file is read with the test user as its expected
| owner; OS accounts come from a fixture passwd/group database behind
| stand-ins for `id` and `getent`; the commands the step would run are recorded
| by stand-ins for dms_privsep_as_runtime and _dms_r6_as_migrator, except where
| a test drives the real function through a fake `runuser` or `psql` on PATH.
| The OS-level behaviour (the real migration account, real runuser, primary-
| group accounts, ACLs) is proven on the disposable VM (validation branch).
|
| Named DeployHarden… so the `DeployHarden` token selects it in BOTH critical
| variants (CG-19); declared in config/ci_runner.php critical_gate_mandatory_suites.
*/

use App\Support\Database\DatabasePrivilegeCheck;
use App\Support\Deploy\DeploymentRollbackScanner;
use Illuminate\Filesystem\Filesystem;

const R6M_LIB = 'scripts/lib/r6-migrate.sh';

/** Every temporary directory a test makes is registered; afterEach removes them (CG-20; review N-4). */
function r6mTmp(): string
{
    $dir = sys_get_temp_dir().'/r6m-'.bin2hex(random_bytes(5));
    mkdir($dir, 0700, true);
    chmod($dir, 0700);
    $GLOBALS['r6mTmpDirs'][] = $dir;

    return $dir;
}

afterEach(function () {
    foreach ($GLOBALS['r6mTmpDirs'] ?? [] as $dir) {
        if (is_dir($dir) && ! is_link($dir)) {
            // A test may leave a directory without owner permissions; restore them first.
            exec('chmod -R u+rwx '.escapeshellarg($dir).' 2>/dev/null');
            (new Filesystem)->deleteDirectory($dir);
        }
    }
    $GLOBALS['r6mTmpDirs'] = [];
});

function r6mUid(): string
{
    return trim((string) shell_exec('id -u'));
}

function r6mGid(): string
{
    return trim((string) shell_exec('id -g'));
}

/**
 * Runs $body in bash with both libraries sourced; returns [exit code, output].
 * The library's fixed values are functions; these $env keys redefine them after
 * sourcing: DMS_R6_SWITCH_FILE, DMS_R6_CACHE_ROOT, DMS_R6_TRUSTED_UID (default:
 * the test user), DMS_R6_SERVER_ACCOUNT, DMS_R6_NSSWITCH_FILE and DMS_R6_SPOOL_DIRS
 * (both default to paths that do not exist). Every other key is environment.
 */
function r6mRun(string $body, array $env = [], ?string $cwd = null): array
{
    $none = sys_get_temp_dir().'/r6m-none-'.bin2hex(random_bytes(4));
    $env += [
        'DMS_R6_SWITCH_FILE' => $none.'.conf', 'DMS_R6_TRUSTED_UID' => r6mUid(),
        'DMS_R6_NSSWITCH_FILE' => $none.'.nsswitch', 'DMS_R6_SPOOL_DIRS' => $none.'.spool', 'DMS_R6_PG_BINDIR' => $none.'.bin',
        'DMS_R6_WRITABLE_DIRS' => $none.'.shared',
    ];
    $functions = [
        'DMS_R6_SWITCH_FILE' => '_dms_r6_switch_file', 'DMS_R6_CACHE_ROOT' => '_dms_r6_cache_root',
        'DMS_R6_TRUSTED_UID' => '_dms_r6_trusted_uid', 'DMS_R6_SERVER_ACCOUNT' => '_dms_r6_server_account',
        'DMS_R6_NSSWITCH_FILE' => '_dms_r6_nsswitch_file', 'DMS_R6_SPOOL_DIRS' => '_dms_r6_spool_dirs',
        'DMS_R6_PG_BINDIR' => '_dms_r6_pg_bindir', 'DMS_R6_WRITABLE_DIRS' => '_dms_r6_writable_dirs',
    ];
    $define = [];
    foreach ($functions as $key => $function) {
        if (array_key_exists($key, $env)) {
            $define[] = $function.'() { printf \'%s\n\' '.escapeshellarg((string) $env[$key]).'; }';
            unset($env[$key]);
        }
    }
    $script = implode("\n", array_merge([
        'set -euo pipefail',
        '. '.escapeshellarg(base_path('scripts/lib/runtime-privsep.sh')),
        '. '.escapeshellarg(base_path(R6M_LIB)),
    ], $define, [$body]));
    $proc = proc_open(['bash', '-c', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd ?? base_path(), $env + ['PATH' => (string) getenv('PATH')]);
    $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($proc), (string) $out];
}

function r6mSwitch(string $dir, string $content, int $mode = 0600): string
{
    $file = $dir.'/migrator.conf';
    file_put_contents($file, $content);
    chmod($file, $mode);

    return $file;
}

function r6mValid(array $override = []): string
{
    $values = array_replace([
        'DMS_R6_MIGRATOR' => '1',
        'DMS_R6_MIGRATION_OS_USER' => 'r6m-mig',
        'DMS_MIGRATE_SOCKET_DIR' => '/run/r6m-socket',
        'DMS_MIGRATE_PORT' => '5432',
        'DMS_MIGRATE_DATABASE' => 'r6m_db',
        'DMS_MIGRATE_USERNAME' => 'r6m_migrator',
        'DMS_MIGRATE_OWNER_ROLE' => 'r6m_owner',
        'DMS_PRIVILEGE_RUNTIME_ROLE' => 'r6m_runtime',
    ], $override);

    return implode("\n", array_map(fn ($k, $v) => "{$k}={$v}", array_keys($values), $values))."\n";
}

/**
 * A fixture account database behind stand-ins for `id` and `getent`. The runtime
 * user is `rt` (group `rtgroup`, gid 2001); `r6m-mig` is a valid migration account;
 * `postgres` (the server account) has the test user's uid, so a socket the test
 * creates is "the server's".
 */
function r6mAccounts(): string
{
    $dir = r6mTmp();
    $uid = r6mUid();
    $gid = r6mGid();
    file_put_contents($dir.'/passwd', implode("\n", [
        'root:x:0:0::/root:/bin/bash',
        'nobody:x:65534:65534::/nonexistent:/usr/sbin/nologin',
        "postgres:x:{$uid}:2019::/var/lib/postgresql:/bin/bash",
        'rt:x:2001:2001::/home/rt:/bin/bash',
        'r6m-mig:x:2002:2002::/nonexistent:/usr/sbin/nologin',
        'r6m-build:x:2003:2003::/home/b:/usr/sbin/nologin',
        'r6m-alias:x:2001:2010::/x:/usr/sbin/nologin',
        'r6m-shell:x:2004:2004::/home/s:/bin/bash',
        'r6m-primary:x:2005:2001::/x:/usr/sbin/nologin',
        'r6m-suppl:x:2006:2006::/x:/usr/sbin/nologin',
        'r6m-shared:x:2007:2008::/x:/usr/sbin/nologin',
        'r6m-other:x:2009:2008::/x:/usr/sbin/nologin',
        'r6m-member:x:2011:2011::/x:/usr/sbin/nologin',
        'r6m-builduid:x:2003:2012::/x:/usr/sbin/nologin',
        'r6m-dup1:x:2013:2013::/x:/usr/sbin/nologin',
        'r6m-dup2:x:2013:2014::/x:/usr/sbin/nologin',
        "r6m-ingroup:x:2015:{$gid}::/x:/usr/sbin/nologin",
        "r6m-sockowner:x:{$uid}:2016::/x:/usr/sbin/nologin",
        'r6m-extra:x:2017:2017::/x:/usr/sbin/nologin',
    ])."\n");
    file_put_contents($dir.'/group', implode("\n", [
        'root:x:0:',
        'nogroup:x:65534:',
        'rtgroup:x:2001:',
        'r6m-mig:x:2002:',
        'r6m-build:x:2003:',
        'r6m-shell:x:2004:',
        'r6m-suppl:x:2006:',
        'rtalias:x:2001:r6m-suppl',
        'shared8:x:2008:',
        'r6m-member:x:2011:intruder',
        'r6m-dup1:x:2013:',
        'r6m-extra:x:2017:',
        'docker:x:2018:r6m-extra',
    ])."\n");
    $p = escapeshellarg($dir.'/passwd');
    $g = escapeshellarg($dir.'/group');

    return <<<BASH
id() {
  local opt="\$1"; shift; [ "\${1:-}" = -- ] && shift; local u="\${1:-}" line pg
  line="\$(awk -F: -v u="\$u" '\$1 == u' {$p})"; [ -n "\$line" ] || return 1
  case "\$opt" in
    -u) printf '%s\\n' "\$(printf '%s' "\$line" | cut -d: -f3)" ;;
    -g) printf '%s\\n' "\$(printf '%s' "\$line" | cut -d: -f4)" ;;
    -G) pg="\$(printf '%s' "\$line" | cut -d: -f4)"
        printf '%s%s\\n' "\$pg" "\$(awk -F: -v u="\$u" -v g="\$pg" '{ n = split(\$4, m, ","); for (i = 1; i <= n; i++) if (m[i] == u && \$3 != g) printf " %s", \$3 }' {$g})" ;;
    *) return 2 ;;
  esac
}
getent() {
  local f; case "\$1" in passwd) f={$p} ;; group) f={$g} ;; *) return 2 ;; esac
  if [ -z "\${2:-}" ]; then cat "\$f"; else awk -F: -v k="\$2" '\$1 == k { print; found = 1 } END { exit !found }' "\$f"; fi
}
BASH;
}

// ── The switch file ──────────────────────────────────────────────────────────

it('keeps today\'s migrate when the switch file is absent or off', function (?string $content) {
    $dir = r6mTmp();
    $file = $content === null ? $dir.'/absent.conf' : r6mSwitch($dir, $content);
    [$code, $out] = r6mRun(r6mAccounts().'
dms_r6_switch_read "$(_dms_r6_trusted_uid)" rt rtgroup; echo "switch=$DMS_R6_MIGRATOR"', ['DMS_R6_SWITCH_FILE' => $file]);

    expect($code)->toBe(0, $out)->and($out)->toContain('switch=0');
})->with(['absent' => [null], 'off' => ["# comment\nDMS_R6_MIGRATOR=0\n"]]);

it('reads a valid switch file without sourcing it', function () {
    $dir = r6mTmp();
    $file = r6mSwitch($dir, r6mValid());
    [$code, $out] = r6mRun(r6mAccounts().'
dms_r6_switch_read "$(_dms_r6_trusted_uid)" rt rtgroup "r6m-build"; echo "switch=$DMS_R6_MIGRATOR user=$DMS_R6_MIGRATION_OS_USER port=$DMS_MIGRATE_PORT"', ['DMS_R6_SWITCH_FILE' => $file]);

    expect($code)->toBe(0, $out)->and($out)->toContain('switch=1 user=r6m-mig port=5432');
});

it('takes its fixed values from itself, never from the environment or the environment file (rule 233; review round 2, N7)', function () {
    $dir = r6mTmp();
    file_put_contents($dir.'/env', "DMS_R6_SWITCH_FILE=/tmp/planted.conf\nDMS_R6_CACHE_ROOT=/tmp\nDMS_R6_SWITCH_OWNER_UID=1234\n_DMS_R6_KEYS=APP_KEY\n_DMS_R6_SHARED_ACCOUNTS=\n");
    $show = 'echo "$(_dms_r6_switch_file)|$(_dms_r6_cache_root)|$(_dms_r6_trusted_uid)|$(_dms_r6_server_account)|$(_dms_r6_pg_bindir)|$(_dms_r6_keys | wc -w)|$(_dms_r6_shared_accounts | wc -w)"';
    $proc = proc_open(['bash', '-c', '. '.escapeshellarg(base_path(R6M_LIB)).'; set -a; . '.escapeshellarg($dir.'/env').'; set +a; '.$show],
        [1 => ['pipe', 'w']], $pipes, base_path(),
        ['PATH' => (string) getenv('PATH'), 'DMS_R6_SWITCH_FILE' => '/tmp/planted.conf', 'DMS_R6_CACHE_ROOT' => '/tmp', 'DMS_R6_SWITCH_OWNER_UID' => '1234']);
    $out = trim((string) stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    proc_close($proc);

    expect($out)->toBe('/etc/dms-r6/migrator.conf|/run|0|postgres|/usr/lib/postgresql/16/bin|8|26');
});

it('refuses a switch file it must not trust, and never echoes a value', function (string $content, int $mode, string $reason, string $expectedOwner) {
    $dir = r6mTmp();
    $file = r6mSwitch($dir, $content, $mode);
    $owner = $expectedOwner === 'self' ? r6mUid() : $expectedOwner;
    [$code, $out] = r6mRun(r6mAccounts().'
dms_r6_switch_read "$(_dms_r6_trusted_uid)" rt rtgroup', ['DMS_R6_SWITCH_FILE' => $file, 'DMS_R6_TRUSTED_UID' => $owner]);

    expect($code)->toBe(1, $out)->and($out)->toContain($reason)->and($out)->toContain('NOT GO')
        ->and($out)->not->toContain('r6m_db')->and($out)->not->toContain('r6m_migrator')->and($out)->not->toContain('r6m_owner');
})->with([
    'group-writable' => [r6mValid(), 0620, 'writable by nobody else', 'self'],
    'other-writable' => [r6mValid(), 0602, 'writable by nobody else', 'self'],
    'readable by every account' => [r6mValid(), 0644, 'writable by nobody else', 'self'],
    'another owner' => [r6mValid(), 0600, 'owned by the deploy identity', '0'],
    'an unknown key' => [r6mValid()."APP_KEY=x\n", 0600, 'unknown or malformed line', 'self'],
    'a line without =' => [r6mValid()."DMS_R6_MIGRATOR\n", 0600, 'unknown or malformed line', 'self'],
    'two keys run together (review #14)' => ["DMS_R6_MIGRATOR DMS_R6_MIGRATION_OS_USER=x\n".r6mValid(), 0600, 'unknown or malformed line', 'self'],
    'a key set twice' => [r6mValid()."DMS_MIGRATE_PORT=5433\n", 0600, 'sets DMS_MIGRATE_PORT twice', 'self'],
    'a shell substitution' => [r6mValid(['DMS_MIGRATE_DATABASE' => '$(touch /tmp/r6m-pwned)']), 0600, 'plain character class', 'self'],
    'a space' => [r6mValid(['DMS_MIGRATE_DATABASE' => 'a b']), 0600, 'plain character class', 'self'],
    'a semicolon' => [r6mValid(['DMS_MIGRATE_OWNER_ROLE' => 'x;id']), 0600, 'plain character class', 'self'],
    'an empty value' => [r6mValid(['DMS_MIGRATE_PORT' => '']), 0600, 'plain character class', 'self'],
    'a switch value other than 0 or 1' => [r6mValid(['DMS_R6_MIGRATOR' => '2']), 0600, 'must be 0 or 1', 'self'],
    'a relative socket directory' => [r6mValid(['DMS_MIGRATE_SOCKET_DIR' => 'run/s']), 0600, 'must be absolute', 'self'],
    'a non-numeric port' => [r6mValid(['DMS_MIGRATE_PORT' => '54x']), 0600, 'must be numeric', 'self'],
]);

it('refuses a switch path that is not a regular file, or under a directory another account can write (review #8)', function (string $case) {
    $dir = r6mTmp();
    $real = r6mSwitch($dir, r6mValid());
    $file = match ($case) {
        'symlink' => (function () use ($dir, $real) {
            symlink($real, $dir.'/link.conf');

            return $dir.'/link.conf';
        })(),
        'directory' => (function () use ($dir) {
            mkdir($dir.'/d.conf', 0700);

            return $dir.'/d.conf';
        })(),
        'group-writable parent' => (function () use ($dir, $real) {
            chmod($dir, 0770);

            return $real;
        })(),
    };
    [$code, $out] = r6mRun(r6mAccounts().'
dms_r6_switch_read "$(_dms_r6_trusted_uid)" rt rtgroup', ['DMS_R6_SWITCH_FILE' => $file]);

    expect($code)->toBe(1, $out)->and($out)->toContain($case === 'group-writable parent' ? 'a directory above the migrator switch file' : 'not a regular file');
})->with(['symlink', 'directory', 'group-writable parent']);

it('refuses a missing key once the switch is on', function (string $key) {
    $dir = r6mTmp();
    $lines = array_filter(explode("\n", r6mValid()), fn (string $l) => $l !== '' && ! str_starts_with($l, $key.'='));
    $file = r6mSwitch($dir, implode("\n", $lines)."\n");
    [$code, $out] = r6mRun(r6mAccounts().'
dms_r6_switch_read "$(_dms_r6_trusted_uid)" rt rtgroup', ['DMS_R6_SWITCH_FILE' => $file]);

    expect($code)->toBe(1, $out)->and($out)->toContain("{$key} is missing");
})->with(['DMS_R6_MIGRATION_OS_USER', 'DMS_MIGRATE_SOCKET_DIR', 'DMS_MIGRATE_PORT', 'DMS_MIGRATE_DATABASE', 'DMS_MIGRATE_USERNAME', 'DMS_MIGRATE_OWNER_ROLE', 'DMS_PRIVILEGE_RUNTIME_ROLE']);

// ── The migration account (OD-R6-1, F1-B, review #3, #9; round 2 N11) ───────

it('refuses a migration account that is not its own dedicated, unprivileged, login-less account', function (string $account, string $reason) {
    $dir = r6mTmp();
    $file = r6mSwitch($dir, r6mValid(['DMS_R6_MIGRATION_OS_USER' => $account]));
    [$code, $out] = r6mRun(r6mAccounts().'
dms_r6_switch_read "$(_dms_r6_trusted_uid)" rt rtgroup "r6m-build"', ['DMS_R6_SWITCH_FILE' => $file]);

    expect($code)->toBe(1, $out)->and($out)->toContain($reason)->and($out)->toContain('NOT GO');
})->with([
    'an unknown account' => ['r6m-no-such-user', 'does not exist'],
    'root' => ['root', 'its own unprivileged account'],
    'the runtime user' => ['rt', 'its own unprivileged account'],
    'another name for the runtime uid' => ['r6m-alias', 'its own unprivileged account'],
    'a shared system account' => ['nobody', 'shared, system, build or admin account'],
    'the server account' => ['postgres', 'shared, system, build or admin account'],
    'the build identity' => ['r6m-build', 'shared, system, build or admin account'],
    'the build identity\'s uid under another name' => ['r6m-builduid', 'share a uid with a shared, system, build or admin account'],
    'a second name for its own uid' => ['r6m-dup1', 'another account shares the migration OS account\'s uid'],
    'a login shell' => ['r6m-shell', 'no login shell'],
    'the runtime group as primary group' => ['r6m-primary', 'must not be in the runtime group'],
    'the runtime gid as a supplementary group under another name' => ['r6m-suppl', 'must not be in the runtime group'],
    'any other supplementary group (round 2, N11)' => ['r6m-extra', 'no supplementary group'],
    'a primary group another account also has' => ['r6m-shared', 'a primary group of its own'],
    'a primary group with another member' => ['r6m-member', 'a primary group of its own'],
]);

it('refuses to check accounts when the name service has sources beyond local files (round 2, N11)', function () {
    $dir = r6mTmp();
    file_put_contents($dir.'/nsswitch.conf', "passwd: files sss\ngroup: files sss\n");
    $file = r6mSwitch($dir, r6mValid());
    [$code, $out] = r6mRun(r6mAccounts().'
dms_r6_switch_read "$(_dms_r6_trusted_uid)" rt rtgroup', ['DMS_R6_SWITCH_FILE' => $file, 'DMS_R6_NSSWITCH_FILE' => $dir.'/nsswitch.conf']);

    expect($code)->toBe(1, $out)->and($out)->toContain('sources beyond local files');
});

// ── The socket the migration account connects to (review #2; round 2 N8, N9) ─

it('accepts only a migration socket nobody else can plant', function (string $case, string $runtime, ?string $reason) {
    $dir = r6mTmp();
    $server = null;
    $socketDir = $dir;
    $env = [];
    if ($case === 'a regular file') {
        file_put_contents($dir.'/.s.PGSQL.5432', '');
    } elseif ($case !== 'no socket') {
        $server = stream_socket_server('unix://'.$dir.'/.s.PGSQL.5432', $errno, $errstr);
        expect($server)->not->toBeFalse($errstr);
    }
    if ($case === 'an other-writable directory') {
        chmod($dir, 0703);
    } elseif ($case === 'a group-writable directory of the runtime\'s group') {
        chmod($dir, 0770);
    } elseif ($case === 'a symlinked socket directory') {
        symlink($dir, $dir.'-link');
        $socketDir = $dir.'-link';
    } elseif ($case === 'a socket another account serves') {
        $env['DMS_R6_SERVER_ACCOUNT'] = 'r6m-build';
    }
    try {
        [$code, $out] = r6mRun(r6mAccounts().'
_dms_r6_socket_check '.escapeshellarg($socketDir).' 5432 r6m-mig '.$runtime, $env);
    } finally {
        if (is_resource($server)) {
            fclose($server);
        }
        @unlink($dir.'/.s.PGSQL.5432');
        @unlink($dir.'-link');
    }

    if ($reason === null) {
        expect($code)->toBe(0, $out);
    } else {
        expect($code)->toBe(1, $out)->and($out)->toContain($reason);
    }
})->with([
    'a server socket in a private directory' => ['ok', 'rt', null],
    'no socket' => ['no socket', 'rt', 'not a server socket'],
    'a regular file' => ['a regular file', 'rt', 'not a server socket'],
    'an other-writable directory' => ['an other-writable directory', 'rt', 'can be replaced or written by another account'],
    'a group-writable directory of the runtime\'s group' => ['a group-writable directory of the runtime\'s group', 'r6m-ingroup', 'writable by a group of'],
    'a socket the runtime user owns' => ['ok', 'r6m-sockowner', 'belongs to the migration account or the runtime user'],
    'a symlinked socket directory (round 2, N8)' => ['a symlinked socket directory', 'rt', 'canonical path'],
    'a socket another account serves (round 2, N9)' => ['a socket another account serves', 'rt', 'not owned by the PostgreSQL server account'],
]);

// ── No runtime secret reaches the migration account (review #1, #10; round 2 N6) ─

/** A fake runuser (perl, so entries a shell would drop are recorded too). */
function r6mFakeRunuser(string $dir): string
{
    mkdir($dir.'/bin', 0700);
    file_put_contents($dir.'/bin/runuser', "#!/usr/bin/perl\nopen(my \$e, '>', ".var_export($dir.'/env.log', true).");\nprint \$e \"\$_=\$ENV{\$_}\\n\" for sort keys %ENV;\nopen(my \$a, '>', ".var_export($dir.'/argv.log', true).");\nprint \$a \"\$_\\n\" for @ARGV;\n");
    chmod($dir.'/bin/runuser', 0755);

    return $dir.'/bin:'.getenv('PATH');
}

it('clears root\'s environment before the uid switch, and passes the allowlist in the environment, never on a command line', function () {
    $dir = r6mTmp();
    [$code, $out] = r6mRun('
export APP_KEY=base64:r6m-secret-key DB_PASSWORD=r6m-secret-password R6M_OTHER=x
r6m_exported() { :; }; export -f r6m_exported
_DMS_R6_ALLOW=(PATH=/usr/local/bin:/usr/bin:/bin DB_MIGRATE_OWNER_ROLE=r6m_owner)
_dms_r6_as_migrator r6m-mig php artisan migrate --database=pgsql_migrate --force', ['PATH' => r6mFakeRunuser($dir)]);

    $env = (string) file_get_contents($dir.'/env.log');
    $names = array_values(array_filter(array_map(fn (string $l) => explode('=', $l, 2)[0], explode("\n", trim($env)))));
    $argv = explode("\n", trim((string) file_get_contents($dir.'/argv.log')));

    expect($code)->toBe(0, $out)
        ->and($env)->not->toContain('r6m-secret')->and($env)->not->toContain('R6M_OTHER')->and($env)->not->toContain('BASH_FUNC')
        ->and($env)->toContain('DB_MIGRATE_OWNER_ROLE=r6m_owner')->and($env)->toContain('PATH=/usr/local/bin:/usr/bin:/bin')
        ->and(array_values(array_diff($names, ['_'])))->toBe(['DB_MIGRATE_OWNER_ROLE', 'PATH'])
        ->and($argv)->toBe(['-u', 'r6m-mig', '--', 'php', 'artisan', 'migrate', '--database=pgsql_migrate', '--force']);
});

it('refuses the hop when an environment entry cannot be removed by the shell (round 2, N6)', function () {
    $dir = r6mTmp();
    [$code, $out] = r6mRun('
_DMS_R6_ALLOW=(PATH=/usr/local/bin:/usr/bin:/bin)
_dms_r6_as_migrator r6m-mig php artisan migrate --database=pgsql_migrate --force', ['PATH' => r6mFakeRunuser($dir), 'DB-PASSWORD' => 'r6m-secret-password']);

    expect($code)->not->toBe(0)->and($out)->toContain('the environment could not be cleared')
        ->and(is_file($dir.'/env.log'))->toBeFalse();
});

// ── Nothing of the migration account outlives a step (round 2, N5) ───────────

it('kills and refuses what the migration account leaves behind: processes, cron/at/linger entries, files in shared directories, database sessions (round 2 N5; round 3 R3-2, R3-4)', function (string $case, string $account, ?string $reason) {
    $dir = r6mTmp();
    mkdir($dir.'/spool', 0700);
    mkdir($dir.'/shared', 0700);
    $bin = r6mPsql($dir, '0', 0, null, '7712|r6m_app_db|1700000000|r6m_app_login|r6m_app_login', $case === 'a database session' ? '1' : '0');
    $count = escapeshellarg($dir.'/pgrep.count');
    $body = r6mAccounts()."\nDMS_MIGRATE_USERNAME=r6m_migrator\nsleep() { :; }";
    $body .= match ($case) {
        // Found until pkill ran once.
        'a running process' => "\npgrep() { [ -e {$count} ] && return 1; return 0; }\npkill() { echo \"PKILL \$*\" >> ".escapeshellarg($dir.'/pkill.log')."; : > {$count}; }",
        'a process check that errors' => "\npgrep() { return 2; }",
        default => "\npgrep() { return 1; }",
    };
    if ($case === 'a cron entry') {
        touch($dir.'/spool/'.$account);
    } elseif ($case === 'a file in a shared directory') {
        touch($dir.'/shared/left-behind');
    }
    [$code, $out] = r6mRun($body."\n_dms_r6_no_migrator_process {$account}", ['DMS_R6_SPOOL_DIRS' => $dir.'/spool', 'DMS_R6_WRITABLE_DIRS' => $dir.'/shared', 'DMS_R6_PG_BINDIR' => $bin], $dir);

    if ($reason === null) {
        expect($code)->toBe(0, $out);
    } else {
        expect($code)->toBe(1, $out)->and($out)->toContain($reason)->and($out)->toContain('NOT GO');
    }
    if ($case === 'a running process') {
        expect((string) file_get_contents($dir.'/pkill.log'))->toContain('PKILL -KILL -u 2002')->and((string) file_get_contents($dir.'/pkill.log'))->toContain('PKILL -KILL -U 2002');
    }
    if ($case === 'a database session' || $reason === null) {
        // The login name travels on stdin, never on psql's command line.
        expect((string) file_get_contents($dir.'/psql-sql.log'))->toContain("usename = 'r6m_migrator'")
            ->and((string) file_get_contents($dir.'/psql-argv.log'))->not->toContain('r6m_migrator');
    }
})->with([
    'nothing left' => ['clean', 'r6m-mig', null],
    'a running process' => ['a running process', 'r6m-mig', 'was running — killed'],
    'a process check that errors (never read as "none")' => ['a process check that errors', 'r6m-mig', 'process check for the migration OS account failed'],
    'a cron entry' => ['a cron entry', 'r6m-mig', 'cron, at or linger entry'],
    // The fixture account with the test user's uid owns the file the test creates.
    'a file in a shared directory' => ['a file in a shared directory', 'r6m-sockowner', 'remains in a shared directory'],
    'a database session' => ['a database session', 'r6m-mig', 'database session of the migration login remains open'],
]);

it('accepts only local name-service sources, whatever the spacing (round 3, R3-7)', function (string $nsswitch, bool $accepted) {
    $dir = r6mTmp();
    file_put_contents($dir.'/nsswitch.conf', $nsswitch);
    [$code, $out] = r6mRun('_dms_r6_local_accounts_only', ['DMS_R6_NSSWITCH_FILE' => $dir.'/nsswitch.conf']);

    expect($code)->toBe($accepted ? 0 : 1, $out);
})->with([
    'files systemd, with an action' => ["passwd: files systemd\ngroup: files [NOTFOUND=return] systemd\nhosts: files dns\n", true],
    'ldap with no space after the colon' => ["passwd:ldap files\n", false],
    'compat (NIS + entries)' => ["passwd: compat\n", false],
    'sss on group' => ["passwd: files\ngroup: files sss\n", false],
]);

it('locks its fixed values against a later file that redefines them (round 3, R3-6)', function () {
    $dir = r6mTmp();
    file_put_contents($dir.'/env', "_dms_r6_switch_file() { printf '%s\\n' /tmp/planted.conf; }\n");
    $proc = proc_open(['bash', '-c', '. '.escapeshellarg(base_path(R6M_LIB)).'; dms_r6_lock_constants; set -a; . '.escapeshellarg($dir.'/env').' 2>/dev/null; set +a; _dms_r6_switch_file'],
        [1 => ['pipe', 'w']], $pipes, base_path(), ['PATH' => (string) getenv('PATH')]);
    $out = trim((string) stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    proc_close($proc);

    expect($out)->toBe('/etc/dms-r6/migrator.conf');
});

it('locks the F-PB8-2 comparison functions too (review L-6)', function (string $function) {
    $proc = proc_open(['bash', '-c', '. '.escapeshellarg(base_path('scripts/lib/runtime-privsep.sh')).'; . '.escapeshellarg(base_path(R6M_LIB)).'; dms_r6_lock_constants; eval "'.$function.'() { return 0; }" 2>/dev/null && echo REDEFINED || echo LOCKED'],
        [1 => ['pipe', 'w']], $pipes, base_path(), ['PATH' => (string) getenv('PATH')]);
    $out = trim((string) stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    proc_close($proc);

    expect($out)->toBe('LOCKED');
})->with(['_dms_r6_session_identity_expected', '_dms_r6_session_identity_agrees', '_dms_r6_runtime_role_sql',
    '_dms_r6_cached_db_url_php', '_dms_r6_cached_db_url_state', '_dms_r6_db_url_guard', '_dms_r6_effective_url_check']);

// ── The migrate step ─────────────────────────────────────────────────────────

const R6M_PRIVATE = 'storage/app/private';

/** Stand-ins that record every command the step would run. */
function r6mStubs(string $log, array $o = []): string
{
    $id = 'identity='.str_repeat('a', 64);
    $o += ['split' => 'auto', 'idMig' => $id, 'idRt' => $id, 'sessRt' => r6mSession('r6m_app_login'), 'urlState' => 'url_state=empty', 'cachedUrl' => 'cached_url=absent', 'migrate' => 0, 'apply' => 0, 'pending' => 0, 'check' => 0,
        'readEnv' => 1, 'readPrivate' => 1, 'readCode' => 0, 'socket' => 0, 'proc' => 0,
        'migIdent' => '7712|r6m_app_db|1700000000|r6m_owner|r6m_migrator'];
    $l = escapeshellarg($log);
    $split = escapeshellarg((string) $o['split']);

    return implode("\n", [
        'dms_privsep_as_runtime() { local u="$1" a; shift; a="$*"; case "$a" in "php -r "*) a="php -r <cached-url-reader>" ;; esac; printf "AS %s: %s\n" "$u" "$a" >> '.$l.';',
        '  case "$*" in',
        '    "php -r "*) echo '.escapeshellarg((string) $o['cachedUrl']).'; return 0 ;;',
        '    *--url-state*) echo '.escapeshellarg((string) $o['urlState']).'; return '.($o['urlStateExit'] ?? match ($o['urlState']) {
            'url_state=empty' => 0, 'url_state=set' => 1, default => 2
        }).' ;;',
        '    *--split-state*) if [ '.$split.' = auto ]; then echo "split=${DMS_R6_MIGRATOR:-0}"; else echo split='.$split.'; fi; return 0 ;;',
        '    *--identity*) echo '.escapeshellarg((string) $o['idRt']).'; return 0 ;;',
        '    *--session-identity*) echo '.escapeshellarg((string) $o['sessRt']).'; return 0 ;;',
        '    *migrate:status*) return '.$o['pending'].' ;;',
        '    *db-privilege-check*) printf "ENV owner=%s runtime=%s\n" "${DB_MIGRATE_OWNER_ROLE:-}" "${DB_PRIVILEGE_RUNTIME_ROLE:-}" >> '.$l.'; return '.$o['check'].' ;;',
        '  esac; return 0; }',
        '_dms_r6_as_migrator() { local u="$1" a; shift; a="$*"; printf "MIG %s: %s | %s\n" "$u" "${a//$\'\\n\'/ }" "${_DMS_R6_ALLOW[*]%%=*}" >> '.$l.';',
        '  case "$*" in',
        '    "test -r .env") return '.$o['readEnv'].' ;;',
        '    "test -r '.R6M_PRIVATE.'") return '.$o['readPrivate'].' ;;',
        '    "test -r artisan"|"test -r vendor/autoload.php") return '.$o['readCode'].' ;;',
        '    "test -r "*|"test -w "*) return 1 ;;',
        '    */psql\ -X*) printf "%s\n" "${_DMS_R6_ALLOW[*]}" >> '.escapeshellarg($log.'.allow').'; echo '.escapeshellarg((string) $o['migIdent']).'; return 0 ;;',
        '    *--identity*) echo '.escapeshellarg((string) $o['idMig']).'; return 0 ;;',
        '    *"migrate --database=pgsql_migrate --force") return '.$o['migrate'].' ;;',
        '    *db-privilege-apply*) return '.$o['apply'].' ;;',
        '  esac; return 0; }',
        '_dms_r6_socket_check() { printf "SOCKET\n" >> '.$l.'; [ '.$o['socket'].' = 0 ] || echo "r6-migrate: the migration socket is refused — NOT GO" >&2; return '.$o['socket'].'; }',
        '_dms_r6_no_migrator_process() { printf "NOPROC\n" >> '.$l.'; [ '.$o['proc'].' = 0 ] || echo "r6-migrate: a process of the migration OS account was running — killed — NOT GO" >&2; return '.$o['proc'].'; }',
        'chown() { printf "CHOWN %s\n" "$*" >> '.$l.'; }',
    ]);
}

/** The line `foundation:db-privilege-check --session-identity` prints for a login acting as a role (F-PB8-2). */
function r6mSession(string $login, ?string $acting = null): string
{
    return 'session_identity='.hash('sha256', 'r6-session-identity|'.$login.'|'.($acting ?? $login));
}

function r6mSwitchOn(string $switch = '1', string $runtimeRole = 'r6m_app_login'): string
{
    return 'dms_r6_switch_read() { DMS_R6_MIGRATOR='.$switch.'; DMS_R6_MIGRATION_OS_USER=r6m-mig; DMS_MIGRATE_SOCKET_DIR=/run/r6m-socket; DMS_MIGRATE_PORT=5432;
  DMS_MIGRATE_DATABASE=r6m_db; DMS_MIGRATE_USERNAME=r6m_migrator; DMS_MIGRATE_OWNER_ROLE=r6m_owner; DMS_PRIVILEGE_RUNTIME_ROLE='.$runtimeRole.'; }';
}

function r6mCalls(string $log): array
{
    return is_file($log) ? explode("\n", trim((string) file_get_contents($log))) : [];
}

function r6mCommands(string $log): array
{
    return array_map(fn (string $c) => explode(' | ', $c)[0], r6mCalls($log));
}

const R6M_ISOLATION = [
    'MIG r6m-mig: test -r .env', 'MIG r6m-mig: test -r bootstrap/cache/config.php', 'MIG r6m-mig: test -r '.R6M_PRIVATE,
    'MIG r6m-mig: test -w bootstrap/cache', 'MIG r6m-mig: test -w storage', 'MIG r6m-mig: test -r artisan', 'MIG r6m-mig: test -r vendor/autoload.php',
];

it('runs the caller\'s runtime migrate as the runtime user when the switch is off', function () {
    $dir = r6mTmp();
    $log = $dir.'/calls.log';
    [$code, $out] = r6mRun(r6mStubs($log)."\ndms_r6_migrate rt rtgroup '' '".R6M_PRIVATE."' dms_privsep_as_runtime rt php artisan migrate --force", ['DMS_R6_SWITCH_FILE' => $dir.'/absent.conf']);

    expect($code)->toBe(0, $out)->and($out)->toContain('R6 migrator switch: 0')
        // D-16: the effective configuration's database URL is checked first; then everything as before.
        ->and(r6mCalls($log))->toBe(['AS rt: php artisan foundation:db-privilege-check --url-state', 'AS rt: php artisan foundation:db-privilege-check --split-state', 'AS rt: php artisan migrate --force']);
});

it('proves the database identity, migrates as the migration account with only the allowlist, applies the grants, then checks as the runtime', function () {
    $dir = r6mTmp();
    $log = $dir.'/calls.log';
    [$code, $out] = r6mRun(r6mStubs($log)."\n".r6mSwitchOn()."\ndms_r6_migrate rt rtgroup '' '".R6M_PRIVATE."' php artisan migrate --force", ['DMS_R6_CACHE_ROOT' => $dir]);
    $calls = r6mCalls($log);
    $commands = r6mCommands($log);

    expect($code)->toBe(0, $out)->and($out)->toContain('R6 migrator switch: 1')->and($out)->toContain('GO')
        ->and(array_slice($commands, 0, 3))->toBe(['AS rt: php artisan foundation:db-privilege-check --url-state', 'AS rt: php artisan foundation:db-privilege-check --split-state', 'SOCKET'])
        ->and(array_slice($commands, 3, 7))->toBe(R6M_ISOLATION)
        ->and($commands[10])->toBe('NOPROC')
        ->and($commands[11])->toStartWith('CHOWN -h -- r6m-mig '.$dir.'/dms-r6-migrate.')
        ->and(array_slice($commands, 12))->toBe([
            'MIG r6m-mig: php artisan foundation:db-privilege-check --identity --database=pgsql_migrate',
            'AS rt: php artisan foundation:db-privilege-check --identity',
            'AS rt: php artisan foundation:db-privilege-check --session-identity',
            'NOPROC',
            'MIG r6m-mig: php artisan migrate --database=pgsql_migrate --force',
            'NOPROC',
            'MIG r6m-mig: php artisan foundation:db-privilege-apply --apply',
            'NOPROC',
            'AS rt: php artisan migrate:status --pending=1',
            'AS rt: php artisan foundation:db-privilege-check',
            'ENV owner=r6m_owner runtime=r6m_app_login',
        ]);

    // The migration process sees exactly the allowlist: no secret, every cache path redirected, the array store.
    $migrate = collect($calls)->first(fn (string $c) => str_contains($c, 'migrate --database=pgsql_migrate --force'));
    expect(explode(' ', explode(' | ', $migrate)[1]))->toBe(['PATH', 'HOME', 'APP_ENV', 'LOG_CHANNEL', 'CACHE_STORE', 'QUEUE_CONNECTION', 'SESSION_DRIVER', 'DB_CONNECTION',
        'DB_MIGRATE_SOCKET_DIR', 'DB_MIGRATE_PORT', 'DB_MIGRATE_DATABASE', 'DB_MIGRATE_USERNAME', 'DB_MIGRATE_OWNER_ROLE', 'DB_PRIVILEGE_RUNTIME_ROLE',
        'APP_CONFIG_CACHE', 'APP_SERVICES_CACHE', 'APP_PACKAGES_CACHE', 'APP_ROUTES_CACHE', 'APP_EVENTS_CACHE'])
        ->and(implode("\n", $calls))->not->toContain('r6m_db')
        ->and(glob($dir.'/dms-r6-migrate.*'))->toBe([]);
});

it('stops the deploy before smoke on every failure of the migrate step, and leaves no cache directory', function (array $o, string $reason, ?string $lastCommand) {
    $dir = r6mTmp();
    $log = $dir.'/calls.log';
    [$code, $out] = r6mRun(r6mStubs($log, $o)."\n".r6mSwitchOn()."\ndms_r6_migrate rt rtgroup '' '".R6M_PRIVATE."' php artisan migrate --force", ['DMS_R6_CACHE_ROOT' => $dir]);
    $commands = r6mCommands($log);

    expect($code)->toBe(1, $out)->and($out)->toContain($reason)->and($out)->toContain('NOT GO')
        ->and(glob($dir.'/dms-r6-migrate.*'))->toBe([]);
    if ($lastCommand !== null) {
        expect(end($commands))->toBe($lastCommand);
    }
})->with([
    'the socket is not trusted' => [['socket' => 1], 'the migration socket is refused', 'SOCKET'],
    'the migration account can read the environment file' => [['readEnv' => 0], 'can read the environment file', 'MIG r6m-mig: test -r .env'],
    'the migration account can read a private path (round 2, N12)' => [['readPrivate' => 0], 'can read '.R6M_PRIVATE, 'MIG r6m-mig: test -r '.R6M_PRIVATE],
    'the migration account cannot read the code' => [['readCode' => 1], 'cannot read the application code', 'MIG r6m-mig: test -r artisan'],
    'a process of the migration account (round 2, N5)' => [['proc' => 1], 'was running — killed', 'NOPROC'],
    'another database' => [['idMig' => 'identity='.str_repeat('b', 64)], 'does not reach the runtime\'s database', 'AS rt: php artisan foundation:db-privilege-check --identity'],
    'no identity' => [['idMig' => 'identity=unknown', 'idRt' => 'identity=unknown'], 'does not reach the runtime\'s database', 'AS rt: php artisan foundation:db-privilege-check --identity'],
    'the migration fails' => [['migrate' => 1], 'failed (exit 1)', 'NOPROC'],
    'the grants fail' => [['apply' => 1], 'failed (exit 1)', 'NOPROC'],
    'a migration still pending for the runtime' => [['pending' => 1], 'still has pending migrations', 'AS rt: php artisan migrate:status --pending=1'],
    'drift (exit 1)' => [['check' => 1], 'does not match the role separation', 'ENV owner=r6m_owner runtime=r6m_app_login'],
    'cannot verify (exit 2)' => [['check' => 2], 'does not match the role separation', 'ENV owner=r6m_owner runtime=r6m_app_login'],
]);

it('refuses before migrating when the switch disagrees with the database (OD-R6-2 v5 A4)', function (string $switch, string $split, string $reason) {
    $dir = r6mTmp();
    $log = $dir.'/calls.log';
    [$code, $out] = r6mRun(r6mStubs($log, ['split' => $split])."\n".r6mSwitchOn($switch)."\ndms_r6_migrate rt rtgroup '' '".R6M_PRIVATE."' php artisan migrate --force", ['DMS_R6_CACHE_ROOT' => $dir]);

    expect($code)->toBe(1, $out)->and($out)->toContain($reason)->and($out)->toContain('NOT GO')
        // D-16's effective-URL check comes first, then the split probe refuses.
        ->and(r6mCalls($log))->toBe(['AS rt: php artisan foundation:db-privilege-check --url-state', 'AS rt: php artisan foundation:db-privilege-check --split-state']);
})->with([
    'switch off, database split' => ['0', '1', 'the migrator switch is off but the database is already split'],
    'switch on, database not split' => ['1', '0', 'the migrator switch is on but the database is not split yet'],
    'split state unknown' => ['0', 'unknown', 'cannot be determined'],
    'a probe answer that is not a state' => ['0', '0 trailing', 'cannot be determined'],
]);

// ── The preflight, before the first mutation, without application code ──────

/**
 * A fake psql that records its environment and argv, answers the identity query
 * with $identity and anything else with $answer (exit $exit); and an environment
 * file in $envDir (default $dir) with the runtime's synthetic database identity.
 */
function r6mPsql(string $dir, string $answer, int $exit = 0, ?string $envDir = null, string $identity = '7712|r6m_app_db|1700000000|r6m_app_login|r6m_app_login', string $sessions = '0', string $role = 'true', string $envExtra = '', string $version = 'psql (PostgreSQL) 16.15'): string
{
    // Returned: the pinned client directory (DMS_R6_PG_BINDIR); the client is never found through PATH (rule 235).
    @mkdir($dir.'/bin', 0700);
    // The SQL arrives on stdin (never on the command line): the fake answers by what it reads.
    // --version is answered first: A26 item 5 checks the client before any query, and cat would otherwise wait.
    file_put_contents($dir.'/bin/psql', implode("\n", [
        '#!/bin/sh',
        'if [ "$1" = "--version" ]; then printf \'%s\\n\' '.escapeshellarg($version).'; exit 0; fi',
        'env > '.escapeshellarg($dir.'/psql-env.log'),
        'printf \'%s\\n\' "$@" > '.escapeshellarg($dir.'/psql-argv.log'),
        'sql="$(cat)"',
        'printf \'%s\\n\' "$sql" >> '.escapeshellarg($dir.'/psql-sql.log'),
        'case "$sql" in',
        '  *r6-runtime-role*) printf \'%s\\n\' '.escapeshellarg($role).' ;;',
        '  *pg_control_system*) printf \'%s\\n\' '.escapeshellarg($identity).' ;;',
        '  *pg_stat_activity*) printf \'%s\\n\' '.escapeshellarg($sessions).' ;;',
        '  *) printf \'%s\\n\' '.escapeshellarg($answer).' ;;',
        'esac',
        'exit '.$exit,
    ])."\n");
    chmod($dir.'/bin/psql', 0755);
    $env = "DB_HOST=127.0.0.1\nDB_PORT=5432\nDB_DATABASE=r6m_app_db\nDB_USERNAME=r6m_app_login\nDB_PASSWORD=r6m-secret-password\nPGSSLMODE=require\n";
    // A UTF-8 byte-order mark only means something on line 1.
    $env = str_starts_with($envExtra, "\xEF\xBB\xBF") ? $envExtra.$env : $env.$envExtra;
    file_put_contents(($envDir ?? $dir).'/.env', $env);
    chmod(($envDir ?? $dir).'/.env', 0640);

    return $dir.'/bin';
}

it('probes the split state read-only before the first mutation without application code (OD-R6-2 v5 A4)', function (string $switch, string $answer, int $exit, ?string $reason) {
    $dir = r6mTmp();
    $log = $dir.'/calls.log';
    $path = r6mPsql($dir, $answer, $exit);
    [$code, $out] = r6mRun('export PGSERVICE=r6m-planted
'.r6mStubs($log)."\n".r6mSwitchOn($switch)."\ndms_r6_preflight rt rtgroup '' '".R6M_PRIVATE."'", ['DMS_R6_PG_BINDIR' => $path], $dir);

    $env = (string) file_get_contents($dir.'/psql-env.log');
    $argv = (string) file_get_contents($dir.'/psql-argv.log');
    expect($env)->toContain('PGUSER=r6m_app_login')->and($env)->toContain('PGDATABASE=r6m_app_db')
        ->and($env)->toContain('default_transaction_read_only=on')->and($env)->not->toContain('PGSERVICE')
        // A PG* variable the environment file sets is cleared too (round 2, review note).
        ->and($env)->not->toContain('PGSSLMODE')
        ->and($argv)->not->toContain('r6m_app')->and($argv)->not->toContain('r6m-secret')
        // No application code ran: nothing went through the runtime stand-in.
        // (the D-16 cached-configuration reader is inline PHP, not application code)
        ->and(array_filter(r6mCalls($log), fn (string $c) => str_starts_with($c, 'AS ') && $c !== 'AS rt: php -r <cached-url-reader>'))->toBe([]);
    if ($reason === null) {
        expect($code)->toBe(0, $out)->and($out)->toContain('the database state agrees');
    } else {
        expect($code)->toBe(1, $out)->and($out)->toContain($reason)->and($out)->not->toContain('r6m_app');
    }
})->with([
    'switch off, unsplit' => ['0', '0', 0, null],
    'switch on, split' => ['1', '1', 0, null],
    'switch off, already split' => ['0', '1', 0, 'already split'],
    'switch on, not split yet' => ['1', '0', 0, 'not split yet'],
    'mixed ownership' => ['0', 'unknown', 0, 'cannot be determined'],
    'psql fails' => ['0', '0', 2, 'cannot be determined'],
]);

it('checks the pinned psql is PostgreSQL 16 at 16.15 or later before use, and records its path (A26 item 5)', function (string $version, bool $pass) {
    $dir = r6mTmp();
    $log = $dir.'/calls.log';
    $path = r6mPsql($dir, '0', 0, null, '7712|r6m_app_db|1700000000|r6m_app_login|r6m_app_login', '0', 'true', '', $version);
    [$code, $out] = r6mRun(r6mStubs($log)."\n".r6mSwitchOn('0')."\ndms_r6_preflight rt rtgroup '' ''", ['DMS_R6_PG_BINDIR' => $path], $dir);

    if ($pass) {
        expect($code)->toBe(0, $out)->and($out)->toContain('pinned psql path '.$path.'/psql')
            ->and($out)->toContain('the database state agrees');
    } else {
        expect($code)->toBe(1, $out)
            ->and($out)->toContain($version === 'not a version' ? 'cannot verify the pinned PostgreSQL client version' : '16.15 or later')
            ->and(is_file($dir.'/psql-sql.log'))->toBeFalse();
    }
})->with([
    '16.15' => ['psql (PostgreSQL) 16.15', true],
    '16.16 Ubuntu' => ['psql (PostgreSQL) 16.16 (Ubuntu 16.16-0ubuntu0.24.04.1)', true],
    '16.14' => ['psql (PostgreSQL) 16.14', false],
    '15.20' => ['psql (PostgreSQL) 15.20', false],
    'unreadable' => ['not a version', false],
]);

it('reads the pinned psql version strictly (A26 item 5)', function (string $line, int $exit) {
    [$code] = r6mRun('_dms_r6_psql_version_check '.escapeshellarg($line));
    expect($code)->toBe($exit);
})->with([
    ['psql (PostgreSQL) 16.15', 0],
    ['psql (PostgreSQL) 16.15 (Ubuntu 16.15-0ubuntu0.24.04.1)', 0],
    ['psql (PostgreSQL) 16.16', 0],
    ['psql (PostgreSQL) 16.14', 1],
    ['psql (PostgreSQL) 15.20', 1],
    ['psql (PostgreSQL) 17.6', 1],
    ['', 1],
]);

it('runs the PostgreSQL client only from the pinned directory, never through PATH (rule 235)', function (string $case) {
    $dir = r6mTmp();
    $log = $dir.'/calls.log';
    $bin = r6mPsql($dir, '0');
    $env = ['DMS_R6_PG_BINDIR' => $bin];
    if ($case === 'a client on PATH only') {
        $env = ['DMS_R6_PG_BINDIR' => $dir.'/nowhere', 'PATH' => $bin.':'.getenv('PATH')];
    } elseif ($case === 'a writable client') {
        chmod($bin.'/psql', 0777);
    }
    [$code, $out] = r6mRun(r6mStubs($log)."\n".r6mSwitchOn('0')."\ndms_r6_preflight rt rtgroup '' ''", $env, $dir);

    expect($code)->toBe(1, $out)->and($out)->toContain($case === 'a writable client' ? 'can be replaced by another account' : 'missing or not a regular executable file')
        ->and($out)->toContain('cannot be determined')->and(is_file($dir.'/psql-env.log'))->toBeFalse();
})->with(['a client on PATH only', 'a writable client']);

it('checks the migration connection itself in the preflight: same instance and database, the migration login acting as the owner (round 2, N3)', function (string $migIdent, ?string $reason) {
    $dir = r6mTmp();
    $log = $dir.'/calls.log';
    $path = r6mPsql($dir, '1');
    [$code, $out] = r6mRun(r6mStubs($log, ['migIdent' => $migIdent])."\n".r6mSwitchOn()."\ndms_r6_preflight rt rtgroup '' '".R6M_PRIVATE."'", ['DMS_R6_PG_BINDIR' => $path], $dir);
    $commands = r6mCommands($log);

    // D-16: the live compiled configuration's URL is read first (inline PHP as the runtime), then as before.
    expect(array_slice($commands, 0, 3))->toBe(['AS rt: php -r <cached-url-reader>', 'SOCKET', 'NOPROC'])
        ->and(array_slice($commands, 3, 7))->toBe(R6M_ISOLATION)
        ->and($commands[10])->toStartWith('MIG r6m-mig: '.$path.'/psql -X -A -t -q -v ON_ERROR_STOP=1 -c ')
        // The connection values travel in the environment, never on psql's command line.
        ->and(explode(' | ', r6mCalls($log)[10])[1])->toBe('PATH PGHOST PGPORT PGDATABASE PGUSER PGCONNECT_TIMEOUT PGOPTIONS')
        ->and($commands[10])->not->toContain('r6m_owner')->and($commands[10])->not->toContain('r6m_migrator')
        // …and they say what pgsql_migrate will do: log in as the migration login, act as the owner role, read-only.
        ->and((string) file_get_contents($log.'.allow'))->toContain('PGUSER=r6m_migrator')
        ->and((string) file_get_contents($log.'.allow'))->toContain('PGOPTIONS=-c role=r6m_owner -c default_transaction_read_only=on');
    if ($reason === null) {
        expect($code)->toBe(0, $out)->and(end($commands))->toBe('NOPROC');
    } else {
        expect($code)->toBe(1, $out)->and($out)->toContain($reason)->and($out)->not->toContain('r6m_');
    }
})->with([
    'the same instance, as the owner role' => ['7712|r6m_app_db|1700000000|r6m_owner|r6m_migrator', null],
    'another cluster' => ['9999|r6m_app_db|1700000000|r6m_owner|r6m_migrator', 'does not reach the runtime\'s database'],
    'a clone of the cluster (another start time; round 2, N10)' => ['7712|r6m_app_db|1700000099|r6m_owner|r6m_migrator', 'does not reach the runtime\'s database'],
    'another database' => ['7712|r6m_other_db|1700000000|r6m_owner|r6m_migrator', 'does not reach the runtime\'s database'],
    'no answer (peer mapping missing)' => ['psql: error: connection failed', 'does not reach the runtime\'s database'],
    'not acting as the owner role' => ['7712|r6m_app_db|1700000000|r6m_migrator|r6m_migrator', 'act as the owner role'],
]);

it('refuses in the preflight, before probing, when the switch is on and the socket, a process or the isolation fails', function (array $o, string $reason) {
    $dir = r6mTmp();
    $log = $dir.'/calls.log';
    $path = r6mPsql($dir, '1');
    [$code, $out] = r6mRun(r6mStubs($log, $o)."\n".r6mSwitchOn()."\ndms_r6_preflight rt rtgroup '' '".R6M_PRIVATE."'", ['DMS_R6_PG_BINDIR' => $path], $dir);

    expect($code)->toBe(1, $out)->and($out)->toContain($reason)->and(is_file($dir.'/psql-env.log'))->toBeFalse();
})->with([
    'an untrusted socket' => [['socket' => 1], 'the migration socket is refused'],
    'a process of the migration account' => [['proc' => 1], 'was running — killed'],
    'a readable environment file' => [['readEnv' => 0], 'can read the environment file'],
]);

it('never runs an environment file it must not trust: the trust check comes before root reads it (round 2, N1)', function () {
    $dir = r6mTmp();
    $log = $dir.'/calls.log';
    $path = r6mPsql($dir, '0');
    file_put_contents($dir.'/.env', "DB_HOST=127.0.0.1\nX=\$(touch ".escapeshellarg($dir.'/pwned').")\n");
    chmod($dir.'/.env', 0666);
    [$code, $out] = r6mRun(r6mStubs($log)."\n".r6mSwitchOn('0')."\ndms_r6_preflight rt rtgroup '' ''", ['DMS_R6_PG_BINDIR' => $path], $dir);

    // D-16: the guard's trusted read comes first now and refuses before any probe.
    expect($code)->toBe(1, $out)->and($out)->toContain('root will not source it')->and($out)->toContain('cannot be checked for DB_URL')
        ->and(is_file($dir.'/pwned'))->toBeFalse()->and(is_file($dir.'/psql-env.log'))->toBeFalse();
});

it('refuses to read the environment file when the directory above it can be written by another account (round 3, R3-5)', function () {
    $dir = r6mTmp();
    $log = $dir.'/calls.log';
    // The pinned client lives elsewhere (its own directory chain is trusted); only the application directory is open.
    $bin = r6mPsql(r6mTmp(), '0', 0, $dir);
    chmod($dir, 0770);
    [$code, $out] = r6mRun(r6mStubs($log)."\n".r6mSwitchOn('0')."\ndms_r6_preflight rt rtgroup '' ''", ['DMS_R6_PG_BINDIR' => $bin], $dir);

    expect($code)->toBe(1, $out)->and($out)->toContain('the application directory can be written by another account')
        ->and(is_file(dirname($bin).'/psql-env.log'))->toBeFalse();
});

// ── The rollback guard (IAR-A12, OD-R6-2 v5 A12, review #7; round 2 N4) ─────

function r6mRepo(): array
{
    $repo = r6mTmp();
    $git = 'git -C '.escapeshellarg($repo).' -c user.email=t@t -c user.name=t';
    exec($git.' init -q && '.$git.' commit -q --allow-empty -m old');
    $old = trim((string) shell_exec($git.' rev-parse HEAD'));
    mkdir($repo.'/scripts/lib', 0700, true);
    file_put_contents($repo.'/scripts/lib/r6-migrate.sh', "# r6-b4\n");
    exec($git.' add scripts && '.$git.' commit -q -m new');
    $new = trim((string) shell_exec($git.' rev-parse HEAD'));

    return [$repo, $old, $new];
}

it('refuses a rollback below R6-B4 while the switch is on or the database is not unsplit, probing without application code, and only then', function (?string $switchContent, string $target, string $split, ?string $reason) {
    [$repo, $old, $new] = r6mRepo();
    $dir = r6mTmp();
    $file = $switchContent === null ? $dir.'/absent.conf' : r6mSwitch($dir, $switchContent);
    $log = $dir.'/calls.log';
    $path = r6mPsql($dir, $split, 0, $repo);
    [$code, $out] = r6mRun(r6mStubs($log).'
dms_r6_rollback_guard '.($target === 'old' ? $old : $new).' rt', ['DMS_R6_SWITCH_FILE' => $file, 'DMS_R6_PG_BINDIR' => $path], $repo);

    // No application code: the runtime stand-in is never used.
    expect(r6mCalls($log))->toBe([]);
    if ($reason === null) {
        expect($code)->toBe(0, $out);
    } else {
        expect($code)->toBe(1, $out)->and($out)->toContain($reason)->and($out)->toContain('NOT GO');
    }
})->with([
    'switch on, target below R6-B4' => [r6mValid(), 'old', '1', 'switch on'],
    'switch on, target at R6-B4 (the account is not checked: a rollback never migrates through the switch)' => [r6mValid(['DMS_R6_MIGRATION_OS_USER' => 'r6m-gone']), 'new', '1', null],
    'switch off, unsplit, target below R6-B4' => [null, 'old', '0', null],
    'switch off, database split, target below R6-B4' => [null, 'old', '1', 'the database is split'],
    'switch off, split state unknown, target below R6-B4' => [null, 'old', 'unknown', 'cannot be determined'],
    'switch off, database split, target at R6-B4' => [null, 'new', '1', null],
]);

it('refuses a rollback when the switch file must not be trusted', function () {
    [$repo, , $new] = r6mRepo();
    $dir = r6mTmp();
    $file = r6mSwitch($dir, r6mValid(), 0644);
    [$code, $out] = r6mRun(r6mStubs($dir.'/calls.log').'
dms_r6_rollback_guard '.$new.' rt', ['DMS_R6_SWITCH_FILE' => $file], $repo);

    expect($code)->toBe(1, $out)->and($out)->toContain('writable by nobody else');
});

// ── Wiring ────────────────────────────────────────────────────────────────────

it('wires the preflight before the first mutation, the switch into the migrate step and the guard into the rollback', function () {
    $deploy = (string) file_get_contents(base_path('scripts/deploy-vps.sh'));
    $rollback = (string) file_get_contents(base_path('scripts/rollback-vps.sh'));
    $lib = (string) file_get_contents(base_path(R6M_LIB));
    $preflight = strpos($deploy, 'dms_r6_preflight "$RUNTIME_USER" "$RUNTIME_GROUP" "$R6_FORBIDDEN_ACCOUNTS" "${DMS_PRIVATE_PATHS:-}"');

    expect($deploy)->toContain('source "${DEPLOY_TOOLS_DIR}/scripts/lib/r6-migrate.sh"')
        ->and($preflight)->not->toBeFalse()
        ->and($preflight)->toBeLessThan(strpos($deploy, 'echo "== Privilege separation preflight (rule 233) =="'))
        ->and($preflight)->toBeLessThan(strpos($deploy, 'harden-secret-permissions.sh" apply'))
        ->and($preflight)->toBeLessThan(strpos($deploy, 'echo "== Backup DB =="'))
        ->and($preflight)->toBeLessThan(strpos($deploy, 'git merge --ff-only'))
        ->and($deploy)->toContain('R6_FORBIDDEN_ACCOUNTS="${BUILD_USER} ${ADMIN_USER} ${DMS_FORBIDDEN_RUNTIME_USERS:-root www-data}"')
        // The switch-0 migrate is runtime code in the deploy itself (its scanners read real code, never a comment).
        ->and($deploy)->toContain("r6_runtime_migrate() {\n  as_runtime php artisan migrate --force\n}")
        ->and($deploy)->toContain('dms_r6_migrate "$RUNTIME_USER" "$RUNTIME_GROUP" "$R6_FORBIDDEN_ACCOUNTS" "${DMS_PRIVATE_PATHS:-}" r6_runtime_migrate')
        ->and(substr_count($deploy, 'php artisan migrate --force'))->toBe(1)
        ->and(strpos($deploy, 'echo "== Backup DB =="'))->toBeLessThan(strpos($deploy, 'r6_runtime_migrate() {'))
        ->and(strpos($deploy, 'dms_r6_migrate "$RUNTIME_USER"'))->toBeLessThan(strpos($deploy, 'php artisan release:automated-smoke'))
        ->and($deploy)->toContain('--additional-forbidden-users')
        ->and($deploy)->toContain("scripts/lib/r6-migrate.sh\"\ndms_r6_lock_constants\n")
        ->and($rollback)->toContain("scripts/lib/r6-migrate.sh\"\ndms_r6_lock_constants\n")
        // Round 3, R3-6: the rollback re-reads the switch after sourcing the environment file, before its gate.
        ->and(strpos($rollback, 'source ./.env'))->toBeLessThan(strrpos($rollback, '_dms_r6_switch_value_read "$(_dms_r6_trusted_uid)"'))
        ->and(strrpos($rollback, '_dms_r6_switch_value_read "$(_dms_r6_trusted_uid)"'))->toBeLessThan(strrpos($rollback, 'scripts/verify-runtime-isolation.sh'))
        ->and($rollback)->toContain('dms_r6_rollback_guard "$ROLLBACK_TARGET_SHA" "$RUNTIME_USER"')
        ->and(strpos($rollback, 'dms_r6_rollback_guard "$ROLLBACK_TARGET_SHA"'))->toBeLessThan(strpos($rollback, 'dms_privsep_prepare 0 0 "$RUNTIME_USER" "$RUNTIME_GROUP"'))
        ->and(strpos($rollback, 'dms_r6_rollback_guard'))->toBeLessThan(strpos($rollback, 'TARGET_BACKUP_CONFIG='))
        ->and($rollback)->toContain('--additional-forbidden-users')
        // The library is part of the deployment closure, and keeps no fixed value in a variable.
        ->and(config('deployment_entrypoint.execution_closure.closure_members'))->toContain('scripts/lib/r6-migrate.sh')
        ->and($lib)->not->toMatch('/^(DMS_R6_SWITCH_FILE|DMS_R6_CACHE_ROOT|DMS_R6_SWITCH_OWNER_UID|_DMS_R6_KEYS|_DMS_R6_SHARED_ACCOUNTS)=/m')
        ->and($lib)->toContain('chown -h --')
        // The host preflight requires the tools the R6-B4 steps call.
        ->and((string) file_get_contents(base_path('scripts/lib/production-host-preflight.sh')))->toContain('pg_dump psql runuser');
});

it('runs the R6 rollback guard before dms_privsep_prepare, the rollback first mutation (A12 item 1)', function () {
    $rollback = (string) file_get_contents(base_path('scripts/rollback-vps.sh'));
    $guard = strpos($rollback, 'dms_r6_rollback_guard "$ROLLBACK_TARGET_SHA" "$RUNTIME_USER"');
    $prepare = strpos($rollback, 'dms_privsep_prepare 0 0 "$RUNTIME_USER" "$RUNTIME_GROUP"');
    $backup = strpos($rollback, 'echo "== Backup DB before rollback =="');
    $checkout = strpos($rollback, 'git checkout "$ROLLBACK_TARGET_SHA"');

    expect($guard)->not->toBeFalse()
        ->and($prepare)->not->toBeFalse()
        ->and($backup)->not->toBeFalse()
        ->and($checkout)->not->toBeFalse()
        ->and($guard)->toBeLessThan($prepare)
        ->and($guard)->toBeLessThan($backup)
        ->and($guard)->toBeLessThan($checkout);
});

it('runs every isolation-gate hop through the real runuser with an empty environment (round 2, N2)', function () {
    $dir = r6mTmp();
    $gate = (string) file_get_contents(base_path('scripts/verify-runtime-isolation.sh'));
    preg_match('/^_GATE_RUNUSER=.*?\n_gate_as\(\) \{.*?\n\}\n/ms', $gate, $m);
    expect($m)->toHaveKey(0);
    $path = r6mFakeRunuser($dir);

    [$code, $out] = r6mRun("export APP_KEY=base64:r6m-secret-key DB_PASSWORD=r6m-secret-password\n".$m[0]."\n_gate_as r6m-co test -r .env", ['PATH' => $path]);
    $env = (string) file_get_contents($dir.'/env.log');
    $names = array_values(array_diff(array_filter(array_map(fn (string $l) => explode('=', $l, 2)[0], explode("\n", trim($env)))), ['_']));

    expect($code)->toBe(0, $out)
        ->and($names)->toBe(['PATH'])->and($env)->not->toContain('r6m-secret')
        ->and(explode("\n", trim((string) file_get_contents($dir.'/argv.log'))))->toBe(['-u', 'r6m-co', '--', 'test', '-r', '.env']);
});

it('detects extended ACLs, traverse access, primary-group and same-gid accounts in private paths, and strips ACLs only there (F1-B)', function () {
    $gate = (string) file_get_contents(base_path('scripts/verify-runtime-isolation.sh'));
    $privsep = (string) file_get_contents(base_path('scripts/lib/runtime-privsep.sh'));

    expect($gate)->toContain('as their primary group')
        ->and($gate)->toContain('sharing the gid of')
        ->and($gate)->toContain('sources beyond local files')
        ->and($gate)->toContain('getfacl -R -p --skip-base --omit-header')
        ->and($gate)->toContain("grep -c '+\$'")
        ->and($gate)->toContain('CAN traverse')
        ->and($gate)->toContain('CAN read bootstrap/cache/config.php')
        // Round 2, N2: every hop into another account starts from an empty environment, through runuser resolved
        // by absolute path (a hop that cannot start must never read as "cannot read").
        ->and($gate)->toContain('env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin "$_GATE_RUNUSER" -u "$u" -- "$@"')
        ->and(substr_count($gate, 'runuser -u '))->toBe(0)
        // Round 3, R3-3: a check that cannot start as an account fails that account's isolation, never passes it.
        ->and($gate)->toContain("if ! _gate_as \"\$intruder\" true 2>/dev/null; then\n      bad \"a check cannot be run as '\${intruder}' — its isolation is unproven\"");

    // Normalisation strips extended ACLs inside the declared private trees only;
    // F-1 adds the one pre-rebuild strip, of bootstrap/cache, under the same rule.
    preg_match('/dms_privsep_normalize_modes\(\) \{(.*?)\n\}/s', $privsep, $body);
    $loop = substr($body[1], (int) strrpos($body[1], 'for rel in "$@"; do'));
    preg_match('/^dms_privsep_strip_cache_acls\(\) \{(.*?)\n\}/ms', $privsep, $strip);
    expect(substr_count($privsep, 'setfacl'))->toBe(4)
        ->and($loop)->toContain('setfacl -R -b -- "$rel"')
        ->and($strip[1] ?? '')->toContain('[ "$rel" = "bootstrap/cache" ] || continue')
        ->and($strip[1] ?? '')->toContain('setfacl -R -b -- "$rel"');
});

// ── F-1: the compiled configuration under a default ACL (harness run 46367823993) ─

/** A `setfacl` stand-in that records its arguments in $log, and fails when asked. */
function r6mFakeSetfacl(string $dir, string $log, bool $fail = false): string
{
    mkdir($dir.'/acl-bin', 0700, true);
    file_put_contents($dir.'/acl-bin/setfacl', "#!/bin/sh\nprintf 'SETFACL %s\\n' \"\$*\" >> ".escapeshellarg($log)."\nexit ".($fail ? '1' : '0')."\n");
    chmod($dir.'/acl-bin/setfacl', 0755);

    return $dir.'/acl-bin';
}

/** An application directory holding a private bootstrap/cache (2770) and a private storage tree. */
function r6mCacheApp(): string
{
    $app = tempArtifactDir('r6m-f1-', 0755);
    mkdir($app.'/bootstrap/cache', 0700, true);
    mkdir($app.'/storage/app/private', 0700, true);
    chmod($app.'/bootstrap', 0755);
    chmod($app.'/bootstrap/cache', 02770);

    return $app;
}

/** The cache-rebuild block of a script: from its banner up to the next step's banner. */
function r6mRebuildBlock(string $script): string
{
    $code = (string) file_get_contents(base_path($script));
    [$from, $to] = $script === 'scripts/deploy-vps.sh'
        ? ['echo "== Laravel cache rebuild (as PHP-FPM runtime user) =="', 'echo "== Functional runtime permission']
        : ['echo "== Laravel cache rebuild =="', 'echo "== Permissions =="'];
    $start = strpos($code, $from);
    $end = $start === false ? false : strpos($code, $to, $start);
    expect($start)->not->toBeFalse()->and($end)->not->toBeFalse();

    return substr($code, (int) $start, (int) $end - (int) $start);
}

/**
 * Runs a script's real cache-rebuild block as the test user (the runtime): every
 * artisan step is recorded, and `config:cache` writes the compiled configuration
 * the way Laravel does (a plain file write) through the real runtime hop, umask 027.
 */
function r6mRunRebuild(string $script, string $app, string $log, string $path, string $privatePaths = 'storage/app/private bootstrap/cache'): array
{
    $stub = 'as_runtime() {
  printf "RUN %s\n" "$*" >> "$LOG"
  if [ "$*" = "php artisan config:cache" ]; then
    dms_privsep_as_runtime "$RUNTIME_USER" sh -c '."'".'printf "<?php return [];\n" > bootstrap/cache/config.php'."'".'
  fi
}';

    return r6mRun(implode("\n", [
        'RUNTIME_USER='.escapeshellarg(trim((string) shell_exec('id -un'))),
        'DMS_PRIVATE_PATHS='.escapeshellarg($privatePaths),
        $stub,
        r6mRebuildBlock($script),
    ]), ['LOG' => $log, 'PATH' => $path], $app);
}

function r6mFileMode(string $path): string
{
    clearstatcache(true, $path);

    return substr(sprintf('%o', fileperms($path)), -4);
}

/** A PATH holding only the tools the cache-rebuild steps need — no setfacl, no getfacl. */
function r6mNoAclPath(string $dir): string
{
    mkdir($dir.'/no-acl-bin', 0700, true);
    foreach (['bash', 'sh', 'cat', 'id', 'find', 'ls', 'awk', 'grep'] as $tool) {
        symlink(trim((string) shell_exec('command -v '.$tool)), $dir.'/no-acl-bin/'.$tool);
    }

    return $dir.'/no-acl-bin';
}

it('strips the cache ACLs immediately before the rebuild, fails closed, and restricts the compiled configuration after the normalization (F-1)', function (string $script, string $normalized) {
    $code = (string) preg_replace('/^\s*#.*$/m', '', (string) file_get_contents(base_path($script)));
    $read = 'read -r -a cache_private_paths <<< "${DMS_PRIVATE_PATHS:-}"';
    $strip = 'dms_privsep_as_runtime_fn "$RUNTIME_USER" "" dms_privsep_strip_cache_acls "${cache_private_paths[@]}"';
    $guarded = $read."\n"
        .'if ! '.$strip."; then\n"
        .'  echo "FATAL: an extended ACL remains on the configuration cache directory before the cache rebuild — NOT GO" >&2'."\n"
        ."  exit 1\nfi\n";
    $normalize = 'dms_privsep_as_runtime_fn "$RUNTIME_USER" "" dms_privsep_normalize_modes "${private_paths[@]}"';
    $restrict = 'dms_privsep_as_runtime_fn "$RUNTIME_USER" "" dms_privsep_restrict_secret_file bootstrap/cache/config.php';
    $optimize = (int) strpos($code, 'as_runtime php artisan optimize:clear');
    $gate = strpos($code, 'echo "== Verify runtime identity isolation (INFRA-SEC-RUNTIME-1) =="');

    expect(substr_count($code, 'dms_privsep_strip_cache_acls'))->toBe(1)
        ->and(substr_count($code, 'as_runtime php artisan optimize:clear'))->toBe(1)
        ->and(substr_count($code, 'as_runtime php artisan config:cache'))->toBe(1)
        // Nothing runs between the guarded strip and the rebuild (review LOW #1: a
        // surviving ACL stops the run before the compiled configuration exists), and
        // nothing after the last config:clear before it could write that file.
        ->and(substr($code, (int) strpos($code, $read), $optimize - (int) strpos($code, $read)))->toBe($guarded)
        ->and(strrpos(substr($code, 0, $optimize), 'as_runtime php artisan config:clear'))->toBeLessThan(strpos($code, $strip))
        ->and($optimize)->toBeLessThan(strpos($code, 'as_runtime php artisan config:cache'))
        // The restriction follows the normalization directly, by the runtime user...
        ->and(substr_count($code, 'dms_privsep_restrict_secret_file'))->toBe(1)
        ->and(preg_match('/'.preg_quote($normalize, '/').'\n\s*'.preg_quote($restrict, '/').'\n/', $code))->toBe(1)
        // ...and that normalization runs after the rebuild and before the isolation gate.
        ->and($gate)->not->toBeFalse()
        ->and(strpos($code, $normalized, $optimize))->toBeGreaterThan(strpos($code, 'as_runtime php artisan event:cache'))
        ->and(strpos($code, $normalized, $optimize))->toBeLessThan($gate);
})->with([
    'deploy' => ['scripts/deploy-vps.sh', "\nnormalize_runtime_ownership\n"],
    'rollback' => ['scripts/rollback-vps.sh', 'dms_privsep_as_runtime_fn "$RUNTIME_USER" "" dms_privsep_restrict_secret_file'],
]);

it('runs the real rebuild block with the ACL strip first, and the file is written under the umask (F-1)', function (string $script) {
    $app = r6mCacheApp();
    $dir = tempArtifactDir('r6m-f1-tools-');
    $log = $dir.'/calls.log';
    $bin = r6mFakeSetfacl($dir, $log);

    [$code, $out] = r6mRunRebuild($script, $app, $log, $bin.':'.getenv('PATH'));
    $calls = array_values(array_filter(explode("\n", (string) @file_get_contents($log))));

    expect($code)->toBe(0, $out)
        // Exactly one strip, of bootstrap/cache only, before optimize:clear and config:cache.
        ->and($calls[0] ?? '')->toBe('SETFACL -R -b -- bootstrap/cache')
        ->and(array_slice($calls, 1, 2))->toBe(['RUN php artisan optimize:clear', 'RUN php artisan config:cache'])
        ->and(count(array_filter($calls, fn (string $c) => str_starts_with($c, 'SETFACL'))))->toBe(1)
        ->and(r6mFileMode($app.'/bootstrap/cache/config.php'))->toBe('0640');
})->with([
    'deploy' => ['scripts/deploy-vps.sh'],
    'rollback' => ['scripts/rollback-vps.sh'],
]);

// Review LOW #1, the reviewer's reproduction: without the ACL tools a planted
// default ACL survives the strip. The run must stop before `config:cache`, with
// no compiled configuration written, instead of failing later at the gate.
it('stops the real rebuild block before config:cache when an ACL survives without the ACL tools (F-1)', function (string $script) {
    $app = r6mCacheApp();
    if (! testPlantPosixAcl($app.'/bootstrap/cache', true)) {
        test()->markTestSkipped('no way to plant a POSIX ACL here (neither setfacl nor python3 xattr support).');
    }
    $dir = tempArtifactDir('r6m-f1-tools-');
    $log = $dir.'/calls.log';

    [$code, $out] = r6mRunRebuild($script, $app, $log, r6mNoAclPath($dir));

    expect($code)->toBe(1, $out)
        ->and($out)->toContain('bootstrap/cache still carries an extended or default ACL before the cache rebuild')
        ->and($out)->toContain('FATAL: an extended ACL remains on the configuration cache directory before the cache rebuild — NOT GO')
        ->and((string) @file_get_contents($log))->not->toContain('RUN php artisan')
        ->and(file_exists($app.'/bootstrap/cache/config.php'))->toBeFalse();
})->with([
    'deploy' => ['scripts/deploy-vps.sh'],
    'rollback' => ['scripts/rollback-vps.sh'],
]);

it('strips ACLs from bootstrap/cache only, only while it is declared private, and lets what is left decide when the removal fails (F-1)', function () {
    $app = r6mCacheApp();
    $dir = tempArtifactDir('r6m-f1-tools-');
    $log = $dir.'/setfacl.log';
    $me = escapeshellarg(trim((string) shell_exec('id -un')));
    $hop = "dms_privsep_as_runtime_fn {$me} '' dms_privsep_strip_cache_acls";
    $calls = fn () => array_values(array_filter(explode("\n", (string) @file_get_contents($log))));

    $bin = r6mFakeSetfacl($dir, $log);
    [$code, $out] = r6mRun("{$hop} storage/app/private storage/logs", ['PATH' => $bin.':'.getenv('PATH')], $app);
    expect($code)->toBe(0, $out)->and($calls())->toBe([]);

    [$code, $out] = r6mRun("{$hop} storage/app/private bootstrap/cache storage/logs", ['PATH' => $bin.':'.getenv('PATH')], $app);
    expect($code)->toBe(0, $out)->and($calls())->toBe(['SETFACL -R -b -- bootstrap/cache']);

    // A removal that reports an error is not the verdict (review N2): with nothing
    // left the run goes on; with an ACL left it stops (review LOW #1).
    $failing = r6mFakeSetfacl($dir.'/failing', $dir.'/failing.log', true);
    [$code, $out] = r6mRun("{$hop} bootstrap/cache", ['PATH' => $failing.':'.getenv('PATH')], $app);
    expect($code)->toBe(0, $out)
        ->and($out)->toContain('the ACL removal on bootstrap/cache reported an error; what is left decides');
    if (testPlantPosixAcl($app.'/bootstrap/cache', true)) {
        [$code, $out] = r6mRun("{$hop} bootstrap/cache", ['PATH' => $failing.':'.getenv('PATH')], $app);
        expect($code)->toBe(1)
            ->and($out)->toContain('what is left decides')
            ->and($out)->toContain('bootstrap/cache still carries an extended or default ACL before the cache rebuild');
        // Leave the tree clean for the cases below.
        $clean = r6mCacheApp();
        rmdir($app.'/bootstrap/cache');
        rename($clean.'/bootstrap/cache', $app.'/bootstrap/cache');
    }

    // Without the ACL tools and without an ACL, nothing is removed and nothing fails.
    [$code, $out] = r6mRun('PATH='.escapeshellarg(r6mNoAclPath($dir)).'; dms_privsep_strip_cache_acls bootstrap/cache; echo "rc=$?"', [], $app);
    expect($code)->toBe(0, $out)->and(trim($out))->toBe('rc=0');

    // A symlinked cache tree is refused before any ACL call.
    rename($app.'/bootstrap/cache', $app.'/bootstrap/cache-real');
    symlink('cache-real', $app.'/bootstrap/cache');
    file_put_contents($log, '');
    [$code, $out] = r6mRun("{$hop} bootstrap/cache", ['PATH' => $bin.':'.getenv('PATH')], $app);
    expect($code)->toBe(1)
        ->and($out)->toContain('bootstrap/cache is a symlink — NOT GO')
        ->and($calls())->toBe([]);

    $lib = (string) file_get_contents(base_path('scripts/lib/runtime-privsep.sh'));
    preg_match('/^dms_privsep_strip_cache_acls\(\) \{\n.*?^\}$/ms', $lib, $fn);
    expect($fn[0] ?? '')->toContain('refusing to strip runtime ACLs as root (rule 233) — NOT GO');
});

it('restricts the compiled configuration by clearing bits only, never widening it, and refuses a symlink or a non-regular file (F-1)', function () {
    $app = r6mCacheApp();
    $config = $app.'/bootstrap/cache/config.php';
    $me = escapeshellarg(trim((string) shell_exec('id -un')));
    $restrict = fn (string $args) => r6mRun("dms_privsep_as_runtime_fn {$me} '' dms_privsep_restrict_secret_file {$args}", [], $app);

    $cases = [
        0660 => '0640', 0664 => '0640', 0640 => '0640', 0600 => '0600', 0400 => '0400', 0750 => '0640',
        02660 => '0640', 02775 => '0640', 0777 => '0640', 06750 => '0640', 01640 => '0640',
    ];
    foreach ($cases as $created => $expected) {
        @unlink($config);
        file_put_contents($config, "<?php return [];\n");
        chmod($config, $created);
        [$code, $out] = $restrict('bootstrap/cache/config.php');
        expect($code)->toBe(0, $out)->and(r6mFileMode($config))->toBe($expected, sprintf('created %o', $created));
    }

    // A missing file is skipped.
    unlink($config);
    [$code, $out] = $restrict('bootstrap/cache/config.php');
    expect($code)->toBe(0, $out);

    // A symlink is refused and its target is untouched.
    $target = $app.'/elsewhere.txt';
    file_put_contents($target, 'host file');
    chmod($target, 0664);
    symlink('../../elsewhere.txt', $config);
    [$code, $out] = $restrict('bootstrap/cache/config.php');
    expect($code)->toBe(1)
        ->and($out)->toContain('bootstrap/cache/config.php is a symlink — NOT GO')
        ->and(r6mFileMode($target))->toBe('0664');
    unlink($config);

    // Anything but a regular file, a path that leaves the tree, or no file at all is refused.
    mkdir($config, 0770);
    [$code, $out] = $restrict('bootstrap/cache/config.php');
    expect($code)->toBe(1)->and($out)->toContain('is not a regular file — NOT GO');
    [$code, $out] = $restrict('bootstrap/../elsewhere.txt');
    expect($code)->toBe(1)->and($out)->toContain('invalid path')->and(r6mFileMode($target))->toBe('0664');
    [$code, $out] = $restrict('');
    expect($code)->toBe(2)->and($out)->toContain('usage: dms_privsep_restrict_secret_file');

    // Review INFO #4: a chmod that can only clear bits, never a computed numeric mode.
    $lib = (string) file_get_contents(base_path('scripts/lib/runtime-privsep.sh'));
    preg_match('/^dms_privsep_restrict_secret_file\(\) \{\n.*?^\}$/ms', $lib, $fn);
    expect($fn[0] ?? '')->toContain('refusing to restrict runtime file modes as root (rule 233) — NOT GO')
        ->and($fn[0] ?? '')->toContain('chmod u-xs,g-wxs,o-rwx,-t -- "$file"')
        ->and(substr_count($fn[0] ?? '', 'chmod '))->toBe(1)
        ->and($fn[0] ?? '')->not->toContain('stat ')
        ->and($lib)->not->toContain('dms_privsep_restrict_file_mode');
});

// The real kernel behaviour, where the ACL tools exist (the disposable harness
// installs them; a workstation without them skips): a planted default ACL makes
// the compiled configuration 0660 (F-1 reproduced), and the real rebuild block,
// with the real setfacl, writes it 0640 with no extended ACL left.
it('reproduces F-1 under a real default ACL and closes it through the real rebuild block', function (string $script) {
    if (trim((string) shell_exec('command -v setfacl')) === '' || trim((string) shell_exec('command -v getfacl')) === '') {
        test()->markTestSkipped('the ACL tools are not installed; the kernel ACL path cannot be exercised here.');
    }
    $app = r6mCacheApp();
    $me = trim((string) shell_exec('id -un'));
    exec('setfacl -d -m '.escapeshellarg('u:'.$me.':r--').' '.escapeshellarg($app.'/bootstrap/cache').' 2>&1', $o, $rc);
    if ($rc !== 0) {
        test()->markTestSkipped('this filesystem does not take a default ACL.');
    }

    // F-1 reproduced: a plain write under the runtime umask, with the default ACL in place.
    [$code, $out] = r6mRun('dms_privsep_as_runtime '.escapeshellarg($me).' sh -c '.escapeshellarg('printf x > bootstrap/cache/config.php'), [], $app);
    expect($code)->toBe(0, $out)->and(r6mFileMode($app.'/bootstrap/cache/config.php'))->toBe('0660');
    unlink($app.'/bootstrap/cache/config.php');

    $log = tempArtifactDir('r6m-f1-log-').'/calls.log';
    [$code, $out] = r6mRunRebuild($script, $app, $log, (string) getenv('PATH'));
    $acl = trim((string) shell_exec('getfacl -R -p --skip-base --omit-header '.escapeshellarg($app.'/bootstrap/cache').' 2>/dev/null'));

    expect($code)->toBe(0, $out)
        ->and(r6mFileMode($app.'/bootstrap/cache/config.php'))->toBe('0640')
        ->and($acl)->toBe('');
})->with([
    'deploy' => ['scripts/deploy-vps.sh'],
    'rollback' => ['scripts/rollback-vps.sh'],
]);

// Review LOW #3: the provisioning rebuilt the cache through plain runuser, under
// root's umask (022), so the compiled configuration came out 0644 and the
// provisioning's own final `verify-runtime-isolation.sh --require-host` failed.
// It now runs the deploy's three steps: the fail-closed ACL strip, the rebuild
// through the umask-027 runtime hop, and the 0640 restriction.
it('rebuilds the provisioning cache through the umask-027 runtime hop between the ACL strip and the restriction (F-1)', function () {
    $prov = (string) file_get_contents(base_path('scripts/provision-runtime-identity.sh'));
    $code = (string) preg_replace('/^\s*#.*$/m', '', $prov);
    $strip = '( cd "$APP_DIR" && run dms_privsep_as_runtime_fn "$RUNTIME_USER" "" dms_privsep_strip_cache_acls "${PRIVATE_PATHS[@]}" )';
    $restrict = '( cd "$APP_DIR" && run dms_privsep_as_runtime_fn "$RUNTIME_USER" "" dms_privsep_restrict_secret_file bootstrap/cache/config.php )';
    $steps = ['optimize:clear', 'config:cache', 'route:cache', 'view:cache', 'event:cache'];

    expect($code)->not->toContain('runuser -u "$RUNTIME_USER" -- php artisan')
        ->and((new DeploymentRollbackScanner)->privilegeSeparationIssues($prov, false))->toBe([])
        ->and(substr_count($code, $strip))->toBe(1)
        ->and(substr_count($code, $restrict))->toBe(1);
    $previous = strpos($code, $strip);
    foreach ($steps as $step) {
        $at = strpos($code, '( cd "$APP_DIR" && run dms_privsep_as_runtime "$RUNTIME_USER" php artisan '.$step.' )');
        expect($at)->not->toBeFalse($step)->and($at)->toBeGreaterThan($previous, $step);
        $previous = $at;
    }
    expect(strpos($code, $restrict))->toBeGreaterThan($previous)
        ->and(strpos($code, $restrict))->toBeLessThan(strpos($code, 'bash "${SCRIPT_DIR}/verify-runtime-isolation.sh" --app-dir "$APP_DIR" --identity-file "$IDENTITY_FILE" --require-host'));

    // Behaviour: the real block, applied, under root's usual umask 022, with a
    // `php` stand-in that records the umask it runs under and writes the
    // compiled configuration the way Laravel does.
    $start = strpos($prov, 'step "Runtime cache rebuild"');
    $end = $start === false ? false : strpos($prov, "\nlift_maintenance\n", $start);
    preg_match('/^run\(\) \{\n.*?^\}$/ms', $prov, $run);
    expect($start)->not->toBeFalse()->and($end)->not->toBeFalse()->and($run)->toHaveKey(0);

    $app = r6mCacheApp();
    $dir = tempArtifactDir('r6m-f1-prov-');
    $log = $dir.'/calls.log';
    $bin = r6mFakeSetfacl($dir, $log);
    file_put_contents($bin.'/php', "#!/bin/sh\nprintf '%s %s\\n' \"\$(umask)\" \"\$*\" >> ".escapeshellarg($log)."\nif [ \"\$2\" = config:cache ]; then printf '<?php return [];\\n' > bootstrap/cache/config.php; fi\n");
    chmod($bin.'/php', 0755);

    [$exit, $out] = r6mRun(implode("\n", [
        'umask 022',
        'APPLY=1',
        $run[0],
        'step() { echo "== $1 =="; }',
        'APP_DIR='.escapeshellarg($app),
        'RUNTIME_USER='.escapeshellarg(trim((string) shell_exec('id -un'))),
        'PRIVATE_PATHS=(storage/app/private bootstrap/cache)',
        substr($prov, (int) $start, (int) $end - (int) $start),
    ]), ['PATH' => $bin.':'.getenv('PATH')], $app);

    expect($exit)->toBe(0, $out)
        ->and(array_values(array_filter(explode("\n", (string) file_get_contents($log)))))->toBe(array_merge(
            ['SETFACL -R -b -- bootstrap/cache'],
            array_map(fn (string $s) => '0027 artisan '.$s, $steps),
        ))
        ->and(r6mFileMode($app.'/bootstrap/cache/config.php'))->toBe('0640');
});

// ── Review N1: the configuration cache ACL preflight, before the first mutation ─

/** A script's real cache-ACL preflight snippet (its `if ! … fi`), followed by a mutation marker. */
function r6mAclPreflightSnippet(string $script): string
{
    $code = (string) file_get_contents(base_path($script));
    $start = strpos($code, 'if ! dms_privsep_cache_acl_preflight "$RUNTIME_USER"; then');
    $end = $start === false ? false : strpos($code, "\nfi\n", $start);
    expect($start)->not->toBeFalse()->and($end)->not->toBeFalse();

    return substr($code, (int) $start, (int) $end + 4 - (int) $start)."echo FIRST-MUTATION-REACHED\n";
}

function r6mHasAclMark(string $path): bool
{
    clearstatcache(true, $path);

    return str_ends_with(trim(explode(' ', trim((string) shell_exec('ls -ld '.escapeshellarg($path))))[0]), '+');
}

it('runs the configuration cache ACL preflight before every mutation in deploy and rollback, with the switch absent (F-1, review N1)', function (string $script, array $later) {
    $code = (string) preg_replace('/^\s*#.*$/m', '', (string) file_get_contents(base_path($script)));
    $call = 'if ! dms_privsep_cache_acl_preflight "$RUNTIME_USER"; then';
    $at = strpos($code, $call);

    expect(substr_count($code, 'dms_privsep_cache_acl_preflight'))->toBe(1)
        ->and($at)->not->toBeFalse()
        // The library it calls is already sourced; the runtime identity is already resolved.
        ->and(strpos($code, 'source "${DEPLOY_TOOLS_DIR}/scripts/lib/runtime-privsep.sh"'))->toBeLessThan($at)
        ->and(strpos($code, 'RUNTIME_USER="${DMS_RUNTIME_USER'))->toBeLessThan($at);
    foreach ($later as $mutation) {
        expect(strpos($code, $mutation))->not->toBeFalse($mutation)->and($at)->toBeLessThan(strpos($code, $mutation), $mutation);
    }
    // It is not behind the migrator switch: no switch value decides whether it runs.
    expect(substr($code, strrpos(substr($code, 0, (int) $at), "\n") ?: 0, 200))->not->toContain('DMS_R6_MIGRATOR');

    $lib = (string) file_get_contents(base_path('scripts/lib/runtime-privsep.sh'));
    preg_match('/^dms_privsep_cache_acl_preflight\(\) \{\n.*?^\}$/ms', $lib, $fn);
    expect($fn[0] ?? '')->toContain('dms_privsep_as_runtime_fn "$user" "" dms_privsep_strip_cache_acls --evidence-only bootstrap/cache');
})->with([
    'deploy' => ['scripts/deploy-vps.sh', [
        'echo "== Privilege separation preflight (rule 233) =="',
        'harden-secret-permissions.sh" apply',
        'echo "== Backup DB =="',
        'git merge --ff-only',
        'r6_runtime_migrate() {',
    ]],
    'rollback' => ['scripts/rollback-vps.sh', [
        'echo "== Privilege separation preflight (rule 233) =="',
        'dms_r6_rollback_guard "$ROLLBACK_TARGET_SHA"',
        'dms_write_private_dump "${DUMP_STAGING}/dump.sql" pg_dump',
        'git checkout "$ROLLBACK_TARGET_SHA"',
    ]],
]);

it('refuses the run before the first mutation when bootstrap/cache already carries an ACL, and removes nothing (F-1, review N1)', function (string $script, int $exitCode, string $fatal) {
    $app = r6mCacheApp();
    if (! testPlantPosixAcl($app.'/bootstrap/cache', true)) {
        test()->markTestSkipped('no way to plant a POSIX ACL here (neither setfacl nor python3 xattr support).');
    }
    $dir = tempArtifactDir('r6m-f1-pre-');
    $log = $dir.'/calls.log';
    $bin = r6mFakeSetfacl($dir, $log);
    $body = 'RUNTIME_USER='.escapeshellarg(trim((string) shell_exec('id -un')))."\n".r6mAclPreflightSnippet($script);

    [$code, $out] = r6mRun($body, ['PATH' => $bin.':'.getenv('PATH')], $app);

    expect($code)->toBe($exitCode, $out)
        ->and($out)->toContain('bootstrap/cache still carries an extended or default ACL before the first mutation')
        ->and($out)->toContain('remove every ACL from it first, as the runtime user, then run again — NOT GO')
        ->and($out)->toContain($fatal)
        ->and($out)->not->toContain('FIRST-MUTATION-REACHED')
        ->and($out)->not->toContain('DEPLOY_PRIVSEP_CACHE_ACL=NONE')
        // Evidence only: no removal was attempted and the ACL is still there.
        ->and((string) @file_get_contents($log))->toBe('')
        ->and(r6mHasAclMark($app.'/bootstrap/cache'))->toBeTrue();
})->with([
    'deploy' => ['scripts/deploy-vps.sh', 1, 'FATAL: the configuration cache ACL preflight refused the deploy — nothing was changed — NOT GO'],
    'rollback' => ['scripts/rollback-vps.sh', 2, 'FATAL: the configuration cache ACL preflight refused the rollback — nothing was backed up or checked out — NOT GO'],
]);

it('passes a clean cache tree and refuses a symlinked one in the preflight (F-1, review N1)', function (string $script, int $exitCode) {
    $me = 'RUNTIME_USER='.escapeshellarg(trim((string) shell_exec('id -un')))."\n";

    $app = r6mCacheApp();
    [$code, $out] = r6mRun($me.r6mAclPreflightSnippet($script), [], $app);
    expect($code)->toBe(0, $out)
        ->and($out)->toContain('== Configuration cache ACL preflight (R6-B4 F-1, before the first mutation) ==')
        ->and($out)->toContain('DEPLOY_PRIVSEP_CACHE_ACL=NONE')
        ->and($out)->toContain('FIRST-MUTATION-REACHED');

    // Without the ACL tools a clean tree passes too (the kernel's '+' is the evidence).
    $dir = tempArtifactDir('r6m-f1-pre-');
    [$code, $out] = r6mRun($me.r6mAclPreflightSnippet($script), ['PATH' => r6mNoAclPath($dir)], $app);
    expect($code)->toBe(0, $out)->and($out)->toContain('FIRST-MUTATION-REACHED');

    // A missing cache directory holds nothing to inherit.
    rmdir($app.'/bootstrap/cache');
    [$code, $out] = r6mRun($me.r6mAclPreflightSnippet($script), [], $app);
    expect($code)->toBe(0, $out)->and($out)->toContain('DEPLOY_PRIVSEP_CACHE_ACL=NONE');

    mkdir($app.'/bootstrap/cache-real', 02770);
    symlink('cache-real', $app.'/bootstrap/cache');
    [$code, $out] = r6mRun($me.r6mAclPreflightSnippet($script), [], $app);
    expect($code)->toBe($exitCode, $out)
        ->and($out)->toContain('bootstrap/cache is a symlink — NOT GO')
        ->and($out)->not->toContain('FIRST-MUTATION-REACHED');
})->with([
    'deploy' => ['scripts/deploy-vps.sh', 1],
    'rollback' => ['scripts/rollback-vps.sh', 2],
]);

// ── F-PB8-2 (OD-R6-2 v11 §4.2 item 16): the switch file's runtime role must be the runtime's ACTUAL login ──

it('refuses in the migrate step, before migrating and before any grant, when the switch file\'s runtime role is not the application\'s login acting as itself (F-PB8-2)', function (string $session, string $reason) {
    $dir = r6mTmp();
    $log = $dir.'/calls.log';
    [$code, $out] = r6mRun(r6mStubs($log, ['sessRt' => $session])."\n".r6mSwitchOn()."\ndms_r6_migrate rt rtgroup '' '".R6M_PRIVATE."' php artisan migrate --force", ['DMS_R6_CACHE_ROOT' => $dir]);
    $commands = r6mCommands($log);

    expect($code)->toBe(1, $out)->and($out)->toContain($reason)
        ->and($out)->toContain('refused before migrating and before any grant')->and($out)->toContain('NOT GO')
        // No value crosses into the log or the output.
        ->and($out)->not->toContain('r6m_')
        ->and(end($commands))->toBe('AS rt: php artisan foundation:db-privilege-check --session-identity')
        // Nothing migrated, nothing granted, no cache directory left.
        ->and(array_filter($commands, fn (string $c) => str_contains($c, 'migrate --database=pgsql_migrate') || str_contains($c, 'db-privilege-apply')))->toBe([])
        ->and(glob($dir.'/dms-r6-migrate.*'))->toBe([]);
})->with([
    'another login (a wrong but plain role name in the switch file)' => [r6mSession('r6m_other_login'), 'is not the application\'s actual database login acting as itself'],
    'the right login acting under SET ROLE (a per-role `role` default)' => [r6mSession('r6m_app_login', 'r6m_owner'), 'is not the application\'s actual database login acting as itself'],
    'the switch role, reached only through SET ROLE from another login' => [r6mSession('r6m_other_login', 'r6m_app_login'), 'is not the application\'s actual database login acting as itself'],
    'no answer' => ['session_identity=unknown', 'cannot be determined'],
    'an error line instead of an answer' => ['SQLSTATE[08006] connection to server failed', 'cannot be determined'],
    'nothing at all' => ['', 'cannot be determined'],
]);

it('proves the runtime role in the preflight without application code, in SQL, before the migration connection is checked (F-PB8-2; review L-1, L-2)', function (string $role, string $envExtra, string $runtimeRole, ?string $reason, bool $probed) {
    $dir = r6mTmp();
    $log = $dir.'/calls.log';
    $path = r6mPsql($dir, '1', 0, null, '7712|r6m_app_db|1700000000|r6m_app_login|r6m_app_login', '0', $role, $envExtra);
    [$code, $out] = r6mRun(r6mStubs($log)."\n".r6mSwitchOn('1', $runtimeRole)."\ndms_r6_preflight rt rtgroup '' '".R6M_PRIVATE."'", ['DMS_R6_PG_BINDIR' => $path], $dir);
    $commands = r6mCommands($log);
    $migPsql = array_filter($commands, fn (string $c) => str_starts_with($c, 'MIG r6m-mig: '.$path.'/psql'));
    $sql = is_file($dir.'/psql-sql.log') ? (string) file_get_contents($dir.'/psql-sql.log') : '';

    // No application code ran.
    expect(array_filter($commands, fn (string $c) => str_starts_with($c, 'AS ') && $c !== 'AS rt: php -r <cached-url-reader>'))->toBe([]);
    if ($probed) {
        // The root-run, read-only runtime probe: the environment file's login; the expected name travels
        // on stdin as a psql variable, never on a command line, and the comparison is one SQL boolean.
        expect((string) file_get_contents($dir.'/psql-env.log'))->toContain('PGUSER=r6m_app_login')->toContain('default_transaction_read_only=on')
            ->and((string) file_get_contents($dir.'/psql-argv.log'))->not->toContain('r6m_app_login')
            ->and($sql)->toContain("\\set r6_expected 'r6m_app_login'")
            ->and($sql)->toContain("session_user::text = :'r6_expected'");
    } else {
        expect($sql)->not->toContain('r6-runtime-role');
    }
    if ($reason === null) {
        expect($code)->toBe(0, $out)->and($migPsql)->not->toBe([]);
    } else {
        expect($code)->toBe(1, $out)->and($out)->toContain($reason)->and($out)->toContain('refused before the first mutation')
            ->and($out)->not->toContain('r6m_')->and($out)->not->toContain('r6m-url-secret')
            // Refused before the migration connection check and the split probe.
            ->and($migPsql)->toBe([])->and($out)->not->toContain('the database state agrees');
    }
})->with([
    'true: the switch role is the login, acting as itself' => ['true', '', 'r6m_app_login', null, true],
    'false: another login, a role default or SET ROLE' => ['false', '', 'r6m_app_login', 'is not the runtime\'s actual database login acting as itself', true],
    'a second line (a forged answer)' => ["true\nfalse", '', 'r6m_app_login', 'cannot be determined', true],
    'a non-boolean answer' => ['7712|r6m_app_db|1700000000|r6m_app_login|r6m_app_login', '', 'r6m_app_login', 'cannot be determined', true],
    'no answer' => ['', '', 'r6m_app_login', 'cannot be determined', true],
    'the environment file sets DB_URL (L-2)' => ['true', "DB_URL=pgsql://r6m_other:r6m-url-secret@127.0.0.1/r6m_app_db\n", 'r6m_app_login', 'has a DB_URL line that is not a bare empty assignment', false],
    'DB_URL with spaces around =, which the shell does not assign but phpdotenv does (N-1)' => ['true', "DB_URL = pgsql://r6m_other:r6m-url-secret@127.0.0.1/r6m_app_db\n", 'r6m_app_login', 'has a DB_URL line that is not a bare empty assignment', false],
    'an exported, indented DB_URL with spaces (N-1)' => ['true', "  export DB_URL  =\tpgsql://r6m_other:r6m-url-secret@127.0.0.1/r6m_app_db\n", 'r6m_app_login', 'has a DB_URL line that is not a bare empty assignment', false],
    'an empty DB_URL passes (N-1)' => ['true', "DB_URL=\n", 'r6m_app_login', null, true],
    'an empty DB_URL with spaces passes (N-1)' => ['true', "DB_URL =  \n", 'r6m_app_login', null, true],
    'environment-file keys named like the probe\'s locals change nothing (N-5)' => ['true', "mode=off\npsql_bin=/bin/true\nsql=\"select 'true'\"\nfd=0\n", 'r6m_app_login', null, true],
    'an environment-file key that would overwrite the probe\'s read-only copies refuses (N-5, fail closed)' => ['true', "_r6_mode=off\n", 'r6m_app_login', 'cannot be checked for DB_URL', false],
    'a switch role that is not a plain role name' => ['true', '', 'R6M.App-Login', 'is not a plain role name', false],
]);

it('refuses an answer of true when the probe itself failed (review N-3)', function (int $exit) {
    $dir = r6mTmp();
    $log = $dir.'/calls.log';
    $path = r6mPsql($dir, '1', $exit);
    [$code, $out] = r6mRun(r6mStubs($log)."\n".r6mSwitchOn()."\ndms_r6_preflight rt rtgroup '' '".R6M_PRIVATE."'", ['DMS_R6_PG_BINDIR' => $path], $dir);

    expect($code)->toBe(1, $out)->and($out)->toContain('the runtime\'s database login cannot be determined')
        ->and($out)->toContain('refused before the first mutation')->and($out)->not->toContain('the database state agrees');
})->with(['exit 1' => [1], 'exit 2' => [2], 'exit 3 (no connection)' => [3]]);

it('computes the same session digest in the shell as the application prints (F-PB8-2)', function () {
    [$code, $out] = r6mRun('_dms_r6_session_identity_expected r6m_app_login');

    expect($code)->toBe(0, $out)
        ->and('session_identity='.trim($out))->toBe(r6mSession('r6m_app_login'))
        ->and(trim($out))->toBe(DatabasePrivilegeCheck::sessionIdentityDigest('r6m_app_login', 'r6m_app_login'));
});

// ── D-16 (owner-approved, 2026-11-30): no database URL in the routine deploy, whatever the switch ──

it('refuses a database URL before the first mutation, whatever the switch, without printing it (D-16)', function (string $switch, string $envExtra, string $rootEnv, string $cached, ?string $reason) {
    $dir = r6mTmp();
    $log = $dir.'/calls.log';
    $path = r6mPsql($dir, $switch === '1' ? '1' : '0', 0, null, '7712|r6m_app_db|1700000000|r6m_app_login|r6m_app_login', '0', 'true', $envExtra);
    [$code, $out] = r6mRun($rootEnv.r6mStubs($log, ['cachedUrl' => $cached])."\n".r6mSwitchOn($switch)."\ndms_r6_preflight rt rtgroup '' '".R6M_PRIVATE."'", ['DMS_R6_PG_BINDIR' => $path], $dir);
    $sql = is_file($dir.'/psql-sql.log') ? (string) file_get_contents($dir.'/psql-sql.log') : '';

    // Never a value: not the URL, not its password.
    expect($out)->not->toContain('r6m-url-secret')->and($out)->not->toContain('pgsql://');
    if ($reason === null) {
        expect($code)->toBe(0, $out)->and($out)->toContain('the database state agrees');
    } else {
        expect($code)->toBe(1, $out)->and($out)->toContain($reason)->and($out)->toContain('(D-16) — refused before the first mutation — NOT GO')
            // Refused before anything is probed: no query ran.
            ->and($sql)->toBe('');
    }
})->with(function () {
    $url = 'pgsql://r6m_other:r6m-url-secret@127.0.0.1/r6m_app_db';
    $rows = [];
    foreach (['0', '1'] as $sw) {
        $rows += [
            "switch {$sw}: a plain DB_URL line" => [$sw, "DB_URL={$url}\n", '', 'cached_url=absent', 'has a DB_URL line that is not a bare empty assignment'],
            "switch {$sw}: spaces around = (phpdotenv reads it, the shell does not)" => [$sw, "DB_URL = {$url}\n", '', 'cached_url=absent', 'has a DB_URL line that is not a bare empty assignment'],
            "switch {$sw}: an exported, indented line" => [$sw, "  export DB_URL={$url}\n", '', 'cached_url=absent', 'has a DB_URL line that is not a bare empty assignment'],
            "switch {$sw}: a double-quoted value" => [$sw, "DB_URL=\"{$url}\"\n", '', 'cached_url=absent', 'has a DB_URL line that is not a bare empty assignment'],
            "switch {$sw}: a single-quoted value" => [$sw, "DB_URL='{$url}'\n", '', 'cached_url=absent', 'has a DB_URL line that is not a bare empty assignment'],
            "switch {$sw}: DB_URL in the deploy's own process environment" => [$sw, '', "export DB_URL='{$url}'\n", 'cached_url=absent', 'the deploy\'s own environment sets DB_URL'],
            "switch {$sw}: a live compiled configuration carrying a URL" => [$sw, '', '', 'cached_url=set', 'the live compiled configuration carries a database URL'],
            "switch {$sw}: a live compiled configuration that cannot be read" => [$sw, '', '', 'cached_url=unknown', 'the live compiled configuration cannot be checked for a database URL'],
            "switch {$sw}: a double-quoted name" => [$sw, "\"DB_URL\"={$url}\n", '', 'cached_url=absent', 'has a DB_URL line that is not a bare empty assignment'],
            "switch {$sw}: a single-quoted name" => [$sw, "'DB_URL'={$url}\n", '', 'cached_url=absent', 'has a DB_URL line that is not a bare empty assignment'],
            "switch {$sw}: an indented, double-quoted name with spaces" => [$sw, "  \"DB_URL\" = {$url}\n", '', 'cached_url=absent', 'has a DB_URL line that is not a bare empty assignment'],
            "switch {$sw}: a byte-order mark before DB_URL on line 1 (C locale)" => [$sw, "\xEF\xBB\xBFDB_URL={$url}\n", "export LC_ALL=C\n", 'cached_url=absent', 'has a DB_URL line that is not a bare empty assignment'],
            "switch {$sw}: a byte-order mark before DB_URL on line 1 (UTF-8 locale)" => [$sw, "\xEF\xBB\xBFDB_URL={$url}\n", "export LC_ALL=C.UTF-8\n", 'cached_url=absent', 'has a DB_URL line that is not a bare empty assignment'],
            "switch {$sw}: a quote mismatch the shell sources cleanly while phpdotenv sets DB_URL" => [$sw, "APP_NAME=it's\n\"DB_URL\"={$url}\nAPP_TAG=v1'\n", '', 'cached_url=absent', 'has a DB_URL line that is not a bare empty assignment'],
            "switch {$sw}: a shell-only assignment after another (FOO=1 DB_URL=…)" => [$sw, "FOO=1 DB_URL={$url}\n", '', 'cached_url=absent', 'has a DB_URL line that is not a bare empty assignment, or sets DB_URL'],
            "switch {$sw}: a shell-only declare -x" => [$sw, "declare -x DB_URL={$url}\n", '', 'cached_url=absent', 'has a DB_URL line that is not a bare empty assignment, or sets DB_URL'],
            "switch {$sw}: a quoted empty value refuses (fail closed)" => [$sw, "DB_URL=\"\"\n", '', 'cached_url=absent', 'has a DB_URL line that is not a bare empty assignment'],
            "switch {$sw}: a single-quoted empty value refuses (fail closed)" => [$sw, "DB_URL=''\n", '', 'cached_url=absent', 'has a DB_URL line that is not a bare empty assignment'],
            "switch {$sw}: a comment after = refuses (fail closed)" => [$sw, "DB_URL= # none\n", '', 'cached_url=absent', 'has a DB_URL line that is not a bare empty assignment'],
            "switch {$sw}: null refuses (fail closed)" => [$sw, "DB_URL=null\n", '', 'cached_url=absent', 'has a DB_URL line that is not a bare empty assignment'],
            "switch {$sw}: a CRLF empty line refuses (the shell assigns a carriage return)" => [$sw, "DB_URL=\r\n", '', 'cached_url=absent', 'has a DB_URL line that is not a bare empty assignment, or sets DB_URL'],
            "switch {$sw}: a malformed line the shell would echo whole is never printed (it sets no DB_URL: passes)" => [$sw, "APP_X=a)r6m-url-secret\n", '', 'cached_url=absent', null],
            "switch {$sw}: a DB_URL after a bare carriage return (phpdotenv breaks lines there)" => [$sw, "APP_X=1\rDB_URL={$url}\n", '', 'cached_url=absent', 'has a DB_URL line that is not a bare empty assignment'],
            "switch {$sw}: a value that runs a command never prints it (it sets no DB_URL: passes)" => [$sw, "APP_X=1 echo r6m-url-secret\n", '', 'cached_url=absent', null],
            "switch {$sw}: a bare empty DB_URL with spaces passes" => [$sw, "DB_URL =   \n", '', 'cached_url=empty', null],
            "switch {$sw}: an empty DB_URL= passes" => [$sw, "DB_URL=\n", '', 'cached_url=empty', null],
            "switch {$sw}: no DB_URL at all (an ordinary release) passes" => [$sw, '', '', 'cached_url=absent', null],
            "switch {$sw}: no DB_URL, a compiled configuration without a URL passes" => [$sw, '', '', 'cached_url=empty', null],
        ];
    }

    return $rows;
});

it('refuses a database URL in the effective configuration in the migrate step, before migrating, whatever the switch (D-16)', function (string $switch, string $rootEnv, string $urlState, string $reason) {
    $dir = r6mTmp();
    $log = $dir.'/calls.log';
    // `answer|exit` overrides the stand-in's exit code (otherwise 0 empty, 1 set, 2 anything else).
    [$answer, $exit] = array_pad(explode('|', $urlState, 2), 2, null);
    $o = ['urlState' => $answer] + ($exit === null ? [] : ['urlStateExit' => (int) $exit]);
    [$code, $out] = r6mRun($rootEnv.r6mStubs($log, $o)."\n".r6mSwitchOn($switch)."\ndms_r6_migrate rt rtgroup '' '".R6M_PRIVATE."' dms_privsep_as_runtime rt php artisan migrate --force", ['DMS_R6_CACHE_ROOT' => $dir]);
    $commands = r6mCommands($log);

    expect($code)->toBe(1, $out)->and($out)->toContain($reason)->and($out)->toContain('(D-16) — refused before migrating — NOT GO')
        ->and($out)->not->toContain('r6m-url-secret')
        // Nothing after the check ran: no split probe, no migration, no grant.
        ->and(array_filter($commands, fn (string $c) => str_contains($c, 'split-state') || str_contains($c, 'migrate') && ! str_contains($c, 'url-state') || str_contains($c, 'db-privilege-apply')))->toBe([])
        ->and(glob($dir.'/dms-r6-migrate.*'))->toBe([]);
})->with([
    'switch 0: the effective configuration has a URL' => ['0', '', 'url_state=set', 'the application\'s effective configuration carries a database URL'],
    'switch 1: the effective configuration has a URL' => ['1', '', 'url_state=set', 'the application\'s effective configuration carries a database URL'],
    'switch 0: no answer' => ['0', '', 'url_state=unknown', 'the application\'s effective database URL cannot be determined'],
    'switch 0: an empty answer from a failed command (exit 2) refuses' => ['0', '', 'url_state=empty|2', 'the application\'s effective database URL cannot be determined'],
    'switch 0: an error instead of an answer' => ['0', '', 'In Connection.php line 1:', 'the application\'s effective database URL cannot be determined'],
    'switch 0: DB_URL in the shell after the environment file is read' => ['0', "export DB_URL='pgsql://x:r6m-url-secret@h/d'\n", 'url_state=empty', 'the deploy\'s environment sets DB_URL after the environment file is read'],
]);

it('reads the live compiled configuration as the runtime with inline PHP and never prints the URL (D-16)', function (string $config, string $expected) {
    $dir = r6mTmp();
    mkdir($dir.'/bootstrap/cache', 0700, true);
    if ($config !== '') {
        file_put_contents($dir.'/bootstrap/cache/config.php', $config);
    }
    // The runtime is this test user: the real hop runs the reader directly (no uid switch).
    [$code, $out] = r6mRun('_dms_r6_cached_db_url_state "$(id -un)"', [], $dir);

    expect($code)->toBe(0, $out)->and(trim($out))->toBe($expected)->and($out)->not->toContain('r6m-url-secret');
})->with([
    'absent' => ['', 'cached_url=absent'],
    'a null url' => ["<?php return ['database' => ['default' => 'pgsql', 'connections' => ['pgsql' => ['url' => null]]]];", 'cached_url=empty'],
    'an empty url' => ["<?php return ['database' => ['default' => 'pgsql', 'connections' => ['pgsql' => ['url' => '']]]];", 'cached_url=empty'],
    'a pgsql url' => ["<?php return ['database' => ['default' => 'pgsql', 'connections' => ['pgsql' => ['url' => 'pgsql://u:r6m-url-secret@h/d']]]];", 'cached_url=set'],
    'the default connection\'s url' => ["<?php return ['database' => ['default' => 'other', 'connections' => ['pgsql' => ['url' => null], 'other' => ['url' => 'x://r6m-url-secret']]]];", 'cached_url=set'],
    'a pgsql url while another connection is the default' => ["<?php return ['database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['url' => null], 'pgsql' => ['url' => 'pgsql://u:r6m-url-secret@h/d']]]];", 'cached_url=set'],
    'a file that throws' => ["<?php throw new RuntimeException('r6m-url-secret');", 'cached_url=unknown'],
    'a file that does not parse' => ['<?php this is not php', 'cached_url=unknown'],
    'not a configuration array' => ['<?php return 5;', 'cached_url=unknown'],
]);

it('refuses a rollback below R6-B4 that would need the split probe while the environment file sets DB_URL (D-16)', function () {
    [$repo, $old] = r6mRepo();
    $dir = r6mTmp();
    $path = r6mPsql($dir, '0', 0, $repo, '7712|r6m_app_db|1700000000|r6m_app_login|r6m_app_login', '0', 'true', "DB_URL = pgsql://x:r6m-url-secret@h/d\n");
    [$code, $out] = r6mRun('dms_r6_rollback_guard '.escapeshellarg($old).' rt', ['DMS_R6_PG_BINDIR' => $path, 'DMS_R6_SWITCH_FILE' => $dir.'/absent.conf'], $repo);

    expect($code)->toBe(1, $out)->and($out)->toContain('the environment has a DB_URL line that is not a bare empty assignment, or sets DB_URL, so the split-state probe cannot prove the application\'s login (D-16)')
        ->and($out)->toContain('cannot be determined')->and($out)->not->toContain('r6m-url-secret')
        ->and(is_file($dir.'/psql-sql.log'))->toBeFalse();
});

it('ends each guard refusal with the caller\'s context: NOT GO in the deploy, CANNOT VERIFY in the verification (verify review, LOW-3)', function (?string $ctx, string $expected, string $absent) {
    $dir = r6mTmp();
    r6mPsql($dir, '0', 0, null, '7712|r6m_app_db|1700000000|r6m_app_login|r6m_app_login', '0', 'true', "DB_URL=pgsql://x:r6m-url-secret@h/d\n");
    [$code, $out] = r6mRun('_dms_r6_db_url_guard rt'.($ctx === null ? '' : ' '.escapeshellarg($ctx)), [], $dir);

    expect($code)->toBe(1, $out)->and($out)->toContain($expected)->and($out)->not->toContain($absent)->and($out)->not->toContain('r6m-url-secret');
})->with([
    'the deploy (default)' => [null, '(D-16) — refused before the first mutation — NOT GO', 'CANNOT VERIFY'],
    'the verification' => ['the verification is not run — CANNOT VERIFY', '(D-16) — the verification is not run — CANNOT VERIFY', 'NOT GO'],
]);
