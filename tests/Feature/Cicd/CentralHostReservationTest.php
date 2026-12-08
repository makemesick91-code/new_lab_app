<?php

use Illuminate\Support\Facades\Process;

uses()->group('Cicd', 'ReleaseReservation', 'CentralHostReservation');

/*
| OD-MG-CENTRAL-HOST-1 — central release reservation behind the rule-235 deploy
| operator entrypoint. Hermetic: a private temp store, no sudo, no sshd, no
| network. The fake `ssh` sources the REAL entrypoint and runs its gateway
| validation, its key-fingerprint derivation and its dispatcher validation
| before handing the words to the real host script, so the whole chain except
| sshd/sudo themselves is exercised.
*/

const CHR_SHA = 'bfc99abb00000000000000000000000000000000';
const CHR_BASE = 'ba5e000000000000000000000000000000000001';
const CHR_SHA2 = 'cafe000000000000000000000000000000000002';
// A throwaway ed25519 PUBLIC key blob (no private key exists anywhere).
const CHR_BLOB = 'AAAAC3NzaC1lZDI1NTE5AAAAIOsh7veuoSKFboiC7boQGYbUUDn9E/sNTAxSfRrQX28v';
// `ssh-keygen -l -E sha256` of that key, base64 (without padding).
const CHR_FP_B64 = 'chKOjd9YTmaJt8PrGUuw9Lw5ykGdaiXLAuX4Sn4rI3U';

function chrFp(): string
{
    return hash('sha256', base64_decode(CHR_BLOB));
}

function chrDir(): array
{
    $d = tempArtifactDir('chr-');
    mkdir($d.'/store', 0700);
    mkdir($d.'/local', 0700);
    file_put_contents($d.'/auth', 'publickey ssh-ed25519 '.CHR_BLOB."\n");
    $ssh = $d.'/ssh';
    file_put_contents($ssh, <<<'SH'
#!/usr/bin/env bash
echo "$*" >> "$FAKE_SSH_DIR/ssh.log"
[ -e "$FAKE_SSH_DIR/down" ] && { echo "ssh: connect to host: Connection refused" >&2; exit 255; }
[ -e "$FAKE_SSH_DIR/garbage" ] && { cat "$FAKE_SSH_DIR/garbage"; exit 0; }
req="${@: -1}"
. "$FAKE_ENTRY"
words="$(dms_operator_split "$req")" || { echo "DEPLOY_OPERATOR=DENIED" >&2; exit 64; }
mapfile -t argv <<< "$words"
case "${argv[0]}" in
  reservation-reserve|reservation-release) fp="$(dms_operator_key_fingerprint)" || exit 64; argv+=(--creator "$fp") ;;
esac
dms_operator_validate "${argv[@]}" || exit 64
case "${argv[0]}" in
  reservation-status) set -- status ;;
  reservation-reserve|reservation-release) set -- "${argv[0]#reservation-}" "${argv[@]:1}" ;;
  *) exit 64 ;;
esac
# The real dispatcher runs the host script under env -i with the channel marker.
exec env -u SUDO_USER DMS_RESERVATION_VIA=operator-channel bash "$FAKE_HOST_SCRIPT" "$@"
SH);
    chmod($ssh, 0755);

    return ['dir' => $d, 'store' => $d.'/store', 'ssh' => $ssh];
}

function chrEnv(array $c, array $extra = []): array
{
    return array_merge([
        'DMS_HOST_RESERVATION_DIR' => $c['store'],
        'DMS_RESERVATION_DIR' => $c['dir'].'/local',
        'DMS_RESERVATION_SSH_BIN' => $c['ssh'],
        'FAKE_SSH_DIR' => $c['dir'],
        'FAKE_ENTRY' => base_path('scripts/deploy-operator-entrypoint.sh'),
        'FAKE_HOST_SCRIPT' => base_path('scripts/ops/host-reservation.sh'),
        'SSH_USER_AUTH' => $c['dir'].'/auth',
        'DMS_MERGE_LOCK_WAIT' => '1',
        // Never inherit an operator's sudo context or a channel marker from the runner.
        'SUDO_USER' => false,
        'DMS_RESERVATION_VIA' => false,
    ], $extra);
}

// chrHost — the host script as the dispatcher runs it (operator-channel marker set).
function chrHost(array $c, array $args, array $extra = [])
{
    return Process::path(base_path())->env(chrEnv($c, array_merge(['DMS_RESERVATION_VIA' => 'operator-channel'], $extra)))->run(array_merge(['bash', base_path('scripts/ops/host-reservation.sh')], $args));
}

function chrClient(array $c, array $args, array $extra = [])
{
    return Process::path(base_path())->env(chrEnv($c, $extra))->run(array_merge(['bash', base_path('scripts/ops/release-reservation.sh')], $args));
}

function chrStamp(int $s = 3600): string
{
    return gmdate('Ymd-His', time() + $s);
}

function chrReserveArgs(string $id = 'rel-one', ?string $na = null, string $sha = CHR_SHA): array
{
    return ['reserve', '--release-id', $id, '--target-sha', $sha, '--base-sha', CHR_BASE, '--not-after', $na ?? chrStamp(), '--creator', chrFp()];
}

function chrRecord(string $id, string $notAfter, string $createdAt, array $override = []): string
{
    $f = array_merge(['format' => '1', 'id' => $id, 'target_sha' => CHR_SHA, 'base_sha' => CHR_BASE, 'not_after' => $notAfter, 'created_at' => $createdAt, 'creator' => chrFp()], $override);

    return implode('', array_map(fn ($k, $v) => "{$k}={$v}\n", array_keys($f), $f));
}

function chrEntry(string $fn): string
{
    return '. '.escapeshellarg(base_path('scripts/deploy-operator-entrypoint.sh')).'; '.$fn;
}

// ── 1. the host store ───────────────────────────────────────────────────────

it('reserves, reports and releases one reservation in a private, audited store', function () {
    $c = chrDir();
    $s = chrHost($c, ['status']);
    expect($s->exitCode())->toBe(0)->and($s->output())->toBe("RESERVATION_STORE=OK\nACTIVE_RESERVATIONS=0\n");

    $r = chrHost($c, chrReserveArgs());
    expect($r->exitCode())->toBe(0, $r->errorOutput())->and($r->output())->toStartWith('RESERVED rel-one '.CHR_SHA.' ');

    $rec = $c['store'].'/rel-one.reservation';
    expect(sprintf('%o', fileperms($rec) & 0777))->toBe('600')
        ->and(file_get_contents($rec))->toStartWith("format=1\nid=rel-one\ntarget_sha=".CHR_SHA."\nbase_sha=".CHR_BASE."\nnot_after=")
        ->and(file_get_contents($rec))->toContain('creator='.chrFp());

    $s = chrHost($c, ['status'])->output();
    expect($s)->toMatch('/^RESERVATION id=rel-one target_sha='.CHR_SHA.' base_sha='.CHR_BASE.' not_after=\S+Z created_at=\S+Z creator='.chrFp().' state=active$/m')
        ->and($s)->toContain('ACTIVE_RESERVATIONS=1');

    $rel = chrHost($c, ['release', '--release-id', 'rel-one', '--deploy-id', '20261208-101010', '--creator', chrFp()]);
    expect($rel->exitCode())->toBe(0)->and($rel->output())->toContain('RELEASED rel-one (deploy=20261208-101010)');
    expect(file_exists($rec))->toBeFalse()
        ->and(glob($c['store'].'/released/rel-one--*.reservation'))->toHaveCount(1);

    $audit = file_get_contents($c['store'].'/audit.log');
    expect(substr_count($audit, "\n"))->toBe(2)
        ->and($audit)->toContain('event=RESERVE id=rel-one')
        ->and($audit)->toContain('event=RELEASE id=rel-one target_sha='.CHR_SHA.' deploy=20261208-101010 by='.chrFp());
});

it('lets exactly one of many parallel reservations win', function () {
    $c = chrDir();
    $script = escapeshellarg(base_path('scripts/ops/host-reservation.sh'));
    $na = chrStamp();
    $fp = chrFp();
    $cmd = 'for i in 1 2 3 4 5 6 7 8 9 10; do ( bash '.$script.' reserve --release-id rel-p$i --target-sha '.CHR_SHA.' --base-sha '.CHR_BASE.
        ' --not-after '.$na.' --creator '.$fp.' >/dev/null 2>&1; echo "rc=$?" ) & done; wait';
    $r = Process::env(chrEnv($c, ['DMS_RESERVATION_VIA' => 'operator-channel']))->run(['bash', '-c', $cmd]);
    expect(substr_count($r->output(), 'rc=0'))->toBe(1)
        ->and(substr_count($r->output(), 'rc='))->toBe(10)
        ->and(glob($c['store'].'/*.reservation'))->toHaveCount(1)
        ->and(substr_count(file_get_contents($c['store'].'/audit.log'), 'event=RESERVE'))->toBe(1)
        ->and(chrHost($c, ['status'])->exitCode())->toBe(0);
});

it('keeps an expired reservation blocking until it is released', function () {
    $c = chrDir();
    file_put_contents($c['store'].'/rel-old.reservation', chrRecord('rel-old', '2026-01-02T00:00:00Z', '2026-01-01T00:00:00Z'));
    chmod($c['store'].'/rel-old.reservation', 0600);

    expect(chrHost($c, ['status'])->output())->toContain('id=rel-old')->toContain('state=expired')->toContain('ACTIVE_RESERVATIONS=1');
    $r = chrHost($c, chrReserveArgs('rel-new'));
    expect($r->exitCode())->toBe(2)->and($r->errorOutput())->toContain('held by rel-old');

    expect(chrHost($c, ['release', '--release-id', 'rel-old', '--cancel-code', 'expired', '--reason-commit', str_repeat('d', 64), '--creator', chrFp()])->exitCode())->toBe(0);
    expect(chrHost($c, chrReserveArgs('rel-new'))->exitCode())->toBe(0);
    expect(file_get_contents($c['store'].'/audit.log'))->toContain('event=CANCEL id=rel-old target_sha='.CHR_SHA.' code=expired reason_commit='.str_repeat('d', 64));
});

it('validates release: a deploy id or a reasoned cancel, never both, never neither', function () {
    $c = chrDir();
    chrHost($c, chrReserveArgs());
    $rel = fn (array $a) => chrHost($c, array_merge(['release', '--release-id', 'rel-one'], $a, ['--creator', chrFp()]))->exitCode();
    expect($rel([]))->toBe(2)
        ->and($rel(['--deploy-id', 'nope']))->toBe(2)
        ->and($rel(['--cancel-code', 'superseded']))->toBe(2)
        ->and($rel(['--reason-commit', str_repeat('d', 64)]))->toBe(2)
        ->and($rel(['--cancel-code', 'because-i-said-so', '--reason-commit', str_repeat('d', 64)]))->toBe(2)
        ->and($rel(['--cancel-code', 'other', '--reason-commit', 'Patient Name Here']))->toBe(2)
        ->and($rel(['--cancel-code', 'other', '--reason-commit', str_repeat('d', 63)]))->toBe(2)
        ->and($rel(['--deploy-id', '20261208-101010', '--cancel-code', 'other', '--reason-commit', str_repeat('d', 64)]))->toBe(2);
    expect(chrHost($c, ['release', '--release-id', 'rel-one', '--deploy-id', '20261208-101010'])->exitCode())->toBe(2); // no creator
    expect(chrHost($c, ['release', '--release-id', 'rel-x', '--deploy-id', '20261208-101010', '--creator', chrFp()])->exitCode())->toBe(5);
    expect(glob($c['store'].'/*.reservation'))->toHaveCount(1);
});

it('validates reserve arguments: expiry window, real instants, full SHAs, creator', function (array $args) {
    $c = chrDir();
    $r = chrHost($c, $args);
    expect($r->exitCode())->toBe(2)->and(glob($c['store'].'/*.reservation'))->toBe([]);
})->with([
    'past' => [chrReserveArgs('rel-a', gmdate('Ymd-His', time() - 60))],
    'more than 72h' => [fn () => chrReserveArgs('rel-a', gmdate('Ymd-His', time() + 259200 + 120))],
    'impossible date' => [chrReserveArgs('rel-a', '20270230-000000')],
    'iso form' => [chrReserveArgs('rel-a', '2027-01-01T00:00:00Z')],
    'short sha' => [chrReserveArgs('rel-a', null, 'bfc99abb')],
    'uppercase sha' => [chrReserveArgs('rel-a', null, strtoupper(CHR_SHA))],
    'traversal id' => [chrReserveArgs('../etc', null)],
    'missing creator' => [array_slice(chrReserveArgs(), 0, 9)],
    'bad creator' => [array_merge(array_slice(chrReserveArgs(), 0, 9), ['--creator', 'zz'])],
    'duplicate option' => [array_merge(chrReserveArgs(), ['--release-id', 'rel-b'])],
    'unknown option' => [array_merge(chrReserveArgs(), ['--force'])],
    'missing value' => [['reserve', '--release-id']],
]);

it('fails closed on a corrupt, foreign or unavailable store and writes nothing', function (string $case) {
    $c = chrDir();
    $st = $c['store'];
    $good = chrRecord('rel-c', gmdate('Y-m-d\TH:i:s\Z', time() + 3600), gmdate('Y-m-d\TH:i:s\Z', time() - 60));
    $put = function (string $name, string $body) use ($st) {
        file_put_contents($st.'/'.$name, $body);
        chmod($st.'/'.$name, 0600);
    };
    switch ($case) {
        case 'extra key': $put('rel-c.reservation', $good."extra=1\n");
            break;
        case 'missing key': $put('rel-c.reservation', implode("\n", array_slice(explode("\n", $good), 0, 6))."\n");
            break;
        case 'reordered keys': $put('rel-c.reservation', implode("\n", array_reverse(array_filter(explode("\n", $good))))."\n");
            break;
        case 'id differs from file name': $put('rel-d.reservation', $good);
            break;
        case 'bad sha': $put('rel-c.reservation', str_replace('target_sha='.CHR_SHA, 'target_sha=xyz', $good));
            break;
        case 'window longer than 72h': $put('rel-c.reservation', chrRecord('rel-c', '2026-01-10T00:00:00Z', '2026-01-01T00:00:00Z'));
            break;
        case 'two active records':
            $put('rel-c.reservation', $good);
            $put('rel-e.reservation', str_replace('id=rel-c', 'id=rel-e', $good));
            break;
        case 'group-readable record': $put('rel-c.reservation', $good);
            chmod($st.'/rel-c.reservation', 0640);
            break;
        case 'symlinked record': file_put_contents($c['dir'].'/r', $good);
            symlink($c['dir'].'/r', $st.'/rel-c.reservation');
            break;
        case 'unexpected file': $put('notes.txt', "x\n");
            break;
        case 'leftover temp file': $put('.tmp-rel-c', $good);
            break;
        case 'group-writable store': chmod($st, 0770);
            break;
        case 'missing store': rmdir($st);
            break;
        case 'symlinked store': rmdir($st);
            mkdir($c['dir'].'/real', 0700);
            symlink($c['dir'].'/real', $st);
            break;
        case 'symlinked audit log': file_put_contents($c['dir'].'/a', '');
            symlink($c['dir'].'/a', $st.'/audit.log');
            break;
    }
    $before = is_dir($st) ? scandir($st) : [];
    $s = chrHost($c, ['status']);
    expect($s->exitCode())->toBe(3)->and($s->output())->toMatch('/^RESERVATION_STORE=(INCONSISTENT|UNAVAILABLE)$/m')
        ->and($s->output())->not->toContain('RESERVATION_STORE=OK');
    expect(chrHost($c, chrReserveArgs('rel-z'))->exitCode())->toBe(3);
    expect(chrHost($c, ['release', '--release-id', 'rel-c', '--deploy-id', '20261208-101010', '--creator', chrFp()])->exitCode())->toBe(3);
    $after = is_dir($st) ? scandir($st) : [];
    expect(array_diff($after, $before, ['.lock']))->toBe([]);
})->with(['extra key', 'missing key', 'reordered keys', 'id differs from file name', 'bad sha', 'window longer than 72h', 'two active records',
    'group-readable record', 'symlinked record', 'unexpected file', 'leftover temp file', 'group-writable store', 'missing store', 'symlinked store',
    'symlinked audit log']);

it('ignores the store override when run as root and never takes a path from its caller', function () {
    $code = file_get_contents(base_path('scripts/ops/host-reservation.sh'));
    expect($code)->toContain('readonly DMS_HOST_RESERVATION_STORE=/var/lib/daengtisiams-release/reservations')
        ->and($code)->toMatch('/if \[ "\$\(id -u\)" = "0" \]; then\s+STORE="\$DMS_HOST_RESERVATION_STORE"/')
        ->and($code)->not->toMatch('/\beval\b/')
        ->and($code)->not->toContain('mysql')->and($code)->not->toContain('psql')->and($code)->not->toContain('curl');
    // No store configured at all (non-root, no override): unavailable, never a default in $HOME.
    $c = chrDir();
    $r = Process::env(['DMS_HOST_RESERVATION_DIR' => ''])->run(['bash', base_path('scripts/ops/host-reservation.sh'), 'status']);
    expect($r->exitCode())->toBe(3)->and($r->output())->toContain('RESERVATION_STORE=UNAVAILABLE');
});

// ── 2. the rule-235 entrypoint ──────────────────────────────────────────────

it('derives the creator from the authenticated public key, never from the caller', function () {
    $c = chrDir();
    $fp = trim(Process::env(['SSH_USER_AUTH' => $c['dir'].'/auth'])->run(['bash', '-c', chrEntry('dms_operator_key_fingerprint')])->output());
    expect($fp)->toBe(chrFp())->and($fp)->toBe(bin2hex(base64_decode(CHR_FP_B64.'=')));

    $bad = [
        'missing' => null,
        'empty' => '',
        'password method' => "password\n",
        'two keys' => 'publickey ssh-ed25519 '.CHR_BLOB."\npublickey ssh-ed25519 ".CHR_BLOB."\n",
        'mixed methods' => 'publickey ssh-ed25519 '.CHR_BLOB."\nkeyboard-interactive\n",
        'unknown key type' => 'publickey ssh-dss '.CHR_BLOB."\n",
        'trailing field' => 'publickey ssh-ed25519 '.CHR_BLOB." extra\n",
        'not base64' => "publickey ssh-ed25519 \$(id)AAAAAAAAAAAAAAAA\n",
    ];
    foreach ($bad as $name => $content) {
        $path = $c['dir'].'/auth-'.md5($name);
        if ($content !== null) {
            file_put_contents($path, $content);
        }
        $r = Process::env(['SSH_USER_AUTH' => $path])->run(['bash', '-c', chrEntry('dms_operator_key_fingerprint')]);
        expect($r->exitCode())->not->toBe(0, $name)->and(trim($r->output()))->toBe('', $name);
    }
});

it('appends --creator in the gateway and refuses a write without an authenticated key', function () {
    $c = chrDir();
    $entry = base_path('scripts/deploy-operator-entrypoint.sh');
    // The entrypoint execs /usr/bin/sudo by absolute path; run its gateway function with sudo shadowed.
    $gateway = 'sudo() { printf "%s\n" "$@" > "$FAKE_SSH_DIR/sudo.argv"; }; '.
        'eval "$(declare -f dms_operator_gateway | sed "s#exec /usr/bin/sudo#sudo#")"; dms_operator_gateway';
    $req = 'reservation-reserve --release-id rel-one --target-sha '.CHR_SHA.' --base-sha '.CHR_BASE.' --not-after '.chrStamp();
    $r = Process::env(['SSH_ORIGINAL_COMMAND' => $req, 'SSH_USER_AUTH' => $c['dir'].'/auth', 'FAKE_SSH_DIR' => $c['dir']])
        ->run(['bash', '-c', '. '.escapeshellarg($entry).'; '.$gateway]);
    expect($r->exitCode())->toBe(0, $r->errorOutput());
    $argv = explode("\n", trim(file_get_contents($c['dir'].'/sudo.argv')));
    expect(array_slice($argv, -2))->toBe(['--creator', chrFp()])
        ->and(array_slice($argv, 0, 4))->toBe(['-n', '--', '/usr/local/sbin/dms-deploy-operator', 'reservation-reserve']);

    unlink($c['dir'].'/sudo.argv');
    $r = Process::env(['SSH_ORIGINAL_COMMAND' => $req, 'SSH_USER_AUTH' => '', 'FAKE_SSH_DIR' => $c['dir']])
        ->run(['bash', '-c', '. '.escapeshellarg($entry).'; '.$gateway]);
    expect($r->exitCode())->toBe(64)->and($r->errorOutput())->toContain('DEPLOY_OPERATOR=DENIED')
        ->and(file_exists($c['dir'].'/sudo.argv'))->toBeFalse();

    // The read is allowed without a key fingerprint; it gets no --creator.
    $r = Process::env(['SSH_ORIGINAL_COMMAND' => 'reservation-status', 'SSH_USER_AUTH' => '', 'FAKE_SSH_DIR' => $c['dir']])
        ->run(['bash', '-c', '. '.escapeshellarg($entry).'; '.$gateway]);
    expect($r->exitCode())->toBe(0)->and(trim(file_get_contents($c['dir'].'/sudo.argv')))->toEndWith('reservation-status');
});

it('refuses every injected or malformed reservation request at the gateway', function (string $request) {
    $r = Process::run(['bash', '-c', chrEntry('dms_operator_split '.escapeshellarg($request))]);
    expect($r->exitCode())->not->toBe(0, $request)->and($r->output())->toBe('');
})->with([
    'caller-supplied creator' => ['reservation-reserve --release-id rel-a --target-sha '.CHR_SHA.' --base-sha '.CHR_BASE.' --not-after 20261210-120000 --creator '.str_repeat('a', 64)],
    'release with caller creator' => ['reservation-release --release-id rel-a --deploy-id 20261210-120000 --creator '.str_repeat('a', 64)],
    'status with an argument' => ['reservation-status --all'],
    'chaining' => ['reservation-status; id'],
    'substitution' => ['reservation-release --release-id rel-a --cancel-code $(id) --reason-commit '.str_repeat('d', 64)],
    'free text instead of a code' => ['reservation-release --release-id rel-a --cancel-code patient-name-here --reason-commit '.str_repeat('d', 64)],
    'old free-text reason form' => ['reservation-release --release-id rel-a --cancel-reason superseded-release'],
    'code without digest' => ['reservation-release --release-id rel-a --cancel-code superseded'],
    'short digest' => ['reservation-release --release-id rel-a --cancel-code superseded --reason-commit '.str_repeat('d', 63)],
    'uppercase code' => ['reservation-release --release-id rel-a --cancel-code Superseded --reason-commit '.str_repeat('d', 64)],
    'traversal id' => ['reservation-reserve --release-id ../x --target-sha '.CHR_SHA.' --base-sha '.CHR_BASE.' --not-after 20261210-120000'],
    'abbreviated sha' => ['reservation-reserve --release-id rel-a --target-sha bfc99abb --base-sha '.CHR_BASE.' --not-after 20261210-120000'],
    'iso not-after' => ['reservation-reserve --release-id rel-a --target-sha '.CHR_SHA.' --base-sha '.CHR_BASE.' --not-after 2026-12-10T12:00:00Z'],
    'missing base' => ['reservation-reserve --release-id rel-a --target-sha '.CHR_SHA.' --not-after 20261210-120000'],
    'both release forms' => ['reservation-release --release-id rel-a --deploy-id 20261210-120000 --cancel-code other --reason-commit '.str_repeat('d', 64)],
    'swapped flags' => ['reservation-reserve --target-sha '.CHR_SHA.' --release-id rel-a --base-sha '.CHR_BASE.' --not-after 20261210-120000'],
    'newline' => ["reservation-status\nid"],
    'break-glass through the channel' => ['reservation-release --release-id rel-a --deploy-id 20261210-120000 --break-glass'],
    'break-glass cancel through the channel' => ['reservation-release --release-id rel-a --cancel-code other --reason-commit '.str_repeat('d', 64).' --break-glass'],
    'old unsalted digest option' => ['reservation-release --release-id rel-a --cancel-code other --reason-sha256 '.str_repeat('d', 64)],
]);

it('accepts the gateway form, the dispatcher form only with a creator, and sudo agrees', function () {
    $req = 'reservation-reserve --release-id rel-a --target-sha '.CHR_SHA.' --base-sha '.CHR_BASE.' --not-after 20261210-120000';
    $rel = 'reservation-release --release-id rel-a --cancel-code superseded --reason-commit '.str_repeat('d', 64);
    foreach (['reservation-status', $req, $rel, 'reservation-release --release-id rel-a --deploy-id 20261210-120000'] as $r) {
        $out = Process::run(['bash', '-c', chrEntry('dms_operator_split '.escapeshellarg($r))]);
        expect($out->exitCode())->toBe(0, $r)->and(trim(str_replace("\n", ' ', $out->output())))->toBe($r);
    }
    $v = fn (string $words) => Process::run(['bash', '-c', chrEntry('dms_operator_validate '.$words)])->exitCode();
    expect($v($req.' --creator '.chrFp()))->toBe(0)
        ->and($v($rel.' --creator '.chrFp()))->toBe(0)
        ->and($v($req))->not->toBe(0)
        ->and($v($req.' --creator abc'))->not->toBe(0)
        ->and($v($req.' --creator '.chrFp().' extra'))->not->toBe(0)
        ->and($v('reservation-status --creator '.chrFp()))->not->toBe(0);

    $exprs = array_filter(explode("\n", Process::run(['bash', '-c', '. '.escapeshellarg(base_path('scripts/lib/sudo-policy.sh')).'; dms_sudo_operator_expressions'])->output()));
    $sudo = function (string $args) use ($exprs): bool {
        foreach ($exprs as $e) {
            if (preg_match('/'.str_replace('/', '\/', $e).'/D', $args) === 1) {
                return true;
            }
        }

        return false;
    };
    expect($sudo('reservation-status'))->toBeTrue()
        ->and($sudo($req.' --creator '.chrFp()))->toBeTrue()
        ->and($sudo($rel.' --creator '.chrFp()))->toBeTrue()
        ->and($sudo($req))->toBeFalse()
        ->and($sudo($rel.' --creator '.chrFp().'; id'))->toBeFalse()
        ->and($sudo('reservation-release --release-id rel-a --deploy-id 20261210-120000 --break-glass'))->toBeFalse()
        ->and($sudo('reservation-release --release-id rel-a --deploy-id 20261210-120000 --creator '.chrFp().' --break-glass'))->toBeFalse()
        ->and($v('reservation-release --release-id rel-a --deploy-id 20261210-120000 --break-glass --creator '.chrFp()))->not->toBe(0)
        ->and(implode("\n", $exprs))->not->toContain(',');
    expect(trim(Process::run(['bash', '-c', chrEntry('dms_operator_program reservation-reserve')])->output()))->toBe('scripts/ops/host-reservation.sh');
});

// ── 3. the client (release-reservation.sh) ──────────────────────────────────

it('does not touch the central host unless it is explicitly configured', function () {
    $c = chrDir();
    $r = chrClient($c, ['reserve', '--release-id', 'rel-l', '--target-sha', CHR_SHA, '--not-after', gmdate('Y-m-d\TH:i:s\Z', time() + 3600)]);
    expect($r->exitCode())->toBe(0)->and(file_exists($c['dir'].'/ssh.log'))->toBeFalse();
    file_put_contents($c['dir'].'/p', "app/X.php\n");
    expect(chrClient($c, ['check-merge', '--paths-file', $c['dir'].'/p'])->exitCode())->toBe(1)
        ->and(file_exists($c['dir'].'/ssh.log'))->toBeFalse();
});

it('shares one reservation across machines through the central host and fails closed when it is unreachable', function () {
    $c = chrDir();
    $on = ['DMS_RESERVATION_CENTRAL_HOST' => 'central-test'];
    $na = gmdate('Y-m-d\TH:i:s\Z', time() + 3600);
    $reserve = fn (string $id, array $env) => chrClient($c, ['reserve', '--release-id', $id, '--target-sha', CHR_SHA, '--base-sha', CHR_BASE, '--not-after', $na], $env);

    expect(chrClient($c, ['reserve', '--release-id', 'rel-c', '--target-sha', CHR_SHA, '--not-after', $na], $on)->exitCode())->toBe(2); // no base
    $a = $reserve('rel-c', $on);
    expect($a->exitCode())->toBe(0, $a->errorOutput())->and(glob($c['store'].'/rel-c.reservation'))->toHaveCount(1);

    // "Machine B": empty local state, same host.
    $b = array_merge($on, ['DMS_RESERVATION_DIR' => $c['dir'].'/localB']);
    file_put_contents($c['dir'].'/p', "app/X.php\n");
    $m = chrClient($c, ['check-merge', '--paths-file', $c['dir'].'/p'], $b);
    expect($m->exitCode())->toBe(1)->and($m->errorOutput())->toContain('non-docs paths');
    file_put_contents($c['dir'].'/d', "docs/x.md\n");
    expect(chrClient($c, ['check-merge', '--paths-file', $c['dir'].'/d'], $b)->exitCode())->toBe(0);
    expect(chrClient($c, ['status'], $b)->output())->toContain('rel-c target_sha='.CHR_SHA)->toContain('(central host)');
    expect($reserve('rel-other', $b)->exitCode())->toBe(2);
    expect(glob($c['store'].'/*.reservation'))->toHaveCount(1);

    // Unreachable host or a malformed answer: REFUSE, never "no reservation".
    touch($c['dir'].'/down');
    expect(chrClient($c, ['check-merge', '--paths-file', $c['dir'].'/d'], $b)->exitCode())->toBe(1)
        ->and(chrClient($c, ['status'], $b)->exitCode())->toBe(2)
        ->and($reserve('rel-x', array_merge($on, ['DMS_RESERVATION_DIR' => $c['dir'].'/localC']))->exitCode())->toBe(2)
        ->and(chrClient($c, ['release', '--release-id', 'rel-c', '--deploy-id', '20261208-101010'], $b)->exitCode())->toBe(2);
    unlink($c['dir'].'/down');
    foreach (["RESERVATION_STORE=OK\nACTIVE_RESERVATIONS=0\nextra\n", "ACTIVE_RESERVATIONS=0\n", "RESERVATION_STORE=OK\nACTIVE_RESERVATIONS=1\n", "garbage\n", ''] as $junk) {
        file_put_contents($c['dir'].'/garbage', $junk);
        expect(chrClient($c, ['check-merge', '--paths-file', $c['dir'].'/d'], $b)->exitCode())->toBe(1, json_encode($junk));
    }
    unlink($c['dir'].'/garbage');

    // A cancel from machine B releases it centrally (reason slugged); merges are free again.
    $text = 'Superseded by a newer release (drg Example)';
    expect(chrClient($c, ['release', '--release-id', 'rel-c', '--cancel', '--reason', $text, '--reason-code', 'superseded'], $b)->exitCode())->toBe(0);
    $audit = file_get_contents($c['store'].'/audit.log');
    // 68p2 N-2: the host holds a SALTED commitment; the salt is only in machine B's own log.
    expect(preg_match('/ CANCEL rel-c reason_commit=([0-9a-f]{64}) reason_salt=([0-9a-f]{64}) reason=(.*)$/m', file_get_contents($c['dir'].'/localB/reservations.log'), $m))->toBe(1);
    expect($m[3])->toBe($text)->and($m[1])->toBe(hash('sha256', 'dms-reason-v1:'.$m[2].':'.$text));
    expect($audit)->toContain('event=CANCEL id=rel-c target_sha='.CHR_SHA.' code=superseded reason_commit='.$m[1].' by='.chrFp().' via=operator-channel')
        ->not->toContain(hash('sha256', $text));
    // M-1: no free text reaches the host store, in any file.
    foreach (array_merge([$c['store'].'/audit.log'], glob($c['store'].'/released/*')) as $f) {
        expect(file_get_contents($f))->not->toContain('Example')->not->toContain('newer');
    }
    expect(chrClient($c, ['check-merge', '--paths-file', $c['dir'].'/p'], $b)->exitCode())->toBe(0);
    // Machine A still holds its local file; releasing it with a deploy id works even though the host no longer has it.
    expect(chrClient($c, ['release', '--release-id', 'rel-c', '--deploy-id', '20261208-101010'], $on)->exitCode())->toBe(0);
});

it('reports a host-side expired reservation as EXPIRED and keeps blocking', function () {
    $c = chrDir();
    file_put_contents($c['store'].'/rel-old.reservation', chrRecord('rel-old', '2026-01-02T00:00:00Z', '2026-01-01T00:00:00Z'));
    chmod($c['store'].'/rel-old.reservation', 0600);
    $on = ['DMS_RESERVATION_CENTRAL_HOST' => 'central-test'];
    file_put_contents($c['dir'].'/p', "app/X.php\n");
    $m = chrClient($c, ['check-merge', '--paths-file', $c['dir'].'/p'], $on);
    expect($m->exitCode())->toBe(1)->and($m->errorOutput())->toContain('EXPIRED');
    expect(chrClient($c, ['status'], $on)->output())->toContain('rel-old target_sha='.CHR_SHA.' not_after=2026-01-02T00:00:00Z state=EXPIRED (central host)');
});

it('refuses an option-shaped or unsafe central host name', function () {
    $c = chrDir();
    foreach (['-oProxyCommand=id', 'a b', 'host;id', ''] as $host) {
        $r = chrClient($c, ['status'], ['DMS_RESERVATION_CENTRAL_HOST' => $host]);
        if ($host === '') {
            expect($r->exitCode())->toBe(0);
        } else {
            expect($r->exitCode())->toBe(2, $host)->and(file_exists($c['dir'].'/ssh.log'))->toBeFalse();
        }
    }
});

// ── 4. 68or fixes ───────────────────────────────────────────────────────────

it('refuses a valid-shaped authinfo line that is not publickey (68or L-1)', function () {
    $c = chrDir();
    foreach (['hostbased', 'keyboard-interactive', 'password', 'gssapi-with-mic'] as $method) {
        file_put_contents($c['dir'].'/auth-m', $method.' ssh-ed25519 '.CHR_BLOB."\n");
        $r = Process::env(['SSH_USER_AUTH' => $c['dir'].'/auth-m'])->run(['bash', '-c', chrEntry('dms_operator_key_fingerprint')]);
        expect($r->exitCode())->not->toBe(0, $method)->and(trim($r->output()))->toBe('', $method);
    }
});

it('requires the authinfo file to be a private regular file (68or L-2)', function () {
    $c = chrDir();
    $fp = fn (string $path) => Process::env(['SSH_USER_AUTH' => $path])->run(['bash', '-c', chrEntry('dms_operator_key_fingerprint')]);
    expect(trim($fp($c['dir'].'/auth')->output()))->toBe(chrFp());

    symlink($c['dir'].'/auth', $c['dir'].'/auth-link');
    expect($fp($c['dir'].'/auth-link')->exitCode())->not->toBe(0);
    foreach ([0620, 0602, 0666] as $mode) {
        copy($c['dir'].'/auth', $c['dir'].'/auth-w');
        chmod($c['dir'].'/auth-w', $mode);
        expect($fp($c['dir'].'/auth-w')->exitCode())->not->toBe(0, sprintf('%o', $mode));
        unlink($c['dir'].'/auth-w');
    }
    mkdir($c['dir'].'/auth-dir');
    expect($fp($c['dir'].'/auth-dir')->exitCode())->not->toBe(0);
    expect(file_get_contents(base_path('scripts/deploy-operator-entrypoint.sh')))
        ->toContain('{ [ "$uid" = 0 ] || [ "$uid" = "$(id -u)" ]; } || exit 1');
});

it('keeps the default (host backend OFF) argument parsing identical to before (68or L-3)', function () {
    $c = chrDir();
    foreach (['--base-sha' => CHR_BASE, '--reason-code' => 'other'] as $opt => $val) {
        $r = chrClient($c, ['reserve', '--release-id', 'rel-l', '--target-sha', CHR_SHA, $opt, $val, '--not-after', gmdate('Y-m-d\TH:i:s\Z', time() + 3600)]);
        expect($r->exitCode())->toBe(2)
            ->and(trim($r->errorOutput()))->toBe('REFUSE: release-reservation: unknown argument: '.$opt);
    }
    expect(glob($c['dir'].'/local/*.reservation'))->toBe([])->and(file_exists($c['dir'].'/ssh.log'))->toBeFalse();
});

it('lets only the creating key release or cancel a reservation (68or L-4)', function () {
    $c = chrDir();
    chrHost($c, chrReserveArgs());
    $other = str_repeat('e', 64);
    $r = chrHost($c, ['release', '--release-id', 'rel-one', '--deploy-id', '20261208-101010', '--creator', $other]);
    expect($r->exitCode())->toBe(6)->and($r->errorOutput())->toContain('only its creator');
    $r = chrHost($c, ['release', '--release-id', 'rel-one', '--cancel-code', 'aborted', '--reason-commit', str_repeat('d', 64), '--creator', $other]);
    expect($r->exitCode())->toBe(6);
    expect(glob($c['store'].'/*.reservation'))->toHaveCount(1)
        ->and(substr_count(file_get_contents($c['store'].'/audit.log'), "\n"))->toBe(1);
    expect(chrHost($c, ['release', '--release-id', 'rel-one', '--deploy-id', '20261208-101010', '--creator', chrFp()])->exitCode())->toBe(0);

    // Through the client: a reservation made by another key is reported, not released.
    chrHost($c, ['reserve', '--release-id', 'rel-two', '--target-sha', CHR_SHA, '--base-sha', CHR_BASE, '--not-after', chrStamp(), '--creator', $other]);
    $r = chrClient($c, ['release', '--release-id', 'rel-two', '--deploy-id', '20261208-101010'], ['DMS_RESERVATION_CENTRAL_HOST' => 'central-test']);
    expect($r->exitCode())->toBe(2)->and($r->errorOutput())->toContain('created by another key');
    expect(glob($c['store'].'/rel-two.reservation'))->toHaveCount(1);
});

// ── 5. 68p2 N-1 / N-2 / N-3 hardening (owner: residuals not accepted) ───────

it('attributes a break-glass release to the real administrator, never to the creator (68p2 N-1)', function () {
    $c = chrDir();
    $admin = ['DMS_RESERVATION_VIA' => false, 'SUDO_USER' => 'alice'];
    expect(chrHost($c, chrReserveArgs())->exitCode())->toBe(0);
    $digest = str_repeat('c', 64);
    $r = chrHost($c, ['release', '--release-id', 'rel-one', '--cancel-code', 'aborted', '--reason-commit', $digest, '--break-glass'], $admin);
    expect($r->exitCode())->toBe(0, $r->errorOutput());
    $last = trim(array_slice(explode("\n", trim(file_get_contents($c['store'].'/audit.log'))), -1)[0]);
    expect($last)->toContain('event=CANCEL_BREAK_GLASS id=rel-one target_sha='.CHR_SHA.' code=aborted reason_commit='.$digest)
        ->toContain(' by=admin:alice ')->toContain('record_creator='.chrFp())->toEndWith('break_glass=1')
        ->not->toContain('by='.chrFp());
    $released = glob($c['store'].'/released/rel-one--*.reservation');
    expect($released)->toHaveCount(1)->and(file_get_contents($released[0]))
        ->toContain("released_by=admin:alice\n")->toContain("break_glass=1\n")->not->toContain('released_by='.chrFp());

    // Deploy form too; and a genuine creator release is marked as coming through the channel.
    chrHost($c, chrReserveArgs('rel-two'));
    expect(chrHost($c, ['release', '--release-id', 'rel-two', '--deploy-id', '20261208-101010', '--break-glass'], $admin)->exitCode())->toBe(0);
    chrHost($c, chrReserveArgs('rel-three'));
    expect(chrHost($c, ['release', '--release-id', 'rel-three', '--deploy-id', '20261208-101010', '--creator', chrFp()])->exitCode())->toBe(0);
    $audit = file_get_contents($c['store'].'/audit.log');
    expect($audit)->toContain('event=RELEASE_BREAK_GLASS id=rel-two')
        ->toContain('event=RELEASE id=rel-three target_sha='.CHR_SHA.' deploy=20261208-101010 by='.chrFp().' via=operator-channel')
        ->and(substr_count($audit, 'by=admin:alice'))->toBe(2);
});

it('refuses every direct or channel write that would blur who acted (68p2 N-1)', function () {
    $c = chrDir();
    chrHost($c, chrReserveArgs());
    $snapshot = fn () => [file_get_contents($c['store'].'/audit.log'), glob($c['store'].'/*.reservation'), glob($c['store'].'/released/*')];
    $before = $snapshot();
    $deploy = ['release', '--release-id', 'rel-one', '--deploy-id', '20261208-101010'];
    $cases = [
        'admin impersonates the creator' => [array_merge($deploy, ['--creator', chrFp()]), ['DMS_RESERVATION_VIA' => false, 'SUDO_USER' => 'alice']],
        'root shell without sudo impersonates' => [array_merge($deploy, ['--creator', chrFp()]), ['DMS_RESERVATION_VIA' => false]],
        'admin reserve outside the channel' => [chrReserveArgs('rel-x'), ['DMS_RESERVATION_VIA' => false, 'SUDO_USER' => 'alice']],
        'break-glass with a creator' => [array_merge($deploy, ['--creator', chrFp(), '--break-glass']), ['DMS_RESERVATION_VIA' => false, 'SUDO_USER' => 'alice']],
        'break-glass without a named admin' => [array_merge($deploy, ['--break-glass']), ['DMS_RESERVATION_VIA' => false]],
        'break-glass as root by name' => [array_merge($deploy, ['--break-glass']), ['DMS_RESERVATION_VIA' => false, 'SUDO_USER' => 'root']],
        'break-glass with an injected name' => [array_merge($deploy, ['--break-glass']), ['DMS_RESERVATION_VIA' => false, 'SUDO_USER' => 'alice;id']],
        'break-glass through the channel marker' => [array_merge($deploy, ['--break-glass']), ['SUDO_USER' => 'alice']],
        'break-glass on reserve' => [array_merge(chrReserveArgs('rel-y'), ['--break-glass']), ['DMS_RESERVATION_VIA' => false, 'SUDO_USER' => 'alice']],
        'forged marker value' => [array_merge($deploy, ['--creator', chrFp()]), ['DMS_RESERVATION_VIA' => 'operator-channel-x']],
        'duplicate break-glass' => [array_merge($deploy, ['--break-glass', '--break-glass']), ['DMS_RESERVATION_VIA' => false, 'SUDO_USER' => 'alice']],
    ];
    foreach ($cases as $name => [$args, $env]) {
        $r = chrHost($c, $args, $env);
        expect($r->exitCode())->toBe(2, $name.': '.$r->errorOutput());
        expect($snapshot())->toBe($before, $name);
    }
    // Status (read-only) needs no provenance.
    expect(chrHost($c, ['status'], ['DMS_RESERVATION_VIA' => false])->exitCode())->toBe(0);
    // The real dispatcher is the only setter of the marker, and only for the two writes.
    $entry = file_get_contents(base_path('scripts/deploy-operator-entrypoint.sh'));
    expect(substr_count($entry, 'DMS_RESERVATION_VIA=operator-channel'))->toBe(1)
        ->and($entry)->toContain('set -- "${1#reservation-}" "${@:2}"; via=("DMS_RESERVATION_VIA=operator-channel") ;;')
        ->and($entry)->toContain('"${submission[@]}" "${via[@]}" /usr/bin/bash');
});

it('replays and stale requests change nothing (68p2 hardening)', function () {
    $c = chrDir();
    chrHost($c, chrReserveArgs());
    expect(chrHost($c, chrReserveArgs())->exitCode())->toBe(2); // replayed reserve
    $rel = ['release', '--release-id', 'rel-one', '--deploy-id', '20261208-101010', '--creator', chrFp()];
    expect(chrHost($c, $rel)->exitCode())->toBe(0);
    $audit = file_get_contents($c['store'].'/audit.log');
    $released = glob($c['store'].'/released/*');
    expect(chrHost($c, $rel)->exitCode())->toBe(5) // replayed release
        ->and(chrHost($c, ['release', '--release-id', 'rel-one', '--deploy-id', '20261208-101010', '--break-glass'], ['DMS_RESERVATION_VIA' => false, 'SUDO_USER' => 'alice'])->exitCode())->toBe(5)
        ->and(file_get_contents($c['store'].'/audit.log'))->toBe($audit)
        ->and(glob($c['store'].'/released/*'))->toBe($released);
});

it('never sends an unsalted reason digest; equal reasons give unequal commitments (68p2 N-2)', function () {
    $c = chrDir();
    $on = ['DMS_RESERVATION_CENTRAL_HOST' => 'central-test'];
    $na = gmdate('Y-m-d\TH:i:s\Z', time() + 3600);
    $text = 'drg Example asked to stop';
    foreach (['rel-s1', 'rel-s2'] as $id) {
        expect(chrClient($c, ['reserve', '--release-id', $id, '--target-sha', CHR_SHA, '--base-sha', CHR_BASE, '--not-after', $na], $on)->exitCode())->toBe(0);
        $r = chrClient($c, ['release', '--release-id', $id, '--cancel', '--reason', $text], $on);
        expect($r->exitCode())->toBe(0, $r->errorOutput());
    }
    preg_match_all('/reason_commit=([0-9a-f]{64})/', file_get_contents($c['store'].'/audit.log'), $host);
    preg_match_all('/ CANCEL (rel-s[12]) reason_commit=([0-9a-f]{64}) reason_salt=([0-9a-f]{64}) reason=(.*)$/m', file_get_contents($c['dir'].'/local/reservations.log'), $local, PREG_SET_ORDER);
    expect($host[1])->toHaveCount(2)->and($local)->toHaveCount(2)
        ->and($host[1][0])->not->toBe($host[1][1])
        ->and($host[1])->not->toContain(hash('sha256', $text));
    foreach ($local as $i => $m) {
        expect($m[2])->toBe($host[1][$i])->and($m[2])->toBe(hash('sha256', 'dms-reason-v1:'.$m[3].':'.$text))->and($m[4])->toBe($text);
    }
    expect(file_get_contents($c['store'].'/audit.log'))->not->toContain('reason_salt')->not->toContain('Example');
    expect(file_get_contents($c['dir'].'/ssh.log'))->not->toContain('Example')->not->toContain('reason_salt');
});

it('reads the authinfo from the descriptor it checked, refusing a path swapped mid-check (68p2 N-3)', function () {
    $c = chrDir();
    // A different, equally well-formed PUBLIC key blob (32 bytes of sha256("dms-test-second-key"); no private key exists).
    $otherBlob = 'AAAAC3NzaC1lZDI1NTE5AAAAINhBNWY/rz06V++VHOpJOksdX0/nrCHlhKKR6v5O0UQz';
    file_put_contents($c['dir'].'/auth-other', 'publickey ssh-ed25519 '.$otherBlob."\n");
    chmod($c['dir'].'/auth-other', 0600);
    copy($c['dir'].'/auth', $c['dir'].'/auth-race');
    chmod($c['dir'].'/auth-race', 0600);
    // Shadow stat: on its FIRST call (the path check) swap the path to another
    // inode, as a racing writer would.
    $race = 'stat() { if [ ! -e "$FAKE_SSH_DIR/swapped" ]; then : > "$FAKE_SSH_DIR/swapped"; command stat "$@"; local rc=$?; '.
        'cp "$FAKE_SSH_DIR/auth-other" "$FAKE_SSH_DIR/auth-new" && mv -f "$FAKE_SSH_DIR/auth-new" "$FAKE_SSH_DIR/auth-race"; return $rc; fi; command stat "$@"; }; ';
    $r = Process::env(['SSH_USER_AUTH' => $c['dir'].'/auth-race', 'FAKE_SSH_DIR' => $c['dir']])
        ->run(['bash', '-c', '. '.escapeshellarg(base_path('scripts/deploy-operator-entrypoint.sh')).'; '.$race.'dms_operator_key_fingerprint']);
    expect(file_exists($c['dir'].'/swapped'))->toBeTrue()
        ->and($r->exitCode())->not->toBe(0)
        ->and(trim($r->output()))->toBe('');
    // Control: with no swap the same file yields the (other) key's fingerprint.
    expect(trim(Process::env(['SSH_USER_AUTH' => $c['dir'].'/auth-race'])->run(['bash', '-c', chrEntry('dms_operator_key_fingerprint')])->output()))
        ->toBe(hash('sha256', base64_decode($otherBlob)));
    // Content is read from the checked descriptor, never re-opened by path.
    $code = file_get_contents(base_path('scripts/deploy-operator-entrypoint.sh'));
    expect($code)->toContain('{ exec 3<"$file"; } 2>/dev/null || exit 1')->toContain("stat -L -c '%d:%i|%F|%u|%a|%s' -- /dev/fd/3")
        ->toContain('while IFS= read -r -u 3 line');
});

it('lets a break-glass cancel omit the commitment and never logs a commitment the host did not store (review LOWs)', function () {
    $c = chrDir();
    chrHost($c, chrReserveArgs());
    $r = chrHost($c, ['release', '--release-id', 'rel-one', '--cancel-code', 'aborted', '--break-glass'], ['DMS_RESERVATION_VIA' => false, 'SUDO_USER' => 'alice']);
    expect($r->exitCode())->toBe(0, $r->errorOutput())
        ->and(file_get_contents($c['store'].'/audit.log'))->toContain('event=CANCEL_BREAK_GLASS id=rel-one target_sha='.CHR_SHA.' code=aborted reason_commit=none by=admin:alice');
    // A channel cancel still needs a real commitment.
    chrHost($c, chrReserveArgs('rel-two'));
    expect(chrHost($c, ['release', '--release-id', 'rel-two', '--cancel-code', 'aborted', '--creator', chrFp()])->exitCode())->toBe(2);

    // Client: host has no such reservation (rc 5), local one exists — no commitment/salt is logged.
    $on = ['DMS_RESERVATION_CENTRAL_HOST' => 'central-test'];
    $na = gmdate('Y-m-d\TH:i:s\Z', time() + 3600);
    expect(chrClient($c, ['reserve', '--release-id', 'rel-loc', '--target-sha', CHR_SHA, '--not-after', $na])->exitCode())->toBe(0);
    $r = chrClient($c, ['release', '--release-id', 'rel-loc', '--cancel', '--reason', 'local only reservation'], $on);
    expect($r->exitCode())->toBe(0, $r->errorOutput());
    $log = file_get_contents($c['dir'].'/local/reservations.log');
    expect($log)->toMatch('/ CANCEL rel-loc reason=local only reservation$/m')->not->toContain('reason_salt');
});

it('fails closed and quietly when the authinfo file cannot be opened (review LOW)', function () {
    $c = chrDir();
    copy($c['dir'].'/auth', $c['dir'].'/auth-locked');
    chmod($c['dir'].'/auth-locked', 0000);
    $r = Process::env(['SSH_USER_AUTH' => $c['dir'].'/auth-locked'])->run(['bash', '-c', chrEntry('dms_operator_key_fingerprint')]);
    chmod($c['dir'].'/auth-locked', 0600);
    if (posix_geteuid() === 0) {
        $this->markTestSkipped('root can read a 0000 file');
    }
    expect($r->exitCode())->not->toBe(0)->and(trim($r->output()))->toBe('')->and($r->errorOutput())->not->toContain('auth-locked');
});
