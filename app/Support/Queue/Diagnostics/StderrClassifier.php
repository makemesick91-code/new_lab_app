<?php

declare(strict_types=1);

namespace App\Support\Queue\Diagnostics;

/**
 * R2-2 LOG-A G3 (68ma §3.1) — classifies process stderr by a PREFIX-ONLY registry
 * over its first line. There are no captures, so the path after
 * "I/O Error: Couldn't open file '…'" is never kept. Only sizes and the class
 * leave this method.
 */
final class StderrClassifier
{
    public const EMPTY = 'EMPTY';

    public const UNCLASSIFIED = 'UNCLASSIFIED';

    private const MAX_LINES = 9999;

    /** @var array<string, string> prefix => class */
    private const REGISTRY = [
        'Syntax Error' => 'S1',
        'Syntax Warning' => 'S2',
        'I/O Error' => 'S3',
        'Command Line Error' => 'S4',
        'Internal Error' => 'S5',
        'Permission Error' => 'S6',
    ];

    /**
     * @return array{stderr_bytes: int, stderr_lines: int, stderr_class: string}
     */
    public function describe(string $stderr): array
    {
        $trimmed = trim($stderr);
        $lines = $trimmed === '' ? 0 : substr_count($trimmed, "\n") + 1;

        return [
            'stderr_bytes' => strlen($stderr),
            'stderr_lines' => min($lines, self::MAX_LINES),
            'stderr_class' => $this->classify($trimmed),
        ];
    }

    private function classify(string $trimmed): string
    {
        if ($trimmed === '') {
            return self::EMPTY;
        }

        $first = substr($trimmed, 0, 64);

        foreach (self::REGISTRY as $prefix => $class) {
            if (str_starts_with($first, $prefix)) {
                return $class;
            }
        }

        return self::UNCLASSIFIED;
    }
}
