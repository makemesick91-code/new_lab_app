<?php

use Illuminate\Filesystem\Filesystem;

/*
| Owner-approved remediation (2026-12-01, "N5 OWNER MERGE EVIDENCE AND
| MAINTENANCE REVIEW", task 2): every deploy, rollback and helper script that
| sources the environment file discards the shell's own output while it does,
| because for a malformed line bash echoes the whole line — credentials
| included — into the script's output, which is the root-only deploy log.
| It stays fail closed: a line that fails still stops the script (errexit, as
| before), and a temporary EXIT trap names the file, never its content.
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

    expect(substr_count($src, 'source .env'))->toBe(1)
        ->and($block)->toContain("set -a\n")
        ->and($block)->toMatch('/^source \.env >\/dev\/null 2>&1$/m')
        ->and($block)->toContain("readonly DMS_ENV_ERR_FD\n")
        ->and($block)->toContain("trap 'echo \"FATAL: the environment file (.env) could not be loaded; its content is not shown. Aborting — NOT GO\" >&\"\$DMS_ENV_ERR_FD\"' EXIT\n")
        // Armed only while the file is read, then disarmed and the copy closed.
        ->and($block)->toMatch("/source \\.env >\\/dev\\/null 2>&1\n(# [^\n]*\n)?set \\+a\ntrap - EXIT\nexec \\{DMS_ENV_ERR_FD\\}>&-\n\\z/")
        // The existing order contracts still read the same literal (one script keeps its shellcheck note between).
        ->and($src)->toMatch('/set -a\n(# shellcheck [^\n]*\n)?source \.env/');
})->with(EVNE_SCRIPTS);

it('leaves no other place under scripts/ that sources the environment file with the shell\'s output shown', function () {
    $found = [];
    $files = array_merge(glob(base_path('scripts/*.sh')) ?: [], glob(base_path('scripts/*/*.sh')) ?: []);
    foreach ($files as $file) {
        foreach (preg_split('/\R/', (string) file_get_contents($file)) ?: [] as $n => $line) {
            if (preg_match('/^\s*(source|\.)\s+"?(\$\{?\w+\}?\/)?\.?\/?\.env"?\s*(#.*)?$/', $line)) {
                $found[] = substr($file, strlen(base_path()) + 1).':'.($n + 1);
            }
        }
    }

    expect($found)->toBe([])
        ->and(count($files))->toBeGreaterThan(20);
});

// ── A malformed line never reaches the output; the script still stops ──────

it('never shows a malformed line, credentials included, on stdout, stderr or the log, and still stops the script', function (string $script, string $env) {
    $run = evneRun(evneBlock($script), $env);

    expect($run['code'])->not->toBe(0, $run['out'])
        ->and($run['out'])->not->toContain(EVNE_SECRET)->and($run['log'])->not->toContain(EVNE_SECRET)
        ->and($run['out'])->not->toContain('LOADED')
        // One sanitized line that names the file and nothing of its content.
        ->and(trim($run['out']))->toBe('FATAL: the environment file (.env) could not be loaded; its content is not shown. Aborting — NOT GO')
        ->and(trim($run['log']))->toBe('FATAL: the environment file (.env) could not be loaded; its content is not shown. Aborting — NOT GO');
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
        ->and(trim($run['out']))->toBe('FATAL: the environment file (.env) could not be loaded; its content is not shown. Aborting — NOT GO');
});
