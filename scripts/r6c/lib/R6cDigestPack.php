<?php

declare(strict_types=1);

/*
| DMS-SPN4-READY-PILOT-1 R6-C (G6-R6C) — the catalog digest pack: D-cat (OD-R6-2 v19 §5.1-§5.5), the settings
| record S (§5.6) and the inventory I (§5.7).
|
| Each pack is generated from a committed body (scripts/r6c/digest/<name>.body.sql): ONE read-only SELECT whose
| single column `line` is canonical text. The body is what the pinned assertion bodies of §6.2 embed unchanged; the
| pack wraps it in the §5.1 execution context (the two SET LOCAL statements first, then the read-only and superuser
| assertion) and orders the lines COLLATE "C" (§5.2). The digest value is the sha256 of the pack's output, which is
| byte-equal to the sha256 that hashQuery() computes inside a transaction (A10 item 5).
|
| Plain PHP: no Laravel, no autoload, no database connection. render() and check() are pure; the bodies are also
| linted statically (schema qualification, §5.1; no credential column, §5.4 items 15 and 21, §5.8).
*/

final class R6cDigestPack
{
    public const SCHEMA = 'r6c-digest-pack/1';

    /** The packs and the extra preamble each needs. */
    public const PACKS = ['d-cat', 's', 'i'];

    public const SUMS_FILE = 'SHA256SUMS';

    /**
     * The output-affecting settings pinned for D-cat and I (review 68sy F1; §5.2 canonical form). Timestamp and
     * interval values (role VALID UNTIL, defaults and policy expressions through pg_get_expr) render through TimeZone,
     * DateStyle and IntervalStyle; floats through extra_float_digits; bytea through bytea_output; and every identifier
     * pg_identify_object / pg_get_*def prints through quote_all_identifiers. Pinning them makes the output identical
     * whatever the session, role or database defaults are. S is deliberately NOT pinned: it records these settings.
     */
    public const CANONICAL_SETTINGS = [
        'TimeZone' => 'UTC',
        'DateStyle' => 'ISO, YMD',
        'IntervalStyle' => 'postgres',
        'extra_float_digits' => '1',
        'bytea_output' => 'hex',
        'quote_all_identifiers' => 'off',
    ];

    /** The packs whose output is pinned by CANONICAL_SETTINGS. */
    public const PINNED_PACKS = ['d-cat', 'i'];

    /** Words that may be followed by "(" without being a function call. */
    private const CALL_KEYWORDS = [
        'ANY', 'ARRAY', 'AS', 'COALESCE', 'EXISTS', 'IN', 'NOT', 'AND', 'OR', 'OPERATOR', 'FROM', 'JOIN', 'ON',
        'WHERE', 'SELECT', 'UNION', 'ALL', 'THEN', 'ELSE', 'WHEN', 'CASE', 'LATERAL', 'BY', 'IS', 'NULL', 'OVER',
        'FILTER', 'WITH', 'END', 'DISTINCT', 'GROUP', 'ORDER',
    ];

    /** Statement words a read-only body must never contain (as whole words, outside literals and comments). */
    private const WRITE_WORDS = [
        'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'CREATE', 'ALTER', 'DROP', 'GRANT', 'REVOKE', 'SET', 'RESET',
        'COPY', 'CALL', 'DO', 'EXECUTE', 'PREPARE', 'LOCK', 'VACUUM', 'ANALYZE', 'CLUSTER', 'REINDEX', 'COMMENT',
        'SECURITY', 'LISTEN', 'NOTIFY', 'LOAD', 'DISCARD', 'BEGIN', 'COMMIT', 'ROLLBACK', 'SAVEPOINT', 'INTO',
    ];

    /** Columns that can hold a credential and are never read (§5.4 items 15 and 21; §5.8 exclusion list). */
    private const CREDENTIAL_COLUMNS = ['umoptions', 'srvoptions', 'fdwoptions', 'subconninfo', 'rolpassword', 'passwd'];

    public function __construct(private readonly string $directory) {}

    public static function default(): self
    {
        return new self(dirname(__DIR__).'/digest');
    }

    public function bodyPath(string $pack): string
    {
        return $this->directory.'/'.self::assertPack($pack).'.body.sql';
    }

    public function packPath(string $pack): string
    {
        return $this->directory.'/'.self::assertPack($pack).'.pack.sql';
    }

    public function body(string $pack): string
    {
        $body = @file_get_contents($this->bodyPath($pack));
        if ($body === false) {
            throw new InvalidArgumentException("body of {$pack} unreadable.");
        }

        return $body;
    }

    /** The runnable pack for a body (pure). */
    public static function render(string $pack, string $body): string
    {
        self::assertPack($pack);
        $body = rtrim($body, "\n");
        $lines = [
            '-- '.self::SCHEMA.' '.$pack.' — OD-R6-2 v19 §5 (G6-R6C). GENERATED from '.$pack.'.body.sql by',
            '-- scripts/r6c/lib/R6cDigestPack.php; never edit by hand (php scripts/r6c/digest-pack.php --check).',
            '-- Run (§5.1, B1 read-only form, pack on stdin):',
            "--   sudo -u <PostgreSQL OS account> env PGOPTIONS='-c default_transaction_read_only=on' \\",
            '--     <pg16 bin>/psql -X -v ON_ERROR_STOP=1 --single-transaction -d <application database> -f - < '.$pack.'.pack.sql',
            '-- Output: canonical lines (UTF-8, LF, sorted COLLATE "C"); the digest value is the sha256 of the output.',
            '\set QUIET on',
            'SET LOCAL search_path = pg_catalog, pg_temp;',
            'SET LOCAL standard_conforming_strings = on;',
            'DO $r6c_context$',
            'BEGIN',
            "  IF pg_catalog.current_setting('transaction_read_only') OPERATOR(pg_catalog.<>) 'on' THEN",
            "    RAISE EXCEPTION 'r6c digest pack: the transaction is not read-only';",
            '  END IF;',
            '  IF NOT COALESCE((SELECT r.rolsuper FROM pg_catalog.pg_roles AS r WHERE r.rolname OPERATOR(pg_catalog.=) SESSION_USER), false) THEN',
            "    RAISE EXCEPTION 'r6c digest pack: the session user is not a superuser';",
            '  END IF;',
        ];
        if ($pack === 'i') {
            // Reading public.migrations as the superuser is safe only if it is an ordinary table (a view would run
            // its owner's code as the superuser); the column must be character-typed (a built-in output function).
            $lines[] = '  IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_class AS c';
            $lines[] = '                 JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace';
            $lines[] = '                 JOIN pg_catalog.pg_attribute AS a ON a.attrelid OPERATOR(pg_catalog.=) c.oid';
            $lines[] = "                 WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND c.relname OPERATOR(pg_catalog.=) 'migrations'";
            $lines[] = "                   AND c.relkind OPERATOR(pg_catalog.=) 'r' AND a.attname OPERATOR(pg_catalog.=) 'migration'";
            $lines[] = "                   AND a.atttypid OPERATOR(pg_catalog.=) ANY (ARRAY['pg_catalog.varchar'::pg_catalog.regtype, 'pg_catalog.text'::pg_catalog.regtype]::pg_catalog.oid[])) THEN";
            $lines[] = "    RAISE EXCEPTION 'r6c digest pack: public.migrations is not an ordinary table with a character migration column';";
            $lines[] = '  END IF;';
        }
        $lines[] = 'END';
        $lines[] = '$r6c_context$;';
        if (in_array($pack, self::PINNED_PACKS, true)) {
            // After the §5.1 statements and assertion (their order is unchanged): the output settings (68sy F1) and
            // the client encoding, so the bytes psql writes are UTF-8 whatever the operator's locale is (68sy F4).
            array_push($lines, ...self::hashContext());
            $lines[] = "SET LOCAL client_encoding = 'UTF8';";
        }
        $lines[] = '\pset format unaligned';
        $lines[] = '\pset tuples_only on';
        $lines[] = '\pset pager off';
        $lines[] = 'SELECT d.line FROM (';
        $lines[] = $body;
        $lines[] = ') AS d ORDER BY d.line COLLATE pg_catalog."C";';

        return implode("\n", $lines)."\n";
    }

    /**
     * The statements that must run, in the same transaction and before hashQuery(), for D-cat and I: one
     * SET LOCAL per CANONICAL_SETTINGS entry (the pack's preamble carries the same lines). Without them the
     * in-transaction hash depends on the session's TimeZone / DateStyle / IntervalStyle (68sy F1). client_encoding
     * is not part of it: hashQuery() converts to UTF-8 on the server, so the client's encoding cannot reach the hash.
     *
     * @return list<string>
     */
    public static function hashContext(): array
    {
        $statements = [];
        foreach (self::CANONICAL_SETTINGS as $name => $value) {
            $statements[] = 'SET LOCAL '.$name.' = '."'".$value."';";
        }

        return $statements;
    }

    /**
     * The single SELECT that computes the digest value inside a transaction, with the body embedded unchanged
     * (§6.2 item 3; A10 item 5): the sha256 of the sorted lines, each followed by LF. For D-cat and I it must run
     * after hashContext() in the same transaction, or the value depends on the session's output settings.
     */
    public static function hashQuery(string $body): string
    {
        return "SELECT pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(COALESCE(\n"
            ."  pg_catalog.string_agg(d.line OPERATOR(pg_catalog.||) pg_catalog.chr(10), '' ORDER BY d.line COLLATE pg_catalog.\"C\"), ''),\n"
            ."  'UTF8')), 'hex') AS digest FROM (\n".rtrim($body, "\n")."\n) AS d";
    }

    /** @return array<string, string> file name => sha256, in a fixed order */
    public function sums(): array
    {
        $sums = [];
        foreach (self::PACKS as $pack) {
            foreach ([$this->bodyPath($pack), $this->packPath($pack)] as $path) {
                $content = @file_get_contents($path);
                if ($content === false) {
                    throw new InvalidArgumentException(basename($path).' unreadable.');
                }
                $sums[basename($path)] = hash('sha256', $content);
            }
        }

        return $sums;
    }

    public static function renderSums(array $sums): string
    {
        $out = '';
        foreach ($sums as $file => $sum) {
            $out .= $sum.'  '.$file."\n";
        }

        return $out;
    }

    /** @return list<string> findings; empty when every committed pack and the sums file are current */
    public function check(): array
    {
        $findings = [];
        foreach (self::PACKS as $pack) {
            foreach (self::lintBody($this->body($pack)) as $finding) {
                $findings[] = "{$pack}: {$finding}";
            }
            $committed = @file_get_contents($this->packPath($pack));
            if ($committed !== self::render($pack, $this->body($pack))) {
                $findings[] = "{$pack}: {$pack}.pack.sql differs from the rendering of {$pack}.body.sql";
            }
        }
        $sums = @file_get_contents($this->directory.'/'.self::SUMS_FILE);
        try {
            if ($sums !== self::renderSums($this->sums())) {
                $findings[] = self::SUMS_FILE.' is not current';
            }
        } catch (InvalidArgumentException $e) {
            $findings[] = $e->getMessage();
        }

        return $findings;
    }

    public function write(): void
    {
        foreach (self::PACKS as $pack) {
            file_put_contents($this->packPath($pack), self::render($pack, $this->body($pack)));
        }
        file_put_contents($this->directory.'/'.self::SUMS_FILE, self::renderSums($this->sums()));
    }

    /**
     * Static safety lint of a body (§5.1): one SELECT, no statement separator, no write word, no credential
     * column (except rolpassword inside "rolpassword IS NOT NULL"), and every relation, function, operator, cast
     * type and collation qualified with pg_catalog (a CTE name or `public.migrations` is the only other relation).
     *
     * @return list<string>
     */
    public static function lintBody(string $body): array
    {
        $findings = [];
        $code = self::stripLiteralsAndComments($body);
        $upper = strtoupper($code);

        if (! preg_match('/^\s*(WITH|SELECT)\b/i', $code)) {
            $findings[] = 'the body is not a single SELECT (it must start with WITH or SELECT)';
        }
        if (str_contains($code, ';')) {
            $findings[] = 'a statement separator ";" is present';
        }
        if (str_contains($code, '\\')) {
            $findings[] = 'a psql meta-command or backslash is present';
        }
        foreach (self::WRITE_WORDS as $word) {
            if (preg_match('/\b'.$word.'\b/', $upper)) {
                $findings[] = "the word {$word} is present";
            }
        }

        $lower = strtolower($code);
        foreach (self::CREDENTIAL_COLUMNS as $column) {
            $count = preg_match_all('/\b'.$column.'\b/', $lower);
            $allowed = $column === 'rolpassword' ? preg_match_all('/\(\s*\w+\.rolpassword\s+is\s+not\s+null\s*\)/', $lower) : 0;
            if ($count > $allowed) {
                $findings[] = "the credential column {$column} is read";
            }
        }

        // CTE names: "<name> AS (" at the WITH level.
        preg_match_all('/(?:\bWITH|,)\s*([a-z_][a-z0-9_]*)\s+AS\s*\(/i', $code, $m);
        $ctes = array_map('strtolower', $m[1]);

        // Relations after FROM / JOIN.
        preg_match_all('/\b(?:FROM|JOIN)\s+(?!\(|LATERAL\b)([a-z_][a-z0-9_]*)(\.[a-z_][a-z0-9_]*)?/i', $code, $m, PREG_SET_ORDER);
        foreach ($m as $hit) {
            $first = strtolower($hit[1]);
            $qualified = ($hit[2] ?? '') !== '';
            if ($qualified && ($first === 'pg_catalog' || strtolower($hit[1].$hit[2]) === 'public.migrations')) {
                continue;
            }
            if (! $qualified && in_array($first, $ctes, true)) {
                continue;
            }
            $findings[] = 'relation '.$hit[1].($hit[2] ?? '').' is not pg_catalog-qualified';
        }

        // Function calls: an identifier followed by "(" must be pg_catalog.<name>( unless it is a keyword, a CTE
        // name, or a column alias list after AS.
        preg_match_all('/(\bAS\s+)?((?:[a-z_][a-z0-9_]*\.)?[a-z_][a-z0-9_]*)\s*\(/i', $code, $m, PREG_SET_ORDER);
        foreach ($m as $hit) {
            $name = $hit[2];
            if (($hit[1] ?? '') !== '') {
                continue; // "AS u(name)" — an alias column list
            }
            if (str_starts_with(strtolower($name), 'pg_catalog.')) {
                continue;
            }
            if (! str_contains($name, '.') && (in_array(strtoupper($name), self::CALL_KEYWORDS, true) || in_array(strtolower($name), $ctes, true))) {
                continue;
            }
            $findings[] = "function {$name}() is not pg_catalog-qualified";
        }

        // Operators: outside OPERATOR(pg_catalog.x), no comparison or concatenation operator may appear.
        $withoutOperators = preg_replace('/OPERATOR\s*\(\s*pg_catalog\.[^)\s]+\s*\)/i', ' ', $code) ?? $code;
        $withoutOperators = str_replace('::', ' ', $withoutOperators);
        if (preg_match('/(<>|!=|<=|>=|\|\||[=<>~!]|@@|&&)/', $withoutOperators, $op)) {
            $findings[] = "an unqualified operator {$op[1]} is present";
        }

        // Casts and collations must name pg_catalog types.
        preg_match_all('/::\s*([a-z_][a-z0-9_]*)/i', $code, $m);
        foreach ($m[1] as $type) {
            if (strtolower($type) !== 'pg_catalog') {
                $findings[] = "cast to {$type} is not pg_catalog-qualified";
            }
        }
        preg_match_all('/\bCOLLATE\s+([a-z_][a-z0-9_]*|"")/i', $code, $m);
        foreach ($m[1] as $collation) {
            if (strtolower($collation) !== 'pg_catalog') {
                $findings[] = "collation {$collation} is not pg_catalog-qualified";
            }
        }

        return array_values(array_unique($findings));
    }

    /** Replace string literals with '' and quoted identifiers with "", and drop comments. */
    public static function stripLiteralsAndComments(string $sql): string
    {
        $out = '';
        $length = strlen($sql);
        for ($i = 0; $i < $length; $i++) {
            $c = $sql[$i];
            if ($c === '-' && ($sql[$i + 1] ?? '') === '-') {
                while ($i < $length && $sql[$i] !== "\n") {
                    $i++;
                }
                $out .= "\n";

                continue;
            }
            if ($c === '\'' || $c === '"') {
                $quote = $c;
                $i++;
                while ($i < $length) {
                    if ($sql[$i] === $quote) {
                        if (($sql[$i + 1] ?? '') === $quote) {
                            $i += 2;

                            continue;
                        }
                        break;
                    }
                    $i++;
                }
                $out .= $quote.$quote;

                continue;
            }
            $out .= $c;
        }

        return $out;
    }

    private static function assertPack(string $pack): string
    {
        if (! in_array($pack, self::PACKS, true)) {
            throw new InvalidArgumentException("unknown pack {$pack}.");
        }

        return $pack;
    }
}
