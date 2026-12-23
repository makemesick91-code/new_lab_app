<?php

/*
 * OD-R6-2 v20 §4.2 item 17 — the committed A27 method (a) pack, comparison
 * tool and domain-reduction predicate keep their pinned sha256 values. The
 * cluster equivalence itself runs in scripts/ci/r6-a27-item17-equivalence.sh.
 */

const FGA27_PACK = 'scripts/r6c/a27/68g1-a27-catalog-surface-v2.sql';
const FGA27_TOOL = 'scripts/r6c/a27/68s2-a27-compare-v4.py';
const FGA27_PREDICATE = 'scripts/r6c/a27/68s5-a27-domain-predicate.php';
const FGA27_REFERENCE = 'scripts/r6c/a27/68w4-a27-reference-compare-v2.php';
const FGA27_PACK_SHA256 = '2ea8dacf1772611abe6e3366cbd7c9339674b4cbdf4df8260d74cae5d028dbdb';
const FGA27_TOOL_SHA256 = 'b053c3d8ebac91d4f96b6aefbb719a9290ec279b9d42e23e0c2df5c8dfd7fb4a';
const FGA27_PREDICATE_SHA256 = 'cf3b737fc663f952a0f42518127d515cf4ae1ba9f413fb3365e494371fe9c36c';
const FGA27_REFERENCE_SHA256 = 'bb98432d36f30a153c006b59076c9d2b50b7f9f9abcf92b976303b370997fb39';

it('pins the A27 item 17 pack, comparison tool and domain-reduction predicate', function () {
    expect(hash_file('sha256', base_path(FGA27_PACK)))->toBe(FGA27_PACK_SHA256)
        ->and(hash_file('sha256', base_path(FGA27_TOOL)))->toBe(FGA27_TOOL_SHA256)
        ->and(hash_file('sha256', base_path(FGA27_PREDICATE)))->toBe(FGA27_PREDICATE_SHA256)
        ->and(hash_file('sha256', base_path(FGA27_REFERENCE)))->toBe(FGA27_REFERENCE_SHA256)
        ->and(file_exists(base_path('scripts/r6c/a27/68w')))->toBeFalse();
});

it('is declared a critical-gate suite (CG-19)', function () {
    expect(config('ci_runner.critical_gate_mandatory_suites'))
        ->toContain('tests/Feature/Foundation/FoundationGovernanceA27Item17PackTest.php');
});
