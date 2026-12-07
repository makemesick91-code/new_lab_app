<?php

declare(strict_types=1);

namespace App\Support\Queue\Diagnostics;

/**
 * R2-2 (68m4 §2.4.3 F13, AC-R22-16/-29) — identifiers are taken from a
 * PostgreSQL driver message ONLY through anchored per-SQLSTATE templates, and
 * each capture must also be a registry identifier (or a fixed type name). No
 * message text is ever stored: a value-bearing position (22P02's quoted value)
 * is matched and never captured. A non-English or unknown message is a
 * TEMPLATE_MISMATCH, so a foreign server locale fails closed.
 */
final class PgDriverMessageRegistry
{
    public const MAX_LINE_BYTES = 1024;

    private const PREFIX = '/^SQLSTATE\[(?<state>[0-9A-Z]{5})\]: [A-Za-z ]{1,64}: [0-9]{1,5} ERROR:  (?<body>.*)$/';

    /** @var array<string, string> */
    private const TEMPLATES = [
        '23505' => '/^duplicate key value violates unique constraint "(?<constraint>[^"]{1,63})"$/',
        '23502' => '/^null value in column "(?<column>[^"]{1,63})" of relation "(?<relation>[^"]{1,63})" violates not-null constraint$/',
        '23514' => '/^new row for relation "(?<relation>[^"]{1,63})" violates check constraint "(?<constraint>[^"]{1,63})"$/',
        '23503' => '/^(?:insert or update|update or delete) on table "(?<relation>[^"]{1,63})" violates foreign key constraint "(?<constraint>[^"]{1,63})"(?: on table "(?<relation2>[^"]{1,63})")?$/',
        '22P02' => '/^invalid input syntax for type (?<type>[a-z ]{1,32}): "[^\n]*"$/',
        '22001' => '/^value too long for type (?<type>character varying|character)\((?<length>[0-9]{1,8})\)$/',
        '42703' => '/^column "(?<column>[^"]{1,63})" (?:of relation "(?<relation>[^"]{1,63})" )?does not exist$/',
        '42P01' => '/^relation "(?<relation>[^"]{1,63})" does not exist$/',
    ];

    /** SQLSTATEs whose message holds nothing worth keeping. */
    private const SQLSTATE_ONLY = ['40P01', '40001', '55P03', '57014', '25P02'];

    private const TYPES = [
        'bigint', 'integer', 'smallint', 'uuid', 'boolean', 'numeric', 'date', 'json', 'jsonb', 'text', 'real',
        'double precision', 'timestamp without time zone', 'timestamp with time zone', 'time without time zone',
        'time with time zone', 'interval', 'inet', 'bytea', 'character varying', 'character',
    ];

    private const ORDER = ['relation', 'relation2', 'column', 'constraint', 'type', 'length'];

    public function __construct(private readonly SchemaIdentifierLookup $identifiers) {}

    /**
     * @return array{value: string|null, omitted: string|null}
     *                                                         value: e.g. `relation=x constraint=y`, or null when nothing is kept
     */
    public function identifiers(?string $sqlstate, string $driverMessage): array
    {
        if ($sqlstate === null) {
            return ['value' => null, 'omitted' => DescriptorReason::TEMPLATE_MISMATCH];
        }

        if (in_array($sqlstate, self::SQLSTATE_ONLY, true) || str_starts_with($sqlstate, '08')) {
            return ['value' => null, 'omitted' => null];
        }

        $template = self::TEMPLATES[$sqlstate] ?? null;
        if ($template === null) {
            return ['value' => null, 'omitted' => DescriptorReason::TEMPLATE_MISMATCH];
        }

        $line = substr((string) strtok($driverMessage, "\n"), 0, self::MAX_LINE_BYTES);

        $prefix = @preg_match(self::PREFIX, $line, $outer);
        if ($prefix === false || preg_last_error() !== PREG_NO_ERROR) {
            return ['value' => null, 'omitted' => DescriptorReason::INVALID];
        }
        if ($prefix !== 1 || $outer['state'] !== $sqlstate) {
            return ['value' => null, 'omitted' => DescriptorReason::TEMPLATE_MISMATCH];
        }

        $matched = @preg_match($template, $outer['body'], $m);
        if ($matched === false || preg_last_error() !== PREG_NO_ERROR) {
            return ['value' => null, 'omitted' => DescriptorReason::INVALID];
        }
        if ($matched !== 1) {
            return ['value' => null, 'omitted' => DescriptorReason::TEMPLATE_MISMATCH];
        }

        $parts = [];
        $dropped = false;

        foreach (self::ORDER as $key) {
            $capture = $m[$key] ?? '';
            if (! is_string($capture) || $capture === '') {
                continue;
            }

            $label = $key === 'relation2' ? 'relation' : $key;

            if ($key === 'type') {
                if (in_array($capture, self::TYPES, true)) {
                    $parts[] = 'type='.str_replace(' ', '_', $capture);
                } else {
                    $dropped = true;
                }

                continue;
            }
            if ($key === 'length') {
                $parts[] = 'length='.(int) $capture;

                continue;
            }

            $known = @preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $capture) === 1
                && ($key === 'constraint' ? $this->identifiers->isIdentifier($capture) : (
                    $key === 'column' ? $this->identifiers->isIdentifier($capture) : $this->identifiers->isTable($capture)
                ));

            if ($known) {
                $parts[] = $label.'='.$capture;
            } else {
                $dropped = true;
            }
        }

        return [
            'value' => $parts === [] ? null : implode(' ', $parts),
            'omitted' => $dropped ? DescriptorReason::UNKNOWN_IDENTIFIER : null,
        ];
    }
}
