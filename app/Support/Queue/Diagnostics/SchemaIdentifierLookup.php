<?php

declare(strict_types=1);

namespace App\Support\Queue\Diagnostics;

/**
 * R2-2 REG-A (68m4 §2.8, 68ma AC-R22-22/-34) — membership lookups over the
 * generated schema identifier registry. A missing identifier is only ever left
 * out: staleness loses detail and never leaks a value.
 *
 * The registry is code (a `require`d PHP array), so a lookup runs no query and
 * works with the database connection broken.
 */
final class SchemaIdentifierLookup
{
    /** @var array<string, true> */
    private readonly array $tables;

    /** @var array<string, true> */
    private readonly array $identifiers;

    /**
     * @param  array{tables?: list<string>, columns?: list<string>, constraints?: list<string>, indexes?: list<string>}|null  $registry
     */
    public function __construct(?array $registry = null)
    {
        $registry ??= SchemaIdentifierRegistry::load();

        $tables = $registry['tables'] ?? [];
        $all = array_merge($tables, $registry['columns'] ?? [], $registry['constraints'] ?? [], $registry['indexes'] ?? []);

        $this->tables = array_fill_keys(array_map('strval', $tables), true);
        $this->identifiers = array_fill_keys(array_map('strval', $all), true);
    }

    public function isTable(string $name): bool
    {
        return isset($this->tables[$name]);
    }

    public function isIdentifier(string $name): bool
    {
        return isset($this->identifiers[$name]);
    }
}
