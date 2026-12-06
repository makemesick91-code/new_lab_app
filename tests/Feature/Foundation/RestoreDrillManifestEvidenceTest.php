<?php

use Symfony\Component\Process\Process;

/*
 * R6-B6 isolated restore drill — the authenticated role manifest (owner directive D3) and the authenticated,
 * tamper-evident drill evidence (D10), with real `ssh-keygen -Y sign/verify` keys made for each test.
 */

function rdmeDir(): string
{
    $dir = sys_get_temp_dir().'/rdme-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);
    foreach (['owner', 'drill', 'evil'] as $key) {
        (new Process(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', $key, '-f', "{$dir}/{$key}"]))->mustRun();
    }
    file_put_contents("{$dir}/anchor", 'owner@dms '.file_get_contents("{$dir}/owner.pub"));
    file_put_contents("{$dir}/evidence-anchor", 'drill-host@dms '.file_get_contents("{$dir}/drill.pub"));

    return $dir;
}

function rdmeCleanup(string $dir): void
{
    (new Process(['rm', '-rf', '--', $dir]))->run();
}

function rdmeSh(string $script, array $env = []): array
{
    $process = new Process(['bash', '-c', '. "$LIB/restore-integrity.sh"; . "$LIB/restore-manifest.sh"; . "$LIB/restore-evidence.sh"; '.$script], null, array_merge([
        'LIB' => base_path('scripts/lib'),
        'PATH' => getenv('PATH'),
    ], $env));
    $process->run();

    return ['exit' => (int) $process->getExitCode(), 'out' => trim($process->getOutput()), 'err' => $process->getErrorOutput()];
}

/** Writes a manifest (key => value, in order) and signs it with $key in $namespace. */
function rdmeManifest(string $dir, array $overrides = [], string $key = 'owner', string $namespace = 'dms-restore-role-manifest', array $extraLines = []): string
{
    $fields = array_merge([
        'DMS_ROLE_MANIFEST_CONTRACT' => '2',
        'DMS_ROLE_MANIFEST_ID' => 'manifest-0001',
        // F3: the manifest names the signed environment contract the drill must restore under.
        'DMS_ROLE_MANIFEST_ENV_CONTRACT_SHA256' => str_repeat('c', 64),
        'DMS_ROLE_MANIFEST_ROLES' => 'app_runtime dms_owner',
        'DMS_ROLE_MANIFEST_RUNTIME_ROLE' => 'app_runtime',
        'DMS_ROLE_MANIFEST_R6_OWNER_ROLE' => 'none',
        'DMS_ROLE_MANIFEST_ISSUED_BY' => 'owner@dms',
        'DMS_ROLE_MANIFEST_ISSUED_AT' => gmdate('Y-m-d\TH:i:s\Z', time() - 60),
        'DMS_ROLE_MANIFEST_NOT_AFTER' => gmdate('Y-m-d\TH:i:s\Z', time() + 30 * 86400),
    ], $overrides);
    $file = "{$dir}/manifest-".bin2hex(random_bytes(4));
    $lines = collect($fields)->filter(fn ($v) => $v !== null)->map(fn (string $v, string $k): string => "{$k}={$v}")->values()->all();
    file_put_contents($file, implode("\n", array_merge($lines, $extraLines))."\n");
    (new Process(['ssh-keygen', '-q', '-Y', 'sign', '-f', "{$dir}/{$key}", '-n', $namespace, $file]))->mustRun();

    return $file;
}

/**
 * Resolves `{now+N}` / `{now-N}` (seconds) when the test RUNS. A dataset is built when the suite is collected, and a
 * long sequential run (the critical gate) can execute it an hour later: a relative time must never be fixed there.
 */
function rdmeNow(string $s): string
{
    return (string) preg_replace_callback('/\{now([+-])(\d+)\}/', fn (array $m) => gmdate('Y-m-d\TH:i:s\Z', $m[1] === '+' ? time() + (int) $m[2] : time() - (int) $m[2]), $s);
}

it('verifies a manifest signed by the trusted principal and prints its sha256 (D3)', function () {
    $dir = rdmeDir();
    $file = rdmeManifest($dir);
    $run = rdmeSh('dms_restore_manifest_verify "$M" "$A" && echo "roles=${DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_ROLES]}"', ['M' => $file, 'A' => "{$dir}/anchor"]);
    $sha = hash_file('sha256', $file);
    rdmeCleanup($dir);

    expect($run['exit'])->toBe(0, $run['out'])
        ->and($run['out'])->toBe("{$sha}\nroles=app_runtime dms_owner");
});

it('refuses a manifest whose signature, signer or namespace is wrong, before reading any value', function (string $case) {
    $dir = rdmeDir();
    $file = match ($case) {
        'tampered after signing' => (function () use ($dir) {
            $f = rdmeManifest($dir);
            file_put_contents($f, str_replace('app_runtime dms_owner', 'app_runtime dms_owner attacker', (string) file_get_contents($f)));

            return $f;
        })(),
        'signed by an untrusted key' => rdmeManifest($dir, key: 'evil'),
        'signed for another purpose' => rdmeManifest($dir, namespace: 'dms-release-approval'),
        'claims another principal' => rdmeManifest($dir, ['DMS_ROLE_MANIFEST_ISSUED_BY' => 'drill-host@dms']),
        'no signature file' => (function () use ($dir) {
            $f = rdmeManifest($dir);
            unlink("{$f}.sig");

            return $f;
        })(),
    };
    $run = rdmeSh('dms_restore_manifest_verify "$M" "$A"; echo "count=${#DMS_ROLE_MANIFEST[@]}"', ['M' => $file, 'A' => "{$dir}/anchor"]);
    rdmeCleanup($dir);

    expect($run['out'])->toContain('manifest: ')
        ->and($run['out'])->toContain('count=0');
})->with(['tampered after signing', 'signed by an untrusted key', 'signed for another purpose', 'claims another principal', 'no signature file']);

it('refuses a correctly signed manifest whose content is invalid', function (array $overrides, array $extra, string $message) {
    $dir = rdmeDir();
    $file = rdmeManifest($dir, array_map(fn ($v) => is_string($v) ? rdmeNow($v) : $v, $overrides), extraLines: $extra);
    $run = rdmeSh('dms_restore_manifest_verify "$M" "$A"', ['M' => $file, 'A' => "{$dir}/anchor"]);
    rdmeCleanup($dir);

    expect($run['exit'])->toBe(1)
        ->and($run['out'])->toContain($message);
})->with([
    'expired' => [['DMS_ROLE_MANIFEST_NOT_AFTER' => '{now-10}'], [], 'expired at'],
    'issued in the future' => [['DMS_ROLE_MANIFEST_ISSUED_AT' => '{now+3600}', 'DMS_ROLE_MANIFEST_NOT_AFTER' => '{now+7200}'], [], 'issued in the future'],
    'longer than 90 days' => [['DMS_ROLE_MANIFEST_NOT_AFTER' => '{now+8640000}'], [], 'longer than 90 days'],
    'non-canonical time' => [['DMS_ROLE_MANIFEST_NOT_AFTER' => '2026-02-30T00:00:00Z'], [], 'NOT_AFTER is not a canonical UTC time'],
    'unknown key' => [[], ['DMS_ROLE_MANIFEST_EXTRA=1'], 'unknown key DMS_ROLE_MANIFEST_EXTRA'],
    'duplicate key' => [[], ['DMS_ROLE_MANIFEST_ROLES=app_runtime'], 'DMS_ROLE_MANIFEST_ROLES appears twice'],
    'missing key' => [['DMS_ROLE_MANIFEST_R6_OWNER_ROLE' => null], [], 'DMS_ROLE_MANIFEST_R6_OWNER_ROLE is missing'],
    'stray line' => [[], ['# comment'], 'unexpected line'],
    'injected role name' => [['DMS_ROLE_MANIFEST_ROLES' => 'app_runtime x";DROP'], [], 'is not a plain lowercase role name'],
    'reserved role' => [['DMS_ROLE_MANIFEST_ROLES' => 'app_runtime drill_super'], [], "role name 'drill_super' is reserved"],
    'runtime not listed' => [['DMS_ROLE_MANIFEST_RUNTIME_ROLE' => 'other'], [], 'RUNTIME_ROLE is not one of ROLES'],
    'owner not listed' => [['DMS_ROLE_MANIFEST_R6_OWNER_ROLE' => 'ghost'], [], 'R6_OWNER_ROLE is neither none nor one of ROLES'],
    'unsupported contract' => [['DMS_ROLE_MANIFEST_CONTRACT' => '1'], [], 'unsupported contract'],
    'no environment contract named (F3)' => [['DMS_ROLE_MANIFEST_ENV_CONTRACT_SHA256' => null], [], 'ENV_CONTRACT_SHA256 is missing'],
    'an environment contract digest that is not a sha256 (F3)' => [['DMS_ROLE_MANIFEST_ENV_CONTRACT_SHA256' => 'none'], [], 'ENV_CONTRACT_SHA256 is not a sha256'],
]);

/** R6-B6-REOPEN-1 (Pack 67b §2.2 G-O1, G-O2; D-5): a contract-3 manifest's two role lists. */
function rdmeContract3(array $overrides = []): array
{
    return array_merge([
        'DMS_ROLE_MANIFEST_CONTRACT' => '3',
        'DMS_ROLE_MANIFEST_ROLES' => 'app_runtime dms_owner fixture_su app_reader',
        'DMS_ROLE_MANIFEST_DEFAULT_ACL_ONLY_ROLES' => 'fixture_su',
        'DMS_ROLE_MANIFEST_GRANT_ONLY_ROLES' => 'app_reader',
    ], $overrides);
}

it('parses a contract-3 manifest with both role lists, and reads a contract-2 manifest\'s lists as none (M-1, M-2)', function (array $overrides, string $expected) {
    $dir = rdmeDir();
    $file = rdmeManifest($dir, $overrides);
    $run = rdmeSh('dms_restore_manifest_verify "$M" "$A" > /dev/null && echo "c=${DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_CONTRACT]} d=${DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_DEFAULT_ACL_ONLY_ROLES]} g=${DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_GRANT_ONLY_ROLES]}"', ['M' => $file, 'A' => "{$dir}/anchor"]);
    rdmeCleanup($dir);

    expect($run['exit'])->toBe(0, $run['out'])
        ->and($run['out'])->toBe($expected);
})->with([
    'M-1 contract 3, both lists' => [rdmeContract3(), 'c=3 d=fixture_su g=app_reader'],
    'M-1 contract 3, both lists none' => [rdmeContract3(['DMS_ROLE_MANIFEST_DEFAULT_ACL_ONLY_ROLES' => 'none', 'DMS_ROLE_MANIFEST_GRANT_ONLY_ROLES' => 'none']), 'c=3 d=none g=none'],
    'M-2 contract 2 reads both as none' => [[], 'c=2 d=none g=none'],
    'M-5 runtime grant-only after R6 (post-split, K-16)' => [rdmeContract3(['DMS_ROLE_MANIFEST_R6_OWNER_ROLE' => 'dms_owner', 'DMS_ROLE_MANIFEST_GRANT_ONLY_ROLES' => 'app_runtime app_reader']), 'c=3 d=fixture_su g=app_runtime app_reader'],
]);

it('refuses a contract-3 manifest whose role lists are invalid, and a key of the other contract (M-2…M-6)', function (array $overrides, string $message) {
    $dir = rdmeDir();
    $file = rdmeManifest($dir, $overrides);
    $run = rdmeSh('dms_restore_manifest_verify "$M" "$A"; echo "count=${#DMS_ROLE_MANIFEST[@]}"', ['M' => $file, 'A' => "{$dir}/anchor"]);
    rdmeCleanup($dir);

    expect($run['out'])->toContain($message)
        ->and($run['out'])->toContain('count=0');
})->with([
    'M-2 contract 2 carrying a contract-3 key' => [['DMS_ROLE_MANIFEST_GRANT_ONLY_ROLES' => 'none'], 'unknown key DMS_ROLE_MANIFEST_GRANT_ONLY_ROLES for contract 2'],
    'M-2 contract 3 without DEFAULT_ACL_ONLY_ROLES' => [rdmeContract3(['DMS_ROLE_MANIFEST_DEFAULT_ACL_ONLY_ROLES' => null]), 'DMS_ROLE_MANIFEST_DEFAULT_ACL_ONLY_ROLES is missing'],
    'M-2 contract 3 without GRANT_ONLY_ROLES' => [rdmeContract3(['DMS_ROLE_MANIFEST_GRANT_ONLY_ROLES' => null]), 'DMS_ROLE_MANIFEST_GRANT_ONLY_ROLES is missing'],
    'M-2 an unknown contract' => [rdmeContract3(['DMS_ROLE_MANIFEST_CONTRACT' => '4']), 'unsupported contract'],
    'M-3 DEFAULT_ACL_ONLY role outside ROLES' => [rdmeContract3(['DMS_ROLE_MANIFEST_DEFAULT_ACL_ONLY_ROLES' => 'ghost']), "DEFAULT_ACL_ONLY_ROLES role 'ghost' is not one of ROLES"],
    'M-3 DEFAULT_ACL_ONLY reserved name' => [rdmeContract3(['DMS_ROLE_MANIFEST_DEFAULT_ACL_ONLY_ROLES' => 'pg_database_owner']), "DEFAULT_ACL_ONLY_ROLES role name 'pg_database_owner' is reserved"],
    'M-3 DEFAULT_ACL_ONLY drill name' => [rdmeContract3(['DMS_ROLE_MANIFEST_DEFAULT_ACL_ONLY_ROLES' => 'drill_super']), "DEFAULT_ACL_ONLY_ROLES role name 'drill_super' is reserved"],
    'M-3 DEFAULT_ACL_ONLY quoted name' => [rdmeContract3(['DMS_ROLE_MANIFEST_DEFAULT_ACL_ONLY_ROLES' => 'q"uote']), 'DEFAULT_ACL_ONLY_ROLES is neither none nor a single-space-separated list'],
    'M-3 DEFAULT_ACL_ONLY upper-case name' => [rdmeContract3(['DMS_ROLE_MANIFEST_DEFAULT_ACL_ONLY_ROLES' => 'UPPER']), 'DEFAULT_ACL_ONLY_ROLES is neither none nor a single-space-separated list'],
    'M-3 DEFAULT_ACL_ONLY glob' => [rdmeContract3(['DMS_ROLE_MANIFEST_DEFAULT_ACL_ONLY_ROLES' => '*']), 'DEFAULT_ACL_ONLY_ROLES is neither none nor a single-space-separated list'],
    'M-3 DEFAULT_ACL_ONLY empty' => [rdmeContract3(['DMS_ROLE_MANIFEST_DEFAULT_ACL_ONLY_ROLES' => '']), 'DEFAULT_ACL_ONLY_ROLES is neither none nor a single-space-separated list'],
    'M-3 DEFAULT_ACL_ONLY none mixed with a name' => [rdmeContract3(['DMS_ROLE_MANIFEST_DEFAULT_ACL_ONLY_ROLES' => 'none fixture_su']), 'DEFAULT_ACL_ONLY_ROLES mixes none with role names'],
    'M-3 DEFAULT_ACL_ONLY a name twice' => [rdmeContract3(['DMS_ROLE_MANIFEST_DEFAULT_ACL_ONLY_ROLES' => 'fixture_su fixture_su']), "DEFAULT_ACL_ONLY_ROLES lists 'fixture_su' twice"],
    'M-3 DEFAULT_ACL_ONLY name starting with a digit' => [rdmeContract3(['DMS_ROLE_MANIFEST_DEFAULT_ACL_ONLY_ROLES' => '9role']), "role name '9role' is not a plain lowercase role name"],
    'M-4 GRANT_ONLY role outside ROLES' => [rdmeContract3(['DMS_ROLE_MANIFEST_GRANT_ONLY_ROLES' => 'ghost']), "GRANT_ONLY_ROLES role 'ghost' is not one of ROLES"],
    'M-4 GRANT_ONLY reserved pg_ name' => [rdmeContract3(['DMS_ROLE_MANIFEST_GRANT_ONLY_ROLES' => 'pg_read_all_data']), "GRANT_ONLY_ROLES role name 'pg_read_all_data' is reserved"],
    'L-1 public in ROLES' => [rdmeContract3(['DMS_ROLE_MANIFEST_ROLES' => 'app_runtime dms_owner fixture_su app_reader public']), "role name 'public' is reserved"],
    'L-1 none in ROLES' => [rdmeContract3(['DMS_ROLE_MANIFEST_ROLES' => 'app_runtime dms_owner fixture_su app_reader none']), "role name 'none' is reserved"],
    'L-1 current_user in ROLES' => [rdmeContract3(['DMS_ROLE_MANIFEST_ROLES' => 'app_runtime dms_owner fixture_su app_reader current_user']), "role name 'current_user' is reserved"],
    'L-1 session_user in ROLES' => [rdmeContract3(['DMS_ROLE_MANIFEST_ROLES' => 'app_runtime dms_owner fixture_su app_reader session_user']), "role name 'session_user' is reserved"],
    'L-1 current_role in ROLES' => [rdmeContract3(['DMS_ROLE_MANIFEST_ROLES' => 'app_runtime dms_owner fixture_su app_reader current_role']), "role name 'current_role' is reserved"],
    'L-1 public as GRANT_ONLY' => [rdmeContract3(['DMS_ROLE_MANIFEST_GRANT_ONLY_ROLES' => 'public']), "GRANT_ONLY_ROLES role name 'public' is reserved"],
    'M-4 a role in both lists' => [rdmeContract3(['DMS_ROLE_MANIFEST_GRANT_ONLY_ROLES' => 'fixture_su']), "role 'fixture_su' is both DEFAULT_ACL_ONLY and GRANT_ONLY"],
    'M-5 runtime grant-only before R6' => [rdmeContract3(['DMS_ROLE_MANIFEST_GRANT_ONLY_ROLES' => 'app_runtime']), "RUNTIME_ROLE 'app_runtime' can be grant-only only after R6"],
    'M-6 R6 owner grant-only' => [rdmeContract3(['DMS_ROLE_MANIFEST_R6_OWNER_ROLE' => 'dms_owner', 'DMS_ROLE_MANIFEST_GRANT_ONLY_ROLES' => 'dms_owner']), "R6_OWNER_ROLE 'dms_owner' can never be grant-only"],
]);

it('refuses a revoked manifest, or one issued before the revocation list\'s not-before (PR-9)', function (string $list, int $exit, string $message) {
    $dir = rdmeDir();
    $file = rdmeManifest($dir, ['DMS_ROLE_MANIFEST_ID' => 'manifest-0007']);
    file_put_contents("{$dir}/revocations", rdmeNow($list));
    $run = rdmeSh('dms_restore_manifest_verify "$M" "$A" > /dev/null && dms_restore_manifest_revocation_check "$R"', ['M' => $file, 'A' => "{$dir}/anchor", 'R' => "{$dir}/revocations"]);
    rdmeCleanup($dir);

    expect($run['exit'])->toBe($exit)
        ->and($run['out'])->toContain($message);
})->with(function () {
    return [
        'empty list' => ["# none revoked\n", 0, ''],
        'another id revoked' => ["revoked manifest-0001\n", 0, ''],
        'this id revoked' => ["revoked manifest-0007\n", 1, 'manifest-0007 is revoked'],
        'issued before not-before' => ["not-before {now+3600}\n", 1, 'was issued before'],
        'issued after not-before' => ["not-before {now-86400}\n", 0, ''],
        'malformed list fails closed' => ["revoke manifest-0007\n", 1, 'unexpected line'],
    ];
});

/** The facts the orchestrator verifies on the host (restore-evidence.sh), for a development install (evidence contract 6). */
const RDME_HOST_VERIFIED = 'backup_sha256,archive_custom_format,manifest_signature,manifest_not_revoked,archive_toc,owners,extensions,per_table_counts,catalog_shape,image_sha256,no_nic_by_construction,limits,env_contract,env_compatibility,toc_listing,owner_set,data_size';

/**
 * Evidence contract 6 (R6-B6-REOPEN-1): the full EXPECTED value list, with the three TOC facts and the expected fidelity
 * facts. data_bytes=64 with the requests' BACKUP_BYTES=4304 gives the D6 working space 256 MiB (fits).
 */
function rdmeExpected(array $over = []): string
{
    $h = str_repeat('a', 64);

    return collect(array_merge([
        'tables' => '2', 'rows' => '6', 'per_table_digest' => $h, 'catalog_shape' => '1:2:0:2:0:0:1', 'env_contract' => str_repeat('c', 64), 'env' => str_repeat('e', 64),
        'toc_sha256' => str_repeat('1', 64), 'pg_restore_version' => '16.15', 'toc_owners' => 'equal', 'toc_owners_sha256' => str_repeat('2', 64), 'toc_owners_missing' => '0',
        'data_bytes' => '64', 'd6_working_mib' => '256', 'd6_fits' => 'yes', 'schema_owner_sha256' => str_repeat('3', 64), 'default_acl' => str_repeat('4', 64),
        'defacl_only_owned' => '0', 'grant_only_owned' => '0',
    ], $over))->map(fn (string $v, string $k): string => "{$k}={$v}")->implode(',');
}

/** Evidence contract 6: the guest's assertion, equal to rdmeExpected() wherever a GO needs equality. */
function rdmeGuest(string $replace = '', string $with = ''): string
{
    $g = 'restore=ok,tables=2,per_table_digest='.str_repeat('a', 64).',catalog_shape=1:2:0:2:0:0:1,user_code=0,user_code_executed=0,fidelity=0:2:1:0,vm_ifaces=lo,env='.str_repeat('e', 64)
        .',schema_owner_sha256='.str_repeat('3', 64).',default_acl='.str_repeat('4', 64).',defacl_only_owned=0,grant_only_owned=0';

    return $replace === '' ? $g : str_replace($replace, $with, $g);
}

/** This host's name as the orchestrator and the signer write it. */
function rdmeHost(): string
{
    return substr((string) preg_replace('/[^A-Za-z0-9._-]/', '', (string) gethostname()), 0, 64);
}

/** A contract-2 evidence request (the operator side), consistent with the signer's policy; $over replaces values. */
function rdmeRequest(array $over = []): string
{
    $h = str_repeat('a', 64);
    $now = gmdate('Y-m-d\TH:i:s\Z');
    // R6F-E3: a run's outcome carries its start's STARTED_AT, so every request of this process shares one start time.
    static $started = null;
    $started ??= $now;
    $fields = array_merge([
        'DMS_DRILL_EVIDENCE_RUN_ID' => 'dmsdrill-'.bin2hex(random_bytes(6)),
        'DMS_DRILL_EVIDENCE_OPERATOR' => 'drillop',
        'DMS_DRILL_EVIDENCE_DRILL_HOST' => rdmeHost(),
        'DMS_DRILL_EVIDENCE_STARTED_AT' => $started,
        'DMS_DRILL_EVIDENCE_COMPLETED_AT' => $now,
        'DMS_DRILL_EVIDENCE_BACKUP_SHA256' => $h,
        'DMS_DRILL_EVIDENCE_BACKUP_BYTES' => '4304',
        'DMS_DRILL_EVIDENCE_DIGEST_SOURCE' => 'expected-sha256',
        'DMS_DRILL_EVIDENCE_MANIFEST_ID' => 'manifest-0001',
        'DMS_DRILL_EVIDENCE_MANIFEST_SHA256' => $h,
        'DMS_DRILL_EVIDENCE_IMAGE_SHA256' => $h,
        'DMS_DRILL_EVIDENCE_LIMITS' => 'vcpu=1,memory_mib=2048,disk_gib=10,minutes=30,tasks=64',
        'DMS_DRILL_EVIDENCE_HOST_VERIFIED' => RDME_HOST_VERIFIED,
        // F3 (contract 5): the environment contract and digest expected; the guest's environment digest equal to it.
        // Evidence contract 6: plus the three TOC facts and the fidelity facts (R6-B6-REOPEN-1).
        'DMS_DRILL_EVIDENCE_EXPECTED' => rdmeExpected(),
        'DMS_DRILL_EVIDENCE_GUEST_ASSERTED' => rdmeGuest(),
        'DMS_DRILL_EVIDENCE_DECISION' => 'GO',
    ], $over);

    return collect($fields)->filter(fn ($v) => $v !== null)->map(fn (string $v, string $k): string => "{$k}={$v}")->implode("\n")."\n";
}

/**
 * Installs the signer entrypoint and its two libraries into a fresh directory, as a drill host would (P4V-7: the
 * signer refuses to run from a directory another identity can write, such as a group-writable checkout).
 */
function rdmeInstallSigner(): string
{
    $root = sys_get_temp_dir().'/rdme-inst-'.bin2hex(random_bytes(6));
    mkdir("{$root}/signer/lib", 0755, true);
    chmod($root, 0755);
    chmod("{$root}/signer", 0755);
    chmod("{$root}/signer/lib", 0755);
    copy(base_path('scripts/restore-drill-evidence-signer.sh'), "{$root}/signer/restore-drill-evidence-signer.sh");
    chmod("{$root}/signer/restore-drill-evidence-signer.sh", 0755);
    foreach (['trusted-path.sh', 'restore-evidence.sh'] as $lib) {
        copy(base_path("scripts/lib/{$lib}"), "{$root}/signer/lib/{$lib}");
        chmod("{$root}/signer/lib/{$lib}", 0644);
    }

    return "{$root}/signer/restore-drill-evidence-signer.sh";
}

function rdmeSignerConf(string $dir, string $extra = ''): void
{
    file_put_contents("{$dir}/signer.conf", "DMS_SIGNER_KEY={$dir}/drill\nDMS_SIGNER_PRINCIPAL=drill-host@dms\nDMS_SIGNER_ANCHOR={$dir}/evidence-anchor\nDMS_SIGNER_STORE={$dir}/store\nDMS_SIGNER_HEAD_LOG={$dir}/head.log\nDMS_SIGNER_ALLOWED_CALLERS=drillop\nDMS_SIGNER_IMAGE_SHA256=".str_repeat('a', 64)."\n"
        .($extra === '' ? "DMS_SIGNER_PROFILE=development\nDMS_SIGNER_WITNESS_USER=none\nDMS_SIGNER_WITNESS_COMMAND=none\nDMS_SIGNER_ORCHESTRATOR_DIR=none\nDMS_SIGNER_QEMU_LAUNCHER=none\nDMS_SIGNER_SUPERVISOR=none\n" : $extra));
    chmod("{$dir}/signer.conf", 0600);
    chmod("{$dir}/evidence-anchor", 0600);
}

/**
 * Publishes $count records through the signer library (the signer side) into a fresh store with a head log, as
 * contract 4 sequences them (R6F-E3): a STARTED record, then that run's GO, then the next run's STARTED, …
 */
function rdmeStore(int $count): array
{
    $dir = rdmeDir();
    $store = "{$dir}/store";
    mkdir($store, 0700);
    $runId = '';
    for ($i = 0; $i < $count; $i++) {
        if ($i % 2 === 0) {
            $runId = 'dmsdrill-'.bin2hex(random_bytes(6));
        }
        file_put_contents("{$dir}/req", $i % 2 === 0 ? rdmeStart($runId) : rdmeRequest(['DMS_DRILL_EVIDENCE_RUN_ID' => $runId]));
        $run = rdmeSh('dms_evidence_request_parse "$Q" && dms_evidence_publish "$S" "$K" drill-host@dms operator "$H" "$A" unverified:development 0123456789abcdef0123456789abcdef', ['Q' => "{$dir}/req", 'S' => $store, 'K' => "{$dir}/drill", 'H' => "{$dir}/head.log", 'A' => "{$dir}/evidence-anchor"]);
        expect($run['out'])->toStartWith('RECORD ', $run['out'].$run['err']);
    }

    return [$dir, $store];
}

it('publishes signed, chained records atomically and keeps an independent head log (D10, PR-9)', function () {
    [$dir, $store] = rdmeStore(3);
    $run = rdmeSh('dms_evidence_verify_store "$S" "$A" "$H"', ['S' => $store, 'A' => "{$dir}/evidence-anchor", 'H' => "{$dir}/head.log"]);
    $first = (string) file_get_contents("{$store}/000001/record");
    $second = (string) file_get_contents("{$store}/000002/record");
    $head = (string) file_get_contents("{$dir}/head.log");
    $entries = array_values(array_diff(scandir($store), ['.', '..']));
    rdmeCleanup($dir);

    expect($run['exit'])->toBe(0, $run['out'])
        ->and($run['out'])->toStartWith('VERIFIED 3 head=')
        ->and($entries)->toBe(['000001', '000002', '000003'])
        ->and($first)->toContain("DMS_DRILL_EVIDENCE_CONTRACT=6\nDMS_DRILL_EVIDENCE_SEQ=000001\nDMS_DRILL_EVIDENCE_PREV_SHA256=genesis\n")
        ->and($first)->toContain("DMS_DRILL_EVIDENCE_SIGNER=drill-host@dms\nDMS_DRILL_EVIDENCE_CALLER=operator\nDMS_DRILL_EVIDENCE_INSTALL=unverified:development\nDMS_DRILL_EVIDENCE_STORE_ID=0123456789abcdef0123456789abcdef\n")
        ->and($second)->toContain('DMS_DRILL_EVIDENCE_PREV_SHA256='.hash('sha256', $first)."\n")
        ->and(substr_count($head, "\n"))->toBe(3)
        ->and($head)->toContain('000001 '.hash('sha256', $first));
});

it('detects every change to the store, including dropped newest records, through the head log', function (string $case, string $message) {
    [$dir, $store] = rdmeStore(3);
    switch ($case) {
        case 'edited record':
            file_put_contents("{$store}/000002/record", str_replace('DECISION=GO', 'DECISION=FAIL:x', (string) file_get_contents("{$store}/000002/record")));
            break;
        case 'removed record':
            (new Process(['rm', '-rf', '--', "{$store}/000002"]))->run();
            break;
        case 'swapped records':
            rename("{$store}/000002", "{$store}/tmp");
            rename("{$store}/000003", "{$store}/000002");
            rename("{$store}/tmp", "{$store}/000003");
            break;
        case 're-signed by another key':
            unlink("{$store}/000003/record.sig");
            (new Process(['ssh-keygen', '-q', '-Y', 'sign', '-f', "{$dir}/evil", '-n', 'dms-restore-drill-evidence', "{$store}/000003/record"]))->mustRun();
            break;
        case 'newest record dropped':
            (new Process(['rm', '-rf', '--', "{$store}/000003"]))->run();
            break;
        case 'head log truncated':
            file_put_contents("{$dir}/head.log", implode("\n", array_slice(explode("\n", (string) file_get_contents("{$dir}/head.log")), 0, 2))."\n");
            break;
    }
    $run = rdmeSh('dms_evidence_verify_store "$S" "$A" "$H"', ['S' => $store, 'A' => "{$dir}/evidence-anchor", 'H' => "{$dir}/head.log"]);
    rdmeCleanup($dir);

    expect($run['exit'])->toBe(1)
        ->and($run['out'])->toContain($message);
})->with([
    ['edited record', 'signature does not verify'],
    ['removed record', 'sequence gap'],
    ['swapped records', 'SEQ does not match its directory'],
    ['re-signed by another key', 'signature does not verify'],
    ['newest record dropped', "is not the head log's last entry"],
    ['head log truncated', "is not the head log's last entry"],
]);

it('refuses to sign a replayed run, an invalid request, or onto a store that does not verify (VR-4, PR-9)', function (string $case, string $message) {
    [$dir, $store] = rdmeStore(1);
    $req = match ($case) {
        'replayed run id' => rdmeRequest(['DMS_DRILL_EVIDENCE_RUN_ID' => trim((string) shell_exec('sed -n "s/^DMS_DRILL_EVIDENCE_RUN_ID=//p" '.escapeshellarg("{$store}/000001/record")))]),
        'missing key' => rdmeRequest(['DMS_DRILL_EVIDENCE_IMAGE_SHA256' => null]),
        'signer key smuggled in' => rdmeRequest()."DMS_DRILL_EVIDENCE_SEQ=000009\n",
        'shell text in a value' => rdmeRequest(['DMS_DRILL_EVIDENCE_DECISION' => 'GO; reboot']),
        'tampered store' => rdmeRequest(),
    };
    if ($case === 'tampered store') {
        // Record 1 is the run's STARTED record (contract 4): any edit breaks its signature.
        file_put_contents("{$store}/000001/record", str_replace('DECISION=STARTED', 'DECISION=FAIL:x', (string) file_get_contents("{$store}/000001/record")));
    }
    file_put_contents("{$dir}/req", $req);
    // Contract 4: a replayed run is refused by the binding check (a STARTED for a run the store already has).
    $script = $case === 'replayed run id'
        ? 'dms_evidence_request_parse "$Q" && dms_evidence_binding_check "$S" STARTED "${DMS_EVIDENCE_REQUEST[DMS_DRILL_EVIDENCE_RUN_ID]}"'
        : 'dms_evidence_request_parse "$Q" && dms_evidence_publish "$S" "$K" drill-host@dms operator "$H" "$A" unverified:development 0123456789abcdef0123456789abcdef';
    $run = rdmeSh($script, ['Q' => "{$dir}/req", 'S' => $store, 'K' => "{$dir}/drill", 'H' => "{$dir}/head.log", 'A' => "{$dir}/evidence-anchor"]);
    $entries = array_values(array_diff(scandir($store), ['.', '..']));
    rdmeCleanup($dir);

    expect($run['exit'])->toBe(1)
        ->and($run['out'])->toContain($message)
        ->and($entries)->toBe(['000001']);
})->with([
    ['replayed run id', 'is already recorded (replay refused)'],
    ['missing key', 'request keys differ from contract 5'],
    ['signer key smuggled in', 'request keys differ from contract 5'],
    ['shell text in a value', 'request has an invalid DMS_DRILL_EVIDENCE_DECISION'],
    ['tampered store', 'the store does not verify, nothing is appended'],
]);

it('ignores an unpublished staging directory left by a crash, and never counts it as a record', function () {
    [$dir, $store] = rdmeStore(2);
    mkdir("{$store}/.stage-000003-abcdef", 0700);
    file_put_contents("{$store}/.stage-000003-abcdef/record", "half written\n");
    $run = rdmeSh('dms_evidence_verify_store "$S" "$A" "$H"', ['S' => $store, 'A' => "{$dir}/evidence-anchor", 'H' => "{$dir}/head.log"]);
    rdmeCleanup($dir);

    expect($run['out'])->toStartWith('VERIFIED 2 head=');
});

it('lets only a different identity, through sudo, from the allowlist, ask the signer for a record (VR-4)', function (string $case, string $message) {
    $dir = rdmeDir();
    mkdir("{$dir}/store", 0700);
    rdmeSignerConf($dir);
    $signerPath = rdmeInstallSigner();
    $uid = (string) getmyuid();
    $env = match ($case) {
        'called directly (no sudo)' => [],
        'sudo from the same identity' => ['SUDO_UID' => $uid, 'SUDO_USER' => 'drillop'],
        'caller not on the allowlist' => ['SUDO_UID' => (string) ((int) $uid + 1), 'SUDO_USER' => 'intruder'],
    };
    $process = new Process(['bash', $signerPath, 'sign'], null, array_merge(['PATH' => getenv('PATH'), 'DMS_SIGNER_CONF' => "{$dir}/signer.conf"], $env), rdmeRequest());
    $process->run();
    $entries = array_values(array_diff(scandir("{$dir}/store"), ['.', '..', '.lock']));
    rdmeCleanup($dir);
    rdmeCleanup(dirname($signerPath, 2));

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toContain($message)
        ->and($entries)->toBe([]);
})->with([
    ['called directly (no sudo)', 'requests come only through sudo from a different identity (VR-4)'],
    ['sudo from the same identity', 'requests come only through sudo from a different identity (VR-4)'],
    ['caller not on the allowlist', 'caller is not allowed'],
]);

it('signs through the signer entrypoint for an allowed caller, verifies, and recovers a head log one record behind', function () {
    $dir = rdmeDir();
    mkdir("{$dir}/store", 0700);
    rdmeSignerConf($dir);
    $signerPath = rdmeInstallSigner();
    // The real separation (a different uid through sudo) runs in the system-mode CI gate; here SUDO_* stand for it.
    $sudo = ['PATH' => getenv('PATH'), 'DMS_SIGNER_CONF' => "{$dir}/signer.conf", 'SUDO_UID' => (string) (getmyuid() + 1), 'SUDO_USER' => 'drillop'];
    $signer = fn (string $mode, string $in = '') => tap(new Process(['bash', $signerPath, $mode], null, $sudo, $in), fn ($p) => $p->run());
    $run = 'dmsdrill-'.bin2hex(random_bytes(6));
    $first = $signer('sign', rdmeStart($run));
    $second = $signer('sign', rdmeRequest(['DMS_DRILL_EVIDENCE_RUN_ID' => $run]));
    $verify = $signer('verify');
    // A crash between publication and the head-log append: drop the last head entry, then recover it.
    $lines = explode("\n", trim((string) file_get_contents("{$dir}/head.log")));
    file_put_contents("{$dir}/head.log", $lines[0]."\n");
    $broken = $signer('verify');
    $recover = $signer('recover-head');
    $again = $signer('verify');
    $twice = $signer('recover-head');
    rdmeCleanup($dir);
    rdmeCleanup(dirname($signerPath, 2));

    expect($first->getOutput())->toStartWith('RECORD 000001 ')
        ->and($second->getOutput())->toStartWith('RECORD 000002 ')
        ->and($verify->getOutput())->toStartWith('VERIFIED 2 head=')
        ->and($broken->getExitCode())->toBe(1)
        ->and($recover->getOutput())->toContain('recovered to 000002')
        ->and($again->getOutput())->toStartWith('VERIFIED 2 head=')
        ->and($twice->getExitCode())->toBe(1);
});

/** Runs the installed signer's sign mode as an allowed sudo caller would; $prefix runs before it in the same shell. */
/** A STARTED request for $run (contract 4: every outcome closes the newest start). */
function rdmeStart(string $run): string
{
    return rdmeRequest([
        'DMS_DRILL_EVIDENCE_RUN_ID' => $run, 'DMS_DRILL_EVIDENCE_BACKUP_SHA256' => 'none', 'DMS_DRILL_EVIDENCE_BACKUP_BYTES' => '0',
        'DMS_DRILL_EVIDENCE_DIGEST_SOURCE' => 'none', 'DMS_DRILL_EVIDENCE_MANIFEST_ID' => 'none', 'DMS_DRILL_EVIDENCE_MANIFEST_SHA256' => 'none',
        'DMS_DRILL_EVIDENCE_IMAGE_SHA256' => 'none', 'DMS_DRILL_EVIDENCE_HOST_VERIFIED' => 'none', 'DMS_DRILL_EVIDENCE_EXPECTED' => 'none',
        'DMS_DRILL_EVIDENCE_GUEST_ASSERTED' => 'none', 'DMS_DRILL_EVIDENCE_DECISION' => 'STARTED',
    ]);
}

/** Opens the request's run with a STARTED record, then signs the request (its outcome). */
function rdmeSignRun(string $dir, string $signerPath, string $request): array
{
    preg_match('/^DMS_DRILL_EVIDENCE_RUN_ID=(\S+)$/m', $request, $m);
    $start = rdmeSign($dir, $signerPath, rdmeStart($m[1]));
    expect($start['out'])->toStartWith('RECORD ', $start['out']);

    return rdmeSign($dir, $signerPath, $request);
}

function rdmeSign(string $dir, string $signerPath, string $request, string $prefix = ''): array
{
    $env = ['PATH' => getenv('PATH'), 'DMS_SIGNER_CONF' => "{$dir}/signer.conf", 'SUDO_UID' => (string) (getmyuid() + 1), 'SUDO_USER' => 'drillop', 'S' => $signerPath];
    $process = new Process(['bash', '-c', $prefix.' exec bash "$S" sign'], null, $env, $request);
    $process->setTimeout(60);
    $process->run();

    return ['exit' => (int) $process->getExitCode(), 'out' => trim($process->getOutput().$process->getErrorOutput())];
}

it('never signs a contradictory or invented record: the signer checks the request against itself (P4V-4, P4P-5)', function (array $over, string $message) {
    $dir = rdmeDir();
    mkdir("{$dir}/store", 0700);
    rdmeSignerConf($dir);
    $signerPath = rdmeInstallSigner();
    $run = rdmeSign($dir, $signerPath, rdmeRequest($over));
    $entries = array_values(array_diff(scandir("{$dir}/store"), ['.', '..', '.lock']));
    rdmeCleanup($dir);
    rdmeCleanup(dirname($signerPath, 2));

    expect($run['exit'])->toBe(1, $run['out'])
        ->and($run['out'])->toContain($message)
        ->and($entries)->toBe([]);
})->with(function () {
    $h = str_repeat('a', 64);
    $guest = fn (string $replace, string $with) => rdmeGuest($replace, $with);

    return [
        'GO whose guest digest differs' => [['DMS_DRILL_EVIDENCE_GUEST_ASSERTED' => $guest('per_table_digest='.$h, 'per_table_digest='.str_repeat('b', 64))], 'guest per_table_digest differs'],
        'GO without a restore' => [['DMS_DRILL_EVIDENCE_GUEST_ASSERTED' => $guest('restore=ok', 'restore=none')], 'a GO without restore=ok'],
        'GO with another catalog shape' => [['DMS_DRILL_EVIDENCE_GUEST_ASSERTED' => $guest('catalog_shape=1:2:0:2:0:0:1', 'catalog_shape=0:2:0:2:0:0:1')], 'guest catalog_shape differs'],
        'GO with user code' => [['DMS_DRILL_EVIDENCE_GUEST_ASSERTED' => $guest('user_code_executed=0', 'user_code_executed=3')], 'a GO with user code on a restore path'],
        'GO from a VM with a NIC' => [['DMS_DRILL_EVIDENCE_GUEST_ASSERTED' => $guest('vm_ifaces=lo', 'vm_ifaces=lo:eth0')], 'a GO from a VM with a network interface'],
        // F3: a GO only for the restore environment of the signed contract.
        'GO under another restore environment (F3)' => [['DMS_DRILL_EVIDENCE_GUEST_ASSERTED' => $guest('env='.str_repeat('e', 64), 'env='.str_repeat('d', 64))], 'restore environment differs from the signed environment contract'],
        'GO whose guest reports no environment (F3)' => [['DMS_DRILL_EVIDENCE_GUEST_ASSERTED' => $guest('env='.str_repeat('e', 64), 'env=none')], 'restore environment differs from the signed environment contract'],
        'other limits' => [['DMS_DRILL_EVIDENCE_LIMITS' => 'vcpu=64,memory_mib=2048,disk_gib=10,minutes=30,tasks=64'], 'LIMITS are not the D6 limits'],
        'invented host-verified facts' => [['DMS_DRILL_EVIDENCE_HOST_VERIFIED' => 'nothing'], 'HOST_VERIFIED is not the fixed fact list'],
        'another drill host' => [['DMS_DRILL_EVIDENCE_DRILL_HOST' => 'elsewhere'], "DRILL_HOST is not this signer's host"],
        'an image the signer does not pin' => [['DMS_DRILL_EVIDENCE_IMAGE_SHA256' => str_repeat('c', 64)], 'is not a drill image pinned'],
        'completed before it started' => [['DMS_DRILL_EVIDENCE_STARTED_AT' => '2030-01-01T00:00:00Z', 'DMS_DRILL_EVIDENCE_COMPLETED_AT' => '2001-01-01T00:00:00Z'], 'out of order'],
        'a drill from long ago' => [['DMS_DRILL_EVIDENCE_STARTED_AT' => '2001-01-01T00:00:00Z', 'DMS_DRILL_EVIDENCE_COMPLETED_AT' => '2001-01-01T00:10:00Z'], 'out of order or not recent'],
        'a duplicated, contradictory guest key (P5-3)' => [['DMS_DRILL_EVIDENCE_GUEST_ASSERTED' => $guest('vm_ifaces=lo', 'vm_ifaces=lo,restore=failed,user_code=7')], 'GUEST_ASSERTED is not the fixed key list'],
        'an extra expected key (P5-3)' => [['DMS_DRILL_EVIDENCE_EXPECTED' => rdmeExpected().',tables=999'], 'EXPECTED is not the contract-6 value list'],
        'a contract-5 expectation in a GO (contract 6)' => [['DMS_DRILL_EVIDENCE_EXPECTED' => 'tables=2,rows=6,per_table_digest='.$h.',catalog_shape=1:2:0:2:0:0:1,env_contract='.str_repeat('c', 64).',env='.str_repeat('e', 64)], 'EXPECTED is not the contract-6 value list'],
    ];
});

it('still records a FAIL whose guest facts differ from the expectation: a failure is evidence too', function () {
    $dir = rdmeDir();
    mkdir("{$dir}/store", 0700);
    rdmeSignerConf($dir);
    $signerPath = rdmeInstallSigner();
    $run = rdmeSignRun($dir, $signerPath, rdmeRequest(['DMS_DRILL_EVIDENCE_DECISION' => 'FAIL:per_table_rows_mismatch', 'DMS_DRILL_EVIDENCE_GUEST_ASSERTED' => rdmeGuest('tables=2,per_table_digest='.str_repeat('a', 64).',catalog_shape=1:2:0:2:0:0:1', 'tables=1,per_table_digest='.str_repeat('b', 64).',catalog_shape=1:1:0:1:0:0:1')]));
    rdmeCleanup($dir);
    rdmeCleanup(dirname($signerPath, 2));

    expect($run['exit'])->toBe(0, $run['out'])
        ->and($run['out'])->toStartWith('RECORD 000002 ');
});

it('refuses to sign under a file-size limit, with an exposed key, from an unsafe install, or with a relative head log (P4V-5, P4V-7)', function (string $case, int $exit, string $message) {
    $dir = rdmeDir();
    mkdir("{$dir}/store", 0700);
    rdmeSignerConf($dir);
    $signerPath = rdmeInstallSigner();
    $prefix = '';
    match ($case) {
        'file-size limit' => $prefix = "trap '' XFSZ; ulimit -f 1;",
        'key readable by others' => chmod("{$dir}/drill", 0644),
        'install writable by others' => chmod(dirname($signerPath), 0777),
        'library writable by others' => chmod(dirname($signerPath).'/lib/restore-evidence.sh', 0666),
        'relative head log' => null,
    };
    if ($case === 'relative head log') {
        file_put_contents("{$dir}/signer.conf", str_replace("DMS_SIGNER_HEAD_LOG={$dir}/head.log", 'DMS_SIGNER_HEAD_LOG=head.log', (string) file_get_contents("{$dir}/signer.conf")));
    }
    $run = rdmeSign($dir, $signerPath, rdmeRequest(), $prefix);
    $entries = array_values(array_diff(scandir("{$dir}/store"), ['.', '..', '.lock']));
    chmod(dirname($signerPath), 0755);
    rdmeCleanup($dir);
    rdmeCleanup(dirname($signerPath, 2));

    expect($run['exit'])->toBe($exit, $run['out'])
        ->and($run['out'])->toContain($message)
        ->and($entries)->toBe([]);
})->with([
    ['file-size limit', 1, 'a file-size limit is set'],
    ['key readable by others', 2, 'the signing key must be owned by the signer with mode 0600 or 0400'],
    ['install writable by others', 2, 'is not owned by root or the signer, or is writable by another identity'],
    ['library writable by others', 2, 'is unsafe'],
    ['relative head log', 2, 'the head log path is not canonical and absolute'],
]);

it('publishes the head log atomically and removes a crashed staging directory under the lock (P4V-5)', function () {
    [$dir, $store] = rdmeStore(1);
    mkdir("{$store}/.stage-000002-abcdef", 0700);
    file_put_contents("{$store}/.stage-000002-abcdef/record", "half written\n");
    file_put_contents("{$dir}/req", rdmeRequest());
    $run = rdmeSh('dms_evidence_request_parse "$Q" && dms_evidence_publish "$S" "$K" drill-host@dms operator "$H" "$A" unverified:development 0123456789abcdef0123456789abcdef', ['Q' => "{$dir}/req", 'S' => $store, 'K' => "{$dir}/drill", 'H' => "{$dir}/head.log", 'A' => "{$dir}/evidence-anchor"]);
    $entries = array_values(array_diff(scandir($store), ['.', '..']));
    $leftovers = glob("{$dir}/head.log.*");
    $evidence = (string) file_get_contents(base_path('scripts/lib/restore-evidence.sh'));
    rdmeCleanup($dir);

    expect($run['out'])->toStartWith('RECORD 000002 ', $run['out'].$run['err'])
        ->and($entries)->toBe(['000001', '000002'])
        ->and($leftovers)->toBe([])
        ->and($evidence)->toContain('sync -- "$tmp"')
        ->and($evidence)->toContain('mv -f -- "$tmp" "$headlog"')
        ->and($evidence)->toContain('the written record differs from the built record')
        // P5-5: record, signature and staging directory are synced before the rename, the store directory after.
        ->and($evidence)->toContain('sync -- "${stage}/record" "${stage}/record.sig" "$stage"')
        ->and($evidence)->toContain('sync -- "$store"');
});

/**
 * A refused or aborted drill's request: no host-verified facts, no guest facts, `none` for what was never known; under
 * evidence contract 6, a refusal before archive_size marks each TOC fact NOT_REACHED at its own stage.
 */
function rdmeRefusal(string $decision, array $over = []): string
{
    $m = 'NOT_REACHED:'.substr($decision, (int) strpos($decision, ':') + 1);

    return rdmeRequest(array_merge([
        'DMS_DRILL_EVIDENCE_MANIFEST_ID' => 'none', 'DMS_DRILL_EVIDENCE_MANIFEST_SHA256' => 'none', 'DMS_DRILL_EVIDENCE_IMAGE_SHA256' => 'none',
        'DMS_DRILL_EVIDENCE_BACKUP_BYTES' => '0', 'DMS_DRILL_EVIDENCE_HOST_VERIFIED' => 'none', 'DMS_DRILL_EVIDENCE_EXPECTED' => "toc_listing={$m},owner_set={$m},data_size={$m}",
        'DMS_DRILL_EVIDENCE_GUEST_ASSERTED' => 'none', 'DMS_DRILL_EVIDENCE_DECISION' => $decision,
    ], $over));
}

it('records refused and aborted drills as signed non-GO events, asserting nothing about a restore (Phase 3)', function (string $request, int $exit, string $message) {
    $dir = rdmeDir();
    mkdir("{$dir}/store", 0700);
    rdmeSignerConf($dir);
    $signerPath = rdmeInstallSigner();
    $run = rdmeSignRun($dir, $signerPath, $request);
    $record = (string) @file_get_contents("{$dir}/store/000002/record");
    rdmeCleanup($dir);
    rdmeCleanup(dirname($signerPath, 2));

    expect($run['exit'])->toBe($exit, $run['out'])
        ->and($run['out'])->toContain($message);
    if ($exit === 0) {
        expect($record)->toContain('DMS_DRILL_EVIDENCE_INSTALL=unverified:development')
            ->and($record)->toMatch('/DMS_DRILL_EVIDENCE_DECISION=(REFUSED|ABORTED):[a-z_]+/');
    }
})->with(function () {
    $h = str_repeat('a', 64);

    return [
        'a refusal at the manifest stage' => [rdmeRefusal('REFUSED:manifest'), 0, 'RECORD 000002 '],
        // Evidence contract 6: after the collection point an abort in the VM carries the three facts' values.
        'an abort during the VM' => [rdmeRefusal('ABORTED:vm', ['DMS_DRILL_EVIDENCE_IMAGE_SHA256' => $h, 'DMS_DRILL_EVIDENCE_BACKUP_BYTES' => '4304', 'DMS_DRILL_EVIDENCE_EXPECTED' => rdmeExpected()]), 0, 'RECORD 000002 '],
        'a refusal that claims host-verified facts' => [rdmeRefusal('REFUSED:manifest', ['DMS_DRILL_EVIDENCE_HOST_VERIFIED' => RDME_HOST_VERIFIED]), 1, 'claims host-verified facts'],
        'an abort that carries guest facts' => [rdmeRefusal('ABORTED:vm', ['DMS_DRILL_EVIDENCE_GUEST_ASSERTED' => 'restore=ok,tables=2,per_table_digest='.$h.',catalog_shape=1:2:0:2:0:0:1,user_code=0,user_code_executed=0,fidelity=0:2:1:0,vm_ifaces=lo']), 1, 'carries guest facts'],
        'a refusal naming an image the signer does not pin' => [rdmeRefusal('REFUSED:manifest', ['DMS_DRILL_EVIDENCE_IMAGE_SHA256' => str_repeat('c', 64)]), 1, 'is not a drill image pinned'],
        'a GO without a manifest' => [rdmeRequest(['DMS_DRILL_EVIDENCE_MANIFEST_SHA256' => 'none']), 1, 'a GO record without MANIFEST_SHA256'],
        'a FAIL without an image' => [rdmeRequest(['DMS_DRILL_EVIDENCE_DECISION' => 'FAIL:vm_exit_1', 'DMS_DRILL_EVIDENCE_IMAGE_SHA256' => 'none']), 1, 'a FAIL record without IMAGE_SHA256'],
    ];
});

it('runs the drill-host profile only from a root-owned configuration (Phase 3)', function () {
    $dir = rdmeDir();
    mkdir("{$dir}/store", 0700);
    rdmeSignerConf($dir, "DMS_SIGNER_PROFILE=drill-host\nDMS_SIGNER_WITNESS_USER=nobody\nDMS_SIGNER_WITNESS_COMMAND=/bin/true\nDMS_SIGNER_ORCHESTRATOR_DIR=/nonexistent\nDMS_SIGNER_QEMU_LAUNCHER=/nonexistent\nDMS_SIGNER_SUPERVISOR=/nonexistent\n");
    $signerPath = rdmeInstallSigner();
    $run = rdmeSign($dir, $signerPath, rdmeRequest());
    rdmeCleanup($dir);
    rdmeCleanup(dirname($signerPath, 2));
    $code = (string) file_get_contents(base_path('scripts/restore-drill-evidence-signer.sh'));

    expect($run['exit'])->toBe(2, $run['out'])
        ->and($run['out'])->toContain('a drill-host configuration must be owned by root')
        // The signer verifies the install itself (never the caller's word) and refuses a GO from anything else.
        // The install digest covers the code AND the trust-relevant configuration, and the configured paths (R6C-8).
        ->and($code)->toContain('echo "root:${code},config:$(printf \'%s\n\' "${lines[@]}" | LC_ALL=C sort | sha256sum | cut -d\' \' -f1)"')
        ->and($code)->toContain('unverified:config_paths_differ')
        ->and($code)->toContain('a GO from an install the signer could not verify');
});

/** Installs the witness (and its library) into a fresh directory and writes its configuration and log directory. */
function rdmeWitness(): array
{
    $root = sys_get_temp_dir().'/rdme-wit-'.bin2hex(random_bytes(6));
    foreach (['', '/witness', '/witness/lib', '/state'] as $d) {
        mkdir($root.$d, $d === '/state' ? 0700 : 0755, true);
        chmod($root.$d, $d === '/state' ? 0700 : 0755);
    }
    copy(base_path('scripts/restore-drill-evidence-witness.sh'), "{$root}/witness/restore-drill-evidence-witness.sh");
    chmod("{$root}/witness/restore-drill-evidence-witness.sh", 0755);
    copy(base_path('scripts/lib/trusted-path.sh'), "{$root}/witness/lib/trusted-path.sh");
    chmod("{$root}/witness/lib/trusted-path.sh", 0644);
    $conf = sys_get_temp_dir().'/rdme-witconf-'.bin2hex(random_bytes(6));
    file_put_contents($conf, "DMS_WITNESS_LOG={$root}/state/heads.log\nDMS_WITNESS_APPEND_CALLERS=signer\nDMS_WITNESS_SHOW_CALLERS=signer drillop\n");
    chmod($conf, 0600);

    return [$root, $conf];
}

function rdmeWitnessRun(array $w, string $caller, string ...$args): array
{
    $process = new Process(array_merge(['bash', "{$w[0]}/witness/restore-drill-evidence-witness.sh"], $args), null, [
        'PATH' => getenv('PATH'), 'DMS_WITNESS_CONF' => $w[1], 'SUDO_UID' => (string) (getmyuid() + 1), 'SUDO_USER' => $caller,
    ]);
    $process->run();

    return ['exit' => (int) $process->getExitCode(), 'out' => trim($process->getOutput())];
}

it('keeps an append-only, gapless witness log: next sequence only, exactly once, appended by the signer alone (Phase 3)', function () {
    $w = rdmeWitness();
    $a = str_repeat('a', 64);
    $b = str_repeat('b', 64);
    $first = rdmeWitnessRun($w, 'signer', 'append', '000001', $a);
    $replay = rdmeWitnessRun($w, 'signer', 'append', '000001', $b);
    $gap = rdmeWitnessRun($w, 'signer', 'append', '000003', $b);
    $operator = rdmeWitnessRun($w, 'drillop', 'append', '000002', $b);
    $second = rdmeWitnessRun($w, 'signer', 'append', '000002', $b);
    $show = rdmeWitnessRun($w, 'drillop', 'show');
    $stranger = rdmeWitnessRun($w, 'intruder', 'show');
    file_put_contents("{$w[0]}/state/heads.log", "000001 {$a}\n000003 {$b}\n");
    $broken = rdmeWitnessRun($w, 'drillop', 'show');
    rdmeCleanup($w[0]);
    @unlink($w[1]);

    expect($first['out'])->toBe("WITNESSED 000001 {$a}")
        ->and($replay['out'])->toContain('000001 is not the next sequence number (000002)')
        ->and($gap['out'])->toContain('000003 is not the next sequence number (000002)')
        ->and($operator['out'])->toContain('caller may not append')
        ->and($second['out'])->toBe("WITNESSED 000002 {$b}")
        ->and($show['out'])->toBe("000001 {$a}\n000002 {$b}")
        ->and($stranger['out'])->toContain('caller may not read')
        ->and($broken['out'])->toContain('malformed or has a gap');
});

it('detects rollback, truncation, rewrite and unwitnessed publication against the witness log (Phase 3)', function (string $case, string $message) {
    [$dir, $store] = rdmeStore(3);
    $shas = array_map(fn (int $i): string => hash_file('sha256', sprintf('%s/%06d/record', $store, $i)), [1, 2, 3]);
    $witness = "{$dir}/witness.log";
    file_put_contents($witness, "000001 {$shas[0]}\n000002 {$shas[1]}\n000003 {$shas[2]}\n");
    match ($case) {
        'clean' => null,
        'store rolled back' => (function () use ($store, $dir, $shas) {
            (new Process(['rm', '-rf', '--', "{$store}/000003"]))->mustRun();
            file_put_contents("{$dir}/head.log", "000001 {$shas[0]}\n000002 {$shas[1]}\n");
        })(),
        'record rewritten and re-chained' => file_put_contents($witness, "000001 {$shas[0]}\n000002 ".str_repeat('e', 64)."\n000003 {$shas[2]}\n"),
        'record published without the witness' => file_put_contents($witness, "000001 {$shas[0]}\n000002 {$shas[1]}\n"),
    };
    $run = rdmeSh('dms_evidence_verify_store "$S" "$A" "$H" "$W"', ['S' => $store, 'A' => "{$dir}/evidence-anchor", 'H' => "{$dir}/head.log", 'W' => $witness]);
    rdmeCleanup($dir);

    expect($run['out'])->toContain($message);
})->with([
    ['clean', 'VERIFIED 3 head='],
    ['store rolled back', 'which the store no longer has (rollback or truncation)'],
    ['record rewritten and re-chained', 'record 000002 differs from the digest the witness recorded'],
    ['record published without the witness', 'a record was published without the witness'],
]);

it('binds every outcome to the newest open start, refuses a closed run, and closes a start that never ended (contract 4, R6C-3)', function () {
    $dir = rdmeDir();
    mkdir("{$dir}/store", 0700);
    rdmeSignerConf($dir);
    $signerPath = rdmeInstallSigner();
    $a = 'dmsdrill-'.bin2hex(random_bytes(6));
    $b = 'dmsdrill-'.bin2hex(random_bytes(6));
    $c = 'dmsdrill-'.bin2hex(random_bytes(6));
    $unstarted = rdmeSign($dir, $signerPath, rdmeRequest(['DMS_DRILL_EVIDENCE_RUN_ID' => $a]));
    $go = rdmeSignRun($dir, $signerPath, rdmeRequest(['DMS_DRILL_EVIDENCE_RUN_ID' => $a]));
    $again = rdmeSign($dir, $signerPath, rdmeRequest(['DMS_DRILL_EVIDENCE_RUN_ID' => $a]));
    $restart = rdmeSign($dir, $signerPath, rdmeStart($a));
    $openB = rdmeSign($dir, $signerPath, rdmeStart($b));
    $startC = rdmeSign($dir, $signerPath, rdmeStart($c));
    $lateB = rdmeSign($dir, $signerPath, rdmeRequest(['DMS_DRILL_EVIDENCE_RUN_ID' => $b]));
    $closed = (string) file_get_contents("{$dir}/store/000004/record");
    $verify = rdmeSh('dms_evidence_verify_store "$S" "$A" "$H"', ['S' => "{$dir}/store", 'A' => "{$dir}/evidence-anchor", 'H' => "{$dir}/head.log"]);
    rdmeCleanup($dir);
    rdmeCleanup(dirname($signerPath, 2));

    expect($unstarted['out'])->toContain('has no open STARTED record')
        ->and($go['out'])->toStartWith('RECORD 000002 ')
        ->and($again['out'])->toContain('has no open STARTED record')
        ->and($restart['out'])->toContain('is already recorded (replay refused)')
        ->and($openB['out'])->toStartWith('RECORD 000003 ')
        ->and($startC['out'])->toContain("closed {$b} as 000004")
        ->and($closed)->toContain("DMS_DRILL_EVIDENCE_RUN_ID={$b}\n")
        ->and($closed)->toContain("DMS_DRILL_EVIDENCE_DECISION=ABORTED:unclosed\n")
        // MK-3 (evidence contract 6): the signer marks each TOC fact of the unclosed run UNAVAILABLE at its own stage.
        ->and($closed)->toContain("DMS_DRILL_EVIDENCE_EXPECTED=toc_listing=UNAVAILABLE:unclosed,owner_set=UNAVAILABLE:unclosed,data_size=UNAVAILABLE:unclosed\n")
        ->and($lateB['out'])->toContain('has no open STARTED record')
        ->and($verify['out'])->toStartWith('VERIFIED 5 ');
});

it('re-checks every record at verification: consistency, one store id, a witness log that ends with its newline (R6C-5, R6C-6, R6C-11)', function (string $case, string $message) {
    [$dir, $store] = rdmeStore(2);
    $witness = "{$dir}/witness.log";
    $shas = [hash_file('sha256', "{$store}/000001/record"), hash_file('sha256', "{$store}/000002/record")];
    file_put_contents($witness, "000001 {$shas[0]}\n000002 {$shas[1]}\n");
    match ($case) {
        'times out of order' => (function () use ($dir, $store) {
            file_put_contents("{$dir}/req", rdmeRequest(['DMS_DRILL_EVIDENCE_STARTED_AT' => '2030-01-01T00:00:00Z', 'DMS_DRILL_EVIDENCE_COMPLETED_AT' => '2029-01-01T00:00:00Z']));
            rdmeSh('dms_evidence_request_parse "$Q" && dms_evidence_publish "$S" "$K" drill-host@dms operator "$H" "$A" unverified:development 0123456789abcdef0123456789abcdef', ['Q' => "{$dir}/req", 'S' => $store, 'K' => "{$dir}/drill", 'H' => "{$dir}/head.log", 'A' => "{$dir}/evidence-anchor"]);
        })(),
        'another store id' => (function () use ($dir, $store) {
            file_put_contents("{$dir}/req", rdmeRequest());
            rdmeSh('dms_evidence_request_parse "$Q" && dms_evidence_publish "$S" "$K" drill-host@dms operator "$H" "$A" unverified:development ffffffffffffffffffffffffffffffff', ['Q' => "{$dir}/req", 'S' => $store, 'K' => "{$dir}/drill", 'H' => "{$dir}/head.log", 'A' => "{$dir}/evidence-anchor"]);
        })(),
        'witness log without its last newline' => (function () use ($store, $dir, $shas, $witness) {
            (new Process(['rm', '-rf', '--', "{$store}/000002"]))->mustRun();
            file_put_contents("{$dir}/head.log", "000001 {$shas[0]}\n");
            file_put_contents($witness, "000001 {$shas[0]}\n000002 {$shas[1]}");
        })(),
    };
    $w = $case === 'witness log without its last newline' ? $witness : '';
    $run = rdmeSh('dms_evidence_verify_store "$S" "$A" "$H" "$W"', ['S' => $store, 'A' => "{$dir}/evidence-anchor", 'H' => "{$dir}/head.log", 'W' => $w]);
    rdmeCleanup($dir);

    expect($run['exit'])->toBe(1, $run['out'])
        ->and($run['out'])->toContain($message);
})->with([
    ['times out of order', 'the drill times are out of order'],
    ['another store id', 'a record of another store (STORE_ID differs)'],
    ['witness log without its last newline', 'the witness log does not end with a newline'],
]);

it('accepts the longest guest list the orchestrator can build, and a FAIL from a VM that asserted nothing (R6A-4, R6C-4)', function () {
    $h = str_repeat('a', 64);
    $long = 'restore='.str_repeat('a', 20).',tables='.str_repeat('9', 12).',per_table_digest='.$h.',catalog_shape='.str_repeat('1:', 40).',user_code='.str_repeat('0', 12).',user_code_executed='.str_repeat('0', 12).',fidelity='.str_repeat('1:', 20).',vm_ifaces='.str_repeat('a', 40)
        .',env=invalid,schema_owner_sha256='.$h.',default_acl='.$h.',defacl_only_owned='.str_repeat('9', 12).',grant_only_owned='.str_repeat('9', 12);
    $q1 = tempnam(sys_get_temp_dir(), 'rdq');
    $q2 = tempnam(sys_get_temp_dir(), 'rdq');
    file_put_contents($q1, rdmeRequest(['DMS_DRILL_EVIDENCE_DECISION' => 'FAIL:profile_not_attested', 'DMS_DRILL_EVIDENCE_GUEST_ASSERTED' => $long]));
    file_put_contents($q2, rdmeRequest(['DMS_DRILL_EVIDENCE_DECISION' => 'FAIL:vm_output_unreadable', 'DMS_DRILL_EVIDENCE_GUEST_ASSERTED' => 'none']));
    // Evidence contract 6: the longest guest list grows by its four fidelity keys and still fits the 1024 cap (IF-37).
    $long1 = rdmeSh('dms_evidence_request_parse "$Q" && echo PARSED && dms_evidence_request_policy "$H" "$I" "$(date -u +%s)" && echo ALLOWED', ['Q' => $q1, 'H' => rdmeHost(), 'I' => $h]);
    $none = rdmeSh('dms_evidence_request_parse "$Q" && dms_evidence_request_policy "$H" "$I" "$(date -u +%s)" && echo ALLOWED', ['Q' => $q2, 'H' => rdmeHost(), 'I' => $h]);
    @unlink($q1);
    @unlink($q2);

    expect(strlen($long))->toBeGreaterThan(600)->toBeLessThanOrEqual(1024)
        ->and($long1['out'])->toContain('PARSED')
        ->and($long1['out'])->toContain('ALLOWED')
        ->and($none['out'])->toContain('ALLOWED');
});
