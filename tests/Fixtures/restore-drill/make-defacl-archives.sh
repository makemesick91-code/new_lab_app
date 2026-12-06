#!/usr/bin/env bash
#
# R6-B6-REOPEN-1 (Pack 67b §6.2; Pack 68k §4.1, §4.3): regenerates the SYNTHETIC custom-format archives for the
# public-schema ownership (SCHEMA) and default-privilege (DEFAULT ACL) grammar. No real data, no real role name.
# Run by hand against a throwaway PostgreSQL 16 cluster you started yourself, whose bootstrap superuser is named
# exactly `fixture_su` (initdb -U fixture_su --auth=trust; listen_addresses=''; a private socket directory); never
# against a shared or production cluster. The existing fixtures (make-archives.sh) are not touched.
#
# Usage: make-defacl-archives.sh <socket dir> <port>
# Writes, next to this script, for each fixture below: <name>.dump; <name>.toc (the listing without its timestamped
# header lines, as make-archives.sh writes it); <name>.data (the data section); <name>.listing (the FULL `pg_restore -l`
# output under TZ=UTC and LC_ALL=C, the bytes whose sha256 the drill records as toc_sha256); <name>.defacl (each DEFAULT
# ACL entry's statement text, printed alone, in the inspection stream's `@@DEFACL <dump id>` sections); then
# defacl-canary.* by the same-length patcher (patch-defacl-canary.py), listing-version.txt, and the SHA256SUMS lines.
#   preshape             public owned by app_runtime; fixture_su's global TABLES (SELECT, INSERT, UPDATE, DELETE) and
#                        SEQUENCES (ALL) default privileges to app_runtime (production's recorded pre-split shape)
#   preshape-in          the same, IN SCHEMA public
#   postshape            public and every object owned by dms_owner; USAGE on public to app_runtime; dms_owner's
#                        IN SCHEMA public defaults to app_runtime (rule 245 #1, post-split)
#   preshape-grantee     preshape, plus app_reader (owns nothing) holding SELECT on one table (D-5: a grant-only role)
#   defacl-fn            preshape's schema owner, plus fixture_su REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC   (R-T9; S-3)
#   defacl-type          ... GRANT USAGE ON TYPES TO app_runtime                                             (R-T9)
#   defacl-schemas       ... GRANT CREATE ON SCHEMAS TO app_runtime                                          (R-T9)
#   defacl-grantopt      ... GRANT SELECT ON TABLES TO app_runtime WITH GRANT OPTION                         (S-1)
#   defacl-public        ... GRANT SELECT ON TABLES TO PUBLIC                                                (S-2)
#   defacl-other-schema  ... IN SCHEMA other GRANT SELECT ON TABLES TO app_runtime                           (R-T2, R-T10)
#   defacl-truncate      ... GRANT SELECT, INSERT, UPDATE, DELETE, TRUNCATE ON TABLES TO app_runtime          (S-4)
#   defacl-canary        preshape, its TABLES DEFAULT ACL definition replaced, at the same length, by a catalog-visible
#                        canary statement that must never run (68f §8.9 part 2 item 8; owner decision 68k Q5)
set -euo pipefail
SOCK="${1:?socket dir}"; PORT="${2:?port}"
SU=fixture_su
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
B=/usr/lib/postgresql/16/bin
q() { "$B/psql" -X -q -v ON_ERROR_STOP=1 -h "$SOCK" -p "$PORT" "$@"; }
[ "$(q -U "$SU" -d postgres -Atc "SELECT rolsuper FROM pg_roles WHERE rolname = current_user")" = t ] \
  || { echo "the cluster's bootstrap superuser must be named ${SU}" >&2; exit 1; }
for r in app_runtime dms_owner app_reader; do
  q -U "$SU" -d postgres -c "DO \$\$ BEGIN CREATE ROLE ${r} LOGIN; EXCEPTION WHEN duplicate_object THEN NULL; END \$\$"
done
schema_sql() { # the synthetic application schema, created by the role that owns it
  cat << 'SQL'
CREATE TABLE migrations (id serial PRIMARY KEY, migration text NOT NULL);
INSERT INTO migrations (migration) VALUES ('synthetic_one'), ('synthetic_two');
CREATE TABLE items (id int PRIMARY KEY, label text NOT NULL);
INSERT INTO items VALUES (1, 'synthetic_a'), (2, 'synthetic_b');
CREATE FUNCTION synthetic_fn() RETURNS int LANGUAGE sql AS $$ SELECT 1 $$;
SQL
}
fresh() { q -U "$SU" -d postgres -c "DROP DATABASE IF EXISTS $1" -c "CREATE DATABASE $1"; }
pre() { # <db> [extra superuser statement]: public owned by the runtime, the schema made by the runtime
  fresh "$1"
  q -U "$SU" -d "$1" -c "ALTER SCHEMA public OWNER TO app_runtime"
  [ -z "${2:-}" ] || q -U "$SU" -d "$1" -c "$2"
  schema_sql | q -U app_runtime -d "$1"
}
dump() { "$B/pg_dump" -h "$SOCK" -p "$PORT" -U "$SU" -d "$1" -Fc -f "$HERE/$2.dump"; }
PRE_TABLES="ALTER DEFAULT PRIVILEGES FOR ROLE ${SU} GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO app_runtime"
PRE_SEQS="ALTER DEFAULT PRIVILEGES FOR ROLE ${SU} GRANT ALL ON SEQUENCES TO app_runtime"

fresh rd_preshape
q -U "$SU" -d rd_preshape -c "ALTER SCHEMA public OWNER TO app_runtime" -c "$PRE_TABLES" -c "$PRE_SEQS"
schema_sql | q -U app_runtime -d rd_preshape
dump rd_preshape preshape

fresh rd_preshape_in
q -U "$SU" -d rd_preshape_in -c "ALTER SCHEMA public OWNER TO app_runtime" \
  -c "ALTER DEFAULT PRIVILEGES FOR ROLE ${SU} IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO app_runtime" \
  -c "ALTER DEFAULT PRIVILEGES FOR ROLE ${SU} IN SCHEMA public GRANT ALL ON SEQUENCES TO app_runtime"
schema_sql | q -U app_runtime -d rd_preshape_in
dump rd_preshape_in preshape-in

fresh rd_postshape
q -U "$SU" -d rd_postshape -c "ALTER SCHEMA public OWNER TO dms_owner" -c "GRANT USAGE ON SCHEMA public TO app_runtime"
q -U dms_owner -d rd_postshape \
  -c "ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO app_runtime" \
  -c "ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT ALL ON SEQUENCES TO app_runtime"
schema_sql | q -U dms_owner -d rd_postshape
dump rd_postshape postshape

fresh rd_preshape_grantee
q -U "$SU" -d rd_preshape_grantee -c "ALTER SCHEMA public OWNER TO app_runtime" -c "$PRE_TABLES" -c "$PRE_SEQS"
schema_sql | q -U app_runtime -d rd_preshape_grantee
q -U app_runtime -d rd_preshape_grantee -c "GRANT SELECT ON items TO app_reader"
dump rd_preshape_grantee preshape-grantee

pre rd_defacl_fn "ALTER DEFAULT PRIVILEGES FOR ROLE ${SU} REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC"
dump rd_defacl_fn defacl-fn
pre rd_defacl_type "ALTER DEFAULT PRIVILEGES FOR ROLE ${SU} GRANT USAGE ON TYPES TO app_runtime"
dump rd_defacl_type defacl-type
pre rd_defacl_schemas "ALTER DEFAULT PRIVILEGES FOR ROLE ${SU} GRANT CREATE ON SCHEMAS TO app_runtime"
dump rd_defacl_schemas defacl-schemas
pre rd_defacl_grantopt "ALTER DEFAULT PRIVILEGES FOR ROLE ${SU} GRANT SELECT ON TABLES TO app_runtime WITH GRANT OPTION"
dump rd_defacl_grantopt defacl-grantopt
pre rd_defacl_public "ALTER DEFAULT PRIVILEGES FOR ROLE ${SU} GRANT SELECT ON TABLES TO PUBLIC"
dump rd_defacl_public defacl-public
fresh rd_defacl_other
q -U "$SU" -d rd_defacl_other -c "ALTER SCHEMA public OWNER TO app_runtime" -c "CREATE SCHEMA other AUTHORIZATION app_runtime" \
  -c "ALTER DEFAULT PRIVILEGES FOR ROLE ${SU} IN SCHEMA other GRANT SELECT ON TABLES TO app_runtime"
schema_sql | q -U app_runtime -d rd_defacl_other
dump rd_defacl_other defacl-other-schema
pre rd_defacl_truncate "ALTER DEFAULT PRIVILEGES FOR ROLE ${SU} GRANT SELECT, INSERT, UPDATE, DELETE, TRUNCATE ON TABLES TO app_runtime"
dump rd_defacl_truncate defacl-truncate

for d in rd_preshape rd_preshape_in rd_postshape rd_preshape_grantee rd_defacl_fn rd_defacl_type rd_defacl_schemas rd_defacl_grantopt rd_defacl_public rd_defacl_other rd_defacl_truncate; do
  q -U "$SU" -d postgres -c "DROP DATABASE $d"
done

# The canary (68k §4.3): the TABLES DEFAULT ACL definition of preshape, replaced in place at the same length.
python3 -I "$HERE/patch-defacl-canary.py" "$HERE/preshape.dump" "$HERE/defacl-canary.dump"

NAMES="preshape preshape-in postshape preshape-grantee defacl-fn defacl-type defacl-schemas defacl-grantopt defacl-public defacl-other-schema defacl-truncate defacl-canary"
export TZ=UTC LC_ALL=C
"$B/pg_restore" --version > "$HERE/listing-version.txt"
for n in $NAMES; do
  f="$HERE/${n}.dump"
  "$B/pg_restore" -l "$f" > "$HERE/${n}.listing"
  grep -v '^; Archive created at ' "$HERE/${n}.listing" | grep -v '^;     dbname: ' > "$HERE/${n}.toc"
  "$B/pg_restore" --section=data --restrict-key=fixture0 -f - "$f" > "$HERE/${n}.data"
  # Each DEFAULT ACL entry's text, printed alone (as the inspection unit prints it, Pack 67b §2.3 "Mechanism").
  : > "$HERE/${n}.defacl"
  grep -E '^[0-9]+; 826 [0-9]+ DEFAULT ACL ' "$HERE/${n}.listing" | while IFS= read -r line; do
    printf '%s\n' "$line" > "$HERE/${n}.one"
    printf '@@DEFACL %s\n' "${line%%;*}" >> "$HERE/${n}.defacl"
    "$B/pg_restore" -L "$HERE/${n}.one" --restrict-key=fixture0 -f - "$f" >> "$HERE/${n}.defacl"
  done
  rm -f -- "$HERE/${n}.one"
done
# Replace (never duplicate) this generator's lines in SHA256SUMS; the other fixtures' lines stay as they are.
tmp="$(mktemp)"
grep -v -E "  ($(printf '%s\n' $NAMES | sed 's/[.-]/\\&/g' | paste -sd'|' -))\.dump$" "$HERE/SHA256SUMS" > "$tmp" || true
for n in $NAMES; do (cd "$HERE" && sha256sum "${n}.dump") >> "$tmp"; done
mv -- "$tmp" "$HERE/SHA256SUMS"
