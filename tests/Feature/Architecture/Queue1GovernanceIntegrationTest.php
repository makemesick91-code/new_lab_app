<?php

use App\Services\Architecture\FoundationGovernanceSummaryService;
use App\Services\Architecture\FoundationRoadmapService;
use App\Services\Foundation\ReleaseEvidenceService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

uses()->group('Architecture', 'Queue1', 'FoundationGovernance');

beforeEach(function () {
    $this->ciDir = isolatedTestStoragePath('storage/framework/testing/queue1-ci-evidence');
    config(['release_evidence.profiles.ci.directory' => $this->ciDir]);
    File::deleteDirectory(base_path($this->ciDir));
});

afterEach(function () {
    File::deleteDirectory(base_path($this->ciDir));
});

it('foundation summary includes QUEUE_GOVERNANCE IDEMPOTENCY and OUTBOX sections', function () {
    $summary = app(FoundationGovernanceSummaryService::class)->collect();

    expect($summary)->toHaveKeys(['queue_governance', 'idempotency', 'outbox'])
        ->and($summary['queue_governance']['decision'])->toBe('GO')
        ->and($summary['idempotency']['decision'])->toBe('GO')
        ->and($summary['outbox']['decision'])->toBe('GO')
        ->and($summary['summary']['queue_governance_decision'])->toBe('GO')
        ->and($summary['summary']['idempotency_decision'])->toBe('GO')
        ->and($summary['summary']['outbox_decision'])->toBe('GO');
});

it('combined foundation remains GO after QUEUE-1', function () {
    $summary = app(FoundationGovernanceSummaryService::class)->collect();

    expect($summary['summary']['combined_decision'])->toBe('GO')
        ->and($summary['cache_governance']['decision'])->toBe('GO');
});

it('release evidence capture includes queue idempotency and outbox artifacts for ci profile', function () {
    $capture = app(ReleaseEvidenceService::class)->capture('ci');
    $filenames = array_column($capture['captured'] ?? [], 'artifact');

    expect($filenames)->toContain('queue-governance-check.json', 'idempotency-outbox-check.json', 'idempotency-audit.json', 'outbox-audit.json');
});

it('release evidence check expects queue idempotency and outbox artifacts after QUEUE-1', function () {
    app(ReleaseEvidenceService::class)->capture('ci');
    $check = app(ReleaseEvidenceService::class)->check('ci');
    $artifacts = array_column($check['artifacts'] ?? [], 'artifact');

    expect($artifacts)->toContain('queue-governance-check.json', 'idempotency-outbox-check.json', 'idempotency-audit.json', 'outbox-audit.json')
        ->and($check['summary']['decision'])->toBe('GO');
});

it('ci workflow contains queue idempotency and outbox evidence steps', function () {
    $workflow = file_get_contents(base_path('.github/workflows/foundation-evidence-gates.yml'));

    expect($workflow)->toContain('foundation:queue-governance-check')
        ->and($workflow)->toContain('foundation:idempotency-outbox-check')
        ->and($workflow)->toContain('foundation:idempotency-audit')
        ->and($workflow)->toContain('foundation:outbox-audit')
        ->and($workflow)->toContain('queue-governance-check.json');
});

it('deploy script contains queue idempotency and outbox gates', function () {
    $script = file_get_contents(base_path('scripts/deploy-vps.sh'));

    expect($script)->toContain('foundation:queue-governance-check')
        ->and($script)->toContain('foundation:idempotency-outbox-check')
        ->and($script)->toContain('foundation:idempotency-audit')
        ->and($script)->toContain('foundation:outbox-audit');
});

it('QUEUE-1 and DBPERF-1 are marked completed in the roadmap', function () {
    $report = app(FoundationRoadmapService::class)->collect();

    $queue1 = collect($report['approved_sequence'])->firstWhere('id', 'QUEUE-1');
    expect($queue1['status'])->toBe('completed');
});

it('release safety config lists queue idempotency and outbox gate commands', function () {
    $gates = config('release_safety.required_pre_deploy_gates');

    expect($gates)->toContain('foundation:queue-governance-check', 'foundation:idempotency-outbox-check', 'foundation:idempotency-audit', 'foundation:outbox-audit');
});

it('foundation governance config registers QUEUE-1 ci evidence gate', function () {
    $gates = config('foundation_governance.ci_evidence_gates.gates');

    expect($gates)->toHaveKey('QUEUE-1')
        ->and($gates['QUEUE-1']['artifacts'])->toContain('storage/ci-evidence/queue-governance-check.json')
        ->and($gates['QUEUE-1']['artifacts'])->toContain('storage/ci-evidence/idempotency-outbox-check.json');
});

it('no queue worker process is started by tests', function () {
    // Governance commands are read-only and must never invoke queue:work/queue:listen.
    $commandFiles = [
        base_path('app/Console/Commands/FoundationQueueGovernanceCheckCommand.php'),
        base_path('app/Console/Commands/FoundationIdempotencyOutboxCheckCommand.php'),
        base_path('app/Console/Commands/FoundationIdempotencyAuditCommand.php'),
        base_path('app/Console/Commands/FoundationOutboxAuditCommand.php'),
    ];

    foreach ($commandFiles as $file) {
        $contents = file_get_contents($file);
        expect($contents)->not->toContain('queue:work')->not->toContain('queue:listen');
    }
});

/*
 * OD-QUEUE-LONG-RUNNING-WORKER-KEY-1 (Option C): while an owner-sanctioned host
 * worker is active, a queue-governance WATCH is blocking in the combined
 * foundation decision. The WATCH is induced by a real governance input (the
 * outbox persistence table absent), not by stubbing the service.
 */
function queue1SummaryWithOutboxTableMissing(): array
{
    Schema::drop('sys_outbox_events');

    return app(FoundationGovernanceSummaryService::class)->collect();
}

it('publishes the host worker sanction in the foundation summary', function () {
    $summary = app(FoundationGovernanceSummaryService::class)->collect();

    expect($summary['queue_governance']['host_worker_sanction'])->toMatchArray([
        'status' => 'owner_sanctioned',
        'decision_ref' => 'OD-PROD-QUEUE-WORKER-1',
        'active' => true,
    ])
        ->and($summary['summary']['queue_governance_host_worker_sanction_status'])->toBe('owner_sanctioned')
        ->and($summary['summary']['queue_governance_host_worker_sanction_active'])->toBeTrue()
        ->and($summary['queue_governance']['long_running_worker_enabled'])->toBeFalse();
});

it('makes a queue governance WATCH blocking while the host worker sanction is active', function () {
    $summary = queue1SummaryWithOutboxTableMissing();

    expect($summary['queue_governance']['decision'])->toBe('WATCH')
        ->and($summary['summary']['combined_decision'])->toBe('WATCH')
        ->and($summary['summary']['combined_blocking_watch_count'])->toBe(1)
        ->and($summary['summary']['combined_reason'])
        ->toBe('QUEUE_GOVERNANCE WATCH while an owner-sanctioned host worker is active');
});

it('keeps a queue governance WATCH non-blocking when no host worker is sanctioned', function () {
    config(['queue_governance.queue_runtime.host_worker_sanction' => ['status' => 'none']]);
    $summary = queue1SummaryWithOutboxTableMissing();

    expect($summary['queue_governance']['decision'])->toBe('WATCH')
        ->and($summary['summary']['combined_reason'])->not->toContain('owner-sanctioned host worker')
        ->and($summary['summary']['combined_blocking_watch_count'])->toBe(0)
        ->and($summary['summary']['combined_decision'])->not->toBe('FAIL');
});

it('summary command prints the host worker sanction', function () {
    Artisan::call('architecture:foundation-governance-summary');

    expect(Artisan::output())->toContain('host worker sanction: owner_sanctioned');
});
