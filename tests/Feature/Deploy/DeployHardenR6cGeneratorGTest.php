<?php

/*
| DMS-SPN4-READY-PILOT-1 R6-C PR-4 (G6-R6C) — generator G, OD-R6-2 v20 §6.1
| and §11.3 item 3(a). Effective successor sha256
| cbb6b14a155b3ca72ada3d99bc36a319759b29dc83afc79cee488872b26c19d0.
|
| Synthetic fixtures only. Extraction drops the six --print-sql line kinds,
| refuses a non-ASCII byte, and pass 2 / regenerate-mode output is accepted
| by lint L. A mutated file is rejected. No production identifier.
|
| Named DeployHarden… so the DeployHarden token selects it in BOTH critical
| variants; declared in config/ci_runner.php critical_gate_mandatory_suites.
*/

require_once __DIR__.'/../../../scripts/r6c/lib/R6cGeneratorG.php';

it('extracts R6-B3 grant and revoke lines and drops the six excluded kinds', function () {
    $full = R6cGeneratorG::fixturePrintSql();
    foreach ([
        '-- foundation:db-privilege-apply',
        'BEGIN;',
        "SET LOCAL lock_timeout = '5s';",
        "SET LOCAL statement_timeout = '120s';",
        'DO $guard$',
        'COMMIT;',
    ] as $excluded) {
        expect($full)->toContain($excluded);
    }

    $extracted = R6cGeneratorG::extractPrintSql($full);
    $expected = [
        'REVOKE ALL ON TABLE public."patients" FROM "syn_runtime";',
        'GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public."patients" TO "syn_runtime";',
        'GRANT UPDATE ("status") ON TABLE public."patients" TO "syn_runtime";',
        'REVOKE ALL ON SEQUENCE public."patients_id_seq" FROM "syn_runtime";',
        'GRANT USAGE, SELECT ON SEQUENCE public."patients_id_seq" TO "syn_runtime";',
    ];

    expect($extracted['lines'])->toBe($expected)
        ->and($extracted['text'])->toBe(implode("\n", $expected)."\n")
        ->and($extracted['full_sha256'])->toBe(hash('sha256', $full))
        ->and($extracted['extracted_sha256'])->toBe(hash('sha256', $extracted['text']))
        ->and(implode("\n", $extracted['lines']))->toContain('GRANT UPDATE ("status") ON TABLE');

    foreach (['BEGIN;', 'COMMIT;', 'SET LOCAL', 'DO $guard$', '-- '] as $excluded) {
        expect($extracted['text'])->not->toContain($excluded);
    }

    $split = implode("\n", [
        'BEGIN;',
        'DO $guard$',
        'BEGIN',
        "  IF current_user <> 'syn_owner' THEN",
        "    RAISE EXCEPTION 'grants run only as the owner role';",
        '  END IF;',
        'END',
        '$guard$;',
        'GRANT SELECT ON TABLE public."patients" TO "syn_runtime";',
        'COMMIT;',
        '',
    ]);
    expect(R6cGeneratorG::extractPrintSql($split)['lines'])->toBe([
        'GRANT SELECT ON TABLE public."patients" TO "syn_runtime";',
    ]);
    expect(fn () => R6cGeneratorG::extractPrintSql("SELECT 1;\n"))->toThrow(R6cGeneratorGRefusal::class);
});

it('refuses a non-ASCII print-sql', function () {
    $bad = str_replace('syn_owner', "syn_own\xC3\xA9r", R6cGeneratorG::fixturePrintSql());

    expect(fn () => R6cGeneratorG::extractPrintSql($bad))->toThrow(R6cGeneratorGRefusal::class, 'printable ASCII');
});

it('writes pass 2 F and T that lint L accepts', function () {
    $extracted = R6cGeneratorG::extractPrintSql(R6cGeneratorG::fixturePrintSql());
    $bindings = R6cGeneratorG::fixtureBindings($extracted['lines'], [
        'F' => 'ForwardKey1',
        'T' => 'InverseKey1',
    ]);
    $files = R6cGeneratorG::pass2($bindings);
    $contextF = R6cGeneratorG::fixtureLintContext(R6cGeneratorG::FIXTURE_DCAT, R6cGeneratorG::FIXTURE_D_POST);
    $contextT = R6cGeneratorG::fixtureLintContext(R6cGeneratorG::FIXTURE_D_POST, R6cGeneratorG::FIXTURE_DCAT);

    expect($files['F'])->toStartWith("\\restrict ForwardKey1\n")
        ->and($files['T'])->toStartWith("\\restrict InverseKey1\n")
        ->and($files['F'])->toContain("SET LOCAL lock_timeout = '4s';\nSET LOCAL statement_timeout = '40s';\nSET LOCAL search_path = pg_catalog, pg_temp;\n")
        ->and($files['F'])->toContain(R6cAssertionBodies::precondition(R6cGeneratorG::FIXTURE_DCAT))
        ->and($files['F'])->toContain(R6cAssertionBodies::postcondition(R6cGeneratorG::FIXTURE_D_POST))
        ->and($files['F'])->toContain('GRANT UPDATE ("status") ON TABLE public."patients" TO "syn_runtime";')
        ->and($files['F'])->not->toContain('DO $guard$')
        ->and($files['F'])->not->toContain("lock_timeout = '5s'")
        ->and($files['T'])->toContain(R6cAssertionBodies::precondition(R6cGeneratorG::FIXTURE_D_POST))
        ->and($files['T'])->toContain(R6cAssertionBodies::postcondition(R6cGeneratorG::FIXTURE_DCAT))
        ->and($files['T'])->toContain(R6cAssertionBodies::t2Guard('syn_migrator'))
        ->and($files['T'])->toContain(R6cAssertionBodies::t2Guard('syn_owner'))
        ->and(strpos($files['T'], 'DROP ROLE "syn_migrator";'))->toBeLessThan(strpos($files['T'], 'DROP ROLE "syn_owner";'))
        ->and((new R6cLintL($contextF))->lint($files['F'], 'F'))->toBe([])
        ->and((new R6cLintL($contextF))->lint($files['F-held'], 'F-held'))->toBe([])
        ->and((new R6cLintL($contextT))->lint($files['T'], 'T'))->toBe([])
        ->and((new R6cLintL($contextT))->lint($files['T-held'], 'T-held'))->toBe([]);
});

it('rejects a mutated pass 2 file through lint L', function () {
    $extracted = R6cGeneratorG::extractPrintSql(R6cGeneratorG::fixturePrintSql());
    $files = R6cGeneratorG::pass2(R6cGeneratorG::fixtureBindings($extracted['lines'], [
        'F' => 'ForwardKey1',
        'T' => 'InverseKey1',
    ]));
    $mutated = str_replace(
        "SET LOCAL search_path = pg_catalog, pg_temp;\n",
        "SET LOCAL search_path = pg_catalog, pg_temp;\nDELETE FROM public.\"patients\";\n",
        $files['F']
    );
    $context = R6cGeneratorG::fixtureLintContext(R6cGeneratorG::FIXTURE_DCAT, R6cGeneratorG::FIXTURE_D_POST);

    expect($mutated)->not->toBe($files['F'])
        ->and((new R6cLintL($context))->lint($mutated, 'F'))->not->toBe([]);
});

it('writes a regenerate-mode inverse that lint L accepts', function () {
    $extracted = R6cGeneratorG::extractPrintSql(R6cGeneratorG::fixturePrintSql());
    $bindings = R6cGeneratorG::fixtureBindings($extracted['lines']);
    $inverse = R6cGeneratorG::regenerateInverse($bindings, R6cGeneratorG::FIXTURE_NEITHER, 'NeitherKey1');
    $context = R6cGeneratorG::fixtureLintContext(R6cGeneratorG::FIXTURE_NEITHER, R6cGeneratorG::FIXTURE_DCAT);

    expect($inverse)->toStartWith("\\restrict NeitherKey1\n")
        ->and($inverse)->toContain(R6cAssertionBodies::precondition(R6cGeneratorG::FIXTURE_NEITHER))
        ->and($inverse)->toContain(R6cAssertionBodies::postcondition(R6cGeneratorG::FIXTURE_DCAT))
        ->and($inverse)->toContain(R6cAssertionBodies::t2Guard('syn_owner'))
        ->and($inverse)->toContain('DROP ROLE "syn_owner";')
        ->and($inverse)->not->toContain(R6cGeneratorG::FIXTURE_D_POST)
        ->and((new R6cLintL($context))->lint($inverse, 'T'))->toBe([]);
});

it('does not bootstrap Laravel, read an environment file, or connect to a database', function () {
    foreach (['scripts/r6c/generator-g.php', 'scripts/r6c/lib/R6cGeneratorG.php'] as $file) {
        $source = (string) file_get_contents(base_path($file));
        expect($source)->not->toContain('vendor/autoload')
            ->and($source)->not->toContain('Illuminate\\')
            ->and($source)->not->toContain('bootstrap/app')
            ->and($source)->not->toMatch('/\benv\(/')
            ->and($source)->not->toMatch('/\b(?:pg_connect|new PDO|mysqli_connect)\s*\(/');
    }
});
