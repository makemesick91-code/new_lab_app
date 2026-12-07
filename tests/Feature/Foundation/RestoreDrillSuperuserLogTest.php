<?php

use Symfony\Component\Process\Process;

/*
 * R6-B6-REOPEN-1 T8 — SU-2 (owner decision OD-REOPEN-1-SU2, Option A): inside the guest, the server log
 * (log_connections=on, a fixed line prefix) proves that the bootstrap superuser had no authorised connection after the
 * lock. The check is the guest's own su_log_check, extracted between its markers and run on synthetic logs, plus a real
 * PostgreSQL 16 log as the negative control. Every log the check cannot read or verify fails closed. No result key is
 * added (IF-23's key list, the signer and its allowlist are unchanged).
 */

const RDSU_LOCK = 'DMSLOCK:0123456789abcdef0123456789abcdef';
const RDSU_END = 'DMSEND:fedcba9876543210fedcba9876543210';

function rdsuInner(): string
{
    return (string) file_get_contents(base_path('scripts/restore-drill-sandbox-inner.sh'));
}

function rdsuFunction(): string
{
    $inner = rdsuInner();
    $start = strpos($inner, "# >>> su_log_check\n");
    $end = strpos($inner, "# <<< su_log_check\n");
    expect($start)->toBeInt()->and($end)->toBeInt()->and($end)->toBeGreaterThan($start);

    return substr($inner, $start, $end - $start);
}

/** Runs su_log_check on $log (null: no file at all); prints its verdict. */
function rdsuCheck(?string $log, string $lock = RDSU_LOCK, string $end = RDSU_END): string
{
    $dir = sys_get_temp_dir().'/rdsu-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);
    if ($log !== null) {
        file_put_contents($dir.'/pg.log', $log);
    }
    $p = new Process(['bash', '-c', rdsuFunction()."\n".'su_log_check "$T/pg.log" "$LOCK" "$END" drill_super drill_restore_0a1b2c3d'], null, [
        'T' => $dir, 'LOCK' => $lock, 'END' => $end, 'PATH' => getenv('PATH'),
    ]);
    $p->run();
    (new Process(['rm', '-rf', '--', $dir]))->run();

    return trim($p->getOutput());
}

function rdsuAuth(string $user, string $db = 'postgres', int $pid = 100): string
{
    return "DMSLOG {$pid} LOG:  connection received: host=[local]\nDMSLOG {$pid} LOG:  connection authorized: user={$user} database={$db} application_name=psql\n";
}

/** A log shaped like a real drill: superuser setup, the lock marker, restore-role sessions, the end marker, shutdown. */
function rdsuLog(string $afterLock = '', string $afterEnd = ''): string
{
    return "DMSLOG 1 LOG:  starting PostgreSQL 16.15 on x86_64-pc-linux-gnu, 64-bit\n"
        ."DMSLOG 1 LOG:  database system is ready to accept connections\n"
        .rdsuAuth('drill_super', 'drill_super', 10)."DMSLOG 10 FATAL:  database \"drill_super\" does not exist\n"
        .rdsuAuth('drill_super', 'postgres', 11)
        .rdsuAuth('drill_restore_0a1b2c3d', 'dms_restore_drill_0a1b2c3d', 12)
        .'DMSLOG 12 WARNING:  '.RDSU_LOCK."\nDMSLOG 12 CONTEXT:  PL/pgSQL function inline_code_block line 1 at RAISE\n"
        .$afterLock
        .rdsuAuth('drill_restore_0a1b2c3d', 'dms_restore_drill_0a1b2c3d', 13)
        ."DMSLOG 13 WARNING:  archive says hello\ncontinuation text of a multi-line message\n"
        .rdsuAuth('drill_restore_0a1b2c3d', 'dms_restore_drill_0a1b2c3d', 14)
        .'DMSLOG 14 WARNING:  '.RDSU_END."\nDMSLOG 14 CONTEXT:  PL/pgSQL function inline_code_block line 1 at RAISE\n"
        .$afterEnd
        ."DMSLOG 1 LOG:  received immediate shutdown request\nDMSLOG 1 LOG:  database system is shut down\n";
}

it('passes a drill log whose superuser connections all precede the lock (positive)', function () {
    expect(rdsuCheck(rdsuLog()))->toBe('ok');
});

it('does not count restore-role or other non-superuser connections after the lock', function () {
    expect(rdsuCheck(rdsuLog(rdsuAuth('app_runtime', 'dms_restore_drill_0a1b2c3d', 20).rdsuAuth('drill_restore_0a1b2c3d', 'postgres', 21))))->toBe('ok');
});

it('fails on any authorised superuser connection after the lock, at the boundary, between the markers and after the end marker (exit 30)', function (string $afterLock, string $afterEnd) {
    expect(rdsuCheck(rdsuLog($afterLock, $afterEnd)))->toBe('su_after_lock');
})->with([
    'exactly at the boundary (the line right after the lock marker)' => [rdsuAuth('drill_super', 'postgres', 30), ''],
    'later, between the markers' => ["DMSLOG 31 LOG:  checkpoint starting: time\n".rdsuAuth('drill_super', 'dms_restore_drill_0a1b2c3d', 31), ''],
    // PostgreSQL 16 logs "connection authorized" before it checks rolcanlogin (measured): a refused attempt counts too.
    'an attempt the NOLOGIN lock refused' => [rdsuAuth('drill_super', 'postgres', 32)."DMSLOG 32 FATAL:  role \"drill_super\" is not permitted to log in\n", ''],
    'after the end marker' => ['', rdsuAuth('drill_super', 'postgres', 33)],
]);

it('counts a superuser connection just before the lock marker as before the lock (boundary, negative)', function () {
    // The setup's own superuser sessions all end before the marker is raised; one more right before it is still pre-lock.
    $log = str_replace('DMSLOG 12 WARNING:  '.RDSU_LOCK, rtrim(rdsuAuth('drill_super', 'postgres', 15))."\nDMSLOG 12 WARNING:  ".RDSU_LOCK, rdsuLog());

    expect(rdsuCheck($log))->toBe('ok');
});

it('fails closed when the log cannot prove the absence of a superuser connection (exit 30)', function (?string $log, string $stage, string $lock = RDSU_LOCK) {
    expect(rdsuCheck($log, $lock))->toBe($stage);
})->with([
    'no log at all' => [null, 'su_log_unavailable'],
    'an empty log (truncated to nothing)' => ['', 'su_log_incomplete'],
    'the lock marker missing (rotated or truncated head)' => [substr(rdsuLog(), (int) strpos(rdsuLog(), RDSU_LOCK) + 100), 'su_log_incomplete'],
    'the end marker missing (truncated tail)' => [substr(rdsuLog(), 0, (int) strpos(rdsuLog(), 'DMSLOG 14 WARNING')), 'su_log_incomplete'],
    'the last line cut short (no newline)' => [rtrim(rdsuLog(), "\n").' trunc', 'su_log_incomplete'],
    'a marker with another nonce (the log marker is then foreign)' => [rdsuLog(), 'su_log_unparseable', 'DMSLOCK:00000000000000000000000000000000'],
    'the lock marker twice' => [rdsuLog('DMSLOG 40 WARNING:  '.RDSU_LOCK."\n"), 'su_log_incomplete'],
    'the end marker before the lock marker' => ['DMSLOG 14 WARNING:  '.RDSU_END."\n".rdsuLog(), 'su_log_incomplete'],
    'a foreign marker-shaped line' => [rdsuLog("DMSLOG 41 WARNING:  DMSLOCK:ffffffffffffffffffffffffffffffff\n"), 'su_log_unparseable'],
    'a garbled connection line' => [rdsuLog("DMSLOG 42 LOG:  connection authorized: user=drill_super databse=postgres\n"), 'su_log_unparseable'],
    'a connection line with a quoted user' => [rdsuLog("DMSLOG 43 LOG:  connection authorized: user=\"drill_super\" database=postgres application_name=psql\n"), 'su_log_unparseable'],
    'a prefixed line of an unknown kind' => [rdsuLog("DMSLOG 44 GARBAGE:  x\n"), 'su_log_unparseable'],
    'the phrase outside a prefixed line' => [rdsuLog("x connection authorized: user=drill_super database=postgres\n"), 'su_log_unparseable'],
    'no superuser connection before the lock (logging not on)' => [str_replace(rdsuAuth('drill_super', 'postgres', 11), '', str_replace(rdsuAuth('drill_super', 'drill_super', 10), '', rdsuLog())), 'su_log_unverifiable'],
    'no restore-role connection after the lock (logging stopped)' => [preg_replace('/^DMSLOG 1[34] LOG:  connection authorized.*\n/m', '', rdsuLog()), 'su_log_unverifiable'],
]);

it('starts the guest cluster with log_connections, English messages and the fixed prefix, raises both markers as the restore role, and checks after the server stopped (SU-2 wiring)', function () {
    $code = rdsuInner();
    $lock = strpos($code, "<<< 'ALTER ROLE :\"r\" NOLOGIN;'");
    $mark = strpos($code, 'mark_log "$LOCK_MARK" || fail su_log_marker 30');
    $stop = strrpos(substr($code, 0, (int) strpos($code, 'su2="$(su_log_check')), "\nstop_server\n");

    expect($code)->toContain('-c log_connections=on -c lc_messages=C -c "log_line_prefix=DMSLOG %p "')
        ->and($lock)->toBeInt()->and($mark)->toBeInt()->toBeGreaterThan($lock)
        ->and($mark)->toBeLessThan(strpos($code, 'recreate_part schema_owner'))
        ->and($code)->toContain('-U "$RR" -d "$DB" <<< "DO \\$\\$BEGIN RAISE WARNING')
        ->and(strpos($code, 'mark_log "$END_MARK"'))->toBeInt()->toBeGreaterThan(strpos($code, 'fail superuser_lock 30'))
        ->and(strpos($code, 'su2="$(su_log_check'))->toBeInt()->toBeGreaterThan(strpos($code, 'mark_log "$END_MARK"'))
        // T9 (68nn LOW-1): the server is stopped AFTER the end marker and BEFORE the check, and nothing restarts it in
        // between, so the log the check reads is complete and no connection can follow the check.
        ->and($stop)->toBeInt()->toBeGreaterThan(strpos($code, 'mark_log "$END_MARK"'))
        ->and($stop)->toBeLessThan(strpos($code, 'su2="$(su_log_check'))
        ->and(substr($code, $stop, strpos($code, 'su2="$(su_log_check') - $stop))->not->toContain('PGPID=$!')
        ->and(strpos($code, '[ "$su2" = ok ] || fail "$su2" 30'))->toBeInt()->toBeLessThan(strpos($code, 'emit "table_count=$tables"'))
        // no result key: nothing named su_after_lock is ever emitted as a fact
        ->and($code)->not->toContain('emit "su_after_lock')
        ->and($code)->not->toContain('su_after_lock=');
});

it('adds no evidence key: the guest/evidence key lists and the signer do not name SU-2 (IF-23 frozen, Q7)', function () {
    foreach (['scripts/lib/restore-evidence.sh', 'scripts/restore-drill-evidence-signer.sh', 'scripts/lib/restore-vm.sh', 'scripts/restore-drill-vm-guest.sh'] as $f) {
        expect((string) file_get_contents(base_path($f)))->not->toContain('su_after_lock')->not->toContain('su_log');
    }
});

it('detects a superuser connection after the lock in a real PostgreSQL 16 log, and passes the same run without it (negative control)', function (bool $attempt) {
    $bin = '/usr/lib/postgresql/16/bin';
    if (! is_executable($bin.'/postgres')) {
        $this->markTestSkipped('no PostgreSQL 16 server binaries here');
    }
    $dir = sys_get_temp_dir().'/rdsu-pg-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);
    $script = rdsuFunction().<<<'SH'

        B=/usr/lib/postgresql/16/bin
        "$B/initdb" -D "$T/data" -U drill_super --auth=trust -E UTF8 --locale=C.UTF-8 > /dev/null 2>&1 || exit 7
        "$B/postgres" -D "$T/data" -k "$T/data" -c listen_addresses= -c logging_collector=off -c log_min_messages=warning \
          -c log_connections=on -c lc_messages=C -c "log_line_prefix=DMSLOG %p " > "$T/pg.log" 2>&1 &
        P=$!
        for i in $(seq 1 100); do "$B/pg_isready" -q -h "$T/data" -U drill_super && break; sleep 0.1; done
        su() { "$B/psql" -X -q -v ON_ERROR_STOP=1 -h "$T/data" -U drill_super "$@"; }
        su -d postgres -c 'CREATE ROLE drill_restore_0a1b2c3d LOGIN' && su -d postgres -c 'CREATE DATABASE dms_restore_drill_0a1b2c3d OWNER drill_restore_0a1b2c3d' \
          && su -d postgres -c 'ALTER ROLE drill_super NOLOGIN' || exit 6
        mark() { "$B/psql" -X -q -h "$T/data" -U drill_restore_0a1b2c3d -d dms_restore_drill_0a1b2c3d <<< "DO \$\$BEGIN RAISE WARNING '$1'; END\$\$;" > /dev/null 2>&1; }
        mark "$LOCK"
        [ "$ATTEMPT" = 1 ] && su -d postgres -c 'SELECT 1' > /dev/null 2>&1
        "$B/psql" -X -q -h "$T/data" -U drill_restore_0a1b2c3d -d dms_restore_drill_0a1b2c3d -c 'SELECT 1' > /dev/null
        mark "$END"
        kill -QUIT "$P"; wait "$P"
        su_log_check "$T/pg.log" "$LOCK" "$END" drill_super drill_restore_0a1b2c3d
        SH;
    $p = new Process(['bash', '-c', $script], null, ['T' => $dir, 'LOCK' => RDSU_LOCK, 'END' => RDSU_END, 'ATTEMPT' => $attempt ? '1' : '0', 'PATH' => getenv('PATH')]);
    $p->setTimeout(120);
    $p->run();
    (new Process(['rm', '-rf', '--', $dir]))->run();

    expect(trim($p->getOutput()))->toBe($attempt ? 'su_after_lock' : 'ok', $p->getErrorOutput());
})->with(['without a superuser login attempt' => false, 'with one (refused by NOLOGIN, still logged as authorised)' => true]);
