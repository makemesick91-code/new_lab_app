<?php

declare(strict_types=1);

/*
| DMS-SPN4-READY-PILOT-1 R6-C PR-4 — generator G entry point (OD-R6-2 v20 §6.1
| and §11.3 item 3(a)). Effective successor sha256
| cbb6b14a155b3ca72ada3d99bc36a319759b29dc83afc79cee488872b26c19d0.
|
|   php scripts/r6c/generator-g.php --check
|   php scripts/r6c/generator-g.php --extract --input=<print.sql> [--output=<extracted.sql>]
|   php scripts/r6c/generator-g.php --pass2 --bindings=<bindings.json> --out-dir=<dir>
|   php scripts/r6c/generator-g.php --regenerate --bindings=<bindings.json> --neither=<sha256> --output=<inverse.sql> [--restrict-key=<key>]
|
| Exit 0 PASS, 1 FAIL (extraction refusal or a self-check finding), 2 usage
| or bindings error. No Laravel bootstrap, no environment file, no database
| connection. Does not implement pass 1, REASSIGN, host scripts or the window.
*/

require __DIR__.'/lib/R6cGeneratorG.php';

$options = getopt('', ['check', 'extract', 'pass2', 'regenerate', 'input:', 'output:', 'bindings:', 'out-dir:', 'neither:', 'restrict-key:'], $rest);
$modes = array_values(array_filter(
    ['check', 'extract', 'pass2', 'regenerate'],
    static fn (string $mode): bool => array_key_exists($mode, $options)
));
if (count($modes) !== 1 || isset($argv[$rest])) {
    usage();
}
$mode = $modes[0];

try {
    if ($mode === 'check') {
        refuseExtra(['check']);
        $findings = R6cGeneratorG::check();
        foreach ($findings as $finding) {
            fwrite(STDOUT, 'FINDING '.$finding."\n");
        }
        fwrite(STDOUT, 'R6C GENERATOR G: '.($findings === [] ? 'PASS' : 'FAIL ('.count($findings).' findings)')."\n");
        exit($findings === [] ? 0 : 1);
    }
    if ($mode === 'extract') {
        refuseExtra(['extract', 'input', 'output']);
        $text = readFileOption('input');
        $extracted = R6cGeneratorG::extractPrintSql($text);
        if (isset($options['output'])) {
            writeFileOption($options['output'], $extracted['text']);
        }
        fwrite(STDOUT, 'R6C GENERATOR G: full_sha256 '.$extracted['full_sha256']."\n");
        fwrite(STDOUT, 'R6C GENERATOR G: extracted_sha256 '.$extracted['extracted_sha256']."\n");
        fwrite(STDOUT, 'R6C GENERATOR G: lines '.count($extracted['lines'])."\n");
        fwrite(STDOUT, "R6C GENERATOR G: PASS\n");
        exit(0);
    }
    if ($mode === 'pass2') {
        refuseExtra(['pass2', 'bindings', 'out-dir']);
        if (! is_string($options['out-dir'] ?? null)) {
            usage();
        }
        $files = R6cGeneratorG::pass2(readBindings($options['bindings']));
        $dir = $options['out-dir'];
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new InvalidArgumentException('output directory was not created.');
        }
        foreach (['F', 'T', 'F-held', 'T-held'] as $variant) {
            writeFileOption($dir.'/'.$variant.'.sql', $files[$variant]);
            fwrite(STDOUT, 'R6C GENERATOR G: '.$variant.' sha256 '.hash('sha256', $files[$variant])."\n");
        }
        fwrite(STDOUT, "R6C GENERATOR G: PASS\n");
        exit(0);
    }
    refuseExtra(['regenerate', 'bindings', 'neither', 'output', 'restrict-key']);
    if (! is_string($options['neither'] ?? null) || ! is_string($options['output'] ?? null)) {
        usage();
    }
    $key = $options['restrict-key'] ?? null;
    $inverse = R6cGeneratorG::regenerateInverse(readBindings($options['bindings']), $options['neither'], is_string($key) ? $key : null);
    writeFileOption($options['output'], $inverse);
    fwrite(STDOUT, 'R6C GENERATOR G: inverse sha256 '.hash('sha256', $inverse)."\n");
    fwrite(STDOUT, "R6C GENERATOR G: PASS\n");
    exit(0);
} catch (R6cGeneratorGRefusal $e) {
    fwrite(STDERR, 'R6C GENERATOR G: FAIL '.$e->getMessage()."\n");
    exit(1);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, 'R6C GENERATOR G: ERROR '.$e->getMessage()."\n");
    exit(2);
} catch (Throwable $e) {
    fwrite(STDERR, "R6C GENERATOR G: ERROR internal error (input not processable).\n");
    exit(2);
}

/** @param  list<string>  $allowed */
function refuseExtra(array $allowed): void
{
    global $options;
    $extra = array_diff(array_keys($options), $allowed);
    if ($extra !== []) {
        usage();
    }
}

function readFileOption(string $name): string
{
    global $options;
    if (! is_string($options[$name] ?? null)) {
        usage();
    }
    $text = @file_get_contents($options[$name]);
    if ($text === false) {
        throw new InvalidArgumentException($name.' unreadable.');
    }

    return $text;
}

/** @return array<string, mixed> */
function readBindings(mixed $path): array
{
    if (! is_string($path)) {
        usage();
    }
    $raw = @file_get_contents($path);
    if ($raw === false) {
        throw new InvalidArgumentException('bindings unreadable.');
    }
    $decoded = json_decode($raw, true);
    if (! is_array($decoded)) {
        throw new InvalidArgumentException('bindings are not a JSON object.');
    }

    return $decoded;
}

function writeFileOption(string $path, string $text): void
{
    if (file_put_contents($path, $text) === false) {
        throw new InvalidArgumentException('output unwritable.');
    }
}

function usage(): never
{
    fwrite(STDERR, "usage: generator-g.php --check | --extract --input=<print.sql> [--output=<extracted.sql>] | --pass2 --bindings=<bindings.json> --out-dir=<dir> | --regenerate --bindings=<bindings.json> --neither=<sha256> --output=<inverse.sql> [--restrict-key=<key>]\n");
    exit(2);
}
