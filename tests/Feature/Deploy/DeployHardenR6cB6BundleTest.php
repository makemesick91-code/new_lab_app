<?php

/*
| DMS-SPN4-READY-PILOT-1 R6-C PR-8 (G6-R6C) — B6 staging bundle, OD-R6-2 v20
| B6 and §6.6 path 2. Effective successor sha256
| cbb6b14a155b3ca72ada3d99bc36a319759b29dc83afc79cee488872b26c19d0.
|
| Synthetic fixtures only. The bundle writes a window layout and a separate
| held-copy layout, a sha256 manifest, and re-runs lint L on the staged F,
| T, F-held and T-held copies. No production identifier, no host, no database.
|
| Named DeployHarden… so the DeployHarden token selects it in BOTH critical
| variants; declared in config/ci_runner.php critical_gate_mandatory_suites.
*/

require_once __DIR__.'/../../../scripts/r6c/lib/R6cB6Bundle.php';

function r6cB6TempPair(): array
{
    $root = tempArtifactDir('r6c-b6-');
    $from = $root.'/from';
    $bundle = $root.'/bundle';
    R6cB6Bundle::writeSyntheticFixture($from);

    return [$from, $bundle];
}

it('stages a window layout and a separate held copy whose sha256 equals T-held', function () {
    [$from, $bundle] = r6cB6TempPair();
    R6cB6Bundle::stage($from, $bundle);

    $window = $bundle.'/window';
    $held = $bundle.'/held';
    $heldCopy = $held.'/T-held.sql';

    expect(is_dir($window))->toBeTrue()
        ->and(is_dir($held))->toBeTrue()
        ->and(realpath($held))->not->toStartWith(realpath($window).'/')
        ->and(is_file($window.'/held/T-held.sql'))->toBeFalse()
        ->and(hash_file('sha256', $heldCopy))->toBe(hash_file('sha256', $window.'/T-held.sql'))
        ->and(fileperms($heldCopy) & 0777)->toBe(0640)
        ->and(R6cB6Bundle::check($bundle))->toBe([]);
});

it('records every staged file in the sha256 manifest', function () {
    [$from, $bundle] = r6cB6TempPair();
    R6cB6Bundle::stage($from, $bundle);

    $manifest = (string) file_get_contents($bundle.'/window/SHA256SUMS');
    expect($manifest)->toContain('  F.sql')
        ->and($manifest)->toContain('  T.sql')
        ->and($manifest)->toContain('  F-held.sql')
        ->and($manifest)->toContain('  T-held.sql')
        ->and($manifest)->toContain('  HF.sh')
        ->and($manifest)->toContain('  HI.sh')
        ->and($manifest)->toContain('  CS.sh')
        ->and($manifest)->toContain('  CR.sh')
        ->and($manifest)->toContain('  RB.sh')
        ->and($manifest)->toContain('  digest/d-cat.pack.sql')
        ->and($manifest)->toContain('  digest/s.pack.sql')
        ->and($manifest)->toContain('  digest/i.pack.sql')
        ->and($manifest)->toContain('  verification/a10.pack.sql')
        ->and($manifest)->toContain('  r6c-host-lib.sh')
        ->and($manifest)->toContain('  r6c-host-steps.sh')
        ->and($manifest)->toContain('  M-post-ref')
        ->and($manifest)->toContain('  copies/pg_hba.conf')
        ->and($manifest)->toContain('  held/T-held.sql');

    foreach (explode("\n", trim($manifest)) as $line) {
        expect($line)->toMatch('/\A[0-9a-f]{64}  [A-Za-z0-9._\/-]+\z/');
        [$sum, $rel] = explode('  ', $line, 2);
        $path = str_starts_with($rel, 'held/')
            ? $bundle.'/'.$rel
            : $bundle.'/window/'.$rel;
        expect(hash_file('sha256', $path))->toBe($sum);
    }
});

it('fails closed when a required staged file is missing', function () {
    [$from, $bundle] = r6cB6TempPair();
    R6cB6Bundle::stage($from, $bundle);
    unlink($bundle.'/window/F.sql');

    expect(R6cB6Bundle::check($bundle))->toContain('required file missing: F.sql');
});

it('fails closed when the S or I digest pack is missing', function (string $rel) {
    [$from, $bundle] = r6cB6TempPair();
    R6cB6Bundle::stage($from, $bundle);
    unlink($bundle.'/window/'.$rel);
    R6cB6Bundle::writeManifest($bundle);

    expect(R6cB6Bundle::check($bundle))->toContain('required file missing: '.$rel);
})->with([
    'digest/s.pack.sql',
    'digest/i.pack.sql',
    'digest/s.body.sql',
    'digest/i.body.sql',
    'digest/d-cat.body.sql',
    'digest/SHA256SUMS',
]);

it('fails closed when a staged host library file is missing', function (string $rel) {
    [$from, $bundle] = r6cB6TempPair();
    R6cB6Bundle::stage($from, $bundle);
    unlink($bundle.'/window/'.$rel);
    R6cB6Bundle::writeManifest($bundle);

    expect(R6cB6Bundle::check($bundle))->toContain('required file missing: '.$rel);
})->with([
    'r6c-host-lib.sh',
    'r6c-host-steps.sh',
]);

it('fails closed when a staged hash differs from the manifest', function () {
    [$from, $bundle] = r6cB6TempPair();
    R6cB6Bundle::stage($from, $bundle);
    file_put_contents($bundle.'/window/T.sql', "mutated\n");

    $findings = R6cB6Bundle::check($bundle);
    expect($findings)->toContain('hash differs: T.sql');
});

it('re-runs lint L on the staged copies and accepts the synthetic fixture', function () {
    [$from, $bundle] = r6cB6TempPair();
    R6cB6Bundle::stage($from, $bundle);

    expect(R6cB6Bundle::check($bundle))->toBe([]);
});

it('fails lint L when a staged F copy is mutated', function () {
    [$from, $bundle] = r6cB6TempPair();
    R6cB6Bundle::stage($from, $bundle);
    $path = $bundle.'/window/F.sql';
    $mutated = str_replace(
        "SET LOCAL search_path = pg_catalog, pg_temp;\n",
        "SET LOCAL search_path = pg_catalog, pg_temp;\nDELETE FROM public.\"patients\";\n",
        (string) file_get_contents($path)
    );
    file_put_contents($path, $mutated);
    R6cB6Bundle::writeManifest($bundle);

    $findings = R6cB6Bundle::check($bundle);
    expect($findings)->not->toBe([])
        ->and(implode("\n", $findings))->toContain('lint F:');
});

it('refuses a held copy that lives inside the window layout', function () {
    [$from, $bundle] = r6cB6TempPair();
    R6cB6Bundle::stage($from, $bundle);
    mkdir($bundle.'/window/held', 0750);
    rename($bundle.'/held/T-held.sql', $bundle.'/window/held/T-held.sql');
    rmdir($bundle.'/held');
    symlink($bundle.'/window/held', $bundle.'/held');

    expect(R6cB6Bundle::check($bundle))->not->toBe([]);
});

it('does not bootstrap Laravel, read an environment file, or connect to a database', function () {
    foreach (['scripts/r6c/b6-bundle.php', 'scripts/r6c/lib/R6cB6Bundle.php'] as $file) {
        $source = (string) file_get_contents(base_path($file));
        expect($source)->not->toContain('vendor/autoload')
            ->and($source)->not->toContain('Illuminate\\')
            ->and($source)->not->toContain('bootstrap/app')
            ->and($source)->not->toMatch('/\benv\(/')
            ->and($source)->not->toMatch('/\b(?:pg_connect|new PDO|mysqli_connect)\s*\(/');
    }
});
