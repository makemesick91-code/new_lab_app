<?php

declare(strict_types=1);

/*
| DMS-SPN4-READY-PILOT-1 R6-C — pinned assertion body maintenance (OD-R6-2 v20 §6.2, §6.4).
| Effective successor sha256
| cbb6b14a155b3ca72ada3d99bc36a319759b29dc83afc79cee488872b26c19d0.
|
|   php scripts/r6c/assertion-bodies.php --check
|   php scripts/r6c/assertion-bodies.php --write
*/

require __DIR__.'/lib/R6cAssertionBodies.php';

$mode = $argv[1] ?? '';
if (! in_array($mode, ['--check', '--write'], true) || isset($argv[2])) {
    fwrite(STDERR, "usage: assertion-bodies.php --check|--write\n");
    exit(2);
}

try {
    if ($mode === '--write') {
        R6cAssertionBodies::writeSums();
    }
    $findings = R6cAssertionBodies::check();
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, 'R6C ASSERTION BODIES: ERROR '.$e->getMessage()."\n");
    exit(2);
}

foreach (R6cAssertionBodies::sums() as $file => $sum) {
    fwrite(STDOUT, $sum.'  '.$file."\n");
}
foreach ($findings as $finding) {
    fwrite(STDOUT, 'FINDING '.$finding."\n");
}
fwrite(STDOUT, 'R6C ASSERTION BODIES: '.($findings === [] ? 'PASS' : 'FAIL ('.count($findings).' findings)')."\n");
exit($findings === [] ? 0 : 1);
