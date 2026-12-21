<?php

declare(strict_types=1);

/*
| DMS-SPN4-READY-PILOT-1 R6-C — the write-set snapshot tool (OD-R6-2 v20 §5.8;
| row A2 item 5).
|
| A whole-catalog snapshot of a PostgreSQL 16 database, run on R6-C1 only. It
| records every row of every pg_catalog table, shared and local, in canonical
| form, after the OID-to-identity mapping and minus the exclusion list, and it
| compares two snapshots for the forward proof (every differing row inside the
| D-cat scope) and the inverse proof (empty diff).
|
| Two committed inputs, both part of the tool (their sha256 is in every
| snapshot header and must match on both sides of a diff):
|   - snapshot-column-map.json: EVERY column of EVERY pg_catalog table,
|     classified. Every oid-, oid[]-, oidvector- and reg*-typed column is a
|     reference (with the catalog it references), a generic object reference
|     (classid/objid/objsubid), the row's own OID (replaced by the row's natural
|     key), a large-object OID (kept as a number, §5.2), or the one
|     non-referencing number the text allows: pg_class.relfilenode.
|   - snapshot-exclusion-list.txt: the §5.8 exclusion list, entry for entry.
|
| FAIL-CLOSED: the generated SQL asserts, before it outputs a row, that the
| live catalog's set of (table, column, type) equals the map exactly — an
| unknown table, an unknown or missing column, or a changed type aborts the
| transaction. The PHP side refuses a map whose oid/reg* column is not
| classified, an excluded column the exclusion list does not name, or an
| exclusion list entry the map does not apply.
|
| This class never opens a database connection and never loads the
| application: plain PHP 8.3, no namespace, no dependency. The SQL it emits is
| run by `<pg16 bin>/psql` in the B1 read-only form (§5.1) as the bootstrap
| superuser; this class parses what psql prints.
*/

final class R6cSnapshot
{
    public const SCHEMA = 'r6c-snapshot/4';

    public const MAP_SCHEMA = 'r6c-snapshot-column-map/1';

    public const EXCLUSION_SCHEMA = 'r6c-snapshot-exclusion-list/1';

    /** The only non-referencing oid column §5.8 allows without a change of the text. */
    public const NUMBER_COLUMNS = ['pg_class.relfilenode'];

    /** Column kinds the map may use. */
    public const KINDS = ['value', 'reference', 'reference_array', 'object', 'shdepend_object', 'own_oid', 'large_object_oid', 'number', 'acl', 'excluded'];

    /** Types that hold an OID; each such column must be classified as a reference, own OID, large-object OID or number. */
    private const OID_TYPES = ['oid', 'oid[]', 'oidvector'];

    /** Kinds allowed for an OID- or reg*-typed column. */
    private const OID_KINDS = ['reference', 'reference_array', 'object', 'shdepend_object', 'own_oid', 'large_object_oid', 'number', 'excluded'];

    /** The §5.8 system columns, never output (the snapshot selects only attnum > 0). */
    public const SYSTEM_COLUMNS = ['ctid', 'xmin', 'xmax', 'cmin', 'cmax', 'tableoid'];

    /** A temporary namespace (§5.4 item 1). */
    private const TEMP_NAMESPACE = '^pg_(toast_)?temp(_[0-9]+)?$';

    /** Marks a rendered reference to an object in a temporary namespace; such rows are dropped (exclusion list, last entry). */
    private const TEMP_MARK = "\x01";

    /**
     * The D-cat scope (§5.4) projected onto catalog columns, for the forward
     * proof. A changed row (same natural key) is inside the scope when every
     * changed column is listed for its catalog; an added or removed row is
     * inside when its catalog is listed in ROW_SCOPE and the row matches the
     * listed column values (an empty list means every row).
     */
    public const COLUMN_SCOPE = [
        'pg_authid' => ['rolsuper', 'rolinherit', 'rolcreaterole', 'rolcreatedb', 'rolcanlogin', 'rolreplication', 'rolbypassrls', 'rolconnlimit', 'rolvaliduntil', 'has_password'],
        'pg_auth_members' => ['admin_option', 'inherit_option', 'set_option'],
        'pg_attribute' => ['attacl'],
        'pg_class' => ['relowner', 'relacl', 'relrowsecurity', 'relforcerowsecurity'],
        'pg_database' => ['datdba', 'datacl', 'datconnlimit', 'datallowconn', 'datistemplate'],
        'pg_db_role_setting' => ['setconfig'],
        'pg_default_acl' => ['defaclacl'],
        'pg_event_trigger' => ['evtowner', 'evtenabled', 'evtfoid'],
        'pg_extension' => ['extowner', 'extnamespace', 'extversion'],
        'pg_foreign_data_wrapper' => ['fdwowner', 'fdwacl'],
        'pg_foreign_server' => ['srvowner', 'srvacl'],
        'pg_init_privs' => ['initprivs'],
        'pg_language' => ['lanowner', 'lanpltrusted', 'lanacl'],
        'pg_largeobject_metadata' => ['lomowner', 'lomacl'],
        'pg_namespace' => ['nspowner', 'nspacl'],
        'pg_parameter_acl' => ['paracl'],
        'pg_policy' => ['polcmd', 'polpermissive', 'polroles'],
        'pg_proc' => ['proowner', 'proacl', 'prosecdef', 'proconfig', 'prolang'],
        'pg_tablespace' => ['spcowner', 'spcacl'],
        'pg_trigger' => ['tgenabled', 'tgfoid'],
        'pg_type' => ['typowner', 'typacl'],
    ];

    /**
     * Catalogs whose rows, added or removed, are D-cat rows (§5.4 items 1, 9,
     * 10, 11, 15, 16, 20, 21, 22). pg_depend: only the dependency of a
     * pg_default_acl row on its namespace, which ALTER DEFAULT PRIVILEGES IN
     * SCHEMA records with the row.
     */
    public const ROW_SCOPE = [
        'pg_auth_members' => [],
        'pg_authid' => [],
        'pg_db_role_setting' => [],
        'pg_default_acl' => [],
        'pg_depend' => ['classid' => '"table:pg_catalog.pg_default_acl"'],
        'pg_init_privs' => [],
        'pg_largeobject_metadata' => [],
        'pg_parameter_acl' => [],
        'pg_shdepend' => [],
        'pg_user_mapping' => [],
    ];

    /** @var array<string, array{natural_key: ?list<string>, excluded: bool, columns: array<string, array<string, mixed>>}> */
    private array $catalogs;

    private string $mapSha256;

    private string $exclusionSha256;

    /** @var list<string> */
    private array $exclusionEntries;

    private function __construct(string $mapJson, string $exclusionText)
    {
        $this->mapSha256 = hash('sha256', $mapJson);
        $this->exclusionSha256 = hash('sha256', $exclusionText);
        $this->exclusionEntries = self::parseExclusionList($exclusionText);
        $this->catalogs = self::parseMap($mapJson);
        $this->checkMapAgainstExclusionList();
    }

    public static function fromFiles(string $mapFile, string $exclusionFile): self
    {
        $map = @file_get_contents($mapFile);
        $exclusions = @file_get_contents($exclusionFile);
        if ($map === false || $exclusions === false) {
            throw new InvalidArgumentException('column map or exclusion list unreadable.');
        }

        return new self($map, $exclusions);
    }

    public static function fromStrings(string $mapJson, string $exclusionText): self
    {
        return new self($mapJson, $exclusionText);
    }

    public static function committed(): self
    {
        return self::fromFiles(__DIR__.'/../snapshot-column-map.json', __DIR__.'/../snapshot-exclusion-list.txt');
    }

    public function mapSha256(): string
    {
        return $this->mapSha256;
    }

    public function exclusionSha256(): string
    {
        return $this->exclusionSha256;
    }

    /** @return list<string> */
    public function exclusionEntries(): array
    {
        return $this->exclusionEntries;
    }

    /** @return array<string, array{natural_key: ?list<string>, excluded: bool, columns: array<string, array<string, mixed>>}> */
    public function catalogs(): array
    {
        return $this->catalogs;
    }

    /** @return list<string> */
    private static function parseExclusionList(string $text): array
    {
        $lines = explode("\n", rtrim($text, "\n"));
        if (($lines[0] ?? '') !== '# '.self::EXCLUSION_SCHEMA) {
            throw new InvalidArgumentException('exclusion list: wrong schema line.');
        }
        $entries = [];
        foreach ($lines as $line) {
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (! preg_match('/^(system_columns( [a-z]+)+|column pg_[a-z_]+\.[a-z_]+|table pg_[a-z_]+|rows temporary_namespace)$/', $line)) {
                throw new InvalidArgumentException('exclusion list: unrecognised entry.');
            }
            if (in_array($line, $entries, true)) {
                throw new InvalidArgumentException('exclusion list: duplicate entry.');
            }
            $entries[] = $line;
        }
        if (! in_array('system_columns '.implode(' ', self::SYSTEM_COLUMNS), $entries, true) || ! in_array('rows temporary_namespace', $entries, true)) {
            throw new InvalidArgumentException('exclusion list: the system-column or temporary-namespace entry is missing.');
        }

        return $entries;
    }

    /** @return array<string, array{natural_key: ?list<string>, excluded: bool, columns: array<string, array<string, mixed>>}> */
    private static function parseMap(string $json): array
    {
        try {
            $map = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('column map: invalid JSON.');
        }
        if (! is_array($map) || ($map['schema'] ?? null) !== self::MAP_SCHEMA || ($map['postgresql_major'] ?? null) !== 16 || ! is_array($map['catalogs'] ?? null) || $map['catalogs'] === []) {
            throw new InvalidArgumentException('column map: wrong schema, major or no catalogs.');
        }
        $catalogs = [];
        foreach ($map['catalogs'] as $table => $entry) {
            if (! is_string($table) || ! preg_match('/^pg_[a-z_]+$/', $table) || ! is_array($entry) || ! is_array($entry['columns'] ?? null) || $entry['columns'] === []) {
                throw new InvalidArgumentException('column map: malformed catalog entry.');
            }
            $excluded = ($entry['excluded'] ?? false) === true;
            $key = $entry['natural_key'] ?? null;
            if (! $excluded && ! array_key_exists('natural_key', $entry)) {
                throw new InvalidArgumentException("column map: {$table} has no natural_key (null for a keyless catalog).");
            }
            if ($key !== null && (! is_array($key) || $key === [] || array_values($key) !== $key)) {
                throw new InvalidArgumentException("column map: {$table} natural_key malformed.");
            }
            foreach ($entry['columns'] as $column => $spec) {
                self::checkColumnSpec($table, (string) $column, $spec, $excluded);
            }
            foreach ($key ?? [] as $keyColumn) {
                $kind = $entry['columns'][$keyColumn]['kind'] ?? null;
                if ($kind === null || $kind === 'excluded' || ($kind === 'own_oid')) {
                    throw new InvalidArgumentException("column map: {$table} natural key column {$keyColumn} is absent, excluded or the own OID.");
                }
            }
            $catalogs[$table] = ['natural_key' => $key, 'excluded' => $excluded, 'columns' => $entry['columns']];
        }

        return $catalogs;
    }

    private static function checkColumnSpec(string $table, string $column, mixed $spec, bool $tableExcluded): void
    {
        $where = "column map: {$table}.{$column}";
        if (! preg_match('/^[a-z_][a-z0-9_]*$/', $column) || ! is_array($spec) || ! is_string($spec['type'] ?? null) || ! in_array($spec['kind'] ?? null, self::KINDS, true)) {
            throw new InvalidArgumentException("{$where}: malformed or unclassified.");
        }
        $type = $spec['type'];
        $kind = $spec['kind'];
        if ($tableExcluded && $kind !== 'excluded') {
            throw new InvalidArgumentException("{$where}: a column of an excluded table must be excluded.");
        }
        $oidTyped = in_array($type, self::OID_TYPES, true) || str_starts_with($type, 'reg');
        if ($oidTyped && ! in_array($kind, self::OID_KINDS, true)) {
            throw new InvalidArgumentException("{$where}: an oid/reg* column must be classified as a reference or a non-referencing number.");
        }
        if (! $oidTyped && in_array($kind, ['reference', 'reference_array', 'object', 'shdepend_object', 'own_oid', 'large_object_oid', 'number'], true)) {
            throw new InvalidArgumentException("{$where}: only an oid/reg* column may be a reference or a number.");
        }
        if ($kind === 'number' && ! in_array("{$table}.{$column}", self::NUMBER_COLUMNS, true)) {
            throw new InvalidArgumentException("{$where}: only pg_class.relfilenode may be a non-referencing number (§5.8).");
        }
        if ($kind === 'own_oid' && $type !== 'oid') {
            throw new InvalidArgumentException("{$where}: an own OID must be of type oid.");
        }
        if ($kind === 'large_object_oid' && "{$table}.{$column}" !== 'pg_largeobject_metadata.oid') {
            throw new InvalidArgumentException("{$where}: only pg_largeobject_metadata.oid is a large-object OID.");
        }
        if (in_array($kind, ['reference', 'reference_array'], true)) {
            if (! is_string($spec['references'] ?? null) || ! preg_match('/^pg_[a-z_]+$/', $spec['references'])) {
                throw new InvalidArgumentException("{$where}: a reference names the catalog it references.");
            }
            $isArray = in_array($type, ['oid[]', 'oidvector'], true) || str_ends_with($type, '[]');
            if ($isArray !== ($kind === 'reference_array')) {
                throw new InvalidArgumentException("{$where}: reference/reference_array does not match the type.");
            }
        }
        if (in_array($kind, ['object', 'shdepend_object'], true) && (! is_string($spec['classid'] ?? null) || ! (is_string($spec['subid'] ?? null) || ($spec['subid'] ?? null) === null))) {
            throw new InvalidArgumentException("{$where}: a generic object reference names its classid and subid columns.");
        }
        if ($kind === 'shdepend_object' && ($spec['dbid'] ?? null) !== 'dbid') {
            throw new InvalidArgumentException("{$where}: a shared-dependency object names its dbid column.");
        }
        if ($kind === 'acl') {
            if ($type !== 'aclitem[]') {
                throw new InvalidArgumentException("{$where}: an ACL column must be aclitem[].");
            }
            $aclType = $spec['acl_type'] ?? null;
            $owner = $spec['owner'] ?? null;
            if (($aclType === null) !== ($owner === null)
                || ($aclType !== null && ! preg_match('/^([a-zA-Z]|relkind:S=s,r)$/', (string) $aclType))
                || ($owner !== null && ! preg_match('/^([a-z_]+|owner_of_relation:[a-z_]+|bootstrap_superuser)$/', (string) $owner))) {
                throw new InvalidArgumentException("{$where}: malformed ACL default.");
            }
        }
    }

    /** The map's excluded tables and columns must be exactly the exclusion list's table and column entries. */
    private function checkMapAgainstExclusionList(): void
    {
        $fromMap = [];
        foreach ($this->catalogs as $table => $entry) {
            if ($entry['excluded']) {
                $fromMap[] = "table {$table}";

                continue;
            }
            foreach ($entry['columns'] as $column => $spec) {
                if ($spec['kind'] === 'excluded') {
                    $fromMap[] = "column {$table}.{$column}";
                }
            }
        }
        $fromList = array_values(array_filter($this->exclusionEntries, fn (string $e) => str_starts_with($e, 'table ') || str_starts_with($e, 'column ')));
        sort($fromMap, SORT_STRING);
        sort($fromList, SORT_STRING);
        if ($fromMap !== $fromList) {
            $extra = array_diff($fromMap, $fromList);
            $missing = array_diff($fromList, $fromMap);
            throw new InvalidArgumentException('column map and exclusion list disagree: excluded by the map only ['.implode(', ', $extra).'], listed but not applied ['.implode(', ', $missing).'].');
        }
        foreach ($this->exclusionEntries as $entry) {
            if (preg_match('/^(?:table|column) (pg_[a-z_]+)(?:\.([a-z_]+))?$/', $entry, $m) && ! isset($this->catalogs[$m[1]])) {
                throw new InvalidArgumentException('exclusion list names a catalog the map does not have.');
            }
        }
        foreach ($this->catalogs as $table => $entry) {
            foreach ($entry['columns'] as $column => $spec) {
                if (in_array($spec['kind'], ['reference', 'reference_array'], true) && ! isset($this->catalogs[$spec['references']])) {
                    throw new InvalidArgumentException("column map: {$table}.{$column} references a catalog the map does not have.");
                }
                foreach (['classid', 'subid', 'dbid'] as $role) {
                    if (in_array($spec['kind'], ['object', 'shdepend_object'], true) && is_string($spec[$role] ?? null) && ! isset($entry['columns'][$spec[$role]])) {
                        throw new InvalidArgumentException("column map: {$table}.{$column} names an absent {$role} column.");
                    }
                }
                if ($spec['kind'] === 'acl' && is_string($spec['owner'] ?? null) && ! str_contains($spec['owner'], ':') && $spec['owner'] !== 'bootstrap_superuser' && ! isset($entry['columns'][$spec['owner']])) {
                    throw new InvalidArgumentException("column map: {$table}.{$column} names an absent owner column.");
                }
            }
        }
    }

    /* ------------------------------------------------------------------ */
    /* The SQL pack */
    /* ------------------------------------------------------------------ */

    /**
     * The snapshot SQL, deterministic for a given map and exclusion list. Run
     * with `psql -X -q -At -v ON_ERROR_STOP=1 --single-transaction -f -` in the B1
     * read-only form; its output is the snapshot.
     */
    public function sql(): string
    {
        $q = [];
        $q[] = '-- '.self::SCHEMA.' — OD-R6-2 v20 §5.8 write-set snapshot (R6-C1 only).';
        $q[] = '-- column map sha256 '.$this->mapSha256.'; exclusion list sha256 '.$this->exclusionSha256.'.';
        $q[] = 'SET LOCAL search_path = pg_catalog, pg_temp;';
        $q[] = 'SET LOCAL standard_conforming_strings = on;';
        $q[] = "SET LOCAL client_encoding = 'UTF8';";
        $q[] = $this->preflight();
        $selects = [];
        $selects[] = "SELECT '#".self::SCHEMA." map='||'".$this->mapSha256."'||' exclusions='||'".$this->exclusionSha256."'||' server_version_num='||pg_catalog.current_setting('server_version_num')||' database='||".self::esc('pg_catalog.current_database()').' AS line';
        foreach ($this->catalogs as $table => $entry) {
            if ($entry['excluded']) {
                continue;
            }
            $selects[] = $this->catalogSelect($table, $entry);
        }
        $selects[] = $this->otherDatabaseShdependCounts();
        // The footer binds the complete header + canonical row stream in the
        // same SQL statement. A truncated/corrupted capture must never prove equality.
        $q[] = 'SELECT s.line FROM (WITH snapshot_lines AS MATERIALIZED (SELECT raw.line FROM ('."\n"
            .implode("\nUNION ALL\n", $selects)."\n"
            .') raw WHERE pg_catalog.strpos(raw.line, pg_catalog.chr(1)) = 0) '
            .'SELECT x.line FROM snapshot_lines x UNION ALL '
            ."SELECT '~r6c-end lines='||pg_catalog.count(*)::pg_catalog.text||' sha256='||"
            ."pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(pg_catalog.string_agg(x.line, pg_catalog.chr(10) ORDER BY x.line COLLATE \"C\")||pg_catalog.chr(10), 'UTF8')), 'hex') "
            .'FROM snapshot_lines x) s ORDER BY s.line COLLATE "C";';

        return implode("\n", $q)."\n";
    }

    /** Read-only, superuser, PostgreSQL 16, and the live catalog inventory equals the map. */
    private function preflight(): string
    {
        $rows = [];
        foreach ($this->catalogs as $table => $entry) {
            foreach ($entry['columns'] as $column => $spec) {
                $rows[] = '('.self::lit($table).', '.self::lit($column).', '.self::lit($spec['type']).')';
            }
        }
        $values = implode(",\n    ", $rows);

        return <<<SQL
DO \$r6c_snapshot_preflight\$
DECLARE
  v_problem pg_catalog.text;
BEGIN
  IF pg_catalog.current_setting('transaction_read_only') <> 'on' THEN
    RAISE EXCEPTION 'r6c snapshot: not in a read-only transaction';
  END IF;
  IF NOT (SELECT r.rolsuper FROM pg_catalog.pg_roles r WHERE r.rolname = pg_catalog.session_user()) THEN
    RAISE EXCEPTION 'r6c snapshot: the session user is not a superuser';
  END IF;
  IF pg_catalog.current_setting('server_version_num')::pg_catalog.int4 / 10000 <> 16 THEN
    RAISE EXCEPTION 'r6c snapshot: the column map is for PostgreSQL 16 only';
  END IF;
  WITH map(tbl, col, typ) AS (VALUES
    {$values}
  ), live AS (
    SELECT c.relname::pg_catalog.text AS tbl, a.attname::pg_catalog.text AS col,
           pg_catalog.format_type(a.atttypid, a.atttypmod) AS typ
      FROM pg_catalog.pg_class c
      JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
      JOIN pg_catalog.pg_attribute a ON a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped
     WHERE n.nspname = 'pg_catalog' AND c.relkind = 'r'
  )
  SELECT pg_catalog.string_agg(pg_catalog.concat_ws(' ', CASE WHEN m.tbl IS NULL THEN 'unmapped' ELSE 'absent' END, COALESCE(l.tbl, m.tbl), COALESCE(l.col, m.col), COALESCE(l.typ, m.typ)), '; ' ORDER BY COALESCE(l.tbl, m.tbl), COALESCE(l.col, m.col))
    INTO v_problem
    FROM map m FULL JOIN live l ON l.tbl = m.tbl AND l.col = m.col AND l.typ = m.typ
   WHERE m.tbl IS NULL OR l.tbl IS NULL;
  IF v_problem IS NOT NULL THEN
    RAISE EXCEPTION 'r6c snapshot: the live catalog differs from the column map: %', v_problem;
  END IF;
  IF EXISTS (
    SELECT 1 FROM pg_catalog.pg_shdepend t
    WHERE t.dbid <> 0
      AND t.dbid <> (SELECT d.oid FROM pg_catalog.pg_database d WHERE d.datname = pg_catalog.current_database())
      AND t.refclassid <> 'pg_catalog.pg_authid'::pg_catalog.regclass
      AND t.refclassid <> 'pg_catalog.pg_tablespace'::pg_catalog.regclass
  ) THEN
    RAISE EXCEPTION 'r6c snapshot: unknown other-database shared-reference class';
  END IF;
  IF EXISTS (
    SELECT 1 FROM pg_catalog.pg_shdepend t
    WHERE t.dbid <> 0
      AND t.dbid <> (SELECT d.oid FROM pg_catalog.pg_database d WHERE d.datname = pg_catalog.current_database())
      AND (
        (t.refclassid = 'pg_catalog.pg_authid'::pg_catalog.regclass
          AND NOT EXISTS (SELECT 1 FROM pg_catalog.pg_authid a WHERE a.oid = t.refobjid))
        OR (t.refclassid = 'pg_catalog.pg_tablespace'::pg_catalog.regclass
          AND NOT EXISTS (SELECT 1 FROM pg_catalog.pg_tablespace s WHERE s.oid = t.refobjid))
      )
  ) THEN
    RAISE EXCEPTION 'r6c snapshot: unresolved other-database shared-reference identity';
  END IF;
END
\$r6c_snapshot_preflight\$;
SQL;
    }

    /** @param array{natural_key: ?list<string>, excluded: bool, columns: array<string, array<string, mixed>>} $entry */
    private function catalogSelect(string $table, array $entry): string
    {
        $parts = [];
        foreach ($entry['columns'] as $column => $spec) {
            $expr = $this->renderColumn($table, $column, $spec);
            if ($expr !== null) {
                $parts[] = self::lit($column.'=').'||'.$expr;
            }
        }
        // §5.8 / §5.4 item 21: emit only the derived boolean, never the hash.
        if ($table === 'pg_authid') {
            $parts[] = "'has_password='||CASE WHEN t.rolpassword IS NOT NULL THEN 'true' ELSE 'false' END";
        }
        $line = self::lit($table).'||pg_catalog.chr(9)||'.implode('||pg_catalog.chr(9)||', $parts);
        $where = '';
        if ($table === 'pg_shdepend') {
            $where = ' WHERE t.dbid IN (0, (SELECT d.oid FROM pg_catalog.pg_database d WHERE d.datname = pg_catalog.current_database()))';
        }

        return "SELECT {$line} AS line FROM pg_catalog.{$table} t{$where}";
    }

    /** SNAP-05: other-database pg_shdepend rows counted by typed role or tablespace identity. */
    private function otherDatabaseShdependCounts(): string
    {
        $ref = "(CASE WHEN t.refclassid = 'pg_catalog.pg_authid'::pg_catalog.regclass THEN"
            ." 'role:'||pg_catalog.quote_ident((SELECT a.rolname FROM pg_catalog.pg_authid a WHERE a.oid = t.refobjid))"
            ." WHEN t.refclassid = 'pg_catalog.pg_tablespace'::pg_catalog.regclass THEN"
            ." 'tablespace:'||pg_catalog.quote_ident((SELECT s.spcname FROM pg_catalog.pg_tablespace s WHERE s.oid = t.refobjid))"
            ." ELSE 'unresolved' END)";

        return "SELECT 'pg_shdepend#other_database'||pg_catalog.chr(9)||'database='||".self::esc('d.datname')
            ."||pg_catalog.chr(9)||'catalog='||".self::esc('t.classid::pg_catalog.regclass::pg_catalog.text')
            ."||pg_catalog.chr(9)||'deptype='||".self::esc('t.deptype::pg_catalog.text')
            ."||pg_catalog.chr(9)||'ref='||".self::esc($ref)
            ."||pg_catalog.chr(9)||'count='||".self::esc('pg_catalog.count(*)::pg_catalog.text').' AS line'
            .' FROM pg_catalog.pg_shdepend t JOIN pg_catalog.pg_database d ON d.oid = t.dbid'
            .' WHERE d.datname <> pg_catalog.current_database()'
            .' GROUP BY d.datname, t.classid, t.deptype, t.refclassid, t.refobjid';
    }

    /** @param array<string, mixed> $spec */
    private function renderColumn(string $table, string $column, array $spec): ?string
    {
        $col = 't.'.$column;
        if ($table === 'pg_default_acl' && $column === 'defaclrole') {
            return self::esc("(CASE WHEN {$col} = 0 OR NOT EXISTS (SELECT 1 FROM pg_catalog.pg_authid a WHERE a.oid = {$col}) THEN (1 / COALESCE(pg_catalog.length((SELECT a.rolname FROM pg_catalog.pg_authid a WHERE a.oid = {$col})), 0))::pg_catalog.text ELSE 'role:'||pg_catalog.quote_ident((SELECT a.rolname FROM pg_catalog.pg_authid a WHERE a.oid = {$col})) END)");
        }
        if ($table === 'pg_default_acl' && $column === 'defaclnamespace') {
            return self::esc("(CASE WHEN {$col} = 0 THEN 'no-namespace' WHEN NOT EXISTS (SELECT 1 FROM pg_catalog.pg_namespace n WHERE n.oid = {$col}) THEN (1 / COALESCE(pg_catalog.length((SELECT n.nspname FROM pg_catalog.pg_namespace n WHERE n.oid = {$col})), 0))::pg_catalog.text ELSE 'namespace:'||pg_catalog.quote_ident((SELECT n.nspname FROM pg_catalog.pg_namespace n WHERE n.oid = {$col})) END)");
        }
        if ($table === 'pg_db_role_setting' && $column === 'setdatabase') {
            return self::esc("(CASE WHEN {$col} = 0 THEN 'all-databases' WHEN NOT EXISTS (SELECT 1 FROM pg_catalog.pg_database d WHERE d.oid = {$col}) THEN (1 / COALESCE(pg_catalog.length((SELECT d.datname FROM pg_catalog.pg_database d WHERE d.oid = {$col})), 0))::pg_catalog.text ELSE 'database:'||pg_catalog.quote_ident((SELECT d.datname FROM pg_catalog.pg_database d WHERE d.oid = {$col})) END)");
        }
        if ($table === 'pg_db_role_setting' && $column === 'setrole') {
            return self::esc("(CASE WHEN {$col} = 0 THEN 'all-roles' WHEN NOT EXISTS (SELECT 1 FROM pg_catalog.pg_authid a WHERE a.oid = {$col}) THEN (1 / COALESCE(pg_catalog.length((SELECT a.rolname FROM pg_catalog.pg_authid a WHERE a.oid = {$col})), 0))::pg_catalog.text ELSE 'role:'||pg_catalog.quote_ident((SELECT a.rolname FROM pg_catalog.pg_authid a WHERE a.oid = {$col})) END)");
        }

        return match ($spec['kind']) {
            'excluded', 'own_oid' => null,
            'value' => self::esc($col.'::pg_catalog.text'),
            'number', 'large_object_oid' => self::esc($col.'::pg_catalog.text'),
            'reference' => $this->ref($col.'::pg_catalog.oid', $spec['references']),
            'reference_array' => "COALESCE((SELECT '['||pg_catalog.string_agg(".$this->ref('u.e', $spec['references']).", ',' ORDER BY u.o)||']' FROM pg_catalog.unnest({$col}::pg_catalog.oid[]) WITH ORDINALITY u(e, o)), CASE WHEN {$col} IS NULL THEN 'NULL' ELSE '[]' END)",
            'object' => $this->object('t.'.$spec['classid'], $col, $spec['subid'] === null ? '0' : 't.'.$spec['subid']),
            'shdepend_object' => $this->object('t.'.$spec['classid'], $col, 't.'.$spec['subid']),
            'acl' => $this->acl($table, $col, $spec),
        };
    }

    /** A reference to one row of $catalog, by identity; 0 is `none`; a temporary-namespace object is marked. */
    private function ref(string $oidExpr, string $catalog): string
    {
        return $this->object(self::lit($catalog).'::pg_catalog.regclass::pg_catalog.oid', $oidExpr, '0');
    }

    /** pg_identify_object(classid, objid, objsubid) as `type:identity`; 0 → `none`; unresolvable → `unresolved`. */
    private function object(string $classid, string $objid, string $subid): string
    {
        $temp = "'".self::TEMP_NAMESPACE."'";

        return "(CASE WHEN {$objid} IS NULL THEN 'NULL' WHEN {$objid} = 0 OR {$classid} = 0 THEN 'none' ELSE"
            ." (SELECT CASE WHEN x.identity IS NULL THEN 'unresolved'"
            ." ELSE (CASE WHEN x.schema ~ {$temp} OR (x.type = 'schema' AND x.identity ~ {$temp}) THEN pg_catalog.chr(1) ELSE '' END)"
            .'||'.self::esc("x.type||':'||x.identity").' END'
            ." FROM pg_catalog.pg_identify_object({$classid}, {$objid}, {$subid}) x) END)";
    }

    /**
     * An ACL as the sorted set of aclexplode() rows (grantor, grantee,
     * privilege, grantable), a NULL ACL replaced by acldefault(type, owner)
     * first (§5.2); grantee 0 is PUBLIC.
     *
     * @param  array<string, mixed>  $spec
     */
    private function acl(string $table, string $col, array $spec): string
    {
        $source = $col;
        if ($spec['acl_type'] !== null) {
            $type = $spec['acl_type'] === 'relkind:S=s,r'
                ? "CASE WHEN t.relkind = 'S' THEN 's' ELSE 'r' END::pg_catalog.\"char\""
                : self::lit($spec['acl_type']).'::pg_catalog."char"';
            $owner = match (true) {
                $spec['owner'] === 'bootstrap_superuser' => '10::pg_catalog.oid',
                str_starts_with($spec['owner'], 'owner_of_relation:') => '(SELECT r.relowner FROM pg_catalog.pg_class r WHERE r.oid = t.'.substr($spec['owner'], 18).')',
                default => 't.'.$spec['owner'],
            };
            $source = "COALESCE({$col}, pg_catalog.acldefault({$type}, {$owner}))";
        }
        $grantee = "CASE WHEN a.grantee = 0 THEN 'PUBLIC' ELSE ".$this->ref('a.grantee', 'pg_authid').' END';

        return "(CASE WHEN {$source} IS NULL THEN 'NULL' ELSE COALESCE((SELECT '{'||pg_catalog.string_agg(x.item, ';' ORDER BY x.item COLLATE \"C\")||'}' FROM ("
            .'SELECT '.$this->ref('a.grantor', 'pg_authid')."||'>'||{$grantee}||':'||a.privilege_type||CASE WHEN a.is_grantable THEN '*' ELSE '' END AS item"
            ." FROM pg_catalog.aclexplode({$source}) a) x), '{}') END)";
    }

    /**
     * A value as one line: NULL, or a double-quoted string with \ " TAB LF CR
     * and \x01 escaped. The backslash is written as chr(92), never inside a
     * literal: a literal that closes on a backslash is mis-tokenised by a
     * client-side parser that treats \ as an escape (rule 130).
     */
    private static function esc(string $expr): string
    {
        $bs = 'pg_catalog.chr(92)';
        $r = "({$expr})";
        foreach ([[$bs, "{$bs}||{$bs}"], ['pg_catalog.chr(34)', "{$bs}||pg_catalog.chr(34)"], ['pg_catalog.chr(9)', "{$bs}||'t'"], ['pg_catalog.chr(10)', "{$bs}||'n'"], ['pg_catalog.chr(13)', "{$bs}||'r'"], ['pg_catalog.chr(1)', "{$bs}||'x01'"]] as [$from, $to]) {
            $r = "pg_catalog.replace({$r}, {$from}, {$to})";
        }

        return "(CASE WHEN ({$expr}) IS NULL THEN 'NULL' ELSE pg_catalog.chr(34)||{$r}||pg_catalog.chr(34) END)";
    }

    private static function lit(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }

    /** SNAP-05 parse: typed %I identity. A legal name `unresolved` is allowed; a bare unresolved token is not. */
    private static function typedSharedRef(string $ref): bool
    {
        $decoded = self::snapshotUnquote($ref);
        if ($decoded === null || ! preg_match('/^(role|tablespace):(.*)$/s', $decoded, $m)) {
            return false;
        }
        $name = self::decodeQuoteIdent($m[2]);

        return $name !== null && $m[2] === self::quoteIdent($name);
    }

    /** Reverse of esc() for one snapshot field, including the surrounding quotes. */
    private static function snapshotUnquote(string $field): ?string
    {
        if (strlen($field) < 2 || $field[0] !== '"' || $field[strlen($field) - 1] !== '"') {
            return null;
        }
        $in = substr($field, 1, -1);
        $out = '';
        $len = strlen($in);
        for ($i = 0; $i < $len; $i++) {
            $ch = $in[$i];
            if ($ch !== '\\') {
                if ($ch === '"') {
                    return null;
                }
                $out .= $ch;

                continue;
            }
            if ($i + 3 < $len && substr($in, $i, 4) === '\\x01') {
                $out .= "\x01";
                $i += 3;

                continue;
            }
            if ($i + 1 >= $len) {
                return null;
            }
            $n = $in[++$i];
            $out .= match ($n) {
                '\\' => '\\',
                '"' => '"',
                't' => "\t",
                'n' => "\n",
                'r' => "\r",
                default => '',
            };
            if (! in_array($n, ['\\', '"', 't', 'n', 'r'], true)) {
                return null;
            }
        }

        return $out;
    }

    private static function decodeQuoteIdent(string $ident): ?string
    {
        if (preg_match('/^[a-z_][a-z0-9_]*$/D', $ident) === 1) {
            return $ident;
        }
        if (! preg_match('/^"(.*)"$/s', $ident, $m)) {
            return null;
        }
        $inner = $m[1];
        $name = '';
        $len = strlen($inner);
        for ($i = 0; $i < $len; $i++) {
            if ($inner[$i] !== '"') {
                $name .= $inner[$i];

                continue;
            }
            if ($i + 1 >= $len || $inner[$i + 1] !== '"') {
                return null;
            }
            $name .= '"';
            $i++;
        }

        return $name;
    }

    private static function quoteIdent(string $name): string
    {
        if (preg_match('/^[a-z_][a-z0-9_]*$/D', $name) === 1 && ! in_array($name, self::QUOTE_IDENT_KEYWORDS, true)) {
            return $name;
        }

        return '"'.str_replace('"', '""', $name).'"';
    }

    /** PostgreSQL 16 keywords that quote_ident() quotes (catcode <> U). */
    private const QUOTE_IDENT_KEYWORDS = [
        'all', 'analyse', 'analyze', 'and', 'any', 'array', 'as', 'asc', 'asymmetric', 'authorization',
        'between', 'bigint', 'binary', 'bit', 'boolean', 'both', 'case', 'cast', 'char', 'character',
        'check', 'coalesce', 'collate', 'collation', 'column', 'concurrently', 'constraint', 'create',
        'cross', 'current_catalog', 'current_date', 'current_role', 'current_schema', 'current_time',
        'current_timestamp', 'current_user', 'dec', 'decimal', 'default', 'deferrable', 'desc', 'distinct',
        'do', 'else', 'end', 'except', 'exists', 'extract', 'false', 'fetch', 'float', 'for', 'foreign',
        'freeze', 'from', 'full', 'grant', 'greatest', 'group', 'grouping', 'having', 'ilike', 'in',
        'initially', 'inner', 'inout', 'int', 'integer', 'intersect', 'interval', 'into', 'is', 'isnull',
        'join', 'json_array', 'json_arrayagg', 'json_object', 'json_objectagg', 'lateral', 'leading',
        'least', 'left', 'like', 'limit', 'localtime', 'localtimestamp', 'national', 'natural', 'nchar',
        'none', 'normalize', 'not', 'notnull', 'null', 'nullif', 'numeric', 'offset', 'on', 'only', 'or',
        'order', 'out', 'outer', 'overlaps', 'overlay', 'placing', 'position', 'precision', 'primary',
        'real', 'references', 'returning', 'right', 'row', 'select', 'session_user', 'setof', 'similar',
        'smallint', 'some', 'substring', 'symmetric', 'system_user', 'table', 'tablesample', 'then',
        'time', 'timestamp', 'to', 'trailing', 'treat', 'trim', 'true', 'union', 'unique', 'user',
        'using', 'values', 'varchar', 'variadic', 'verbose', 'when', 'where', 'window', 'with',
        'xmlattributes', 'xmlconcat', 'xmlelement', 'xmlexists', 'xmlforest', 'xmlnamespaces', 'xmlparse',
        'xmlpi', 'xmlroot', 'xmlserialize', 'xmltable',
    ];

    /* ------------------------------------------------------------------ */
    /* Parsing and the two proofs */
    /* ------------------------------------------------------------------ */

    /**
     * Parse a snapshot. Its header must name this tool's map and exclusion
     * list (A2 item 5: "with the exclusion list unchanged").
     *
     * @return array{header: array<string, string>, rows: list<string>}
     */
    public function parse(string $output): array
    {
        if (preg_match('//u', $output) !== 1 || str_contains($output, "\r")) {
            throw new InvalidArgumentException('snapshot: expected UTF-8 with LF line endings.');
        }
        if (! str_ends_with($output, "\n")) {
            throw new InvalidArgumentException('snapshot: missing final LF.');
        }
        $lines = explode("\n", substr($output, 0, -1));
        $header = array_shift($lines);
        if (! is_string($header) || ! preg_match('/^#'.preg_quote(self::SCHEMA, '/').' map=([0-9a-f]{64}) exclusions=([0-9a-f]{64}) server_version_num=(16[0-9]{4}) database=(.+)$/', $header, $m)) {
            throw new InvalidArgumentException('snapshot: missing or malformed header.');
        }
        if ($m[1] !== $this->mapSha256 || $m[2] !== $this->exclusionSha256) {
            throw new InvalidArgumentException('snapshot: taken with a different column map or exclusion list.');
        }
        $footer = array_pop($lines);
        if (! is_string($footer) || ! preg_match('/^~r6c-end lines=([1-9][0-9]*) sha256=([0-9a-f]{64})$/D', $footer, $end)) {
            throw new InvalidArgumentException('snapshot: missing or malformed completion footer.');
        }
        if ($lines === []) {
            throw new InvalidArgumentException('snapshot: no catalog rows.');
        }
        $expectedColumns = ['pg_shdepend#other_database' => ['database', 'catalog', 'deptype', 'ref', 'count']];
        foreach ($this->catalogs as $catalog => $entry) {
            if ($entry['excluded']) {
                continue;
            }
            $expectedColumns[$catalog] = array_keys(array_filter($entry['columns'], fn (array $spec) => ! in_array($spec['kind'], ['excluded', 'own_oid'], true)));
            if ($catalog === 'pg_authid') {
                $expectedColumns[$catalog][] = 'has_password';
            }
        }
        $seenOther = [];
        foreach ($lines as $line) {
            if (! preg_match('/^pg_[a-z_]+(#other_database)?\t/', $line)) {
                throw new InvalidArgumentException('snapshot: malformed row.');
            }
            if (str_starts_with($line, "pg_authid\t") && (! preg_match('/\thas_password=(true|false)$/D', $line) || substr_count($line, "\thas_password=") !== 1 || str_contains($line, "\trolpassword="))) {
                throw new InvalidArgumentException('snapshot: malformed password-presence field.');
            }
            if (str_contains($line, "\x01")) {
                throw new InvalidArgumentException('snapshot: a temporary-namespace row was not excluded.');
            }
            [$catalog, $cols] = self::split($line);
            if (! isset($expectedColumns[$catalog])) {
                throw new InvalidArgumentException('snapshot: unknown or excluded catalog.');
            }
            if (array_keys($cols) !== $expectedColumns[$catalog]) {
                throw new InvalidArgumentException('snapshot: row columns differ from the committed map.');
            }
            if ($catalog === 'pg_shdepend#other_database') {
                $ref = $cols['ref'];
                $count = $cols['count'];
                if (self::snapshotUnquote($cols['database']) === null
                    || self::snapshotUnquote($cols['catalog']) === null
                    || self::snapshotUnquote($cols['deptype']) === null
                    || ! self::typedSharedRef($ref)
                    || ! preg_match('/^"[1-9][0-9]*"$/D', $count)) {
                    throw new InvalidArgumentException('snapshot: malformed other-database shared-reference row.');
                }
                $dup = $cols['database']."\0".$cols['catalog']."\0".$cols['deptype']."\0".$ref;
                if (isset($seenOther[$dup])) {
                    throw new InvalidArgumentException('snapshot: duplicate other-database shared-reference key.');
                }
                $seenOther[$dup] = true;
            }
        }
        $sorted = $lines;
        usort($sorted, 'strcmp');
        if ($sorted !== $lines) {
            throw new InvalidArgumentException('snapshot: rows are not in canonical (C) order.');
        }

        if ($end[1] !== (string) (count($lines) + 1)) {
            throw new InvalidArgumentException('snapshot: completion line count mismatch.');
        }
        $payload = $header."\n".implode("\n", $lines)."\n";
        if (! hash_equals($end[2], hash('sha256', $payload))) {
            throw new InvalidArgumentException('snapshot: completion sha256 mismatch.');
        }

        return ['header' => ['map' => $m[1], 'exclusions' => $m[2], 'server_version_num' => $m[3], 'database' => $m[4]], 'rows' => $lines];
    }

    /**
     * The multiset difference: rows only in $before ('-') and only in $after ('+').
     *
     * @return array{removed: list<string>, added: list<string>}
     */
    public function diff(string $before, string $after): array
    {
        $a = $this->parse($before);
        $b = $this->parse($after);
        if ($a['header']['server_version_num'] !== $b['header']['server_version_num'] || $a['header']['database'] !== $b['header']['database']) {
            throw new InvalidArgumentException('snapshot: the two snapshots are of different servers or databases.');
        }
        $count = [];
        foreach ($a['rows'] as $row) {
            $count[$row] = ($count[$row] ?? 0) + 1;
        }
        $added = [];
        foreach ($b['rows'] as $row) {
            if (($count[$row] ?? 0) > 0) {
                $count[$row]--;
            } else {
                $added[] = $row;
            }
        }
        $removed = [];
        foreach ($count as $row => $n) {
            for ($i = 0; $i < $n; $i++) {
                $removed[] = (string) $row;
            }
        }
        sort($removed, SORT_STRING);
        sort($added, SORT_STRING);

        return ['removed' => $removed, 'added' => $added];
    }

    /**
     * Inverse proof: the diff is empty.
     *
     * @return list<string> findings (empty = PASS)
     */
    public function inverseProof(string $before, string $after): array
    {
        $d = $this->diff($before, $after);
        $findings = [];
        foreach ($d['removed'] as $row) {
            $findings[] = '- '.$row;
        }
        foreach ($d['added'] as $row) {
            $findings[] = '+ '.$row;
        }

        return $findings;
    }

    /**
     * Forward proof: every differing row lies inside the D-cat scope. A row
     * removed and a row added with the same natural key are one changed row;
     * it is inside when every changed column is in COLUMN_SCOPE. Other
     * removed/added rows are inside when their catalog is in ROW_SCOPE.
     *
     * @return list<string> findings, one per row outside the scope (empty = PASS)
     */
    public function forwardProof(string $before, string $after): array
    {
        $d = $this->diff($before, $after);
        $removed = $this->groupByKey($d['removed']);
        $added = $this->groupByKey($d['added']);
        $findings = [];
        foreach (array_unique(array_merge(array_keys($removed), array_keys($added))) as $key) {
            $old = $removed[$key] ?? [];
            $new = $added[$key] ?? [];
            if (count($old) === 1 && count($new) === 1 && ! str_starts_with($key, "\0")) {
                [$catalog, $oldCols] = self::split($old[0]);
                [, $newCols] = self::split($new[0]);
                $changed = array_keys(array_diff_assoc($oldCols, $newCols) + array_diff_assoc($newCols, $oldCols));
                $outside = array_values(array_diff($changed, self::COLUMN_SCOPE[$catalog] ?? []));
                if ($outside !== []) {
                    $findings[] = "outside scope: {$catalog} changed column(s) ".implode(',', $outside);
                }

                continue;
            }
            foreach ([['-', $old], ['+', $new]] as [$sign, $rows]) {
                foreach ($rows as $row) {
                    if (! $this->inRowScope($row)) {
                        [$catalog] = self::split($row);
                        $findings[] = "outside scope: {$catalog} row {$sign}";
                    }
                }
            }
        }
        sort($findings, SORT_STRING);

        return $findings;
    }

    /**
     * @param  list<string>  $rows
     * @return array<string, list<string>>
     */
    private function groupByKey(array $rows): array
    {
        $groups = [];
        foreach ($rows as $i => $row) {
            [$catalog, $cols] = self::split($row);
            $keyColumns = $this->catalogs[$catalog]['natural_key'] ?? null;
            if ($keyColumns === null || str_contains($catalog, '#')) {
                $key = "\0".$catalog."\0".$i;
            } else {
                $key = $catalog;
                foreach ($keyColumns as $c) {
                    $key .= "\t".($cols[$c] ?? "\0missing");
                }
            }
            $groups[$key][] = $row;
        }

        return $groups;
    }

    private function inRowScope(string $row): bool
    {
        [$catalog, $cols] = self::split($row);
        if (str_contains($catalog, '#')) {
            $catalog = substr($catalog, 0, (int) strpos($catalog, '#'));
        }
        if (! array_key_exists($catalog, self::ROW_SCOPE)) {
            return false;
        }
        foreach (self::ROW_SCOPE[$catalog] as $column => $value) {
            if (($cols[$column] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }

    /** @return array{0: string, 1: array<string, string>} */
    private static function split(string $row): array
    {
        $fields = explode("\t", $row);
        $catalog = array_shift($fields);
        $cols = [];
        foreach ($fields as $field) {
            $eq = strpos($field, '=');
            if ($eq === false) {
                throw new InvalidArgumentException('snapshot: malformed field.');
            }
            $name = substr($field, 0, $eq);
            $value = substr($field, $eq + 1);
            if (! preg_match('/^[a-z_][a-z0-9_]*$/D', $name) || $value === '' || array_key_exists($name, $cols)) {
                throw new InvalidArgumentException('snapshot: malformed or duplicate field.');
            }
            $cols[$name] = $value;
        }

        return [$catalog, $cols];
    }
}
