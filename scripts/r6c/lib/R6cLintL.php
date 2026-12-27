<?php

declare(strict_types=1);

/*
| DMS-SPN4-READY-PILOT-1 R6-C — lint L (OD-R6-2 v20 §6.5; rows A3 item 1, A20).
| Effective successor sha256
| cbb6b14a155b3ca72ada3d99bc36a319759b29dc83afc79cee488872b26c19d0.
|
| An ALLOWLIST over the four generated SQL artefacts F, T, F-held and T-held.
| Anything this class does not recognise as one of the seventeen rows of §6.5
| (row 17 withdrawn) fails. It never executes SQL, never opens a database
| connection and never loads the application: no Laravel bootstrap, no
| Composer autoload, no environment file. It reads two files — the artefact and
| a JSON context of IAR-0 facts and the A8 change set — and returns findings.
|
| The context is restricted-pack material (it names production roles); the
| findings name rows and statement numbers, never statement text.
|
| Plain PHP 8.3, no namespace, no dependency, so it can be staged and run where
| §6.1/§11.3 require (off the production host for G, and at B6 on the staged
| files) without the application.
*/

require_once __DIR__.'/R6cAssertionBodies.php';

final class R6cLintL
{
    public const VARIANTS = ['F', 'T', 'F-held', 'T-held'];

    public const CONTEXT_SCHEMA = 'r6c-lint-context/2';

    /** A plain identifier, the form RuntimeGrantPlan::quote() accepts. */
    private const IDENT = '[a-z_][a-z0-9_]{0,62}';

    /** An identifier as written: bare plain, or double-quoted plain. */
    private const NAME = '(?:"[a-z_][a-z0-9_]{0,62}"|[a-z_][a-z0-9_]{0,62})';

    private const TIMEOUT_VALUE = "'[0-9]{1,9}(?:ms|s|min)?'";

    /** Kinds `ALTER <kind> … OWNER TO` may name (row 5). */
    private const OWNER_KINDS = ['TABLE', 'SEQUENCE', 'VIEW', 'MATERIALIZED VIEW', 'FOREIGN TABLE', 'FUNCTION', 'PROCEDURE', 'TYPE', 'DOMAIN', 'SCHEMA'];

    /** Object privileges per GRANT kind (row 6). */
    private const GRANT_KINDS = [
        'TABLE' => ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER'],
        'SEQUENCE' => ['USAGE', 'SELECT', 'UPDATE'],
        'FUNCTION' => ['EXECUTE'],
        'PROCEDURE' => ['EXECUTE'],
        'SCHEMA' => ['USAGE', 'CREATE'],
        'TYPE' => ['USAGE'],
        'DOMAIN' => ['USAGE'],
    ];

    /** IAR-0 object kinds a `ON TABLE` grant may target (a view is granted ON TABLE). */
    private const TABLE_LIKE = ['TABLE', 'VIEW', 'MATERIALIZED VIEW', 'FOREIGN TABLE'];

    private const COLUMN_PRIVILEGES = ['SELECT', 'INSERT', 'UPDATE', 'REFERENCES'];

    /** Default-privilege object types and the privileges acldefault() gives their owner. */
    private const DEFAULT_ACL_OWNER = [
        'TABLES' => ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER'],
        'SEQUENCES' => ['USAGE', 'SELECT', 'UPDATE'],
        'FUNCTIONS' => ['EXECUTE'],
        'TYPES' => ['USAGE'],
        'SCHEMAS' => ['USAGE', 'CREATE'],
    ];

    /** What acldefault() gives PUBLIC for each default-privilege object type (PostgreSQL 16). */
    private const DEFAULT_ACL_PUBLIC = [
        'TABLES' => [],
        'SEQUENCES' => [],
        'FUNCTIONS' => ['EXECUTE'],
        'TYPES' => ['USAGE'],
        'SCHEMAS' => [],
    ];

    /** Role attributes CREATE ROLE may carry (row 11). */
    private const CREATE_ROLE_ATTRIBUTES = ['LOGIN', 'NOLOGIN', 'INHERIT', 'NOINHERIT', 'NOSUPERUSER', 'NOCREATEDB', 'NOCREATEROLE', 'NOREPLICATION', 'NOBYPASSRLS'];

    /** Role attributes ALTER ROLE may set, each mapped to (IAR-0 key, value) (row 13). */
    private const ALTER_ROLE_ATTRIBUTES = [
        'LOGIN' => ['LOGIN', true], 'NOLOGIN' => ['LOGIN', false],
        'INHERIT' => ['INHERIT', true], 'NOINHERIT' => ['INHERIT', false],
        'CREATEDB' => ['CREATEDB', true], 'NOCREATEDB' => ['CREATEDB', false],
        'CREATEROLE' => ['CREATEROLE', true], 'NOCREATEROLE' => ['CREATEROLE', false],
        'NOSUPERUSER' => ['SUPERUSER', false],
        'NOREPLICATION' => ['REPLICATION', false],
        'NOBYPASSRLS' => ['BYPASSRLS', false],
    ];

    /** Words a pinned DO body may never contain outside its string literals (row 4 defence in depth). */
    private const DO_BODY_FORBIDDEN = ['EXECUTE', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'COPY', 'ALTER', 'CREATE', 'DROP', 'GRANT', 'REVOKE', 'CALL', 'LOAD', 'SET', 'RESET', 'SET_CONFIG', 'PG_TERMINATE_BACKEND', 'PG_CANCEL_BACKEND', 'PG_RELOAD_CONF', 'PG_PROMOTE', 'PG_ROTATE_LOGFILE'];

    /**
     * Word PREFIXES a pinned DO body may never contain (review 68st L-4): every
     * dblink_* call, every large-object lo_* call, the file functions, and the
     * *_to_xml functions that run a query text (dynamic SQL inside pg_catalog).
     */
    private const DO_BODY_FORBIDDEN_PREFIXES = ['DBLINK', 'LO_', 'PG_READ_FILE', 'PG_READ_BINARY_FILE', 'PG_FILE_', 'PG_LS_', 'PG_STAT_FILE', 'QUERY_TO_XML', 'CURSOR_TO_XML', 'TABLE_TO_XML', 'SCHEMA_TO_XML', 'DATABASE_TO_XML'];

    /** @var array<string, mixed> */
    private array $context;

    /** @var list<string> */
    private array $findings = [];

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(array $context)
    {
        $problems = self::validateContext($context);
        if ($problems !== []) {
            throw new InvalidArgumentException('lint context invalid: '.implode('; ', $problems));
        }
        $this->context = $context;
    }

    public static function fromContextFile(string $path): self
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new InvalidArgumentException('lint context unreadable.');
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            throw new InvalidArgumentException('lint context is not a JSON object.');
        }

        return new self($decoded);
    }

    /**
     * Lints one artefact. An empty list is PASS.
     *
     * @return list<string>
     */
    public function lint(string $sql, string $variant): array
    {
        if (! in_array($variant, self::VARIANTS, true)) {
            throw new InvalidArgumentException('unknown variant.');
        }
        $this->findings = [];
        $held = str_ends_with($variant, '-held');
        $inverse = str_starts_with($variant, 'T');

        if (preg_match('/[^\x0A\x20-\x7E]/', $sql) === 1) {
            $this->fail(0, 'file', 'only printable ASCII and LF line endings are allowed (no CR, tab, NUL or non-ASCII byte)');

            return $this->findings;
        }

        $body = $sql;
        if (! $held) {
            $newline = strpos($sql, "\n");
            $first = $newline === false ? $sql : substr($sql, 0, $newline);
            if (preg_match('/\A\\\\restrict [A-Za-z0-9]{1,64}\z/', $first) !== 1) {
                $this->fail(1, 'row 1', 'line 1 must be `\\restrict <key>` in F and T');

                return $this->findings;
            }
            $body = $newline === false ? '' : substr($sql, $newline + 1);
        }

        $statements = $this->split($body);
        if ($statements === null) {
            return $this->findings;
        }
        if ($statements === []) {
            $this->fail(0, 'file', 'no statement');

            return $this->findings;
        }

        $index = 0;
        $count = count($statements);
        if ($held) {
            if ($statements[0] !== 'BEGIN') {
                $this->fail(1, 'row 2', 'a held variant must start with BEGIN;');
            }
            if ($statements[$count - 1] !== 'COMMIT') {
                $this->fail($count, 'row 2', 'a held variant must end with COMMIT;');
            }
            $index = 1;
            $count--;
        }

        $required = [
            '/\ASET LOCAL lock_timeout = '.self::TIMEOUT_VALUE.'\z/',
            '/\ASET LOCAL statement_timeout = '.self::TIMEOUT_VALUE.'\z/',
            '/\ASET LOCAL search_path = pg_catalog, pg_temp\z/',
        ];
        foreach ($required as $offset => $pattern) {
            $at = $index + $offset;
            if ($at >= $count || preg_match($pattern, $statements[$at]) !== 1) {
                $this->fail($at + 1, 'row 3', 'the first three statements must be SET LOCAL lock_timeout, statement_timeout, search_path = pg_catalog, pg_temp, in that order');

                return $this->findings;
            }
        }
        $index += 3;

        if ($index >= $count || $this->doKind($statements[$index], $index + 1) !== 'precondition') {
            $this->fail($index + 1, 'row 4', 'the statement after the three SET LOCAL lines must be the pinned precondition DO block');
        }
        if ($count - 1 <= $index || $this->doKind($statements[$count - 1], $count) !== 'postcondition') {
            $this->fail($count, 'row 4', 'the last statement must be the pinned postcondition DO block');
        }

        for ($i = $index + 1; $i < $count - 1; $i++) {
            $statement = $statements[$i];
            $number = $i + 1;
            if (str_starts_with($statement, 'DO ')) {
                $kind = $this->doKind($statement, $number);
                if ($kind !== 't2_guard') {
                    if ($kind !== null) {
                        $this->fail($number, 'row 4', 'a '.$kind.' DO block may appear only at its fixed position');
                    }

                    continue;
                }
                $next = $statements[$i + 1] ?? '';
                if (! $inverse || preg_match('/\ADROP ROLE /', $next) !== 1) {
                    $this->fail($number, 'row 4', 'a T2 guard DO block must immediately precede a DROP ROLE in T');
                }

                continue;
            }
            if (preg_match('/\ADROP ROLE ('.self::NAME.')\z/', $statement, $drop) === 1) {
                $previous = $statements[$i - 1];
                if (! str_starts_with($previous, 'DO ') || $this->doKind($previous, $i, false) !== 't2_guard') {
                    $this->fail($number, 'row 12', 'every DROP ROLE must be preceded by its pinned T2 guard');
                } elseif (! $this->t2GuardMatchesRole($previous, self::unquote($drop[1]))) {
                    // §6.4 "for that role", row 12 "each preceded by ITS guard" (review 68st L-1).
                    // The role is the approved DROP ROLE binding; L reconstructs that guard itself.
                    $this->fail($number, 'row 12', 'the preceding T2 guard is pinned for another role');
                }
            } elseif (preg_match('/\ADROP ROLE /', $statement) === 1) {
                $this->fail($number, 'row 12', 'DROP ROLE names exactly one role');
            }
            $this->statement($statement, $number, $inverse);
        }

        return $this->findings;
    }

    /** One body statement (rows 5–16). */
    private function statement(string $s, int $n, bool $inverse): void
    {
        $name = self::NAME;

        if (preg_match('/\A(?:BEGIN|COMMIT|ROLLBACK|START TRANSACTION|SAVEPOINT|RELEASE|END|ABORT|PREPARE TRANSACTION)\b/', $s) === 1) {
            $this->fail($n, 'rejected', 'transaction control outside row 2');

            return;
        }
        if (preg_match('/\A(?:SET|RESET)\b/i', $s) === 1) {
            $this->fail($n, 'row 3', 'no SET, SET LOCAL, SET SESSION, SET ROLE or RESET beyond the three leading SET LOCAL lines');

            return;
        }

        // Row 15 before row 5: ALTER DATABASE … OWNER TO.
        if (preg_match('/\AALTER DATABASE ('.$name.') OWNER TO ('.$name.')\z/', $s, $m) === 1) {
            $db = self::unquote($m[1]);
            $target = self::unquote($m[2]);
            if ($db !== $this->context['application_database']) {
                $this->fail($n, 'row 15', 'only the application database may change owner');
            }
            $expected = $inverse ? $this->context['iar0']['database_owner'] : $this->context['roles']['bootstrap_superuser'];
            if ($target !== $expected) {
                $this->fail($n, 'row 15', $inverse ? 'T must return the database to its IAR-0 owner' : 'F may give the database only to the bootstrap superuser');
            }

            return;
        }

        // Row 5.
        $kinds = implode('|', self::OWNER_KINDS);
        if (preg_match('/\AALTER ('.$kinds.') (.+) OWNER TO ('.$name.')\z/', $s, $m) === 1) {
            $this->ownerTo($m[1], $m[2], self::unquote($m[3]), $n);

            return;
        }

        // Row 10.
        if (preg_match('/\AALTER TABLE ('.$name.'\.'.$name.') ENABLE TRIGGER ('.$name.')\z/', $s, $m) === 1) {
            $key = self::unquoteQualified($m[1]).' '.self::unquote($m[2]);
            if (! in_array($key, $this->context['iar0']['triggers_enabled_origin'], true)) {
                $this->fail($n, 'row 10', 'ENABLE TRIGGER only where IAR-0 shows tgenabled = O');
            }

            return;
        }
        if (preg_match('/\AALTER TABLE .* DISABLE (?:ALWAYS )?TRIGGER\b/', $s) === 1) {
            $this->fail($n, 'row 10', 'DISABLE TRIGGER is always rejected');

            return;
        }

        // Row 9.
        if (preg_match('/\AALTER FUNCTION (.+?) (SET ([a-z_][a-z0-9_.]*) = (.+)|RESET ([a-z_][a-z0-9_.]*))\z/', $s, $m) === 1) {
            $this->functionSetting($m[1], $m, $n, $inverse);

            return;
        }

        // Row 8.
        if (str_starts_with($s, 'ALTER DEFAULT PRIVILEGES ')) {
            $this->defaultPrivileges($s, $n, $inverse);

            return;
        }

        // Rows 13 and 14.
        if (preg_match('/\AALTER ROLE ('.$name.') (?:IN DATABASE ('.$name.') )?(SET ([a-z_][a-z0-9_.]*) = (.+)|RESET ([a-z_][a-z0-9_.]*))\z/', $s, $m) === 1) {
            $this->roleSetting($m, $n);

            return;
        }
        if (preg_match('/\AALTER ROLE ('.$name.')(?: WITH)? (.+)\z/', $s, $m) === 1) {
            $this->alterRole(self::unquote($m[1]), $m[2], $n);

            return;
        }

        // Row 11.
        if (preg_match('/\ACREATE ROLE ('.$name.')(?:(?: WITH)? (.+))?\z/', $s, $m) === 1) {
            $this->createRole(self::unquote($m[1]), $m[2] ?? '', $n);

            return;
        }

        // Row 12.
        if (preg_match('/\ADROP ROLE ('.$name.')\z/', $s, $m) === 1) {
            if (! $inverse) {
                $this->fail($n, 'row 12', 'DROP ROLE is allowed in T only');
            } elseif (! in_array(self::unquote($m[1]), $this->context['change_set']['created_roles'], true)) {
                $this->fail($n, 'row 12', 'DROP ROLE only of a role the change set creates');
            }

            return;
        }

        // Row 16 CREATE amendment: only the runtime revoke in F and the IAR-0
        // restore GRANT in T. PUBLIC, other roles, GRANT in F, REVOKE in T, and
        // mixed CREATE lists stay rejected.
        if (preg_match('/\A(GRANT|REVOKE) CREATE ON DATABASE ('.$name.') (TO|FROM) (PUBLIC|'.$name.')\z/', $s, $m) === 1) {
            $runtime = $this->context['roles']['runtime'];
            $database = self::unquote($m[2]);
            $grantee = self::unquote($m[4]);
            if (! in_array($database, $this->context['iar0']['databases'], true)) {
                $this->fail($n, 'row 16', 'the database is not named in IAR-0');

                return;
            }
            if ($grantee !== $runtime) {
                $this->fail($n, 'row 16', 'CREATE ON DATABASE is allowed only for the runtime role');

                return;
            }
            if (! $inverse && ($m[1] !== 'REVOKE' || $m[3] !== 'FROM')) {
                $this->fail($n, 'row 16', 'in F, CREATE ON DATABASE may only be revoked from the runtime');

                return;
            }
            if ($inverse && ($m[1] !== 'GRANT' || $m[3] !== 'TO')) {
                $this->fail($n, 'row 16', 'in T, CREATE ON DATABASE may only be restored to the runtime');

                return;
            }

            return;
        }

        // Row 16.
        if (preg_match('/\A(GRANT|REVOKE) ((?:CONNECT|TEMPORARY)(?:, (?:CONNECT|TEMPORARY))?) ON DATABASE ('.$name.') (TO|FROM) (PUBLIC|'.$name.')\z/', $s, $m) === 1) {
            if (($m[1] === 'GRANT') !== ($m[4] === 'TO')) {
                $this->fail($n, 'row 16', 'GRANT … TO or REVOKE … FROM');
            }
            $privileges = explode(', ', $m[2]);
            if (count($privileges) !== count(array_unique($privileges))) {
                $this->fail($n, 'row 16', 'a privilege is repeated');
            }
            if (! in_array(self::unquote($m[3]), $this->context['iar0']['databases'], true)) {
                $this->fail($n, 'row 16', 'the database is not named in IAR-0');
            }
            // v19 §6.5 row 16 lists `TO|FROM PUBLIC|<role>` with a database-only
            // constraint (A21 item 3 revokes PUBLIC CONNECT, TEMPORARY): PUBLIC is
            // allowed here as written; a role still needs the change set or IAR-0.
            $this->grantee($m[5], $n, 'row 16', true);

            return;
        }

        // Row 7.
        if (preg_match('/\AGRANT ('.$name.') TO ('.$name.') WITH INHERIT (TRUE|FALSE), SET (TRUE|FALSE), ADMIN FALSE\z/', $s, $m) === 1) {
            $this->membership(self::unquote($m[1]), self::unquote($m[2]), $m[3] === 'TRUE', $m[4] === 'TRUE', $n);

            return;
        }
        if (preg_match('/\AREVOKE ('.$name.') FROM ('.$name.')\z/', $s, $m) === 1) {
            $this->membership(self::unquote($m[1]), self::unquote($m[2]), null, null, $n);

            return;
        }

        // Row 6.
        if (preg_match('/\A(GRANT|REVOKE) /', $s) === 1) {
            $this->objectPrivilege($s, $n);

            return;
        }

        $this->fail($n, 'rejected', 'not an allowlisted statement form');
    }

    private function ownerTo(string $kind, string $object, string $target, int $n): void
    {
        $name = self::NAME;
        if ($kind === 'SCHEMA') {
            if (preg_match('/\A'.$name.'\z/', $object) !== 1) {
                $this->fail($n, 'row 5', 'a schema name must be a single plain identifier');

                return;
            }
            $plain = self::unquote($object);
        } elseif ($kind === 'FUNCTION' || $kind === 'PROCEDURE') {
            $plain = $this->signature($object);
            if ($plain === null) {
                $this->fail($n, 'row 5', 'a routine must be named by its schema-qualified signature');

                return;
            }
        } else {
            if (preg_match('/\A'.$name.'\.'.$name.'\z/', $object) !== 1) {
                $this->fail($n, 'row 5', 'unqualified or wrongly quoted object name');

                return;
            }
            $plain = self::unquoteQualified($object);
        }
        if (! in_array($plain, $this->context['iar0']['objects'][$kind] ?? [], true)) {
            $this->fail($n, 'row 5', 'the object is not present in IAR-0');
        }
        $roles = $this->context['roles'];
        $allowed = array_merge([$roles['owner'], $roles['runtime'], $roles['bootstrap_superuser']], $this->context['iar0']['owners']);
        if ($target === 'pg_database_owner') {
            if (! ($kind === 'SCHEMA' && $plain === 'public')) {
                $this->fail($n, 'row 5', 'pg_database_owner may own only the public schema');
            }

            return;
        }
        if (! in_array($target, $allowed, true)) {
            $this->fail($n, 'row 5', 'the target owner is neither a change-set role nor an IAR-0 owner');
        }
    }

    /**
     * Row 9. RESET is the inverse of a SET the change set makes: §6.5 row 9 allows
     * only `SET search_path = pg_catalog, pg_temp` on a guard (the change set) and
     * other parameters "only to their IAR-0 value", so the one RESET T needs is a
     * guard's search_path where IAR-0 shows none (§6.3 proconfig, A21 item 6). Any
     * other RESET — `RESET all` in any case (review 68st H-1), a guard's
     * search_path in F or where IAR-0 has one (M-1), a parameter IAR-0 shows —
     * fails, mirroring row 14.
     *
     * @param  array<int, string>  $m
     */
    private function functionSetting(string $object, array $m, int $n, bool $inverse): void
    {
        $signature = $this->signature($object);
        if ($signature === null) {
            $this->fail($n, 'row 9', 'a function must be named by its schema-qualified signature');

            return;
        }
        $isGuard = in_array($signature, $this->context['change_set']['guard_functions'], true);
        $iar0 = $this->context['iar0']['function_settings'][$signature] ?? null;
        if (! $isGuard && ! in_array($signature, $this->context['iar0']['objects']['FUNCTION'], true)) {
            $this->fail($n, 'row 9', 'the function is not present in IAR-0');

            return;
        }
        $settings = is_array($iar0) ? $iar0 : [];
        $param = ($m[5] ?? '') !== '' ? $m[5] : $m[3];
        if (strcasecmp($param, 'all') === 0) {
            $this->fail($n, 'row 9', 'RESET ALL / SET ALL on a function is never allowed');

            return;
        }
        if (($m[5] ?? '') !== '') {
            if (array_key_exists($param, $settings)) {
                $this->fail($n, 'row 9', 'RESET would remove a setting IAR-0 shows');
            } elseif (! $isGuard || $param !== 'search_path') {
                $this->fail($n, 'row 9', 'RESET only of a guard function search_path the change set sets');
            } elseif (! $inverse) {
                $this->fail($n, 'row 9', 'in F a guard function gets exactly search_path = pg_catalog, pg_temp; RESET is T-only');
            }

            return;
        }
        $value = $m[4];
        if ($param === 'search_path' && $value === 'pg_catalog, pg_temp' && $isGuard) {
            return;
        }
        if ($isGuard && $param === 'search_path') {
            $this->fail($n, 'row 9', 'a guard function gets exactly search_path = pg_catalog, pg_temp');

            return;
        }
        if (! array_key_exists($param, $settings) || $settings[$param] !== $value) {
            $this->fail($n, 'row 9', 'a function setting may only be set to its IAR-0 value');
        }
    }

    private function defaultPrivileges(string $s, int $n, bool $inverse): void
    {
        $name = self::NAME;
        $types = implode('|', array_keys(self::DEFAULT_ACL_OWNER));
        $pattern = '/\AALTER DEFAULT PRIVILEGES FOR ROLE ('.$name.')(?: IN SCHEMA ('.$name.'))? (?:(GRANT) ([A-Z]+(?:, [A-Z]+)*) ON ('.$types.') TO (PUBLIC|'.$name.')( WITH GRANT OPTION)?|(REVOKE) ([A-Z]+(?:, [A-Z]+)*) ON ('.$types.') FROM (PUBLIC|'.$name.'))\z/';
        if (preg_match($pattern, $s, $m) !== 1) {
            $this->fail($n, 'row 8', 'not an allowlisted ALTER DEFAULT PRIVILEGES form (one grantee, no GRANT OPTION FOR, no CASCADE)');

            return;
        }
        $role = self::unquote($m[1]);
        $schema = ($m[2] ?? '') === '' ? null : self::unquote($m[2]);
        $grant = ($m[3] ?? '') === 'GRANT';
        $privileges = explode(', ', $grant ? $m[4] : $m[9]);
        $type = $grant ? $m[5] : $m[10];
        $grantee = self::unquote($grant ? $m[6] : $m[11]);
        $grantable = $grant && ($m[7] ?? '') !== '';

        [$added, $narrowed] = $this->defaultAclAtoms();
        foreach ($privileges as $privilege) {
            if (! in_array($privilege, self::DEFAULT_ACL_OWNER[$type], true)) {
                $this->fail($n, 'row 8', 'a privilege does not apply to that object type');

                return;
            }
            $key = self::atom($role, $schema, $type, $grantee, $privilege);
            if ($inverse) {
                // T: GRANT re-creates an IAR-0 added entry (with its grant option); REVOKE (no schema) re-creates a narrowing.
                $ok = $grant
                    ? (array_key_exists($key, $added) && $added[$key] === $grantable)
                    : ($schema === null && array_key_exists($key, $narrowed));
            } else {
                // F: REVOKE removes an IAR-0 added entry; GRANT (no schema, no grant option) restores a narrowed built-in entry.
                $ok = $grant
                    ? ($schema === null && ! $grantable && array_key_exists($key, $narrowed))
                    : array_key_exists($key, $added);
            }
            if (! $ok) {
                $this->fail($n, 'row 8', $inverse
                    ? 'in T only the GRANT that re-creates an IAR-0 entry and the REVOKE that re-creates an IAR-0 narrowing row are allowed'
                    : 'in F only the REVOKE of an IAR-0 added entry and the exact built-in-restoring GRANT of an IAR-0 narrowing row are allowed');

                return;
            }
        }
    }

    /**
     * The IAR-0 default-privilege rows split into the entries each row ADDS to
     * the built-in default and the built-in entries a schema-less row LACKS.
     *
     * @return array{0: array<string, bool>, 1: array<string, bool>}
     */
    private function defaultAclAtoms(): array
    {
        $added = [];
        $narrowed = [];
        foreach ($this->context['iar0']['default_acl'] as $row) {
            $type = $row['objtype'];
            $builtin = [];
            foreach (self::DEFAULT_ACL_OWNER[$type] as $privilege) {
                $builtin[$row['role'].'|'.$privilege] = true;
            }
            foreach (self::DEFAULT_ACL_PUBLIC[$type] as $privilege) {
                $builtin['PUBLIC|'.$privilege] = true;
            }
            $present = [];
            foreach ($row['entries'] as $entry) {
                $short = $entry['grantee'].'|'.$entry['privilege'];
                $present[$short] = true;
                if (! isset($builtin[$short]) || $entry['grantable'] === true) {
                    $added[self::atom($row['role'], $row['schema'], $type, $entry['grantee'], $entry['privilege'])] = (bool) $entry['grantable'];
                }
            }
            if ($row['schema'] === null) {
                foreach (array_keys($builtin) as $short) {
                    if (! isset($present[$short])) {
                        [$grantee, $privilege] = explode('|', $short, 2);
                        $narrowed[self::atom($row['role'], null, $type, $grantee, $privilege)] = false;
                    }
                }
            }
        }

        return [$added, $narrowed];
    }

    private static function atom(string $role, ?string $schema, string $type, string $grantee, string $privilege): string
    {
        return implode('|', [$role, $schema ?? '-', $type, $grantee, $privilege]);
    }

    /** @param  array<int, string>  $m */
    private function roleSetting(array $m, int $n): void
    {
        $role = self::unquote($m[1]);
        $database = ($m[2] ?? '') === '' ? null : self::unquote($m[2]);
        $reset = ($m[6] ?? '') !== '';
        $param = $reset ? $m[6] : $m[4];
        $settings = array_merge($this->context['iar0']['role_settings'], $this->context['change_set']['role_settings']);
        foreach ($settings as $setting) {
            if ($setting['role'] !== $role || $setting['database'] !== $database || $setting['param'] !== $param) {
                continue;
            }
            if ($reset || $setting['value'] === $m[5]) {
                return;
            }
        }
        $this->fail($n, 'row 14', 'role settings only from IAR-0 or the change set, with their recorded values');
    }

    private function alterRole(string $role, string $attributes, int $n): void
    {
        if (in_array($role, $this->context['change_set']['created_roles'], true) || ! isset($this->context['iar0']['roles'][$role])) {
            $this->fail($n, 'row 13', 'ALTER ROLE attributes only on a role IAR-0 shows');

            return;
        }
        $iar0 = $this->context['iar0']['roles'][$role];
        $tokens = $this->attributeTokens($attributes, $n, 'row 13');
        if ($tokens === null) {
            return;
        }
        foreach ($tokens as $token => $value) {
            if ($token === 'CONNECTION LIMIT') {
                if (($iar0['CONNECTION_LIMIT'] ?? null) !== $value) {
                    $this->fail($n, 'row 13', 'CONNECTION LIMIT differs from IAR-0');
                }

                continue;
            }
            if (! isset(self::ALTER_ROLE_ATTRIBUTES[$token])) {
                $this->fail($n, 'row 13', 'attribute not allowed (never SUPERUSER, REPLICATION, BYPASSRLS or PASSWORD)');

                continue;
            }
            [$key, $expected] = self::ALTER_ROLE_ATTRIBUTES[$token];
            if (($iar0[$key] ?? null) !== $expected) {
                $this->fail($n, 'row 13', 'an attribute is not set to its exact IAR-0 value');
            }
        }
    }

    private function createRole(string $role, string $attributes, int $n): void
    {
        if (! in_array($role, $this->context['change_set']['created_roles'], true)) {
            $this->fail($n, 'row 11', 'CREATE ROLE only of a role the change set names');
        }
        $tokens = $this->attributeTokens($attributes, $n, 'row 11');
        if ($tokens === null) {
            return;
        }
        foreach (array_keys($tokens) as $token) {
            if ($token !== 'CONNECTION LIMIT' && ! in_array($token, self::CREATE_ROLE_ATTRIBUTES, true)) {
                $this->fail($n, 'row 11', 'attribute not allowed (no PASSWORD, IN ROLE, ROLE, ADMIN, VALID UNTIL or privileged attribute)');
            }
        }
    }

    /**
     * Splits an attribute list into single-word attributes and CONNECTION LIMIT.
     *
     * @return array<string, int|true>|null
     */
    private function attributeTokens(string $attributes, int $n, string $row): ?array
    {
        $tokens = [];
        $words = $attributes === '' ? [] : explode(' ', $attributes);
        for ($i = 0; $i < count($words); $i++) {
            $word = $words[$i];
            if ($word === 'CONNECTION' && ($words[$i + 1] ?? '') === 'LIMIT' && preg_match('/\A-?[0-9]{1,9}\z/', $words[$i + 2] ?? '') === 1) {
                $key = 'CONNECTION LIMIT';
                $value = (int) $words[$i + 2];
                if ($value < -1) {
                    $this->fail($n, $row, 'CONNECTION LIMIT below -1');

                    return null;
                }
                $i += 2;
            } elseif (preg_match('/\A[A-Z]+\z/', $word) === 1) {
                $key = $word;
                $value = true;
            } else {
                $this->fail($n, $row, 'unrecognised role attribute');

                return null;
            }
            if (isset($tokens[$key])) {
                $this->fail($n, $row, 'a role attribute is repeated');

                return null;
            }
            $tokens[$key] = $value;
        }

        return $tokens;
    }

    private function membership(string $role, string $member, ?bool $inherit, ?bool $set, int $n): void
    {
        $pairs = array_merge($this->context['change_set']['memberships'], $this->context['iar0']['memberships']);
        foreach ($pairs as $pair) {
            if ($pair['role'] !== $role || $pair['member'] !== $member) {
                continue;
            }
            if ($inherit === null) {
                return;
            }
            if ($pair['inherit'] === $inherit && ($pair['set'] === null || $pair['set'] === $set)) {
                return;
            }
        }
        $this->fail($n, 'row 7', 'membership pair or options not in the change set or IAR-0');
    }

    private function objectPrivilege(string $s, int $n): void
    {
        $name = self::NAME;
        $kinds = implode('|', array_keys(self::GRANT_KINDS));

        // The column-list form.
        if (preg_match('/\A(GRANT|REVOKE) ([A-Z]+) \(('.$name.'(?:, '.$name.')*)\) ON TABLE ('.$name.'\.'.$name.') (TO|FROM) (PUBLIC|'.$name.')( WITH GRANT OPTION)?\z/', $s, $m) === 1) {
            if (($m[1] === 'GRANT') !== ($m[5] === 'TO') || ($m[1] === 'REVOKE' && ($m[7] ?? '') !== '')) {
                $this->fail($n, 'row 6', 'GRANT … TO or REVOKE … FROM, grant option only on GRANT');

                return;
            }
            if (! in_array($m[2], self::COLUMN_PRIVILEGES, true)) {
                $this->fail($n, 'row 6', 'not a column privilege');

                return;
            }
            $object = self::unquoteQualified($m[4]);
            if (! $this->tableLike($object)) {
                $this->fail($n, 'row 6', 'the table is not present in IAR-0');
            }
            $known = $this->context['iar0']['columns'][$object] ?? [];
            $columns = array_map(self::unquote(...), explode(', ', $m[3]));
            foreach ($columns as $column) {
                if (! in_array($column, $known, true)) {
                    $this->fail($n, 'row 6', 'a column is not in IAR-0\'s inventory');

                    return;
                }
                if (($m[7] ?? '') !== '' && ! in_array('COLUMN '.$object.'.'.$column.' '.$m[2].' '.self::unquote($m[6]), $this->context['iar0']['grant_option_entries'], true)) {
                    $this->fail($n, 'row 6', 'WITH GRANT OPTION only where IAR-0 has that exact entry');

                    return;
                }
            }
            $this->grantee($m[6], $n, 'row 6');

            return;
        }

        if (preg_match('/\A(GRANT|REVOKE) ([A-Z]+(?:, [A-Z]+)*) ON ('.$kinds.') (\S+(?: \S+)*?) (TO|FROM) (PUBLIC|'.$name.')( WITH GRANT OPTION)?\z/', $s, $m) !== 1) {
            $this->fail($n, 'row 6', 'not an allowlisted GRANT/REVOKE form (one object, one grantee; no ALL … IN SCHEMA, no GRANTED BY, no CASCADE)');

            return;
        }
        [$verb, $list, $kind, $object, $direction, $grantee] = [$m[1], $m[2], $m[3], $m[4], $m[5], $m[6]];
        $withGrant = ($m[7] ?? '') !== '';
        if (($verb === 'GRANT') !== ($direction === 'TO') || ($verb === 'REVOKE' && $withGrant)) {
            $this->fail($n, 'row 6', 'GRANT … TO or REVOKE … FROM, grant option only on GRANT');

            return;
        }

        $privileges = explode(', ', $list);
        if ($privileges === ['ALL']) {
            if ($verb !== 'REVOKE' || ! in_array($kind, ['TABLE', 'SEQUENCE'], true)) {
                $this->fail($n, 'row 6', 'ALL is allowed only as REVOKE ALL ON TABLE|SEQUENCE');

                return;
            }
        } else {
            if (count($privileges) !== count(array_unique($privileges))) {
                $this->fail($n, 'row 6', 'a privilege is repeated');

                return;
            }
            foreach ($privileges as $privilege) {
                if (! in_array($privilege, self::GRANT_KINDS[$kind], true)) {
                    $this->fail($n, 'row 6', 'a privilege does not apply to that object kind');

                    return;
                }
            }
        }

        if ($kind === 'SCHEMA') {
            $plain = preg_match('/\A'.$name.'\z/', $object) === 1 ? self::unquote($object) : null;
        } elseif ($kind === 'FUNCTION' || $kind === 'PROCEDURE') {
            $plain = $this->signature($object);
        } else {
            $plain = preg_match('/\A'.$name.'\.'.$name.'\z/', $object) === 1 ? self::unquoteQualified($object) : null;
        }
        if ($plain === null) {
            $this->fail($n, 'row 6', 'unqualified, multiple or wrongly quoted object name');

            return;
        }
        $present = $kind === 'TABLE' ? $this->tableLike($plain) : in_array($plain, $this->context['iar0']['objects'][$kind] ?? [], true);
        if (! $present) {
            $this->fail($n, 'row 6', 'the object is not present in IAR-0');
        }
        if ($withGrant) {
            foreach ($privileges as $privilege) {
                if (! in_array($kind.' '.$plain.' '.$privilege.' '.self::unquote($grantee), $this->context['iar0']['grant_option_entries'], true)) {
                    $this->fail($n, 'row 6', 'WITH GRANT OPTION only where IAR-0 has that exact entry');

                    return;
                }
            }
        }
        $this->grantee($grantee, $n, 'row 6');
    }

    private function tableLike(string $object): bool
    {
        foreach (self::TABLE_LIKE as $kind) {
            if (in_array($object, $this->context['iar0']['objects'][$kind] ?? [], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rows 6 and 16. v19 §6.5 row 6 lists `TO|FROM <role>|PUBLIC` under the
     * constraint "grantees from the change set or IAR-0": PUBLIC is a grantee like
     * any other there, so it passes only when the change set or IAR-0 names
     * `PUBLIC` (review 68st M-2). Only row 16, whose constraint is the database
     * alone, allows PUBLIC unconditionally ($publicAllowed).
     */
    private function grantee(string $written, int $n, string $row, bool $publicAllowed = false): void
    {
        if ($written === 'PUBLIC' && $publicAllowed) {
            return;
        }
        $role = self::unquote($written);
        $allowed = array_merge($this->context['change_set']['grantees'], $this->context['iar0']['grantees']);
        if (! in_array($role, $allowed, true)) {
            $this->fail($n, $row, 'the grantee is not in the change set or IAR-0');
        }
    }

    /**
     * A schema-qualified routine signature, with plain quoted identifiers
     * unquoted, or null when it is not one.
     */
    private function signature(string $written): ?string
    {
        if (preg_match('/\A('.self::NAME.')\.('.self::NAME.')\(([a-z0-9_ ,."\[\]()]*)\)\z/', $written, $m) !== 1) {
            return null;
        }
        $args = $m[3];
        // Balanced parentheses only (review 68st L-5): `s.f(), s.g()` is two signatures.
        $depth = 0;
        foreach (str_split($args) as $char) {
            $depth += $char === '(' ? 1 : ($char === ')' ? -1 : 0);
            if ($depth < 0) {
                return null;
            }
        }
        if ($depth !== 0) {
            return null;
        }
        if (str_contains(preg_replace('/"'.self::IDENT.'"/', '', $args) ?? '"', '"')) {
            return null;
        }

        return self::unquote($m[1]).'.'.self::unquote($m[2]).'('.preg_replace('/"('.self::IDENT.')"/', '$1', $args).')';
    }

    /**
     * The kind of a DO statement when its body is pinned, else null (and a finding).
     */
    private function doKind(string $statement, int $n, bool $report = true): ?string
    {
        if (preg_match('/\ADO (\$([a-z_][a-z0-9_]{0,31})\$)(.*)\1\z/s', $statement, $m) !== 1) {
            if ($report) {
                $this->fail($n, 'row 4', 'not a DO $tag$ … $tag$ block');
            }

            return null;
        }
        $body = $m[3];
        try {
            $expected = $this->reconstructedBodies();
        } catch (InvalidArgumentException) {
            if ($report) {
                $this->fail($n, 'row 4', 'the DO body is not the reconstructed assertion instantiation');
            }

            return null;
        }
        foreach ($expected as $kind => $bodies) {
            if (in_array($body, $bodies, true)) {
                $problem = self::doBodyProblem($body, $kind !== 't2_guard');
                if ($problem !== null) {
                    if ($report) {
                        $this->fail($n, 'row 4', 'a pinned DO body '.$problem);
                    }

                    return null;
                }

                return $kind;
            }
        }
        if ($report) {
            $this->fail($n, 'row 4', 'the DO body is not the reconstructed assertion instantiation');
        }

        return null;
    }

    /**
     * Expected DO bodies reconstructed from the committed templates, digest body
     * and approved bindings. Caller-supplied hashes are not authority.
     *
     * @return array{precondition: list<string>, postcondition: list<string>, t2_guard: list<string>}
     */
    private function reconstructedBodies(): array
    {
        $pre = (string) ($this->context['expected_dcat']['precondition'] ?? '');
        $post = (string) ($this->context['expected_dcat']['postcondition'] ?? '');
        $guards = [];
        foreach ((array) ($this->context['change_set']['created_roles'] ?? []) as $role) {
            if (is_string($role)) {
                $guards[] = R6cAssertionBodies::t2Guard($role);
            }
        }

        return [
            'precondition' => [R6cAssertionBodies::precondition($pre)],
            'postcondition' => [R6cAssertionBodies::postcondition($post)],
            't2_guard' => array_values(array_unique($guards)),
        ];
    }

    /** True when the DO statement is the reconstructed T2 guard for that approved role. */
    private function t2GuardMatchesRole(string $statement, string $role): bool
    {
        if (preg_match('/\ADO (\$([a-z_][a-z0-9_]{0,31})\$)(.*)\1\z/s', $statement, $m) !== 1) {
            return false;
        }
        try {
            return $m[3] === R6cAssertionBodies::t2Guard($role);
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /** Defence in depth: a reviewed body still may not carry a writing or dynamic word. */
    private static function doBodyProblem(string $body, bool $allowSetConfig = false): ?string
    {
        if (str_contains($body, '\\')) {
            return 'carries a backslash';
        }
        $code = preg_replace("/'(?:[^']|'')*'/", "''", $body) ?? '';
        $code = preg_replace('/--[^\n]*/', '', $code) ?? '';
        foreach (self::DO_BODY_FORBIDDEN as $word) {
            if ($allowSetConfig && $word === 'SET_CONFIG') {
                continue;
            }
            if (preg_match('/(?<![A-Za-z0-9_])'.$word.'(?![A-Za-z0-9_])/i', $code) === 1) {
                return 'uses a forbidden word';
            }
        }
        foreach (self::DO_BODY_FORBIDDEN_PREFIXES as $prefix) {
            if (preg_match('/(?<![A-Za-z0-9_])'.$prefix.'/i', $code) === 1) {
                return 'uses a forbidden word';
            }
        }

        return null;
    }

    /**
     * Splits the file body into statements, outside dollar quotes and string
     * literals. Rejects comments, backslash commands and trailing text.
     *
     * @return list<string>|null
     */
    private function split(string $body): ?array
    {
        $statements = [];
        $current = '';
        $length = strlen($body);
        $number = 1;
        for ($i = 0; $i < $length; $i++) {
            $c = $body[$i];
            if ($c === '$' && preg_match('/\G\$((?:[a-z_][a-z0-9_]{0,31})?)\$/', $body, $m, 0, $i) === 1) {
                $tag = $m[0];
                $end = strpos($body, $tag, $i + strlen($tag));
                if ($end === false) {
                    $this->fail($number, 'file', 'an unterminated dollar quote');

                    return null;
                }
                $current .= substr($body, $i, $end + strlen($tag) - $i);
                $i = $end + strlen($tag) - 1;

                continue;
            }
            if ($c === "'") {
                $j = $i + 1;
                while (true) {
                    $j = strpos($body, "'", $j);
                    if ($j === false) {
                        $this->fail($number, 'file', 'an unterminated string literal');

                        return null;
                    }
                    if (($body[$j + 1] ?? '') === "'") {
                        $j += 2;

                        continue;
                    }
                    break;
                }
                $literal = substr($body, $i, $j - $i + 1);
                if (str_contains($literal, '\\')) {
                    $this->fail($number, 'row 1', 'no backslash anywhere outside a pinned DO body');

                    return null;
                }
                $current .= $literal;
                $i = $j;

                continue;
            }
            if ($c === '-' && ($body[$i + 1] ?? '') === '-') {
                $this->fail($number, 'rejected', 'SQL comments are not allowed (a carried-over --print-sql comment)');

                return null;
            }
            if ($c === '/' && ($body[$i + 1] ?? '') === '*') {
                $this->fail($number, 'rejected', 'SQL comments are not allowed');

                return null;
            }
            if ($c === '\\') {
                $this->fail($number, 'row 1', 'no backslash command outside line 1 (\\unrestrict, \\!, \\copy, \\i, \\gexec, …)');

                return null;
            }
            if ($c === '"') {
                $close = strpos($body, '"', $i + 1);
                if ($close === false || preg_match('/\A"'.self::IDENT.'"\z/', substr($body, $i, $close - $i + 1)) !== 1) {
                    $this->fail($number, 'quoting', 'only double-quoted plain identifiers are allowed');

                    return null;
                }
                $current .= substr($body, $i, $close - $i + 1);
                $i = $close;

                continue;
            }
            if ($c === ';') {
                $statement = trim($current);
                if ($statement === '') {
                    $this->fail($number, 'file', 'an empty statement');

                    return null;
                }
                $statements[] = str_starts_with($statement, 'DO ') ? $statement : self::normaliseOutsideLiterals($statement);
                $current = '';
                $number++;

                continue;
            }
            $current .= $c;
        }
        if (trim($current) !== '') {
            $this->fail($number, 'file', 'text after the last statement terminator');

            return null;
        }

        return $statements;
    }

    /**
     * Collapses whitespace runs to one space OUTSIDE string literals, quoted
     * identifiers and dollar quotes (review 68st L-3): a literal is compared as
     * PostgreSQL applies it, so `'a,  b'` never matches a context value `'a, b'`.
     */
    private static function normaliseOutsideLiterals(string $statement): string
    {
        return (string) preg_replace_callback(
            '/\'(?:[^\']|\'\')*\'|"[^"]*"|\$([a-z_][a-z0-9_]*)?\$.*?\$\1\$|\s+/s',
            fn (array $m): string => ctype_space($m[0]) ? ' ' : $m[0],
            $statement,
        );
    }

    /** @param  mixed  $value */
    private static function isStringList($value): bool
    {
        return is_array($value) && array_filter($value, fn ($v): bool => ! is_string($v)) === [];
    }

    private function fail(int $statement, string $row, string $reason): void
    {
        $this->findings[] = sprintf('statement %d [%s]: %s', $statement, $row, $reason);
    }

    private static function unquote(string $name): string
    {
        return str_starts_with($name, '"') ? substr($name, 1, -1) : $name;
    }

    private static function unquoteQualified(string $name): string
    {
        return (string) preg_replace('/"('.self::IDENT.')"/', '$1', $name);
    }

    /**
     * Fails closed on a context that misses a key the lint relies on.
     *
     * @param  array<string, mixed>  $c
     * @return list<string>
     */
    public static function validateContext(array $c): array
    {
        $problems = [];
        if (($c['schema'] ?? null) !== self::CONTEXT_SCHEMA) {
            $problems[] = 'schema must be '.self::CONTEXT_SCHEMA;
        }
        $roleMap = is_array($c['roles'] ?? null) ? $c['roles'] : [];
        foreach (['owner', 'runtime', 'bootstrap_superuser', 'migration_login'] as $role) {
            if (! is_string($roleMap[$role] ?? null) || preg_match('/\A'.self::IDENT.'\z/', $roleMap[$role]) !== 1) {
                $problems[] = "roles.{$role} must be a plain identifier";
            }
        }
        if (! is_string($c['application_database'] ?? null)) {
            $problems[] = 'application_database missing';
        }
        foreach (['precondition', 'postcondition'] as $kind) {
            $hash = $c['expected_dcat'][$kind] ?? null;
            if (! is_string($hash) || preg_match('/\A[0-9a-f]{64}\z/', $hash) !== 1) {
                $problems[] = "expected_dcat.{$kind} must be a sha256 value";
            }
        }
        // Caller-supplied body hashes are not authority (v20 §6.5 row 4). If present they
        // must still be well-formed, but L reconstructs expected bytes itself.
        if (isset($c['assertion_bodies'])) {
            if (! is_array($c['assertion_bodies'])) {
                $problems[] = 'assertion_bodies must be an array when present';
            } else {
                foreach (['precondition', 'postcondition', 't2_guard'] as $kind) {
                    if (! isset($c['assertion_bodies'][$kind])) {
                        continue;
                    }
                    $hashes = $c['assertion_bodies'][$kind];
                    if (! is_array($hashes) || array_filter($hashes, fn ($h): bool => ! is_string($h) || preg_match('/\A[0-9a-f]{64}\z/', $h) !== 1) !== []) {
                        $problems[] = "assertion_bodies.{$kind} must be a list of sha256 values";
                    }
                }
                if (array_diff(array_keys($c['assertion_bodies']), ['precondition', 'postcondition', 't2_guard']) !== []) {
                    $problems[] = 'assertion_bodies has an unknown kind';
                }
            }
        }
        foreach (['objects', 'columns', 'owners', 'grantees', 'grant_option_entries', 'databases', 'roles', 'memberships', 'default_acl', 'function_settings', 'triggers_enabled_origin', 'role_settings'] as $key) {
            if (! is_array($c['iar0'][$key] ?? null)) {
                $problems[] = "iar0.{$key} must be an array";
            }
        }
        if (! is_string($c['iar0']['database_owner'] ?? null)) {
            $problems[] = 'iar0.database_owner missing';
        }
        foreach (['created_roles', 'grantees', 'memberships', 'role_settings', 'guard_functions'] as $key) {
            if (! is_array($c['change_set'][$key] ?? null)) {
                $problems[] = "change_set.{$key} must be an array";
            }
        }
        foreach ((array) ($c['iar0']['default_acl'] ?? []) as $row) {
            if (! is_array($row) || ! is_string($row['objtype'] ?? null) || ! isset(self::DEFAULT_ACL_OWNER[$row['objtype']]) || ! is_string($row['role'] ?? null)
                || ! array_key_exists('schema', $row) || ! ($row['schema'] === null || is_string($row['schema'])) || ! is_array($row['entries'] ?? null)) {
                $problems[] = 'iar0.default_acl has a malformed row';

                break;
            }
        }
        foreach ((array) ($c['iar0']['memberships'] ?? []) as $pair) {
            if (! is_array($pair) || ! is_string($pair['role'] ?? null) || ! is_string($pair['member'] ?? null) || ! is_bool($pair['inherit'] ?? null) || ! is_bool($pair['set'] ?? null)) {
                $problems[] = 'iar0.memberships has a malformed pair';

                break;
            }
        }
        // Inner shapes (review 68st L-2): a wrong item type fails closed here,
        // never as a TypeError (exit 255) inside lint().
        $iar0 = is_array($c['iar0'] ?? null) ? $c['iar0'] : [];
        $change = is_array($c['change_set'] ?? null) ? $c['change_set'] : [];
        foreach (['objects', 'columns'] as $key) {
            foreach ((array) ($iar0[$key] ?? []) as $list) {
                if (! self::isStringList($list)) {
                    $problems[] = "iar0.{$key} must map to lists of strings";

                    break;
                }
            }
        }
        foreach (['owners', 'grantees', 'grant_option_entries', 'databases', 'triggers_enabled_origin'] as $key) {
            if (is_array($iar0[$key] ?? null) && ! self::isStringList($iar0[$key])) {
                $problems[] = "iar0.{$key} must be a list of strings";
            }
        }
        foreach (['created_roles', 'grantees', 'guard_functions'] as $key) {
            if (is_array($change[$key] ?? null) && ! self::isStringList($change[$key])) {
                $problems[] = "change_set.{$key} must be a list of strings";
            }
        }
        foreach ((array) ($iar0['roles'] ?? []) as $attributes) {
            if (! is_array($attributes)) {
                $problems[] = 'iar0.roles must map each role to its attributes';

                break;
            }
        }
        foreach ((array) ($iar0['function_settings'] ?? []) as $settings) {
            if (! is_array($settings) || ! self::isStringList(array_values($settings)) || ! self::isStringList(array_map('strval', array_keys($settings)))) {
                $problems[] = 'iar0.function_settings must map each signature to parameter => value strings';

                break;
            }
        }
        foreach (['iar0' => $iar0, 'change_set' => $change] as $side => $source) {
            foreach ((array) ($source['role_settings'] ?? []) as $setting) {
                if (! is_array($setting) || ! is_string($setting['role'] ?? null) || ! array_key_exists('database', $setting)
                    || ! ($setting['database'] === null || is_string($setting['database']))
                    || ! is_string($setting['param'] ?? null) || ! is_string($setting['value'] ?? null)) {
                    $problems[] = "{$side}.role_settings has a malformed item";

                    break;
                }
            }
        }
        foreach ((array) ($iar0['default_acl'] ?? []) as $row) {
            foreach ((array) (is_array($row) ? ($row['entries'] ?? []) : []) as $entry) {
                if (! is_array($entry) || ! is_string($entry['grantee'] ?? null) || ! is_string($entry['privilege'] ?? null) || ! is_bool($entry['grantable'] ?? null)) {
                    $problems[] = 'iar0.default_acl has a malformed entry';

                    break 2;
                }
            }
        }
        // T2 role bindings come from the change set. A caller hash map is not authority.
        if (isset($c['t2_guard_roles'])) {
            $guardRoles = $c['t2_guard_roles'];
            if (! is_array($guardRoles) || ! self::isStringList(array_values($guardRoles))
                || array_filter($guardRoles, fn ($r): bool => ! is_string($r) || preg_match('/\A'.self::IDENT.'\z/', $r) !== 1) !== []) {
                $problems[] = 't2_guard_roles must map to plain role identifiers when present';
            }
        }
        // The change-set memberships may only take the shapes §6.5 row 7 declares.
        $roles = $c['roles'] ?? [];
        foreach ((array) ($c['change_set']['memberships'] ?? []) as $pair) {
            if (! is_array($pair)) {
                $problems[] = 'change_set.memberships has a pair outside the row 7 shapes';

                break;
            }
            $shape = [$pair['role'] ?? null, $pair['member'] ?? null, $pair['inherit'] ?? null];
            $ok = ($shape === [$roles['owner'] ?? null, $roles['migration_login'] ?? null, false] && ($pair['set'] ?? null) === true)
                || (in_array($shape, [['pg_read_all_stats', $roles['runtime'] ?? null, true], ['pg_read_all_settings', $roles['runtime'] ?? null, true]], true)
                    && array_key_exists('set', $pair) && ($pair['set'] === null || is_bool($pair['set'])));
            if (! $ok) {
                $problems[] = 'change_set.memberships has a pair outside the row 7 shapes';

                break;
            }
        }

        return $problems;
    }
}
