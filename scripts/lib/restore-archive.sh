# shellcheck shell=bash disable=SC2034  # DMS_ARCHIVE_* results are read by the scripts that source this library
#
# R6-B6 isolated restore drill — the STRUCTURED backup format (review findings PR-5, PR-6, PR-8, PR-3).
#
# The drill accepts only a pg_dump 16 CUSTOM-format archive (-Fc). Its table of contents (`pg_restore -l`) is a
# structured list of typed entries with owners; its data section is emitted by pg_restore as framed COPY blocks with
# COPY text escaping (one line per row). Every fact the host needs is read from that structure, never from heuristics
# over plain SQL text:
#   - the TOC must use only entry types the application schema produces (fail closed), only allowed schemas, owners
#     from the signed manifest (D-Q6-a), plain identifiers for tables, no extension outside the allowlist (PR-8);
#   - the expected row count of EVERY table comes from the data section, counted by a strict state machine, and is
#     compared per table with what the restore produced (PR-5), through one canonical digest.
# pg_restore parses the untrusted archive only inside a hardened, network-less unit (dms_archive_inspect).

if [ -n "${DMS_RESTORE_ARCHIVE_LOADED:-}" ]; then
  return 0
fi
DMS_RESTORE_ARCHIVE_LOADED=1

# Entry types the application schema produces (2026-11-25, 238 migrations). Anything else is refused; widening this
# list is a reviewed code change, never configuration.
# Multi-word types come first: they are matched as prefixes of the listing line.
DMS_ARCHIVE_ALLOWED_TYPES=("SEQUENCE OWNED BY" "SEQUENCE SET" "FK CONSTRAINT" "TABLE DATA" ACL COMMENT CONSTRAINT DEFAULT FUNCTION INDEX SEQUENCE TABLE TRIGGER EXTENSION)
# P4P-7: pg_dump types that START with an allowed word are matched by their full name, never read as the shorter
# type: ATTACH types are refused; `DEFAULT ACL` is accepted only in its bounded whole-line form (G-D1, R6-B6-REOPEN-1).
DMS_ARCHIVE_REFUSED_COMPOUND_TYPES=("TABLE ATTACH" "INDEX ATTACH")
# R6-B6-REOPEN-1 (Pack 67b §2.2): at most this many DEFAULT ACL entries (G-D1, R-T14).
DMS_ARCHIVE_MAX_DEFACL_ENTRIES=16
DMS_ARCHIVE_ALLOWED_SCHEMAS="public"
DMS_ARCHIVE_MAX_TOC_LINES=50000
DMS_ARCHIVE_MAX_TABLES=2000
# P4P-2: the inspection unit refuses (never truncates) a TOC or a count list above these sizes.
DMS_ARCHIVE_TOC_MAX_BYTES=8388608
DMS_ARCHIVE_COUNTS_MAX_BYTES=4194304
# R6-B6-REOPEN-1 (Pack 67b §2.3; IF-07, IF-18, IF-32, IF-33): each DEFAULT ACL entry's text is printed alone, at most
# 4096 bytes (refused above, never truncated); the unit handles at most 17 such entries (the validator admits 16, so
# a 17th is still listed and refused there, R-T14); the version line of the pg_restore that made the listing is at most
# 128 bytes. The fixed restrict key of the unit's per-entry calls (as dmsinspect0 for the data section).
DMS_ARCHIVE_DEFACL_TEXT_MAX_BYTES=4096
DMS_ARCHIVE_DEFACL_UNIT_MAX_ENTRIES=17
DMS_ARCHIVE_VERSION_MAX_BYTES=128
DMS_ARCHIVE_DEFACL_RESTRICT_KEY=dmsinspect0
# At most 32 parsed grant tuples, 1-8 GRANT lines per entry (G-6, IF-34).
DMS_ARCHIVE_DEFACL_MAX_TUPLES=32
DMS_ARCHIVE_DEFACL_MAX_GRANTS_PER_ENTRY=8
declare -ga DMS_ARCHIVE_DEFACL_TUPLES=()
DMS_ARCHIVE_PG_RESTORE_VERSION=""
declare -ga DMS_ARCHIVE_DATA_TABLES=()
declare -gA DMS_ARCHIVE_OWNERS=()
# R6-B6-REOPEN-1 (Pack 67b §2.2, IF-03): the accepted G-D1 entries, "<dump id> <owner> <schema -|public> <TABLES|SEQUENCES>",
# in TOC order; and the owner of schema public (G-S1), pg_database_owner when the archive has no SCHEMA entry.
declare -ga DMS_ARCHIVE_DEFACL_ENTRIES=()
DMS_ARCHIVE_SCHEMA_OWNER=pg_database_owner
# P4P-1: the catalog shape the archive creates, "functions:tables:indexes:constraints:fk_constraints:triggers:sequences";
# the guest reports the same shape from the restored catalog, and GO needs them equal.
DMS_ARCHIVE_SHAPE=""
# The extensions the archive creates (space list, sorted), each already checked against the allowlist.
DMS_ARCHIVE_EXTENSIONS=""
_dms_archive_fail() { echo "archive: $*"; return 1; }

# dms_archive_toc_validate <pg_restore -l output> <allowed owner roles (space-separated)> <extension allowlist (space-separated, may be empty)>
#                          [<runtime role> <R6 owner role|none> <DEFAULT_ACL_ONLY roles|none> <GRANT_ONLY roles|none> <manifest contract 2|3>]
# Fills DMS_ARCHIVE_DATA_TABLES (schema.table, TOC order), DMS_ARCHIVE_OWNERS, DMS_ARCHIVE_EXTENSIONS,
# DMS_ARCHIVE_DEFACL_ENTRIES and DMS_ARCHIVE_SCHEMA_OWNER. Returns 1 with the reason.
# R6-B6-REOPEN-1 (Pack 67b §2.2): with the five manifest facts, the validator also accepts at most one whole-line
# `SCHEMA - public <owner>` entry (G-S1) and bounded whole-line `DEFAULT ACL` entries (G-D1); every refusal names its
# R-T case. Called with three arguments (the released callers), it knows no runtime role and no contract-3 list, so it
# refuses every SCHEMA and DEFAULT ACL entry, fail closed, as before the reopening.
dms_archive_toc_validate() {
  local toc="${1:?toc}" owners=" ${2-} " exts=" ${3-} " line n=0 rest type schema tagowner tag owner t catid dumpid
  local runtime="${4-}" r6owner="${5:-none}" defonly=" ${6:-none} " grantonly=" ${7:-none} " contract="${8-2}" w
  local -A tables=() datas=() shape=() extset=() defacl_keys=() dumpids=()
  local schema_lines=0 defacl_lines=0
  DMS_ARCHIVE_DATA_TABLES=()
  DMS_ARCHIVE_OWNERS=()
  DMS_ARCHIVE_SHAPE=""
  DMS_ARCHIVE_EXTENSIONS=""
  DMS_ARCHIVE_DEFACL_ENTRIES=()
  DMS_ARCHIVE_SCHEMA_OWNER=pg_database_owner
  # The manifest facts are checked like any input: a malformed fact refuses, it never widens the grammar. An EMPTY fact
  # is malformed (68mm M-1): it is never read as none.
  if [ "$#" -gt 3 ]; then
    [ "$#" = 8 ] || { _dms_archive_fail "the validator needs all five manifest facts or none"; return 1; }
    _dms_archive_role_value "$5" one || { _dms_archive_fail "the R6 owner role fact is empty or malformed"; return 1; }
    _dms_archive_role_value "$6" list || { _dms_archive_fail "the DEFAULT_ACL_ONLY roles fact is empty or malformed"; return 1; }
    _dms_archive_role_value "$7" list || { _dms_archive_fail "the GRANT_ONLY roles fact is empty or malformed"; return 1; }
    [[ "$runtime" =~ ^[a-z_][a-z0-9_]{0,62}$ ]] && [[ "$owners" == *" ${runtime} "* ]] || { _dms_archive_fail "the runtime role is not one of the manifest roles"; return 1; }
    [ "$r6owner" = none ] || [[ "$owners" == *" ${r6owner} "* ]] || { _dms_archive_fail "the R6 owner role is neither none nor one of the manifest roles"; return 1; }
    case "$contract" in 2 | 3) ;; *) _dms_archive_fail "unsupported manifest contract"; return 1 ;; esac
    for w in $defonly $grantonly; do
      [ "$w" = none ] || [[ "$owners" == *" ${w} "* ]] || { _dms_archive_fail "a DEFAULT_ACL_ONLY or GRANT_ONLY role is not one of the manifest roles"; return 1; }
    done
    [ "$contract" = 3 ] || { [ "$defonly" = " none " ] && [ "$grantonly" = " none " ]; } || { _dms_archive_fail "a contract-2 manifest has no DEFAULT_ACL_ONLY or GRANT_ONLY roles"; return 1; }
  fi
  local fmt_ok=0 ver_ok=0 dumpver_ok=0
  while IFS= read -r line || [ -n "$line" ]; do
    n=$((n + 1))
    [ "$n" -le "$DMS_ARCHIVE_MAX_TOC_LINES" ] || { _dms_archive_fail "the TOC has more than ${DMS_ARCHIVE_MAX_TOC_LINES} lines"; return 1; }
    case "$line" in
      '') continue ;;
      ';     Format: CUSTOM') fmt_ok=1; continue ;;
      ';     Dumped from database version: 16.'*) ver_ok=1; continue ;;
      ';     Dumped by pg_dump version: 16.'*) dumpver_ok=1; continue ;;
      ';'*) [[ "$line" =~ ^[[:print:]]*$ ]] || { _dms_archive_fail "a TOC comment line is not printable"; return 1; }; continue ;;
    esac
    [[ "$line" =~ ^([0-9]{1,9})\;\ ([0-9]{1,10})\ [0-9]{1,10}\ (.+)$ ]] || { _dms_archive_fail "TOC line ${n} is malformed (a name with a control character splits lines)"; return 1; }
    dumpid="${BASH_REMATCH[1]}"
    catid="${BASH_REMATCH[2]}"
    rest="${BASH_REMATCH[3]}"
    # 68mm M-2: pg_restore -L selects entries by dump id, and keeps EVERY entry whose id is listed. pg_dump never
    # repeats an id; an archive that does could pull an excluded entry (a DEFAULT ACL text, an extension's script)
    # back into a restore list through another line carrying the same id. Every id is therefore unique.
    [ -z "${dumpids[$dumpid]:-}" ] || { _dms_archive_fail "TOC line ${n}: dump id ${dumpid} appears twice (an entry would be selected through another line)"; return 1; }
    dumpids[$dumpid]=1
    [[ "$rest" =~ ^[[:print:]]+$ ]] || { _dms_archive_fail "TOC line ${n} is not printable"; return 1; }
    # R6-B6-REOPEN-1: SCHEMA and DEFAULT ACL entries never reach the generic split below (a last-space split would read
    # `public x <role>` as owner <role>, 67b §2.1); each is accepted only in its exact whole-line form.
    case "$rest" in
      SCHEMA*)
        _dms_archive_schema_line || return 1
        schema_lines=$((schema_lines + 1))
        continue ;;
      "DEFAULT ACL"*)
        _dms_archive_defacl_line || return 1
        defacl_lines=$((defacl_lines + 1))
        continue ;;
    esac
    for t in "${DMS_ARCHIVE_REFUSED_COMPOUND_TYPES[@]}"; do
      [ "${rest#"$t "}" = "$rest" ] || { _dms_archive_fail "TOC line ${n} has an entry type outside the allowlist: ${t}"; return 1; }
    done
    type=""
    for t in "${DMS_ARCHIVE_ALLOWED_TYPES[@]}"; do
      if [ "${rest#"$t "}" != "$rest" ]; then type="$t"; break; fi
    done
    [ -n "$type" ] || { _dms_archive_fail "TOC line ${n} has an entry type outside the allowlist: ${rest%% *}"; return 1; }
    rest="${rest#"$type "}"
    schema="${rest%% *}"
    tagowner="${rest#* }"
    [ "$tagowner" != "$rest" ] || { _dms_archive_fail "TOC line ${n} has no tag and owner"; return 1; }
    owner="${tagowner##* }"
    tag="${tagowner% *}"
    [ "$tag" != "$tagowner" ] || { _dms_archive_fail "TOC line ${n} has no owner"; return 1; }
    if [ "$schema" != "-" ] && [[ " ${DMS_ARCHIVE_ALLOWED_SCHEMAS} " != *" ${schema} "* ]]; then
      _dms_archive_fail "TOC line ${n} uses schema '${schema}' outside the allowlist"
      return 1
    fi
    # pg_restore lists an extension, and a comment on it, with an empty owner.
    if [ -z "$owner" ] && { [ "$type" = EXTENSION ] || { [ "$type" = COMMENT ] && [ "${tag#EXTENSION }" != "$tag" ]; }; }; then
      # a comment on an extension only in pg_dump's form (no schema column) and only on an allowlisted extension: the
      # guest drops exactly that form, so no other form may pass (R6-B8 re-review INFO-A)
      if [ "$type" = COMMENT ]; then
        [ "$schema" = "-" ] && [[ "$exts" == *" ${tag#EXTENSION } "* ]] \
          || { _dms_archive_fail "TOC line ${n}: a comment on extension '${tag#EXTENSION }' is not listed the way pg_dump lists one, or the extension is not allowlisted"; return 1; }
      fi
    elif ! [[ "$owner" =~ ^[a-z_][a-z0-9_]{0,62}$ ]]; then
      _dms_archive_fail "TOC line ${n} has an owner that is not a plain role name"
      return 1
    elif [ "$owner" = pg_database_owner ]; then
      # P4P-3: pg_database_owner resolves to whoever owns the TARGET database, so it would bypass D-Q6-a and P5. It is
      # accepted only where PostgreSQL itself puts it: the ACL of, or a comment on, the public schema.
      { { [ "$type" = ACL ] || [ "$type" = COMMENT ]; } && [ "$schema" = "-" ] && [ "$tag" = "SCHEMA public" ]; } \
        || { _dms_archive_fail "TOC line ${n} makes pg_database_owner the owner of a ${type}; only the public schema's ACL or comment may name it (P4P-3)"; return 1; }
    else
      [[ "$owners" == *" ${owner} "* ]] || { _dms_archive_fail "the archive makes '${owner}' an owner and the manifest does not list it (D-Q6-a)"; return 1; }
      [[ "$grantonly" != *" ${owner} "* ]] || { _dms_archive_fail "TOC line ${n}: '${owner}' is a GRANT_ONLY role and owns a ${type} entry (R-T20)"; return 1; }
      [[ "$defonly" != *" ${owner} "* ]] || { _dms_archive_fail "TOC line ${n}: '${owner}' is a DEFAULT_ACL_ONLY role and owns a ${type} entry (R-T15)"; return 1; }
      DMS_ARCHIVE_OWNERS[$owner]=1
    fi
    case "$type" in
      TABLE | "TABLE DATA" | SEQUENCE | "SEQUENCE SET" | "SEQUENCE OWNED BY")
        [[ "$tag" =~ ^[a-z_][a-z0-9_]{0,62}$ ]] || { _dms_archive_fail "TOC line ${n}: ${type} name '${tag}' is not a plain lowercase identifier"; return 1; }
        [ "$schema" != "-" ] || { _dms_archive_fail "TOC line ${n}: ${type} without a schema"; return 1; } ;;
      EXTENSION)
        [[ "$tag" =~ ^[a-z_][a-z0-9_]{0,62}$ ]] && [[ "$exts" == *" ${tag} "* ]] || { _dms_archive_fail "the archive creates extension '${tag}', which is not in the allowlist (PR-8)"; return 1; }
        # Exactly as pg_dump lists an extension (no schema column, no owner): the guest drops only that form before the
        # restore, so any other form would run its SQL (R6-B8 review INFO-4).
        [ "$schema" = "-" ] && [ -z "$owner" ] || { _dms_archive_fail "TOC line ${n}: extension '${tag}' is not listed the way pg_dump lists one (schema -, no owner)"; return 1; }
        extset[$tag]=1 ;;
    esac
    shape[$type]=$(( ${shape[$type]:-0} + 1 ))
    case "$type" in
      TABLE) [ -z "${tables[$schema.$tag]:-}" ] || { _dms_archive_fail "table ${schema}.${tag} appears twice"; return 1; }; tables[$schema.$tag]=1 ;;
      "TABLE DATA")
        [ -z "${datas[$schema.$tag]:-}" ] || { _dms_archive_fail "data for ${schema}.${tag} appears twice"; return 1; }
        datas[$schema.$tag]=1
        DMS_ARCHIVE_DATA_TABLES+=("${schema}.${tag}") ;;
    esac
  done < "$toc"
  [ "$fmt_ok" = 1 ] || { _dms_archive_fail "not a custom-format archive"; return 1; }
  [ "$ver_ok" = 1 ] && [ "$dumpver_ok" = 1 ] || { _dms_archive_fail "not dumped by pg_dump 16 from PostgreSQL 16"; return 1; }
  [ "${#tables[@]}" -ge 1 ] && [ "${#tables[@]}" -le "$DMS_ARCHIVE_MAX_TABLES" ] || { _dms_archive_fail "the archive has ${#tables[@]} tables"; return 1; }
  for t in "${!tables[@]}"; do [ -n "${datas[$t]:-}" ] || { _dms_archive_fail "table ${t} has no data entry"; return 1; }; done
  for t in "${!datas[@]}"; do [ -n "${tables[$t]:-}" ] || { _dms_archive_fail "data entry ${t} has no table"; return 1; }; done
  DMS_ARCHIVE_EXTENSIONS="$(for t in "${!extset[@]}"; do printf '%s\n' "$t"; done | LC_ALL=C sort | paste -sd' ' -)"
  DMS_ARCHIVE_SHAPE="${shape[FUNCTION]:-0}:${shape[TABLE]:-0}:${shape[INDEX]:-0}:${shape[CONSTRAINT]:-0}:${shape["FK CONSTRAINT"]:-0}:${shape[TRIGGER]:-0}:${shape[SEQUENCE]:-0}"
  return 0
}

# _dms_archive_role_value <value> <one|list> — a manifest fact passed to this library: the word none, or one plain role
# name (one), or plain role names separated by single spaces (list). Empty, padded or glob-like values are refused, so
# no fact is ever silently read as none and no word can expand as a glob (68mm M-1, L-4).
_dms_archive_role_value() {
  case "$2" in
    one) [ "$1" = none ] || [[ "$1" =~ ^[a-z_][a-z0-9_]{0,62}$ ]] ;;
    list) [ "$1" = none ] || [[ "$1" =~ ^[a-z_][a-z0-9_]{0,62}(\ [a-z_][a-z0-9_]{0,62})*$ ]] ;;
    *) return 1 ;;
  esac
}

# _dms_archive_schema_line — G-S1 (Pack 67b §2.2), called by dms_archive_toc_validate with its locals in scope
# ($line, $n, $catid, $rest, $owners, $runtime, $r6owner, $defonly, $grantonly, $schema_lines).
_dms_archive_schema_line() {
  local col tail o
  [[ "$rest" =~ ^SCHEMA\ ([^ ]+)\ (.*)$ ]] || { _dms_archive_fail "TOC line ${n}: a SCHEMA entry outside the form 'SCHEMA - public <owner>' (R-T4)"; return 1; }
  col="${BASH_REMATCH[1]}"
  tail="${BASH_REMATCH[2]}"
  [ "$col" = "-" ] || { _dms_archive_fail "TOC line ${n}: a SCHEMA entry with schema column '${col}', not '-' (R-T3)"; return 1; }
  [ "${tail%% *}" = public ] || { _dms_archive_fail "TOC line ${n}: a SCHEMA entry for a schema other than public: only public is allowed (R-T2)"; return 1; }
  o="${tail#public }"
  [ "$o" != "$tail" ] && [[ "$o" != *" "* ]] || { _dms_archive_fail "TOC line ${n}: the SCHEMA tag is not exactly 'public' (a space or newline in a name; R-T4)"; return 1; }
  [[ "$o" =~ ^[a-z_][a-z0-9_]{0,62}$ ]] || { _dms_archive_fail "TOC line ${n}: the SCHEMA owner is not a plain lowercase role name (R-T19)"; return 1; }
  [ "$catid" = 2615 ] || { _dms_archive_fail "TOC line ${n}: a SCHEMA entry with catalog id ${catid}, not pg_namespace 2615 (R-T18)"; return 1; }
  [[ "$line" =~ ^[0-9]{1,9}\;\ 2615\ [0-9]{1,10}\ SCHEMA\ -\ public\ ([a-z_][a-z0-9_]{0,62})$ ]] || { _dms_archive_fail "TOC line ${n}: a SCHEMA entry outside the whole-line form (R-T4)"; return 1; }
  [ "$schema_lines" = 0 ] || { _dms_archive_fail "TOC line ${n}: a second SCHEMA public entry (R-T1)"; return 1; }
  [ "$o" != pg_database_owner ] || { _dms_archive_fail "TOC line ${n}: SCHEMA public owned by pg_database_owner, which pg_dump never writes (R-T5, P4P-3)"; return 1; }
  [[ "$owners" == *" ${o} "* ]] || { _dms_archive_fail "the archive makes '${o}' the owner of schema public and the manifest does not list it (R-T6, D-Q6-a)"; return 1; }
  [[ "$grantonly" != *" ${o} "* ]] || { _dms_archive_fail "TOC line ${n}: '${o}' is a GRANT_ONLY role and owns schema public (R-T20)"; return 1; }
  [[ "$defonly" != *" ${o} "* ]] || { _dms_archive_fail "TOC line ${n}: '${o}' is a DEFAULT_ACL_ONLY role and owns schema public (R-T7)"; return 1; }
  # Rule 245 #1: before R6 the runtime owns public; after R6 the R6 owner role does.
  if [ "$r6owner" = none ]; then
    [ -n "$runtime" ] && [ "$o" = "$runtime" ] || { _dms_archive_fail "TOC line ${n}: schema public must be owned by the runtime role before R6 (R-T8)"; return 1; }
  else
    [ "$o" = "$r6owner" ] || { _dms_archive_fail "TOC line ${n}: schema public must be owned by the R6 owner role after R6 (R-T8, P5)"; return 1; }
  fi
  DMS_ARCHIVE_OWNERS[$o]=1
  DMS_ARCHIVE_SCHEMA_OWNER="$o"
}

# _dms_archive_defacl_line — G-D1 (Pack 67b §2.2), with dms_archive_toc_validate's locals in scope ($dumpid, $defacl_keys,
# $defacl_lines, $contract as well). The grantees and privileges are not in the listing line: dms_archive_defacl_parse
# reads them from the entry's own text.
_dms_archive_defacl_line() {
  local col objtype o
  [[ "$rest" =~ ^DEFAULT\ ACL\ ([^ ]+)\ DEFAULT\ PRIVILEGES\ FOR\ ([^ ]+)\ (.*)$ ]] || { _dms_archive_fail "TOC line ${n}: a DEFAULT ACL entry whose tag is not 'DEFAULT PRIVILEGES FOR <type>' (R-T11)"; return 1; }
  col="${BASH_REMATCH[1]}"
  objtype="${BASH_REMATCH[2]}"
  o="${BASH_REMATCH[3]}"
  case "$objtype" in
    TABLES | SEQUENCES) ;;
    FUNCTIONS | TYPES | SCHEMAS) _dms_archive_fail "TOC line ${n}: default privileges for ${objtype}; only TABLES and SEQUENCES are allowed (R-T9)"; return 1 ;;
    *) _dms_archive_fail "TOC line ${n}: a DEFAULT ACL tag other than exactly 'DEFAULT PRIVILEGES FOR TABLES' or '... SEQUENCES' (R-T11)"; return 1 ;;
  esac
  [ "$col" = "-" ] || [ "$col" = public ] || { _dms_archive_fail "TOC line ${n}: default privileges in a schema other than public (R-T10)"; return 1; }
  [[ "$o" != *" "* ]] || { _dms_archive_fail "TOC line ${n}: the DEFAULT ACL tag is not exact (a space or newline in a name; R-T11)"; return 1; }
  [[ "$o" =~ ^[a-z_][a-z0-9_]{0,62}$ ]] || { _dms_archive_fail "TOC line ${n}: the DEFAULT ACL owner is not a plain lowercase role name (R-T19)"; return 1; }
  [ "$catid" = 826 ] || { _dms_archive_fail "TOC line ${n}: a DEFAULT ACL entry with catalog id ${catid}, not pg_default_acl 826 (R-T18)"; return 1; }
  [[ "$line" =~ ^[0-9]{1,9}\;\ 826\ [0-9]{1,10}\ DEFAULT\ ACL\ (-|public)\ DEFAULT\ PRIVILEGES\ FOR\ (TABLES|SEQUENCES)\ ([a-z_][a-z0-9_]{0,62})$ ]] || { _dms_archive_fail "TOC line ${n}: a DEFAULT ACL entry outside the whole-line form (R-T11)"; return 1; }
  [ "$contract" = 3 ] || { _dms_archive_fail "TOC line ${n}: a DEFAULT ACL entry, and the manifest is not contract 3 (R-T16)"; return 1; }
  [ "$o" != pg_database_owner ] || { _dms_archive_fail "TOC line ${n}: a DEFAULT ACL entry owned by pg_database_owner (R-T12, P4P-3)"; return 1; }
  [[ "$owners" == *" ${o} "* ]] || { _dms_archive_fail "the archive makes '${o}' the owner of default privileges and the manifest does not list it (R-T12, D-Q6-a)"; return 1; }
  [[ "$grantonly" != *" ${o} "* ]] || { _dms_archive_fail "TOC line ${n}: '${o}' is a GRANT_ONLY role and owns a DEFAULT ACL entry (R-T20)"; return 1; }
  [ "$r6owner" = none ] || [ "$o" != "$runtime" ] || { _dms_archive_fail "TOC line ${n}: the runtime role owns default privileges after R6 (R-T17, P5)"; return 1; }
  [ -z "${defacl_keys["${o}:${col}:${objtype}"]:-}" ] || { _dms_archive_fail "TOC line ${n}: a second DEFAULT ACL entry for the same owner, schema and type (R-T13)"; return 1; }
  defacl_keys["${o}:${col}:${objtype}"]=1
  [ "$defacl_lines" -lt "$DMS_ARCHIVE_MAX_DEFACL_ENTRIES" ] || { _dms_archive_fail "the archive has more than ${DMS_ARCHIVE_MAX_DEFACL_ENTRIES} DEFAULT ACL entries (R-T14)"; return 1; }
  DMS_ARCHIVE_OWNERS[$o]=1
  DMS_ARCHIVE_DEFACL_ENTRIES+=("${dumpid} ${o} ${col} ${objtype}")
}

# dms_archive_owner_set_result <manifest roles> <GRANT_ONLY roles|none>
# After dms_archive_toc_validate (Pack 67b §2.4, §4.4; IF-04): the TOC owner set (the keys of DMS_ARCHIVE_OWNERS) against
# the manifest's OWNING roles (ROLES minus GRANT_ONLY_ROLES). Prints toc_owners=equal|subset, toc_owners_sha256 (sha256
# of the owner names, C-sorted and newline-JOINED, no newline after the last, as Pack 67b §4.4 words it (68mm L-7):
# binds the set without naming it) and
# toc_owners_missing=<number of owning roles that own nothing>. A superset is never a result: the validator refuses an
# owner outside ROLES (D-Q6-a) or in GRANT_ONLY_ROLES (R-T20) first, so one here is refused as an internal error.
dms_archive_owner_set_result() {
  _dms_archive_role_value "${2-}" list || { _dms_archive_fail "the GRANT_ONLY roles fact is empty or malformed"; return 1; }
  local grantonly=" ${2} " r missing=0 sha
  local -A owning=()
  for r in ${1:?roles}; do [[ "$grantonly" == *" ${r} "* ]] || owning[$r]=1; done
  for r in "${!DMS_ARCHIVE_OWNERS[@]}"; do
    [ -n "${owning[$r]:-}" ] || { _dms_archive_fail "the TOC owner set is not a subset of the owning roles (never reached after validation)"; return 1; }
  done
  for r in "${!owning[@]}"; do [ -n "${DMS_ARCHIVE_OWNERS[$r]:-}" ] || missing=$((missing + 1)); done
  [ "${#DMS_ARCHIVE_OWNERS[@]}" -ge 1 ] || { _dms_archive_fail "the TOC has no owner"; return 1; }
  sha="$(printf '%s' "$(for r in "${!DMS_ARCHIVE_OWNERS[@]}"; do printf '%s\n' "$r"; done | LC_ALL=C sort)" | sha256sum | cut -d' ' -f1)"
  if [ "$missing" = 0 ]; then echo "toc_owners=equal"; else echo "toc_owners=subset"; fi
  echo "toc_owners_sha256=${sha}"
  echo "toc_owners_missing=${missing}"
}

# dms_archive_verify_copy <staged copy> <expected sha256>
# P4V-2: the drill's integrity check for the STRUCTURED format: the staged copy's digest equals the trusted one and the
# copy starts with the custom-format magic "PGDMP" (pg_restore -l validates the rest of the header in the sandbox).
# A plain-SQL dump, or anything else, is refused here, before any parser sees it.
dms_archive_verify_copy() {
  local staged="${1:-}" expected="${2:-}" actual magic
  [[ "$expected" =~ ^[0-9a-f]{64}$ ]] || { _dms_archive_fail "the expected digest is not a SHA-256 hex digest"; return 1; }
  actual="$(sha256sum < "$staged" | cut -d' ' -f1)"
  [ "$actual" = "$expected" ] || { _dms_archive_fail "DIGEST MISMATCH: the backup is ${actual}, the trusted evidence says ${expected}; the backup changed after it was written"; return 1; }
  magic="$(head -c 5 -- "$staged")"
  [ "$magic" = PGDMP ] || { _dms_archive_fail "the backup matches its digest but is not a pg_dump custom-format archive (no PGDMP header); a custom-format archive is required (PR-6)"; return 1; }
  echo "RESTORE_INTEGRITY=VERIFIED sha256=${actual} format=custom"
}

# dms_archive_count_program
# The awk program that validates and counts `pg_restore --section=data -f -` output (run inside the inspection unit).
# Outside COPY blocks only pg_restore's own framing is accepted; inside a block every line up to `\.` is a row and must
# have exactly as many tab-separated fields as the COPY column list. Prints "schema.table<TAB>rows" per block, or
# "ERROR <reason>" and exits 1.
dms_archive_count_program() {
  cat << 'AWK'
BEGIN { inblk = 0; started = 0; ended = 0; n = 0; failed = 0; total = 0 }
function fail(why) { print "ERROR " why; failed = 1; exit 1 }
# P4P-4: count the columns of a COPY column list outside double quotes ("a, b", "total(idr)" and "x""y" are one each).
function ncols(s,    i, ch, q, k) {
  q = 0; k = 1
  for (i = 1; i <= length(s); i++) { ch = substr(s, i, 1); if (ch == "\"") q = !q; else if (ch == "," && !q) k++ }
  return q ? -1 : k
}
inblk {
  if ($0 == "\\.") { print tbl "\t" rows; inblk = 0; next }
  # A row of one empty text value is an empty line: one field, not zero (P4P-4).
  nf = ($0 == "") ? 1 : split($0, f, "\t")
  if (nf != cols) fail("row field count differs from the COPY column list in " tbl)
  rows++; total += length($0) + 1; next
}
{
  n++
  if (!started) {
    if ($0 == "" || $0 ~ /^--/) next
    if ($0 ~ /^\\restrict [A-Za-z0-9]+$/) { started = 1; next }
    fail("data stream does not open with \\restrict")
  }
  if (ended) { if ($0 == "") next; fail("content after \\unrestrict") }
  if ($0 ~ /^\\unrestrict [A-Za-z0-9]+$/) { ended = 1; next }
  if ($0 == "" || $0 ~ /^--/) next
  if ($0 ~ /^SET [a-z_]+ = [^;]*;$/) next
  if ($0 ~ /^SELECT pg_catalog\.set_config\('search_path', '', false\);$/) next
  if ($0 ~ /^SELECT pg_catalog\.setval\('[a-z0-9_.]+', [0-9]+, (true|false)\);$/) next
  if (match($0, /^COPY [a-z_][a-z0-9_]*\.[a-z_][a-z0-9_]* \(.+\) FROM stdin;$/)) {
    tbl = $2; c = $0; sub(/^COPY [^ ]+ \(/, "", c); sub(/\) FROM stdin;$/, "", c)
    cols = ncols(c); if (cols < 1) fail("unbalanced quotes in the COPY column list of " tbl)
    rows = 0; inblk = 1; next
  }
  fail("unexpected line in the data section")
}
END {
  if (failed) exit 1
  if (inblk) fail("unterminated COPY block in " tbl)
  if (!ended) fail("data stream does not close with \\unrestrict")
  # Phase 3: the UNCOMPRESSED size of every row, for the working-space limit (written only when asked for).
  if (bytes_out != "") print total > bytes_out
}
AWK
}

# dms_archive_counts_check <counts file>
# Host side: the counts must list exactly DMS_ARCHIVE_DATA_TABLES, in TOC order, with plain integer counts.
dms_archive_counts_check() {
  local file="${1:?counts}" i=0 name count
  while IFS=$'\t' read -r name count; do
    [ "$i" -lt "${#DMS_ARCHIVE_DATA_TABLES[@]}" ] || { _dms_archive_fail "more data blocks than TABLE DATA entries"; return 1; }
    [ "$name" = "${DMS_ARCHIVE_DATA_TABLES[$i]}" ] || { _dms_archive_fail "data block ${i} is ${name}, the TOC says ${DMS_ARCHIVE_DATA_TABLES[$i]}"; return 1; }
    [[ "$count" =~ ^[0-9]{1,12}$ ]] || { _dms_archive_fail "data block ${name} has no valid row count"; return 1; }
    i=$((i + 1))
  done < "$file"
  [ "$i" = "${#DMS_ARCHIVE_DATA_TABLES[@]}" ] || { _dms_archive_fail "${#DMS_ARCHIVE_DATA_TABLES[@]} TABLE DATA entries but ${i} data blocks"; return 1; }
}

# dms_archive_digest <counts file>
# The canonical per-table digest: sha256 of "schema<TAB>table<TAB>rows\n" lines in C byte order. The sandbox computes
# the same digest from the restored tables (scripts/restore-drill-sandbox-inner.sh), so ONE value compares every table.
dms_archive_digest() {
  awk -F'\t' '{ split($1, p, "."); printf "%s\t%s\t%s\n", p[1], p[2], $2 }' "${1:?counts}" | LC_ALL=C sort | sha256sum | cut -d' ' -f1
}

# The archive limit for the inspection (the D6 working space admits at most ~96 MiB of compressed archive).
DMS_ARCHIVE_INSPECT_MAX_BYTES=$((128 * 1024 * 1024))

# dms_archive_inspect_script — the fixed script the inspection unit runs. The archive is bound read-only at
# /opt/dmsinspect/archive.dump (development user unit), or arrives on stdin and is copied, bounded, onto the unit's
# own tmpfs (the supervisor's system unit). LC_ALL=C: awk counts BYTES, not characters (R6A-8).
dms_archive_inspect_script() {
  cat << 'SCRIPT'
set -o pipefail
export LC_ALL=C
# R6-B6-REOPEN-1 (Pack 67b §4.2, C-12): the listing's "; Archive created at" line is printed in the reader's zone; the
# TOC listing hash is reproducible only under a pinned zone and locale.
export TZ=UTC
A=/opt/dmsinspect/archive.dump
if [ ! -f "$A" ]; then
  A=/srv/archive.dump
  /usr/bin/head -c $((ARCHIVE_MAX + 1)) > "$A" || { echo "INSPECT archive_read_failed"; exit 1; }
  [ "$(/usr/bin/wc -c < "$A")" -le "$ARCHIVE_MAX" ] || { echo "INSPECT archive_too_large"; exit 1; }
fi
"$B/pg_restore" -l "$A" > /srv/toc.txt 2> /dev/null || { echo "INSPECT pg_restore_list_failed"; exit 1; }
"$B/pg_restore" --section=data --restrict-key=dmsinspect0 -f - "$A" 2> /dev/null | "$AWK" -v bytes_out=/srv/bytes.txt -f /opt/dmsinspect/count.awk > /srv/counts.txt || { echo "INSPECT data_invalid"; exit 1; }
t=$(/usr/bin/wc -c < /srv/toc.txt) && c=$(/usr/bin/wc -c < /srv/counts.txt) || { echo "INSPECT size_unknown"; exit 1; }
[ "$t" -le "$TOC_MAX" ] || { echo "INSPECT toc_too_large"; exit 1; }
[ "$c" -le "$COUNTS_MAX" ] || { echo "INSPECT counts_too_large"; exit 1; }
# R6-B6-REOPEN-1 (Pack 67b §2.3): the text of every DEFAULT ACL entry, printed alone by its own pg_restore -L call, so
# that the association of a text with its entry comes from the call, never from a "-- Name:" header inside the text.
# Bounded: at most DEFACL_ENTRIES_MAX entries and DEFACL_MAX bytes each, read through head -c DEFACL_MAX+1 (IF-07) and
# refused (never truncated) above, as defacl_too_large, before the pipeline's status is looked at (a text head stopped reading
# ends pg_restore with SIGPIPE). Bash builtins only, and no dollar-brace expansion anywhere in this script: systemd-run
# expands that form itself, in the command it is given, before bash sees it.
ids=""
k=0
while IFS= read -r l; do
  [[ "$l" =~ ^[0-9]{1,9}\;\ 826\ [0-9]{1,10}\ DEFAULT\ ACL\  ]] || continue
  IFS=';' read -r i rest <<< "$l"
  k=$((k + 1))
  [ "$k" -le "$DEFACL_ENTRIES_MAX" ] || { echo "INSPECT defacl_too_many"; exit 1; }
  printf '%s\n' "$l" > /srv/defacl.list
  "$B/pg_restore" -L /srv/defacl.list --restrict-key=dmsinspect0 -f - "$A" 2> /dev/null | /usr/bin/head -c $((DEFACL_MAX + 1)) > "/srv/defacl.$i"
  rc=$?
  [ "$(/usr/bin/wc -c < "/srv/defacl.$i")" -le "$DEFACL_MAX" ] || { echo "INSPECT defacl_too_large"; exit 1; }
  [ "$rc" = 0 ] || { echo "INSPECT defacl_failed"; exit 1; }
  ids="$ids $i"
done < /srv/toc.txt
# The version of the pg_restore that produced the listing (Pack 67b §4.4; owner decision 68k Q7: taken from this unit).
# Refused, never shortened, above VERSION_MAX (68mm L-5).
"$B/pg_restore" --version 2> /dev/null | /usr/bin/head -c $((VERSION_MAX + 1)) > /srv/version.txt
rc=$?
[ "$(/usr/bin/wc -c < /srv/version.txt)" -le "$VERSION_MAX" ] || { echo "INSPECT version_too_large"; exit 1; }
[ "$rc" = 0 ] || { echo "INSPECT version_unknown"; exit 1; }
echo "INSPECT ok"
printf "@@TOC\n"; /usr/bin/head -c "$TOC_MAX" /srv/toc.txt
printf "@@COUNTS\n"; /usr/bin/head -c "$COUNTS_MAX" /srv/counts.txt
printf "@@BYTES\n"; /usr/bin/head -c 32 /srv/bytes.txt
for i in $ids; do printf "@@DEFACL %s\n" "$i"; /usr/bin/head -c "$DEFACL_MAX" "/srv/defacl.$i"; done
printf "@@VERSION\n"; /usr/bin/head -c "$VERSION_MAX" /srv/version.txt
printf "@@END\n"
SCRIPT
}

# dms_archive_inspect_properties <user|system> <pg bindir> <awk binary> <count program file> [<archive file>]
# The hardened unit (P4V-3): no network, read-only system, /etc, /mnt, /media and the cgroup tree hidden, a private
# /dev/shm, every writable mount a capped noexec tmpfs, nothing but the PostgreSQL binaries, bash, awk, head and wc
# executable, 512 MiB, 300 s. user: the caller's per-user manager (development installs), PrivateUsers explicit
# (R6A I3), the archive bound read-only. system: the root supervisor's DynamicUser unit (drill hosts): no user
# namespace is needed (R6A-3), the archive comes on stdin.
dms_archive_inspect_properties() {
  local mode="${1:?mode}" bindir="${2:?bindir}" awk_bin="${3:?awk}" count="${4:?count program}" archive="${5:-}" binds
  binds="${count}:/opt/dmsinspect/count.awk"
  case "$mode" in
    user) [ -n "$archive" ] || return 1; binds="${archive}:/opt/dmsinspect/archive.dump ${binds}"; printf '%s\n' -p PrivateUsers=yes ;;
    system) printf '%s\n' -p DynamicUser=yes ;;
    *) return 1 ;;
  esac
  printf '%s\n' -p Type=oneshot -p TimeoutStartSec=300 -p MemoryMax=512M -p MemorySwapMax=0 -p TasksMax=16 -p LimitCORE=0 -p CoredumpFilter=0 \
    -p NoNewPrivileges=yes -p ProtectSystem=strict -p ProtectHome=yes -p PrivateTmp=yes -p PrivateDevices=yes -p PrivateIPC=yes \
    -p PrivateNetwork=yes -p RestrictAddressFamilies=AF_UNIX -p ProtectControlGroups=yes -p "InaccessiblePaths=/sys/fs/cgroup" \
    -p ProtectKernelTunables=yes -p ProtectKernelModules=yes -p ProtectKernelLogs=yes -p ProtectClock=yes -p ProtectHostname=yes \
    -p LockPersonality=yes -p RestrictRealtime=yes -p RestrictSUIDSGID=yes -p "CapabilityBoundingSet=" \
    -p "TemporaryFileSystem=/run:ro" -p "TemporaryFileSystem=/var:ro" -p "TemporaryFileSystem=/opt:ro" -p "TemporaryFileSystem=/etc:ro" \
    -p "TemporaryFileSystem=/mnt:ro" -p "TemporaryFileSystem=/media:ro" -p "TemporaryFileSystem=/dev/shm:size=1M,mode=1777,noexec,nosuid,nodev" \
    -p "TemporaryFileSystem=/srv:size=192M,mode=1777,noexec,nosuid,nodev" \
    -p "ReadOnlyPaths=/tmp /var/tmp" -p "BindReadOnlyPaths=${binds}" \
    -p RestrictNamespaces=yes -p MemoryDenyWriteExecute=yes -p SystemCallArchitectures=native -p SystemCallFilter=@system-service \
    -p "SystemCallFilter=~@privileged @resources @mount memfd_create io_uring_setup io_uring_enter io_uring_register @keyring" \
    -p "NoExecPaths=/ /tmp /var/tmp" -p "ExecPaths=${bindir} -${bindir%/bin}/lib -/usr/lib/x86_64-linux-gnu -/usr/lib64 /usr/bin/bash ${awk_bin} /usr/bin/head /usr/bin/wc" \
    "--setenv=B=${bindir}" "--setenv=AWK=${awk_bin}" "--setenv=TOC_MAX=${DMS_ARCHIVE_TOC_MAX_BYTES}" "--setenv=COUNTS_MAX=${DMS_ARCHIVE_COUNTS_MAX_BYTES}" \
    "--setenv=ARCHIVE_MAX=${DMS_ARCHIVE_INSPECT_MAX_BYTES}" "--setenv=DEFACL_MAX=${DMS_ARCHIVE_DEFACL_TEXT_MAX_BYTES}" \
    "--setenv=DEFACL_ENTRIES_MAX=${DMS_ARCHIVE_DEFACL_UNIT_MAX_ENTRIES}" "--setenv=VERSION_MAX=${DMS_ARCHIVE_VERSION_MAX_BYTES}"
}

# dms_archive_awk_binary — /etc is hidden inside the unit, so the alternatives symlink behind /usr/bin/awk is
# resolved here (P4V-9).
dms_archive_awk_binary() {
  local awk_bin
  awk_bin="$(readlink -f /usr/bin/awk)"
  [[ "$awk_bin" =~ ^/usr/bin/[a-z]+$ ]] && [ -x "$awk_bin" ] || return 1
  printf '%s\n' "$awk_bin"
}

# dms_archive_inspect <archive> <out dir> <pg bindir> <unit name dmsinspect-<12 hex>> [<supervisor command>]
# Runs pg_restore over the untrusted archive inside the hardened unit and writes <out>/toc.txt, counts.txt and
# bytes.txt (the uncompressed size of all rows). With a supervisor command (a root-owned install on a drill host),
# the archive is streamed through `sudo -n <supervisor> inspect <unit>` into a system unit under DynamicUser; without
# one (a development install), a unit of the caller's per-user manager binds the archive read-only. The caller names
# the unit so that it can stop it on an interrupt (P4V-10). A TOC or a count list above its limit is REFUSED, never
# truncated (P4P-2), and the stream must end with its end marker.
dms_archive_inspect() {
  local archive="${1:?archive}" out="${2:?out}" bindir="${3:?bindir}" unit="${4:-}" sup="${5:-}" awk_bin raw_size
  [[ "$unit" =~ ^dmsinspect-[0-9a-f]{12}$ ]] || { _dms_archive_fail "the inspection unit name is invalid"; return 1; }
  local cap
  cap="$(dms_archive_inspect_stream_cap)"
  local -a st
  if [ -n "$sup" ]; then
    sudo -n -- "$sup" inspect "$unit" < "$archive" 2> /dev/null | head -c "$((cap + 1))" > "${out}/inspect.raw"
    st=("${PIPESTATUS[@]}")
  else
    awk_bin="$(dms_archive_awk_binary)" || { _dms_archive_fail "no awk binary under /usr/bin"; return 1; }
    dms_archive_count_program > "${out}/count.awk"
    local -a props
    mapfile -t props < <(dms_archive_inspect_properties user "$bindir" "$awk_bin" "${out}/count.awk" "$archive")
    systemd-run --user --wait --pipe --collect --quiet --unit="$unit" "${props[@]}" \
      -- /usr/bin/bash -c "$(dms_archive_inspect_script)" < /dev/null 2> /dev/null | head -c "$((cap + 1))" > "${out}/inspect.raw"
    st=("${PIPESTATUS[@]}")
    rm -f -- "${out}/count.awk"
  fi
  if [ ! -s "${out}/inspect.raw" ]; then
    rm -f -- "${out}/inspect.raw"
    _dms_archive_fail "the sandboxed inspection produced no output: the inspection unit did not start (exit ${st[0]})"
    return 1
  fi
  [ "${st[0]}" = 0 ] && [ "$(head -n 1 "${out}/inspect.raw")" = "INSPECT ok" ] || { _dms_archive_fail "the sandboxed inspection failed ($(head -n 1 "${out}/inspect.raw" | tr -cd 'A-Za-z0-9 _' | head -c 60))"; rm -f -- "${out}/inspect.raw"; return 1; }
  raw_size="$(stat -c %s -- "${out}/inspect.raw")"
  # P4P-2: never act on a cut stream: it must fit and end with the end marker.
  [ "$raw_size" -le "$cap" ] && [ "$(tail -n 1 "${out}/inspect.raw")" = "@@END" ] || { _dms_archive_fail "the inspection output is incomplete or too large; nothing is decided from a truncated TOC"; rm -f -- "${out}/inspect.raw"; return 1; }
  dms_archive_inspect_split "${out}/inspect.raw" "$out" || { rm -f -- "${out}/inspect.raw"; return 1; }
  rm -f -- "${out}/inspect.raw"
}

# dms_archive_inspect_stream_cap — the inspection stream's byte limit: the TOC and count limits, the bytes line and the
# markers (4096, as released), plus 17 DEFAULT ACL texts with their markers and the version line (R6-B6-REOPEN-1).
dms_archive_inspect_stream_cap() {
  echo $((DMS_ARCHIVE_TOC_MAX_BYTES + DMS_ARCHIVE_COUNTS_MAX_BYTES + 4096 + DMS_ARCHIVE_DEFACL_UNIT_MAX_ENTRIES * (DMS_ARCHIVE_DEFACL_TEXT_MAX_BYTES + 32) + DMS_ARCHIVE_VERSION_MAX_BYTES + 32))
}

# dms_archive_inspect_split <inspect.raw> <out dir>
# Splits the unit's stream into toc.txt, counts.txt, bytes.txt, one defacl.<dump id> per @@DEFACL section and
# version.txt. Strict (R6-B6-REOPEN-1): the first line is "INSPECT ok"; @@TOC, @@COUNTS, @@BYTES, @@VERSION and @@END
# each appear exactly once and in this order, with @@DEFACL sections only between @@BYTES and @@VERSION, each dump id
# once; @@END is the last line. A marker line anywhere else, for example forged inside an entry's text, refuses the
# whole stream (the real markers always follow it, so a forged one is always out of order or repeated).
dms_archive_inspect_split() {
  local raw="${1:?raw}" out="${2:?out}" f
  rm -f -- "${out}"/defacl.[0-9]*
  awk -v dir="$out" -v maxdefacl="$DMS_ARCHIVE_DEFACL_UNIT_MAX_ENTRIES" '
    function fail(why) { print "archive: the inspection stream is malformed: " why; bad = 1; exit 1 }
    NR == 1 { if ($0 != "INSPECT ok") fail("no INSPECT ok line"); next }
    /^@@/ {
      if (st == 0 && $0 == "@@TOC") { st = 1; next }
      if (st == 1 && $0 == "@@COUNTS") { st = 2; next }
      if (st == 2 && $0 == "@@BYTES") { st = 3; next }
      if ((st == 3 || st == 4) && $0 ~ /^@@DEFACL [0-9]+$/) {
        id = substr($0, 10)
        if (length(id) > 9) fail("a dump id is too long")
        if (id in seen) fail("a DEFAULT ACL section appears twice")
        # 68mm L-3: no more sections than the unit ever prints, so forged sections cannot create files without bound
        if (++sections > maxdefacl) fail("more DEFAULT ACL sections than the inspection unit prints")
        seen[id] = 1; st = 4; cur = dir "/defacl." id; printf "" > cur; next
      }
      if ((st == 3 || st == 4) && $0 == "@@VERSION") { st = 5; next }
      if (st == 5 && $0 == "@@END") { st = 6; next }
      fail("a marker line out of place")
    }
    st == 0 { fail("content before @@TOC") }
    st == 1 { print > (dir "/toc.txt"); next }
    st == 2 { print > (dir "/counts.txt"); next }
    st == 3 { print > (dir "/bytes.txt"); next }
    st == 4 { print > cur; next }
    st == 5 { print > (dir "/version.txt"); next }
    st == 6 { fail("content after @@END") }
    END { if (!bad && st != 6) { print "archive: the inspection stream is malformed: no @@END"; exit 1 } }
  ' "$raw" || return 1
  for f in toc.txt counts.txt bytes.txt version.txt; do [ -f "${out}/${f}" ] || : > "${out}/${f}"; done
  [ "$(stat -c %s -- "${out}/toc.txt")" -le "$DMS_ARCHIVE_TOC_MAX_BYTES" ] && [ "$(stat -c %s -- "${out}/counts.txt")" -le "$DMS_ARCHIVE_COUNTS_MAX_BYTES" ] \
    && [ "$(stat -c %s -- "${out}/version.txt")" -le "$DMS_ARCHIVE_VERSION_MAX_BYTES" ] || { _dms_archive_fail "the inspection output exceeds its limits"; return 1; }
  for f in "${out}"/defacl.[0-9]*; do
    [ -e "$f" ] || continue
    # S-11 (host side as well): above the cap is refused, never truncated.
    [ "$(stat -c %s -- "$f")" -le "$DMS_ARCHIVE_DEFACL_TEXT_MAX_BYTES" ] || { _dms_archive_fail "a DEFAULT ACL entry's text is larger than ${DMS_ARCHIVE_DEFACL_TEXT_MAX_BYTES} bytes (S-11)"; return 1; }
  done
}

# dms_archive_pg_restore_version <inspect dir>
# The version of the pg_restore that produced the listing, from the unit's @@VERSION section (Pack 67b §4.4; owner
# decision 68k Q7): sets DMS_ARCHIVE_PG_RESTORE_VERSION to 16.<minor> and prints pg_restore_version=16.<minor>.
dms_archive_pg_restore_version() {
  local dir="${1:?inspect dir}" line n=0 v=""
  DMS_ARCHIVE_PG_RESTORE_VERSION=""
  while IFS= read -r line || [ -n "$line" ]; do
    n=$((n + 1))
    [ "$n" = 1 ] && [[ "$line" =~ ^pg_restore\ \(PostgreSQL\)\ (16\.[0-9]{1,3})([ ][[:print:]]*)?$ ]] || { _dms_archive_fail "the inspection did not report a PostgreSQL 16 pg_restore version"; return 1; }
    v="${BASH_REMATCH[1]}"
  done < "${dir}/version.txt"
  [ -n "$v" ] || { _dms_archive_fail "the inspection did not report a PostgreSQL 16 pg_restore version"; return 1; }
  DMS_ARCHIVE_PG_RESTORE_VERSION="$v"
  echo "pg_restore_version=${v}"
}

# dms_archive_defacl_parse <inspect dir> <manifest roles> <DEFAULT_ACL_ONLY roles|none>
# After dms_archive_toc_validate (Pack 67b §2.3; IF-05): reads each accepted G-D1 entry's text (the unit's
# defacl.<dump id>), exactly one per entry and none else, and PARSES it; nothing here executes SQL. Accepted: pg_restore's
# framing (blank lines, -- comments, \restrict <key> first, \unrestrict <key> last, SET <name> = <value>; and the
# search_path set_config) and 1-8 lines
#   ALTER DEFAULT PRIVILEGES FOR ROLE <owner>[ IN SCHEMA public] GRANT <ALL|PRIV[,PRIV]...> ON <TABLES|SEQUENCES> TO <grantee>;
# whose FOR ROLE, IN SCHEMA and ON agree with the listing line, whose privilege SET is within the allowlist (TABLES:
# SELECT, INSERT, UPDATE, DELETE; SEQUENCES: USAGE, SELECT, UPDATE; ALL expands to the type's full set, so ALL ON TABLES
# is refused) and whose grantee is a manifest role, not the owner, not DEFAULT_ACL_ONLY (a GRANT_ONLY grantee is what
# that list is for). Refusals S-1...S-12, each named. Fills DMS_ARCHIVE_DEFACL_TUPLES with C-sorted tuples
# owner:schema:type:grantee:privs (type r or S; privs in the fixed letter order arwd or rwU), at most 32.
dms_archive_defacl_parse() {
  _dms_archive_role_value "${3-}" list || { _dms_archive_fail "the DEFAULT_ACL_ONLY roles fact is empty or malformed"; return 1; }
  local dir="${1:?inspect dir}" roles=" ${2-} " defonly=" ${3} " e id owner schema objtype f
  local -a tuples=()
  local -A want=()
  DMS_ARCHIVE_DEFACL_TUPLES=()
  for e in "${DMS_ARCHIVE_DEFACL_ENTRIES[@]}"; do want[${e%% *}]=1; done
  for f in "${dir}"/defacl.[0-9]*; do
    [ -e "$f" ] || continue
    id="${f##*/defacl.}"
    [ -n "${want[$id]:-}" ] || { _dms_archive_fail "the inspection printed a DEFAULT ACL text for entry ${id}, which the validated TOC does not accept"; return 1; }
  done
  for e in "${DMS_ARCHIVE_DEFACL_ENTRIES[@]}"; do
    read -r id owner schema objtype <<< "$e"
    f="${dir}/defacl.${id}"
    [ -f "$f" ] && [ ! -L "$f" ] || { _dms_archive_fail "no DEFAULT ACL text for entry ${id}"; return 1; }
    [ "$(stat -c %s -- "$f")" -le "$DMS_ARCHIVE_DEFACL_TEXT_MAX_BYTES" ] || { _dms_archive_fail "entry ${id}: the text is larger than ${DMS_ARCHIVE_DEFACL_TEXT_MAX_BYTES} bytes (S-11)"; return 1; }
    _dms_archive_defacl_entry "$f" || return 1
  done
  [ "${#tuples[@]}" -le "$DMS_ARCHIVE_DEFACL_MAX_TUPLES" ] || { _dms_archive_fail "more than ${DMS_ARCHIVE_DEFACL_MAX_TUPLES} default-privilege grants"; return 1; }
  [ "${#tuples[@]}" = 0 ] || mapfile -t DMS_ARCHIVE_DEFACL_TUPLES < <(printf '%s\n' "${tuples[@]}" | LC_ALL=C sort)
  return 0
}

# _dms_archive_defacl_entry <text file> — one entry, with dms_archive_defacl_parse's locals in scope ($id, $owner,
# $schema, $objtype, $roles, $defonly, $tuples).
_dms_archive_defacl_entry() {
  local f="$1" l state=0 grants=0 key="$DMS_ARCHIVE_DEFACL_RESTRICT_KEY" re forrole inclause insch privs ontype grantee extra p letters t
  local -A seen_grantee=() pset=()
  re='^ALTER DEFAULT PRIVILEGES FOR ROLE ([^ ]+)( IN SCHEMA ([^ ]+))? GRANT ([^ ]+) ON ([^ ]+) TO ([^ ;]+)(( WITH GRANT OPTION)?);$'
  while IFS= read -r l || [ -n "$l" ]; do
    [[ "$l" =~ ^[[:print:]]*$ ]] || { _dms_archive_fail "entry ${id}: a line that is not printable (S-10)"; return 1; }
    case "$state" in
      0)
        case "$l" in
          '' | --*) continue ;;
          "\\restrict ${key}") state=1; continue ;;
          *) _dms_archive_fail "entry ${id}: the text does not open with \\restrict ${key} (S-10)"; return 1 ;;
        esac ;;
      2)
        [ -z "$l" ] || { _dms_archive_fail "entry ${id}: content after \\unrestrict (S-10)"; return 1; }
        continue ;;
    esac
    case "$l" in
      '' | --*) continue ;;
      "\\unrestrict ${key}") state=2; continue ;;
      "SELECT pg_catalog.set_config('search_path', '', false);") continue ;;
    esac
    [[ "$l" =~ ^SET\ [a-z_]+\ =\ [^\;]*\;$ ]] && continue
    [[ "$l" == "ALTER DEFAULT PRIVILEGES "* ]] || { _dms_archive_fail "entry ${id}: a statement other than ALTER DEFAULT PRIVILEGES ... GRANT (S-10)"; return 1; }
    [[ "$l" != *'"'* ]] || { _dms_archive_fail "entry ${id}: a quoted identifier (S-9)"; return 1; }
    [[ "$l" != *" REVOKE "* ]] || { _dms_archive_fail "entry ${id}: a REVOKE, a narrowing default (S-3)"; return 1; }
    [[ "$l" =~ $re ]] || { _dms_archive_fail "entry ${id}: not the exact ALTER DEFAULT PRIVILEGES ... GRANT ... ON ... TO ...; form (S-10)"; return 1; }
    # every capture is copied at once: a later [[ =~ ]] overwrites BASH_REMATCH
    forrole="${BASH_REMATCH[1]}"; inclause="${BASH_REMATCH[2]}"; insch="${BASH_REMATCH[3]}"; privs="${BASH_REMATCH[4]}"
    ontype="${BASH_REMATCH[5]}"; grantee="${BASH_REMATCH[6]}"; extra="${BASH_REMATCH[7]}"
    [ -z "$extra" ] || { _dms_archive_fail "entry ${id}: WITH GRANT OPTION (S-1)"; return 1; }
    # Unquoted, public is PUBLIC in any letter case (68mm L-1); the role keywords are never a grantee either.
    case "${grantee,,}" in public) _dms_archive_fail "entry ${id}: a grant to PUBLIC (S-2)"; return 1 ;; esac
    case "$grantee" in none | current_user | session_user | current_role) _dms_archive_fail "entry ${id}: a role keyword as the grantee (S-9)"; return 1 ;; esac
    [[ "$forrole" =~ ^[a-z_][a-z0-9_]{0,62}$ ]] && [[ "$grantee" =~ ^[a-z_][a-z0-9_]{0,62}$ ]] || { _dms_archive_fail "entry ${id}: a role name that is not a plain lowercase identifier (S-9)"; return 1; }
    [ "$forrole" = "$owner" ] || { _dms_archive_fail "entry ${id}: FOR ROLE differs from the listing's owner (S-6)"; return 1; }
    if [ "$schema" = public ]; then
      [ "$insch" = public ] || { _dms_archive_fail "entry ${id}: IN SCHEMA differs from the listing's schema (S-7)"; return 1; }
    else
      [ -z "$inclause" ] || { _dms_archive_fail "entry ${id}: IN SCHEMA differs from the listing's schema (S-7)"; return 1; }
    fi
    [ "$ontype" = "$objtype" ] || { _dms_archive_fail "entry ${id}: ON differs from the listing's object type (S-8)"; return 1; }
    pset=()
    if [ "$privs" = ALL ]; then
      case "$objtype" in TABLES) p="SELECT,INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER" ;; SEQUENCES) p="USAGE,SELECT,UPDATE" ;; esac
    else
      [[ "$privs" =~ ^[A-Z]+(,[A-Z]+){0,6}$ ]] || { _dms_archive_fail "entry ${id}: a privilege list outside the grammar (S-4)"; return 1; }
      p="$privs"
    fi
    for t in ${p//,/ }; do
      [ -z "${pset[$t]:-}" ] || { _dms_archive_fail "entry ${id}: a privilege listed twice (S-4)"; return 1; }
      pset[$t]=1
      case "${objtype}:${t}" in
        TABLES:SELECT | TABLES:INSERT | TABLES:UPDATE | TABLES:DELETE | SEQUENCES:USAGE | SEQUENCES:SELECT | SEQUENCES:UPDATE) ;;
        *) _dms_archive_fail "entry ${id}: privilege ${t} on ${objtype} is outside the allowlist (S-4)"; return 1 ;;
      esac
    done
    [[ "$roles" == *" ${grantee} "* ]] || { _dms_archive_fail "entry ${id}: the grantee is not a manifest role (S-5)"; return 1; }
    [ "$grantee" != "$owner" ] || { _dms_archive_fail "entry ${id}: the grantee is the FOR ROLE itself (S-5)"; return 1; }
    [[ "$defonly" != *" ${grantee} "* ]] || { _dms_archive_fail "entry ${id}: the grantee is a DEFAULT_ACL_ONLY role (S-5)"; return 1; }
    [ -z "${seen_grantee[$grantee]:-}" ] || { _dms_archive_fail "entry ${id}: two GRANT lines for the same grantee"; return 1; }
    seen_grantee[$grantee]=1
    grants=$((grants + 1))
    [ "$grants" -le "$DMS_ARCHIVE_DEFACL_MAX_GRANTS_PER_ENTRY" ] || { _dms_archive_fail "entry ${id}: more than ${DMS_ARCHIVE_DEFACL_MAX_GRANTS_PER_ENTRY} GRANT lines"; return 1; }
    letters=""
    if [ "$objtype" = TABLES ]; then
      [ -z "${pset[INSERT]:-}" ] || letters+=a; [ -z "${pset[SELECT]:-}" ] || letters+=r
      [ -z "${pset[UPDATE]:-}" ] || letters+=w; [ -z "${pset[DELETE]:-}" ] || letters+=d
      tuples+=("${owner}:${schema}:r:${grantee}:${letters}")
    else
      [ -z "${pset[SELECT]:-}" ] || letters+=r; [ -z "${pset[UPDATE]:-}" ] || letters+=w
      [ -z "${pset[USAGE]:-}" ] || letters+=U
      tuples+=("${owner}:${schema}:S:${grantee}:${letters}")
    fi
  done < "$f"
  [ "$state" = 2 ] || { _dms_archive_fail "entry ${id}: the text does not close with \\unrestrict ${key} (S-10)"; return 1; }
  [ "$grants" -ge 1 ] || { _dms_archive_fail "entry ${id}: no GRANT line (S-12)"; return 1; }
}

# The guest's default-privilege digest query (Pack 67b §3.4; IF-06): one line per pg_default_acl x aclexplode row,
# owner|schema|type|grantee|grantor|privilege|grantable, schema '-' for a global entry, grantable yes|no. The guest runs
# it read-only as the restore role (T8); the host builds the same lines from the parsed tuples
# (dms_archive_defacl_model); both hash the C-sorted lines, each ending in a newline.
DMS_ARCHIVE_DEFACL_DIGEST_SQL="SELECT pg_catalog.pg_get_userbyid(d.defaclrole) || '|' || coalesce(n.nspname, '-') || '|' || d.defaclobjtype::text || '|' || pg_catalog.pg_get_userbyid(a.grantee) || '|' || pg_catalog.pg_get_userbyid(a.grantor) || '|' || a.privilege_type || '|' || CASE WHEN a.is_grantable THEN 'yes' ELSE 'no' END FROM pg_catalog.pg_default_acl d LEFT JOIN pg_catalog.pg_namespace n ON n.oid = d.defaclnamespace CROSS JOIN LATERAL pg_catalog.aclexplode(d.defaclacl) a"

# dms_archive_defacl_model
# After dms_archive_defacl_parse: prints the host's expected default-privilege lines (C-sorted), including the IMPLICIT
# rows a global (schema -) entry stores for its owner (PostgreSQL 16: TABLES the seven table privileges, SEQUENCES
# USAGE, SELECT, UPDATE; grantor the owner; not grantable), which a per-schema entry does not (Pack 67b §3.4 [S65b]).
dms_archive_defacl_model() {
  local e id owner schema objtype t g privs c p
  {
    for e in "${DMS_ARCHIVE_DEFACL_ENTRIES[@]}"; do
      read -r id owner schema objtype <<< "$e"
      [ "$schema" = "-" ] || continue
      if [ "$objtype" = TABLES ]; then
        for c in SELECT INSERT UPDATE DELETE TRUNCATE REFERENCES TRIGGER; do printf '%s|-|r|%s|%s|%s|no\n' "$owner" "$owner" "$owner" "$c"; done
      else
        for c in USAGE SELECT UPDATE; do printf '%s|-|S|%s|%s|%s|no\n' "$owner" "$owner" "$owner" "$c"; done
      fi
    done
    for t in "${DMS_ARCHIVE_DEFACL_TUPLES[@]}"; do
      IFS=: read -r owner schema objtype g privs <<< "$t"
      for ((c = 0; c < ${#privs}; c++)); do
        case "${objtype}${privs:c:1}" in
          ra) p=INSERT ;; rr | Sr) p=SELECT ;; rw | Sw) p=UPDATE ;; rd) p=DELETE ;; SU) p=USAGE ;; *) return 1 ;;
        esac
        printf '%s|%s|%s|%s|%s|%s|no\n' "$owner" "$schema" "$objtype" "$g" "$owner" "$p"
      done
    done
  } | LC_ALL=C sort
}

# dms_archive_defacl_digest — sha256 of dms_archive_defacl_model's lines (the expected default_acl fact).
dms_archive_defacl_digest() {
  local lines
  lines="$(dms_archive_defacl_model)" || return 1
  if [ -z "$lines" ]; then printf '' | sha256sum | cut -d' ' -f1; else printf '%s\n' "$lines" | sha256sum | cut -d' ' -f1; fi
}

# dms_archive_schema_owner_sha256 — sha256 of the expected owner of schema public followed by a newline
# (DMS_ARCHIVE_SCHEMA_OWNER; pg_database_owner when the archive has no SCHEMA entry).
dms_archive_schema_owner_sha256() {
  printf '%s\n' "$DMS_ARCHIVE_SCHEMA_OWNER" | sha256sum | cut -d' ' -f1
}

# dms_archive_inspect_stop <unit name> — stops a named inspection unit (the orchestrator's interrupt path, P4V-10).
dms_archive_inspect_stop() {
  local unit="${1:-}"
  [[ "$unit" =~ ^dmsinspect-[0-9a-f]{12}$ ]] || return 0
  systemctl --user stop "${unit}.service" > /dev/null 2>&1
  systemctl --user reset-failed "${unit}.service" > /dev/null 2>&1
  return 0
}
