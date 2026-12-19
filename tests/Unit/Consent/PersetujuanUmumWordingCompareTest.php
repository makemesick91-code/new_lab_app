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

it('reports the proposed approved-state R2 implementation as not matching a synthetic fixture', function () {
    [$code, $out] = cpuRun([cpuFixture('persetujuan-umum-fixture-wording.txt'), '--json']);
    $report = json_decode($out, true);

    expect($code)->toBe(1)
        ->and($report['wording_status'])->toBe('approved')
        ->and($report['result'])->toBe('NOT_MATCHING')
        ->and(implode(' ', $report['blockers']))->toContain('NOT the official wording');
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

/** Writes a neutral config + source pair to temp files and runs the CLI on them. */
function cpuRunNeutral(array $template, string $source, string $draftMarker = '[DRAF]'): array
{
    $config = tempArtifactFile('cpu-cfg-');
    file_put_contents($config, '<?php return '.var_export([
        'draft_marker' => $draftMarker,
        'registration_templates' => ['PERSETUJUAN_UMUM' => $template],
    ], true).';');
    $src = tempArtifactFile('cpu-src-');
    file_put_contents($src, $source);

    return cpuRun([$src, '--config='.$config, '--json']);
}

function cpuNeutralSourceText(array $overrides = []): string
{
    $elements = array_replace([
        '@@TITLE' => 'tok-title',
        '@@CLAUSE 1' => "tok-one\ntok-one-b",
        '@@CLAUSE 2' => 'tok-two',
        '@@DECLARATION' => 'tok-decl',
        '@@SIGNER_LABEL consenter' => 'tok-label',
        '@@LOCATION' => 'tok-loc',
    ], $overrides);
    $out = '';
    foreach ($elements as $header => $body) {
        if ($body !== null) {
            $out .= $header."\n".$body."\n";
        }
    }

    return $out;
}

it('exits 0 with VERBATIM_MATCH on an exact neutral pair through the CLI', function () {
    [$code, $out] = cpuRunNeutral(cpuNeutralTemplate(), cpuNeutralSourceText());

    expect(json_decode($out, true)['result'])->toBe('VERBATIM_MATCH')->and($code)->toBe(0);
});

it('never reports a whitespace-only difference (NBSP, tab, padding) as a verbatim match', function (string $body) {
    $src = cpuNeutralSource();
    $src['declaration'] = $body;
    expect(cpu_compare($src, cpuNeutralTemplate(), '[DRAF]')['result'])->toBe('WHITESPACE_ONLY_DIFFERENCE');

    [$code, $out] = cpuRunNeutral(cpuNeutralTemplate(), cpuNeutralSourceText(['@@DECLARATION' => $body]));
    $report = json_decode($out, true);

    expect($report['result'])->toBe('WHITESPACE_ONLY_DIFFERENCE')
        ->and(array_column($report['rows'], 'status', 'element')['declaration'])->toBe('MATCH_WHITESPACE_ONLY')
        ->and($code)->toBe(3);
})->with([
    'nbsp' => ["tok-decl\u{00A0}"],
    'tab' => ["\ttok-decl"],
    'padding' => ['  tok-decl  '],
]);

it('fails an empty structure (no clause, no signer label) with its own result and exit code', function () {
    $tpl = cpuNeutralTemplate();
    $tpl['clauses'] = [];
    $tpl['signature_labels'] = [];
    $report = cpu_compare(['title' => 'tok-title', 'declaration' => 'tok-decl', 'location' => 'tok-loc'], $tpl, '[DRAF]');

    expect($report['result'])->toBe('INCOMPLETE_STRUCTURE')
        ->and(implode(' ', $report['structure_issues']))->toContain('implementation has no clause')
        ->toContain('source has no signer label');

    [$code, $out] = cpuRunNeutral($tpl, cpuNeutralSourceText(['@@CLAUSE 1' => null, '@@CLAUSE 2' => null, '@@SIGNER_LABEL consenter' => null]));

    expect(json_decode($out, true)['result'])->toBe('INCOMPLETE_STRUCTURE')->and($code)->toBe(4);
});

it('reports absent title, declaration and location on both sides as structure issues and never matches', function () {
    $tpl = cpuNeutralTemplate();
    unset($tpl['title'], $tpl['declaration'], $tpl['location']);
    $src = cpuNeutralSource();
    unset($src['title'], $src['declaration'], $src['location']);
    $report = cpu_compare($src, $tpl, '[DRAF]');

    expect($report['result'])->not->toBe('VERBATIM_MATCH')
        ->and($report['structure_issues'])->toContain('implementation has no non-empty location')
        ->toContain('source has no non-empty title');
});

it('detects the draft marker in lowercase or with a hyphen/en dash and NBSP', function (string $variant) {
    $src = cpuNeutralSource();
    $src['clause.2'] = 'tok '.$variant;
    $tpl = cpuNeutralTemplate();
    $tpl['clauses'][2] = 'tok '.$variant;
    $report = cpu_compare($src, $tpl, '[DRAF — menunggu persetujuan redaksi]');

    expect($report['result'])->toBe('NOT_MATCHING')
        ->and(implode(' ', $report['blockers']))->toContain('source clause.2 carries the draft marker')
        ->toContain('implementation clause.2 carries the draft marker');
})->with([
    'lowercase' => ['[draf — menunggu persetujuan redaksi]'],
    'en dash' => ['[DRAF – menunggu persetujuan redaksi]'],
    'hyphen nbsp' => ["[DRAF\u{00A0}-\u{00A0}menunggu persetujuan redaksi]"],
    'zero width' => ["[D\u{200B}RAF \u{2014} menunggu\u{200D} persetujuan redaksi]"],
]);

it('detects a lowercase / en-dash fixture label on either side', function (string $label) {
    $tpl = cpuNeutralTemplate();
    $tpl['title'] = $label.' tok-title';
    $src = cpuNeutralSource();
    $src['title'] = $label.' tok-title';
    $blockers = implode(' ', cpu_compare($src, $tpl, '[DRAF]')['blockers']);

    expect($blockers)->toContain('implementation title is labelled as a fixture')
        ->toContain('source title is labelled as a fixture');
})->with([
    'lowercase' => ['[fixture — bukan redaksi resmi]'],
    'en dash' => ['[FIXTURE – BUKAN REDAKSI RESMI]'],
    'nbsp' => ["[Bukan\u{00A0}Redaksi\u{00A0}Resmi]"],
    'zero width' => ["[FIX\u{200B}TURE \u{2014} BU\u{200B}KAN RE\u{200C}DAKSI RESMI]"],
]);

it('detects a fixture label present only in the wording file', function () {
    $src = cpuNeutralSource();
    $src['location'] = 'tok-loc [fixture - bukan redaksi resmi]';
    $report = cpu_compare($src, cpuNeutralTemplate(), '[DRAF]');

    expect($report['result'])->toBe('NOT_MATCHING')
        ->and(implode(' ', $report['blockers']))->toContain('source location is labelled as a fixture');
});

it('detects a configured draft marker through its dash variant even when it carries no [DRAF prefix', function () {
    $src = cpuNeutralSource();
    $src['clause.1'] = 'tok MENUNGGU – REDAKSI tok';

    expect(implode(' ', cpu_compare($src, cpuNeutralTemplate(), 'menunggu — redaksi')['blockers']))
        ->toContain('source clause.1 carries the draft marker');
});
