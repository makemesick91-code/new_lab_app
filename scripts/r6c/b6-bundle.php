<?php

declare(strict_types=1);

/*
| DMS-SPN4-READY-PILOT-1 R6-C PR-8 — B6 staging bundle entry point (OD-R6-2
| v20 B6 and §6.6 path 2). Effective successor sha256
| cbb6b14a155b3ca72ada3d99bc36a319759b29dc83afc79cee488872b26c19d0.
|
|   php scripts/r6c/b6-bundle.php --check
|   php scripts/r6c/b6-bundle.php --check --bundle=<dir>
|   php scripts/r6c/b6-bundle.php --fixture --out=<dir>
|   php scripts/r6c/b6-bundle.php --stage --from=<fixture> --out=<dir>
|
| Exit 0 PASS, 1 FAIL, 2 usage or input error. No Laravel bootstrap, no
| environment file, no database connection. Does not create a production
| window directory and does not touch a host.
*/

require __DIR__.'/lib/R6cB6Bundle.php';

$options = getopt('', ['check', 'fixture', 'stage', 'bundle:', 'from:', 'out:'], $rest);
$modes = array_values(array_filter(
    ['check', 'fixture', 'stage'],
    static fn (string $mode): bool => array_key_exists($mode, $options)
));
if (count($modes) !== 1 || isset($argv[$rest])) {
    usage();
}
$mode = $modes[0];

try {
    if ($mode === 'check') {
        refuseExtra(['check', 'bundle']);
        if (isset($options['bundle'])) {
            if (! is_string($options['bundle'])) {
                usage();
            }
            $findings = R6cB6Bundle::check($options['bundle']);
        } else {
            $findings = R6cB6Bundle::selfCheck();
        }
        foreach ($findings as $finding) {
            fwrite(STDOUT, 'FINDING '.$finding."\n");
        }
        fwrite(STDOUT, 'R6C B6 BUNDLE: '.($findings === [] ? 'PASS' : 'FAIL ('.count($findings).' findings)')."\n");
        exit($findings === [] ? 0 : 1);
    }
    if ($mode === 'fixture') {
        refuseExtra(['fixture', 'out']);
        if (! is_string($options['out'] ?? null)) {
            usage();
        }
        R6cB6Bundle::writeSyntheticFixture($options['out']);
        fwrite(STDOUT, "R6C B6 BUNDLE: PASS\n");
        exit(0);
    }
    refuseExtra(['stage', 'from', 'out']);
    if (! is_string($options['from'] ?? null) || ! is_string($options['out'] ?? null)) {
        usage();
    }
    R6cB6Bundle::stage($options['from'], $options['out']);
    fwrite(STDOUT, "R6C B6 BUNDLE: PASS\n");
    exit(0);
} catch (R6cB6BundleRefusal $e) {
    fwrite(STDERR, 'R6C B6 BUNDLE: FAIL '.$e->getMessage()."\n");
    exit(1);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, 'R6C B6 BUNDLE: ERROR '.$e->getMessage()."\n");
    exit(2);
} catch (Throwable $e) {
    fwrite(STDERR, "R6C B6 BUNDLE: ERROR internal error (input not processable).\n");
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

function usage(): never
{
    fwrite(STDERR, "usage: b6-bundle.php --check [--bundle=<dir>] | --fixture --out=<dir> | --stage --from=<fixture> --out=<dir>\n");
    exit(2);
}
