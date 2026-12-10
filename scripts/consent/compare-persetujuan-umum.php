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
|   MATCH_WHITESPACE_ONLY differs only in whitespace (normalisation the config
|                         header permits; still reported so a human sees it)
|   DIFF                  substantive difference — must be resolved
|   MISSING_IN_CONFIG     in the source, absent from the implementation
|   MISSING_IN_SOURCE     in the implementation, absent from the source
|
| Exit codes: 0 every element MATCH/MATCH_WHITESPACE_ONLY and no blocker;
|             1 any DIFF/MISSING, a draft marker, or a non-official source;
|             2 usage or parse error.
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

/** @return array<string,mixed> */
function cpu_compare(array $source, array $template, string $draftMarker): array
{
    $config = cpu_config_elements($template);
    $keys = array_unique(array_merge(array_keys($source), array_keys($config)));
    usort($keys, fn ($a, $b) => strcmp(cpu_sort_key($a), cpu_sort_key($b)));

    $rows = [];
    foreach ($keys as $k) {
        $src = $source[$k] ?? null;
        $cfg = array_key_exists($k, $config) && $config[$k] !== null ? (string) $config[$k] : null;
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
    foreach ($config as $k => $v) {
        if (is_string($v) && $draftMarker !== '' && str_contains($v, $draftMarker)) {
            $blockers[] = "implementation {$k} still carries the draft marker";
        }
    }
    foreach ($source as $k => $v) {
        if ($draftMarker !== '' && str_contains($v, $draftMarker)) {
            $blockers[] = "source {$k} carries the draft marker";
        }
        if (preg_match('/FIXTURE|BUKAN REDAKSI RESMI|SINTETIS/u', $v)) {
            $blockers[] = "source {$k} is labelled as a fixture/synthetic text — NOT the official wording";
        }
    }
    $blockers = array_values(array_unique($blockers));

    $ok = $blockers === [] && $rows !== []
        && array_reduce($rows, fn ($c, $r) => $c && in_array($r['status'], ['MATCH', 'MATCH_WHITESPACE_ONLY'], true), true);

    return [
        'template_code' => $template['code'] ?? null,
        'template_version' => $template['version'] ?? null,
        'wording_status' => $template['wording_status'] ?? null,
        'rows' => $rows,
        'blockers' => $blockers,
        'result' => $ok ? 'VERBATIM_MATCH' : 'NOT_MATCHING',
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
        fwrite(STDOUT, "RESULT={$report['result']} (evidence only — this is not an approval)\n");
    }

    return $report['result'] === 'VERBATIM_MATCH' ? 0 : 1;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    exit(cpu_main($_SERVER['argv']));
}
