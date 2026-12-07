<?php

use Illuminate\Support\Facades\Process;

uses()->group('Cicd', 'ReleaseReservation');

/*
| Release reservation lock + deterministic auto-merge guard (ops tooling).
| `gh` is faked via GH_BIN; no network. State dir is private per test.
| The fake serves view.N.json / ref.N.json on the N-th read when present, so a
| head or base that moves between validation and merge can be simulated.
*/

const RRG_SHA = 'bfc99abb00000000000000000000000000000000';
const RRG_BASE = 'ba5e000000000000000000000000000000000001';
const RRG_MERGE = '3e43000000000000000000000000000000000002';
const RRG_BRANCH = 'feature/sprint-26-phase-26-8-stabilization-closure-go-watch-no-go-report';
const RRG_WORKFLOW = 'Foundation Evidence Gates';
const RRG_REQUIRED = [
    'CICD-CTRL Gate Classifier',
    'NSF-R012 Quality Gate',
    'NSF-R011 Critical Test Gate',
    'Phase 3 Android Clinic App Gate',
    'NSF-9 Release Safety & Automated Smoke Gate',
    'NSF-10 Release Evidence Gate',
];

function rrgEnv(string $dir, array $extra = []): array
{
    $gh = $dir.'/gh';
    file_put_contents($gh, <<<'SH'
#!/usr/bin/env bash
D="$FAKE_GH_DIR"
next() { local n; n=$(( $(cat "$D/$1.n" 2>/dev/null || echo 0) + 1 )); echo "$n" > "$D/$1.n"
  if [ -f "$D/$1.$n.json" ]; then cat "$D/$1.$n.json"; else cat "$D/$1.json"; fi; }
case "$1 $2" in
  "pr view") if [[ "$*" == *files* ]]; then cat "$D/files.json"; elif [[ "$*" == *mergeCommit* ]]; then cat "$D/merged.json"; else next view; fi ;;
  "pr checks") next checks ;;
  "pr merge") echo "MERGED $*" >> "$D/merge.log"; [ -f "$D/merge.fail" ] && exit 1; exit 0 ;;
  api*) case "$2" in *git/ref/heads/*) next ref ;; */commits/*) cat "$D/commit.json" ;; *) exit 1 ;; esac ;;
esac
SH);
    chmod($gh, 0755);

    return array_merge(['GH_BIN' => $gh, 'FAKE_GH_DIR' => $dir, 'DMS_RESERVATION_DIR' => $dir.'/state', 'DMS_MERGE_LOCK_WAIT' => '1'], $extra);
}

function rrgChecks(): array
{
    $c = array_map(fn ($n) => ['name' => $n, 'bucket' => 'pass', 'state' => 'SUCCESS', 'workflow' => RRG_WORKFLOW], RRG_REQUIRED);
    $c[] = ['name' => 'NSF-R011 Critical Test Gate', 'bucket' => 'skipping', 'state' => 'SKIPPED'];
    $c[] = ['name' => 'NSF-R011 Full Suite Gate', 'bucket' => 'skipping', 'state' => 'SKIPPED'];
    $c[] = ['name' => 'CICD-CTRL Selective Module Gate', 'bucket' => 'skipping', 'state' => 'SKIPPED'];

    return $c;
}

function rrgFixture(string $dir, array $o = []): void
{
    $files = $o['files'] ?? ['docs/x.md'];
    file_put_contents($dir.'/view.json', json_encode(['headRefOid' => $o['head'] ?? RRG_SHA, 'mergeStateStatus' => $o['merge'] ?? 'CLEAN', 'baseRefName' => $o['branch'] ?? RRG_BRANCH]));
    file_put_contents($dir.'/checks.json', json_encode($o['checks'] ?? rrgChecks()));
    file_put_contents($dir.'/files.json', json_encode(['files' => $o['rawfiles'] ?? array_map(fn ($p) => ['path' => $p, 'changeType' => 'MODIFIED'], $files), 'changedFiles' => $o['changed'] ?? count($o['rawfiles'] ?? $files)]));
    file_put_contents($dir.'/ref.json', json_encode(['object' => ['sha' => RRG_BASE]]));
    file_put_contents($dir.'/merged.json', json_encode(['mergeCommit' => ['oid' => RRG_MERGE]]));
    file_put_contents($dir.'/commit.json', json_encode(['parents' => [['sha' => $o['parent'] ?? RRG_BASE]]]));
}

function rrgRun(string $script, array $args, string $dir, array $env = [])
{
    return Process::path(base_path())->env(rrgEnv($dir, $env))->run(array_merge(['bash', base_path($script)], $args));
}

function rrgGuard(string $dir, array $extra = [], string $pr = '1')
{
    return rrgRun('scripts/ops/auto-merge-guard.sh', array_merge(['--pr', $pr, '--head-sha', RRG_SHA], $extra), $dir);
}

function rrgDir(): string
{
    $d = tempArtifactDir('rrg-');
    mkdir($d.'/state', 0700, true);

    return $d;
}

function rrgFuture(int $s = 3600): string
{
    return gmdate('Y-m-d\TH:i:s\Z', time() + $s);
}

function rrgReserve(string $d, string $id = 'rel-one', array $env = [])
{
    return rrgRun('scripts/ops/release-reservation.sh', ['reserve', '--release-id', $id, '--target-sha', RRG_SHA, '--not-after', rrgFuture()], $d, $env);
}

it('refuses a pending check', function () {
    $d = rrgDir();
    $c = rrgChecks();
    $c[0] = ['name' => 'NSF-9 Release Safety & Automated Smoke Gate', 'bucket' => 'pending', 'state' => 'IN_PROGRESS'];
    rrgFixture($d, ['checks' => $c]);
    $r = rrgGuard($d);
    expect($r->exitCode())->toBe(1)->and($r->output())->toContain('REFUSE');
});

it('refuses a failed check and an undocumented skip', function () {
    $d = rrgDir();
    rrgFixture($d, ['checks' => array_merge(rrgChecks(), [['name' => 'X', 'bucket' => 'fail', 'state' => 'FAILURE']])]);
    expect(rrgGuard($d)->exitCode())->toBe(1);
    rrgFixture($d, ['checks' => array_merge(rrgChecks(), [['name' => 'Surprise Gate', 'bucket' => 'skipping', 'state' => 'SKIPPED']])]);
    expect(rrgGuard($d)->output())->toContain('undocumented skip');
});

it('refuses when a required check is absent, not merely pending', function () {
    $d = rrgDir();
    foreach (RRG_REQUIRED as $missing) {
        rrgFixture($d, ['checks' => array_values(array_filter(rrgChecks(), fn ($c) => $c['name'] !== $missing))]);
        $r = rrgGuard($d);
        expect($r->exitCode())->toBe(1)->and($r->output())->toContain('required check missing: '.$missing);
    }
});

it('refuses when the critical gate only skipped (no variant passed)', function () {
    $d = rrgDir();
    $c = array_values(array_filter(rrgChecks(), fn ($c) => ! ($c['name'] === 'NSF-R011 Critical Test Gate' && $c['bucket'] === 'pass')));
    rrgFixture($d, ['checks' => $c]);
    expect(rrgGuard($d)->output())->toContain('required check not passed: NSF-R011 Critical Test Gate');
});

it('pins the required check names to the workflow', function () {
    $wf = file_get_contents(base_path('.github/workflows/foundation-evidence-gates.yml'));
    $guard = file_get_contents(base_path('scripts/ops/auto-merge-guard.sh'));
    foreach (RRG_REQUIRED as $n) {
        expect($wf)->toContain('name: '.$n);
        expect($guard)->toContain($n);
    }
});

it('refuses a head mismatch, non-clean merge state or a foreign base branch', function () {
    $d = rrgDir();
    rrgFixture($d, ['head' => str_repeat('a', 40)]);
    expect(rrgGuard($d)->output())->toContain('head moved');
    rrgFixture($d, ['merge' => 'BEHIND']);
    expect(rrgGuard($d)->output())->toContain('CLEAN');
    rrgFixture($d, ['branch' => 'main']);
    expect(rrgGuard($d)->output())->toContain('base branch main');
});

it('goes when all green and prints the pinned merge command without running it', function () {
    $d = rrgDir();
    rrgFixture($d);
    $r = rrgGuard($d, [], '7');
    expect($r->exitCode())->toBe(0)->and($r->output())->toContain('GO')
        ->toContain('gh pr merge 7 --squash --match-head-commit '.RRG_SHA)->toContain(RRG_BASE);
    expect(file_exists($d.'/merge.log'))->toBeFalse();
});

it('executes a pinned merge and verifies the merge parent equals the validated base', function () {
    $d = rrgDir();
    rrgFixture($d);
    $r = rrgGuard($d, ['--execute']);
    expect($r->exitCode())->toBe(0)->and($r->output())->toContain('merged PR 1 as '.RRG_MERGE);
    expect(file_get_contents($d.'/merge.log'))->toContain('--match-head-commit '.RRG_SHA);
});

it('refuses to merge when the head moves after validation', function () {
    $d = rrgDir();
    rrgFixture($d);
    file_put_contents($d.'/view.2.json', json_encode(['headRefOid' => str_repeat('c', 40)]));
    $r = rrgGuard($d, ['--execute']);
    expect($r->exitCode())->toBe(1)->and($r->output())->toContain('head moved before merge');
    expect(file_exists($d.'/merge.log'))->toBeFalse();
});

it('refuses to merge when the base moves after validation', function () {
    $d = rrgDir();
    rrgFixture($d);
    file_put_contents($d.'/ref.2.json', json_encode(['object' => ['sha' => str_repeat('d', 40)]]));
    $r = rrgGuard($d, ['--execute']);
    expect($r->exitCode())->toBe(1)->and($r->output())->toContain('base moved before merge');
    expect(file_exists($d.'/merge.log'))->toBeFalse();
});

it('raises a post-merge alert when the merge parent is not the validated base', function () {
    $d = rrgDir();
    rrgFixture($d, ['parent' => str_repeat('e', 40)]);
    $r = rrgGuard($d, ['--execute']);
    expect($r->exitCode())->toBe(3)->and($r->output())->toContain('POST-MERGE ALERT');
});

it('serialises guarded merges and reservation changes with a lock', function () {
    $d = rrgDir();
    rrgFixture($d);
    $h = fopen($d.'/state/.lock', 'c');
    expect(flock($h, LOCK_EX))->toBeTrue();
    $r = rrgGuard($d, ['--execute']);
    expect($r->exitCode())->toBe(1)->and($r->output())->toContain('holds');
    expect(file_exists($d.'/merge.log'))->toBeFalse();
    expect(rrgReserve($d)->exitCode())->toBe(2);
    flock($h, LOCK_UN);
    fclose($h);
    expect(rrgReserve($d)->exitCode())->toBe(0);
});

it('refuses non-docs paths while a reservation is active, allows docs only, and allows all when none', function () {
    $d = rrgDir();
    rrgFixture($d, ['files' => ['app/Foo.php', 'docs/a.md']]);
    expect(rrgGuard($d)->exitCode())->toBe(0); // no reservation

    expect(rrgReserve($d)->exitCode())->toBe(0);
    $r = rrgGuard($d);
    expect($r->exitCode())->toBe(1)->and($r->output())->toContain('app/Foo.php');

    rrgFixture($d, ['files' => ['docs/a.md', 'deploy/release-approvals/rel-one.approval.sig']]);
    expect(rrgGuard($d)->exitCode())->toBe(0);

    expect(rrgRun('scripts/ops/release-reservation.sh', ['status'], $d)->output())->toContain('ACTIVE_RESERVATIONS=1')->toContain('state=active');
    expect(rrgRun('scripts/ops/release-reservation.sh', ['release', '--release-id', 'rel-one', '--deploy-id', '20261207-101010'], $d)->exitCode())->toBe(0);
    expect(rrgRun('scripts/ops/release-reservation.sh', ['status'], $d)->output())->toContain('ACTIVE_RESERVATIONS=0');
    expect(file_get_contents($d.'/state/reservations.log'))->toContain('RESERVE rel-one')->toContain('RELEASE rel-one deploy=20261207-101010');
});

it('refuses a truncated PR file list while a reservation is active', function () {
    $d = rrgDir();
    rrgFixture($d, ['files' => ['docs/a.md'], 'changed' => 101]);
    rrgReserve($d);
    $r = rrgGuard($d);
    expect($r->exitCode())->toBe(1)->and($r->output())->toContain('truncated');
});

it('rejects malformed reservation arguments, bad expiry and duplicates', function () {
    $d = rrgDir();
    $res = fn (array $a) => rrgRun('scripts/ops/release-reservation.sh', array_merge(['reserve'], $a), $d)->exitCode();
    expect($res(['--release-id', 'X', '--target-sha', 'abc', '--not-after', rrgFuture()]))->toBe(2);
    expect($res(['--release-id', 'rel-two', '--target-sha', RRG_SHA]))->toBe(2);
    expect($res(['--release-id', 'rel-two', '--target-sha', RRG_SHA, '--not-after', rrgFuture(-60)]))->toBe(2);
    expect($res(['--release-id', 'rel-two', '--target-sha', RRG_SHA, '--not-after', rrgFuture(4 * 86400)]))->toBe(2);
    expect($res(['--release-id', 'rel-two', '--target-sha', RRG_SHA, '--not-after', '2026-02-30T00:00:00Z']))->toBe(2);
    expect(rrgReserve($d, 'rel-two')->exitCode())->toBe(0);
    expect(rrgReserve($d, 'rel-two')->exitCode())->toBe(2);
});

it('flags an expired reservation, keeps blocking, and requires a deploy id or a reasoned cancel', function () {
    $d = rrgDir();
    file_put_contents($d.'/state/rel-old.reservation', "release_id=rel-old\ntarget_sha=".RRG_SHA."\nnot_after=2026-01-01T00:00:00Z\nreserved_at=2025-12-31T00:00:00Z\n");
    expect(rrgRun('scripts/ops/release-reservation.sh', ['status'], $d)->output())->toContain('state=EXPIRED');
    file_put_contents($d.'/p', "app/X.php\n");
    $r = rrgRun('scripts/ops/release-reservation.sh', ['check-merge', '--paths-file', $d.'/p'], $d);
    expect($r->exitCode())->toBe(1)->and($r->errorOutput())->toContain('EXPIRED');

    $rel = fn (array $a) => rrgRun('scripts/ops/release-reservation.sh', array_merge(['release', '--release-id', 'rel-old'], $a), $d)->exitCode();
    expect($rel([]))->toBe(2);
    expect($rel(['--deploy-id', 'nope']))->toBe(2);
    expect($rel(['--cancel']))->toBe(2);
    expect($rel(['--cancel', '--reason', 'short']))->toBe(2);
    expect($rel(['--cancel', '--reason', 'approval expired, target superseded']))->toBe(0);
    expect(file_get_contents($d.'/state/reservations.log'))->toContain('CANCEL rel-old reason=approval expired');
});

it('fails closed when python3 is unavailable', function () {
    $d = rrgDir();
    rrgFixture($d);
    $bin = $d.'/bin';
    mkdir($bin);
    symlink('/usr/bin/dirname', $bin.'/dirname');
    $r = Process::path(base_path())->env(rrgEnv($d, ['PATH' => $bin]))
        ->run(['/usr/bin/bash', base_path('scripts/ops/auto-merge-guard.sh'), '--pr', '1', '--head-sha', RRG_SHA]);
    expect($r->exitCode())->toBe(2)->and($r->output())->toContain('python3 is required');
});

it('shares reservations across machines through an optional central git ref', function () {
    $d = rrgDir();
    $origin = $d.'/origin.git';
    $work = $d.'/work';
    Process::run(['git', 'init', '-q', '--bare', $origin])->throw();
    Process::run(['git', 'init', '-q', $work])->throw();
    Process::path($work)->run(['git', '-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '--allow-empty', '-m', 'x'])->throw();
    $sha = trim(Process::path($work)->run(['git', 'rev-parse', 'HEAD'])->throw()->output());
    $central = ['DMS_RESERVATION_CENTRAL_REMOTE' => $origin, 'DMS_RESERVATION_GIT_DIR' => $work];

    $a = rrgRun('scripts/ops/release-reservation.sh', ['reserve', '--release-id', 'rel-c', '--target-sha', $sha, '--not-after', rrgFuture()], $d, $central);
    expect($a->exitCode())->toBe(0);

    // "Machine B": empty local state, same central remote.
    $b = array_merge($central, ['DMS_RESERVATION_DIR' => $d.'/stateB']);
    file_put_contents($d.'/p', "app/X.php\n");
    $r = rrgRun('scripts/ops/release-reservation.sh', ['check-merge', '--paths-file', $d.'/p'], $d, $b);
    expect($r->exitCode())->toBe(1);
    expect(rrgRun('scripts/ops/release-reservation.sh', ['status'], $d, $b)->output())->toContain('rel-c state=central-only');
    expect(rrgRun('scripts/ops/release-reservation.sh', ['reserve', '--release-id', 'rel-c', '--target-sha', $sha, '--not-after', rrgFuture()], $d, $b)->exitCode())->toBe(2);

    // An unreadable central remote fails closed.
    $bad = array_merge($b, ['DMS_RESERVATION_CENTRAL_REMOTE' => $d.'/missing.git']);
    expect(rrgRun('scripts/ops/release-reservation.sh', ['check-merge', '--paths-file', $d.'/p'], $d, $bad)->exitCode())->toBe(1);

    expect(rrgRun('scripts/ops/release-reservation.sh', ['release', '--release-id', 'rel-c', '--deploy-id', '20261207-101010'], $d, $b)->exitCode())->toBe(0);
    expect(rrgRun('scripts/ops/release-reservation.sh', ['check-merge', '--paths-file', $d.'/p'], $d, $b)->exitCode())->toBe(0);
});

it('uses the same path allowlist as the release approval guard', function () {
    $guard = file_get_contents(base_path('scripts/lib/release-approval.sh'));
    $mine = file_get_contents(base_path('scripts/ops/release-reservation.sh'));
    foreach ([
        '^deploy/release-approvals/[a-z0-9][a-z0-9-]{2,79}\.approval(\.sig)?$',
        '^docs/[A-Za-z0-9._/-]+\.md$',
    ] as $re) {
        expect($guard)->toContain($re);
        expect($mine)->toContain($re);
    }
    expect($guard)->toContain('!= *..*')->and($mine)->toContain('!= *..*');
});

// ---- PR #756 independent re-review (68o6) fixes ----

it('commits both guard scripts as executable (H1) and invokes the child through bash', function () {
    $out = Process::path(base_path())->run(['git', 'ls-files', '-s', '--', 'scripts/ops/release-reservation.sh', 'scripts/ops/auto-merge-guard.sh']);
    $lines = array_filter(explode("\n", trim($out->output())));
    expect($lines)->toHaveCount(2);
    foreach ($lines as $l) {
        expect($l)->toStartWith('100755 ');
    }
    expect(file_get_contents(base_path('scripts/ops/auto-merge-guard.sh')))->toContain('bash "$HERE/release-reservation.sh"');
});

it('works from a non-executable copy of the scripts (child called via bash)', function () {
    $d = rrgDir();
    rrgFixture($d);
    mkdir($d.'/ops');
    foreach (['auto-merge-guard.sh', 'release-reservation.sh'] as $f) {
        copy(base_path('scripts/ops/'.$f), $d.'/ops/'.$f);
        chmod($d.'/ops/'.$f, 0644);
    }
    $r = Process::path(base_path())->env(rrgEnv($d))->run(['bash', $d.'/ops/auto-merge-guard.sh', '--pr', '1', '--head-sha', RRG_SHA]);
    expect($r->exitCode())->toBe(0)->and($r->output())->toContain('GO');
});

it('refuses renamed or copied files and unknown change types while reserved (M1)', function () {
    $d = rrgDir();
    rrgReserve($d);
    foreach (['RENAMED', 'COPIED', 'CHANGED', null] as $t) {
        $entry = ['path' => 'docs/deploy-vps.md'] + ($t === null ? [] : ['changeType' => $t]);
        rrgFixture($d, ['rawfiles' => [$entry]]);
        $r = rrgGuard($d);
        expect($r->exitCode())->toBe(1, 'type '.var_export($t, true))->and($r->output())->toContain('RENAMED/COPIED');
    }
    rrgFixture($d, ['rawfiles' => [['path' => 'docs/a.md', 'changeType' => 'ADDED'], ['path' => 'docs/b.md', 'changeType' => 'DELETED']]]);
    expect(rrgGuard($d)->exitCode())->toBe(0);
    // without a reservation a rename does not matter
    rrgRun('scripts/ops/release-reservation.sh', ['release', '--release-id', 'rel-one', '--cancel', '--reason', 'test cleanup only'], $d);
    rrgFixture($d, ['rawfiles' => [['path' => 'docs/deploy-vps.md', 'changeType' => 'RENAMED']]]);
    expect(rrgGuard($d)->exitCode())->toBe(0);
});

it('refuses paths with control characters (L1)', function () {
    $d = rrgDir();
    rrgReserve($d);
    rrgFixture($d, ['files' => ["docs/a.md\ndocs/b.md"]]);
    $r = rrgGuard($d);
    expect($r->exitCode())->toBe(1)->and($r->output())->toContain('control characters');
    file_put_contents($d.'/p', "docs/a.md\rapp/x\n");
    $r2 = rrgRun('scripts/ops/release-reservation.sh', ['check-merge', '--paths-file', $d.'/p'], $d);
    expect($r2->exitCode())->toBe(1)->and($r2->errorOutput())->toContain('control characters');
});

it('does not count a required check that passed in another workflow (L3)', function () {
    $d = rrgDir();
    $c = rrgChecks();
    $c[1]['workflow'] = 'Some Other Workflow';
    rrgFixture($d, ['checks' => $c]);
    expect(rrgGuard($d)->output())->toContain('not from workflow');
    $c[1]['workflow'] = null;
    unset($c[1]['workflow']);
    rrgFixture($d, ['checks' => $c]);
    expect(rrgGuard($d)->exitCode())->toBe(1);
});

it('re-reads the checks under the lock before merging (L2)', function () {
    $d = rrgDir();
    rrgFixture($d);
    $bad = rrgChecks();
    $bad[1]['bucket'] = 'fail';
    file_put_contents($d.'/checks.2.json', json_encode($bad));
    $r = rrgGuard($d, ['--execute']);
    expect($r->exitCode())->toBe(1)->and($r->output())->toContain('REFUSE');
    expect(file_exists($d.'/merge.log'))->toBeFalse();
});

it('alerts when gh pr merge fails but the PR is merged, and refuses when it is not (L5)', function () {
    $d = rrgDir();
    rrgFixture($d);
    touch($d.'/merge.fail');
    file_put_contents($d.'/view.4.json', json_encode(['state' => 'MERGED']));
    $r = rrgGuard($d, ['--execute']);
    expect($r->exitCode())->toBe(3)->and($r->output())->toContain('POST-MERGE ALERT')->toContain('MERGED');

    $d2 = rrgDir();
    rrgFixture($d2);
    touch($d2.'/merge.fail');
    file_put_contents($d2.'/view.4.json', json_encode(['state' => 'OPEN']));
    $r2 = rrgGuard($d2, ['--execute']);
    expect($r2->exitCode())->toBe(1)->and($r2->output())->toContain('REFUSE: gh pr merge failed');
});

it('prints a verdict line when an option value is missing or on an unexpected failure (L6)', function () {
    $d = rrgDir();
    $r = rrgRun('scripts/ops/auto-merge-guard.sh', ['--pr'], $d);
    expect($r->exitCode())->toBe(2)->and($r->output())->toContain('REFUSE: option --pr needs a value');
    $r = rrgRun('scripts/ops/release-reservation.sh', ['reserve', '--release-id'], $d);
    expect($r->exitCode())->not->toBe(0)->and($r->errorOutput())->toContain('REFUSE');
    $r = rrgRun('scripts/ops/release-reservation.sh', ['check-merge', '--paths-file'], $d);
    expect($r->errorOutput())->toContain('REFUSE');
});

it('rejects an option-like --paths-from-ref (L7)', function () {
    $d = rrgDir();
    rrgReserve($d);
    $out = $d.'/pwned';
    $r = rrgRun('scripts/ops/release-reservation.sh', ['check-merge', '--paths-from-ref', '--output='.$out], $d);
    expect($r->exitCode())->toBe(2)->and($r->errorOutput())->toContain('not an option');
    expect(file_exists($out))->toBeFalse();
});

it('refuses an unsafe state dir or lock file (L8)', function () {
    $d = rrgDir();
    rrgFixture($d);
    // group/other-writable state dir
    chmod($d.'/state', 0770);
    $r = rrgRun('scripts/ops/release-reservation.sh', ['status'], $d);
    expect($r->exitCode())->toBe(2)->and($r->errorOutput())->toContain('writable');
    $g = rrgGuard($d, ['--execute']);
    expect($g->exitCode())->toBe(1)->and($g->output())->toContain('writable');
    chmod($d.'/state', 0700);
    // symlinked lock file
    file_put_contents($d.'/elsewhere', '');
    symlink($d.'/elsewhere', $d.'/state/.lock');
    $r = rrgRun('scripts/ops/release-reservation.sh', ['reserve', '--release-id', 'rel-sym', '--target-sha', RRG_SHA, '--not-after', rrgFuture()], $d);
    expect($r->exitCode())->toBe(2)->and($r->errorOutput())->toContain('symlink');
    unlink($d.'/state/.lock');
    // symlinked state dir
    $d2 = rrgDir();
    rrgFixture($d2);
    mkdir($d2.'/real', 0700);
    rmdir($d2.'/state');
    symlink($d2.'/real', $d2.'/state');
    expect(rrgRun('scripts/ops/release-reservation.sh', ['check-merge', '--paths-file', '/dev/null'], $d2)->exitCode())->toBe(2);
    expect(rrgGuard($d2, ['--execute'])->exitCode())->toBe(1);
});

function rrgBig(): string
{
    return str_repeat('x', 3 * 1024 * 1024);
}

it('handles gh JSON larger than the kernel env/argv limits on stdin (GD-1)', function () {
    $d = rrgDir();
    rrgFixture($d);
    $big = rrgBig();
    $checks = rrgChecks();
    $checks[0]['description'] = $big;
    file_put_contents($d.'/checks.json', json_encode($checks));
    file_put_contents($d.'/view.json', json_encode(['headRefOid' => RRG_SHA, 'mergeStateStatus' => 'CLEAN', 'baseRefName' => RRG_BRANCH, 'pad' => $big]));
    file_put_contents($d.'/ref.json', json_encode(['object' => ['sha' => RRG_BASE], 'pad' => $big]));
    file_put_contents($d.'/merged.json', json_encode(['mergeCommit' => ['oid' => RRG_MERGE], 'pad' => $big]));
    file_put_contents($d.'/commit.json', json_encode(['parents' => [['sha' => RRG_BASE]], 'files' => [['patch' => $big]]]));
    $r = rrgGuard($d, ['--execute']);
    expect($r->output())->not->toContain('Argument list too long')->and($r->output())->not->toContain('POST-MERGE ALERT');
    expect($r->exitCode())->toBe(0)->and($r->output())->toContain('merged PR 1 as '.RRG_MERGE);
    // the verdict is still correct for big input: a wrong parent still alerts
    $d2 = rrgDir();
    rrgFixture($d2, ['parent' => 'dead000000000000000000000000000000000003']);
    file_put_contents($d2.'/commit.json', json_encode(['parents' => [['sha' => 'dead000000000000000000000000000000000003']], 'pad' => $big]));
    $r2 = rrgGuard($d2, ['--execute']);
    expect($r2->exitCode())->toBe(3)->and($r2->output())->toContain('POST-MERGE ALERT')->and($r2->output())->toContain('first parent');
});

it('reads a very large PR file list on stdin and still judges it (GD-1)', function () {
    $d = rrgDir();
    $paths = [];
    for ($i = 0; $i < 3000; $i++) {
        $paths[] = 'docs/'.str_repeat('a', 1000).$i.'.md';
    }
    rrgFixture($d, ['files' => $paths]);
    rrgReserve($d);
    $r = rrgRun('scripts/ops/release-reservation.sh', ['check-merge', '--pr', '1'], $d);
    expect($r->errorOutput())->not->toContain('Argument list too long')->and($r->exitCode())->toBe(0)->and($r->output())->toContain('only approval records');
    // a non-docs path in a huge list is still refused
    $paths[] = 'app/Evil.php';
    rrgFixture($d, ['files' => $paths]);
    $r = rrgRun('scripts/ops/release-reservation.sh', ['check-merge', '--pr', '1'], $d);
    expect($r->exitCode())->toBe(1)->and($r->errorOutput())->toContain('app/Evil.php');
});

it('prints exactly one REFUSE line when the EXIT trap catches an unexpected failure (N1)', function () {
    $d = rrgDir();
    rrgFixture($d);
    file_put_contents($d.'/view.2.json', 'not json');   // the pre-merge head re-read
    $r = rrgGuard($d, ['--execute']);
    expect($r->exitCode())->not->toBe(0);
    expect(substr_count($r->output(), 'REFUSE'))->toBe(1)->and($r->output())->toContain('REFUSE: unexpected failure');

    $r = rrgRun('scripts/ops/release-reservation.sh', ['check-merge', '--paths-file', $d], $d);   // cat of a directory
    expect($r->exitCode())->not->toBe(0);
    expect(substr_count($r->errorOutput(), 'REFUSE'))->toBe(1)->and($r->errorOutput())->toContain('unexpected failure');
});

it('prints exactly one REFUSE line for a missing option value (N2)', function () {
    $d = rrgDir();
    $r = rrgRun('scripts/ops/auto-merge-guard.sh', ['--pr'], $d);
    expect(substr_count($r->output().$r->errorOutput(), 'REFUSE'))->toBe(1);
    foreach ([['reserve', '--release-id'], ['reserve', '--target-sha'], ['check-merge', '--pr'], ['check-merge', '--paths-file']] as $a) {
        $r = rrgRun('scripts/ops/release-reservation.sh', $a, $d);
        expect($r->exitCode())->toBe(2);
        expect(substr_count($r->output().$r->errorOutput(), 'REFUSE'))->toBe(1)->and($r->errorOutput())->toContain('needs a value');
    }
});

// 68of L2: the view and checks are separate documents. A view carrying extra
// documents (here the whole valid checks list) must never stand in for checks.
it('refuses when the view output carries the checks document and checks is empty (68of L2)', function () {
    $d = rrgDir();
    rrgFixture($d);
    $view = file_get_contents($d.'/view.json');
    file_put_contents($d.'/view.json', $view."\n".json_encode(rrgChecks()));
    file_put_contents($d.'/checks.json', '');
    $r = rrgGuard($d, ['--execute']);
    expect($r->exitCode())->not->toBe(0)->and($r->output())->toContain('REFUSE')
        ->and(file_exists($d.'/merge.log'))->toBeFalse();
});

// 68of L1: after a successful merge an unreadable merge-commit document is an
// ALERT (exit 3), never a generic REFUSE that hides the merge.
it('alerts, not refuses, when the merge succeeded but the merge commit JSON is malformed (68of L1)', function () {
    $d = rrgDir();
    rrgFixture($d);
    file_put_contents($d.'/merged.json', 'not json');
    $r = rrgGuard($d, ['--execute']);
    expect($r->exitCode())->toBe(3)->and($r->output())->toContain('POST-MERGE ALERT')
        ->and(file_exists($d.'/merge.log'))->toBeTrue();
});
