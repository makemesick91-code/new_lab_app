<?php

declare(strict_types=1);

/*
| DMS-SPN4-READY-PILOT-1 R6-C — write-set snapshot tool entry point (OD-R6-2 v19 §5.8).
|
|   php scripts/r6c/snapshot.php sql                       the snapshot SQL pack, on stdout
|   php scripts/r6c/snapshot.php inverse <before> <after>  inverse proof: the diff is empty
|   php scripts/r6c/snapshot.php forward <before> <after>  forward proof: every difference is inside the D-cat scope
|
| The SQL pack runs on R6-C1 only, as the bootstrap superuser, in the B1
| read-only form (§5.1):
|   php scripts/r6c/snapshot.php sql | env PGOPTIONS='-c default_transaction_read_only=on' \
|     <pg16 bin>/psql -X -q -At -v ON_ERROR_STOP=1 --single-transaction -d <database> -f - > before.snap
|
| Exit 0 PASS (or SQL emitted), 1 FAIL (findings printed), 2 usage or input
| error. No database connection; does not load the application.
*/

require __DIR__.'/lib/R6cSnapshot.php';

$usage = "usage: snapshot.php sql | snapshot.php inverse|forward <before.snap> <after.snap>\n";
$mode = $argv[1] ?? null;

try {
    $tool = R6cSnapshot::committed();
    if ($mode === 'sql' && count($argv) === 2) {
        fwrite(STDOUT, $tool->sql());
        exit(0);
    }
    if (! in_array($mode, ['inverse', 'forward'], true) || count($argv) !== 4) {
        fwrite(STDERR, $usage);
        exit(2);
    }
    $before = @file_get_contents($argv[2]);
    $after = @file_get_contents($argv[3]);
    if ($before === false || $after === false) {
        throw new InvalidArgumentException('snapshot file unreadable.');
    }
    $findings = $mode === 'inverse' ? $tool->inverseProof($before, $after) : $tool->forwardProof($before, $after);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, 'R6C SNAPSHOT: ERROR '.$e->getMessage()."\n");
    exit(2);
}

fwrite(STDOUT, 'R6C SNAPSHOT: '.$mode.' proof; column map sha256 '.$tool->mapSha256().'; exclusion list sha256 '.$tool->exclusionSha256()."\n");
foreach ($findings as $finding) {
    fwrite(STDOUT, 'FINDING '.$finding."\n");
}
fwrite(STDOUT, 'R6C SNAPSHOT: '.($findings === [] ? 'PASS' : 'FAIL ('.count($findings).' findings)')."\n");
exit($findings === [] ? 0 : 1);
