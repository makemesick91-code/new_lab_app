<?php

namespace App\Console\Commands;

use App\Support\Database\DatabasePrivilegeCheck;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * DMS-SPN4-READY-PILOT-1 R6-B3 — read-only check of the database role
 * separation, run as the runtime login. Exit 0 = MATCH, 1 = DRIFT,
 * 2 = CANNOT VERIFY. See App\Support\Database\DatabasePrivilegeCheck.
 *
 * R6-B3c: --print-baseline prints the PostgreSQL 16 baseline document of a
 * fresh database (tests/Fixtures/r6/pg16-runtime-baseline.txt is one), through
 * the same enumeration the check compares with. Connect it as a plain login that
 * holds exactly pg_read_all_settings and pg_read_all_stats WITH INHERIT TRUE, to
 * a fresh database of a fresh initdb cluster with the allowlisted extensions; it
 * refuses (exit 2) a database that is visibly not fresh.
 */
class FoundationDbPrivilegeCheckCommand extends Command
{
    protected $signature = 'foundation:db-privilege-check
        {--database= : The runtime connection to check (default: the default connection)}
        {--split-state : Only report, read-only, whether the role split is in place (split=1/0); exit 2 when it cannot tell}
        {--identity : Only print, read-only, a digest of the cluster system identifier and the database name; exit 2 when it cannot tell}
        {--session-identity : Only print, read-only, a digest of the session login and its effective role (F-PB8-2); exit 2 when it cannot tell}
        {--url-state : Only print whether the effective configuration gives the database connection a URL (D-16; never the value); exit 1 when it does, 2 when it cannot tell}
        {--json : Print the result as JSON}
        {--print-baseline : Print the PostgreSQL 16 privilege baseline of a fresh database instead of checking (R6-B3c)}';

    protected $description = 'Read-only check that the database matches the runtime role separation (R6-B3). Exit 0 match, 1 drift, 2 cannot verify.';

    private const VERDICTS = [
        DatabasePrivilegeCheck::MATCH => 'MATCH',
        DatabasePrivilegeCheck::DRIFT => 'DRIFT',
        DatabasePrivilegeCheck::CANNOT_VERIFY => 'CANNOT VERIFY',
    ];

    public function handle(DatabasePrivilegeCheck $check): int
    {
        // R6-B4: the deploy refuses a migrator switch that disagrees with the database.
        if ($this->option('split-state')) {
            $state = $check->splitState($this->option('database') ?: null);
            $this->line($state === null ? 'split=unknown' : 'split='.($state ? '1' : '0'));

            return $state === null ? DatabasePrivilegeCheck::CANNOT_VERIFY : DatabasePrivilegeCheck::MATCH;
        }

        // R6-B4: the deploy proves the migration connection reaches the runtime's database (no value is printed).
        if ($this->option('identity')) {
            $identity = $check->identity($this->option('database') ?: null);
            $this->line('identity='.($identity ?? 'unknown'));

            return $identity === null ? DatabasePrivilegeCheck::CANNOT_VERIFY : DatabasePrivilegeCheck::MATCH;
        }

        if ($this->option('print-baseline')) {
            $baseline = $check->baseline($this->option('database') ?: null);
            if ($baseline['text'] !== null) {
                // Raw bytes: the document is compared byte for byte with the committed fixture.
                $this->output->write($baseline['text'], false, OutputInterface::OUTPUT_RAW);

                return DatabasePrivilegeCheck::MATCH;
            }
            foreach ($baseline['problems'] as $problem) {
                $this->line("ERROR {$problem}");
            }
            $this->line('DB PRIVILEGE BASELINE: CANNOT GENERATE');

            return DatabasePrivilegeCheck::CANNOT_VERIFY;
        }

        // D-16: the deploy refuses a database URL in the effective configuration (no value is printed).
        if ($this->option('url-state')) {
            $set = DatabasePrivilegeCheck::effectiveUrlSet();
            $this->line('url_state='.($set === null ? 'unknown' : ($set ? 'set' : 'empty')));

            return $set === null ? DatabasePrivilegeCheck::CANNOT_VERIFY : ($set ? DatabasePrivilegeCheck::DRIFT : DatabasePrivilegeCheck::MATCH);
        }

        // F-PB8-2: the deploy and the standalone verification prove the switch file's
        // runtime role IS the application's database login, under no SET ROLE, before
        // any grant (no value is printed; the caller compares digests).
        if ($this->option('session-identity')) {
            $session = $check->sessionIdentity($this->option('database') ?: null);
            $this->line('session_identity='.($session ?? 'unknown'));

            return $session === null ? DatabasePrivilegeCheck::CANNOT_VERIFY : DatabasePrivilegeCheck::MATCH;
        }

        // The connection is resolved inside the check, so a failure to resolve it
        // is CANNOT VERIFY (exit 2), never DRIFT (review round 1, finding 10).
        $result = $check->run(
            $this->option('database') ?: null,
            (string) config('runtime_privilege_classes.roles.owner', ''),
            (string) config('runtime_privilege_classes.roles.runtime', ''),
        );
        $verdict = self::VERDICTS[$result['status']];

        if ($this->option('json')) {
            $this->line((string) json_encode(['verdict' => $verdict] + $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $result['status'];
        }

        foreach ($result['passed'] as $passed) {
            $this->line("PASS  {$passed}");
        }
        foreach ($result['notes'] ?? [] as $note) {
            $this->line("NOTE  {$note}");
        }
        foreach ($result['problems'] as $problem) {
            $this->line(($result['status'] === DatabasePrivilegeCheck::CANNOT_VERIFY ? 'ERROR ' : 'FAIL  ').$problem);
        }
        $this->line("DB PRIVILEGE CHECK: {$verdict}");

        return $result['status'];
    }
}
