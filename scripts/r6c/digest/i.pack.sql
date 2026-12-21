-- r6c-digest-pack/1 i — OD-R6-2 v20 §5 (G6-R6C). GENERATED from i.body.sql by
-- scripts/r6c/lib/R6cDigestPack.php; never edit by hand (php scripts/r6c/digest-pack.php --check).
-- Run (§5.1, B1 read-only form, pack on stdin):
--   sudo -u <PostgreSQL OS account> env PGOPTIONS='-c default_transaction_read_only=on' \
--     <pg16 bin>/psql -X -v ON_ERROR_STOP=1 --single-transaction -d <application database> -f - < i.pack.sql
-- Output: canonical lines (UTF-8, LF, sorted COLLATE "C"); the digest value is the sha256 of the output.
\set QUIET on
SET LOCAL search_path = pg_catalog, pg_temp;
SET LOCAL standard_conforming_strings = on;
DO $r6c_context$
BEGIN
  IF pg_catalog.current_setting('transaction_read_only') OPERATOR(pg_catalog.<>) 'on' THEN
    RAISE EXCEPTION 'r6c digest pack: the transaction is not read-only';
  END IF;
  IF NOT COALESCE((SELECT r.rolsuper FROM pg_catalog.pg_roles AS r WHERE r.rolname OPERATOR(pg_catalog.=) SESSION_USER), false) THEN
    RAISE EXCEPTION 'r6c digest pack: the session user is not a superuser';
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_class AS c
                 JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace
                 JOIN pg_catalog.pg_attribute AS a ON a.attrelid OPERATOR(pg_catalog.=) c.oid
                 WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND c.relname OPERATOR(pg_catalog.=) 'migrations'
                   AND c.relkind OPERATOR(pg_catalog.=) 'r' AND a.attname OPERATOR(pg_catalog.=) 'migration'
                   AND a.atttypid OPERATOR(pg_catalog.=) ANY (ARRAY['pg_catalog.varchar'::pg_catalog.regtype, 'pg_catalog.text'::pg_catalog.regtype]::pg_catalog.oid[])) THEN
    RAISE EXCEPTION 'r6c digest pack: public.migrations is not an ordinary table with a character migration column';
  END IF;
END
$r6c_context$;
SET LOCAL TimeZone = 'UTC';
SET LOCAL DateStyle = 'ISO, YMD';
SET LOCAL IntervalStyle = 'postgres';
SET LOCAL extra_float_digits = '1';
SET LOCAL bytea_output = 'hex';
SET LOCAL quote_all_identifiers = 'off';
SET LOCAL client_encoding = 'UTF8';
\pset format unaligned
\pset tuples_only on
\pset pager off
SELECT d.line FROM (
-- r6c-digest-body/1 i — OD-R6-2 v20 §5.7, the inventory I (no row data) (G6-R6C). One read-only SELECT whose single
-- column `line` is canonical text. Definition hashes are sha256 over pg_catalog renderings; no row data of any
-- application table is read except the migration names of public.migrations, which the pack's preamble first proves
-- to be an ordinary table with a character-typed `migration` column (no view, so no code runs as the superuser).
-- The manual-object list with its DDL (§5.7 item 4) needs the released migrations' object set and is produced by the
-- comparison tool, not by this pack. Every name is pg_catalog-qualified.
WITH
  ns AS (
    SELECT n.oid AS oid, n.nspname::pg_catalog.text AS name,
           (pg_catalog.starts_with(n.nspname::pg_catalog.text, 'pg_temp_')
              OR pg_catalog.starts_with(n.nspname::pg_catalog.text, 'pg_toast_temp_')) AS is_temp,
           (n.nspname::pg_catalog.text OPERATOR(pg_catalog.=) ANY (ARRAY['pg_catalog', 'information_schema', 'pg_toast']::pg_catalog.text[])) AS is_system
    FROM pg_catalog.pg_namespace AS n
  ),
  usr AS (SELECT x.oid AS oid, x.name AS name FROM ns AS x WHERE NOT x.is_temp AND NOT x.is_system),
  defs AS (
    SELECT 'function'::pg_catalog.text AS kind,
           (pg_catalog.pg_identify_object('pg_catalog.pg_proc'::pg_catalog.regclass, p.oid, 0)).identity AS ident,
           pg_catalog.format('%L|%L', p.prosrc, pg_catalog.pg_get_function_identity_arguments(p.oid)) AS def
    FROM pg_catalog.pg_proc AS p JOIN usr AS u ON u.oid OPERATOR(pg_catalog.=) p.pronamespace
    UNION ALL
    SELECT 'view', (pg_catalog.pg_identify_object('pg_catalog.pg_class'::pg_catalog.regclass, c.oid, 0)).identity,
           pg_catalog.pg_get_viewdef(c.oid)
    FROM pg_catalog.pg_class AS c JOIN usr AS u ON u.oid OPERATOR(pg_catalog.=) c.relnamespace
    WHERE c.relkind OPERATOR(pg_catalog.=) ANY (ARRAY['v', 'm']::pg_catalog."char"[])
    UNION ALL
    -- pg_get_triggerdef does not carry tgenabled, so the enabled state is appended
    SELECT 'trigger', (pg_catalog.pg_identify_object('pg_catalog.pg_trigger'::pg_catalog.regclass, t.oid, 0)).identity,
           pg_catalog.format('%L|%L', pg_catalog.pg_get_triggerdef(t.oid), t.tgenabled)
    FROM pg_catalog.pg_trigger AS t
    JOIN pg_catalog.pg_class AS c ON c.oid OPERATOR(pg_catalog.=) t.tgrelid
    JOIN usr AS u ON u.oid OPERATOR(pg_catalog.=) c.relnamespace
    WHERE NOT t.tgisinternal
    UNION ALL
    -- internal (constraint) triggers: their names embed OIDs, so each is identified by its constraint, table, timing/event
    -- bits and function, never by name; the definition is its enabled state (ALTER TABLE ... DISABLE TRIGGER ALL).
    -- pg_get_triggerdef is not used. An unresolved required identity raises.
    SELECT 'internal-trigger',
           pg_catalog.format('%s|%s|%s|%s|%s',
                             CASE
                               WHEN t.tgconstraint OPERATOR(pg_catalog.=) 0
                                 OR k.oid IS NULL
                                 OR (pg_catalog.pg_identify_object('pg_catalog.pg_constraint'::pg_catalog.regclass, k.oid, 0)).identity IS NULL
                                 THEN (1 OPERATOR(pg_catalog./) COALESCE(pg_catalog.length((pg_catalog.pg_identify_object('pg_catalog.pg_constraint'::pg_catalog.regclass, k.oid, 0)).identity), 0))::pg_catalog.text
                               ELSE (pg_catalog.pg_identify_object('pg_catalog.pg_constraint'::pg_catalog.regclass, k.oid, 0)).identity
                             END,
                             CASE
                               WHEN k.contype IS NULL THEN (1 OPERATOR(pg_catalog./) COALESCE(pg_catalog.length(k.contype::pg_catalog.text), 0))::pg_catalog.text
                               ELSE k.contype::pg_catalog.text
                             END,
                             (pg_catalog.pg_identify_object('pg_catalog.pg_class'::pg_catalog.regclass, c.oid, 0)).identity, t.tgtype,
                             CASE
                               WHEN (pg_catalog.pg_identify_object('pg_catalog.pg_proc'::pg_catalog.regclass, t.tgfoid, 0)).identity IS NULL
                                 THEN (1 OPERATOR(pg_catalog./) COALESCE(pg_catalog.length((pg_catalog.pg_identify_object('pg_catalog.pg_proc'::pg_catalog.regclass, t.tgfoid, 0)).identity), 0))::pg_catalog.text
                               ELSE (pg_catalog.pg_identify_object('pg_catalog.pg_proc'::pg_catalog.regclass, t.tgfoid, 0)).identity
                             END),
           pg_catalog.format('%L', t.tgenabled)
    FROM pg_catalog.pg_trigger AS t
    JOIN pg_catalog.pg_class AS c ON c.oid OPERATOR(pg_catalog.=) t.tgrelid
    JOIN usr AS u ON u.oid OPERATOR(pg_catalog.=) c.relnamespace
    LEFT JOIN pg_catalog.pg_constraint AS k ON k.oid OPERATOR(pg_catalog.=) t.tgconstraint
    WHERE t.tgisinternal
    UNION ALL
    SELECT 'constraint', (pg_catalog.pg_identify_object('pg_catalog.pg_constraint'::pg_catalog.regclass, k.oid, 0)).identity,
           pg_catalog.pg_get_constraintdef(k.oid)
    FROM pg_catalog.pg_constraint AS k JOIN usr AS u ON u.oid OPERATOR(pg_catalog.=) k.connamespace
    UNION ALL
    SELECT 'index', (pg_catalog.pg_identify_object('pg_catalog.pg_class'::pg_catalog.regclass, c.oid, 0)).identity,
           pg_catalog.pg_get_indexdef(c.oid)
    FROM pg_catalog.pg_class AS c JOIN usr AS u ON u.oid OPERATOR(pg_catalog.=) c.relnamespace
    WHERE c.relkind OPERATOR(pg_catalog.=) ANY (ARRAY['i', 'I']::pg_catalog."char"[])
    UNION ALL
    SELECT 'column', (pg_catalog.pg_identify_object('pg_catalog.pg_class'::pg_catalog.regclass, a.attrelid, a.attnum)).identity,
           pg_catalog.format('%L|%s|%L|%L', pg_catalog.format_type(a.atttypid, a.atttypmod), a.attnotnull, a.attgenerated,
                             pg_catalog.pg_get_expr(d.adbin, d.adrelid))
    FROM pg_catalog.pg_attribute AS a
    JOIN pg_catalog.pg_class AS c ON c.oid OPERATOR(pg_catalog.=) a.attrelid
    JOIN usr AS u ON u.oid OPERATOR(pg_catalog.=) c.relnamespace
    LEFT JOIN pg_catalog.pg_attrdef AS d ON d.adrelid OPERATOR(pg_catalog.=) a.attrelid AND d.adnum OPERATOR(pg_catalog.=) a.attnum
    WHERE a.attnum OPERATOR(pg_catalog.>) 0 AND NOT a.attisdropped
          AND c.relkind OPERATOR(pg_catalog.=) ANY (ARRAY['r', 'p', 'v', 'm', 'f', 'c']::pg_catalog."char"[])
    UNION ALL
    SELECT 'policy', (pg_catalog.pg_identify_object('pg_catalog.pg_policy'::pg_catalog.regclass, p.oid, 0)).identity,
           pg_catalog.format('%L|%L', pg_catalog.pg_get_expr(p.polqual, p.polrelid), pg_catalog.pg_get_expr(p.polwithcheck, p.polrelid))
    FROM pg_catalog.pg_policy AS p
    JOIN pg_catalog.pg_class AS c ON c.oid OPERATOR(pg_catalog.=) p.polrelid
    JOIN usr AS u ON u.oid OPERATOR(pg_catalog.=) c.relnamespace
  )
-- counts of objects by kind and namespace (temporary namespaces excluded)
SELECT pg_catalog.format('count|relation|%L|%L|%s', x.name, c.relkind, pg_catalog.count(*)) AS line
FROM pg_catalog.pg_class AS c JOIN ns AS x ON x.oid OPERATOR(pg_catalog.=) c.relnamespace
WHERE NOT x.is_temp GROUP BY x.name, c.relkind
UNION ALL
SELECT pg_catalog.format('count|function|%L|%L|%s', x.name, p.prokind, pg_catalog.count(*))
FROM pg_catalog.pg_proc AS p JOIN ns AS x ON x.oid OPERATOR(pg_catalog.=) p.pronamespace
WHERE NOT x.is_temp GROUP BY x.name, p.prokind
UNION ALL
SELECT pg_catalog.format('count|type|%L|%L|%s', x.name, t.typtype, pg_catalog.count(*))
FROM pg_catalog.pg_type AS t JOIN ns AS x ON x.oid OPERATOR(pg_catalog.=) t.typnamespace
WHERE NOT x.is_temp GROUP BY x.name, t.typtype
UNION ALL
SELECT pg_catalog.format('count|constraint|%L|%L|%s', x.name, k.contype, pg_catalog.count(*))
FROM pg_catalog.pg_constraint AS k JOIN ns AS x ON x.oid OPERATOR(pg_catalog.=) k.connamespace
WHERE NOT x.is_temp GROUP BY x.name, k.contype
UNION ALL
-- definition hashes
SELECT pg_catalog.format('definition|%s|%L|%s', f.kind, f.ident,
                         pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(COALESCE(f.def, ''), 'UTF8')), 'hex'))
FROM defs AS f
UNION ALL
-- applied migrations (names only)
SELECT pg_catalog.format('migration|%L', m.migration::pg_catalog.text) FROM public.migrations AS m
UNION ALL
-- every login role: name, attributes and has_password only
SELECT pg_catalog.format('login|%L|%s|%s|%s|%s|%s|%s|%s|%L|%s', a.rolname, a.rolsuper, a.rolinherit, a.rolcreaterole, a.rolcreatedb,
                         a.rolreplication, a.rolbypassrls, a.rolconnlimit, a.rolvaliduntil, (a.rolpassword IS NOT NULL))
FROM pg_catalog.pg_authid AS a WHERE a.rolcanlogin
UNION ALL
SELECT pg_catalog.format('extension|%L|%L', e.extname, e.extversion) FROM pg_catalog.pg_extension AS e
UNION ALL
SELECT pg_catalog.format('large-object|%s', l.oid) FROM pg_catalog.pg_largeobject_metadata AS l
UNION ALL
-- an aggregate for B7's duration estimate and A22 item 7's capacity check
SELECT pg_catalog.format('database-size|%s', pg_catalog.pg_database_size(pg_catalog.current_database()))
) AS d ORDER BY d.line COLLATE pg_catalog."C";
