<?php

uses()->group('Deploy', 'Security', 'ReleaseSafety');

require_once __DIR__.'/helpers.php';

/**
 * Rule 256 — approval contract 5, standing Owner authorization.
 *
 * When the authority lists contract 5 and the release has no stored contract-3
 * approval, the host verifies the exact SHA and required CI GREEN. No
 * per-release signature. A failed, skipped, or missing CI run is DENIED.
 * A stored contract-3 approval still decides that release alone.
 */
it('accepts a routine release under contract 5 when required CI is GREEN', function () {
    draRequiresTooling();
    $s = draSandbox();
    draAuthority($s, ['DMS_PRODUCTION_RELEASE_APPROVAL_CONTRACTS' => '"2 3 5"']);

    $v = draVerify($s);
    draGo($v, '5');
    expect($v['output'])->toContain('contract 5 standing authorization')
        ->and($v['output'])->toContain('ci_run='.DRA_RUN_ID)
        ->and($v['output'])->toContain('standing-owner-authorization');
});

it('refuses contract 5 when required CI is not GREEN', function () {
    draRequiresTooling();
    $s = draSandbox();
    draAuthority($s, ['DMS_PRODUCTION_RELEASE_APPROVAL_CONTRACTS' => '"2 3 5"']);
    draCi($s, [draRun($s, ['conclusion' => 'failure'])]);

    draDenied(draVerify($s), 'required CI');
});

it('keeps a stored contract-3 approval in charge when contract 5 is also listed', function () {
    draRequiresTooling();
    $s = draSandbox(['approve' => true]);
    draAuthority($s, ['DMS_PRODUCTION_RELEASE_APPROVAL_CONTRACTS' => '"2 3 5"']);
    draSubmitted(draSubmit($s, ($b = draBundle($s))['bundle']), $b['id']);

    $v = draVerify($s);
    draGo($v, '3');
    expect($v['output'])->toContain("id={$b['id']}");
});

it('does not use contract 5 unless the authority lists it', function () {
    draRequiresTooling();
    $s = draSandbox(['approve' => true]);

    $v = draVerify($s);
    draGo($v, '2');
});
