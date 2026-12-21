<?php

declare(strict_types=1);

/*
| DMS-SPN4-READY-PILOT-1 R6-C — lint L entry point (OD-R6-2 v20 §6.5).
| Effective successor sha256
| cbb6b14a155b3ca72ada3d99bc36a319759b29dc83afc79cee488872b26c19d0.
|
|   php scripts/r6c/lint-l.php --variant=F|T|F-held|T-held --context=<context.json> <artefact.sql>
|
| Exit 0 PASS, 1 FAIL (findings printed, by row and statement number, never the
| statement text), 2 usage or context error. Read-only; no database connection;
| does not load the application.
*/

require __DIR__.'/lib/R6cLintL.php';

$options = getopt('', ['variant:', 'context:'], $rest);
$file = $argv[$rest] ?? null;
if (! is_string($options['variant'] ?? null) || ! is_string($options['context'] ?? null) || ! is_string($file) || isset($argv[$rest + 1])) {
    fwrite(STDERR, "usage: lint-l.php --variant=F|T|F-held|T-held --context=<context.json> <artefact.sql>\n");
    exit(2);
}

try {
    $lint = R6cLintL::fromContextFile($options['context']);
    $sql = @file_get_contents($file);
    if ($sql === false) {
        throw new InvalidArgumentException('artefact unreadable.');
    }
    $findings = $lint->lint($sql, $options['variant']);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, 'R6C LINT L: ERROR '.$e->getMessage()."\n");
    exit(2);
} catch (Throwable $e) {
    // Fail closed on anything else (review 68st L-2): exit 2, no stack trace, no statement text.
    fwrite(STDERR, "R6C LINT L: ERROR internal error (context or artefact not processable).\n");
    exit(2);
}

fwrite(STDOUT, 'R6C LINT L: variant '.$options['variant'].' sha256 '.hash('sha256', $sql)."\n");
foreach ($findings as $finding) {
    fwrite(STDOUT, 'FINDING '.$finding."\n");
}
fwrite(STDOUT, 'R6C LINT L: '.($findings === [] ? 'PASS' : 'FAIL ('.count($findings).' findings)')."\n");
exit($findings === [] ? 0 : 1);
