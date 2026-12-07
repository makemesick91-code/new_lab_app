<?php

declare(strict_types=1);

namespace App\Support\Queue\Diagnostics;

/**
 * R2-2 (68m4 §2.3 F10–F12, §2.4.2 L1–L10; 68ma AC-R22-31/-33) — derives the
 * value-free facts of an SQL template.
 *
 * The rule is "store if proven", never "store after cleaning": the template is
 * stored only when every one of L1–L10 holds, which leaves a token stream made
 * only of fixed keywords, registry identifiers, `?`, punctuation and bounded
 * integers. Otherwise it is left out with the first failing reason. The
 * statement type is an anchored keyword match and the tables are registry
 * members found in a lexer that finished in its ground state.
 */
final class SqlTemplateAnalyzer
{
    public const MAX_TEMPLATE_BYTES = 1500;

    public const MAX_TABLES = 8;

    /** L8: every bare word must be one of these (lower-cased). */
    private const KEYWORDS = [
        // verbs and clauses
        'select', 'insert', 'update', 'delete', 'with', 'from', 'where', 'set', 'values', 'into', 'join', 'inner',
        'left', 'right', 'full', 'outer', 'cross', 'on', 'using', 'group', 'by', 'order', 'having', 'limit', 'offset',
        'returning', 'as', 'distinct', 'and', 'or', 'not', 'in', 'is', 'null', 'like', 'ilike', 'between', 'case',
        'when', 'then', 'else', 'end', 'asc', 'desc', 'union', 'all', 'exists', 'for', 'share', 'nowait', 'skip',
        'locked', 'lock', 'table', 'truncate', 'create', 'alter', 'drop', 'begin', 'commit', 'rollback', 'savepoint',
        'release', 'show', 'copy', 'conflict', 'do', 'nothing', 'nulls', 'first', 'last', 'only', 'mode', 'access',
        'exclusive', 'row',
        // functions
        'count', 'sum', 'min', 'max', 'avg', 'coalesce', 'lower', 'upper', 'now',
        // types
        'text', 'jsonb', 'json', 'integer', 'bigint', 'int', 'smallint', 'uuid', 'boolean', 'bool', 'timestamp',
        'timestamptz', 'date', 'numeric', 'varchar',
        // literals
        'true', 'false',
    ];

    /** L7: Laravel-generated aliases that are not schema identifiers. */
    private const LARAVEL_ALIASES = [
        'aggregate', 'laravel_through_key', 'excluded', 'pivot',
        'laravel_reserved_0', 'laravel_reserved_1', 'laravel_reserved_2', 'laravel_reserved_3', 'laravel_reserved_4',
        'laravel_reserved_5', 'laravel_reserved_6', 'laravel_reserved_7', 'laravel_reserved_8', 'laravel_reserved_9',
    ];

    private const TABLE_INTRODUCERS = ['from', 'join', 'into', 'update', 'table'];

    private const STATEMENT_TYPE = '/^\s*\(?\s*(select|insert|update|delete|with|lock|truncate|create|alter|drop|begin|commit|rollback|savepoint|release|set|show|copy)\b/i';

    /** @var array<string, true> */
    private readonly array $keywords;

    public function __construct(
        private readonly PgSqlLexer $lexer,
        private readonly SchemaIdentifierLookup $identifiers,
    ) {
        $this->keywords = array_fill_keys(self::KEYWORDS, true);
    }

    /**
     * @return array{
     *     statement_type: string,
     *     tables: list<string>|null,
     *     tables_omitted: string|null,
     *     sql_template: string|null,
     *     sql_template_omitted: string|null
     * }
     */
    public function analyze(string $sql): array
    {
        $result = [
            'statement_type' => $this->statementType($sql),
            'tables' => null,
            'tables_omitted' => null,
            'sql_template' => null,
            'sql_template_omitted' => null,
        ];

        $lexed = $this->lexer->lex($sql);

        if (! $lexed['ok']) {
            $result['tables_omitted'] = DescriptorReason::LEX_ERROR;
            $result['sql_template_omitted'] = $this->firstByteReason($sql) ?? DescriptorReason::LEX_ERROR;

            return $result;
        }

        $tokens = $lexed['tokens'];
        [$tables, $unknownTable] = $this->tables($tokens);
        if ($tables !== []) {
            $result['tables'] = $tables;
        }
        if ($unknownTable) {
            $result['tables_omitted'] = DescriptorReason::UNKNOWN_IDENTIFIER;
        }

        $reason = $this->firstByteReason($sql) ?? $this->firstTokenReason($tokens);

        if ($reason !== null) {
            $result['sql_template_omitted'] = $reason;

            return $result;
        }

        $folded = $this->fold($sql);
        if ($folded === null) {
            $result['sql_template_omitted'] = DescriptorReason::INVALID;

            return $result;
        }

        $result['sql_template'] = $folded;

        return $result;
    }

    public function statementType(string $sql): string
    {
        $head = substr($sql, 0, 256);
        $matched = @preg_match(self::STATEMENT_TYPE, $head, $m);

        if ($matched !== 1 || preg_last_error() !== PREG_NO_ERROR) {
            return 'OTHER';
        }

        return strtoupper($m[1]);
    }

    /** L1 and L2: properties of the raw bytes. */
    private function firstByteReason(string $sql): ?string
    {
        $length = strlen($sql);

        for ($i = 0; $i < $length; $i++) {
            $ord = ord($sql[$i]);
            if ($ord === 9 || $ord === 10 || $ord === 13) {
                continue;
            }
            if ($ord < 32 || $ord > 126) {
                return DescriptorReason::NON_ASCII;
            }
        }

        return $length > self::MAX_TEMPLATE_BYTES ? DescriptorReason::TOO_LONG : null;
    }

    /**
     * L3–L8, in that order.
     *
     * @param  list<array{type: string, text: string}>  $tokens
     */
    private function firstTokenReason(array $tokens): ?string
    {
        $checks = [
            DescriptorReason::QUOTED_LITERAL => static fn (array $t): bool => $t['type'] === PgSqlLexer::STRING,
            DescriptorReason::DOLLAR_QUOTE => static fn (array $t): bool => in_array($t['type'], [PgSqlLexer::DOLLAR_STRING, PgSqlLexer::DOLLAR_PARAM], true),
            DescriptorReason::COMMENT => static fn (array $t): bool => $t['type'] === PgSqlLexer::COMMENT,
        ];

        foreach ($checks as $reason => $check) {
            foreach ($tokens as $token) {
                if ($check($token)) {
                    return $reason;
                }
            }
        }

        // L6: numeric literals.
        $previousWord = null;
        foreach ($tokens as $token) {
            if ($token['type'] === PgSqlLexer::NUMBER) {
                $text = $token['text'];
                $small = $text === '0' || $text === '1';
                $pageBound = in_array($previousWord, ['limit', 'offset'], true)
                    && ctype_digit($text) && strlen($text) <= 6 && (int) $text <= 100000;
                if (! $small && ! $pageBound) {
                    return DescriptorReason::NUMERIC_LITERAL;
                }
            }
            $previousWord = $token['type'] === PgSqlLexer::WORD ? strtolower($token['text']) : null;
        }

        // L7: quoted identifiers.
        foreach ($tokens as $token) {
            if ($token['type'] === PgSqlLexer::UQIDENT) {
                return DescriptorReason::UNKNOWN_IDENTIFIER;
            }
            if ($token['type'] === PgSqlLexer::QIDENT && ! $this->isKnownQuotedIdentifier($token['text'])) {
                return DescriptorReason::UNKNOWN_IDENTIFIER;
            }
        }

        // L8: bare words.
        foreach ($tokens as $token) {
            if ($token['type'] === PgSqlLexer::WORD && ! isset($this->keywords[strtolower($token['text'])])) {
                return DescriptorReason::UNKNOWN_KEYWORD;
            }
        }

        return null;
    }

    private function isKnownQuotedIdentifier(string $name): bool
    {
        if (@preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $name) !== 1) {
            return false;
        }

        return in_array($name, self::LARAVEL_ALIASES, true) || $this->identifiers->isIdentifier($name);
    }

    /**
     * F11: registry tables after FROM/JOIN/INTO/UPDATE/TABLE.
     *
     * @param  list<array{type: string, text: string}>  $tokens
     * @return array{0: list<string>, 1: bool}
     */
    private function tables(array $tokens): array
    {
        $significant = array_values(array_filter($tokens, static fn (array $t): bool => $t['type'] !== PgSqlLexer::COMMENT));
        $tables = [];
        $unknown = false;
        $count = count($significant);

        for ($i = 0; $i < $count; $i++) {
            $token = $significant[$i];
            if ($token['type'] !== PgSqlLexer::WORD || ! in_array(strtolower($token['text']), self::TABLE_INTRODUCERS, true)) {
                continue;
            }

            $j = $i + 1;
            if (($significant[$j]['type'] ?? null) === PgSqlLexer::WORD && strtolower($significant[$j]['text']) === 'only') {
                $j++;
            }

            $name = $this->nameAt($significant, $j);
            if ($name === null) {
                continue;
            }

            // Schema-qualified: take the last part.
            while (($significant[$j + 1]['text'] ?? null) === '.' && ($significant[$j + 1]['type'] ?? null) === PgSqlLexer::PUNCT) {
                $next = $this->nameAt($significant, $j + 2);
                if ($next === null) {
                    break;
                }
                $name = $next;
                $j += 2;
            }

            if ($this->identifiers->isTable($name)) {
                if (! in_array($name, $tables, true) && count($tables) < self::MAX_TABLES) {
                    $tables[] = $name;
                }
            } elseif (! isset($this->keywords[$name])) {
                $unknown = true;
            }
        }

        return [$tables, $unknown];
    }

    /**
     * @param  list<array{type: string, text: string}>  $tokens
     */
    private function nameAt(array $tokens, int $index): ?string
    {
        $token = $tokens[$index] ?? null;

        if ($token === null) {
            return null;
        }
        if ($token['type'] === PgSqlLexer::QIDENT) {
            return $token['text'];
        }
        if ($token['type'] === PgSqlLexer::WORD) {
            return strtolower($token['text']);
        }
        if ($token['type'] === PgSqlLexer::UQIDENT) {
            return "\0unicode";
        }

        return null;
    }

    /** Whitespace folded; (?, ?, …) collapsed to (?+). */
    private function fold(string $sql): ?string
    {
        $folded = @preg_replace('/\s+/', ' ', trim($sql));
        if (! is_string($folded) || preg_last_error() !== PREG_NO_ERROR) {
            return null;
        }

        $collapsed = @preg_replace('/\(\s?\?(?:\s?,\s?\?)+\s?\)/', '(?+)', $folded);
        if (! is_string($collapsed) || preg_last_error() !== PREG_NO_ERROR) {
            return null;
        }

        return $collapsed;
    }
}
