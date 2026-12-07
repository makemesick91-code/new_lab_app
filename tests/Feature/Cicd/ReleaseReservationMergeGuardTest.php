<?php

use Illuminate\Support\Facades\Process;

uses()->group('Cicd', 'ReleaseReservation');

/*
| Release reservation lock + deterministic auto-merge guard (ops tooling).
| `gh` is faked via GH_BIN; no network. State dir is private per test.
*/

const RRG_SHA = 'bfc99abb00000000000000000000000000000000';

function rrgEnv(string $dir): array
{
    $gh = $dir.'/gh';
    file_put_contents($gh, <<<'SH'
#!/usr/bin/env bash
case "$2" in
  view) if [[ "$*" == *files* ]]; then cat "$FAKE_GH_DIR/files.json"; else cat "$FAKE_GH_DIR/view.json"; fi ;;
  checks) cat "$FAKE_GH_DIR/checks.json" ;;
  merge) echo "MERGED $*" >> "$FAKE_GH_DIR/merge.log" ;;
esac
SH);
    chmod($gh, 0755);

    return ['GH_BIN' => $gh, 'FAKE_GH_DIR' => $dir, 'DMS_RESERVATION_DIR' => $dir.'/state'];
}

function rrgFixture(string $dir, array $o = []): void
{
    file_put_contents($dir.'/view.json', json_encode(['headRefOid' => $o['head'] ?? RRG_SHA, 'mergeStateStatus' => $o['merge'] ?? 'CLEAN']));
    file_put_contents($dir.'/checks.json', json_encode($o['checks'] ?? [
        ['name' => 'NSF-R012 Quality Gate', 'bucket' => 'pass', 'state' => 'SUCCESS'],
        ['name' => 'NSF-R011 Critical Test Gate', 'bucket' => 'pass', 'state' => 'SUCCESS'],
        ['name' => 'NSF-R011 Critical Test Gate', 'bucket' => 'skipping', 'state' => 'SKIPPED'],
        ['name' => 'NSF-R011 Full Suite Gate', 'bucket' => 'skipping', 'state' => 'SKIPPED'],
        ['name' => 'NSF-9 Release Safety', 'bucket' => 'pass', 'state' => 'SUCCESS'],
    ]));
    file_put_contents($dir.'/files.json', json_encode(['files' => array_map(fn ($p) => ['path' => $p], $o['files'] ?? ['docs/x.md'])]));
}

function rrgRun(string $script, array $args, string $dir)
{
    return Process::path(base_path())->env(rrgEnv($dir))->run(array_merge(['bash', base_path($script)], $args));
}

function rrgDir(): string
{
    $d = tempArtifactDir('rrg-');
    mkdir($d.'/state', 0700, true);

    return $d;
}

it('refuses a pending check', function () {
    $d = rrgDir();
    rrgFixture($d, ['checks' => [['name' => 'NSF-9 Release Safety', 'bucket' => 'pending', 'state' => 'IN_PROGRESS']]]);
    $r = rrgRun('scripts/ops/auto-merge-guard.sh', ['--pr', '1', '--head-sha', RRG_SHA], $d);
    expect($r->exitCode())->toBe(1)->and($r->output())->toContain('REFUSE')->toContain('not terminal');
});

it('refuses a failed check and an undocumented skip', function () {
    $d = rrgDir();
    rrgFixture($d, ['checks' => [['name' => 'X', 'bucket' => 'fail', 'state' => 'FAILURE']]]);
    expect(rrgRun('scripts/ops/auto-merge-guard.sh', ['--pr', '1', '--head-sha', RRG_SHA], $d)->exitCode())->toBe(1);
    rrgFixture($d, ['checks' => [['name' => 'Surprise Gate', 'bucket' => 'skipping', 'state' => 'SKIPPED']]]);
    expect(rrgRun('scripts/ops/auto-merge-guard.sh', ['--pr', '1', '--head-sha', RRG_SHA], $d)->output())->toContain('undocumented skip');
});

it('refuses a head mismatch or non-clean merge state', function () {
    $d = rrgDir();
    rrgFixture($d, ['head' => str_repeat('a', 40)]);
    expect(rrgRun('scripts/ops/auto-merge-guard.sh', ['--pr', '1', '--head-sha', RRG_SHA], $d)->output())->toContain('head moved');
    rrgFixture($d, ['merge' => 'BEHIND']);
    expect(rrgRun('scripts/ops/auto-merge-guard.sh', ['--pr', '1', '--head-sha', RRG_SHA], $d)->output())->toContain('CLEAN');
});

it('goes when all green and prints the exact merge command without running it', function () {
    $d = rrgDir();
    rrgFixture($d);
    $r = rrgRun('scripts/ops/auto-merge-guard.sh', ['--pr', '7', '--head-sha', RRG_SHA], $d);
    expect($r->exitCode())->toBe(0)->and($r->output())->toContain('GO')
        ->toContain('gh pr merge 7 --squash --match-head-commit '.RRG_SHA);
    expect(file_exists($d.'/merge.log'))->toBeFalse();
    rrgRun('scripts/ops/auto-merge-guard.sh', ['--pr', '7', '--head-sha', RRG_SHA, '--execute'], $d);
    expect(file_get_contents($d.'/merge.log'))->toContain('--match-head-commit '.RRG_SHA);
});

it('refuses non-docs paths while a reservation is active, allows docs only, and allows all when none', function () {
    $d = rrgDir();
    rrgFixture($d, ['files' => ['app/Foo.php', 'docs/a.md']]);
    expect(rrgRun('scripts/ops/auto-merge-guard.sh', ['--pr', '1', '--head-sha', RRG_SHA], $d)->exitCode())->toBe(0); // no reservation

    expect(rrgRun('scripts/ops/release-reservation.sh', ['reserve', '--release-id', 'rel-one', '--target-sha', RRG_SHA], $d)->exitCode())->toBe(0);
    $r = rrgRun('scripts/ops/auto-merge-guard.sh', ['--pr', '1', '--head-sha', RRG_SHA], $d);
    expect($r->exitCode())->toBe(1)->and($r->output())->toContain('app/Foo.php');

    rrgFixture($d, ['files' => ['docs/a.md', 'deploy/release-approvals/rel-one.approval.sig']]);
    expect(rrgRun('scripts/ops/auto-merge-guard.sh', ['--pr', '1', '--head-sha', RRG_SHA], $d)->exitCode())->toBe(0);

    expect(rrgRun('scripts/ops/release-reservation.sh', ['status'], $d)->output())->toContain('ACTIVE_RESERVATIONS=1');
    rrgRun('scripts/ops/release-reservation.sh', ['release', '--release-id', 'rel-one'], $d);
    expect(rrgRun('scripts/ops/release-reservation.sh', ['status'], $d)->output())->toContain('ACTIVE_RESERVATIONS=0');
    expect(file_get_contents($d.'/state/reservations.log'))->toContain('RESERVE rel-one')->toContain('RELEASE rel-one');
});

it('rejects malformed reservation arguments and duplicates', function () {
    $d = rrgDir();
    expect(rrgRun('scripts/ops/release-reservation.sh', ['reserve', '--release-id', 'X', '--target-sha', 'abc'], $d)->exitCode())->toBe(2);
    rrgRun('scripts/ops/release-reservation.sh', ['reserve', '--release-id', 'rel-two', '--target-sha', RRG_SHA], $d);
    expect(rrgRun('scripts/ops/release-reservation.sh', ['reserve', '--release-id', 'rel-two', '--target-sha', RRG_SHA], $d)->exitCode())->toBe(2);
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
