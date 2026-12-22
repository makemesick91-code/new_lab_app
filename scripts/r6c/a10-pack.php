<?php

declare(strict_types=1);

/*
| DMS-SPN4-READY-PILOT-1 R6-C — A10 independent verification pack maintenance
| (OD-R6-2 v20 A10, sha256 cbb6b14a155b3ca72ada3d99bc36a319759b29dc83afc79cee488872b26c19d0).
|
|   php scripts/r6c/a10-pack.php --check   exit 0 when the pack equals the rendering of its body, the body
|                                          matches the runtime privilege registry and the committed D-cat
|                                          digest, the body passes the static lint and SHA256SUMS is current; 1 otherwise
|   php scripts/r6c/a10-pack.php --write   regenerate the body, pack and SHA256SUMS
|
| No database connection; does not load the application. Running a pack is the operator's step (§5.1).
*/

require __DIR__.'/lib/R6cA10Pack.php';

$mode = $argv[1] ?? '';
if (! in_array($mode, ['--check', '--write'], true) || isset($argv[2])) {
    fwrite(STDERR, "usage: a10-pack.php --check|--write\n");
    exit(2);
}

try {
    $packs = R6cA10Pack::default();
    if ($mode === '--write') {
        $packs->write();
    }
    $findings = $packs->check();
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, 'R6C A10 PACK: ERROR '.$e->getMessage()."\n");
    exit(2);
}

foreach ($packs->sums() as $file => $sum) {
    fwrite(STDOUT, $sum.'  '.$file."\n");
}
foreach ($findings as $finding) {
    fwrite(STDOUT, 'FINDING '.$finding."\n");
}
fwrite(STDOUT, 'R6C A10 PACK: '.($findings === [] ? 'PASS' : 'FAIL ('.count($findings).' findings)')."\n");
exit($findings === [] ? 0 : 1);
