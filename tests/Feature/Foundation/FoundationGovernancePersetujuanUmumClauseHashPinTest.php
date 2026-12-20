<?php

/*
| B2 isolated finalization candidate — canonical clause-hash pin (68kv §1.4).
|
| This suite pins the proposed serialization of the reviewed R2 General Consent
| text. It does not approve wording, record the Owner §1.5 declaration, or
| authorize real clinical capture. Selected by the `FoundationGovernance`
| critical-gate token in both runner variants and declared in
| critical_gate_mandatory_suites (CG-19).
*/

const PUCH_PINNED_VERSION = 'DGI-PU-2026-12-17-R2';
const PUCH_PINNED_SHA256 = '437dbf0e95d5193fd64f84fdeba2d55b5593cb30fe42b56dfc5db63a8f3178c6';

/**
 * Proposed canonical clause-hash serialization. Not an accepted standard until
 * independent review. wording_status is excluded: the hash covers the reviewed
 * text, not the approval flag.
 *
 * @param  array<string, mixed>  $template
 */
function puchCanonicalJson(array $template): string
{
    $payload = [
        'code' => $template['code'] ?? null,
        'version' => $template['version'] ?? null,
        'title' => $template['title'] ?? null,
        'clauses' => array_values(is_array($template['clauses'] ?? null) ? $template['clauses'] : []),
        'declaration' => $template['declaration'] ?? null,
        'signature_labels' => [
            'consenter' => is_array($template['signature_labels'] ?? null)
                ? ($template['signature_labels']['consenter'] ?? null)
                : null,
        ],
        'location' => $template['location'] ?? null,
        'minimum_signer_age' => $template['minimum_signer_age'] ?? null,
    ];

    return json_encode(puchCanonical($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

function puchCanonical(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }

    if (! array_is_list($value)) {
        ksort($value, SORT_STRING);
    }

    foreach ($value as $key => $item) {
        $value[$key] = puchCanonical($item);
    }

    return $value;
}

function puchShippedTemplate(): array
{
    $shipped = require config_path('rme_consent.php');

    return $shipped['registration_templates'][$shipped['registration_template']];
}

it('pins the proposed R2 version, approved-state flag and canonical clause SHA-256', function () {
    $template = puchShippedTemplate();
    $json = puchCanonicalJson($template);

    expect($template['code'])->toBe('PERSETUJUAN_UMUM')
        ->and($template['version'])->toBe(PUCH_PINNED_VERSION)
        ->and($template['wording_status'])->toBe('approved')
        ->and($template['location'])->toBe('Makassar')
        ->and($template['minimum_signer_age'])->toBe(18)
        ->and($json)->toBe(puchCanonicalJson($template))
        ->and($json)->not->toEndWith("\n")
        ->and(hash('sha256', $json))->toBe(PUCH_PINNED_SHA256)
        ->and(json_encode($template, JSON_UNESCAPED_UNICODE))->not->toContain('[DRAF')
        ->and($template['clauses'])->each->not->toContain('YA/TIDAK');
});

it('changes the canonical clause hash when material wording changes', function () {
    $template = puchShippedTemplate();
    $original = hash('sha256', puchCanonicalJson($template));

    $template['clauses'][1] .= ' Perubahan sintetis.';

    expect(hash('sha256', puchCanonicalJson($template)))->not->toBe($original)
        ->and($original)->toBe(PUCH_PINNED_SHA256);
});

it('does not treat PDF, R1 proposal-text or comparator-input hashes as the canonical clause hash', function () {
    expect(PUCH_PINNED_SHA256)
        ->not->toBe('3006d2e3cd798c92d6f4b83e65c1ef447a200f6d72161396d8b6a2897c9db54e')
        ->not->toBe('32f7b7c739ace390bb20f39b68fa8b30b76558170eb0cb5ffd7898e98dba633b')
        ->not->toBe('6a1587366c7e287f2af883b3894247d41b207cb630da677636b35552632b65ba')
        ->not->toBe('1f564f608aa30e2a6a4b4885bd0657cb1c0c7d80d377f4361ae9fe9c4e4faf89');
});

it('keeps the synthetic fixture out of config, app and resources', function () {
    $roots = [base_path('config'), base_path('app'), base_path('resources')];
    $hits = [];

    foreach ($roots as $root) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }
            $contents = file_get_contents($file->getPathname());
            if ($contents !== false && str_contains($contents, 'PERSETUJUAN_UMUM_SINTETIS')) {
                $hits[] = $file->getPathname();
            }
        }
    }

    expect($hits)->toBe([]);
});

it('keeps the draft marker out of the proposed R2 template text', function () {
    $template = puchShippedTemplate();
    $texts = array_merge(
        [
            $template['title'] ?? null,
            $template['declaration'] ?? null,
            $template['location'] ?? null,
            is_array($template['signature_labels'] ?? null) ? ($template['signature_labels']['consenter'] ?? null) : null,
        ],
        is_array($template['clauses'] ?? null) ? array_values($template['clauses']) : [],
    );

    foreach ($texts as $text) {
        expect($text)->toBeString()->not->toContain('[DRAF');
    }
});
