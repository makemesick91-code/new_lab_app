<?php

declare(strict_types=1);

/*
| DMS-SPN4-READY-PILOT-1 R6-C PR-4 — generator G (OD-R6-2 v20 §6.1 and §11.3
| item 3(a)). Effective successor sha256
| cbb6b14a155b3ca72ada3d99bc36a319759b29dc83afc79cee488872b26c19d0.
|
| Pass 2 writes F and T (and their held variants) from fixture bindings.
| Regenerate-from-current-state writes one inverse whose precondition is the
| NEITHER-state D-cat digest. Extraction keeps only the R6-B3 grant and revoke
| lines and records the sha256 of the full text and of those lines.
|
| Plain PHP: no Laravel bootstrap, no application configuration, no environment
| file, no database connection. Pass 1 cluster-copy execution, REASSIGN,
| host scripts and the window procedure are out of scope. Assertion bytes come
| from R6cAssertionBodies, which is the same reconstruction lint L uses.
*/

require_once __DIR__.'/R6cLintL.php';

final class R6cGeneratorGRefusal extends RuntimeException {}

final class R6cGeneratorG
{
    public const SCHEMA = 'r6c-generator-g/1';

    public const BINDINGS_SCHEMA = 'r6c-generator-g-bindings/1';

    /** Synthetic digest bindings used by --check. Not a production value. */
    public const FIXTURE_DCAT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public const FIXTURE_D_POST = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    public const FIXTURE_NEITHER = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    private const KEPT_LINE = '/\A(?:REVOKE ALL ON (?:TABLE|SEQUENCE) .+|GRANT .+ ON (?:TABLE|SEQUENCE) .+)\z/';

    private const LOCK_TIMEOUT = '/\ASET LOCAL lock_timeout = \'[0-9]{1,9}(?:ms|s|min)?\';\z/';

    private const STATEMENT_TIMEOUT = '/\ASET LOCAL statement_timeout = \'[0-9]{1,9}(?:ms|s|min)?\';\z/';

    private const BINDING_KEYS = [
        'schema',
        'lock_timeout',
        'statement_timeout',
        'dcat',
        'd_post_ref',
        'forward_statements',
        'inverse_statements',
        'extracted_lines',
        'created_roles',
        'restrict_keys',
    ];

    /**
     * A full --print-sql style text whose grant and revoke lines are the only
     * ones extraction may keep. Synthetic names only.
     */
    public static function fixturePrintSql(): string
    {
        return implode("\n", [
            '-- foundation:db-privilege-apply forward SQL (synthetic).',
            'BEGIN;',
            "SET LOCAL lock_timeout = '5s';",
            "SET LOCAL statement_timeout = '120s';",
            "DO \$guard\$ BEGIN IF current_user <> 'syn_owner' THEN RAISE EXCEPTION 'grants run only as the owner role'; END IF; END \$guard\$;",
            'REVOKE ALL ON TABLE public."patients" FROM "syn_runtime";',
            'GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public."patients" TO "syn_runtime";',
            'GRANT UPDATE ("status") ON TABLE public."patients" TO "syn_runtime";',
            'REVOKE ALL ON SEQUENCE public."patients_id_seq" FROM "syn_runtime";',
            'GRANT USAGE, SELECT ON SEQUENCE public."patients_id_seq" TO "syn_runtime";',
            'COMMIT;',
            '',
        ]);
    }

    /**
     * @param  list<string>  $extractedLines
     * @param  array<string, string>  $restrictKeys
     * @return array<string, mixed>
     */
    public static function fixtureBindings(array $extractedLines, array $restrictKeys = []): array
    {
        $bindings = [
            'schema' => self::BINDINGS_SCHEMA,
            'lock_timeout' => '4s',
            'statement_timeout' => '40s',
            'dcat' => self::FIXTURE_DCAT,
            'd_post_ref' => self::FIXTURE_D_POST,
            'forward_statements' => [
                'CREATE ROLE "syn_owner" NOLOGIN NOINHERIT NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS',
                'CREATE ROLE "syn_migrator" LOGIN NOINHERIT NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS CONNECTION LIMIT 1',
            ],
            'inverse_statements' => [
                'ALTER TABLE public."patients" OWNER TO "syn_runtime"',
            ],
            'extracted_lines' => $extractedLines,
            'created_roles' => ['syn_owner', 'syn_migrator'],
        ];
        if ($restrictKeys !== []) {
            $bindings['restrict_keys'] = $restrictKeys;
        }

        return $bindings;
    }

    /**
     * Lint context whose reconstructed pre/post hashes are the two digests.
     * Synthetic names only. Caller-supplied body hashes are omitted: L
     * reconstructs the bodies itself.
     *
     * @return array<string, mixed>
     */
    public static function fixtureLintContext(string $precondition, string $postcondition): array
    {
        return [
            'schema' => R6cLintL::CONTEXT_SCHEMA,
            'roles' => [
                'owner' => 'syn_owner',
                'runtime' => 'syn_runtime',
                'bootstrap_superuser' => 'syn_super',
                'migration_login' => 'syn_migrator',
            ],
            'application_database' => 'syn_app',
            'expected_dcat' => [
                'precondition' => $precondition,
                'postcondition' => $postcondition,
            ],
            'iar0' => [
                'objects' => [
                    'TABLE' => ['public.patients'],
                    'SEQUENCE' => ['public.patients_id_seq'],
                ],
                'columns' => ['public.patients' => ['id', 'status']],
                'owners' => ['syn_runtime'],
                'grantees' => ['syn_runtime'],
                'grant_option_entries' => [],
                'databases' => ['syn_app'],
                'database_owner' => 'syn_runtime',
                'roles' => [],
                'memberships' => [],
                'default_acl' => [],
                'function_settings' => [],
                'triggers_enabled_origin' => [],
                'role_settings' => [],
            ],
            'change_set' => [
                'created_roles' => ['syn_owner', 'syn_migrator'],
                'grantees' => ['syn_owner', 'syn_runtime', 'syn_migrator'],
                'memberships' => [],
                'role_settings' => [],
                'guard_functions' => [],
            ],
        ];
    }

    /**
     * @return array{lines: list<string>, text: string, full_sha256: string, extracted_sha256: string}
     */
    public static function extractPrintSql(string $text): array
    {
        self::assertPrintableAscii($text, 'print-sql');
        $lines = self::extractLines($text);
        $extracted = $lines === [] ? '' : implode("\n", $lines)."\n";

        return [
            'lines' => $lines,
            'text' => $extracted,
            'full_sha256' => hash('sha256', $text),
            'extracted_sha256' => hash('sha256', $extracted),
        ];
    }

    /**
     * @param  array<string, mixed>  $bindings
     * @return array{F: string, T: string, F-held: string, T-held: string, restrict_keys: array{F: string, T: string}}
     */
    public static function pass2(array $bindings): array
    {
        $parsed = self::parseBindings($bindings);
        $forward = array_merge($parsed['forward_statements'], $parsed['extracted_lines']);
        $files = [
            'F' => self::render('F', $parsed['dcat'], $parsed['d_post_ref'], $forward, $parsed['created_roles'], $parsed, $parsed['restrict_keys']['F']),
            'T' => self::render('T', $parsed['d_post_ref'], $parsed['dcat'], $parsed['inverse_statements'], $parsed['created_roles'], $parsed, $parsed['restrict_keys']['T']),
            'F-held' => self::render('F-held', $parsed['dcat'], $parsed['d_post_ref'], $forward, $parsed['created_roles'], $parsed, null),
            'T-held' => self::render('T-held', $parsed['d_post_ref'], $parsed['dcat'], $parsed['inverse_statements'], $parsed['created_roles'], $parsed, null),
        ];
        $files['restrict_keys'] = $parsed['restrict_keys'];

        return $files;
    }

    /**
     * Inverse whose precondition is the NEITHER-state digest and whose
     * postcondition is the IAR-0 D-cat digest. Same statement bindings as pass 2.
     *
     * @param  array<string, mixed>  $bindings
     */
    public static function regenerateInverse(array $bindings, string $neitherDigest, ?string $restrictKey = null): string
    {
        $parsed = self::parseBindings($bindings);
        $neitherDigest = self::digest($neitherDigest, 'neither digest');
        $key = $restrictKey ?? self::freshKey();
        if (preg_match('/\A[A-Za-z0-9]{1,64}\z/', $key) !== 1) {
            throw new InvalidArgumentException('restrict key must be 1 to 64 ASCII letters or digits');
        }

        return self::render('T', $neitherDigest, $parsed['dcat'], $parsed['inverse_statements'], $parsed['created_roles'], $parsed, $key);
    }

    /**
     * Self-check used by the CLI. Empty means PASS. Synthetic fixtures only.
     *
     * @return list<string>
     */
    public static function check(): array
    {
        $findings = [];
        try {
            $full = self::fixturePrintSql();
            $extracted = self::extractPrintSql($full);
            $expected = [
                'REVOKE ALL ON TABLE public."patients" FROM "syn_runtime";',
                'GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE public."patients" TO "syn_runtime";',
                'GRANT UPDATE ("status") ON TABLE public."patients" TO "syn_runtime";',
                'REVOKE ALL ON SEQUENCE public."patients_id_seq" FROM "syn_runtime";',
                'GRANT USAGE, SELECT ON SEQUENCE public."patients_id_seq" TO "syn_runtime";',
            ];
            if ($extracted['lines'] !== $expected) {
                $findings[] = 'extraction did not keep only the grant and revoke lines';
            }
            if ($extracted['full_sha256'] !== hash('sha256', $full) || $extracted['extracted_sha256'] !== hash('sha256', $extracted['text'])) {
                $findings[] = 'extraction hashes do not match the texts';
            }
            foreach (['BEGIN;', 'COMMIT;', 'SET LOCAL lock_timeout', 'SET LOCAL statement_timeout', 'DO $guard$', '-- foundation:'] as $excluded) {
                if (str_contains($extracted['text'], $excluded)) {
                    $findings[] = 'extraction kept an excluded line kind';
                    break;
                }
            }
            $refused = false;
            try {
                self::extractPrintSql($full."\xC3\xA9");
            } catch (R6cGeneratorGRefusal) {
                $refused = true;
            }
            if (! $refused) {
                $findings[] = 'non-ASCII print-sql was accepted';
            }

            $files = self::pass2(self::fixtureBindings($extracted['lines']));
            if (! str_contains($files['F'], "SET LOCAL lock_timeout = '4s';\nSET LOCAL statement_timeout = '40s';\nSET LOCAL search_path = pg_catalog, pg_temp;\n")) {
                $findings[] = 'F is missing the binding timeouts and search_path';
            }
            if (str_contains($files['F'], "lock_timeout = '5s'") || str_contains($files['F'], "statement_timeout = '120s'")) {
                $findings[] = 'F embedded the print-sql timeouts';
            }
            if ($files['restrict_keys']['F'] === $files['restrict_keys']['T']) {
                $findings[] = 'F and T share one restrict key';
            }
            $contextF = self::fixtureLintContext(self::FIXTURE_DCAT, self::FIXTURE_D_POST);
            $contextT = self::fixtureLintContext(self::FIXTURE_D_POST, self::FIXTURE_DCAT);
            foreach (['F' => $contextF, 'F-held' => $contextF, 'T' => $contextT, 'T-held' => $contextT] as $variant => $context) {
                foreach ((new R6cLintL($context))->lint($files[$variant], $variant) as $finding) {
                    $findings[] = $variant.': '.$finding;
                }
            }
            $mutated = str_replace(
                "SET LOCAL search_path = pg_catalog, pg_temp;\n",
                "SET LOCAL search_path = pg_catalog, pg_temp;\nDELETE FROM public.\"patients\";\n",
                $files['F']
            );
            if ((new R6cLintL($contextF))->lint($mutated, 'F') === []) {
                $findings[] = 'a mutated F was accepted by L';
            }
            $inverse = self::regenerateInverse(self::fixtureBindings($extracted['lines']), self::FIXTURE_NEITHER);
            foreach ((new R6cLintL(self::fixtureLintContext(self::FIXTURE_NEITHER, self::FIXTURE_DCAT)))->lint($inverse, 'T') as $finding) {
                $findings[] = 'regenerate: '.$finding;
            }
        } catch (Throwable $e) {
            $findings[] = $e->getMessage();
        }

        return $findings;
    }

    /**
     * @return list<string>
     */
    private static function extractLines(string $text): array
    {
        $rawLines = explode("\n", $text);
        if ($rawLines !== [] && $rawLines[count($rawLines) - 1] === '') {
            array_pop($rawLines);
        }
        $kept = [];
        $count = count($rawLines);
        for ($i = 0; $i < $count; $i++) {
            $line = $rawLines[$i];
            if (self::isExcludedKind($line)) {
                continue;
            }
            if (preg_match('/\ADO \$guard\$/', $line) === 1) {
                $at = strpos($line, 'DO $guard$');
                $rest = $at === false ? '' : substr($line, $at + strlen('DO $guard$'));
                if (! str_contains($rest, '$guard$')) {
                    $closed = false;
                    for ($i++; $i < $count; $i++) {
                        if (str_contains($rawLines[$i], '$guard$')) {
                            $closed = true;
                            break;
                        }
                    }
                    if (! $closed) {
                        throw new R6cGeneratorGRefusal('unterminated DO $guard$ block');
                    }
                }

                continue;
            }
            if (self::isKeptGrantLine($line)) {
                $kept[] = $line;

                continue;
            }
            throw new R6cGeneratorGRefusal('print-sql line '.($i + 1).' is neither an excluded kind nor a grant or revoke line');
        }

        return $kept;
    }

    private static function isExcludedKind(string $line): bool
    {
        $trimmed = trim($line);
        if (preg_match('/\A--/', $trimmed) === 1) {
            return true;
        }
        if ($trimmed === 'BEGIN;' || $trimmed === 'COMMIT;') {
            return true;
        }
        if (preg_match(self::LOCK_TIMEOUT, $trimmed) === 1 || preg_match(self::STATEMENT_TIMEOUT, $trimmed) === 1) {
            return true;
        }

        return false;
    }

    private static function isKeptGrantLine(string $line): bool
    {
        $trimmed = trim($line);
        if (str_ends_with($trimmed, ';')) {
            $trimmed = substr($trimmed, 0, -1);
        }

        return $trimmed !== '' && preg_match(self::KEPT_LINE, $trimmed) === 1;
    }

    /**
     * @param  array<string, mixed>  $bindings
     * @return array{
     *     lock_timeout: string,
     *     statement_timeout: string,
     *     dcat: string,
     *     d_post_ref: string,
     *     forward_statements: list<string>,
     *     inverse_statements: list<string>,
     *     extracted_lines: list<string>,
     *     created_roles: list<string>,
     *     restrict_keys: array{F: string, T: string}
     * }
     */
    private static function parseBindings(array $bindings): array
    {
        $unknown = array_diff(array_keys($bindings), self::BINDING_KEYS);
        if ($unknown !== []) {
            throw new InvalidArgumentException('bindings have an unknown key');
        }
        if (isset($bindings['schema']) && $bindings['schema'] !== self::BINDINGS_SCHEMA) {
            throw new InvalidArgumentException('bindings schema must be '.self::BINDINGS_SCHEMA);
        }
        foreach (['forward_statements', 'inverse_statements', 'extracted_lines', 'created_roles'] as $key) {
            if (! isset($bindings[$key]) || ! is_array($bindings[$key])) {
                throw new InvalidArgumentException('bindings.'.$key.' must be a list');
            }
        }
        $restrict = [];
        if (isset($bindings['restrict_keys'])) {
            if (! is_array($bindings['restrict_keys'])) {
                throw new InvalidArgumentException('restrict_keys must be an object with F and T');
            }
            foreach ($bindings['restrict_keys'] as $variant => $key) {
                if (! in_array($variant, ['F', 'T'], true) || ! is_string($key)) {
                    throw new InvalidArgumentException('restrict_keys must be an object with F and T');
                }
                $restrict[$variant] = $key;
            }
        }

        return [
            'lock_timeout' => self::timeout(self::stringBinding($bindings, 'lock_timeout'), 'lock_timeout'),
            'statement_timeout' => self::timeout(self::stringBinding($bindings, 'statement_timeout'), 'statement_timeout'),
            'dcat' => self::digest(self::stringBinding($bindings, 'dcat'), 'dcat'),
            'd_post_ref' => self::digest(self::stringBinding($bindings, 'd_post_ref'), 'd_post_ref'),
            'forward_statements' => self::statements($bindings['forward_statements'], false),
            'inverse_statements' => self::statements($bindings['inverse_statements'], false),
            'extracted_lines' => self::statements($bindings['extracted_lines'], true),
            'created_roles' => self::roles($bindings['created_roles']),
            'restrict_keys' => self::restrictKeys($restrict),
        ];
    }

    /**
     * @param  list<mixed>  $statements
     * @return list<string>
     */
    private static function statements(array $statements, bool $grantOrRevokeOnly): array
    {
        if (! array_is_list($statements)) {
            throw new InvalidArgumentException('statements must be a list');
        }
        $out = [];
        foreach ($statements as $statement) {
            if (! is_string($statement)) {
                throw new InvalidArgumentException('a statement must be a string');
            }
            $out[] = self::normaliseStatement($statement, $grantOrRevokeOnly);
        }

        return $out;
    }

    private static function normaliseStatement(string $raw, bool $grantOrRevokeOnly): string
    {
        if (preg_match('/[^\x0A\x20-\x7E]/', $raw) === 1 || str_contains($raw, "\n")) {
            throw new InvalidArgumentException('a statement must be one printable ASCII line');
        }
        $line = trim($raw);
        if (str_contains($line, '--') || str_contains($line, '/*') || str_contains($line, '\\')) {
            throw new InvalidArgumentException('a statement must not carry a comment or backslash');
        }
        if (str_ends_with($line, ';')) {
            $line = substr($line, 0, -1);
        }
        if ($line === '' || str_contains($line, ';')) {
            throw new InvalidArgumentException('a statement must be a single statement');
        }
        if ($grantOrRevokeOnly && preg_match(self::KEPT_LINE, $line) !== 1) {
            throw new InvalidArgumentException('an extracted line is not a TABLE or SEQUENCE grant or revoke');
        }
        if (! $grantOrRevokeOnly && preg_match('/\A(?:BEGIN|COMMIT|DO|SET|RESET|DROP ROLE)\b/', $line) === 1) {
            throw new InvalidArgumentException('framing, session settings and T2 drops are written by the generator');
        }

        return $line;
    }

    /**
     * @param  list<mixed>  $roles
     * @return list<string>
     */
    private static function roles(array $roles): array
    {
        if (! array_is_list($roles)) {
            throw new InvalidArgumentException('created_roles must be a list');
        }
        $out = [];
        foreach ($roles as $role) {
            if (! is_string($role) || preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/', $role) !== 1) {
                throw new InvalidArgumentException('a created role must be a plain identifier');
            }
            if (in_array($role, $out, true)) {
                throw new InvalidArgumentException('a created role is repeated');
            }
            $out[] = $role;
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $supplied
     * @return array{F: string, T: string}
     */
    private static function restrictKeys(array $supplied): array
    {
        $keys = [];
        foreach (['F', 'T'] as $variant) {
            if (array_key_exists($variant, $supplied)) {
                if (preg_match('/\A[A-Za-z0-9]{1,64}\z/', $supplied[$variant]) !== 1) {
                    throw new InvalidArgumentException('restrict key must be 1 to 64 ASCII letters or digits');
                }
                $keys[$variant] = $supplied[$variant];

                continue;
            }
            do {
                $key = self::freshKey();
            } while (in_array($key, $keys, true));
            $keys[$variant] = $key;
        }
        if ($keys['F'] === $keys['T']) {
            throw new InvalidArgumentException('F and T require distinct restrict keys');
        }

        return $keys;
    }

    private static function freshKey(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * @param  array{lock_timeout: string, statement_timeout: string}  $timeouts
     * @param  list<string>  $statements
     * @param  list<string>  $createdRoles
     */
    private static function render(string $variant, string $preHash, string $postHash, array $statements, array $createdRoles, array $timeouts, ?string $key): string
    {
        $held = str_ends_with($variant, '-held');
        $inverse = str_starts_with($variant, 'T');
        $lines = [];
        if ($held) {
            $lines[] = 'BEGIN;';
        } else {
            $lines[] = '\\restrict '.$key;
        }
        $lines[] = "SET LOCAL lock_timeout = '{$timeouts['lock_timeout']}';";
        $lines[] = "SET LOCAL statement_timeout = '{$timeouts['statement_timeout']}';";
        $lines[] = 'SET LOCAL search_path = pg_catalog, pg_temp;';
        $lines[] = self::doBlock(R6cAssertionBodies::precondition($preHash), 'r6c');
        foreach ($statements as $statement) {
            $lines[] = $statement.';';
        }
        if ($inverse) {
            foreach (array_reverse($createdRoles) as $role) {
                $lines[] = self::doBlock(R6cAssertionBodies::t2Guard($role), 't2');
                $lines[] = 'DROP ROLE "'.$role.'";';
            }
        }
        $lines[] = self::doBlock(R6cAssertionBodies::postcondition($postHash), 'r6c');
        if ($held) {
            $lines[] = 'COMMIT;';
        }
        $sql = implode("\n", $lines)."\n";
        self::assertPrintableAscii($sql, 'generated SQL');

        return $sql;
    }

    private static function doBlock(string $body, string $tag): string
    {
        return 'DO $'.$tag.'$'.$body.'$'.$tag.'$;';
    }

    private static function assertPrintableAscii(string $text, string $what): void
    {
        if (preg_match('/[^\x0A\x20-\x7E]/', $text, $match, PREG_OFFSET_CAPTURE) === 1) {
            throw new R6cGeneratorGRefusal($what.' is not printable ASCII at byte '.$match[0][1]);
        }
    }

    /** @param  array<string, mixed>  $bindings */
    private static function stringBinding(array $bindings, string $key): string
    {
        $value = $bindings[$key] ?? null;
        if (! is_string($value)) {
            throw new InvalidArgumentException('bindings.'.$key.' must be a string');
        }

        return $value;
    }

    private static function digest(string $value, string $label): string
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $value) !== 1) {
            throw new InvalidArgumentException($label.' must be a sha256 hex digest');
        }

        return $value;
    }

    private static function timeout(string $value, string $label): string
    {
        if (preg_match('/\A[0-9]{1,9}(?:ms|s|min)?\z/', $value) !== 1) {
            throw new InvalidArgumentException($label.' must be an A11 duration token');
        }

        return $value;
    }
}
