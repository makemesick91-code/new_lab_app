<?php

declare(strict_types=1);

/*
 * Pack 68w4 — A27's C-e reference for the off-host tool, v2: check 19's own comparison (OD-R6-2 v16 row A27; reviews
 * 68q R14-L2 and 68u R15-L3). Test and CI only; never on production.
 *
 * Usage: php 68w4-a27-reference-compare-v2.php <R6-B3c checkout> <68s5 predicate> <socket dir or host> <port> <database> <login>
 *
 * The target is taken only from these arguments (never from DB_* or DB_URL, never from a cached configuration). The
 * script refuses (exit 2) when DB_URL is set, when the checkout has a cached configuration, when the predicate is not the
 * pinned 68s5, when the server's port or database differs from the arguments, when the session is under SET ROLE, or
 * when the login's direct memberships are not exactly pg_read_all_settings and pg_read_all_stats WITH INHERIT TRUE and
 * no ADMIN OPTION (the direct half of RuntimePrivilegeSurface::freshnessProblems(), which DatabasePrivilegeCheck::baseline()
 * applies; the transitive half is printed, not enforced, because a monitoring role made a member of another role is the
 * C-c control this reference must judge). It then runs, in a read-only transaction pinned by
 * RuntimeGrantPlan::pinSession(), RuntimePrivilegeSurface::enumerate(), reduces it with the predicate, and compares it
 * with RuntimePrivilegeSurface::compare() against RuntimePrivilegeSurface::baseline() at the server's minor (required =
 * the baseline's lines, permitted = its optional items), exactly as check 19 compares the baseline part. It prints the
 * missing and extra lines in the tool's format, sorted bytewise. The tool's MISSING and EXTRA lines must equal these.
 * Any failure to connect to or read the target is a refusal (exit 2).
 */
const A27_PREDICATE_SHA256 = 'cf3b737fc663f952a0f42518127d515cf4ae1ba9f413fb3365e494371fe9c36c';

function a27_refuse(string $why): never
{
    fwrite(STDERR, "REFERENCE REFUSED: {$why}\n");
    exit(2);
}

if ($argc !== 7) {
    a27_refuse('usage: <R6-B3c checkout> <predicate> <socket dir or host> <port> <database> <login>');
}
[, $root, $predicate, $host, $port, $database, $login] = $argv;
if ((string) getenv('DB_URL') !== '') {
    a27_refuse('DB_URL is set; the target comes only from the arguments');
}
if (is_file($root.'/bootstrap/cache/config.php')) {
    a27_refuse('the checkout has a cached configuration (bootstrap/cache/config.php)');
}
$predicateSha = is_file($predicate) ? hash_file('sha256', $predicate) : '';
fwrite(STDERR, "REFERENCE predicate sha256: {$predicateSha}\n");
if ($predicateSha !== A27_PREDICATE_SHA256) {
    a27_refuse('the predicate is not the pinned 68s5 ('.A27_PREDICATE_SHA256.')');
}
if (preg_match('/\A[0-9]{1,5}\z/', $port) !== 1 || preg_match('/\A[a-z_][a-z0-9_]*\z/', $database) !== 1 || preg_match('/\A[a-z_][a-z0-9_]*\z/', $login) !== 1) {
    a27_refuse('the port, database or login is malformed');
}
require $predicate;
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\Database\DatabasePrivilegeCheck;
use App\Support\Database\RuntimeGrantPlan;
use App\Support\Database\RuntimePrivilegeSurface as Surface;

try {
config(['database.connections.a27ref' => array_merge((array) config('database.connections.pgsql'), [
    'driver' => 'pgsql', 'url' => null, 'host' => $host, 'port' => $port, 'database' => $database,
    'username' => $login, 'password' => '',
])]);
$connection = Illuminate\Support\Facades\DB::connection('a27ref');
$connection->beginTransaction();
try {
    $connection->statement('SET TRANSACTION READ ONLY');
    $s = $connection->selectOne("select pg_catalog.current_setting('transaction_read_only') as ro, session_user as ses, current_user as cur,
        pg_catalog.current_database() as db, pg_catalog.inet_server_port() as inet_port, pg_catalog.current_setting('port') as port,
        pg_catalog.current_setting('server_version_num') as v");
    fwrite(STDERR, sprintf("REFERENCE target: database %s; inet_server_port() %s (NULL over a Unix socket); server port setting %s; login %s\n",
        $s->db, $s->inet_port ?? 'NULL', $s->port, $s->ses));
    if ($s->ro !== 'on') {
        a27_refuse('the transaction is not read-only');
    }
    if ($s->db !== $database || $s->port !== $port || ($s->inet_port !== null && (string) $s->inet_port !== $port)) {
        a27_refuse('the server\'s database or port differs from the arguments');
    }
    if ($s->ses !== $s->cur || $s->ses !== $login) {
        a27_refuse('the session is not the login itself');
    }
    RuntimeGrantPlan::pinSession($connection);
    $direct = array_map(fn (object $r): string => (string) $r->rolname, $connection->select(<<<'SQL'
        select b.rolname from pg_catalog.pg_auth_members m join pg_catalog.pg_roles b on b.oid = m.roleid
        where m.member = (select oid from pg_catalog.pg_roles where rolname = session_user) and m.inherit_option and not m.admin_option
        order by 1
        SQL));
    $allDirect = array_map(fn (object $r): string => (string) $r->rolname, $connection->select(<<<'SQL'
        select b.rolname from pg_catalog.pg_auth_members m join pg_catalog.pg_roles b on b.oid = m.roleid
        where m.member = (select oid from pg_catalog.pg_roles where rolname = session_user) order by 1
        SQL));
    $reached = array_map(fn (object $r): string => (string) $r->rolname, $connection->select(
        "select b.rolname from pg_catalog.pg_roles b where b.rolname <> session_user and pg_catalog.pg_has_role(session_user, b.oid, 'MEMBER') order by 1"
    ));
    $monitoring = DatabasePrivilegeCheck::ALLOWED_MEMBERSHIPS;
    sort($monitoring);
    fwrite(STDERR, 'REFERENCE login reach (transitive, printed): '.implode(',', $reached)."\n");
    if ($direct !== $monitoring || $allDirect !== $monitoring) {
        a27_refuse('the login must hold exactly pg_read_all_settings and pg_read_all_stats directly, WITH INHERIT TRUE and no ADMIN OPTION');
    }
    $version = (int) $s->v;
    $lines = Surface::enumerate($connection, null);
} finally {
    $connection->rollBack();
}
$surface = array_values(array_filter($lines, 'a27_in_domain'));
$baseline = Surface::baseline($version);
$result = Surface::compare($surface, $baseline['lines'], $baseline['optional']);
foreach ($result['missing'] as $l) {
    echo "MISSING {$l}\n";
}
foreach ($result['extra'] as $l) {
    echo "EXTRA   {$l}\n";
}
fwrite(STDERR, sprintf("REFERENCE: server_version_num %d; fixture %s; delta %s; surface %d lines; %d missing, %d extra\n",
    $version, $baseline['sha256'], $baseline['delta_sha256'], count($surface), count($result['missing']), count($result['extra'])));
} catch (Throwable $exception) {
    // Any failure to reach or read the target is a refusal (exit 2), never a silent success (68u R15-L3).
    a27_refuse('the target could not be read ('.get_class($exception).')');
}
