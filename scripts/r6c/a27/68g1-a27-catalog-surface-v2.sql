-- Pack 68g1 — A27 read-only catalog surface pack, v2 (OD-R6-2 v13 row A27, method (a); DRAFT for its §4.2 item 17).
-- OD-R6-2 v13: 68f-od-r6-2-v13.md, sha256 3cdfbd68ce147831498a02df4a0ff6e83536623cf8406f0d2717b723c80c1d64.
-- v2 (review 68i A27-L4): adds idle_in_transaction_session_timeout, so the run prints exactly six SET lines.
-- Catalog metadata only: object identities, privilege names, predefined-role names and PUBLIC. No table row, no
-- clinical data, no credential, no password, no deployment role name, no OID is read or printed.
-- Equivalent, line for line, to R6-B3c's enumeration (app/Support/Database/RuntimePrivilegeSurface.php::enumerate at
-- 0cfe0e35) for the grantees PUBLIC, pg_read_all_stats and pg_read_all_settings (and any role those two are members
-- of), restricted to the baseline document's domain: the built-in objects of pg_catalog and information_schema, the
-- members of the allowlisted extensions (pg_stat_statements, plpgsql), the schemas pg_catalog and information_schema,
-- languages, tablespaces and parameter ACLs. Output format = tests/Fixtures/r6/pg16-runtime-baseline.txt:
-- kind|object identity|privilege|via role|grantable, escaped as RuntimePrivilegeSurface::escape(), sorted bytewise.
-- Run ONLY through OD-R6-2's B1 read-only form (68g, step R). It changes no catalog and no table and ends with ROLLBACK;
-- the side effects it cannot avoid (statistics, logs, pg_stat_statements text, possible hint-bit WAL) are listed in 68g §0.
\set ON_ERROR_STOP on
\pset pager off
\pset format unaligned
\pset tuples_only on
\pset footer off
BEGIN;
SET TRANSACTION READ ONLY;
SET LOCAL statement_timeout = '120s';
SET LOCAL lock_timeout = '5s';
SET LOCAL idle_in_transaction_session_timeout = '60s';
SET LOCAL search_path = pg_catalog, pg_temp;
SET LOCAL standard_conforming_strings = on;
-- Abort unless the transaction is read-only (the error text names the reason).
-- (current_setting() is not immutable, so the cast is evaluated only for a row the WHERE clause keeps.)
SELECT CAST('A27 ABORT: transaction_read_only=' || pg_catalog.current_setting('transaction_read_only') AS pg_catalog.int4)
 WHERE pg_catalog.current_setting('transaction_read_only') <> 'on';
-- Abort unless this is a PostgreSQL 16 server.
SELECT CAST('A27 ABORT: server_version_num=' || pg_catalog.current_setting('server_version_num') AS pg_catalog.int4)
 WHERE pg_catalog.current_setting('server_version_num')::pg_catalog.int4 / 10000 <> 16;
with
mon as (
    select r.oid from pg_catalog.pg_roles r
    where r.rolname in ('pg_read_all_stats', 'pg_read_all_settings') and r.oid < 16384
),
reach as (
    select r.oid from pg_catalog.pg_roles r
    where exists (select 1 from mon m where pg_catalog.pg_has_role(m.oid, r.oid, 'MEMBER'))
),
grantees as (select 0::pg_catalog.oid as oid union all select oid from reach),
member as (
    select d.classid, d.objid, e.extname::pg_catalog.text as extname, e.extnamespace
    from pg_catalog.pg_depend d join pg_catalog.pg_extension e on e.oid = d.refobjid
    where d.refclassid = 'pg_catalog.pg_extension'::pg_catalog.regclass and d.deptype = 'e'
      and e.extname in ('pg_stat_statements', 'plpgsql')
),
extnsp as (
    select e.extnamespace as oid, pg_catalog.min(e.extname::pg_catalog.text) as extname
    from pg_catalog.pg_extension e
    where e.extname in ('pg_stat_statements', 'plpgsql')
      and e.extnamespace not in ('pg_catalog'::pg_catalog.regnamespace, 'public'::pg_catalog.regnamespace)
    group by 1
),
rel as (
    select c.oid, c.relkind, c.relacl, c.relowner, c.reltoastrelid,
           coalesce('extension:' || m.extname, pg_catalog.quote_ident(n.nspname)) || '.' || pg_catalog.quote_ident(c.relname) as ident
    from pg_catalog.pg_class c join pg_catalog.pg_namespace n on n.oid = c.relnamespace
    left join member m on m.classid = 'pg_catalog.pg_class'::pg_catalog.regclass and m.objid = c.oid and m.extnamespace = c.relnamespace
),
raw as (
    select case r.relkind when 'r' then 'table' when 'p' then 'partitioned table' when 'v' then 'view' when 'm' then 'materialized view'
                          when 'f' then 'foreign table' when 'S' then 'sequence' when 'i' then 'index' when 'I' then 'partitioned index'
                          when 't' then 'toast table' when 'c' then 'composite type' else 'relation' end as kind,
           case when r.relkind = 't' then coalesce((select 'toast of ' || p.ident from rel p where p.reltoastrelid = r.oid), r.ident) else r.ident end as ident,
           a.privilege_type as privilege, a.grantee, a.is_grantable as grantable
    from rel r cross join lateral pg_catalog.aclexplode(coalesce(r.relacl, pg_catalog.acldefault((case when r.relkind = 'S' then 's' else 'r' end)::pg_catalog."char", r.relowner))) a
    where a.grantee in (select oid from grantees)
    union all
    select 'column', r.ident || '.' || pg_catalog.quote_ident(att.attname), a.privilege_type, a.grantee, a.is_grantable
    from pg_catalog.pg_attribute att join rel r on r.oid = att.attrelid
    cross join lateral pg_catalog.aclexplode(att.attacl) a
    where att.attacl is not null and not att.attisdropped and a.grantee in (select oid from grantees)
    union all
    select case p.prokind when 'a' then 'aggregate' when 'p' then 'procedure' when 'w' then 'window function' else 'function' end,
           coalesce('extension:' || m.extname, pg_catalog.quote_ident(n.nspname)) || '.' || pg_catalog.quote_ident(p.proname) || '('
           || coalesce((select pg_catalog.string_agg(pg_catalog.format_type(t.typ, null), ',' order by t.ord)
                        from pg_catalog.unnest(p.proargtypes::pg_catalog.oid[]) with ordinality as t(typ, ord)), '') || ')',
           a.privilege_type, a.grantee, a.is_grantable
    from pg_catalog.pg_proc p join pg_catalog.pg_namespace n on n.oid = p.pronamespace
    left join member m on m.classid = 'pg_catalog.pg_proc'::pg_catalog.regclass and m.objid = p.oid and m.extnamespace = p.pronamespace
    cross join lateral pg_catalog.aclexplode(coalesce(p.proacl, pg_catalog.acldefault('f', p.proowner))) a
    where a.grantee in (select oid from grantees)
    union all
    select 'type', coalesce('extension:' || coalesce(mt.extname, mr.extname), pg_catalog.quote_ident(n.nspname)) || '.' || pg_catalog.quote_ident(t.typname),
           a.privilege_type, a.grantee, a.is_grantable
    from pg_catalog.pg_type t join pg_catalog.pg_namespace n on n.oid = t.typnamespace
    left join member mt on mt.classid = 'pg_catalog.pg_type'::pg_catalog.regclass and mt.objid = t.oid and mt.extnamespace = t.typnamespace
    left join member mr on t.typrelid <> 0 and mr.classid = 'pg_catalog.pg_class'::pg_catalog.regclass and mr.objid = t.typrelid and mr.extnamespace = t.typnamespace
    cross join lateral pg_catalog.aclexplode(coalesce(t.typacl, pg_catalog.acldefault('T', t.typowner))) a
    where not (t.typelem <> 0 and t.typsubscript = 'pg_catalog.array_subscript_handler'::pg_catalog.regproc) and t.typtype <> 'm'
      and a.grantee in (select oid from grantees)
    union all
    select 'schema', coalesce('extension:' || en.extname, pg_catalog.quote_ident(n.nspname)), a.privilege_type, a.grantee, a.is_grantable
    from pg_catalog.pg_namespace n left join extnsp en on en.oid = n.oid
    cross join lateral pg_catalog.aclexplode(coalesce(n.nspacl, pg_catalog.acldefault('n', n.nspowner))) a
    where a.grantee in (select oid from grantees)
    union all
    select 'language', pg_catalog.quote_ident(l.lanname), a.privilege_type, a.grantee, a.is_grantable
    from pg_catalog.pg_language l cross join lateral pg_catalog.aclexplode(coalesce(l.lanacl, pg_catalog.acldefault('l', l.lanowner))) a
    where a.grantee in (select oid from grantees)
    union all
    select 'parameter', pa.parname::pg_catalog.text, a.privilege_type, a.grantee, a.is_grantable
    from pg_catalog.pg_parameter_acl pa cross join lateral pg_catalog.aclexplode(coalesce(pa.paracl, pg_catalog.acldefault('p', 10::pg_catalog.oid))) a
    where a.grantee in (select oid from grantees)
    union all
    select 'tablespace', pg_catalog.quote_ident(s.spcname), a.privilege_type, a.grantee, a.is_grantable
    from pg_catalog.pg_tablespace s cross join lateral pg_catalog.aclexplode(coalesce(s.spcacl, pg_catalog.acldefault('t', s.spcowner))) a
    where a.grantee in (select oid from grantees)
),
scoped as (
    -- The baseline document's domain (RuntimePrivilegeSurface::baselineDocument): no layout kind (none is produced
    -- above), no `public` or extension schema line; and A27's built-in restriction: a schema-qualified object only in
    -- pg_catalog, information_schema or an allowlisted extension, a schema line only for those two schemas.
    select w.kind,
           pg_catalog.regexp_replace(w.ident, '\mpg_(toast_temp|temp|toast)_[0-9]+\M', 'pg_\1_N', 'g') as ident,
           w.privilege,
           case when w.grantee = 0 then 'PUBLIC'
                when w.grantee = 10 then 'BOOTSTRAP_SUPERUSER'
                when w.grantee < 16384 and pg_catalog.starts_with(ro.rolname::pg_catalog.text, 'pg_') then ro.rolname::pg_catalog.text
                else 'OTHER_ROLE' end as via,
           w.grantable
    from raw w left join pg_catalog.pg_roles ro on ro.oid = w.grantee
    where (w.kind = 'schema' and w.ident in ('pg_catalog', 'information_schema'))
       or w.kind in ('language', 'parameter', 'tablespace')
       or (w.kind <> 'schema'
           and (pg_catalog.starts_with(w.ident, 'pg_catalog.') or pg_catalog.starts_with(w.ident, 'information_schema.')
                or pg_catalog.starts_with(w.ident, 'extension:pg_stat_statements.') or pg_catalog.starts_with(w.ident, 'extension:plpgsql.')))
),
lines as (
    -- RuntimePrivilegeSurface::line()/escape(): every byte outside 0x20-0x7E, '|' and '\' as \xHH (upper case).
    select distinct
           (select pg_catalog.string_agg(
                       case when f.v ~ '[^ -~]|[|\\]' then
                           (select pg_catalog.string_agg(
                                       case when b.v between 32 and 126 and b.v not in (92, 124) then pg_catalog.chr(b.v)
                                            else '\x' || pg_catalog.upper(pg_catalog.lpad(pg_catalog.to_hex(b.v), 2, '0')) end,
                                       '' order by b.i)
                            from (select g.i, pg_catalog.get_byte(pg_catalog.convert_to(f.v, 'UTF8'), g.i) as v
                                  from pg_catalog.generate_series(0, pg_catalog.octet_length(pg_catalog.convert_to(f.v, 'UTF8')) - 1) as g(i)) b)
                       else f.v end,
                       '|' order by f.o)
            from pg_catalog.unnest(array[s.kind, s.ident, s.privilege, s.via]) with ordinality as f(v, o))
           || '|' || case when s.grantable then 'YES' else 'NO' end as line
    from scoped s
),
summary as (
    select pg_catalog.count(*) as items,
           pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(
               coalesce(pg_catalog.string_agg(l.line || E'\n', '' order by l.line collate "C"), ''), 'UTF8')), 'hex') as sha256
    from lines l
)
select x.line from (
    select 0 as part, 1 as seq, 'A27|pack|68g1 v2' as line
    union all select 0, 2, 'A27|server_version_num|' || pg_catalog.current_setting('server_version_num')
    union all select 0, 3, 'A27|transaction_read_only|' || pg_catalog.current_setting('transaction_read_only')
    union all select 0, 4, 'A27|session_is_superuser|' || coalesce((select r.rolsuper::pg_catalog.text from pg_catalog.pg_roles r where r.rolname = session_user), 'unknown')
    -- The application database: both public.migrations and this application's public.trx_rme_payments exist.
    union all select 0, 5, 'A27|application_database_marker|'
              || ((select pg_catalog.count(*) from pg_catalog.pg_class c join pg_catalog.pg_namespace n on n.oid = c.relnamespace
                   where n.nspname = 'public' and c.relname in ('migrations', 'trx_rme_payments') and c.relkind = 'r') = 2)::pg_catalog.text
    union all select 0, 6, 'A27|pg_stat_statements|' || coalesce((select e.extversion from pg_catalog.pg_extension e where e.extname = 'pg_stat_statements'), 'absent')
    union all select 0, 7, 'A27|plpgsql|' || coalesce((select e.extversion from pg_catalog.pg_extension e where e.extname = 'plpgsql'), 'absent')
    union all select 0, 8, 'A27|items|' || (select items from summary)
    union all select 0, 9, 'A27|sha256|' || (select sha256 from summary)
    union all select 1, 0, 'A27-BEGIN'
    union all select 2, 0, l.line from lines l
    union all select 3, 0, 'A27-END'
) x
order by x.part, x.seq, x.line collate "C";
ROLLBACK;
