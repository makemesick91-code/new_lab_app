<?php

use Illuminate\Filesystem\Filesystem;

/*
| OD-ENVECHO-2 (owner-approved remediation of the remaining environment-file
| echo paths), MEDIUM-3: the shell and the application parse the environment
| file differently. A line the shell accepts (an escaped space, an unknown
| escape inside double quotes, text after a closing quote) is one phpdotenv
| refuses, and the FIRST `php artisan` then prints "The environment file is
| invalid!" with phpdotenv's message, which QUOTES the offending text, a
| credential included, into the operator console and the root-only deploy log.
|
| scripts/lib/env-parse-check.sh runs phpdotenv itself (the release's vendor/,
| as the runtime user through the caller's as_runtime: rule 233) before the
| first artisan run of the deploy, the rollback, the backup, the restore
| rehearsal and the restore drill. It prints one fixed line, at most with a
| line number, and fails closed; a clean file prints nothing.
|
| Synthetic only: every environment file here is written into a temporary
| directory; the fake credentials are never real values. Nothing reads a real
| environment file. The temporary directories reach the worktree's vendor/
| through a symlink inside the temporary directory only.
|
| Named DeployHarden… so the `DeployHarden` token selects it in BOTH critical
| variants (CG-19); declared in config/ci_runner.php critical_gate_mandatory_suites.
*/

const EPNE_SCRIPTS = [
    'scripts/deploy-vps.sh' => 'as_runtime',
    'scripts/rollback-vps.sh' => 'as_runtime',
    'scripts/backup-vps.sh' => '',
    'scripts/restore-rehearsal.sh' => 'as_runtime',
    'scripts/rollout-restore-drill.sh' => 'as_runtime',
];

const EPNE_LIB = 'scripts/lib/env-parse-check.sh';

const EPNE_SECRET = 'sk_test_FAKE_epne_9Lw2';

/** The fixed lines the check may print, and nothing else. */
const EPNE_FATAL_LINE = '/\AFATAL: the environment file \(\.env\) could not be parsed by the application \(line (\d+)\); its content is not shown\. Aborting — NOT GO\z/';
const EPNE_FATAL_ANY = '/\AFATAL: (the environment file \(\.env\)|the APP_ENV-specific environment file \(\.env\.<APP_ENV>\)|the production environment file \(\.env\.production\)) could not (be parsed by the application( \(line \d+\))?|be read by the application\'s parser|be checked by the application\'s parser); its content is not shown\. Aborting — NOT GO\z/';
const EPNE_FATAL_APPENV_LINE = '/\AFATAL: the APP_ENV-specific environment file \(\.env\.<APP_ENV>\) could not be parsed by the application \(line (\d+)\); its content is not shown\. Aborting — NOT GO\z/';
const EPNE_FATAL_PRODUCTION_LINE = '/\AFATAL: the production environment file \(\.env\.production\) could not be parsed by the application \(line (\d+)\); its content is not shown\. Aborting — NOT GO\z/';

function epneTmp(bool $vendor = true): string
{
    $dir = sys_get_temp_dir().'/epne-'.bin2hex(random_bytes(5));
    mkdir($dir, 0700, true);
    $GLOBALS['epneTmpDirs'][] = $dir;
    if ($vendor) {
        symlink(base_path('vendor'), $dir.'/vendor');
    }

    return $dir;
}

afterEach(function () {
    foreach ($GLOBALS['epneTmpDirs'] ?? [] as $dir) {
        @unlink($dir.'/vendor');
        (new Filesystem)->deleteDirectory($dir);
    }
    $GLOBALS['epneTmpDirs'] = [];
});

/** Script code without comment lines. */
function epneCode(string $script): string
{
    $lines = preg_split('/\R/', (string) file_get_contents(base_path($script))) ?: [];

    return implode("\n", array_filter($lines, fn (string $l) => ! preg_match('/^\s*#/', $l)));
}

/**
 * Runs bash $body in $dir (its PATH optionally prefixed), with stdout+stderr
 * captured and, in a second identical run, written to a log file.
 *
 * @return array{code: int, out: string, log: string}
 */
function epneBash(string $dir, string $body, string $pathPrefix = ''): array
{
    $env = ['PATH' => ($pathPrefix !== '' ? $pathPrefix.':' : '').(string) getenv('PATH')];
    $proc = proc_open(['bash', '-c', "set -euo pipefail\n".$body, 'epne'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir, $env);
    $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    $log = $dir.'/deploy.log';
    $proc = proc_open(['bash', '-c', "set -euo pipefail\n".$body, 'epne'], [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes, $dir, $env);
    proc_close($proc);

    return ['code' => $code, 'out' => (string) $out, 'log' => (string) file_get_contents($log)];
}

/** The check, through a stand-in runner that merges stderr like dms_privsep_as_runtime. */
function epneCheck(string $dir, string $pathPrefix = ''): array
{
    $lib = escapeshellarg(base_path(EPNE_LIB));

    return epneBash($dir, "as_runtime() { ( \"\$@\" ) 2>&1 | cat; return \"\${PIPESTATUS[0]}\"; }\nsource {$lib}\ndms_env_parse_check as_runtime\necho CONTINUED\n", $pathPrefix);
}

/** What phpdotenv itself says about the file: [parses?, does its message carry the secret?]. */
function epneDotenv(string $dir): array
{
    $code = 'require "vendor/autoload.php"; try { Dotenv\Dotenv::createArrayBacked(getcwd())->load(); echo "ok"; } catch (Dotenv\Exception\InvalidFileException $e) { echo str_contains($e->getMessage(), "'.EPNE_SECRET.'") ? "leak" : "invalid"; }';
    $proc = proc_open(['php', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir);
    $out = trim((string) stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);

    return [$out === 'ok', $out === 'leak'];
}

/** Malformed (for phpdotenv) files carrying a fake credential, and the line phpdotenv stops at. */
function epneMalformed(): array
{
    $s = EPNE_SECRET;

    return [
        'an escaped space the shell accepts' => ["A=1\nDB_PASSWORD={$s}\\ x\nB=2\n", 2, true],
        'a URL with a password and an unknown escape' => ["A=1\n# c\n\nDB_URL=\"pgsql://app:{$s}@db:5432/x\\q\"\n", 4, true],
        'text after a closing quote' => ["A=1\nDB_PASSWORD=\"{$s}\"trailing\n", 2, true],
        'a quote mismatch' => ["A=1\nDB_PASSWORD='{$s}\"\nB=2\n", 2, false],
        'unexpected whitespace in a value' => ["A=1\nB=2\nDB_PASSWORD={$s} oops\n", 3, false],
        'tabs in a value' => ["A=1\nDB_PASSWORD={$s}\t\tz\n", 2, false],
        'a bare carriage return before the line' => ["A=1\rDB_PASSWORD={$s} y\r\n", 2, false],
        'CRLF line endings around a bad line' => ["A=1\r\nDB_PASSWORD={$s} y\r\nB=2\r\n", 2, false],
        'a byte-order mark inside the file' => ["A=1\n\xEF\xBB\xBFDB_PASSWORD={$s}\n", 2, false],
        'a space in the name' => ["A=1\nDB PASSWORD={$s}\n", 2, false],
    ];
}

// ── Wiring: every script checks before its first artisan run ───────────────

it('checks the environment file with the application\'s parser before the first artisan run, after loading it', function (string $script, string $runner) {
    $code = epneCode($script);
    $call = trim("dms_env_parse_check {$runner}").' || exit 1';
    $at = strpos($code, $call);
    // The first artisan run, directly or through a helper that runs artisan (review LOW-4).
    $artisan = min(array_filter(array_map(
        fn (string $n) => preg_match('/^(?!\s*[A-Za-z_][A-Za-z0-9_]*\(\)\s*\{).*\b'.$n.'\b/m', $code, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : false,
        ['artisan', 'runtime_json', 'dms_r6_migrate', '_dms_r6_split_probe', '_dms_r6_effective_url_check', '_dms_r6_as_migrator', 'dms_r6_privilege_verify'],
    ), fn ($v) => $v !== false));

    expect(substr_count($code, 'dms_env_parse_check'))->toBe(1)
        ->and($at)->not->toBeFalse()
        ->and($artisan)->not->toBeFalse()
        ->and($at)->toBeLessThan($artisan)
        ->and(strpos($code, 'source ./.env >/dev/null 2>&1'))->toBeLessThan($at)
        // The library is loaded before the call.
        ->and(strpos($code, 'env-parse-check.sh'))->toBeLessThan($at);
})->with(fn () => array_map(fn ($s, $r) => [$s, $r], array_keys(EPNE_SCRIPTS), EPNE_SCRIPTS));

it('reads the library from the snapshot in the deploy and the rollback, and from the trusted set in the restore tools', function () {
    $closure = config('deployment_entrypoint.execution_closure.closure_members');

    expect($closure)->toContain(EPNE_LIB)
        ->and(epneCode('scripts/deploy-vps.sh'))->toContain('source "${DEPLOY_TOOLS_DIR}/scripts/lib/env-parse-check.sh"')
        ->and(epneCode('scripts/rollback-vps.sh'))->toContain('source "${DEPLOY_TOOLS_DIR}/scripts/lib/env-parse-check.sh"')
        ->and(epneCode('scripts/restore-rehearsal.sh'))->toMatch('/for node in [^\n]*scripts\/lib\/env-parse-check\.sh; do/')
        ->and(epneCode('scripts/restore-rehearsal.sh'))->toContain(". scripts/lib/env-parse-check.sh\n")
        ->and(epneCode('scripts/rollout-restore-drill.sh'))->toContain('ENV_PARSE_LIB="${SCRIPT_DIR}/lib/env-parse-check.sh"')
        ->and(epneCode('scripts/rollout-restore-drill.sh'))->toMatch('/for node in [^\n]*"\$ENV_PARSE_LIB"; do/');
});

it('never evaluates text, never prints the probe\'s output, and runs no PHP as root itself', function () {
    $lib = (string) file_get_contents(base_path(EPNE_LIB));
    $code = epneCode(EPNE_LIB);

    expect($code)->not->toMatch('/\beval\b/')
        // The PHP side never prints an exception message or the file.
        ->and($lib)->not->toContain('getMessage')
        ->and($lib)->not->toMatch('/echo\s+\$content/')
        // The shell side prints only fixed text (and a validated number).
        ->and($code)->not->toMatch('/echo\s+"?\$out"?\s*$/m')
        ->and($code)->toContain('"$@" php -d display_errors=0 -d log_errors=0 -r "$(_dms_env_parse_php)"');
});

// ── A malformed line never reaches the output; the run stops ───────────────

it('stops with one fixed line and a line number, never the content, for a file phpdotenv refuses', function (string $env, int $line, bool $shellAccepts) {
    $dir = epneTmp();
    file_put_contents($dir.'/.env', $env);
    [$parses, $leaks] = epneDotenv($dir);
    $run = epneCheck($dir);

    // Negative control: phpdotenv refuses this file (most messages quote the secret).
    expect($parses)->toBeFalse();
    if ($shellAccepts) {
        expect($leaks)->toBeTrue();
    }
    expect($run['code'])->toBe(1, $run['out'])
        ->and($run['out'])->not->toContain(EPNE_SECRET)->and($run['log'])->not->toContain(EPNE_SECRET)
        ->and($run['out'])->not->toContain('CONTINUED')
        ->and(trim($run['out']))->toMatch(EPNE_FATAL_LINE)
        ->and(trim($run['log']))->toMatch(EPNE_FATAL_LINE);
    preg_match(EPNE_FATAL_LINE, trim($run['out']), $m);
    expect((int) $m[1])->toBe($line);
})->with(fn () => epneMalformed());

it('stops in the real script blocks for a line the shell accepts and phpdotenv refuses', function (string $script, string $runner) {
    $src = (string) file_get_contents(base_path($script));
    preg_match('/^exec \{DMS_ENV_ERR_FD\}>&2\n.*?^exec \{DMS_ENV_ERR_FD\}>&-\n/ms', $src, $block);
    expect(isset($block[0]))->toBeTrue();
    $lib = escapeshellarg(base_path(EPNE_LIB));
    $body = "as_runtime() { ( \"\$@\" ) 2>&1 | cat; return \"\${PIPESTATUS[0]}\"; }\nsource {$lib}\n".$block[0]
        .'echo "LOADED"'."\n".trim("dms_env_parse_check {$runner}")." || exit 1\necho ARTISAN-WOULD-RUN\n";

    foreach (['an escaped space' => 'DB_PASSWORD='.EPNE_SECRET."\\ x\n", 'an unknown escape' => 'DB_URL="pgsql://app:'.EPNE_SECRET."@db/x\\q\"\n"] as $label => $bad) {
        $dir = epneTmp();
        file_put_contents($dir.'/.env', "A=1\n".$bad);
        $run = epneBash($dir, $body);

        // The shell loaded it (the existing guard has nothing to stop) ...
        expect($run['out'])->toContain('LOADED')
            // ... and the check stops it before artisan, without the content.
            ->and($run['code'])->toBe(1, $label)
            ->and($run['out'])->not->toContain('ARTISAN-WOULD-RUN')
            ->and($run['out'])->not->toContain(EPNE_SECRET)->and($run['log'])->not->toContain(EPNE_SECRET)
            ->and(trim(str_replace('LOADED', '', $run['out'])))->toMatch(EPNE_FATAL_LINE);
    }
})->with(fn () => array_map(fn ($s, $r) => [$s, $r], array_keys(EPNE_SCRIPTS), EPNE_SCRIPTS));

// ── Fail closed ─────────────────────────────────────────────────────────────

it('fails closed with a fixed line when the probe cannot answer or answers anything unexpected', function (string $fakePhp, bool $vendor, bool $env) {
    $dir = epneTmp($vendor);
    if ($env) {
        file_put_contents($dir.'/.env', "A=1\nDB_PASSWORD=".EPNE_SECRET."\n");
    }
    $prefix = '';
    if ($fakePhp !== '') {
        $prefix = epneTmp(false);
        file_put_contents($prefix.'/php', "#!/usr/bin/env bash\n".$fakePhp."\n");
        chmod($prefix.'/php', 0700);
    }
    $run = epneCheck($dir, $prefix);

    expect($run['code'])->toBe(1, $run['out'])
        ->and($run['out'])->not->toContain(EPNE_SECRET)->and($run['log'])->not->toContain(EPNE_SECRET)
        ->and($run['out'])->not->toContain('CONTINUED')
        ->and(trim($run['out']))->toMatch(EPNE_FATAL_ANY);
})->with(fn () => epneFailClosedCases());

/** Probes that cannot answer, or answer anything but the exact token: [fake php body, vendor/?, environment file?]. */
function epneFailClosedCases(): array
{
    return [
        'no environment file' => ['', true, false],
        'no autoloader (vendor/ missing)' => ['', false, true],
        'a probe that prints a credential before the token' => ['echo "'.EPNE_SECRET.' env_parse=ok"', true, true],
        'a probe that appends text to the token' => ['echo "env_parse=ok '.EPNE_SECRET.'"', true, true],
        'a probe that answers ok but exits non-zero' => ['echo env_parse=ok; exit 1', true, true],
        'a probe whose line number is not a number' => ['echo "env_parse=invalid line='.EPNE_SECRET.'"', true, true],
        'a probe that prints nothing' => ['exit 0', true, true],
        'a probe that crashes with the secret on stderr' => ['echo "'.EPNE_SECRET.'" >&2; exit 255', true, true],
        'a probe that answers ok with the secret on stderr' => ['echo "'.EPNE_SECRET.'" >&2; echo env_parse=ok; exit 1', true, true],
        'a probe whose file role is not a fixed role' => ['echo "env_parse=invalid file='.EPNE_SECRET.' line=2"', true, true],
    ];
}

it('fails closed with only the fixed line on stderr when called with no runner, as the backup calls it (review 68bl, L-2)', function (string $fakePhp, bool $vendor, bool $env) {
    $dir = epneTmp($vendor);
    if ($env) {
        file_put_contents($dir.'/.env', "A=1\nDB_PASSWORD=".EPNE_SECRET."\n");
    }
    $prefix = '';
    if ($fakePhp !== '') {
        $prefix = epneTmp(false);
        file_put_contents($prefix.'/php', "#!/usr/bin/env bash\n".$fakePhp."\n");
        chmod($prefix.'/php', 0700);
    }
    $lib = escapeshellarg(base_path(EPNE_LIB));
    $proc = proc_open(['bash', '-c', "set -euo pipefail\nsource {$lib}\ndms_env_parse_check\necho CONTINUED\n", 'epne'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir, ['PATH' => ($prefix !== '' ? $prefix.':' : '').(string) getenv('PATH')]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);

    // Nothing on stdout, and on stderr exactly one fixed line: the probe's own stderr never passes through.
    expect($code)->toBe(1, $out.$err)
        ->and($out)->toBe('')
        ->and($err)->not->toContain(EPNE_SECRET)
        ->and(substr_count($err, "\n"))->toBe(1)
        ->and(rtrim($err, "\n"))->toMatch(EPNE_FATAL_ANY);
})->with(fn () => epneFailClosedCases());

// ── A clean file behaves exactly as before ─────────────────────────────────

it('passes a clean file silently, agreeing with phpdotenv, so the scripts\' output is unchanged', function (string $env) {
    $dir = epneTmp();
    file_put_contents($dir.'/.env', $env);
    [$parses] = epneDotenv($dir);
    $lib = escapeshellarg(base_path(EPNE_LIB));
    $runner = "as_runtime() { ( \"\$@\" ) 2>&1 | cat; return \"\${PIPESTATUS[0]}\"; }\nsource {$lib}\n";
    $tail = "set -a\nsource ./.env >/dev/null 2>&1\nset +a\necho \"VARS A=\${A:-}|B=\${B:-}|C=\${C:-}\"\n";
    $with = epneBash($dir, $runner.$tail."dms_env_parse_check as_runtime || exit 1\necho NEXT\n");
    $without = epneBash($dir, $runner.$tail."echo NEXT\n");

    expect($parses)->toBeTrue()
        ->and($with['code'])->toBe(0, $with['out'])
        ->and($with['out'])->toBe($without['out'])
        ->and($with['log'])->toBe($without['log']);
})->with([
    // phpdotenv v5 refuses `export NAME=` (an invalid name); a real file never carries it.
    'plain, quoted and empty values' => ["# a comment\n\nA=1\nB=\"two words\"\nC='single'\nE=\nF=a=b\nG=\"with \\\"escapes\\\"\"\nH=\${A}-x\n"],
    'CRLF line endings' => ["A=1\r\nB=2\r\n"],
    'a multi-line double-quoted value' => ["A=1\nB=\"line one\nline two\"\nC=3\n"],
    'an empty file' => [''],
]);

it('passes a byte-order mark on line 1 silently, as phpdotenv does (the shell side is the existing guard\'s)', function () {
    $dir = epneTmp();
    file_put_contents($dir.'/.env', "\xEF\xBB\xBFA=1\nB=2\n");
    [$parses] = epneDotenv($dir);
    $run = epneCheck($dir);

    expect($parses)->toBeTrue()->and($run['code'])->toBe(0)->and($run['out'])->toBe("CONTINUED\n");
});

it('checks the file Laravel would load: .env.<APP_ENV> when APP_ENV is set and that file exists (review MEDIUM-1)', function () {
    $dir = epneTmp();
    file_put_contents($dir.'/.env', "APP_ENV=epnetest\nA=1\n");
    file_put_contents($dir.'/.env.epnetest', "A=1\nDB_PASSWORD=".EPNE_SECRET."\\ x\n");
    $lib = escapeshellarg(base_path(EPNE_LIB));
    $body = "as_runtime() { ( \"\$@\" ) 2>&1 | cat; return \"\${PIPESTATUS[0]}\"; }\nsource {$lib}\nset -a\nsource ./.env >/dev/null 2>&1\nset +a\n";
    $run = epneBash($dir, $body."dms_env_parse_check as_runtime\necho CONTINUED\n");

    expect($run['code'])->toBe(1, $run['out'])
        ->and($run['out'])->not->toContain(EPNE_SECRET)->and($run['log'])->not->toContain(EPNE_SECRET)
        ->and(trim($run['out']))->toMatch(EPNE_FATAL_APPENV_LINE);

    // Negative control: without the specific file, the clean .env passes.
    unlink($dir.'/.env.epnetest');
    expect(epneBash($dir, $body."dms_env_parse_check as_runtime\necho CONTINUED\n")['out'])->toBe("CONTINUED\n");
});

it('checks .env itself even when APP_ENV selects a clean .env.<APP_ENV>, because the migrator hop runs with APP_ENV=production (review 68bl, L-1)', function () {
    $dir = epneTmp();
    // The reviewer's reproduction: .env names a non-production APP_ENV and carries a broken line; .env.staging is clean.
    file_put_contents($dir.'/.env', "APP_ENV=staging\nA=1\nDB_PASSWORD=".EPNE_SECRET."\\ x\n");
    file_put_contents($dir.'/.env.staging', "A=1\nB=2\n");
    $lib = escapeshellarg(base_path(EPNE_LIB));
    $body = "as_runtime() { ( \"\$@\" ) 2>&1 | cat; return \"\${PIPESTATUS[0]}\"; }\nsource {$lib}\nset -a\nsource ./.env >/dev/null 2>&1\nset +a\n";

    // Negative control: phpdotenv as the migrator hop would run it (no .env.production, so .env) refuses .env and quotes the secret.
    [$parses, $leaks] = epneDotenv($dir);
    expect($parses)->toBeFalse()->and($leaks)->toBeTrue();

    $run = epneBash($dir, $body."dms_env_parse_check as_runtime\necho CONTINUED\n");
    expect($run['code'])->toBe(1, $run['out'])
        ->and($run['out'])->not->toContain(EPNE_SECRET)->and($run['log'])->not->toContain(EPNE_SECRET)
        ->and($run['out'])->not->toContain('CONTINUED')
        ->and(trim($run['out']))->toMatch(EPNE_FATAL_LINE);
    preg_match(EPNE_FATAL_LINE, trim($run['out']), $m);
    expect((int) $m[1])->toBe(3);

    // Negative control: with .env repaired, the same layout passes silently.
    file_put_contents($dir.'/.env', "APP_ENV=staging\nA=1\nDB_PASSWORD=fine\n");
    expect(epneBash($dir, $body."dms_env_parse_check as_runtime\necho CONTINUED\n")['out'])->toBe("CONTINUED\n");
});

it('checks .env.production when it exists, whatever APP_ENV says (review 68bl, L-1)', function () {
    $dir = epneTmp();
    file_put_contents($dir.'/.env', "A=1\n");
    file_put_contents($dir.'/.env.production', "A=1\nB=2\nDB_PASSWORD=".EPNE_SECRET."\\ x\n");
    $run = epneCheck($dir);

    expect($run['code'])->toBe(1, $run['out'])
        ->and($run['out'])->not->toContain(EPNE_SECRET)->and($run['log'])->not->toContain(EPNE_SECRET)
        ->and(trim($run['out']))->toMatch(EPNE_FATAL_PRODUCTION_LINE);
    preg_match(EPNE_FATAL_PRODUCTION_LINE, trim($run['out']), $m);
    expect((int) $m[1])->toBe(3);

    unlink($dir.'/.env.production');
    expect(epneCheck($dir)['out'])->toBe("CONTINUED\n");
});

it('selects nothing extra for an APP_ENV that leads nowhere (a traversal included) and still checks .env', function (string $appEnv, bool $bad) {
    $dir = epneTmp();
    file_put_contents($dir.'/.env', $bad ? 'A=1'."\nDB_PASSWORD=".EPNE_SECRET."\\ x\n" : "A=1\n");
    $lib = escapeshellarg(base_path(EPNE_LIB));
    $run = epneBash($dir, "as_runtime() { ( \"\$@\" ) 2>&1 | cat; return \"\${PIPESTATUS[0]}\"; }\nsource {$lib}\nexport APP_ENV=".escapeshellarg($appEnv)."\ndms_env_parse_check as_runtime\necho CONTINUED\n");

    expect($run['out'])->not->toContain(EPNE_SECRET);
    if ($bad) {
        expect($run['code'])->toBe(1)->and(trim($run['out']))->toMatch(EPNE_FATAL_LINE);
    } else {
        expect($run['code'])->toBe(0)->and($run['out'])->toBe("CONTINUED\n");
    }
})->with([
    'a traversal, clean .env' => ['../../../etc/passwd', false],
    'a traversal, broken .env' => ['../../../etc/passwd', true],
    'a name with no file, clean .env' => ['nowhere', false],
    'a name with no file, broken .env' => ['nowhere', true],
]);

it('checks the environment file before the backup dumps anything, so a bad file leaves no unverified backup (review 68bl, I-1)', function () {
    $code = epneCode('scripts/backup-vps.sh');
    $check = strpos($code, 'dms_env_parse_check || exit 1');

    expect($check)->not->toBeFalse()
        ->and($check)->toBeLessThan(strpos($code, 'dms_write_private_dump "$BACKUP" pg_dump'))
        ->and($check)->toBeLessThan(strpos($code, 'dms_prepare_private_backup_dir'))
        ->and(strpos($code, 'source ./.env >/dev/null 2>&1'))->toBeLessThan($check);
});
