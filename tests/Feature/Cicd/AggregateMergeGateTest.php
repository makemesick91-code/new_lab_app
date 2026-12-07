<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

/**
 * OD-MG-AGG-1 - the aggregate "NSF Merge Gate" verdict. Fails closed.
 */
function amgNeeds(array $over = [], array $outs = []): array
{
    $base = [
        'classify' => ['result' => 'success', 'outputs' => array_merge([
            'run_critical_tests' => 'true', 'run_inventory_tests' => 'false',
            'run_lab_tests' => 'false', 'run_ui_tests' => 'false', 'run_permission_tests' => 'false',
        ], $outs)],
        'quality_gate' => ['result' => 'success'],
        'critical_test_gate' => ['result' => 'success'],
        'critical_test_gate_self_hosted' => ['result' => 'skipped'],
        'selective_module_gate' => ['result' => 'skipped'],
        'release_safety_gate' => ['result' => 'success'],
        'nsf10_release_evidence_gate' => ['result' => 'success'],
        'full_suite_gate' => ['result' => 'skipped'],
        'android_clinic_app_gate' => ['result' => 'success'],
    ];
    foreach ($over as $job => $r) {
        if ($r === null) {
            unset($base[$job]);
        } else {
            $base[$job]['result'] = $r;
        }
    }

    return $base;
}

function amgRun(string $payload): array
{
    $p = proc_open(['bash', base_path('scripts/ci/aggregate-merge-gate.sh')], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fwrite($pipes[0], $payload);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($p), $out];
}

it('passes the valid hosted and self-hosted shapes', function () {
    expect(amgRun(json_encode(amgNeeds()))[0])->toBe(0);
    $sh = amgNeeds(['critical_test_gate' => 'skipped', 'critical_test_gate_self_hosted' => 'success']);
    expect(amgRun(json_encode($sh))[0])->toBe(0);
});

it('passes a selective skip only when the classifier did not require it', function () {
    expect(amgRun(json_encode(amgNeeds(['selective_module_gate' => 'skipped'], ['run_critical_tests' => 'false', 'run_lab_tests' => 'true'])))[0])->toBe(0);
    expect(amgRun(json_encode(amgNeeds(['selective_module_gate' => 'success'], ['run_lab_tests' => 'true'])))[0])->toBe(0);
    expect(amgRun(json_encode(amgNeeds(['selective_module_gate' => 'skipped'], ['run_lab_tests' => 'true'])))[0])->toBe(1);
});

it('fails when both or neither critical variant ran', function () {
    expect(amgRun(json_encode(amgNeeds(['critical_test_gate_self_hosted' => 'success'])))[0])->toBe(1);
    expect(amgRun(json_encode(amgNeeds(['critical_test_gate' => 'skipped'])))[0])->toBe(1);
});

it('fails on failure, cancelled, skipped-required or unknown results', function (string $job, string $r) {
    expect(amgRun(json_encode(amgNeeds([$job => $r])))[0])->toBe(1);
})->with([
    ['quality_gate', 'failure'], ['quality_gate', 'cancelled'], ['quality_gate', 'skipped'],
    ['release_safety_gate', 'skipped'], ['nsf10_release_evidence_gate', 'failure'],
    ['android_clinic_app_gate', 'cancelled'], ['classify', 'failure'],
    ['full_suite_gate', 'failure'], ['selective_module_gate', 'cancelled'],
    ['quality_gate', 'weird'],
]);

it('fails when any needed job is missing', function (string $job) {
    expect(amgRun(json_encode(amgNeeds([$job => null])))[0])->toBe(1);
})->with(['quality_gate', 'critical_test_gate', 'critical_test_gate_self_hosted', 'selective_module_gate', 'release_safety_gate', 'nsf10_release_evidence_gate', 'full_suite_gate', 'android_clinic_app_gate', 'classify']);

it('fails on malformed, empty or non-object input', function (string $payload) {
    expect(amgRun($payload)[0])->toBe(1);
})->with(['', '{', 'null', '[]', '{}', '"x"', '123']);

it('fails a selective skip when classifier outputs are absent', function () {
    $n = amgNeeds();
    unset($n['classify']['outputs']);
    expect(amgRun(json_encode($n))[0])->toBe(1);
});

it('wires the workflow job exactly', function () {
    $wf = Yaml::parse(file_get_contents(base_path('.github/workflows/foundation-evidence-gates.yml')));
    $job = $wf['jobs']['nsf_merge_gate'] ?? null;
    expect($job)->not->toBeNull()
        ->and($job['name'])->toBe('NSF Merge Gate')
        ->and($job['if'])->toBe('always()');
    $required = ['classify', 'quality_gate', 'critical_test_gate', 'critical_test_gate_self_hosted', 'selective_module_gate', 'release_safety_gate', 'nsf10_release_evidence_gate', 'full_suite_gate', 'android_clinic_app_gate'];
    expect($job['needs'])->toEqualCanonicalizing($required);
    foreach ($required as $id) {
        expect($wf['jobs'])->toHaveKey($id);
    }
    expect(json_encode($job['steps']))->toContain('aggregate-merge-gate.sh')->not->toContain('artisan')->not->toContain('composer');
    expect($job['timeout-minutes'])->toBeLessThanOrEqual(5);
});

it('fails a selective skip when classifier outputs are blank or non-canonical', function (array $outs) {
    $n = amgNeeds();
    $n['classify']['outputs'] = $outs;
    expect(amgRun(json_encode($n))[0])->toBe(1);
})->with([
    'empty dict' => [[]],
    'uppercase' => [['run_critical_tests' => 'TRUE', 'run_inventory_tests' => 'false', 'run_lab_tests' => 'false', 'run_ui_tests' => 'false', 'run_permission_tests' => 'false']],
    'blank value' => [['run_critical_tests' => 'true', 'run_inventory_tests' => '', 'run_lab_tests' => 'false', 'run_ui_tests' => 'false', 'run_permission_tests' => 'false']],
    'missing key' => [['run_critical_tests' => 'true', 'run_inventory_tests' => 'false', 'run_lab_tests' => 'false', 'run_ui_tests' => 'false']],
]);

it('fails a skipped full suite when the classifier authorised it', function () {
    expect(amgRun(json_encode(amgNeeds([], ['full_suite_authorized' => 'true'])))[0])->toBe(1);
    expect(amgRun(json_encode(amgNeeds(['full_suite_gate' => 'success'], ['full_suite_authorized' => 'true'])))[0])->toBe(0);
    expect(amgRun(json_encode(amgNeeds([], ['full_suite_authorized' => 'false'])))[0])->toBe(0);
});

it('checks out without persisting credentials', function () {
    $wf = Yaml::parse(file_get_contents(base_path('.github/workflows/foundation-evidence-gates.yml')));
    $co = collect($wf['jobs']['nsf_merge_gate']['steps'])->first(fn ($s) => str_starts_with($s['uses'] ?? '', 'actions/checkout'));
    expect($co['with']['persist-credentials'])->toBeFalse();
});

it('is the only job or workflow declaring the name NSF Merge Gate', function () {
    $hits = [];
    foreach (glob(base_path('.github/workflows/*.y*ml')) as $f) {
        $y = Yaml::parse(file_get_contents($f));
        foreach (($y['jobs'] ?? []) as $id => $job) {
            if (($job['name'] ?? null) === 'NSF Merge Gate') {
                $hits[] = basename($f).':'.$id;
            }
        }
    }
    expect($hits)->toBe(['foundation-evidence-gates.yml:nsf_merge_gate']);
});

it('pins the judge script content', function () {
    expect(hash_file('sha256', base_path('scripts/ci/aggregate-merge-gate.sh')))
        ->toBe('2f5769cd8ce3e708db50064d8e651efa9b47d1d5e99f9d5f4d9f7968ba189dad');
});
