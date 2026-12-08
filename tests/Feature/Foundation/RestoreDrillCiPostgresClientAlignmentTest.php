<?php

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/*
 * O-CI-1 (owner decision "REL-1 ACCEPTANCE AND POST-DEPLOYMENT INTEGRATION" §5, 2026-11-26).
 *
 * The hosted critical gate installs the PostgreSQL 16 client from the image's signed apt sources, puts it first on
 * PATH, logs client and server versions and fails unless their majors match. The R6-B13 rehearsal's restore_db keeps
 * its narrow accommodation for a newer client (one session-header line, one transaction, ON_ERROR_STOP), and none of
 * its paths can let a restore failure pass silently.
 *
 * FS16-CI (Full Suite run 46814066742, FS-1): the Full Suite gate runs the same restore guard against the same postgres:16
 * service, so it carries the same two O-CI-1 steps, byte for byte, before any database or test step.
 *
 * Selected by the `RestoreDrill` critical-gate token in both runner variants and declared in
 * critical_gate_mandatory_suites (CG-19).
 */

function ociStep(string $name, string $job = 'critical_test_gate'): array
{
    $steps = Yaml::parseFile(base_path('.github/workflows/foundation-evidence-gates.yml'))['jobs'][$job]['steps'];
    foreach ($steps as $step) {
        if (($step['name'] ?? '') === $name) {
            return $step;
        }
    }
    throw new RuntimeException("{$job} has no step '{$name}'");
}

function ociStepIndex(string $name, string $job = 'critical_test_gate'): int
{
    $steps = Yaml::parseFile(base_path('.github/workflows/foundation-evidence-gates.yml'))['jobs'][$job]['steps'];
    $index = array_search($name, array_map(fn (array $s) => (string) ($s['name'] ?? ''), $steps), true);
    expect($index)->not->toBeFalse("{$job} has no step '{$name}'");

    return (int) $index;
}

it('installs and selects the PostgreSQL 16 client in the hosted critical gate before any database or test step (O-CI-1)', function () {
    $install = ociStep('Install and select the PostgreSQL 16 client (O-CI-1)');
    $verify = ociStep('Verify the PostgreSQL client and server majors match (O-CI-1)');

    expect($install['shell'] ?? null)->toBe('bash')
        ->and($verify['shell'] ?? null)->toBe('bash')
        ->and($install)->not->toHaveKey('continue-on-error')
        ->and($verify)->not->toHaveKey('continue-on-error')
        ->and($install['run'])->toContain('sudo apt-get install -y --no-install-recommends postgresql-common')
        ->and($install['run'])->toContain("grep -qx 'fpr:::::::::B97B0AFCAA1A47F044F244A07FCC7D46ACCC4CF8:'")
        ->and($install['run'])->toContain('/usr/share/postgresql-common/pgdg/apt.postgresql.org.gpg /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc')
        ->and($install['run'])->toContain('is not exactly the PostgreSQL apt signing key B97B0AFCAA1A47F044F244A07FCC7D46ACCC4CF8"; exit 1; }')
        ->and($install['run'])->toContain('ships no PostgreSQL apt signing key"; exit 1; }')
        ->and($install['run'])->toContain('sudo /usr/share/postgresql-common/pgdg/apt.postgresql.org.sh -y')
        ->and($install['run'])->toContain('apt-cache policy postgresql-client-16')
        ->and($install['run'])->toContain('apt\.postgresql\.org/pub/repos/apt')
        ->and($install['run'])->toContain('is not offered by the signed PostgreSQL apt source"; exit 1; }')
        ->and($install['run'])->not->toContain('curl')
        ->and($install['run'])->not->toContain('wget')
        ->and($install['run'])->toContain('sudo apt-get install -y --no-install-recommends postgresql-client-16')
        ->and($install['run'])->toContain('echo /usr/lib/postgresql/16/bin >> "$GITHUB_PATH"')
        ->and($install['run'])->not->toContain('--allow-unauthenticated')
        ->and($install['run'])->not->toContain('trusted=yes')
        ->and($verify['run'])->toContain('SHOW server_version_num')
        ->and($verify['run'])->toContain('not the selected 16 client"; exit 1; }')
        ->and($verify['run'])->toContain('does not match the server major $smaj"; exit 1; }')
        ->and($verify['run'])->toContain('postgresql_client_server_major=MATCH');

    $poppler = ociStepIndex('Install and verify Poppler (LEGACY-RME-PDF-1B)');
    $i = ociStepIndex('Install and select the PostgreSQL 16 client (O-CI-1)');
    $v = ociStepIndex('Verify the PostgreSQL client and server majors match (O-CI-1)');
    expect($i)->toBe($poppler + 1)
        ->and($v)->toBe($i + 1)
        ->and($v)->toBeLessThan(ociStepIndex('Run migrations'))
        ->and($v)->toBeLessThan(ociStepIndex('Run critical regression tests'));
});

it('installs and selects the same PostgreSQL 16 client in the Full Suite gate before any database or test step (FS16-CI)', function () {
    $install = 'Install and select the PostgreSQL 16 client (O-CI-1)';
    $verify = 'Verify the PostgreSQL client and server majors match (O-CI-1)';
    $job = Yaml::parseFile(base_path('.github/workflows/foundation-evidence-gates.yml'))['jobs']['full_suite_gate'];

    // Byte-for-byte the proven critical-gate steps: same signed source, fingerprint pin, PATH selection and major check.
    expect(ociStep($install, 'full_suite_gate'))->toBe(ociStep($install))
        ->and(ociStep($verify, 'full_suite_gate'))->toBe(ociStep($verify))
        ->and(ociStep($install, 'full_suite_gate'))->not->toHaveKey('continue-on-error')
        ->and(ociStep($verify, 'full_suite_gate'))->not->toHaveKey('continue-on-error')
        ->and(ociStep($verify, 'full_suite_gate')['env'])->toBe(['PGHOST' => '127.0.0.1', 'PGPORT' => 5432, 'PGUSER' => 'postgres', 'PGPASSWORD' => 'postgres', 'PGDATABASE' => 'testing'])
        ->and($job['services']['postgres']['image'])->toBe('postgres:16')
        ->and($job['runs-on'])->toBe('ubuntu-latest')
        ->and($job)->not->toHaveKey('continue-on-error');

    $poppler = ociStepIndex('Install and verify Poppler (LEGACY-RME-PDF-1B)', 'full_suite_gate');
    $i = ociStepIndex($install, 'full_suite_gate');
    $v = ociStepIndex($verify, 'full_suite_gate');
    expect($i)->toBe($poppler + 1)
        ->and($v)->toBe($i + 1)
        ->and($v)->toBeLessThan(ociStepIndex('Assert non-production database (CICD-CTRL-3)', 'full_suite_gate'))
        ->and($v)->toBeLessThan(ociStepIndex('Run migrations', 'full_suite_gate'))
        ->and($v)->toBeLessThan(ociStepIndex('Run full Pest suite', 'full_suite_gate'));

    // No step before the selection runs artisan, a migration, a test or a PostgreSQL client.
    foreach (array_slice($job['steps'], 0, $i) as $step) {
        expect((string) ($step['run'] ?? ''))->not->toMatch('/artisan|psql|pg_dump|pg_restore|pest/');
    }
});

it('keeps the gate database service at PostgreSQL 16 and leaves the R6-B6 pinned 16.15 drill binaries alone (O-CI-1)', function () {
    $job = Yaml::parseFile(base_path('.github/workflows/foundation-evidence-gates.yml'))['jobs']['critical_test_gate'];
    $install = ociStep('Install and select the PostgreSQL 16 client (O-CI-1)')['run'];

    expect($job['services']['postgres']['image'])->toBe('postgres:16')
        ->and($install)->not->toContain('restore-drill')
        ->and($install)->not->toMatch('/postgresql-16(\s|$)/')
        ->and((string) file_get_contents(base_path('scripts/restore-drill-vm-image.sh')))
        ->toContain('psql \(PostgreSQL\) 16\.(1[5-9]|[2-9][0-9])');
});

it('fetches the drill image packages from the pinned, signed Ubuntu snapshot and still checks them against the image index (AC-43)', function () {
    // Code lines only: the header comment names the options it forbids.
    $code = implode("\n", array_filter(
        explode("\n", (string) file_get_contents(base_path('scripts/restore-drill-vm-image.sh'))),
        fn (string $line): bool => ! str_starts_with(ltrim($line), '#'),
    ));

    expect($code)->toMatch('/^DMS_PKG_SNAPSHOT=20261125T100000Z$/m')
        ->and($code)->toContain('DMS_PKG_KEYRING=/usr/share/keyrings/ubuntu-archive-keyring.gpg')
        ->and($code)->toContain('signed-by=${DMS_PKG_KEYRING}] https://snapshot.ubuntu.com/ubuntu/${DMS_PKG_SNAPSHOT} ${suite} main universe')
        ->and($code)->toContain('apt-get "${APT_SNAP[@]}" -q update')
        ->and($code)->toContain('apt-get "${APT_SNAP[@]}" download "${PKGS[@]}"')
        ->and($code)->not->toContain('apt-get download "${PKGS[@]}"')
        ->and($code)->toContain("does not match the image's own package index")
        // 68pc LOW-2: the private apt state replaces the host's sources, pins and trusted keys (each option asserted)
        ->and($code)->toContain('-o "Dir::Etc::SourceList=$APTD/sources.list" -o "Dir::Etc::SourceParts=$APTD/sources.list.d"')
        ->and($code)->toContain('-o "Dir::Etc::Preferences=$APTD/preferences" -o "Dir::Etc::PreferencesParts=$APTD/preferences.d"')
        ->and($code)->toContain('-o "Dir::Etc::Trusted=$APTD/trusted.gpg" -o "Dir::Etc::TrustedParts=$APTD/trusted.gpg.d"')
        ->and($code)->toContain('-o "Dir::State::Lists=$APTD/lists" -o "Dir::Cache=$APTD/cache"')
        ->and($code)->not->toMatch('/trusted=yes|allow-unauthenticated|AllowInsecureRepositories|AllowDowngradeToInsecureRepositories|Check-Valid-Until|allow-insecure/i');
});

it('keeps restore_db strict: one header line, one transaction, ON_ERROR_STOP, and exit-on-error on the direct paths (O-CI-1)', function () {
    // Code lines only: the header comment describes the flags it requires.
    $helper = implode("\n", array_filter(
        explode("\n", (string) file_get_contents(base_path('tests/Fixtures/clinical-assets/restore-db.sh'))),
        fn (string $line): bool => ! str_starts_with(ltrim($line), '#'),
    ));
    $rehearsal = (string) file_get_contents(base_path('tests/Fixtures/clinical-assets/rehearsal.sh'));

    expect(substr_count($helper, "grep -vxF 'SET transaction_timeout = 0;'"))->toBe(1)
        ->and(substr_count($helper, 'grep -v'))->toBe(1)
        ->and(substr_count($helper, '--exit-on-error'))->toBe(2)
        ->and($helper)->toContain('psql -X -q -v ON_ERROR_STOP=1 --single-transaction -d "$2"')
        ->and($helper)->not->toContain('|| true')
        ->and($helper)->not->toContain('2> /dev/null; return')
        ->and($rehearsal)->toContain('. "$REPO/tests/Fixtures/clinical-assets/restore-db.sh"')
        ->and($rehearsal)->not->toContain('restore_db() {')
        ->and($rehearsal)->toContain('[ "$rc" = 0 ] && [ "$r4" = 0 ]; ok C4-restore-isolated');
});

it('never lets a restore failure pass silently on any restore_db path, and rolls back a partly applied restore (O-CI-1)', function () {
    if (config('database.default') !== 'pgsql') {
        $this->markTestSkipped('needs PostgreSQL: the guard creates throwaway databases');
    }
    $c = config('database.connections.pgsql');
    $work = sys_get_temp_dir().'/rdg-'.bin2hex(random_bytes(6));
    $p = new Process(['bash', base_path('tests/Fixtures/clinical-assets/restore-db-guard.sh'), $work], null, [
        'PGHOST' => (string) $c['host'], 'PGPORT' => (string) $c['port'], 'PGUSER' => (string) $c['username'],
        'PGPASSWORD' => (string) ($c['password'] ?? ''), 'PGDATABASE' => (string) $c['database'], 'PATH' => getenv('PATH'),
    ]);
    $p->setTimeout(300);
    $p->run();
    $out = $p->getOutput();

    expect($p->getExitCode())->toBe(0, $out.$p->getErrorOutput())
        ->and($out)->toContain('TOTAL pass=6 fail=0')
        ->and($out)->toContain('PASS N2-any-other-setting-fails-and-restores-nothing')
        ->and($out)->toContain('PASS N3-late-error-rolls-back-everything')
        ->and(is_dir($work))->toBeFalse();
});
