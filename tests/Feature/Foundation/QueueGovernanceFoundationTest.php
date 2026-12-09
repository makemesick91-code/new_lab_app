<?php

use App\Services\Foundation\FeatureFlagService;
use App\Services\Foundation\QueueGovernanceService;
use Illuminate\Support\Facades\Artisan;

uses()->group('Foundation', 'QueueGovernance', 'Queue1');

it('queue_governance config exists with QUEUE-1 metadata', function () {
    $config = config('queue_governance');

    expect($config)->toBeArray()
        ->and($config['metadata']['sprint'])->toBe('QUEUE-1')
        ->and($config['metadata']['status'])->toBe('implemented');
});

it('foundation queue governance check returns GO', function () {
    $exit = Artisan::call('foundation:queue-governance-check');
    $output = Artisan::output();

    expect($exit)->toBe(0)
        ->and($output)->toContain('Decision: GO');
});

it('json output includes queue runtime idempotency and outbox status', function () {
    Artisan::call('foundation:queue-governance-check', ['--json' => true]);
    $report = json_decode(Artisan::output(), true);

    expect($report['summary']['decision'])->toBe('GO')
        ->and($report)->toHaveKeys(['queue_runtime', 'idempotency', 'outbox', 'global_rules']);
});

it('long running worker is disabled by default', function () {
    expect(config('queue_governance.queue_runtime.long_running_worker_enabled'))->toBeFalse();

    $report = app(QueueGovernanceService::class)->collect();
    expect($report['long_running_worker_enabled'])->toBeFalse();
});

it('redis sqs and external broker runtime are not enabled for queue-1', function () {
    $denied = config('queue_governance.queue_runtime.denied_for_queue_1');

    expect($denied)->toContain('redis production runtime', 'sqs production runtime', 'external broker production runtime');

    $allowed = config('queue_governance.queue_runtime.allowed_connections_readiness');
    expect($allowed)->toBe(['sync', 'database']);
});

it('queue feature flags exist and risky flags default off', function () {
    $flags = app(FeatureFlagService::class);
    $governance = $flags->validateGovernance();

    expect($flags->metadata('foundation.queue.outbox_readiness')['default'])->toBeFalse()
        ->and($flags->metadata('foundation.queue.idempotency_required')['default'])->toBeFalse()
        ->and($flags->metadata('foundation.queue.worker_readiness')['default'])->toBeFalse()
        ->and($flags->metadata('foundation.queue.external_dispatch_enabled')['default'])->toBeFalse()
        ->and($governance['summary']['decision'])->toBe('GO');
});

it('worker probe never starts a long running worker and stays non-blocking', function () {
    Artisan::call('foundation:queue-governance-check', ['--include-worker-probe' => true, '--json' => true]);
    $report = json_decode(Artisan::output(), true);

    expect($report['worker_probe_requested'])->toBeTrue()
        ->and($report['summary']['decision'])->toBeIn(['GO', 'WATCH']);
});

it('queue governance json output does not expose secrets', function () {
    putenv('DB_PASSWORD=super-secret-test-value');

    Artisan::call('foundation:queue-governance-check', ['--json' => true]);
    $json = Artisan::output();

    expect($json)->not->toContain('super-secret-test-value');
});

/*
 * OD-QUEUE-LONG-RUNNING-WORKER-KEY-1 (Option C) — QUEUE-GOV-HOST-WORKER-SANCTION.
 * The host worker sanction is a fail-closed governance record; the unchanged
 * QUEUE-GOV-NO-LONG-RUNNING-WORKER check keeps the application/deploy posture.
 */
function hostWorkerSanctionCheck(array $report): ?array
{
    foreach ($report['checks'] as $check) {
        if ($check['check_id'] === 'QUEUE-GOV-HOST-WORKER-SANCTION') {
            return $check;
        }
    }

    return null;
}

function sanctionReport(array $override = [], bool $replace = false): array
{
    $base = config('queue_governance.queue_runtime.host_worker_sanction');
    config(['queue_governance.queue_runtime.host_worker_sanction' => $replace ? $override : array_merge($base, $override)]);

    return app(QueueGovernanceService::class)->collect();
}

it('records the owner-sanctioned host worker as governance data only', function () {
    expect(config('queue_governance.queue_runtime.host_worker_sanction'))->toBe([
        'status' => 'owner_sanctioned',
        'decision_ref' => 'OD-PROD-QUEUE-WORKER-1',
        'unit_file' => 'deploy/systemd/daengtisiams-queue-worker.service',
        'restart_after_deploy' => 'manual_owner_step',
    ])
        ->and(config('queue_governance.queue_runtime.long_running_worker_enabled'))->toBeFalse()
        ->and(config('queue_governance.queue_runtime.host_worker_sanction.unit_file'))
        ->toBe(config('queue_governance.ent5_retry_failed_job.producer_consumer_contract.worker_unit_file'));
});

it('passes a complete owner-sanctioned host worker record and keeps the decision GO', function () {
    $report = app(QueueGovernanceService::class)->collect();
    $check = hostWorkerSanctionCheck($report);

    expect($check['status'])->toBe('passed')
        ->and($check['message'])->toContain('OD-PROD-QUEUE-WORKER-1')
        ->and($report['host_worker_sanction'])->toMatchArray([
            'status' => 'owner_sanctioned',
            'decision_ref' => 'OD-PROD-QUEUE-WORKER-1',
            'active' => true,
        ])
        ->and($report['summary']['decision'])->toBe('GO');
});

it('passes status none as not sanctioned and reports the sanction inactive', function () {
    $report = sanctionReport(['status' => 'none'], replace: true);

    expect(hostWorkerSanctionCheck($report)['status'])->toBe('passed')
        ->and($report['host_worker_sanction']['active'])->toBeFalse()
        ->and($report['summary']['decision'])->toBe('GO');
});

it('fails an absent sanction block and reports it active', function () {
    $runtime = config('queue_governance.queue_runtime');
    unset($runtime['host_worker_sanction']);
    config(['queue_governance.queue_runtime' => $runtime]);

    $report = app(QueueGovernanceService::class)->collect();

    expect(hostWorkerSanctionCheck($report)['status'])->toBe('failed')
        ->and(hostWorkerSanctionCheck($report)['message'])->toContain('host_worker_sanction is missing')
        ->and($report['host_worker_sanction']['status'])->toBeNull()
        ->and($report['host_worker_sanction']['active'])->toBeTrue()
        ->and($report['summary']['decision'])->toBe('FAIL');
});

it('fails a decision_ref that is not an owner decision reference', function (string $ref) {
    $check = hostWorkerSanctionCheck(sanctionReport(['decision_ref' => $ref]));

    expect($check['status'])->toBe('failed')
        ->and($check['message'])->toContain('owner decision reference');
})->with([
    ['x'],
    ['OD-'],
    ['od-prod-queue-worker-1'],
    ['OD-PROD QUEUE'],
    [' OD-PROD-QUEUE-WORKER-1'],
    ['OD-PROD-QUEUE-WORKER-1 '],
    ["OD-PROD-QUEUE-WORKER-1\n"],
    ['PROD-QUEUE-WORKER-1'],
    ['OD_PROD_QUEUE_WORKER_1'],
    ['OD-PROD-QUEUE-WORKER-1; drop'],
]);

it('accepts a well-formed owner decision reference', function () {
    expect(hostWorkerSanctionCheck(sanctionReport(['decision_ref' => 'OD-A1-B2']))['status'])->toBe('passed');
});

it('fails an owner-sanctioned record with no decision_ref', function (mixed $ref) {
    $report = sanctionReport(['decision_ref' => $ref]);

    expect(hostWorkerSanctionCheck($report)['status'])->toBe('failed')
        ->and(hostWorkerSanctionCheck($report)['message'])->toContain('decision_ref is missing')
        ->and($report['summary']['decision'])->toBe('FAIL');
})->with([[null], [''], ['   '], [['OD-PROD-QUEUE-WORKER-1']]]);

it('fails an unknown or missing sanction status', function (mixed $status) {
    $report = sanctionReport(['status' => $status]);

    expect(hostWorkerSanctionCheck($report)['status'])->toBe('failed')
        ->and($report['host_worker_sanction']['active'])->toBeTrue()
        ->and($report['summary']['decision'])->toBe('FAIL');
})->with([['sanctioned'], ['OWNER_SANCTIONED'], [''], [null], [true]]);

it('fails a sanction block that is not an array', function () {
    config(['queue_governance.queue_runtime.host_worker_sanction' => 'owner_sanctioned']);
    $report = app(QueueGovernanceService::class)->collect();

    expect(hostWorkerSanctionCheck($report)['status'])->toBe('failed')
        ->and($report['host_worker_sanction']['active'])->toBeTrue()
        ->and($report['summary']['decision'])->toBe('FAIL');
});

it('fails when the deploy would start a worker', function () {
    config(['queue_governance.ent5_retry_failed_job.worker.started_by_deploy' => true]);
    $report = app(QueueGovernanceService::class)->collect();

    expect(hostWorkerSanctionCheck($report)['status'])->toBe('failed')
        ->and(hostWorkerSanctionCheck($report)['message'])->toContain('never start a worker');
});

it('fails when the started-by-deploy rule is missing', function () {
    $ent5 = config('queue_governance.ent5_retry_failed_job');
    unset($ent5['worker']['started_by_deploy']);
    config(['queue_governance.ent5_retry_failed_job' => $ent5]);

    expect(hostWorkerSanctionCheck(app(QueueGovernanceService::class)->collect())['status'])->toBe('failed');
});

it('fails when the global no-worker-started-by-deploy rule is off', function () {
    config(['queue_governance.global_rules.no_long_running_worker_started_by_deploy' => false]);

    expect(hostWorkerSanctionCheck(app(QueueGovernanceService::class)->collect())['status'])->toBe('failed');
});

it('fails when external outbox dispatch is enabled', function (string $key) {
    config([$key => true]);
    $report = app(QueueGovernanceService::class)->collect();

    expect(hostWorkerSanctionCheck($report)['status'])->toBe('failed')
        ->and(hostWorkerSanctionCheck($report)['message'])->toContain('external outbox dispatch');
})->with([
    ['queue_governance.outbox.external_dispatch_enabled'],
    ['queue_governance.ent6_idempotency_outbox.external_dispatch_enabled'],
]);

it('fails when the external dispatch feature flag is on', function () {
    $flags = config('feature_flags.flags');
    $flags['foundation.queue.external_dispatch_enabled']['default'] = true;
    $flags['foundation.queue.external_dispatch_enabled']['env_value'] = 'true';
    config(['feature_flags.flags' => $flags]);

    expect(hostWorkerSanctionCheck(app(QueueGovernanceService::class)->collect())['status'])->toBe('failed');
});

it('fails when restart after deploy is not a manual owner step', function (mixed $value) {
    expect(hostWorkerSanctionCheck(sanctionReport(['restart_after_deploy' => $value]))['status'])->toBe('failed');
})->with([['automatic'], ['deploy'], [null]]);

it('fails when the unit file is not the tracked repository unit', function (mixed $unit) {
    expect(hostWorkerSanctionCheck(sanctionReport(['unit_file' => $unit]))['status'])->toBe('failed');
})->with([
    [null],
    [''],
    ['/etc/systemd/system/daengtisiams-queue-worker.service'],
    ['deploy/systemd/../systemd/daengtisiams-queue-worker.service'],
    ['deploy/systemd/some-other-worker.service'],
]);

it('fails when the declared unit file is not present in the repository', function () {
    $missing = 'deploy/systemd/does-not-exist-queue-worker.service';
    config(['queue_governance.ent5_retry_failed_job.producer_consumer_contract.worker_unit_file' => $missing]);

    $check = hostWorkerSanctionCheck(sanctionReport(['unit_file' => $missing]));

    expect($check['status'])->toBe('failed')
        ->and($check['message'])->toContain('not tracked');
});

it('keeps QUEUE-GOV-NO-LONG-RUNNING-WORKER independent of the sanction', function () {
    config(['queue_governance.queue_runtime.long_running_worker_enabled' => true]);
    $report = app(QueueGovernanceService::class)->collect();
    $noWorker = collect($report['checks'])->firstWhere('check_id', 'QUEUE-GOV-NO-LONG-RUNNING-WORKER');

    expect($noWorker['status'])->toBe('failed')
        ->and(hostWorkerSanctionCheck($report)['status'])->toBe('passed')
        ->and($report['summary']['decision'])->toBe('FAIL');
});

it('records no host identifiers in the sanction block', function () {
    $encoded = json_encode(config('queue_governance.queue_runtime.host_worker_sanction'));

    expect($encoded)->not->toMatch('/\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}/')
        ->and(array_keys(config('queue_governance.queue_runtime.host_worker_sanction')))
        ->toBe(['status', 'decision_ref', 'unit_file', 'restart_after_deploy']);
});

it('queue governance command prints the host worker sanction', function () {
    $exit = Artisan::call('foundation:queue-governance-check');
    $output = Artisan::output();

    expect($exit)->toBe(0)
        ->and($output)->toContain('Host worker sanction: owner_sanctioned (OD-PROD-QUEUE-WORKER-1)')
        ->and($output)->toContain('Decision: GO');
});

/*
 * The unit-file rules are layered, so a weaker rule can hide behind a stronger
 * one. These cases isolate each layer (the declared contract unit is moved to
 * agree with the bad value, so only the rule under test can refuse it) and pin
 * the specific refusal reason.
 */
it('refuses a missing unit file for that reason', function (mixed $unit) {
    config(['queue_governance.ent5_retry_failed_job.producer_consumer_contract.worker_unit_file' => $unit]);

    expect(hostWorkerSanctionCheck(sanctionReport(['unit_file' => $unit]))['message'])->toContain('unit_file is missing');
})->with([[null], ['']]);

it('refuses a non repository-relative unit file even when it exists and matches the contract', function (string $unit) {
    $unit = $unit === 'ABSOLUTE' ? base_path('deploy/systemd/daengtisiams-queue-worker.service') : $unit;
    config(['queue_governance.ent5_retry_failed_job.producer_consumer_contract.worker_unit_file' => $unit]);

    $check = hostWorkerSanctionCheck(sanctionReport(['unit_file' => $unit]));

    expect($check['status'])->toBe('failed')
        ->and($check['message'])->toContain('repository-relative');
})->with([
    ['ABSOLUTE'],
    ['deploy/systemd/../systemd/daengtisiams-queue-worker.service'],
]);

it('refuses a tracked unit that is not the producer/consumer contract unit', function () {
    $other = 'deploy/systemd/daengtisiams-db-backup.service';
    expect(is_file(base_path($other)))->toBeTrue();

    $check = hostWorkerSanctionCheck(sanctionReport(['unit_file' => $other]));

    expect($check['status'])->toBe('failed')
        ->and($check['message'])->toContain('ENT-5 producer/consumer contract');
});
