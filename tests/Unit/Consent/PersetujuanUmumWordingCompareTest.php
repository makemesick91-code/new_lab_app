<?php

/*
| Tests for scripts/consent/compare-persetujuan-umum.php (OD-PVC-2 verification
| aid). Every text used here is a labelled [FIXTURE — BUKAN REDAKSI RESMI]
| string or a neutral token; none of it is clinical wording.
*/

require_once dirname(__DIR__, 3).'/scripts/consent/compare-persetujuan-umum.php';

function cpuRun(array $args): array
{
    $script = dirname(__DIR__, 3).'/scripts/consent/compare-persetujuan-umum.php';
    $cmd = array_merge([PHP_BINARY, $script], $args);
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($proc), $out, $err];
}

function cpuFixture(string $name): string
{
    return dirname(__DIR__, 2).'/Fixtures/consent/'.$name;
}

function cpuNeutralTemplate(): array
{
    return [
        'code' => 'PERSETUJUAN_UMUM',
        'title' => 'tok-title',
        'clauses' => [1 => "tok-one\ntok-one-b", 2 => 'tok-two'],
        'declaration' => 'tok-decl',
        'signature_labels' => ['consenter' => 'tok-label'],
        'location' => 'tok-loc',
    ];
}

function cpuNeutralSource(): array
{
    return [
        'title' => 'tok-title',
        'clause.1' => "tok-one\ntok-one-b",
        'clause.2' => 'tok-two',
        'declaration' => 'tok-decl',
        'signer_label.consenter' => 'tok-label',
        'location' => 'tok-loc',
    ];
}

it('parses the labelled fixture into exactly the declared elements', function () {
    $parsed = cpu_parse_source(file_get_contents(cpuFixture('persetujuan-umum-fixture-wording.txt')));

    expect($parsed['errors'])->toBe([])
        ->and(array_keys($parsed['elements']))->toBe(['title', 'clause.1', 'clause.2', 'declaration', 'signer_label.consenter', 'location'])
        ->and($parsed['elements']['clause.1'])->toContain("\n");
});

it('matches every element of the fixture against the fixture config but never reports a verbatim match for a fixture', function () {
    [$code, $out] = cpuRun([cpuFixture('persetujuan-umum-fixture-wording.txt'), '--config='.cpuFixture('persetujuan-umum-fixture-config.php'), '--json']);
    $report = json_decode($out, true);

    expect(array_unique(array_column($report['rows'], 'status')))->toBe(['MATCH'])
        ->and($report['result'])->toBe('NOT_MATCHING')
        ->and(implode(' ', $report['blockers']))->toContain('NOT the official wording')
        ->and($code)->toBe(1);

    foreach ($report['rows'] as $r) {
        expect($r['source_sha256'])->toBe($r['config_sha256'])->toMatch('/^[0-9a-f]{64}$/');
    }
});

it('reports the current pending implementation as not matching and names the draft marker', function () {
    [$code, $out] = cpuRun([cpuFixture('persetujuan-umum-fixture-wording.txt'), '--json']);
    $report = json_decode($out, true);

    expect($code)->toBe(1)
        ->and($report['wording_status'])->toBe('pending')
        ->and($report['result'])->toBe('NOT_MATCHING')
        ->and(implode(' ', $report['blockers']))->toContain('draft marker');
});

it('returns VERBATIM_MATCH only when every element is identical and nothing blocks', function () {
    $report = cpu_compare(cpuNeutralSource(), cpuNeutralTemplate(), '[DRAF]');

    expect($report['result'])->toBe('VERBATIM_MATCH')->and($report['blockers'])->toBe([]);
});

it('classifies a whitespace-only difference separately from a substantive one', function () {
    $src = cpuNeutralSource();
    $src['clause.2'] = "tok-two  \t";
    $src['declaration'] = 'tok-decl-changed';
    $rows = array_column(cpu_compare($src, cpuNeutralTemplate(), '[DRAF]')['rows'], 'status', 'element');

    expect($rows['clause.2'])->toBe('MATCH_WHITESPACE_ONLY')
        ->and($rows['declaration'])->toBe('DIFF');
});

it('reports an element missing on either side', function () {
    $src = cpuNeutralSource();
    unset($src['location']);
    $src['clause.3'] = 'tok-three';
    $report = cpu_compare($src, cpuNeutralTemplate(), '[DRAF]');
    $rows = array_column($report['rows'], 'status', 'element');

    expect($rows['location'])->toBe('MISSING_IN_SOURCE')
        ->and($rows['clause.3'])->toBe('MISSING_IN_CONFIG')
        ->and($report['result'])->toBe('NOT_MATCHING');
});

it('treats a null config location as missing, not as an empty match', function () {
    $tpl = cpuNeutralTemplate();
    $tpl['location'] = null;
    $rows = array_column(cpu_compare(cpuNeutralSource(), $tpl, '[DRAF]')['rows'], 'status', 'element');

    expect($rows['location'])->toBe('MISSING_IN_CONFIG');
});

it('refuses malformed sources with exit code 2', function (string $body, string $needle) {
    $path = tempArtifactFile('cpu-src-');
    file_put_contents($path, $body);
    [$code, , $err] = cpuRun([$path]);

    expect($code)->toBe(2)->and($err)->toContain($needle);
})->with([
    'text before header' => ["stray\n@@TITLE\nx\n", 'before the first header'],
    'duplicate clause' => ["@@CLAUSE 1\na\n@@CLAUSE 1\nb\n", 'duplicate element'],
    'bad clause number' => ["@@CLAUSE x\na\n", 'positive integer'],
    'empty element' => ["@@TITLE\n\n@@LOCATION\nx\n", 'is empty'],
    'unknown header' => ["@@FOOTER\nx\n", 'unrecognised header'],
]);

it('writes nothing to the config it reads', function () {
    $config = dirname(__DIR__, 3).'/config/rme_consent.php';
    $before = hash_file('sha256', $config);
    cpuRun([cpuFixture('persetujuan-umum-fixture-wording.txt')]);

    expect(hash_file('sha256', $config))->toBe($before);
});
