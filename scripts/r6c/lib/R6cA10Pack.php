<?php

declare(strict_types=1);

/*
| DMS-SPN4-READY-PILOT-1 R6-C (G6-R6C) — A10 independent verification pack
| (OD-R6-2 v20 A10, sha256 cbb6b14a155b3ca72ada3d99bc36a319759b29dc83afc79cee488872b26c19d0).
|
| A committed, checksummed, read-only SQL pack over the superuser path. Execution
| uses the §5.1 context and no application code. The body is ONE read-only SELECT
| whose single column `line` is canonical text (§5.2). D-cat is the committed
| PR-2 digest body and hash method, embedded unchanged. The runtime class list
| is read from config/runtime_privilege_classes.php and migration
| #[RuntimePrivilegeClass] declarations (the same sources as RuntimePrivilegeRegistry).
|
| Role names are never stored in the pack: the operator sets the transaction-local
| settings r6c.runtime_role and r6c.owner_role (PGOPTIONS -c). Plain PHP: no
| Laravel, no autoload, no database connection.
*/

require_once __DIR__.'/R6cDigestPack.php';

final class R6cA10Pack
{
    public const SCHEMA = 'r6c-a10-pack/1';

    public const SUMS_FILE = 'SHA256SUMS';

    public const CONTRACT_SHA256 = 'cbb6b14a155b3ca72ada3d99bc36a319759b29dc83afc79cee488872b26c19d0';

    public function __construct(private readonly string $directory) {}

    public static function default(): self
    {
        return new self(dirname(__DIR__).'/a10');
    }

    public function bodyPath(): string
    {
        return $this->directory.'/a10.body.sql';
    }

    public function packPath(): string
    {
        return $this->directory.'/a10.pack.sql';
    }

    public function registryPath(): string
    {
        return dirname(__DIR__, 3).'/config/runtime_privilege_classes.php';
    }

    public function body(): string
    {
        $body = @file_get_contents($this->bodyPath());
        if ($body === false) {
            throw new InvalidArgumentException('body of a10 unreadable.');
        }

        return $body;
    }

    public function pack(): string
    {
        $pack = @file_get_contents($this->packPath());
        if ($pack === false) {
            throw new InvalidArgumentException('pack of a10 unreadable.');
        }

        return $pack;
    }

    /** @return array<string, array{class: string, columns: list<string>}> */
    public function registry(): array
    {
        $config = @file_get_contents($this->registryPath());
        if ($config === false) {
            throw new InvalidArgumentException('runtime_privilege_classes.php unreadable.');
        }
        $entries = [];
        if (preg_match("/'tables'\\s*=>\\s*\\[(.*)\\n    \\],/s", $config, $m) === 1) {
            preg_match_all("/'([a-z0-9_]+)'\\s*=>\\s*'([A-Z_]+)'/", $m[1], $plain, PREG_SET_ORDER);
            foreach ($plain as $row) {
                $entries[$row[1]] = ['class' => $row[2], 'columns' => []];
            }
            preg_match_all("/'([a-z0-9_]+)'\\s*=>\\s*\\['([A-Z_]+)',\\s*\\[([^\\]]*)\\]\\]/", $m[1], $cols, PREG_SET_ORDER);
            foreach ($cols as $row) {
                preg_match_all("/'([a-z0-9_]+)'/", $row[3], $names);
                $entries[$row[1]] = ['class' => $row[2], 'columns' => $names[1]];
            }
        }
        $migrations = glob(dirname(__DIR__, 3).'/database/migrations/*.php') ?: [];
        foreach ($migrations as $path) {
            $src = (string) file_get_contents($path);
            if (preg_match_all("/RuntimePrivilegeClass\\('([a-z0-9_]+)',\\s*RuntimePrivilegeClass::([A-Z_]+)(?:,\\s*\\[([^\\]]*)\\])?\\)/", $src, $found, PREG_SET_ORDER) === 0) {
                continue;
            }
            foreach ($found as $row) {
                preg_match_all("/'([a-z0-9_]+)'/", $row[3] ?? '', $names);
                $entries[$row[1]] = ['class' => $row[2], 'columns' => $names[1] ?? []];
            }
        }
        ksort($entries);

        return $entries;
    }

    /** @return list<string> */
    public function guardTriggers(): array
    {
        $config = (string) file_get_contents($this->registryPath());
        preg_match_all("/'CREATE TRIGGER ([a-z0-9_]+)/", $config, $m);
        $names = array_values(array_unique($m[1]));
        sort($names);

        return $names;
    }

    /** @return list<string> */
    public function guardFunctions(): array
    {
        $config = (string) file_get_contents($this->registryPath());
        if (preg_match("/'guard_functions'\\s*=>\\s*\\[(.*?)\\n    \\],/s", $config, $m) !== 1) {
            return [];
        }
        preg_match_all("/'([a-z0-9_]+)'\\s*=>/", $m[1], $names);
        $functions = array_values(array_unique($names[1]));
        sort($functions);

        return $functions;
    }

    public static function dcatHashQuery(): string
    {
        return R6cDigestPack::hashQuery(R6cDigestPack::default()->body('d-cat'));
    }

    public function classValuesSql(): string
    {
        $rows = [];
        foreach ($this->registry() as $table => $entry) {
            $cols = $entry['columns'] === [] ? '' : implode(',', $entry['columns']);
            $rows[] = "    ('{$table}', '{$entry['class']}', '{$cols}')";
        }

        return implode(",\n", $rows);
    }

    public function columnValuesSql(): string
    {
        $rows = [];
        foreach ($this->registry() as $table => $entry) {
            foreach ($entry['columns'] as $column) {
                $rows[] = "    ('{$table}', '{$column}')";
            }
        }
        if ($rows === []) {
            return "    ('', '')";
        }

        return implode(",\n", $rows);
    }

    public function generateBody(): string
    {
        $dcat = rtrim(R6cDigestPack::default()->body('d-cat'), "\n");
        $classes = $this->classValuesSql();
        $triggers = implode(', ', array_map(fn (string $n): string => "'{$n}'", $this->guardTriggers()));
        $functions = implode(', ', array_map(fn (string $n): string => "'{$n}'", $this->guardFunctions()));
        $hash = self::dcatHashQuery();

        return <<<SQL
-- r6c-a10-body/1 — OD-R6-2 v20 A10 (G6-R6C), sha256 cbb6b14a155b3ca72ada3d99bc36a319759b29dc83afc79cee488872b26c19d0.
-- One read-only SELECT whose single column `line` is canonical text (§5.2). D-cat is the committed
-- PR-2 digest body, hashed by the same method as scripts/r6c/lib/R6cDigestPack.php (A10 item 5).
-- Runtime classes come from the existing RuntimePrivilegeClass registry. Role names are read from
-- transaction-local settings r6c.runtime_role and r6c.owner_role, never stored in this file.
WITH
  bind AS (
    SELECT pg_catalog.current_setting('r6c.runtime_role') AS runtime,
           pg_catalog.current_setting('r6c.owner_role') AS owner,
           CASE WHEN COALESCE(pg_catalog.current_setting('r6c.bootstrap_role', true), '') OPERATOR(pg_catalog.=) '' THEN SESSION_USER::pg_catalog.text ELSE pg_catalog.current_setting('r6c.bootstrap_role', true) END AS bootstrap
  ),
  classes AS (
    SELECT * FROM (VALUES
{$classes}
    ) AS v(tbl, cls, cols)
  ),
  upd_cols AS (
    SELECT * FROM (VALUES
{$this->columnValuesSql()}
    ) AS v(tbl, col)
  ),
  dcat AS (
{$hash}
  )
SELECT line FROM (
  SELECT pg_catalog.format('d-cat-hash|%s', d.digest) AS line FROM dcat AS d
  UNION ALL
  SELECT pg_catalog.format('class-table|%s|%s|%s|%s', c.relname, k.cls, p.priv,
           CASE WHEN pg_catalog.has_table_privilege(b.runtime, c.oid, p.priv) THEN 't' ELSE 'f' END)
  FROM classes AS k
  JOIN pg_catalog.pg_class AS c ON c.relname OPERATOR(pg_catalog.=) k.tbl
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace
  CROSS JOIN bind AS b
  CROSS JOIN (VALUES ('SELECT'), ('INSERT'), ('UPDATE'), ('DELETE'), ('TRUNCATE'), ('REFERENCES'), ('TRIGGER')) AS p(priv)
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND c.relkind OPERATOR(pg_catalog.=) ANY (ARRAY['r', 'p']::pg_catalog."char"[])
  UNION ALL
  SELECT pg_catalog.format('class-column|%s|%s|%s|%s', c.relname, a.attname, p.priv,
           CASE WHEN pg_catalog.has_column_privilege(b.runtime, c.oid, a.attnum, p.priv) THEN 't' ELSE 'f' END)
  FROM classes AS k
  JOIN pg_catalog.pg_class AS c ON c.relname OPERATOR(pg_catalog.=) k.tbl
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace
  JOIN pg_catalog.pg_attribute AS a ON a.attrelid OPERATOR(pg_catalog.=) c.oid
  CROSS JOIN bind AS b
  CROSS JOIN (VALUES ('SELECT'), ('INSERT'), ('UPDATE'), ('REFERENCES')) AS p(priv)
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND c.relkind OPERATOR(pg_catalog.=) ANY (ARRAY['r', 'p']::pg_catalog."char"[])
    AND a.attnum OPERATOR(pg_catalog.>) 0 AND NOT a.attisdropped
  UNION ALL
  SELECT pg_catalog.format('class-sequence|%s|%s|%s', c.relname, p.priv,
           CASE WHEN pg_catalog.has_sequence_privilege(b.runtime, c.oid, p.priv) THEN 't' ELSE 'f' END)
  FROM pg_catalog.pg_class AS c
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace
  CROSS JOIN bind AS b
  CROSS JOIN (VALUES ('USAGE'), ('SELECT'), ('UPDATE')) AS p(priv)
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND c.relkind OPERATOR(pg_catalog.=) 'S'
  UNION ALL
  SELECT pg_catalog.format('class-function|%s|EXECUTE|%s',
           (pg_catalog.pg_identify_object('pg_catalog.pg_proc'::pg_catalog.regclass, p.oid, 0)).identity,
           CASE WHEN pg_catalog.has_function_privilege(b.runtime, p.oid, 'EXECUTE') THEN 't' ELSE 'f' END)
  FROM pg_catalog.pg_proc AS p
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) p.pronamespace
  CROSS JOIN bind AS b
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public'
  UNION ALL
  SELECT pg_catalog.format('drift|table|%s|%s|expected|%s|actual|%s', c.relname, p.priv,
           CASE WHEN e.ok THEN 't' ELSE 'f' END,
           CASE WHEN pg_catalog.has_table_privilege(b.runtime, c.oid, p.priv) THEN 't' ELSE 'f' END)
  FROM classes AS k
  JOIN pg_catalog.pg_class AS c ON c.relname OPERATOR(pg_catalog.=) k.tbl
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace
  CROSS JOIN bind AS b
  CROSS JOIN (VALUES ('SELECT'), ('INSERT'), ('UPDATE'), ('DELETE'), ('TRUNCATE'), ('REFERENCES'), ('TRIGGER')) AS p(priv)
  CROSS JOIN LATERAL (
    SELECT CASE
      WHEN p.priv OPERATOR(pg_catalog.=) 'SELECT' THEN true
      WHEN k.cls OPERATOR(pg_catalog.=) 'FULL_DML' AND p.priv OPERATOR(pg_catalog.=) ANY (ARRAY['INSERT', 'UPDATE', 'DELETE']::pg_catalog.text[]) THEN true
      WHEN k.cls OPERATOR(pg_catalog.=) 'APPEND_ONLY' AND p.priv OPERATOR(pg_catalog.=) 'INSERT' THEN true
      WHEN k.cls OPERATOR(pg_catalog.=) 'APPEND_ONLY_WITH_COLUMNS' AND p.priv OPERATOR(pg_catalog.=) 'INSERT' THEN true
      ELSE false
    END AS ok
  ) AS e
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND c.relkind OPERATOR(pg_catalog.=) ANY (ARRAY['r', 'p']::pg_catalog."char"[])
    AND pg_catalog.has_table_privilege(b.runtime, c.oid, p.priv) OPERATOR(pg_catalog.<>) e.ok
  UNION ALL
  SELECT pg_catalog.format('drift|col|%s|%s|%s|expected|%s|actual|%s', c.relname, a.attname, p.priv,
           CASE WHEN e.ok THEN 't' ELSE 'f' END,
           CASE WHEN pg_catalog.has_column_privilege(b.runtime, c.oid, a.attnum, p.priv) THEN 't' ELSE 'f' END)
  FROM classes AS k
  JOIN pg_catalog.pg_class AS c ON c.relname OPERATOR(pg_catalog.=) k.tbl
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace
  JOIN pg_catalog.pg_attribute AS a ON a.attrelid OPERATOR(pg_catalog.=) c.oid
  CROSS JOIN bind AS b
  CROSS JOIN (VALUES ('SELECT'), ('INSERT'), ('UPDATE'), ('REFERENCES')) AS p(priv)
  CROSS JOIN LATERAL (
    SELECT CASE
      WHEN p.priv OPERATOR(pg_catalog.=) 'SELECT' THEN true
      WHEN p.priv OPERATOR(pg_catalog.=) 'INSERT' AND k.cls OPERATOR(pg_catalog.=) ANY (ARRAY['FULL_DML', 'APPEND_ONLY', 'APPEND_ONLY_WITH_COLUMNS']::pg_catalog.text[]) THEN true
      WHEN p.priv OPERATOR(pg_catalog.=) 'UPDATE' AND k.cls OPERATOR(pg_catalog.=) 'FULL_DML' THEN true
      WHEN p.priv OPERATOR(pg_catalog.=) 'UPDATE' AND k.cls OPERATOR(pg_catalog.=) 'APPEND_ONLY_WITH_COLUMNS'
           AND a.attname OPERATOR(pg_catalog.=) ANY (pg_catalog.string_to_array(k.cols, ',')) THEN true
      ELSE false
    END AS ok
  ) AS e
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND c.relkind OPERATOR(pg_catalog.=) ANY (ARRAY['r', 'p']::pg_catalog."char"[])
    AND a.attnum OPERATOR(pg_catalog.>) 0 AND NOT a.attisdropped
    AND pg_catalog.has_column_privilege(b.runtime, c.oid, a.attnum, p.priv) OPERATOR(pg_catalog.<>) e.ok
  UNION ALL
  SELECT pg_catalog.format('drift|seq|%s|%s|expected|%s|actual|%s', c.relname, p.priv,
           CASE WHEN e.ok THEN 't' ELSE 'f' END,
           CASE WHEN pg_catalog.has_sequence_privilege(b.runtime, c.oid, p.priv) THEN 't' ELSE 'f' END)
  FROM pg_catalog.pg_class AS c
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace
  CROSS JOIN bind AS b
  CROSS JOIN (VALUES ('USAGE'), ('SELECT'), ('UPDATE')) AS p(priv)
  CROSS JOIN LATERAL (
    SELECT (p.priv OPERATOR(pg_catalog.=) ANY (ARRAY['USAGE', 'SELECT']::pg_catalog.text[])) AS ok
  ) AS e
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND c.relkind OPERATOR(pg_catalog.=) 'S'
    AND pg_catalog.has_sequence_privilege(b.runtime, c.oid, p.priv) OPERATOR(pg_catalog.<>) e.ok
  UNION ALL
  SELECT pg_catalog.format('drift|fn|%s|EXECUTE|expected|f|actual|t',
           (pg_catalog.pg_identify_object('pg_catalog.pg_proc'::pg_catalog.regclass, p.oid, 0)).identity)
  FROM pg_catalog.pg_proc AS p
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) p.pronamespace
  CROSS JOIN bind AS b
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND p.prosecdef
    AND pg_catalog.has_function_privilege(b.runtime, p.oid, 'EXECUTE')
  UNION ALL
  SELECT pg_catalog.format('class-expect|%s|%s|%s', k.tbl, k.cls, k.cols) FROM classes AS k
  UNION ALL
  SELECT pg_catalog.format('class-upd-col|%s|%s', u.tbl, u.col) FROM upd_cols AS u
  UNION ALL
  SELECT pg_catalog.format('class-missing|%s', k.tbl)
  FROM classes AS k
  WHERE NOT EXISTS (
    SELECT 1 FROM pg_catalog.pg_class AS c
    JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace
    WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND c.relname OPERATOR(pg_catalog.=) k.tbl
      AND c.relkind OPERATOR(pg_catalog.=) ANY (ARRAY['r', 'p']::pg_catalog."char"[])
  )
  UNION ALL
  SELECT pg_catalog.format('rule245|runtime-owned|%s', pg_catalog.count(*)::pg_catalog.text)
  FROM pg_catalog.pg_shdepend AS d
  JOIN pg_catalog.pg_roles AS r ON r.oid OPERATOR(pg_catalog.=) d.refobjid
  CROSS JOIN bind AS b
  WHERE r.rolname OPERATOR(pg_catalog.=) b.runtime AND d.deptype OPERATOR(pg_catalog.=) 'o'
  UNION ALL
  SELECT pg_catalog.format('rule245|runtime-member-of-owner|%s',
           CASE WHEN pg_catalog.pg_has_role(b.runtime, b.owner, 'MEMBER') THEN 't' ELSE 'f' END)
  FROM bind AS b
  UNION ALL
  SELECT pg_catalog.format('rule245|append-only-write|%s|%s|%s', c.relname, p.priv,
           CASE WHEN pg_catalog.has_table_privilege(b.runtime, c.oid, p.priv) THEN '1' ELSE '0' END)
  FROM classes AS k
  JOIN pg_catalog.pg_class AS c ON c.relname OPERATOR(pg_catalog.=) k.tbl
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace
  CROSS JOIN bind AS b
  CROSS JOIN (VALUES ('UPDATE'), ('DELETE'), ('TRUNCATE')) AS p(priv)
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public'
    AND k.cls OPERATOR(pg_catalog.=) ANY (ARRAY['APPEND_ONLY', 'APPEND_ONLY_WITH_COLUMNS']::pg_catalog.text[])
  UNION ALL
  SELECT pg_catalog.format('rule245|guard-trigger|%s|%s|%s', g.tgname, COALESCE(c.relname, ''), COALESCE(t.tgenabled::pg_catalog.text, 'missing'))
  FROM (VALUES {$this->triggerValues()}) AS g(tgname)
  LEFT JOIN pg_catalog.pg_trigger AS t ON t.tgname OPERATOR(pg_catalog.=) g.tgname AND NOT t.tgisinternal
  LEFT JOIN pg_catalog.pg_class AS c ON c.oid OPERATOR(pg_catalog.=) t.tgrelid
  UNION ALL
  SELECT pg_catalog.format('rule245|elevated-role|%s|%s|%s|%s|%s|%s', r.rolname,
           CASE WHEN r.rolsuper THEN 't' ELSE 'f' END,
           CASE WHEN r.rolcreatedb THEN 't' ELSE 'f' END,
           CASE WHEN r.rolcreaterole THEN 't' ELSE 'f' END,
           CASE WHEN r.rolbypassrls THEN 't' ELSE 'f' END,
           CASE WHEN r.rolreplication THEN 't' ELSE 'f' END)
  FROM pg_catalog.pg_roles AS r
  CROSS JOIN bind AS b
  WHERE r.rolname OPERATOR(pg_catalog.<>) b.bootstrap
    AND (r.rolsuper OR r.rolcreatedb OR r.rolcreaterole OR r.rolbypassrls OR r.rolreplication)
  UNION ALL
  SELECT pg_catalog.format('rule245|elevated-count|%s', pg_catalog.count(*)::pg_catalog.text)
  FROM pg_catalog.pg_roles AS r
  CROSS JOIN bind AS b
  WHERE r.rolname OPERATOR(pg_catalog.<>) b.bootstrap
    AND (r.rolsuper OR r.rolcreatedb OR r.rolcreaterole OR r.rolbypassrls OR r.rolreplication)
  UNION ALL
  SELECT pg_catalog.format('rule245|database-owner|%s', pg_catalog.pg_get_userbyid(d.datdba))
  FROM pg_catalog.pg_database AS d
  WHERE d.datname OPERATOR(pg_catalog.=) pg_catalog.current_database()
  UNION ALL
  SELECT 'a21|membership|pg_read_all_stats|' OPERATOR(pg_catalog.||)
           CASE WHEN pg_catalog.pg_has_role(b.runtime, 'pg_read_all_stats', 'MEMBER') THEN 't' ELSE 'f' END
           OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||)
           COALESCE((
             SELECT CASE WHEN m.inherit_option THEN 't' ELSE 'f' END
             FROM pg_catalog.pg_auth_members AS m
             JOIN pg_catalog.pg_roles AS r ON r.oid OPERATOR(pg_catalog.=) m.roleid
             JOIN pg_catalog.pg_roles AS u ON u.oid OPERATOR(pg_catalog.=) m.member
             WHERE r.rolname OPERATOR(pg_catalog.=) 'pg_read_all_stats' AND u.rolname OPERATOR(pg_catalog.=) b.runtime
           ), '')
           OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||)
           COALESCE((
             SELECT CASE WHEN m.admin_option THEN 't' ELSE 'f' END
             FROM pg_catalog.pg_auth_members AS m
             JOIN pg_catalog.pg_roles AS r ON r.oid OPERATOR(pg_catalog.=) m.roleid
             JOIN pg_catalog.pg_roles AS u ON u.oid OPERATOR(pg_catalog.=) m.member
             WHERE r.rolname OPERATOR(pg_catalog.=) 'pg_read_all_stats' AND u.rolname OPERATOR(pg_catalog.=) b.runtime
           ), '')
  FROM bind AS b
  UNION ALL
  SELECT 'a21|membership|pg_read_all_settings|' OPERATOR(pg_catalog.||)
           CASE WHEN pg_catalog.pg_has_role(b.runtime, 'pg_read_all_settings', 'MEMBER') THEN 't' ELSE 'f' END
           OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||)
           COALESCE((
             SELECT CASE WHEN m.inherit_option THEN 't' ELSE 'f' END
             FROM pg_catalog.pg_auth_members AS m
             JOIN pg_catalog.pg_roles AS r ON r.oid OPERATOR(pg_catalog.=) m.roleid
             JOIN pg_catalog.pg_roles AS u ON u.oid OPERATOR(pg_catalog.=) m.member
             WHERE r.rolname OPERATOR(pg_catalog.=) 'pg_read_all_settings' AND u.rolname OPERATOR(pg_catalog.=) b.runtime
           ), '')
           OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||)
           COALESCE((
             SELECT CASE WHEN m.admin_option THEN 't' ELSE 'f' END
             FROM pg_catalog.pg_auth_members AS m
             JOIN pg_catalog.pg_roles AS r ON r.oid OPERATOR(pg_catalog.=) m.roleid
             JOIN pg_catalog.pg_roles AS u ON u.oid OPERATOR(pg_catalog.=) m.member
             WHERE r.rolname OPERATOR(pg_catalog.=) 'pg_read_all_settings' AND u.rolname OPERATOR(pg_catalog.=) b.runtime
           ), '')
  FROM bind AS b
  UNION ALL
  SELECT pg_catalog.format('a21|guard-search-path|%s|%s', g.proname, COALESCE(pg_catalog.array_to_string(p.proconfig, ','), 'missing'))
  FROM (VALUES {$this->functionValues()}) AS g(proname)
  LEFT JOIN pg_catalog.pg_proc AS p ON p.proname OPERATOR(pg_catalog.=) g.proname
  LEFT JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) p.pronamespace AND n.nspname OPERATOR(pg_catalog.=) 'public'
  UNION ALL
  SELECT pg_catalog.format('a21|other-db-public-connect|%s|%s', d.datname,
           CASE WHEN pg_catalog.has_database_privilege('public', d.oid, 'CONNECT') THEN 't' ELSE 'f' END)
  FROM pg_catalog.pg_database AS d
  WHERE d.datname OPERATOR(pg_catalog.<>) pg_catalog.current_database()
  UNION ALL
  SELECT pg_catalog.format('a21|other-db-public-temp|%s|%s', d.datname,
           CASE WHEN pg_catalog.has_database_privilege('public', d.oid, 'TEMPORARY') THEN 't' ELSE 'f' END)
  FROM pg_catalog.pg_database AS d
  WHERE d.datname OPERATOR(pg_catalog.<>) pg_catalog.current_database()
  UNION ALL
  SELECT pg_catalog.format('a21|pg-stat-statements-schema|%s', COALESCE((
    SELECT n.nspname FROM pg_catalog.pg_extension AS e
    JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) e.extnamespace
    WHERE e.extname OPERATOR(pg_catalog.=) 'pg_stat_statements'
  ), ''))
  UNION ALL
  SELECT pg_catalog.format('a21|pg-stat-statements-member|%s',
           (pg_catalog.pg_identify_object(d.classid, d.objid, d.objsubid)).identity)
  FROM pg_catalog.pg_depend AS d
  JOIN pg_catalog.pg_extension AS e ON e.oid OPERATOR(pg_catalog.=) d.refobjid
  WHERE e.extname OPERATOR(pg_catalog.=) 'pg_stat_statements'
    AND d.refclassid OPERATOR(pg_catalog.=) 'pg_catalog.pg_extension'::pg_catalog.regclass
    AND d.deptype OPERATOR(pg_catalog.=) 'e'
  UNION ALL
  SELECT pg_catalog.format('default-acl-count|%s', pg_catalog.count(*)::pg_catalog.text)
  FROM pg_catalog.pg_default_acl
) AS q
SQL;
    }

    private function triggerValues(): string
    {
        $names = $this->guardTriggers();
        if ($names === []) {
            return "('')";
        }

        return implode(', ', array_map(fn (string $n): string => "('{$n}')", $names));
    }

    private function functionValues(): string
    {
        $names = $this->guardFunctions();
        if ($names === []) {
            return "('')";
        }

        return implode(', ', array_map(fn (string $n): string => "('{$n}')", $names));
    }

    /** The runnable pack for a body (pure). */
    public static function render(string $body): string
    {
        $body = rtrim($body, "\n");
        $lines = [
            '-- '.self::SCHEMA.' — OD-R6-2 v20 A10 (G6-R6C), sha256 '.self::CONTRACT_SHA256.'.',
            '-- GENERATED from a10.body.sql by scripts/r6c/lib/R6cA10Pack.php; never edit by hand',
            '-- (php scripts/r6c/a10-pack.php --check).',
            '-- Run (§5.1, B1 read-only form, pack on stdin):',
            "--   sudo -u <PostgreSQL OS account> env PGOPTIONS='-c default_transaction_read_only=on' \\",
            '--     <pg16 bin>/psql -X -v ON_ERROR_STOP=1 --single-transaction -d <application database> -f - < a10.pack.sql',
            '-- Role names are transaction-local settings, never stored in this pack:',
            '--   PGOPTIONS also carries -c r6c.runtime_role=<runtime role> -c r6c.owner_role=<owner role>',
            '-- Output: canonical lines (UTF-8, LF, sorted COLLATE "C"); the digest value is the sha256 of the output.',
            '\set QUIET on',
            'SET LOCAL search_path = pg_catalog, pg_temp;',
            'SET LOCAL standard_conforming_strings = on;',
            'DO $r6c_context$',
            'BEGIN',
            "  IF pg_catalog.current_setting('transaction_read_only') OPERATOR(pg_catalog.<>) 'on' THEN",
            "    RAISE EXCEPTION 'r6c a10 pack: the transaction is not read-only';",
            '  END IF;',
            '  IF NOT COALESCE((SELECT r.rolsuper FROM pg_catalog.pg_roles AS r WHERE r.rolname OPERATOR(pg_catalog.=) SESSION_USER), false) THEN',
            "    RAISE EXCEPTION 'r6c a10 pack: the session user is not a superuser';",
            '  END IF;',
            'END',
            '$r6c_context$;',
            'DO $r6c_bind$',
            'BEGIN',
            "  PERFORM pg_catalog.set_config('r6c.bootstrap_role', SESSION_USER::pg_catalog.text, true);",
            "  IF COALESCE(pg_catalog.current_setting('r6c.runtime_role', true), '') OPERATOR(pg_catalog.=) ''",
            "     OR COALESCE(pg_catalog.current_setting('r6c.owner_role', true), '') OPERATOR(pg_catalog.=) '' THEN",
            "    RAISE EXCEPTION 'r6c a10 pack: r6c.runtime_role and r6c.owner_role must be set';",
            '  END IF;',
            '  IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_roles AS r WHERE r.rolname OPERATOR(pg_catalog.=) pg_catalog.current_setting(\'r6c.runtime_role\')) THEN',
            "    RAISE EXCEPTION 'r6c a10 pack: the runtime role does not exist';",
            '  END IF;',
            '  IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_roles AS r WHERE r.rolname OPERATOR(pg_catalog.=) pg_catalog.current_setting(\'r6c.owner_role\')) THEN',
            "    RAISE EXCEPTION 'r6c a10 pack: the owner role does not exist';",
            '  END IF;',
            'END',
            '$r6c_bind$;',
        ];
        array_push($lines, ...R6cDigestPack::hashContext());
        $lines[] = "SET LOCAL client_encoding = 'UTF8';";
        $lines[] = '\pset format unaligned';
        $lines[] = '\pset tuples_only on';
        $lines[] = '\pset pager off';
        $lines[] = 'SELECT d.line FROM (';
        $lines[] = $body;
        $lines[] = ') AS d ORDER BY d.line COLLATE pg_catalog."C";';

        return implode("\n", $lines)."\n";
    }

    /** @return array<string, string> */
    public function sums(): array
    {
        $sums = [];
        foreach ([$this->bodyPath(), $this->packPath()] as $path) {
            $content = @file_get_contents($path);
            if ($content === false) {
                throw new InvalidArgumentException(basename($path).' unreadable.');
            }
            $sums[basename($path)] = hash('sha256', $content);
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

    /** @return list<string> */
    public function check(): array
    {
        $findings = [];
        try {
            $body = $this->body();
        } catch (InvalidArgumentException $e) {
            return [$e->getMessage()];
        }
        foreach (self::lintBody($body) as $finding) {
            $findings[] = 'a10: '.$finding;
        }
        $committed = @file_get_contents($this->packPath());
        if ($committed !== self::render($body)) {
            $findings[] = 'a10: a10.pack.sql differs from the rendering of a10.body.sql';
        }
        $generated = $this->generateBody()."\n";
        if ($body !== $generated && rtrim($body, "\n")."\n" !== $generated) {
            $findings[] = 'a10: a10.body.sql differs from the rendering of the runtime privilege registry and the committed D-cat body';
        }
        foreach ($this->registry() as $table => $entry) {
            if (! str_contains($body, "'".$table."'")) {
                $findings[] = 'a10: registry table '.$table.' is missing from the body';
            }
            if (! str_contains($body, "'".$entry['class']."'")) {
                $findings[] = 'a10: registry class '.$entry['class'].' is missing from the body';
            }
        }
        if (! str_contains($body, rtrim(R6cDigestPack::default()->body('d-cat'), "\n"))) {
            $findings[] = 'a10: the committed D-cat body is not embedded unchanged';
        }
        $sums = @file_get_contents($this->directory.'/'.self::SUMS_FILE);
        try {
            if ($sums !== self::renderSums($this->sums())) {
                $findings[] = 'SHA256SUMS is not current';
            }
        } catch (InvalidArgumentException $e) {
            $findings[] = $e->getMessage();
        }

        return $findings;
    }

    public function write(): void
    {
        $body = $this->generateBody()."\n";
        file_put_contents($this->bodyPath(), $body);
        file_put_contents($this->packPath(), self::render($body));
        file_put_contents($this->directory.'/'.self::SUMS_FILE, self::renderSums($this->sums()));
    }

    /**
     * Static safety lint of a body: reuse the digest-pack §5.1 qualification lint.
     * The D-cat subquery is the committed digest body, which that lint already covers.
     *
     * @return list<string>
     */
    public static function lintBody(string $body): array
    {
        return array_values(array_filter(
            R6cDigestPack::lintBody($body),
            fn (string $finding): bool => $finding !== 'function VALUES() is not pg_catalog-qualified',
        ));
    }
}
