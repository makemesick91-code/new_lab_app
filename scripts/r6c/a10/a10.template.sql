-- r6c-a10-pack/1 - OD-R6-2 v20 A10 (G6-R6C). GENERATED from a10.template.sql by
-- scripts/r6c/lib/R6cA10Pack.php; never edit by hand (php scripts/r6c/a10-pack.php --check).
-- Run (S5.1, B1 read-only form, pack on stdin):
--   sudo -u <PostgreSQL OS account> env PGOPTIONS='-c default_transaction_read_only=on' \
--     <pg16 bin>/psql -X -v ON_ERROR_STOP=1 --single-transaction -d <application database> -f - < a10.pack.sql
-- Bind {{RUNTIME}} {{OWNER}} {{BOOTSTRAP}} {{APP_DB}} at run.
\set QUIET on
SET LOCAL search_path = pg_catalog, pg_temp;
SET LOCAL standard_conforming_strings = on;
DO $r6c_context$
BEGIN
  IF pg_catalog.current_setting('transaction_read_only') OPERATOR(pg_catalog.<>) 'on' THEN
    RAISE EXCEPTION 'r6c a10 pack: the transaction is not read-only';
  END IF;
  IF NOT COALESCE((SELECT r.rolsuper FROM pg_catalog.pg_roles AS r WHERE r.rolname OPERATOR(pg_catalog.=) SESSION_USER), false) THEN
    RAISE EXCEPTION 'r6c a10 pack: the session user is not a superuser';
  END IF;
END
$r6c_context$;
SET LOCAL TimeZone = 'UTC';
SET LOCAL DateStyle = 'ISO, YMD';
SET LOCAL IntervalStyle = 'postgres';
SET LOCAL extra_float_digits = 1;
SET LOCAL bytea_output = 'hex';
SET LOCAL quote_all_identifiers = 'off';
SET LOCAL client_encoding = 'UTF8';
\pset format unaligned
\pset tuples_only on
\pset pager off
WITH
  bind AS (
    SELECT '{{RUNTIME}}'::pg_catalog.text AS runtime,
           '{{OWNER}}'::pg_catalog.text AS owner,
           '{{BOOTSTRAP}}'::pg_catalog.text AS bootstrap,
           '{{APP_DB}}'::pg_catalog.text AS appdb
  ),
  classes AS (
    SELECT * FROM (VALUES
{{CLASS_VALUES}}
    ) AS v(tbl, cls, cols)
  ),
  dcat AS (
    SELECT pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(COALESCE(
      pg_catalog.string_agg(d.line OPERATOR(pg_catalog.||) pg_catalog.chr(10), '' ORDER BY d.line COLLATE pg_catalog."C"), ''),
      'UTF8')), 'hex') AS digest
    FROM (
{{DCAT_BODY}}
    ) AS d
  )
SELECT line FROM (
  SELECT 'dcat|' OPERATOR(pg_catalog.||) d.digest AS line FROM dcat AS d
  UNION ALL
  SELECT 'class|' OPERATOR(pg_catalog.||) c.relname OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||) p.priv
         OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||) pg_catalog.has_table_privilege(b.runtime, c.oid, p.priv)::pg_catalog.text
  FROM pg_catalog.pg_class AS c
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace
  CROSS JOIN bind AS b
  CROSS JOIN (VALUES ('SELECT'), ('INSERT'), ('UPDATE'), ('DELETE'), ('TRUNCATE'), ('REFERENCES'), ('TRIGGER')) AS p(priv)
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND c.relkind OPERATOR(pg_catalog.=) ANY (ARRAY['r', 'p']::pg_catalog."char"[])
  UNION ALL
  SELECT 'col|' OPERATOR(pg_catalog.||) c.relname OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||) a.attname
         OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||) p.priv
         OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||) pg_catalog.has_column_privilege(b.runtime, c.oid, a.attnum, p.priv)::pg_catalog.text
  FROM pg_catalog.pg_class AS c
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace
  JOIN pg_catalog.pg_attribute AS a ON a.attrelid OPERATOR(pg_catalog.=) c.oid
  CROSS JOIN bind AS b
  CROSS JOIN (VALUES ('SELECT'), ('INSERT'), ('UPDATE'), ('REFERENCES')) AS p(priv)
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND c.relkind OPERATOR(pg_catalog.=) ANY (ARRAY['r', 'p']::pg_catalog."char"[])
    AND a.attnum OPERATOR(pg_catalog.>) 0 AND NOT a.attisdropped
  UNION ALL
  SELECT 'seq|' OPERATOR(pg_catalog.||) c.relname OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||) p.priv
         OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||) pg_catalog.has_sequence_privilege(b.runtime, c.oid, p.priv)::pg_catalog.text
  FROM pg_catalog.pg_class AS c
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace
  CROSS JOIN bind AS b
  CROSS JOIN (VALUES ('USAGE'), ('SELECT'), ('UPDATE')) AS p(priv)
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND c.relkind OPERATOR(pg_catalog.=) 'S'
  UNION ALL
  SELECT 'fn|' OPERATOR(pg_catalog.||) p.oid::pg_catalog.regprocedure::pg_catalog.text OPERATOR(pg_catalog.||) '|EXECUTE|'
         OPERATOR(pg_catalog.||) pg_catalog.has_function_privilege(b.runtime, p.oid, 'EXECUTE')::pg_catalog.text
  FROM pg_catalog.pg_proc AS p
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) p.pronamespace
  CROSS JOIN bind AS b
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public'
  UNION ALL
  SELECT 'expect|' OPERATOR(pg_catalog.||) k.tbl OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||) k.cls
         OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||) k.cols
  FROM classes AS k
  UNION ALL
  SELECT 'drift|table|' OPERATOR(pg_catalog.||) c.relname OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||) p.priv
         OPERATOR(pg_catalog.||) '|expected|' OPERATOR(pg_catalog.||) e.ok::pg_catalog.text
         OPERATOR(pg_catalog.||) '|actual|' OPERATOR(pg_catalog.||) pg_catalog.has_table_privilege(b.runtime, c.oid, p.priv)::pg_catalog.text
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
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public'
    AND pg_catalog.has_table_privilege(b.runtime, c.oid, p.priv) IS DISTINCT FROM e.ok
  UNION ALL
  SELECT 'drift|col|' OPERATOR(pg_catalog.||) c.relname OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||) a.attname
         OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||) p.priv
         OPERATOR(pg_catalog.||) '|expected|' OPERATOR(pg_catalog.||) e.ok::pg_catalog.text
         OPERATOR(pg_catalog.||) '|actual|' OPERATOR(pg_catalog.||) pg_catalog.has_column_privilege(b.runtime, c.oid, a.attnum, p.priv)::pg_catalog.text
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
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND a.attnum OPERATOR(pg_catalog.>) 0 AND NOT a.attisdropped
    AND pg_catalog.has_column_privilege(b.runtime, c.oid, a.attnum, p.priv) IS DISTINCT FROM e.ok
  UNION ALL
  SELECT 'drift|seq|' OPERATOR(pg_catalog.||) c.relname OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||) p.priv
         OPERATOR(pg_catalog.||) '|expected|' OPERATOR(pg_catalog.||) e.ok::pg_catalog.text
         OPERATOR(pg_catalog.||) '|actual|' OPERATOR(pg_catalog.||) pg_catalog.has_sequence_privilege(b.runtime, c.oid, p.priv)::pg_catalog.text
  FROM pg_catalog.pg_class AS c
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace
  CROSS JOIN bind AS b
  CROSS JOIN (VALUES ('USAGE'), ('SELECT'), ('UPDATE')) AS p(priv)
  CROSS JOIN LATERAL (
    SELECT (p.priv OPERATOR(pg_catalog.=) ANY (ARRAY['USAGE', 'SELECT']::pg_catalog.text[])) AS ok
  ) AS e
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND c.relkind OPERATOR(pg_catalog.=) 'S'
    AND pg_catalog.has_sequence_privilege(b.runtime, c.oid, p.priv) IS DISTINCT FROM e.ok
  UNION ALL
  SELECT 'drift|fn|' OPERATOR(pg_catalog.||) p.oid::pg_catalog.regprocedure::pg_catalog.text
         OPERATOR(pg_catalog.||) '|EXECUTE|expected|false|actual|' OPERATOR(pg_catalog.||) pg_catalog.has_function_privilege(b.runtime, p.oid, 'EXECUTE')::pg_catalog.text
  FROM pg_catalog.pg_proc AS p
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) p.pronamespace
  CROSS JOIN bind AS b
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND p.prosecdef
    AND pg_catalog.has_function_privilege(b.runtime, p.oid, 'EXECUTE')
  UNION ALL
  SELECT 'r245|runtime_owns|' OPERATOR(pg_catalog.||) (
    SELECT pg_catalog.count(*)::pg_catalog.text FROM pg_catalog.pg_shdepend AS d
    JOIN pg_catalog.pg_roles AS r ON r.oid OPERATOR(pg_catalog.=) d.refobjid
    CROSS JOIN bind AS b
    WHERE r.rolname OPERATOR(pg_catalog.=) b.runtime AND d.deptype OPERATOR(pg_catalog.=) 'o'
  )
  UNION ALL
  SELECT 'r245|runtime_member_of_owner|' OPERATOR(pg_catalog.||) pg_catalog.pg_has_role(b.runtime, b.owner, 'MEMBER')::pg_catalog.text
  FROM bind AS b
  UNION ALL
  SELECT 'r245|elevated|' OPERATOR(pg_catalog.||) r.rolname
  FROM pg_catalog.pg_roles AS r
  CROSS JOIN bind AS b
  WHERE r.rolname OPERATOR(pg_catalog.<>) b.bootstrap
    AND (r.rolsuper OR r.rolcreatedb OR r.rolcreaterole OR r.rolbypassrls OR r.rolreplication)
  UNION ALL
  SELECT 'r245|db_owner|' OPERATOR(pg_catalog.||) pg_catalog.pg_get_userbyid(d.datdba)
  FROM pg_catalog.pg_database AS d
  CROSS JOIN bind AS b
  WHERE d.datname OPERATOR(pg_catalog.=) b.appdb
  UNION ALL
  SELECT 'r245|append_only_write|' OPERATOR(pg_catalog.||) c.relname OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||) p.priv
         OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||) pg_catalog.has_table_privilege(b.runtime, c.oid, p.priv)::pg_catalog.text
  FROM classes AS k
  JOIN pg_catalog.pg_class AS c ON c.relname OPERATOR(pg_catalog.=) k.tbl
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace
  CROSS JOIN bind AS b
  CROSS JOIN (VALUES ('UPDATE'), ('DELETE'), ('TRUNCATE')) AS p(priv)
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public'
    AND k.cls OPERATOR(pg_catalog.=) ANY (ARRAY['APPEND_ONLY', 'APPEND_ONLY_WITH_COLUMNS']::pg_catalog.text[])
  UNION ALL
  SELECT 'r245|guard_trigger|' OPERATOR(pg_catalog.||) t.tgname OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||) t.tgenabled::pg_catalog.text
  FROM pg_catalog.pg_trigger AS t
  JOIN pg_catalog.pg_class AS c ON c.oid OPERATOR(pg_catalog.=) t.tgrelid
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND NOT t.tgisinternal
  UNION ALL
  SELECT 'a21|runtime_read_all_stats|' OPERATOR(pg_catalog.||) pg_catalog.pg_has_role(b.runtime, 'pg_read_all_stats', 'MEMBER')::pg_catalog.text
         OPERATOR(pg_catalog.||) '|inherit|' OPERATOR(pg_catalog.||) COALESCE((
           SELECT m.inherit_option::pg_catalog.text FROM pg_catalog.pg_auth_members AS m
           JOIN pg_catalog.pg_roles AS r ON r.oid OPERATOR(pg_catalog.=) m.roleid
           JOIN pg_catalog.pg_roles AS u ON u.oid OPERATOR(pg_catalog.=) m.member
           WHERE r.rolname OPERATOR(pg_catalog.=) 'pg_read_all_stats' AND u.rolname OPERATOR(pg_catalog.=) b.runtime
         ), '')
         OPERATOR(pg_catalog.||) '|admin|' OPERATOR(pg_catalog.||) COALESCE((
           SELECT m.admin_option::pg_catalog.text FROM pg_catalog.pg_auth_members AS m
           JOIN pg_catalog.pg_roles AS r ON r.oid OPERATOR(pg_catalog.=) m.roleid
           JOIN pg_catalog.pg_roles AS u ON u.oid OPERATOR(pg_catalog.=) m.member
           WHERE r.rolname OPERATOR(pg_catalog.=) 'pg_read_all_stats' AND u.rolname OPERATOR(pg_catalog.=) b.runtime
         ), '')
  FROM bind AS b
  UNION ALL
  SELECT 'a21|runtime_read_all_settings|' OPERATOR(pg_catalog.||) pg_catalog.pg_has_role(b.runtime, 'pg_read_all_settings', 'MEMBER')::pg_catalog.text
         OPERATOR(pg_catalog.||) '|inherit|' OPERATOR(pg_catalog.||) COALESCE((
           SELECT m.inherit_option::pg_catalog.text FROM pg_catalog.pg_auth_members AS m
           JOIN pg_catalog.pg_roles AS r ON r.oid OPERATOR(pg_catalog.=) m.roleid
           JOIN pg_catalog.pg_roles AS u ON u.oid OPERATOR(pg_catalog.=) m.member
           WHERE r.rolname OPERATOR(pg_catalog.=) 'pg_read_all_settings' AND u.rolname OPERATOR(pg_catalog.=) b.runtime
         ), '')
         OPERATOR(pg_catalog.||) '|admin|' OPERATOR(pg_catalog.||) COALESCE((
           SELECT m.admin_option::pg_catalog.text FROM pg_catalog.pg_auth_members AS m
           JOIN pg_catalog.pg_roles AS r ON r.oid OPERATOR(pg_catalog.=) m.roleid
           JOIN pg_catalog.pg_roles AS u ON u.oid OPERATOR(pg_catalog.=) m.member
           WHERE r.rolname OPERATOR(pg_catalog.=) 'pg_read_all_settings' AND u.rolname OPERATOR(pg_catalog.=) b.runtime
         ), '')
  FROM bind AS b
  UNION ALL
  SELECT 'a21|guard_search_path|' OPERATOR(pg_catalog.||) p.proname OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||) COALESCE(pg_catalog.array_to_string(p.proconfig, ','), '')
  FROM pg_catalog.pg_proc AS p
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) p.pronamespace
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public'
    AND (
      p.proname OPERATOR(pg_catalog.=) ANY (ARRAY[
        'dms_append_only_guard', 'dms_enforcement_switch_guard', 'dms_inventory_ledger_guard',
        'dms_previsit_consent_insert_guard', 'dms_previsit_consent_link_guard', 'dms_registration_consent_guard',
        'trx_prpcr_refuse_change', 'trx_rme_amendments_guard', 'trx_rme_record_versions_immutable'
      ]::pg_catalog.text[])
    )
  UNION ALL
  SELECT 'a21|public_connect_temp|' OPERATOR(pg_catalog.||) d.datname
         OPERATOR(pg_catalog.||) '|connect|' OPERATOR(pg_catalog.||) pg_catalog.has_database_privilege('public', d.oid, 'CONNECT')::pg_catalog.text
         OPERATOR(pg_catalog.||) '|temp|' OPERATOR(pg_catalog.||) pg_catalog.has_database_privilege('public', d.oid, 'TEMPORARY')::pg_catalog.text
  FROM pg_catalog.pg_database AS d
  CROSS JOIN bind AS b
  WHERE d.datname OPERATOR(pg_catalog.<>) b.appdb
  UNION ALL
  SELECT 'a21|pg_stat_statements_schema|' OPERATOR(pg_catalog.||) COALESCE((
    SELECT n.nspname FROM pg_catalog.pg_extension AS e
    JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) e.extnamespace
    WHERE e.extname OPERATOR(pg_catalog.=) 'pg_stat_statements'
  ), '')
  UNION ALL
  SELECT 'defacl|' OPERATOR(pg_catalog.||) pg_catalog.count(*)::pg_catalog.text FROM pg_catalog.pg_default_acl
) AS q
ORDER BY line COLLATE pg_catalog."C";
