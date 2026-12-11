<?php

declare(strict_types=1);

/*
| DMS-SPN4-READY-PILOT-1 R6-C — catalog digest pack maintenance (OD-R6-2 v19 §5).
|
|   php scripts/r6c/digest-pack.php --check   exit 0 when every pack equals the rendering of its body, every body
|                                             passes the static lint and SHA256SUMS is current; 1 otherwise
|   php scripts/r6c/digest-pack.php --write   regenerate the packs and SHA256SUMS from the bodies
|
| No database connection; does not load the application. Running a pack is the operator's step (§5.1).
*/

require __DIR__.'/lib/R6cDigestPack.php';

$mode = $argv[1] ?? '';
if (! in_array($mode, ['--check', '--write'], true) || isset($argv[2])) {
    fwrite(STDERR, "usage: digest-pack.php --check|--write\n");
    exit(2);
}

try {
    $packs = R6cDigestPack::default();
    if ($mode === '--write') {
        $packs->write();
    }
    $findings = $packs->check();
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, 'R6C DIGEST PACK: ERROR '.$e->getMessage()."\n");
    exit(2);
}

foreach ($packs->sums() as $file => $sum) {
    fwrite(STDOUT, $sum.'  '.$file."\n");
}
foreach ($findings as $finding) {
    fwrite(STDOUT, 'FINDING '.$finding."\n");
}
fwrite(STDOUT, 'R6C DIGEST PACK: '.($findings === [] ? 'PASS' : 'FAIL ('.count($findings).' findings)')."\n");
exit($findings === [] ? 0 : 1);
