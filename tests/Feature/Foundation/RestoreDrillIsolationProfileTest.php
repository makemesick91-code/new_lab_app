<?php

use Symfony\Component\Process\Process;

/*
 * R6-B6 isolated restore drill (finding A-1; owner directive "R6-B6 ISOLATED RESTORE DRILL", D1–D10).
 *
 * The isolation profile of the sandbox unit, the D6 limits, the result parser and the host-side decision. Every
 * property asserted here exists because a test proved the weaker form unsafe (F-ISO-1/2, DR-1..DR-18 in
 * docs/architecture/r6-b6-isolated-restore-drill-design.md). Static and bash-level checks only: the real sandbox runs
 * in RestoreDrillSandboxRuntimeTest and in the dedicated real-sandbox CI gate.
 */

/** Runs bash with the sandbox library (and the integrity library) loaded. */
function rdipLib(string $script, array $env = []): array
{
    $process = new Process(['bash', '-c', '. "$LIB/restore-integrity.sh"; . "$LIB/restore-sandbox.sh"; '.$script], null, array_merge([
        'LIB' => base_path('scripts/lib'),
        'PATH' => getenv('PATH'),
    ], $env));
    $process->run();

    return ['exit' => (int) $process->getExitCode(), 'out' => $process->getOutput(), 'err' => $process->getErrorOutput()];
}

function rdipProps(string $mode): array
{
    $run = rdipLib('dms_sandbox_properties '.$mode.' dmsdrill-0123456789ab 1024 1536 64 1500 /opt/x/inner.sh /w/archive.dump /w/guard.sql');
    expect($run['exit'])->toBe(0, $run['err']);

    return explode("\n", trim($run['out']));
}

function rdipTemp(string $content): string
{
    $file = tempnam(sys_get_temp_dir(), 'rdip');
    file_put_contents($file, $content);

    return $file;
}

it('requires every isolation property of the sandbox unit, in system and in user mode', function (string $mode) {
    $props = rdipProps($mode);
    $required = [
        'NoNewPrivileges=yes', 'CapabilityBoundingSet=', 'AmbientCapabilities=', 'RestrictSUIDSGID=yes', 'LimitCORE=0', 'CoredumpFilter=0',
        'ProtectSystem=strict', 'ProtectHome=yes', 'PrivateTmp=yes', 'PrivateDevices=yes', 'PrivateIPC=yes',
        'TemporaryFileSystem=/run:ro', 'TemporaryFileSystem=/var:ro', 'TemporaryFileSystem=/etc:ro',
        'BindReadOnlyPaths=/etc/passwd /etc/group /etc/nsswitch.conf /etc/ld.so.cache -/etc/localtime',
        // F-ISO-2: every tmpfs is explicitly noexec; F-ISO-1: a private /dev/shm.
        'TemporaryFileSystem=/srv:size=1024M,mode=1777,noexec,nosuid,nodev',
        'TemporaryFileSystem=/dev/shm:size=64M,mode=1777,noexec,nosuid,nodev',
        // DR-1: PrivateTmp is host disk without a cap.
        'ReadOnlyPaths=/tmp /var/tmp', '--setenv=TMPDIR=/srv',
        // DR-12: host cgroup tree and devpts.
        'InaccessiblePaths=/sys/fs/cgroup /dev/pts',
        'BindReadOnlyPaths=/opt/x/inner.sh:/opt/dmsdrill/inner.sh',
        // PR-6: the structured archive and the load guard, read-only; stdin carries nothing.
        'BindReadOnlyPaths=/w/archive.dump:/opt/dmsdrill/archive.dump /w/guard.sql:/opt/dmsdrill/guard.sql',
        'ProtectKernelTunables=yes', 'ProtectKernelModules=yes', 'ProtectKernelLogs=yes', 'ProtectControlGroups=yes',
        'ProtectProc=invisible', 'ProcSubset=pid', 'RestrictNamespaces=yes', 'MemoryDenyWriteExecute=yes',
        'SystemCallArchitectures=native', 'SystemCallFilter=@system-service',
        'SystemCallFilter=~@privileged @resources @mount @swap @reboot @raw-io @module @debug @obsolete @cpu-emulation @clock',
        // DR-2, DR-4, DR-12: io_uring sockets, memfd execution, keyrings.
        'SystemCallFilter=~memfd_create io_uring_setup io_uring_enter io_uring_register @keyring',
        'RestrictAddressFamilies=AF_UNIX', 'PrivateNetwork=yes', 'IPAddressDeny=any',
        'NoExecPaths=/ /tmp /var/tmp',
        'ExecPaths=/usr/lib/postgresql/16/bin /usr/lib/postgresql/16/lib /usr/lib/x86_64-linux-gnu /usr/lib64 /usr/bin/bash /usr/bin/dash',
        'MemoryMax=1536M', 'MemorySwapMax=0', 'TasksMax=64', 'OOMPolicy=stop', 'KillMode=control-group',
        // PR-1: a signal-killed main process is a failure only under oneshot; its time limit is TimeoutStartSec.
        'Type=oneshot', 'TimeoutStartSec=1500',
    ];
    foreach ($required as $property) {
        expect($props)->toContain($property);
    }
    expect(collect($props)->filter(fn (string $p): bool => str_starts_with($p, 'TemporaryFileSystem=') && ! str_ends_with($p, ':ro') && ! str_contains($p, 'noexec'))->all())->toBe([]);
})->with(['system', 'user']);

it('runs the drill as a DynamicUser named after the run, only in system mode (D2)', function () {
    $system = rdipProps('system');
    $user = rdipProps('user');

    expect($system)->toContain('DynamicUser=yes')
        ->and($system)->toContain('User=dmsdrill-0123456789ab')
        ->and($system)->toContain('--setenv=DRILL_EXPECT_DYNAMIC_UID=1')
        ->and($user)->not->toContain('DynamicUser=yes')
        ->and(collect($user)->contains(fn (string $p): bool => str_starts_with($p, 'User=')))->toBeFalse();
});

it('refuses limits above the D6 pilot ceilings, and never trims them', function (string $args, int $exit, string $message) {
    $run = rdipLib('dms_sandbox_limits_check '.$args);

    expect($run['exit'])->toBe($exit)
        ->and($run['out'])->toContain($message);
})->with([
    'at the ceilings' => ['1 2048 10 30 64', 0, ''],
    'two vCPUs' => ['2 2048 10 30 64', 1, 'vcpu 2 exceeds the pilot ceiling 1 (D6)'],
    'more memory' => ['1 4096 10 30 64', 1, 'memory_mib 4096 exceeds'],
    'more disk' => ['1 2048 11 30 64', 1, 'disk_gib 11 exceeds'],
    'longer' => ['1 2048 10 31 64', 1, 'minutes 31 exceeds'],
    'more tasks' => ['1 2048 10 30 65', 1, 'tasks 65 exceeds'],
    'not a number' => ['1 2048 10 30 x', 1, 'is not a positive integer'],
    'zero' => ['0 2048 10 30 64', 1, 'is not a positive integer'],
]);

it('refuses a unit profile outside the limits or with a tmpfs not smaller than MemoryMax', function (string $args) {
    $run = rdipLib('dms_sandbox_properties '.$args);

    expect($run['exit'])->toBe(2)
        ->and($run['out'])->toBe('');
})->with([
    'tasks above 64' => ['system dmsdrill-0123456789ab 1024 1536 65 1500 /x /a /g'],
    'timeout above 30 min' => ['system dmsdrill-0123456789ab 1024 1536 64 1801 /x /a /g'],
    'memory above 2 GiB' => ['system dmsdrill-0123456789ab 1024 4096 64 1500 /x /a /g'],
    'tmpfs as large as memory' => ['system dmsdrill-0123456789ab 1536 1536 64 1500 /x /a /g'],
    'bad unit name' => ['system dms-restore-drill-x 1024 1536 64 1500 /x /a /g'],
    'unknown mode' => ['root dmsdrill-0123456789ab 1024 1536 64 1500 /x /a /g'],
]);

it('draws a fresh run name of at most 31 characters, valid as a DynamicUser name (DR-11)', function () {
    $run = rdipLib('dms_sandbox_unit_name; dms_sandbox_unit_name');
    $names = explode("\n", trim($run['out']));

    expect($names)->toHaveCount(2)
        ->and($names[0])->toMatch('/^dmsdrill-[0-9a-f]{12}$/')
        ->and(strlen($names[0]))->toBeLessThanOrEqual(31)
        ->and($names[0])->not->toBe($names[1]);
});

it('keeps the inner script to builtins and pinned binaries, restores the structured archive by section as the restore role, superuser locked, fd 3 closed', function () {
    $inner = (string) file_get_contents(base_path('scripts/restore-drill-sandbox-inner.sh'));
    $code = implode("\n", array_filter(explode("\n", $inner), fn (string $l): bool => ! str_starts_with(ltrim($l), '#')));

    expect(preg_match('/(^|[;|&(]\s*|\$\(\s*)(cat|sed|awk|grep|rm|mkdir|sleep|head|tail|cut|tr|date|id|ls|cp|mv|chmod|env|python3?|perl|sh)\s/m', $code))->toBe(0)
        // PR-6 + D5: pg_restore emits each section under a fresh restricted-mode key; psql runs it as the restore role (D4).
        ->and($code)->toContain('"$PGBIN/pg_restore" "${sect[@]}" -L "$list" --restrict-key="$key" -f - "$ARCHIVE" 2> "$R/pg_restore.err" 3>&-')
        // P5-1: dump functions, triggers and ACLs are restored only after every table, row, index and constraint.
        ->and(strpos($code, 'restore_part post_data "$R/list.schema" post-data'))->toBeLessThan(strpos($code, 'restore_part functions "$R/list.functions"'))
        ->and(strpos($code, 'restore_part functions "$R/list.functions"'))->toBeLessThan(strpos($code, 'restore_part triggers "$R/list.triggers"'))
        ->and(strpos($code, 'restore_part triggers "$R/list.triggers"'))->toBeLessThan(strpos($code, 'restore_part acls "$R/list.acls"'))
        ->and($code)->toContain("re_fn='^[0-9]+; [0-9]+ [0-9]+ (FUNCTION [^ ]+ |(COMMENT|ACL) [^ ]+ FUNCTION )'")
        ->and($code)->toContain('-U "$RR" -d "$DB" -f - > "$R/replay.out" 2> "$R/replay.err" 3>&-')
        ->and($code)->toContain('restore_part pre_data "$R/list.schema" pre-data')
        ->and(strpos($code, 'restore_part pre_data "$R/list.schema" pre-data'))->toBeLessThan(strpos($code, '-d "$DB" -f "$GUARD"'))
        ->and(strpos($code, '-d "$DB" -f "$GUARD"'))->toBeLessThan(strpos($code, 'restore_part data "$R/list.schema" data'))
        ->and(strpos($code, 'restore_part data "$R/list.schema" data'))->toBeLessThan(strpos($code, 'restore_part post_data "$R/list.schema" post-data'))
        ->and($code)->toContain('CREATE ROLE :"r" LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS;')
        // DR-5: the bootstrap superuser is NOLOGIN before the first byte of the archive is restored.
        ->and(strpos($code, 'ALTER ROLE :"r" NOLOGIN;'))->toBeLessThan(strpos($code, 'restore_part pre_data "$R/list.schema" pre-data'))
        // DR-10: the server, pg_restore and every psql close the result channel.
        ->and($code)->toContain('> "$R/pg.log" 2>&1 3>&- &')
        ->and(preg_match_all('/"\$PGBIN\/(psql|pg_restore)"(?![^\n]*3>&-)/', $code))->toBe(0)
        // F-ISO-4: always an immediate shutdown; only the SQLSTATE of a failure leaves the unit.
        ->and($code)->toContain('kill -QUIT "$PGPID"')
        ->and($code)->toContain('-v VERBOSITY=sqlstate')
        // PR-5: the per-table digest; PR-8: the extension allowlist.
        ->and($code)->toContain('emit "table_digest=$tdigest"')
        ->and($code)->toContain('emit "extensions_outside_allowlist=$extbad"')
        // P4P-1: function calls tracked by a superuser-only setting, flushed per section; the catalog shape; user code
        // decided from the dependency graph, including references that no longer resolve.
        ->and($code)->toContain('-c track_functions=all')
        // R6B-1: the restore role and the database are named afresh for every run.
        ->and($code)->toContain('RR="drill_restore_$(printf \'%08x\' "$SRANDOM")"')
        ->and($code)->toContain("'SELECT pg_catalog.pg_stat_force_next_flush();'")
        ->and($code)->toContain('emit "user_code_executed=$ucalls"')
        ->and($code)->toContain('emit "catalog_shape=$shape"')
        ->and($code)->toContain("'pg_catalog.pg_attrdef'::pg_catalog.regclass")
        ->and($code)->toContain('NOT EXISTS (SELECT 1 FROM pg_catalog.pg_proc p WHERE p.oid OPERATOR(pg_catalog.=) refs.id)')
        // P4P-1(b): allowlisted extensions are created by the bootstrap superuser before the backup is read; the
        // archive's EXTENSION entries never reach the restore.
        ->and($code)->toContain('CREATE EXTENSION IF NOT EXISTS :"e" WITH SCHEMA public;')
        ->and(strpos($code, 'CREATE EXTENSION IF NOT EXISTS'))->toBeLessThan(strpos($code, "<<< 'ALTER ROLE :\"r\" NOLOGIN;'"))
        ->and($code)->toContain('-L "$list"')
        // DR-3: the effective profile is attested before any input.
        ->and($code)->toContain('fail profile_exec_writable_mount 13')
        ->and($code)->toContain('fail profile_writable_persistent_fs 13')
        ->and($code)->toContain('fail profile_not_dynamic_uid 13')
        ->and($code)->toContain('fail profile_network_interfaces 13')
        ->and(strpos($code, 'emit "profile=attested"'))->toBeLessThan(strpos($code, '"$PGBIN/initdb"'));
});

it('ships none of the prototype-only paths (DR-18)', function (string $path) {
    $code = (string) file_get_contents(base_path($path));

    expect($code)->not->toContain('DRILL_REPLAY_AS')
        ->and($code)->not->toContain('DRILL_TEST_REPORT')
        ->and($code)->not->toContain('DRILL_COMPAT')
        ->and($code)->not->toContain('--relax')
        ->and($code)->not->toContain('--no-trailer-check')
        ->and($code)->not->toContain('drill_test_report');
})->with([
    'scripts/restore-drill-sandbox-inner.sh', 'scripts/lib/restore-sandbox.sh', 'scripts/restore-drill-vm-guest.sh',
    'scripts/restore-drill-vm.sh', 'scripts/lib/restore-vm.sh',
]);

it('parses the result channel strictly: only well-formed lines, each key once, bounded', function () {
    $raw = "DRILL result=GO\nDRILL result=GO\nnoise\nDRILL bad key=1\nDRILL table_count=1\x1b[31m\nDRILL x=".str_repeat('a', 81)."\nDRILL ok_key=1\n";
    $file = rdipTemp($raw);
    $run = rdipLib('dms_sandbox_parse "$F"; echo "dup=$DMS_SANDBOX_DUPLICATES rej=$DMS_SANDBOX_REJECTED"; for k in "${!DMS_SANDBOX_RESULT[@]}"; do echo "$k=${DMS_SANDBOX_RESULT[$k]}"; done | sort', ['F' => $file]);
    unlink($file);

    expect($run['out'])->toContain('dup=1 rej=4')
        ->and($run['out'])->toContain("ok_key=1\nresult=GO")
        ->and($run['out'])->not->toContain('table_count');
});

it('decides GO only when every fact holds, including the per-table digest the host computed (PR-5)', function (array $result, string $args, string $decision) {
    $lines = collect($result)->map(fn (string $v, string $k): string => "DRILL {$k}={$v}")->implode("\n")."\n";
    $file = rdipTemp($lines);
    $run = rdipLib('dms_sandbox_parse "$F"; dms_sandbox_decide '.$args, ['F' => $file]);
    unlink($file);

    expect(trim($run['out']))->toBe($decision);
})->with(function () {
    $d = str_repeat('a', 64);
    $sh = '1:2:0:2:0:0:1';
    $good = ['profile' => 'attested', 'bootstrap_superuser' => 'nologin', 'result' => 'GO', 'migrations_table' => '1', 'user_code_reachable' => '0', 'user_code_executed' => '0', 'catalog_shape' => $sh, 'extensions_outside_allowlist' => '0', 'base_table_count' => '2', 'table_digest' => $d];

    return [
        'all facts hold' => [$good, "0 {$d} 2 {$sh}", 'GO'],
        'unit failed' => [$good, "20 {$d} 2 {$sh}", 'FAIL:unit_exit_20'],
        'profile not attested' => [array_merge($good, ['profile' => 'no']), "0 {$d} 2 {$sh}", 'FAIL:profile_not_attested'],
        'superuser not locked' => [array_diff_key($good, ['bootstrap_superuser' => 1]), "0 {$d} 2 {$sh}", 'FAIL:superuser_not_locked'],
        'sandbox said FAIL' => [array_merge($good, ['result' => 'FAIL', 'stage' => 'replay']), "0 {$d} 2 {$sh}", 'FAIL:sandbox_replay'],
        'no migrations table' => [array_merge($good, ['migrations_table' => '0']), "0 {$d} 2 {$sh}", 'FAIL:no_migrations_table'],
        'user code on a restore path' => [array_merge($good, ['user_code_reachable' => '1']), "0 {$d} 2 {$sh}", 'FAIL:user_code_in_restore_path'],
        'user code not reported' => [array_diff_key($good, ['user_code_reachable' => 1]), "0 {$d} 2 {$sh}", 'FAIL:user_code_in_restore_path'],
        'extension outside the allowlist' => [array_merge($good, ['extensions_outside_allowlist' => '1']), "0 {$d} 2 {$sh}", 'FAIL:extension_outside_allowlist'],
        'user code ran during the restore (P4P-1)' => [array_merge($good, ['user_code_executed' => '1']), "0 {$d} 2 {$sh}", 'FAIL:user_code_executed_in_restore'],
        'function calls not reported (P4P-1)' => [array_diff_key($good, ['user_code_executed' => 1]), "0 {$d} 2 {$sh}", 'FAIL:user_code_executed_in_restore'],
        'a function was dropped (catalog shape, P4P-1)' => [array_merge($good, ['catalog_shape' => '0:2:0:2:0:0:1']), "0 {$d} 2 {$sh}", 'FAIL:catalog_shape_mismatch'],
        'no catalog shape reported' => [array_diff_key($good, ['catalog_shape' => 1]), "0 {$d} 2 {$sh}", 'FAIL:catalog_shape_mismatch'],
        'host shape malformed' => [$good, "0 {$d} 2 noshape", 'FAIL:catalog_shape_mismatch'],
        'tables differ' => [array_merge($good, ['base_table_count' => '1']), "0 {$d} 2 {$sh}", 'FAIL:table_count_mismatch'],
        'one table lost rows (digest differs)' => [array_merge($good, ['table_digest' => str_repeat('b', 64)]), "0 {$d} 2 {$sh}", 'FAIL:per_table_rows_mismatch'],
        'no digest reported' => [array_diff_key($good, ['table_digest' => 1]), "0 {$d} 2 {$sh}", 'FAIL:per_table_rows_mismatch'],
        'host digest malformed' => [$good, "0 nodigest 2 {$sh}", 'FAIL:per_table_rows_mismatch'],
    ];
});

it('fails the decision when the result channel overflows its window or carries NUL padding (VR-5)', function (string $padding) {
    $lines = "DRILL profile=attested\nDRILL bootstrap_superuser=nologin\nDRILL result=GO\nDRILL migrations_table=1\nDRILL base_table_count=2\nDRILL rows_total=3\n";
    $file = rdipTemp($lines.$padding);
    $run = rdipLib('dms_sandbox_parse "$F"; echo "rej=$DMS_SANDBOX_REJECTED"; dms_sandbox_decide 0 0 1 1 2 3', ['F' => $file]);
    unlink($file);

    expect($run['out'])->not->toContain('rej=0')
        ->and(trim(collect(explode("\n", trim($run['out'])))->last()))->toStartWith('FAIL:');
})->with([
    'NUL padding' => [str_repeat("\0", 100)],
    'beyond 8 KiB' => [str_repeat("DRILL pad=x\n", 800)],
]);

it('fails the decision when the result channel carried a duplicate or a rejected line (forgery)', function (string $extra, string $decision) {
    $lines = "DRILL profile=attested\nDRILL bootstrap_superuser=nologin\nDRILL result=GO\nDRILL migrations_table=1\nDRILL user_code_reachable=0\nDRILL user_code_executed=0\nDRILL catalog_shape=1:2:0:2:0:0:1\nDRILL extensions_outside_allowlist=0\nDRILL base_table_count=2\nDRILL table_digest=".str_repeat('a', 64)."\n".$extra;
    $file = rdipTemp($lines);
    $run = rdipLib('dms_sandbox_parse "$F"; dms_sandbox_decide 0 '.str_repeat('a', 64).' 2 1:2:0:2:0:0:1', ['F' => $file]);
    unlink($file);

    expect(trim($run['out']))->toBe($decision);
})->with([
    'forged duplicate' => ["DRILL result=GO\n", 'FAIL:duplicate_result_keys'],
    'injected noise' => ["forged line\n", 'FAIL:rejected_result_lines'],
]);

it('starts the guest agent only in system mode inside the VM image (D2)', function () {
    $unit = (string) file_get_contents(base_path('deploy/restore-drill-vm/dms-restore-drill-guest.service'));

    expect($unit)->toContain('ExecStart=/usr/local/lib/dms-restore-drill/restore-drill-vm-guest.sh /dev/disk/by-id/virtio-dmsdrill-input /dev/disk/by-id/virtio-dmsdrill-output system')
        ->and($unit)->toContain('ExecStopPost=/usr/bin/systemctl --no-block poweroff')
        ->and($unit)->toContain('StandardError=null');
});

/**
 * R6-B6-REOPEN-1 T7: runs the inner script's own re-validation of the four re-creation inputs (extracted between its
 * markers, the code the unit runs) under a hard address-space limit, with the given manifest roles and inputs.
 * Prints "accepted tuples=<n>" or the refusal "stage=<s> exit=<n>".
 */
function rdipInnerInputs(string $roles, string $owner, string $acls, string $defaclOnly = 'none', string $grantOnly = 'none', int $limitKib = 262144): array
{
    $inner = (string) file_get_contents(base_path('scripts/restore-drill-sandbox-inner.sh'));
    $start = strpos($inner, '# R6-B6-REOPEN-1 (Pack 67b §3.2, G-6)');
    $end = strpos($inner, '# F3: the pinned restore-session settings: each');
    expect($start)->toBeInt()->and($end)->toBeInt()->and($end)->toBeGreaterThan($start);
    $script = 'ulimit -v '.$limitKib.'; fail() { echo "stage=$1 exit=$2"; exit "$2"; }; read -r -a ROLES <<< "$RL"; '
        .substr($inner, $start, $end - $start)."\n".'echo "accepted tuples=${#TUPLES[@]}"';
    $p = new Process(['bash', '-c', $script], null, ['RL' => $roles, 'DRILL_SCHEMA_OWNER' => $owner, 'DRILL_DEFAULT_ACLS' => $acls,
        'DRILL_DEFACL_ONLY_ROLES' => $defaclOnly, 'DRILL_GRANT_ONLY_ROLES' => $grantOnly, 'PATH' => getenv('PATH')]);
    $p->run();

    return ['exit' => (int) $p->getExitCode(), 'out' => trim($p->getOutput()), 'err' => $p->getErrorOutput()];
}

/** 32 canonical tuples whose role names are 63 characters long: the largest header value the host can produce. */
function rdipMaxTuples(): array
{
    $n = fn (int $i): string => 'r'.str_pad((string) $i, 62, '0', STR_PAD_LEFT);
    $roles = implode(' ', array_map($n, range(1, 64)));
    $t = [];
    foreach (range(1, 16) as $i) {
        $t[] = $n($i).':public:r:'.$n($i + 32).':arwd';
        $t[] = $n($i).':public:S:'.$n($i + 32).':rwU';
    }

    return [$roles, implode(' ', $t)];
}

it('re-validates the re-creation inputs in the guest with bounded memory: the largest valid value is accepted and a maximum- or over-length one is refused, under a 256 MiB address-space limit (68nc HIGH-1, adversarial)', function (string $case) {
    [$roles, $max] = rdipMaxTuples();
    $value = match ($case) {
        'max valid' => $max,
        'exactly 8192 characters of the allowed alphabet' => str_repeat('a', 8192),
        'over-length by one' => str_repeat('a', 8193),
        // ~100 KB: close to the largest single value an environment variable may carry (128 KiB on Linux)
        'over-length, 100 KB' => str_repeat('a:b ', 25000),
    };
    $run = rdipInnerInputs($roles, 'r'.str_pad('1', 62, '0', STR_PAD_LEFT), $value);

    // The old "{1,8192}" bound compiled to ~1 GB: under this limit bash died before printing anything.
    expect($run['out'])->toBe($case === 'max valid' ? 'accepted tuples=32' : 'stage=default_acls_invalid exit=12', $run['out'].$run['err'])
        ->and(strlen($max))->toBeLessThan(8192);
})->with(['max valid', 'exactly 8192 characters of the allowed alphabet', 'over-length by one', 'over-length, 100 KB']);

it('refuses in the guest a re-creation input the host would refuse too: quotes, an unknown role, a duplicate tuple, a GRANT_ONLY owner, a DEFAULT_ACL_ONLY grantee, more than 32 tuples (G-6; 68nc LOW-5)', function (string $owner, string $acls, string $do, string $go, string $stage) {
    $run = rdipInnerInputs('app_runtime fixture_su dms_owner', $owner, $acls, $do, $go);

    expect($run['out'])->toBe("stage={$stage} exit=12", $run['out'].$run['err']);
})->with([
    'quoted schema owner' => ['app"runtime', 'none', 'none', 'none', 'schema_owner_invalid'],
    'schema owner not a manifest role' => ['stranger', 'none', 'none', 'none', 'schema_owner_invalid'],
    'schema owner is GRANT_ONLY' => ['app_runtime', 'none', 'none', 'app_runtime', 'role_lists_invalid'],
    'role list names a stranger' => ['app_runtime', 'none', 'stranger', 'none', 'role_lists_invalid'],
    'a duplicate tuple' => ['app_runtime', 'fixture_su:-:r:app_runtime:r fixture_su:-:r:app_runtime:r', 'none', 'none', 'default_acls_invalid'],
    'a tuple owned by a GRANT_ONLY role' => ['dms_owner', 'app_runtime:-:r:fixture_su:r', 'none', 'app_runtime', 'default_acls_invalid'],
    'a DEFAULT_ACL_ONLY grantee' => ['app_runtime', 'dms_owner:-:r:fixture_su:r', 'fixture_su', 'none', 'default_acls_invalid'],
    'the owner as its own grantee' => ['app_runtime', 'fixture_su:-:r:fixture_su:r', 'none', 'none', 'default_acls_invalid'],
    'an unknown privilege letter' => ['app_runtime', 'fixture_su:-:r:app_runtime:x', 'none', 'none', 'default_acls_invalid'],
    'privileges out of order' => ['app_runtime', 'fixture_su:-:r:app_runtime:ra', 'none', 'none', 'default_acls_invalid'],
    'a quote in a tuple' => ['app_runtime', "fixture_su:-:r:app'runtime:r", 'none', 'none', 'default_acls_invalid'],
    'two spaces' => ['app_runtime', 'fixture_su:-:r:app_runtime:r  fixture_su:-:S:app_runtime:r', 'none', 'none', 'default_acls_invalid'],
    'thirty-three tuples' => ['app_runtime', implode(' ', array_fill(0, 33, 'fixture_su:-:r:app_runtime:r')), 'none', 'none', 'default_acls_invalid'],
]);

it('refuses in the guest a 33rd DISTINCT tuple and accepts 32 (the duplicate-tuple refusal must not be what refuses it; T8)', function (int $n, string $want) {
    $r = fn (int $i): string => 'r'.str_pad((string) $i, 62, '0', STR_PAD_LEFT);
    $roles = implode(' ', array_map($r, range(1, 66)));
    $acls = implode(' ', array_map(fn (int $i): string => $r($i).':public:r:'.$r($i + 33).':arwd', range(1, $n)));
    $run = rdipInnerInputs($roles, $r(1), $acls);

    expect($run['out'])->toBe($want, $run['out'].$run['err']);
})->with(['32 distinct tuples' => [32, 'accepted tuples=32'], '33 distinct tuples' => [33, 'stage=default_acls_invalid exit=12']]);

it('pins the grammar cap that makes the guest\'s 8192-character length check an equivalent mutant (68ni LOW-2, M2): the longest valid value is 32 x 141 + 31 = 4543 characters', function () {
    $inner = (string) file_get_contents(base_path('scripts/restore-drill-sandbox-inner.sh'));
    // The bound's inputs: names of at most 63 characters, schema "public" (6) at most, one type letter, at most four
    // privilege letters, at most 32 tuples, one separator between tuples.
    expect($inner)->toContain('[[ "$t" =~ ^([a-z_][a-z0-9_]{0,62}):(-|public):(r):([a-z_][a-z0-9_]{0,62}):(a?r?w?d?)$ ]]')
        ->and($inner)->toContain('[[ "$t" =~ ^([a-z_][a-z0-9_]{0,62}):(-|public):(S):([a-z_][a-z0-9_]{0,62}):(r?w?U?)$ ]]')
        ->and($inner)->toContain('[ "${#TUPLES[@]}" -lt 32 ] || fail default_acls_invalid 12');
    $max = 63 + 1 + 6 + 1 + 1 + 1 + 63 + 1 + 4;
    $cap = 32 * $max + 31;
    $r = fn (int $i): string => 'r'.str_pad((string) $i, 62, '0', STR_PAD_LEFT);
    $value = implode(' ', array_map(fn (int $i): string => $r($i).':public:r:'.$r($i + 32).':arwd', range(1, 32)));
    $run = rdipInnerInputs(implode(' ', array_map($r, range(1, 64))), $r(1), $value);

    expect($max)->toBe(141)->and($cap)->toBe(4543)->and(strlen($value))->toBe($cap)
        ->and($cap)->toBeLessThan(8192)
        ->and($run['out'])->toBe('accepted tuples=32', $run['out'].$run['err']);
});

it('validates the default-privilege header value in dms_sandbox_run with bounded memory before any unit starts (68nc HIGH-1, second site, adversarial)', function (string $case) {
    [$roles, $max] = rdipMaxTuples();
    $value = match ($case) {
        'max valid' => $max,
        'exactly 8192 characters' => str_repeat('a', 8192),
        'over-length by one' => str_repeat('a', 8193),
        '100 KB' => str_repeat('a:b ', 25000),
    };
    // systemd-run is replaced by a stand-in: the test reaches it only if the validation passed.
    $run = rdipLib('ulimit -v 262144; T=$(mktemp -d); systemd-run() { : > "$T/launched"; return 0; }; DMS_SANDBOX_DEFAULT_ACLS="$V"; '
        .'dms_sandbox_run user dmsdrill-0123456789ab "$T/raw" "$T/err" "app_runtime" C.UTF-8 app_runtime none; echo "rc=$?"; '
        .'[ -e "$T/launched" ] && echo launched=yes || echo launched=no; rm -rf -- "$T"', ['V' => $value]);

    if ($case === 'over-length by one' || $case === '100 KB') {
        expect($run['out'])->toContain('rc=2')->and($run['out'])->toContain('launched=no')->and($run['err'])->toContain('bad default privileges');
    } else {
        expect($run['out'])->toContain('launched=yes', $run['out'].$run['err'])->and($run['err'])->not->toContain('bad default privileges');
    }
})->with(['max valid', 'exactly 8192 characters', 'over-length by one', '100 KB']);

it('re-creates the schema owner and the default privileges only as the restore role, after the superuser is locked, from :"var" variables and a fixed keyword table (I-2 conditions; SU-1)', function () {
    $inner = (string) file_get_contents(base_path('scripts/restore-drill-sandbox-inner.sh'));
    $code = implode("\n", array_filter(explode("\n", $inner), fn (string $l): bool => ! str_starts_with(ltrim($l), '#')));
    $lock = strpos($code, "<<< 'ALTER ROLE :\"r\" NOLOGIN;'");
    preg_match_all('/su_sql |-U "\$SU"/', $code, $m, PREG_OFFSET_CAPTURE);
    $after = array_filter($m[0], fn (array $hit): bool => $hit[1] > $lock && ! str_starts_with(substr($code, $hit[1] - 12, 12), 'su_sql() { '));

    expect($lock)->toBeInt()
        // SU-1: every superuser statement precedes the lock (the pg_isready probe is not a statement)
        ->and(array_values(array_filter($after, fn (array $hit): bool => ! str_contains(substr($code, $hit[1] - 40, 80), 'pg_isready'))))->toBe([])
        // steps 1 and 4: own restore-role sessions, restricted mode, pinned, measured
        ->and($code)->toContain('| PGOPTIONS="$PIN_OPTS" "$PGBIN/psql" -X -q -At -v ON_ERROR_STOP=1 -v VERBOSITY=sqlstate "$@" -h "$R/data" -U "$RR" -d "$DB" -f - > "$R/replay.out" 2> "$R/replay.err" 3>&-')
        ->and($code)->toContain('printf \'%s\n\' "\\\\restrict ${key}" "$stmts"')
        ->and($code)->toContain('recreate_part schema_owner \'ALTER SCHEMA public OWNER TO :"o";\' -v o="$SCHEMA_OWNER"')
        ->and($code)->toContain('ALTER DEFAULT PRIVILEGES FOR ROLE :\"o${i}\" ${inschema}GRANT ${kws} ON ${objs} TO :\"g${i}\";')
        ->and($code)->toContain('ra) kw=INSERT ;; rr | Sr) kw=SELECT ;; rw | Sw) kw=UPDATE ;; rd) kw=DELETE ;; SU) kw=USAGE ;; *) fail default_acls_invalid 12 ;;')
        // condition 2: the schema owner before pre-data, the default privileges after the ACL phase
        ->and(strpos($code, 'recreate_part schema_owner'))->toBeGreaterThan($lock)
        ->and(strpos($code, 'recreate_part schema_owner'))->toBeLessThan(strpos($code, 'restore_part pre_data "$R/list.schema" pre-data'))
        ->and(strpos($code, 'recreate_part default_privileges'))->toBeGreaterThan(strpos($code, 'restore_part acls "$R/list.acls"'))
        ->and(strpos($code, 'recreate_part default_privileges'))->toBeLessThan(strpos($code, 'emit "env_digest=${envd}"'))
        // condition 3: no grant is created, revoked or altered after the lock
        ->and(preg_match('/\b(GRANT|REVOKE)\b(?!\s+\$\{kws\})/', substr($code, $lock + 40, (int) strpos($code, 'emit "replay=ok"') - $lock - 40)))->toBe(0)
        // D-4: 6 sessions, plus one per re-creation step
        ->and($code)->toContain('[ "${#SECTION_ENV[@]}" = "$SESSIONS_EXPECTED" ] || envd=inconsistent');
});

it('lets no non-member, non-superuser role set another role\'s default privileges or take schema public (SU-6 negative control, real PostgreSQL 16)', function () {
    $bin = '/usr/lib/postgresql/16/bin';
    if (! is_executable("{$bin}/initdb")) {
        $this->markTestSkipped('needs the PostgreSQL 16 server binaries');
    }
    $p = new Process(['bash', '-c', <<<'SH'
        set -u; B=/usr/lib/postgresql/16/bin; D=$(mktemp -d /tmp/rdsu6.XXXXXX); trap '"$B/pg_ctl" -D "$D/data" -m immediate stop > /dev/null 2>&1; rm -rf -- "$D"' EXIT
        "$B/initdb" -D "$D/data" -U drill_super --auth=trust > /dev/null 2>&1 || exit 7
        "$B/pg_ctl" -D "$D/data" -w -o "-k $D -c listen_addresses= -p 55439" start > /dev/null 2>&1 || exit 7
        q() { "$B/psql" -X -Atq -h "$D" -p 55439 -v VERBOSITY=sqlstate "$@" 2>&1; }
        q -U drill_super -d postgres -c 'CREATE ROLE fixture_su NOLOGIN' -c 'CREATE ROLE stranger LOGIN NOSUPERUSER' -c 'CREATE DATABASE d OWNER stranger' > /dev/null
        echo "defacl_superuser=$(q -U stranger -d d -c 'ALTER DEFAULT PRIVILEGES FOR ROLE drill_super GRANT SELECT ON TABLES TO stranger')"
        echo "defacl_other=$(q -U stranger -d d -c 'ALTER DEFAULT PRIVILEGES FOR ROLE fixture_su GRANT SELECT ON TABLES TO stranger')"
        echo "schema_to_other=$(q -U stranger -d d -c 'ALTER SCHEMA public OWNER TO fixture_su')"
        SH]);
    $p->setTimeout(120);
    $p->run();

    expect($p->getExitCode())->toBe(0, $p->getOutput().$p->getErrorOutput())
        ->and($p->getOutput())->toContain('defacl_superuser=ERROR:  42501')
        ->and($p->getOutput())->toContain('defacl_other=ERROR:  42501')
        ->and($p->getOutput())->toContain('schema_to_other=ERROR:  42501');
});

it('counts ownership across every catalog with an owner column, pg_default_acl for GRANT_ONLY roles only (68mu I-4)', function () {
    $inner = (string) file_get_contents(base_path('scripts/restore-drill-sandbox-inner.sh'));
    $start = strpos($inner, "read -r -d '' OWNED_SQL <<'SQL'");
    $end = strpos($inner, "\nSQL\n", (int) $start);
    expect($start)->toBeInt()->and($end)->toBeInt();
    $sql = substr($inner, (int) $start, (int) $end - (int) $start);
    $pairs = ['pg_class' => 'relowner', 'pg_proc' => 'proowner', 'pg_type' => 'typowner', 'pg_namespace' => 'nspowner',
        'pg_operator' => 'oprowner', 'pg_opclass' => 'opcowner', 'pg_opfamily' => 'opfowner', 'pg_collation' => 'collowner',
        'pg_conversion' => 'conowner', 'pg_ts_config' => 'cfgowner', 'pg_ts_dict' => 'dictowner', 'pg_extension' => 'extowner',
        'pg_event_trigger' => 'evtowner', 'pg_publication' => 'pubowner', 'pg_subscription' => 'subowner',
        'pg_foreign_data_wrapper' => 'fdwowner', 'pg_foreign_server' => 'srvowner', 'pg_largeobject_metadata' => 'lomowner',
        'pg_statistic_ext' => 'stxowner', 'pg_database' => 'datdba'];
    foreach ($pairs as $catalog => $column) {
        expect(preg_match('/SELECT [a-z]+\.'.$column.'( AS o)? FROM pg_catalog\.'.$catalog.' [a-z]+( |\n|$)/', $sql))->toBe(1, "{$catalog}.{$column}");
    }

    expect($sql)->toContain('SELECT da.defaclrole FROM pg_catalog.pg_default_acl da WHERE :withdefacl')
        ->and($inner)->toContain('donly_owned="$(vsqlv "$OWNED_SQL" -v l="$DEFACL_ONLY" -v withdefacl=false)"')
        ->and($inner)->toContain('gonly_owned="$(vsqlv "$OWNED_SQL" -v l="$GRANT_ONLY" -v withdefacl=true)"')
        // SU-3: the bootstrap superuser still NOLOGIN and no other superuser, checked after the replay
        ->and($inner)->toContain('[ "$sulock" = 0 ] || fail superuser_lock 30');
});

it('counts, on a real PostgreSQL 16 and as a non-superuser, an object of every ownable kind a manifest role can be given (68mu I-4)', function () {
    $bin = '/usr/lib/postgresql/16/bin';
    if (! is_executable("{$bin}/initdb")) {
        $this->markTestSkipped('needs the PostgreSQL 16 server binaries');
    }
    $inner = (string) file_get_contents(base_path('scripts/restore-drill-sandbox-inner.sh'));
    $start = strpos($inner, "read -r -d '' OWNED_SQL <<'SQL'") + strlen("read -r -d '' OWNED_SQL <<'SQL'\n");
    $sql = substr($inner, $start, (int) strpos($inner, "\nSQL\n", $start) - $start);
    $dir = trim((string) shell_exec('mktemp -d /tmp/rdi4.XXXXXX'));
    file_put_contents("{$dir}/owned.sql", $sql."\n");
    $p = new Process(['bash', '-c', <<<'SH'
        set -u; B=/usr/lib/postgresql/16/bin; trap '"$B/pg_ctl" -D "$D/data" -m immediate stop > /dev/null 2>&1' EXIT
        "$B/initdb" -D "$D/data" -U drill_super --auth=trust > /dev/null 2>&1 || exit 7
        "$B/pg_ctl" -D "$D/data" -w -o "-k $D -c listen_addresses= -p 55438" start > /dev/null 2>&1 || exit 7
        su() { "$B/psql" -X -Atq -h "$D" -p 55438 -U drill_super -v ON_ERROR_STOP=1 "$@" > /dev/null; }
        cnt() { "$B/psql" -X -Atq -h "$D" -p 55438 -U rr -d d -v ON_ERROR_STOP=1 -v l=owner_a -v withdefacl="$1" -f "$D/owned.sql"; }
        su -d postgres -c 'CREATE ROLE owner_a NOLOGIN' -c 'CREATE ROLE rr LOGIN NOSUPERUSER' -c 'CREATE DATABASE d'
        su -d d -c 'GRANT CREATE ON DATABASE d TO owner_a'
        prev="$(cnt false)"; echo "base=$prev"
        step() {
          su -d "${2:-d}" -c "$1"; now="$(cnt false)"
          if [ "$now" -gt "$prev" ]; then echo "counted ${1%% *}"; else echo "MISSED $1"; fi; prev="$now"
        }
        step 'CREATE SCHEMA s1 AUTHORIZATION owner_a'
        step 'CREATE TABLE t1 (a int, b int); ALTER TABLE t1 OWNER TO owner_a'
        step 'CREATE FUNCTION f1(int, int) RETURNS bool LANGUAGE sql AS $$SELECT true$$; ALTER FUNCTION f1(int, int) OWNER TO owner_a'
        step 'CREATE DOMAIN dm1 AS int; ALTER DOMAIN dm1 OWNER TO owner_a'
        step 'CREATE OPERATOR === (leftarg = int, rightarg = int, function = f1); ALTER OPERATOR === (int, int) OWNER TO owner_a'
        step 'CREATE OPERATOR FAMILY of1 USING btree; ALTER OPERATOR FAMILY of1 USING btree OWNER TO owner_a'
        step 'CREATE OPERATOR CLASS oc1 FOR TYPE int USING hash AS OPERATOR 1 =; ALTER OPERATOR CLASS oc1 USING hash OWNER TO owner_a'
        step 'CREATE COLLATION co1 FROM "C"; ALTER COLLATION co1 OWNER TO owner_a'
        step "CREATE CONVERSION cv1 FOR 'LATIN1' TO 'UTF8' FROM iso8859_1_to_utf8; ALTER CONVERSION cv1 OWNER TO owner_a"
        step 'CREATE TEXT SEARCH CONFIGURATION tc1 (COPY = english); ALTER TEXT SEARCH CONFIGURATION tc1 OWNER TO owner_a'
        step 'CREATE TEXT SEARCH DICTIONARY td1 (TEMPLATE = simple); ALTER TEXT SEARCH DICTIONARY td1 OWNER TO owner_a'
        step 'CREATE PUBLICATION pb1; ALTER PUBLICATION pb1 OWNER TO owner_a'
        step "CREATE SUBSCRIPTION sb1 CONNECTION 'dbname=x' PUBLICATION p WITH (connect = false); ALTER SUBSCRIPTION sb1 OWNER TO owner_a"
        step 'CREATE FOREIGN DATA WRAPPER fw1; CREATE SERVER fs1 FOREIGN DATA WRAPPER fw1; ALTER SERVER fs1 OWNER TO owner_a'
        step 'SELECT pg_catalog.lo_create(4242); ALTER LARGE OBJECT 4242 OWNER TO owner_a'
        step 'CREATE STATISTICS se1 ON a, b FROM t1; ALTER STATISTICS se1 OWNER TO owner_a'
        step 'CREATE DATABASE d2 OWNER owner_a' postgres
        if [ -r /usr/share/postgresql/16/extension/pgcrypto.control ]; then step 'SET ROLE owner_a; CREATE EXTENSION pgcrypto'; fi
        su -d d -c 'ALTER DEFAULT PRIVILEGES FOR ROLE owner_a GRANT SELECT ON TABLES TO rr'
        echo "defacl_false=$(cnt false) defacl_true=$(cnt true)"
        echo "nobody=$("$B/psql" -X -Atq -h "$D" -p 55438 -U rr -d d -v l=rr -v withdefacl=true -f "$D/owned.sql")"
        SH], null, ['D' => $dir, 'PATH' => getenv('PATH')]);
    $p->setTimeout(180);
    $p->run();
    (new Process(['rm', '-rf', '--', $dir]))->run();
    $out = $p->getOutput();
    preg_match('/defacl_false=(\d+) defacl_true=(\d+)/', $out, $m);

    expect($p->getExitCode())->toBe(0, $out.$p->getErrorOutput())
        ->and($out)->toContain('base=0')
        ->and($out)->not->toContain('MISSED')
        ->and(substr_count($out, 'counted '))->toBeGreaterThanOrEqual(17)
        // pg_default_acl counts only when asked (GRANT_ONLY), never for a DEFAULT_ACL_ONLY role
        ->and((int) ($m[2] ?? 0) - (int) ($m[1] ?? 0))->toBe(1)
        // the non-superuser running the query owns only its database here
        ->and($out)->toContain('nobody=0');
})->skip(fn (): bool => ! is_writable('/tmp'), 'needs a short socket directory under /tmp');
