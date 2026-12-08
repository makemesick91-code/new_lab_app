<?php

use Symfony\Component\Process\Process;

/*
 * R6-B6-REOPEN-1 T5 — evidence contract 6 (Pack 67b §4.4-§4.5; OD-R6-2 v19 §8.9 part 3 "Absent facts"; owner decision
 * #32 in 68bj, effective with D-14): the three TOC facts in every GO and FAIL record and in REFUSED:archive_size, the
 * NOT_REACHED:<stage> / UNAVAILABLE:<stage> markers by outcome kind and stage, contract 6 extending a contract-5 store,
 * and the RSM custody line. Synthetic records only, signed with throwaway ed25519 keys; needs ssh-keygen, no database.
 */

function rdteSh(string $script, array $env = []): array
{
    $process = new Process(['bash', '-c', '. "$LIB/restore-evidence.sh"; '.$script], null, array_merge([
        'LIB' => base_path('scripts/lib'), 'PATH' => getenv('PATH'),
    ], $env));
    $process->run();

    return ['exit' => (int) $process->getExitCode(), 'out' => trim($process->getOutput()), 'err' => $process->getErrorOutput()];
}

function rdteHost(): string
{
    return substr((string) preg_replace('/[^A-Za-z0-9._-]/', '', (string) gethostname()), 0, 64);
}

/** The full contract-6 EXPECTED list; data_bytes=64 with BACKUP_BYTES=4304 fits D6 (256 MiB). */
function rdteFacts(array $over = []): string
{
    return collect(array_merge([
        'tables' => '2', 'rows' => '6', 'per_table_digest' => str_repeat('a', 64), 'catalog_shape' => '1:2:0:2:0:0:1', 'env_contract' => str_repeat('c', 64), 'env' => str_repeat('e', 64),
        'toc_sha256' => str_repeat('1', 64), 'pg_restore_version' => '16.15', 'toc_owners' => 'equal', 'toc_owners_sha256' => str_repeat('2', 64), 'toc_owners_missing' => '0',
        'data_bytes' => '64', 'd6_working_mib' => '256', 'd6_fits' => 'yes', 'schema_owner_sha256' => str_repeat('3', 64), 'default_acl' => str_repeat('4', 64),
        'defacl_only_owned' => '0', 'grant_only_owned' => '0',
    ], $over))->map(fn (string $v, string $k): string => "{$k}={$v}")->implode(',');
}

/** The D6 refusal's facts: 210000000 bytes of data need 1057 MiB of working space (above 1024). */
function rdteFactsNoFit(array $over = []): string
{
    return rdteFacts(array_merge(['data_bytes' => '210000000', 'd6_working_mib' => '1057', 'd6_fits' => 'no'], $over));
}

function rdteGuest(string $replace = '', string $with = ''): string
{
    $g = 'restore=ok,tables=2,per_table_digest='.str_repeat('a', 64).',catalog_shape=1:2:0:2:0:0:1,user_code=0,user_code_executed=0,fidelity=0:2:1:0,vm_ifaces=lo,env='.str_repeat('e', 64)
        .',schema_owner_sha256='.str_repeat('3', 64).',default_acl='.str_repeat('4', 64).',defacl_only_owned=0,grant_only_owned=0';

    return $replace === '' ? $g : str_replace($replace, $with, $g);
}

function rdteMarkers(string $m): string
{
    return "toc_listing={$m},owner_set={$m},data_size={$m}";
}

/** A request; a non-GO/FAIL decision carries no host-verified and no guest facts. */
function rdteRequest(string $decision, string $expected, array $over = []): string
{
    $h = str_repeat('a', 64);
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $vm = in_array(explode(':', $decision)[0], ['GO', 'FAIL'], true);

    return collect(array_merge([
        'DMS_DRILL_EVIDENCE_RUN_ID' => 'dmsdrill-'.bin2hex(random_bytes(6)), 'DMS_DRILL_EVIDENCE_OPERATOR' => 'drillop',
        'DMS_DRILL_EVIDENCE_DRILL_HOST' => rdteHost(), 'DMS_DRILL_EVIDENCE_STARTED_AT' => $now, 'DMS_DRILL_EVIDENCE_COMPLETED_AT' => $now,
        'DMS_DRILL_EVIDENCE_BACKUP_SHA256' => $h, 'DMS_DRILL_EVIDENCE_BACKUP_BYTES' => '4304', 'DMS_DRILL_EVIDENCE_DIGEST_SOURCE' => 'expected-sha256',
        'DMS_DRILL_EVIDENCE_MANIFEST_ID' => 'manifest-0001', 'DMS_DRILL_EVIDENCE_MANIFEST_SHA256' => $h, 'DMS_DRILL_EVIDENCE_IMAGE_SHA256' => $h,
        'DMS_DRILL_EVIDENCE_LIMITS' => 'vcpu=1,memory_mib=2048,disk_gib=10,minutes=30,tasks=64',
        'DMS_DRILL_EVIDENCE_HOST_VERIFIED' => $vm ? 'backup_sha256,archive_custom_format,manifest_signature,manifest_not_revoked,archive_toc,owners,extensions,per_table_counts,catalog_shape,image_sha256,no_nic_by_construction,limits,env_contract,env_compatibility,toc_listing,owner_set,data_size' : 'none',
        'DMS_DRILL_EVIDENCE_EXPECTED' => $expected,
        'DMS_DRILL_EVIDENCE_GUEST_ASSERTED' => $vm ? rdteGuest() : 'none',
        'DMS_DRILL_EVIDENCE_DECISION' => $decision,
    ], $over))->filter(fn ($v) => $v !== null)->map(fn (string $v, string $k): string => "{$k}={$v}")->implode("\n")."\n";
}

/** Parses a request and applies the signer's policy to it (as the signer does before signing). */
function rdtePolicy(string $request): array
{
    $file = tempnam(sys_get_temp_dir(), 'rdte');
    file_put_contents($file, $request);
    $run = rdteSh('dms_evidence_request_parse "$Q" || exit 1; dms_evidence_request_policy "$H" "$I" "$(date -u +%s)" && echo ALLOWED', ['Q' => $file, 'H' => rdteHost(), 'I' => str_repeat('a', 64)]);
    unlink($file);

    return $run;
}

const RDTE_BEFORE = ['lock', 'start', 'configuration_values', 'limits', 'pg_client', 'work_dir', 'manifest', 'manifest_revoked', 'env_contract', 'env_compatibility', 'image_properties', 'backup_source', 'backup_integrity', 'archive_inspection', 'archive_toc', 'archive_extensions', 'archive_counts', 'archive_p5'];

it('gives every outcome kind and stage exactly the one fact form of v19 §8.9 part 3 (the stage map, all stages)', function () {
    $stages = trim(rdteSh('echo $DMS_DRILL_EVIDENCE_STAGES')['out']);
    $lines = [];
    foreach (array_merge(['STARTED', 'GO', 'FAIL:vm_exit_1'], ...array_map(fn (string $s): array => ["REFUSED:{$s}", "ABORTED:{$s}"], explode(' ', $stages))) as $d) {
        $r = rdteSh('dms_evidence_fact_form "$D" || echo NO_FORM', ['D' => $d]);
        $lines[$d] = $r['out'];
    }
    $expected = ['STARTED' => 'none', 'GO' => 'values:yes', 'FAIL:vm_exit_1' => 'values:yes'];
    foreach (RDTE_BEFORE as $s) {
        $expected["REFUSED:{$s}"] = "NOT_REACHED:{$s}";
        $expected["ABORTED:{$s}"] = "NOT_REACHED:{$s}";
    }
    $expected += [
        'REFUSED:archive_size' => 'values:no', 'ABORTED:archive_size' => 'UNAVAILABLE:archive_size',
        'REFUSED:input_disk' => 'UNAVAILABLE:input_disk', 'ABORTED:input_disk' => 'UNAVAILABLE:input_disk',
        'ABORTED:vm' => 'values:yes', 'REFUSED:vm_launch' => 'values:yes', 'ABORTED:vm_no_status' => 'values:yes',
        'ABORTED:unclosed' => 'UNAVAILABLE:unclosed', 'ABORTED:unclosed_after_boot' => 'UNAVAILABLE:unclosed_after_boot',
        // never recorded (before RECORDABLE=1), or a kind the stage never records: no form, so no record
        'REFUSED:arguments' => 'NO_FORM', 'ABORTED:arguments' => 'NO_FORM', 'REFUSED:production_host' => 'NO_FORM', 'ABORTED:production_host' => 'NO_FORM',
        'REFUSED:configuration' => 'NO_FORM', 'ABORTED:configuration' => 'NO_FORM', 'REFUSED:vm' => 'NO_FORM', 'ABORTED:vm_launch' => 'NO_FORM',
        'REFUSED:vm_no_status' => 'NO_FORM', 'REFUSED:decision' => 'NO_FORM', 'ABORTED:decision' => 'NO_FORM',
        'REFUSED:unclosed' => 'NO_FORM', 'REFUSED:unclosed_after_boot' => 'NO_FORM',
    ];
    ksort($expected);
    ksort($lines);

    expect($lines)->toBe($expected)
        ->and(rdteSh('dms_evidence_fact_form REFUSED:nonsense || echo NO_FORM')['out'])->toBe('NO_FORM')
        ->and(rdteSh('dms_evidence_fact_form GO:x || echo NO_FORM')['out'])->toBe('NO_FORM');
});

it('signs each record that carries exactly its fact form (MK-1, MK-2, MK-2b; F-1 form, F-5, F-8)', function (string $decision, string $expected) {
    $run = rdtePolicy(rdteRequest($decision, $expected));

    expect($run['out'])->toBe('ALLOWED');
})->with(function () {
    $rows = [];
    foreach (RDTE_BEFORE as $s) {
        $rows["MK-1 REFUSED:{$s}"] = ["REFUSED:{$s}", rdteMarkers("NOT_REACHED:{$s}")];
    }

    return $rows + [
        'MK-2 ABORTED:archive_toc' => ['ABORTED:archive_toc', rdteMarkers('NOT_REACHED:archive_toc')],
        'MK-2 ABORTED:archive_size' => ['ABORTED:archive_size', rdteMarkers('UNAVAILABLE:archive_size')],
        'F-5 REFUSED:archive_size (D6) with the values, d6_fits=no' => ['REFUSED:archive_size', rdteFactsNoFit()],
        'MK-2b REFUSED:input_disk' => ['REFUSED:input_disk', rdteMarkers('UNAVAILABLE:input_disk')],
        'MK-2b ABORTED:input_disk' => ['ABORTED:input_disk', rdteMarkers('UNAVAILABLE:input_disk')],
        'MK-2b ABORTED:vm with the values' => ['ABORTED:vm', rdteFacts()],
        'MK-2b REFUSED:vm_launch with the values' => ['REFUSED:vm_launch', rdteFacts()],
        'MK-2b ABORTED:vm_no_status with the values' => ['ABORTED:vm_no_status', rdteFacts()],
        'MK-3 ABORTED:unclosed' => ['ABORTED:unclosed', rdteMarkers('UNAVAILABLE:unclosed')],
        'MK-3 ABORTED:unclosed_after_boot' => ['ABORTED:unclosed_after_boot', rdteMarkers('UNAVAILABLE:unclosed_after_boot')],
        'F-1 GO with the values' => ['GO', rdteFacts()],
        'FAIL with the values' => ['FAIL:per_table_rows_mismatch', rdteFacts()],
        'F-8 / P-7 GO with a subset owner set is still a GO (equality is recorded, not a GO condition)' => ['GO', rdteFacts(['toc_owners' => 'subset', 'toc_owners_missing' => '1'])],
    ];
});

it('refuses any record whose facts depart from its form, each with its reason (MK-1n, MK-4, MK-5, MK-7, MK-8; F-6)', function (string $decision, string $expected, string $reason, array $over = []) {
    $run = rdtePolicy(rdteRequest($decision, $expected, $over));

    expect($run['out'])->not->toContain('ALLOWED')
        ->and($run['out'])->toContain($reason);
})->with([
    'MK-1n (a) a value instead of a marker' => ['REFUSED:archive_toc', rdteFacts(), 'is not the marker list NOT_REACHED:archive_toc'],
    'MK-1n (b) EXPECTED=none before archive_size' => ['REFUSED:archive_toc', 'none', 'is not the marker list NOT_REACHED:archive_toc'],
    'MK-1n (c) one marker missing' => ['REFUSED:archive_toc', 'toc_listing=NOT_REACHED:archive_toc,owner_set=NOT_REACHED:archive_toc', 'is not the marker list'],
    'MK-1n (d) a marker naming another stage' => ['REFUSED:archive_toc', rdteMarkers('NOT_REACHED:archive_p5'), 'is not the marker list NOT_REACHED:archive_toc'],
    'MK-1n (e) UNAVAILABLE where NOT_REACHED is due' => ['REFUSED:archive_toc', rdteMarkers('UNAVAILABLE:archive_toc'), 'is not the marker list NOT_REACHED:archive_toc'],
    'MK-1n mixed markers' => ['REFUSED:manifest', 'toc_listing=NOT_REACHED:manifest,owner_set=UNAVAILABLE:manifest,data_size=NOT_REACHED:manifest', 'is not the marker list'],
    'MK-2 ABORTED:archive_size with values' => ['ABORTED:archive_size', rdteFacts(), 'is not the marker list UNAVAILABLE:archive_size'],
    'MK-2 ABORTED:archive_size with NOT_REACHED' => ['ABORTED:archive_size', rdteMarkers('NOT_REACHED:archive_size'), 'is not the marker list UNAVAILABLE:archive_size'],
    'MK-2b REFUSED:input_disk with values' => ['REFUSED:input_disk', rdteFacts(), 'is not the marker list UNAVAILABLE:input_disk'],
    'MK-2b ABORTED:vm with a marker' => ['ABORTED:vm', rdteMarkers('UNAVAILABLE:vm'), 'is not the contract-6 value list'],
    'MK-4 GO with a marker' => ['GO', rdteMarkers('UNAVAILABLE:decision'), 'is not the contract-6 value list'],
    'MK-4 FAIL with a marker' => ['FAIL:vm_exit_1', rdteMarkers('NOT_REACHED:decision'), 'is not the contract-6 value list'],
    'MK-4 REFUSED:archive_size with a marker' => ['REFUSED:archive_size', rdteMarkers('UNAVAILABLE:archive_size'), 'is not the contract-6 value list'],
    'MK-4 a marker inside a value list' => ['GO', rdteFacts(['toc_sha256' => 'UNAVAILABLE:decision']), 'is not the contract-6 value list'],
    'MK-5 a missing fact' => ['GO', str_replace(',toc_owners_missing=0', '', rdteFacts()), 'is not the contract-6 value list'],
    'MK-5 a GO with d6_fits=no' => ['GO', rdteFactsNoFit(), 'd6_fits=no where this outcome and stage require d6_fits=yes'],
    'MK-5 REFUSED:archive_size with d6_fits=yes' => ['REFUSED:archive_size', rdteFacts(), 'd6_fits=yes where this outcome and stage require d6_fits=no'],
    'MK-5 a verdict that contradicts the working space' => ['REFUSED:archive_size', rdteFactsNoFit(['d6_fits' => 'yes']), 'd6_fits=yes is not the D6 verdict'],
    'MK-5 a working space that is not the D6 formula' => ['GO', rdteFacts(['d6_working_mib' => '300']), 'd6_working_mib is not the D6 working space'],
    'MK-5 equal with owning roles missing' => ['GO', rdteFacts(['toc_owners_missing' => '2']), 'toc_owners=equal contradicts toc_owners_missing=2'],
    'MK-5 subset with none missing' => ['GO', rdteFacts(['toc_owners' => 'subset']), 'toc_owners=subset contradicts toc_owners_missing=0'],
    'MK-5 superset is no result' => ['GO', rdteFacts(['toc_owners' => 'superset']), 'is not the contract-6 value list'],
    'MK-5 another major pg_restore' => ['GO', rdteFacts(['pg_restore_version' => '17.2']), 'is not the contract-6 value list'],
    'MK-5 a non-zero expected owned count' => ['GO', rdteFacts(['grant_only_owned' => '1']), 'is not the contract-6 value list'],
    'MK-5 facts without the verified archive' => ['REFUSED:archive_size', rdteFactsNoFit(), 'TOC facts without the verified archive', ['DMS_DRILL_EVIDENCE_BACKUP_SHA256' => 'none', 'DMS_DRILL_EVIDENCE_DIGEST_SOURCE' => 'none']],
    'MK-7 a value over the 1024 cap' => ['FAIL:vm_exit_1', rdteFacts(['env' => str_repeat('e', 64).str_repeat('x', 300)]), 'invalid DMS_DRILL_EVIDENCE_EXPECTED', ['DMS_DRILL_EVIDENCE_GUEST_ASSERTED' => str_repeat('a', 700)]],
    'MK-8 a lower-case marker' => ['REFUSED:manifest', rdteMarkers('not_reached:manifest'), 'is not the marker list'],
    'MK-8 an unknown marker word' => ['REFUSED:manifest', rdteMarkers('SKIPPED:manifest'), 'is not the marker list'],
    'MK-8 a marker with an unknown stage' => ['REFUSED:manifest', rdteMarkers('NOT_REACHED:nowhere'), 'is not the marker list'],
    'MK-8 a marker with a space' => ['REFUSED:manifest', rdteMarkers('NOT REACHED:manifest'), 'invalid DMS_DRILL_EVIDENCE_EXPECTED'],
    'E-6 a stage that is never recorded' => ['REFUSED:configuration', rdteMarkers('NOT_REACHED:configuration'), 'has no fact form in evidence contract 6'],
    'E-6 a kind its stage never records' => ['REFUSED:vm', rdteFacts(), 'has no fact form in evidence contract 6'],
    'E-6 an unknown stage' => ['REFUSED:nowhere', rdteMarkers('NOT_REACHED:nowhere'), 'REFUSED:nowhere has no fact form in evidence contract 6'],
    'F-6 facts in a STARTED record' => ['STARTED', rdteMarkers('NOT_REACHED:start'), 'a STARTED record carries an expectation'],
    'E-5 a GO with the contract-5 host-verified list' => ['GO', rdteFacts(), 'HOST_VERIFIED is not the fixed fact list', ['DMS_DRILL_EVIDENCE_HOST_VERIFIED' => 'backup_sha256,archive_custom_format,manifest_signature,manifest_not_revoked,archive_toc,owners,extensions,per_table_counts,catalog_shape,image_sha256,no_nic_by_construction,limits,env_contract,env_compatibility']],
    'E-5 a GO with a contract-5 guest list' => ['GO', rdteFacts(), 'GUEST_ASSERTED is not the fixed key list', ['DMS_DRILL_EVIDENCE_GUEST_ASSERTED' => 'restore=ok,tables=2,per_table_digest='.str_repeat('a', 64).',catalog_shape=1:2:0:2:0:0:1,user_code=0,user_code_executed=0,fidelity=0:2:1:0,vm_ifaces=lo,env='.str_repeat('e', 64)]],
]);

it('signs a GO only when the guest restored the schema owner and default privileges the host modelled (E-3, G-4 at record level)', function (string $replace, string $with, string $reason) {
    $go = rdtePolicy(rdteRequest('GO', rdteFacts(), ['DMS_DRILL_EVIDENCE_GUEST_ASSERTED' => rdteGuest($replace, $with)]));
    $fail = rdtePolicy(rdteRequest('FAIL:fidelity', rdteFacts(), ['DMS_DRILL_EVIDENCE_GUEST_ASSERTED' => rdteGuest($replace, $with)]));

    expect($go['out'])->toContain($reason)->not->toContain('ALLOWED')
        // E-4: the same facts are recorded as a FAIL
        ->and($fail['out'])->toBe('ALLOWED');
})->with([
    'schema owner differs' => ['schema_owner_sha256='.str_repeat('3', 64), 'schema_owner_sha256='.str_repeat('5', 64), 'a GO whose guest schema_owner_sha256 differs'],
    'schema owner not reported' => ['schema_owner_sha256='.str_repeat('3', 64), 'schema_owner_sha256=none', 'a GO whose guest schema_owner_sha256 differs'],
    'default privileges differ' => ['default_acl='.str_repeat('4', 64), 'default_acl='.str_repeat('6', 64), 'a GO whose guest default_acl differs'],
    'default privileges invalid' => ['default_acl='.str_repeat('4', 64), 'default_acl=invalid', 'a GO whose guest default_acl differs'],
    'a DEFAULT_ACL_ONLY role owns an object' => ['defacl_only_owned=0', 'defacl_only_owned=1', 'a GO in which a DEFAULT_ACL_ONLY role owns an object'],
    'a GRANT_ONLY role owns an object' => ['grant_only_owned=0', 'grant_only_owned=2', 'a GO in which a GRANT_ONLY role owns an object'],
]);

/** A signed store: a hand-written contract-5 run (STARTED, GO), then contract-6 runs published by the library. */
function rdteMixedStore(array $c6Requests, bool $c5After = false): array
{
    $dir = sys_get_temp_dir().'/rdte-'.bin2hex(random_bytes(6));
    mkdir("{$dir}/store", 0700, true);
    (new Process(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'drill', '-f', "{$dir}/drill"]))->mustRun();
    file_put_contents("{$dir}/anchor", 'drill-host@dms '.file_get_contents("{$dir}/drill.pub"));
    file_put_contents("{$dir}/head.log", '');
    $prev = 'genesis';
    $seq = 0;
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $c5 = function (string $runId, string $decision, string $exp, string $guest, string $hv) use ($dir, &$prev, &$seq, $now) {
        $seq++;
        $s = sprintf('%06d', $seq);
        $h = str_repeat('a', 64);
        $rec = "DMS_DRILL_EVIDENCE_CONTRACT=5\nDMS_DRILL_EVIDENCE_SEQ={$s}\nDMS_DRILL_EVIDENCE_PREV_SHA256={$prev}\nDMS_DRILL_EVIDENCE_SIGNER=drill-host@dms\n"
            ."DMS_DRILL_EVIDENCE_CALLER=operator\nDMS_DRILL_EVIDENCE_INSTALL=unverified:development\nDMS_DRILL_EVIDENCE_STORE_ID=0123456789abcdef0123456789abcdef\nDMS_DRILL_EVIDENCE_SIGNED_AT={$now}\n"
            ."DMS_DRILL_EVIDENCE_RUN_ID={$runId}\nDMS_DRILL_EVIDENCE_OPERATOR=drillop\nDMS_DRILL_EVIDENCE_DRILL_HOST=".rdteHost()."\nDMS_DRILL_EVIDENCE_STARTED_AT={$now}\nDMS_DRILL_EVIDENCE_COMPLETED_AT={$now}\n"
            ."DMS_DRILL_EVIDENCE_BACKUP_SHA256={$h}\nDMS_DRILL_EVIDENCE_BACKUP_BYTES=4304\nDMS_DRILL_EVIDENCE_DIGEST_SOURCE=expected-sha256\nDMS_DRILL_EVIDENCE_MANIFEST_ID=manifest-0001\n"
            ."DMS_DRILL_EVIDENCE_MANIFEST_SHA256={$h}\nDMS_DRILL_EVIDENCE_IMAGE_SHA256={$h}\nDMS_DRILL_EVIDENCE_LIMITS=vcpu=1,memory_mib=2048,disk_gib=10,minutes=30,tasks=64\n"
            ."DMS_DRILL_EVIDENCE_HOST_VERIFIED={$hv}\nDMS_DRILL_EVIDENCE_EXPECTED={$exp}\nDMS_DRILL_EVIDENCE_GUEST_ASSERTED={$guest}\nDMS_DRILL_EVIDENCE_DECISION={$decision}\n";
        mkdir("{$dir}/store/{$s}", 0700);
        file_put_contents("{$dir}/store/{$s}/record", $rec);
        (new Process(['ssh-keygen', '-q', '-Y', 'sign', '-f', "{$dir}/drill", '-n', 'dms-restore-drill-evidence', "{$dir}/store/{$s}/record"]))->mustRun();
        $prev = hash('sha256', $rec);
        file_put_contents("{$dir}/head.log", "{$s} {$prev}\n", FILE_APPEND);
    };
    $run5 = 'dmsdrill-'.bin2hex(random_bytes(6));
    $c5($run5, 'STARTED', 'none', 'none', 'none');
    $c5($run5, 'GO', 'tables=2,rows=6,per_table_digest='.str_repeat('a', 64).',catalog_shape=1:2:0:2:0:0:1,env_contract='.str_repeat('c', 64).',env='.str_repeat('e', 64),
        'restore=ok,tables=2,per_table_digest='.str_repeat('a', 64).',catalog_shape=1:2:0:2:0:0:1,user_code=0,user_code_executed=0,fidelity=0:2:1:0,vm_ifaces=lo,env='.str_repeat('e', 64),
        'backup_sha256,archive_custom_format,manifest_signature,manifest_not_revoked,archive_toc,owners,extensions,per_table_counts,catalog_shape,image_sha256,no_nic_by_construction,limits,env_contract,env_compatibility');
    $outs = [];
    foreach ($c6Requests as $req) {
        file_put_contents("{$dir}/req", $req);
        $r = rdteSh('dms_evidence_request_parse "$Q" && dms_evidence_publish "$S" "$K" drill-host@dms operator "$H" "$A" unverified:development 0123456789abcdef0123456789abcdef',
            ['Q' => "{$dir}/req", 'S' => "{$dir}/store", 'K' => "{$dir}/drill", 'H' => "{$dir}/head.log", 'A' => "{$dir}/anchor"]);
        $outs[] = $r['out'];
        $seq++;
        $prev = hash_file('sha256', sprintf('%s/store/%06d/record', $dir, $seq));
    }
    if ($c5After) {
        $run = 'dmsdrill-'.bin2hex(random_bytes(6));
        $c5($run, 'STARTED', 'none', 'none', 'none');
    }

    return [$dir, $outs];
}

function rdteRunPair(string $decision, string $expected, array $over = []): array
{
    $run = 'dmsdrill-'.bin2hex(random_bytes(6));
    $start = gmdate('Y-m-d\TH:i:s\Z');

    return [
        rdteRequest('STARTED', 'none', array_merge(['DMS_DRILL_EVIDENCE_RUN_ID' => $run, 'DMS_DRILL_EVIDENCE_STARTED_AT' => $start, 'DMS_DRILL_EVIDENCE_COMPLETED_AT' => $start], $over)),
        rdteRequest($decision, $expected, array_merge(['DMS_DRILL_EVIDENCE_RUN_ID' => $run, 'DMS_DRILL_EVIDENCE_STARTED_AT' => $start], $over)),
    ];
}

it('extends a contract-5 store: old records verify by their own contract, new ones are written as contract 6 (E-1, F-9, MK-6, AC-34)', function () {
    [$dir, $outs] = rdteMixedStore(array_merge(rdteRunPair('GO', rdteFacts()), rdteRunPair('REFUSED:archive_toc', rdteMarkers('NOT_REACHED:archive_toc'))));
    $verify = rdteSh('dms_evidence_verify_store "$S" "$A" "$H"', ['S' => "{$dir}/store", 'A' => "{$dir}/anchor", 'H' => "{$dir}/head.log"]);
    $contracts = array_map(fn (int $i): string => (string) preg_replace('/^.*?DMS_DRILL_EVIDENCE_CONTRACT=(\d).*$/s', '$1', (string) file_get_contents(sprintf('%s/store/%06d/record', $dir, $i))), range(1, 6));
    (new Process(['rm', '-rf', '--', $dir]))->run();

    foreach ($outs as $o) {
        expect($o)->toStartWith('RECORD ');
    }
    expect($verify['exit'])->toBe(0, $verify['out'])
        ->and($verify['out'])->toStartWith('VERIFIED 6 head=')
        ->and($contracts)->toBe(['5', '5', '6', '6', '6', '6']);
});

it('refuses a contract-5 record after a contract-6 record, and a contract-6 record that departs from its form, at verification (F-6, MK-1n)', function () {
    [$dir] = rdteMixedStore(rdteRunPair('GO', rdteFacts()), true);
    $down = rdteSh('dms_evidence_verify_store "$S" "$A" "$H"', ['S' => "{$dir}/store", 'A' => "{$dir}/anchor", 'H' => "{$dir}/head.log"]);
    (new Process(['rm', '-rf', '--', $dir]))->run();

    // A contract-6 GO record re-signed with a marker in place of a fact: the signature verifies, the policy does not.
    [$dir2] = rdteMixedStore(rdteRunPair('GO', rdteFacts()));
    $rec = "{$dir2}/store/000004/record";
    file_put_contents($rec, (string) preg_replace('/^DMS_DRILL_EVIDENCE_EXPECTED=.*$/m', 'DMS_DRILL_EVIDENCE_EXPECTED='.rdteMarkers('UNAVAILABLE:decision'), (string) file_get_contents($rec)));
    unlink("{$rec}.sig");
    (new Process(['ssh-keygen', '-q', '-Y', 'sign', '-f', "{$dir2}/drill", '-n', 'dms-restore-drill-evidence', $rec]))->mustRun();
    $lines = file("{$dir2}/head.log", FILE_IGNORE_NEW_LINES);
    $lines[3] = '000004 '.hash_file('sha256', $rec);
    file_put_contents("{$dir2}/head.log", implode("\n", $lines)."\n");
    $marker = rdteSh('dms_evidence_verify_store "$S" "$A" "$H"', ['S' => "{$dir2}/store", 'A' => "{$dir2}/anchor", 'H' => "{$dir2}/head.log"]);
    (new Process(['rm', '-rf', '--', $dir2]))->run();

    expect($down['exit'])->toBe(1)->and($down['out'])->toContain('000005: a contract-5 record after a contract-6 record')
        ->and($marker['exit'])->toBe(1)->and($marker['out'])->toContain('000004: EXPECTED is not the contract-6 value list');
});

it('keeps two records of one archive under different pg_restore versions without reporting a mismatch (F-12, K-17; record level)', function () {
    $same = rdteFacts();
    $other = rdteFacts(['toc_sha256' => str_repeat('9', 64), 'pg_restore_version' => '16.16']);
    [$dir, $outs] = rdteMixedStore(array_merge(rdteRunPair('GO', $same), rdteRunPair('GO', $same), rdteRunPair('GO', $other)));
    $verify = rdteSh('dms_evidence_verify_store "$S" "$A" "$H"', ['S' => "{$dir}/store", 'A' => "{$dir}/anchor", 'H' => "{$dir}/head.log"]);
    $custody = rdteSh('for n in 000004 000006 000008; do dms_evidence_custody_facts "$S/$n/record"; done', ['S' => "{$dir}/store"]);
    (new Process(['rm', '-rf', '--', $dir]))->run();
    $l = explode("\n", $custody['out']);

    expect($verify['out'])->toStartWith('VERIFIED 8 ')
        ->and($l)->toHaveCount(3)
        ->and($l[0])->toContain('toc_listing='.str_repeat('1', 64).' pg_restore_version=16.15')
        ->and($l[1])->toContain('toc_listing='.str_repeat('1', 64).' pg_restore_version=16.15')
        ->and($l[2])->toContain('toc_listing='.str_repeat('9', 64).' pg_restore_version=16.16')
        ->and($custody['out'])->not->toContain('mismatch');
});

it('writes the RSM custody line: the facts as signed or their markers; a marker or a subset never counts (F-3, MK-10, AC-37)', function () {
    [$dir] = rdteMixedStore(array_merge(
        rdteRunPair('GO', rdteFacts()),
        rdteRunPair('FAIL:vm_exit_1', rdteFacts(['toc_owners' => 'subset', 'toc_owners_missing' => '1'])),
        rdteRunPair('REFUSED:archive_size', rdteFactsNoFit()),
        rdteRunPair('REFUSED:archive_toc', rdteMarkers('NOT_REACHED:archive_toc')),
        rdteRunPair('ABORTED:input_disk', rdteMarkers('UNAVAILABLE:input_disk')),
    ));
    $run = rdteSh('for n in 000002 000004 000006 000008 000010 000012; do dms_evidence_custody_facts "$S/$n/record"; done; dms_evidence_custody_facts -; dms_evidence_custody_facts "$S/000003/record"', ['S' => "{$dir}/store"]);
    (new Process(['rm', '-rf', '--', $dir]))->run();
    $l = explode("\n", $run['out']);

    expect($l[0])->toMatch('/^custody seq=000002 run=dmsdrill-[0-9a-f]{12} decision=GO contract=5 toc_facts=absent_before_contract_6 rsm_fields=no counts=no$/')
        ->and($l[1])->toMatch('/^custody seq=000004 run=dmsdrill-[0-9a-f]{12} decision=GO toc_listing=1{64} pg_restore_version=16\.15 owner_set=equal toc_owners_sha256=2{64} toc_owners_missing=0 data_size=64 d6_working_mib=256 d6_fits=yes rsm_fields=yes counts=yes$/')
        ->and($l[2])->toEndWith('decision=FAIL:vm_exit_1 toc_listing='.str_repeat('1', 64).' pg_restore_version=16.15 owner_set=subset toc_owners_sha256='.str_repeat('2', 64).' toc_owners_missing=1 data_size=64 d6_working_mib=256 d6_fits=yes rsm_fields=yes counts=no')
        ->and($l[3])->toEndWith('decision=REFUSED:archive_size toc_listing='.str_repeat('1', 64).' pg_restore_version=16.15 owner_set=equal toc_owners_sha256='.str_repeat('2', 64).' toc_owners_missing=0 data_size=210000000 d6_working_mib=1057 d6_fits=no rsm_fields=no counts=yes')
        ->and($l[4])->toEndWith('decision=REFUSED:archive_toc toc_listing=NOT_REACHED:archive_toc owner_set=NOT_REACHED:archive_toc data_size=NOT_REACHED:archive_toc rsm_fields=no counts=no')
        ->and($l[5])->toEndWith('decision=ABORTED:input_disk toc_listing=UNAVAILABLE:input_disk owner_set=UNAVAILABLE:input_disk data_size=UNAVAILABLE:input_disk rsm_fields=no counts=no')
        ->and($l[6])->toBe('custody signed_record=NOT_REACHED toc_listing=NOT_REACHED owner_set=NOT_REACHED data_size=NOT_REACHED rsm_fields=no counts=no')
        ->and($l[7])->toBe('custody: a STARTED record is not an outcome')
        // CG-11 / AC-39: no role name is ever in a record or a custody line, only digests and counts
        ->and($run['out'])->not->toMatch('/app_runtime|dms_owner|fixture_su|app_reader/');
});

it('keeps the record within its limits and writes contract 6 from the signer (IF-22, IF-37; 8 KiB record cap unchanged)', function () {
    $code = (string) file_get_contents(base_path('scripts/lib/restore-evidence.sh'));
    $signer = (string) file_get_contents(base_path('scripts/restore-drill-evidence-signer.sh'));
    $longest = strlen(rdteFacts(['tables' => '999999999', 'rows' => str_repeat('9', 15), 'catalog_shape' => implode(':', array_fill(0, 7, '999999999')), 'toc_owners' => 'subset', 'toc_owners_missing' => '999', 'data_bytes' => str_repeat('9', 15), 'd6_working_mib' => str_repeat('9', 15)]));

    expect($longest)->toBeLessThanOrEqual(1024)
        ->and($code)->toContain('DMS_DRILL_EVIDENCE_CONTRACT_CURRENT=6')
        ->and($code)->toContain('DMS_DRILL_EVIDENCE_MAX_BYTES=8192')
        ->and($code)->toContain('DMS_DRILL_EVIDENCE_EXPECTED | DMS_DRILL_EVIDENCE_GUEST_ASSERTED) [[ "$v" =~ ^[A-Za-z0-9_.:,=-]{1,1024}$ ]]')
        ->and($signer)->toContain('DMS_EVIDENCE_REQUEST[DMS_DRILL_EVIDENCE_EXPECTED]="$(dms_evidence_marker_list "$CLOSE_FORM")"');
});

it('refuses a tampered staged copy at backup_integrity, and its record may carry no TOC fact (F-7; 67b §5 rows 1 and 5)', function () {
    $clean = base_path('tests/Fixtures/restore-drill/clean.dump');
    $copy = tempArtifactFile('rdte-f7-');
    $bytes = (string) file_get_contents($clean);
    $bytes[strlen($bytes) - 2] = $bytes[strlen($bytes) - 2] === 'X' ? 'Y' : 'X';
    file_put_contents($copy, $bytes);
    $verify = new Process(['bash', '-c', '. "$LIB/restore-archive.sh"; dms_archive_verify_copy "$F" "$H"'], null, [
        'LIB' => base_path('scripts/lib'), 'PATH' => getenv('PATH'), 'F' => $copy, 'H' => hash_file('sha256', $clean),
    ]);
    $verify->run();

    expect(hash_file('sha256', $copy))->not->toBe(hash_file('sha256', $clean))
        ->and($verify->getExitCode())->toBe(1)
        ->and($verify->getOutput())->toContain('DIGEST MISMATCH')
        // The stage map: a refusal at backup_integrity carries the three markers, never the values.
        ->and(rdteSh('dms_evidence_fact_form REFUSED:backup_integrity')['out'])->toBe('NOT_REACHED:backup_integrity')
        ->and(rdtePolicy(rdteRequest('REFUSED:backup_integrity', rdteMarkers('NOT_REACHED:backup_integrity')))['out'])->toBe('ALLOWED')
        ->and(rdtePolicy(rdteRequest('REFUSED:backup_integrity', rdteFacts()))['out'])->toContain('is not the marker list NOT_REACHED:backup_integrity')
        ->and(rdtePolicy(rdteRequest('REFUSED:backup_integrity', rdteFactsNoFit()))['out'])->toContain('is not the marker list NOT_REACHED:backup_integrity');
});
