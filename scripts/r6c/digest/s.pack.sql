-- r6c-digest-pack/1 s — OD-R6-2 v20 §5 (G6-R6C). GENERATED from s.body.sql by
-- scripts/r6c/lib/R6cDigestPack.php; never edit by hand (php scripts/r6c/digest-pack.php --check).
-- Run (§5.1, B1 read-only form, pack on stdin):
--   sudo -u <PostgreSQL OS account> env PGOPTIONS='-c default_transaction_read_only=on' \
--     <pg16 bin>/psql -X -v ON_ERROR_STOP=1 --single-transaction -d <application database> -f - < s.pack.sql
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
END
$r6c_context$;
SET LOCAL client_encoding = 'UTF8';
\pset format unaligned
\pset tuples_only on
\pset pager off
SELECT d.line FROM (
-- r6c-digest-body/1 s — OD-R6-2 v20 §5.6, the settings record S (G6-R6C). One read-only SELECT whose single
-- column `line` is canonical text; recorded separately from D-cat. The connection-pooler item of §5.6 is read from
-- the host's configuration, not from SQL, and is therefore not part of this pack. Every name is pg_catalog-qualified.
WITH
  names AS (
    SELECT DISTINCT u.name AS name
    FROM pg_catalog.unnest(ARRAY[
      -- server and session limits, timeouts and session defaults
      'server_version_num', 'max_connections', 'max_locks_per_transaction',
      'statement_timeout', 'lock_timeout', 'idle_session_timeout', 'idle_in_transaction_session_timeout',
      'default_transaction_read_only', 'search_path', 'standard_conforming_strings', 'session_replication_role',
      -- the 16 pinned restore-session settings of rule 250 #11 (scripts/restore-env-contract-collect.sh PINS)
      'TimeZone', 'DateStyle', 'IntervalStyle', 'array_nulls', 'lc_monetary', 'lc_numeric', 'lc_time',
      'extra_float_digits', 'bytea_output', 'xmlbinary', 'xmloption', 'standard_conforming_strings',
      'quote_all_identifiers', 'default_text_search_config', 'timezone_abbreviations', 'transform_null_equals',
      -- encoding, preload libraries, server log format and language (V5-L7)
      'server_encoding', 'shared_preload_libraries', 'log_line_prefix', 'log_error_verbosity', 'lc_messages'
    ]::pg_catalog.text[]) AS u(name)
  )
-- Each value is read with current_setting, except the two parameters the pack itself sets with SET LOCAL (§5.1):
-- for search_path and standard_conforming_strings the session's value before that SET (pg_settings.reset_val).
SELECT pg_catalog.format('setting|%L|%L', n.name,
                         CASE WHEN n.name OPERATOR(pg_catalog.=) ANY (ARRAY['search_path', 'standard_conforming_strings']::pg_catalog.text[])
                              THEN (SELECT g.reset_val FROM pg_catalog.pg_settings AS g WHERE g.name OPERATOR(pg_catalog.=) n.name)
                              ELSE pg_catalog.current_setting(n.name) END) AS line
FROM names AS n
UNION ALL
SELECT pg_catalog.format('database-locale|%L|%L|%L|%L|%L|%L', d.datname, pg_catalog.pg_encoding_to_char(d.encoding),
                         d.datcollate, d.datctype,
                         CASE WHEN d.datlocprovider OPERATOR(pg_catalog.=) 'c' THEN 'libc'
                              WHEN d.datlocprovider OPERATOR(pg_catalog.=) 'i' THEN 'icu' ELSE 'unsupported' END,
                         COALESCE(d.daticulocale, 'none'))
FROM pg_catalog.pg_database AS d
WHERE d.datname OPERATOR(pg_catalog.=) pg_catalog.current_database()
UNION ALL
SELECT pg_catalog.format('database-collation-version|%L', COALESCE(d.datcollversion, 'none'))
FROM pg_catalog.pg_database AS d
WHERE d.datname OPERATOR(pg_catalog.=) pg_catalog.current_database()
) AS d ORDER BY d.line COLLATE pg_catalog."C";
