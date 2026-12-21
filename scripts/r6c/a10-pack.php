<?php

declare(strict_types=1);

/*
| DMS-SPN4-READY-PILOT-1 R6-C — A10 pack maintenance (OD-R6-2 v20 A10).
|
|   php scripts/r6c/a10-pack.php --check
|   php scripts/r6c/a10-pack.php --write
*/

require __DIR__.'/lib/R6cA10Pack.php';

$mode = $argv[1] ?? '';
if (! in_array($mode, ['--check', '--write'], true) || isset($argv[2])) {
    fwrite(STDERR, "usage: a10-pack.php --check|--write\n");
    exit(2);
}

try {
    $pack = R6cA10Pack::default();
    if ($mode === '--write') {
        $pack->write();
    }
    $findings = $pack->check();
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, 'R6C A10 PACK: ERROR '.$e->getMessage()."\n");
    exit(2);
}

foreach ($pack->sums() as $file => $sum) {
    fwrite(STDOUT, $sum.'  '.$file."\n");
}
foreach ($findings as $finding) {
    fwrite(STDOUT, 'FINDING '.$finding."\n");
}
fwrite(STDOUT, 'R6C A10 PACK: '.($findings === [] ? 'PASS' : 'FAIL ('.count($findings).' findings)')."\n");
exit($findings === [] ? 0 : 1);
