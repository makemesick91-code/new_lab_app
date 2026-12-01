<?php

use Illuminate\Filesystem\Filesystem;

/*
| Owner-approved remediation (2026-12-01, "N5 OWNER MERGE EVIDENCE AND
| MAINTENANCE REVIEW", task 2): the five scripts that source the environment
| file (deploy-vps, rollback-vps, backup-vps, restore-rehearsal,
| rollout-restore-drill) discard the shell's own output while they do, because
| for a malformed line bash echoes the whole line — credentials included —
| into the script's output, which is the root-only deploy log. The sixth place,
| the root probe in scripts/lib/r6-migrate.sh (it sources the file through a
| /proc descriptor), is silenced by #721 (5eb0573a); its assertion here skips,
| with that reason, until #721 is in the base. Every sourcing line under
| scripts/ is inventoried, so a new one fails. It stays fail closed: a line that
| fails still stops the script (errexit, as before), and a temporary EXIT trap
| names the file, never its content.
|
| The behavioural cases run each script's REAL block, extracted from the script
| text, in bash with the scripts' own `set -euo pipefail`, inside a temporary
| directory holding a synthetic environment file. Nothing here reads a real
| environment file.
|
| Named DeployHarden… so the `DeployHarden` token selects it in BOTH critical
| variants (CG-19); declared in config/ci_runner.php critical_gate_mandatory_suites.
*/

const EVNE_SCRIPTS = [
    'scripts/deploy-vps.sh',
    'scripts/rollback-vps.sh',
    'scripts/backup-vps.sh',
    'scripts/restore-rehearsal.sh',
    'scripts/rollout-restore-drill.sh',
];

const EVNE_SECRET = 'evne-fake-credential-7Qx';

/** The one sanitized line, with the status the file stopped the script with. */
const EVNE_FATAL = '/\AFATAL: the environment file \(\.env\) stopped the script while it was read \(exit (\d+)\); its content is not shown\. Aborting — NOT GO\z/';

/**
 * Every line of shell text that sources the environment file: `source` or `.`
 * (at the start, or after `;`, `&`, `|`, `{`, `(` or white space) whose argument
 * names `.env` anywhere or is a /proc descriptor path (how r6-migrate.sh's root
 * probe reads the trust-checked open file). Comment lines are not code.
 *
 * @return array<int, string> line number => line
 */
function evneSourcingLines(string $text): array
{
    $found = [];
    foreach (preg_split('/\R/', $text) ?: [] as $n => $line) {
        if (preg_match('/^\s*#/', $line)) {
            continue;
        }
        if (preg_match('/(^|[;&|{(]|\s)(source|\.)\s+("?[^\s;&|]*\.env\b|"?\/proc\/[^\s;&|]*\/fd\/)/', $line)) {
            $found[$n + 1] = $line;
        }
    }

    return $found;
}

/** Whether #721 (5eb0573a: r6-migrate.sh's sourcing silenced) is in this tree. */
function evneHas721(): bool
{
    return str_contains((string) file_get_contents(base_path('scripts/lib/r6-migrate.sh')), '_dms_r6_db_url_line_ere');
}

/** Every temporary directory a test makes; afterEach removes them (CG-20). */
function evneTmp(): string
{
    $dir = sys_get_temp_dir().'/evne-'.bin2hex(random_bytes(5));
    mkdir($dir, 0700, true);
    $GLOBALS['evneTmpDirs'][] = $dir;

    return $dir;
}

afterEach(function () {
    foreach ($GLOBALS['evneTmpDirs'] ?? [] as $dir) {
        (new Filesystem)->deleteDirectory($dir);
    }
    $GLOBALS['evneTmpDirs'] = [];
});

/** The hardened block of a script: from the stderr copy to its close, exactly as committed. */
function evneBlock(string $script): string
{
    $src = (string) file_get_contents(base_path($script));
    preg_match('/^exec \{DMS_ENV_ERR_FD\}>&2\n.*?^exec \{DMS_ENV_ERR_FD\}>&-\n/ms', $src, $m);
    expect(isset($m[0]))->toBeTrue("{$script} has no hardened environment-file block");

    return $m[0];
}

/**
 * Runs $block in bash with the scripts' own options, in a directory holding
 * $env as the environment file, then prints the two loaded values. Output goes
 * to a log file, as the deploy's does.
 *
 * @return array{code: int, out: string, log: string}
 */
function evneRun(string $block, string $env, string $after = ''): array
{
    $dir = evneTmp();
    file_put_contents($dir.'/.env', $env);
    chmod($dir.'/.env', 0640);
    $script = "set -euo pipefail\n".$block."echo \"LOADED A=\${A:-} B=\${B:-}\"\n".$after;
    $log = $dir.'/deploy.log';
    $proc = proc_open(['bash', '-c', $script.' ', 'evne'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir, ['PATH' => (string) getenv('PATH')]);
    $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    // The same run with every byte of output written to the log, as the deploy runner does.
    exec('cd '.escapeshellarg($dir).' && bash -c '.escapeshellarg($script).' >'.escapeshellarg($log).' 2>&1');

    return ['code' => $code, 'out' => (string) $out, 'log' => (string) file_get_contents($log)];
}

// ── Every place the environment file is sourced ────────────────────────────

it('loads the environment file only through the hardened block, in every deploy, rollback and helper script', function (string $script) {
    $src = (string) file_get_contents(base_path($script));
    $block = evneBlock($script);

    expect(substr_count($src, 'source ./.env'))->toBe(1)
        // OD-ENVECHO-2 LOW-4: never the slash-free name, which `source` looks up on PATH first.
        ->and(substr_count($src, 'source .env'))->toBe(0)
        ->and($block)->toContain("set -a\n")
        ->and($block)->toMatch('/^source \.\/\.env >\/dev\/null 2>&1$/m')
        ->and($block)->toContain("readonly DMS_ENV_ERR_FD\n")
        ->and($block)->toContain("trap 'dms_env_rc=\$?; echo \"FATAL: the environment file (.env) stopped the script while it was read (exit \${dms_env_rc}); its content is not shown. Aborting — NOT GO\" >&\"\$DMS_ENV_ERR_FD\"; [ \"\$dms_env_rc\" != 0 ] || exit 1' EXIT\n")
        // Armed only while the file is read, then disarmed and the copy closed.
        ->and($block)->toMatch("/source \\.\\/\\.env >\\/dev\\/null 2>&1\n(# [^\n]*\n)?set \\+a\ntrap - EXIT\nexec \\{DMS_ENV_ERR_FD\\}>&-\n\\z/")
        // The existing order contracts still read the same literal (one script keeps its shellcheck note between).
        ->and($src)->toMatch('/set -a\n(# shellcheck [^\n]*\n)?source \.\/\.env/');
})->with(EVNE_SCRIPTS);

it('detects every form of sourcing the environment file (review LOW-2)', function (string $line, bool $sources) {
    expect(evneSourcingLines($line) !== [])->toBe($sources);
})->with([
    'the bare form' => ['source .env', true],
    'the dot form' => ['. .env', true],
    'a one-liner after set -a' => ['set -a; . .env', true],
    'a partial redirect (stdout only)' => ['source .env >/dev/null', true],
    'the hardened form (detected, then judged)' => ['source .env >/dev/null 2>&1', true],
    'a path with a variable' => ['source "$APP_DIR/.env"', true],
    'a relative path' => ['. ./.env 2>/dev/null', true],
    'inside braces' => ['{ source .env; }', true],
    'r6-migrate.sh\'s /proc descriptor' => ['    . "/proc/${BASHPID}/fd/${fd}"', true],
    'a copy of the example file' => ['cp .env.example .env', false],
    'a comment' => ['# source .env', false],
    'a library' => ['. scripts/lib/trusted-path.sh', false],
    'a snapshot library' => ['source "${DEPLOY_TOOLS_DIR}/scripts/lib/r6-migrate.sh"', false],
]);

it('sources the environment file in exactly six places under scripts/: the five hardened lines and r6-migrate.sh\'s probe (review LOW-2)', function () {
    $where = [];
    $files = array_merge(glob(base_path('scripts/*.sh')) ?: [], glob(base_path('scripts/*/*.sh')) ?: []);
    foreach ($files as $file) {
        $rel = substr($file, strlen(base_path()) + 1);
        foreach (evneSourcingLines((string) file_get_contents($file)) as $n => $line) {
            $where[$rel][$n] = trim($line);
        }
    }
    ksort($where);

    $five = array_intersect_key($where, array_flip(EVNE_SCRIPTS));
    expect(count($files))->toBeGreaterThan(20)
        ->and(array_keys($where))->toEqualCanonicalizing(array_merge(EVNE_SCRIPTS, ['scripts/lib/r6-migrate.sh']));
    // Each of the five: one line, discarding both stdout and stderr (a partial redirect fails here).
    foreach ($five as $script => $lines) {
        expect(array_values($lines))->toBe(['source ./.env >/dev/null 2>&1'], $script);
    }
    // r6-migrate.sh: only its root probe's /proc descriptor.
    expect(array_values($where['scripts/lib/r6-migrate.sh']))->toHaveCount(1)
        ->and(array_values($where['scripts/lib/r6-migrate.sh'])[0])->toContain('/proc/');
});

it('discards the shell\'s stderr where r6-migrate.sh\'s root probe sources the environment file (review LOW-2; #721)', function () {
    $lines = evneSourcingLines((string) file_get_contents(base_path('scripts/lib/r6-migrate.sh')));

    expect($lines)->toHaveCount(1)->and(array_values($lines)[0])->toContain('2>/dev/null');
})->skip(fn () => ! evneHas721(), 'needs #721 (5eb0573a, which silences r6-migrate.sh\'s sourcing) in the base; until then that file is #721\'s and is not changed here');

it('sets no EXIT trap before the block, which disarms the trap with `trap - EXIT` (review LOW-5)', function (string $script) {
    $src = (string) file_get_contents(base_path($script));
    $before = substr($src, 0, (int) strpos($src, 'exec {DMS_ENV_ERR_FD}>&2'));
    $traps = array_filter(preg_split('/\R/', $before) ?: [], fn (string $l) => ! preg_match('/^\s*#/', $l) && preg_match('/(^|[;&|{(\s])trap\s.*\bEXIT\b/', $l));

    expect(strpos($src, 'exec {DMS_ENV_ERR_FD}>&2'))->not->toBeFalse()
        ->and(array_values($traps))->toBe([]);
})->with(EVNE_SCRIPTS);

// ── A malformed line never reaches the output; the script still stops ──────

it('never shows a malformed line, credentials included, on stdout, stderr or the log, and still stops the script', function (string $script, string $env) {
    $run = evneRun(evneBlock($script), $env);

    expect($run['code'])->not->toBe(0, $run['out'])
        ->and($run['out'])->not->toContain(EVNE_SECRET)->and($run['log'])->not->toContain(EVNE_SECRET)
        ->and($run['out'])->not->toContain('LOADED')
        // One sanitized line that names the file, the status, and nothing of its content.
        ->and(trim($run['out']))->toMatch(EVNE_FATAL)
        ->and(trim($run['log']))->toMatch(EVNE_FATAL);
    preg_match(EVNE_FATAL, trim($run['out']), $m);
    expect((int) $m[1])->toBe($run['code']);
})->with(function () {
    $s = EVNE_SECRET;
    $cases = [
        'a command the shell cannot find (spaces around =)' => "A=1\nDB_PASSWORD = {$s}\nB=2\n",
        'a syntax error the shell echoes whole' => "A=1\nAPP_X=a){$s}\nB=2\n",
        'an unclosed quote' => "A=1\nAPP_X=\"{$s}\nB=2\n",
        'an unset variable after a credential' => "A=1\nPW={$s}\nB=\${EVNE_UNSET_VARIABLE}\n",
        'a failing last line' => "A=1\nB={$s}\nfalse\n",
        'a byte-order mark on line 1' => "\xEF\xBB\xBFDB_PASSWORD={$s}\nA=1\n",
        'a line that would print the credential' => "A=1\nB=2 echo {$s}\nfalse\n",
    ];
    $rows = [];
    foreach (EVNE_SCRIPTS as $script) {
        foreach ($cases as $label => $env) {
            $rows["{$script}: {$label}"] = [$script, $env];
        }
    }

    return $rows;
});

// ── A clean file behaves exactly as before ─────────────────────────────────

it('loads a clean file exactly as the bare block did: the same variables, no output, and nothing left armed or open', function (string $script) {
    $env = implode("\n", [
        '# a comment', '', 'A=1', 'B="two words"', "C='single'", 'export D=exported', 'E=', 'F=a=b', 'G="with \"escapes\""', 'H=${A}-x', '',
    ]);
    $dump = 'echo "VARS A=${A:-}|B=${B:-}|C=${C:-}|D=${D:-}|E=${E:-}|F=${F:-}|G=${G:-}|H=${H:-}"; for v in A B C D E F G H; do bash -c "printf \"%s=%s;\" $v \"\${$v:-unset}\""; done; echo; ls /proc/$$/fd | wc -l'."\n";
    $old = evneRun("set -a\nsource .env\nset +a\n", $env, $dump);
    $new = evneRun(evneBlock($script), $env, $dump."exit 3\n");
    $newClean = evneRun(evneBlock($script), $env, $dump);

    // Identical values, identically exported to a child, no other output, and the same number of open descriptors.
    expect($old['code'])->toBe(0, $old['out'])->and($newClean['code'])->toBe(0, $newClean['out'])
        ->and($newClean['out'])->toBe($old['out'])
        ->and($newClean['log'])->toBe($old['log'])
        // After the block the trap is disarmed: a later failure prints nothing from it.
        ->and($new['code'])->toBe(3)
        ->and($new['out'])->not->toContain('FATAL: the environment file');
})->with(EVNE_SCRIPTS);

it('refuses an environment file that tries to redirect the message to another descriptor (the copy is read-only)', function () {
    $run = evneRun(evneBlock('scripts/deploy-vps.sh'), "A=1\nDMS_ENV_ERR_FD=1\nB=".EVNE_SECRET."\n");

    expect($run['code'])->not->toBe(0, $run['out'])
        ->and($run['out'])->not->toContain(EVNE_SECRET)
        ->and(trim($run['out']))->toMatch(EVNE_FATAL);
});

it('never lets the environment file end the script as a success, and reports the status it stopped with (review INFO)', function (string $script, string $env, int $expected, string $status) {
    $run = evneRun(evneBlock($script), $env);

    expect($run['code'])->toBe($expected, $run['out'])
        ->and(trim($run['out']))->toMatch(EVNE_FATAL)
        ->and(trim($run['out']))->toContain("(exit {$status})")
        ->and($run['out'])->not->toContain(EVNE_SECRET)->and($run['out'])->not->toContain('LOADED');
})->with(function () {
    $rows = [];
    foreach (EVNE_SCRIPTS as $script) {
        $rows["{$script}: exit 0 inside the file fails (exit 1)"] = [$script, 'A=1
PW='.EVNE_SECRET.'
exit 0
B=2
', 1, '0'];
        $rows["{$script}: exit 7 inside the file keeps its status"] = [$script, 'A=1
exit 7
', 7, '7'];
    }

    return $rows;
});

// ── OD-ENVECHO-2 LOW-4: the environment file is never looked up on PATH ─────

it('names the environment file with a slash wherever it is sourced, so `source` never searches PATH (OD-ENVECHO-2, LOW-4)', function () {
    $bare = [];
    $files = array_merge(glob(base_path('scripts/*.sh')) ?: [], glob(base_path('scripts/*/*.sh')) ?: []);
    foreach ($files as $file) {
        foreach (evneSourcingLines((string) file_get_contents($file)) as $n => $line) {
            // The argument of every `source`/`.` that names the file must contain a slash.
            if (preg_match('/(^|[;&|{(]|\s)(source|\.)\s+"?([^\s;&|"]*\.env)\b/', $line, $m) && ! str_contains($m[3], '/')) {
                $bare[] = substr($file, strlen(base_path()) + 1).':'.$n;
            }
        }
    }

    expect($bare)->toBe([]);
});

it('loads the environment file of the working directory even when PATH holds another one (OD-ENVECHO-2, LOW-4)', function (string $script) {
    $planted = evneTmp();
    file_put_contents($planted.'/.env', "A=planted\nB=planted\n");
    $dir = evneTmp();
    file_put_contents($dir.'/.env', "A=1\nB=2\n");
    $run = function (string $block) use ($planted, $dir): string {
        $proc = proc_open(['bash', '-c', "set -euo pipefail\n".$block."echo \"LOADED A=\${A:-} B=\${B:-}\"\n", 'evne'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir, ['PATH' => $planted.':'.(string) getenv('PATH')]);
        $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);

        return trim((string) $out);
    };

    // Negative control: the slash-free form takes the PATH copy.
    expect($run("set -a\nsource .env >/dev/null 2>&1\nset +a\n"))->toBe('LOADED A=planted B=planted')
        // The committed block takes the working directory's file.
        ->and($run(evneBlock($script)))->toBe('LOADED A=1 B=2');
})->with(EVNE_SCRIPTS);
