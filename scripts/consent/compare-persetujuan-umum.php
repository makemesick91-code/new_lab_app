<?php

/*
|--------------------------------------------------------------------------
| compare-persetujuan-umum.php — source-to-implementation wording comparison
|--------------------------------------------------------------------------
|
| Read-only verification aid for OD-PVC-2 (General Consent / Persetujuan
| Umum). Given the clinic's approved wording as a plain-text file, it compares
| that text, element by element, with config/rme_consent.php
| registration_templates.PERSETUJUAN_UMUM and prints a sha256 per element.
|
| It does NOT write anything, does not boot Laravel, does not touch a database,
| does not approve anything and cannot change wording_status. A MATCH result is
| evidence for a human reviewer, never an approval.
|
| Usage:
|   php scripts/consent/compare-persetujuan-umum.php <approved-wording.txt>
|       [--config=<path to rme_consent.php>] [--template=PERSETUJUAN_UMUM] [--json]
|
| Source file format (UTF-8). Each element starts with a header line; the body
| is every following line up to the next header, with leading/trailing blank
| lines removed. Internal line breaks are part of the body.
|
|   @@TITLE
|   @@CLAUSE <n>            (n = positive integer, any order, no duplicates)
|   @@DECLARATION
|   @@SIGNER_LABEL <key>    (key = the config signature_labels key, e.g. consenter)
|   @@LOCATION
|
| Lines starting with "#" BEFORE the first header are comments.
|
| Per-element result:
|   MATCH                 byte-identical
|   MATCH_WHITESPACE_ONLY differs only in whitespace (incl. NBSP, tabs, padding);
|                         NOT a verbatim match — needs explicit human acceptance
|   DIFF                  substantive difference — must be resolved
|   MISSING_IN_CONFIG     in the source, absent from the implementation
|   MISSING_IN_SOURCE     in the implementation, absent from the source
|
| Overall RESULT and exit code (strictly fail-closed; first rule that applies wins):
|   NOT_MATCHING               exit 1  any DIFF/MISSING row, a draft marker, or a
|                                      fixture/synthetic/non-official label on
|                                      EITHER side
|   INCOMPLETE_STRUCTURE       exit 4  either side lacks the minimum structure of
|                                      the config contract: a title, at least one
|                                      clause, a declaration, at least one signer
|                                      label and a location (all non-empty)
|   WHITESPACE_ONLY_DIFFERENCE exit 3  every row MATCH/MATCH_WHITESPACE_ONLY with at
|                                      least one MATCH_WHITESPACE_ONLY
|   VERBATIM_MATCH             exit 0  every row byte-identical MATCH, nothing else
|   (usage or parse error)     exit 2
|
| Draft-marker and fixture-label detection is case-insensitive and tolerates
| dash variants (hyphen, en/em dash, minus) and NBSP/other Unicode spaces.
|
| wording_status does NOT affect the result: a VERBATIM_MATCH is possible while
| the template is still `pending`, because W1 (68sb) runs BEFORE owner approval.
| WORDING_STATUS is printed and must be recorded in the W1 evidence; this tool
| never changes it and never approves anything.
|
| SECURITY: --config=<path> is loaded with PHP `require`, i.e. EXECUTED. This is
| an operator-only CLI; point --config only at a trusted repository config file
| (default config/rme_consent.php). The wording file is only read as text.
*/

const HEADER_PATTERN = '/^@@(TITLE|CLAUSE|DECLARATION|SIGNER_LABEL|LOCATION)(?:[ \t]+(\S+))?[ \t]*$/u';

/** @return array{elements: array<string,string>, errors: list<string>} */
function cpu_parse_source(string $raw): array
{
    $errors = [];
    if (! mb_check_encoding($raw, 'UTF-8')) {
        return ['elements' => [], 'errors' => ['source is not valid UTF-8']];
    }
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
    $lines = preg_split('/\r\n|\n|\r/', $raw);

    $elements = [];
    $current = null;
    $buffer = [];
    $flush = function () use (&$current, &$buffer, &$elements, &$errors): void {
        if ($current === null) {
            return;
        }
        while ($buffer !== [] && trim($buffer[0]) === '') {
            array_shift($buffer);
        }
        while ($buffer !== [] && trim($buffer[count($buffer) - 1]) === '') {
            array_pop($buffer);
        }
        if (array_key_exists($current, $elements)) {
            $errors[] = "duplicate element {$current}";
        }
        $elements[$current] = implode("\n", $buffer);
        $buffer = [];
    };

    foreach ($lines as $no => $line) {
        if (str_starts_with($line, '@@')) {
            if (! preg_match(HEADER_PATTERN, $line, $m)) {
                $errors[] = 'line '.($no + 1).': unrecognised header';

                continue;
            }
            $flush();
            $kind = $m[1];
            $arg = $m[2] ?? null;
            if ($kind === 'CLAUSE') {
                if ($arg === null || ! ctype_digit($arg) || (int) $arg < 1) {
                    $errors[] = 'line '.($no + 1).': CLAUSE needs a positive integer';
                    $current = null;

                    continue;
                }
                $current = 'clause.'.(int) $arg;
            } elseif ($kind === 'SIGNER_LABEL') {
                if ($arg === null) {
                    $errors[] = 'line '.($no + 1).': SIGNER_LABEL needs a key';
                    $current = null;

                    continue;
                }
                $current = 'signer_label.'.$arg;
            } else {
                if ($arg !== null) {
                    $errors[] = 'line '.($no + 1).": {$kind} takes no argument";
                }
                $current = strtolower($kind);
            }

            continue;
        }
        if ($current === null) {
            if (trim($line) !== '' && ! str_starts_with($line, '#')) {
                $errors[] = 'line '.($no + 1).': text before the first header';
            }

            continue;
        }
        $buffer[] = $line;
    }
    $flush();

    foreach ($elements as $key => $body) {
        if ($body === '') {
            $errors[] = "element {$key} is empty";
        }
    }

    return ['elements' => $elements, 'errors' => $errors];
}

/** @return array<string,?string> */
function cpu_config_elements(array $template): array
{
    $out = ['title' => $template['title'] ?? null];
    foreach (($template['clauses'] ?? []) as $n => $text) {
        $out['clause.'.(int) $n] = $text;
    }
    $out['declaration'] = $template['declaration'] ?? null;
    foreach (($template['signature_labels'] ?? []) as $k => $text) {
        $out['signer_label.'.$k] = $text;
    }
    $out['location'] = $template['location'] ?? null;

    return $out;
}

function cpu_ws(string $s): string
{
    return trim(preg_replace('/\s+/u', ' ', $s));
}

function cpu_sort_key(string $k): string
{
    $rank = ['title' => 0, 'clause' => 1, 'declaration' => 2, 'signer_label' => 3, 'location' => 4];
    [$kind, $arg] = array_pad(explode('.', $k, 2), 2, '');

    return sprintf('%d-%08d-%s', $rank[$kind] ?? 9, ctype_digit($arg) ? (int) $arg : 0, $arg);
}

/** Folds case, dash variants and Unicode spaces so marker detection is not defeated by typography. */
function cpu_fold(string $s): string
{
    // Format characters (zero-width space/joiner, BOM, bidi controls) are invisible and must not hide a
    // draft marker or fixture label from detection. This folding is used for detection only; the
    // byte-for-byte element comparison is unaffected, so such characters still prevent a match.
    $s = preg_replace('/\p{Cf}+/u', '', $s);
    $s = preg_replace('/[\x{2010}-\x{2015}\x{2212}\x{FE58}\x{FE63}\x{FF0D}]/u', '-', $s);
    $s = preg_replace('/[\s\x{00A0}\x{2007}\x{202F}\x{FEFF}]+/u', ' ', $s);

    return mb_strtolower($s, 'UTF-8');
}

function cpu_has_draft_marker(string $text, string $draftMarker): bool
{
    $folded = cpu_fold($text);
    if (trim($draftMarker) !== '' && str_contains($folded, cpu_fold($draftMarker))) {
        return true;
    }

    return (bool) preg_match('/\[\s*draf\b/u', $folded);
}

function cpu_has_fixture_label(string $text): bool
{
    return (bool) preg_match('/fixture|bukan[ -]*redaksi[ -]*resmi|sintetis|bukan[ -]*teks[ -]*klinis/u', cpu_fold($text));
}

/** @return list<string> minimum structure of the config contract, checked on one side */
function cpu_structure_issues(string $side, array $elements): array
{
    $present = fn (string $k): bool => isset($elements[$k]) && is_string($elements[$k]) && trim($elements[$k]) !== '';
    $issues = [];
    foreach (['title', 'declaration', 'location'] as $k) {
        if (! $present($k)) {
            $issues[] = "{$side} has no non-empty {$k}";
        }
    }
    foreach (['clause.' => 'clause', 'signer_label.' => 'signer label'] as $prefix => $label) {
        $keys = array_filter(array_keys($elements), fn ($k) => str_starts_with($k, $prefix));
        if ($keys === []) {
            $issues[] = "{$side} has no {$label}";
        }
        foreach ($keys as $k) {
            if (! $present($k)) {
                $issues[] = "{$side} {$k} is empty or not text";
            }
        }
    }

    return $issues;
}

/** @return array<string,mixed> */
function cpu_compare(array $source, array $template, string $draftMarker): array
{
    $config = cpu_config_elements($template);
    $keys = array_unique(array_merge(array_keys($source), array_keys($config)));
    usort($keys, fn ($a, $b) => strcmp(cpu_sort_key($a), cpu_sort_key($b)));

    $rows = [];
    foreach ($keys as $k) {
        $src = $source[$k] ?? null;
        $cfg = array_key_exists($k, $config) && is_string($config[$k]) ? $config[$k] : null;
        if ($src === null) {
            $status = 'MISSING_IN_SOURCE';
        } elseif ($cfg === null) {
            $status = 'MISSING_IN_CONFIG';
        } elseif ($src === $cfg) {
            $status = 'MATCH';
        } elseif (cpu_ws($src) === cpu_ws($cfg)) {
            $status = 'MATCH_WHITESPACE_ONLY';
        } else {
            $status = 'DIFF';
        }
        $rows[] = [
            'element' => $k,
            'status' => $status,
            'source_sha256' => $src === null ? null : hash('sha256', $src),
            'config_sha256' => $cfg === null ? null : hash('sha256', $cfg),
        ];
    }

    $blockers = [];
    foreach (['implementation' => $config, 'source' => $source] as $side => $elements) {
        foreach ($elements as $k => $v) {
            if (! is_string($v)) {
                continue;
            }
            if (cpu_has_draft_marker($v, $draftMarker)) {
                $blockers[] = "{$side} {$k} carries the draft marker";
            }
            if (cpu_has_fixture_label($v)) {
                $blockers[] = "{$side} {$k} is labelled as a fixture/synthetic text — NOT the official wording";
            }
        }
    }
    $blockers = array_values(array_unique($blockers));

    $structureIssues = array_merge(
        cpu_structure_issues('implementation', $config),
        cpu_structure_issues('source', $source),
    );

    $statuses = array_column($rows, 'status');
    $allMatchOrWs = $rows !== [] && array_diff($statuses, ['MATCH', 'MATCH_WHITESPACE_ONLY']) === [];

    if ($blockers !== [] || ! $allMatchOrWs) {
        $result = 'NOT_MATCHING';
    } elseif ($structureIssues !== []) {
        $result = 'INCOMPLETE_STRUCTURE';
    } elseif (in_array('MATCH_WHITESPACE_ONLY', $statuses, true)) {
        $result = 'WHITESPACE_ONLY_DIFFERENCE';
    } else {
        $result = 'VERBATIM_MATCH';
    }

    return [
        'template_code' => $template['code'] ?? null,
        'template_version' => $template['version'] ?? null,
        'wording_status' => $template['wording_status'] ?? null,
        'rows' => $rows,
        'blockers' => $blockers,
        'structure_issues' => $structureIssues,
        'result' => $result,
    ];
}

function cpu_main(array $argv): int
{
    $args = array_slice($argv, 1);
    $opts = ['config' => dirname(__DIR__, 2).'/config/rme_consent.php', 'template' => 'PERSETUJUAN_UMUM', 'json' => false];
    $positional = [];
    foreach ($args as $a) {
        if ($a === '--json') {
            $opts['json'] = true;
        } elseif (preg_match('/^--(config|template)=(.+)$/', $a, $m)) {
            $opts[$m[1]] = $m[2];
        } elseif (str_starts_with($a, '--')) {
            fwrite(STDERR, "unknown option {$a}\n");

            return 2;
        } else {
            $positional[] = $a;
        }
    }
    if (count($positional) !== 1) {
        fwrite(STDERR, "usage: php scripts/consent/compare-persetujuan-umum.php <approved-wording.txt> [--config=] [--template=] [--json]\n");

        return 2;
    }
    $sourcePath = $positional[0];
    if (! is_file($sourcePath) || ! is_readable($sourcePath)) {
        fwrite(STDERR, "source not readable: {$sourcePath}\n");

        return 2;
    }
    if (! is_file($opts['config']) || ! is_readable($opts['config'])) {
        fwrite(STDERR, "config not readable: {$opts['config']}\n");

        return 2;
    }
    $raw = file_get_contents($sourcePath);
    if ($raw === false) {
        fwrite(STDERR, "source read failed\n");

        return 2;
    }
    $registry = require $opts['config'];
    $template = $registry['registration_templates'][$opts['template']] ?? null;
    if (! is_array($template)) {
        fwrite(STDERR, "template {$opts['template']} not found in config\n");

        return 2;
    }
    $parsed = cpu_parse_source($raw);
    if ($parsed['errors'] !== []) {
        fwrite(STDERR, "source parse errors:\n  - ".implode("\n  - ", $parsed['errors'])."\n");

        return 2;
    }
    $report = cpu_compare($parsed['elements'], $template, (string) ($registry['draft_marker'] ?? ''));
    $report['source_file_sha256'] = hash('sha256', $raw);

    if ($opts['json']) {
        fwrite(STDOUT, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
    } else {
        fwrite(STDOUT, "SOURCE_FILE_SHA256={$report['source_file_sha256']}\n");
        fwrite(STDOUT, "TEMPLATE={$report['template_code']} VERSION={$report['template_version']} WORDING_STATUS={$report['wording_status']}\n");
        foreach ($report['rows'] as $r) {
            fwrite(STDOUT, sprintf("%-22s %-22s src=%s cfg=%s\n", $r['element'], $r['status'], $r['source_sha256'] ?? '-', $r['config_sha256'] ?? '-'));
        }
        foreach ($report['blockers'] as $b) {
            fwrite(STDOUT, "BLOCKER: {$b}\n");
        }
        foreach ($report['structure_issues'] as $i) {
            fwrite(STDOUT, "STRUCTURE: {$i}\n");
        }
        fwrite(STDOUT, "RESULT={$report['result']} (evidence only — this is not an approval)\n");
    }

    return match ($report['result']) {
        'VERBATIM_MATCH' => 0,
        'WHITESPACE_ONLY_DIFFERENCE' => 3,
        'INCOMPLETE_STRUCTURE' => 4,
        default => 1,
    };
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    exit(cpu_main($_SERVER['argv']));
}
