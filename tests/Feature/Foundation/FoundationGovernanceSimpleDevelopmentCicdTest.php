<?php

uses()->group('Foundation', 'Governance');

it('publishes rule 256 as the canonical simple development and continuous deployment policy', function () {
    $policy = (string) file_get_contents(base_path('docs/governance/simple-development-continuous-deployment-policy.md'));
    $matrix = (string) file_get_contents(base_path('docs/governance/rule-256-supersession-matrix.md'));
    $rule = (string) file_get_contents(base_path('.cursor/rules/256-simple-development-continuous-deployment.mdc'));
    $claude = (string) file_get_contents(base_path('CLAUDE.md'));
    $agents = (string) file_get_contents(base_path('AGENTS.md'));
    $umbrella = (string) file_get_contents(base_path('.cursor/rules/daengtisiams-governance.mdc'));

    expect($policy)->toContain('SIMPLE DEVELOPMENT AND CONTINUOUS DEPLOYMENT')
        ->and($policy)->toContain('CI GREEN')
        ->and($policy)->toContain('Standing Owner authorization')
        ->and($policy)->toContain('Do not mark R6-C, R6-D, A0, A1, Gate A, UAT, SIM221, AP2, activation, or Pilot GO as PASS')
        ->and($policy)->toContain('GitHub Actions must not open a production SSH session')
        ->and($matrix)->toContain('incomplete work is not reclassified as PASS')
        ->and($matrix)->toContain('R6-D remains unauthorized unless separately decided')
        ->and($rule)->toContain('alwaysApply: true')
        ->and($claude)->toContain('rule 256')
        ->and($agents)->toContain('rule 256')
        ->and($umbrella)->toContain('rule 256');
});

it('keeps fail-closed production deploy off GitHub Actions', function () {
    $workflow = (string) file_get_contents(base_path('.github/workflows/deploy-vps.yml'));

    expect($workflow)->toContain('Production deploy is not available from CI')
        ->and($workflow)->toContain('exit 1');
});

it('declares standing approval contract 5 beside contracts 2 and 3', function () {
    $authority = (string) file_get_contents(base_path('deploy/production-host.conf'));
    $guard = (string) file_get_contents(base_path('scripts/lib/release-approval.sh'));

    expect($authority)->toContain('DMS_PRODUCTION_RELEASE_APPROVAL_CONTRACTS="2 3 5"')
        ->and($guard)->toContain('DMS_RELEASE_APPROVAL_STANDING_CONTRACT=5')
        ->and($guard)->toContain('contract 5');
});

it('makes manual UAT optional and binds AP-3 to automated verification', function () {
    $policy = (string) file_get_contents(base_path('docs/governance/simple-development-continuous-deployment-policy.md'));
    $matrix = (string) file_get_contents(base_path('docs/governance/rule-256-supersession-matrix.md'));
    $rule = (string) file_get_contents(base_path('.cursor/rules/256-simple-development-continuous-deployment.mdc'));
    $runbook = (string) file_get_contents(base_path('docs/runbooks/rme-previsit-consent-gate-activation-runbook.md'));
    $rule252 = (string) file_get_contents(base_path('.cursor/rules/252-rme-previsit-general-consent-gate.mdc'));
    $directive = (string) file_get_contents(base_path('docs/governance/sdcd-256-manual-uat-optional-owner-directive-20261227.md'));

    expect($policy)->toContain('Manual human UAT is OPTIONAL by default')
        ->and($policy)->toContain('MANUAL UAT: OPTIONAL / NOT RUN')
        ->and($policy)->toContain('Never falsely record unperformed manual UAT as PASS')
        ->and($policy)->toContain('required automated functional and regression verification')
        ->and($matrix)->toContain('Manual human UAT')
        ->and($matrix)->toContain('OPTIONAL / NOT RUN')
        ->and($rule)->toContain('Manual human UAT is OPTIONAL')
        ->and($runbook)->toContain('Required automated functional and regression verification')
        ->and($runbook)->toContain('MANUAL UAT: OPTIONAL / NOT RUN')
        ->and($runbook)->not->toContain('| AP-3 | UAT U1–U13 PASS')
        ->and($rule252)->toContain('automated functional and regression verification')
        ->and($rule252)->not->toContain('UAT passed with dedicated test identities')
        ->and($directive)->toContain('SDCD-256-MANUAL-UAT-OPTIONAL-20261227')
        ->and($directive)->toContain('Decision: APPROVED');
});
