---
kb_status: current
kb_verified_against: 97d10c2c
kb_updated: 2026-12-01
---

# R6 database role provisioning runbook (PB-8)

Back to [00-INDEX](../00-INDEX.md). Rule: `.cursor/rules/245-database-least-privilege.mdc`. Architecture:
[database-least-privilege-r6](../architecture/database-least-privilege-r6.md). Sprint record:
[dms-spn4-ready-pilot-1](../sprints/dms-spn4-ready-pilot-1.md). Host identity and access:
[production-host-identity](production-host-identity.md).

> **STATUS: NOT AUTHORISED.** Nothing in this runbook may be executed on production until **all** of these hold:
>
> 1. the owner has given a **separate, explicit, dated written authorisation of R6-D** (the OD-R6-5 decision);
> 2. an **approved OD-R6-2 checklist** exists (a restricted document; as of 2026-12-01 no version of it is approved, and the
>    current candidate, v19, is unsigned);
> 3. every precondition of section 4 is PASS on production.
>
> This runbook authorises nothing by itself. It is the public, code-verified view of the provisioning. Where it and
> the approved OD-R6-2 checklist differ, the checklist governs (the stricter text wins) and the difference is reported
> as a defect of this runbook.
>
> **State at base `97d10c2c` (2026-12-01): merged, not released.** R6-B4 (#715), R6-B3c (#716), N5 (#717) and the
> R6-B4 follow-ups S1/F-PB8-1, F-PB8-2, D-15 and D-16 (#721) are merged into the base branch. **None of them is
> released**: production stays at the last recorded release `417d788c`, which carries none of this code.
> **The procedure is still not executable**: OD-R6-2 is not approved (the current candidate, v19, is unsigned); the
> OD-R6-2 artefacts (generator, lint, catalog digest, host scripts) do not exist in the repository; the R6-B4
> follow-ups F1–F3/F6 are not in the base (section 15). Until the standalone verification (F-PB8-1) is released and
> rehearsed, **every privilege verification outside a deploy is BLOCKED**.

## 1. Purpose, scope and authority

**Purpose.** Prepare and verify, on production, the rule 245 role layout and the R6-B4 migration path:

- `<owner role>` (NOLOGIN) owns schema `public` and every application object;
- `<migration login>` (LOGIN, local peer only) reaches `<owner role>` only through `SET ROLE`, never by inheritance;
- `<runtime role>` (the application's database login) owns nothing and holds exactly its class grants;
- deploys migrate as the dedicated `<migration OS account>` through `pgsql_migrate`, behind the R6-B4 host switch.

**Scope.** The migration OS account, PostgreSQL authentication for it, the role layout and its SQL, the host switch
file, verification, rollback, interruption, the role lifecycle, administrative recovery and the abort conditions.

**Out of scope:**
- **The fourth role, `<read-only role>`** (rule 245 #4). This runbook gives no authentication, credential custody or
  verification for it. If the approved change set creates it, the checklist must first add those rows.
- BK-2 (manual-only, rule 232; never run, altered or gated here), any data change, credential rotation, and any
  change of the backup identity (A-18).

**Authority.** Owner decisions (CG-22) and the approved OD-R6-2 checklist decide what is done and when; the code at
the SHA below decides how the system behaves (verify a claim there before acting on it); this runbook only describes
both. A role, membership or ownership change is owner-approved provisioning, **never a Laravel migration**
(CG-09, rule 245). Production checks are read-only unless a step says otherwise and the window is authorised.

**Verified against** (cited as `file:line@sha`): every citation is at `@97d10c2c`, the base tip
`97d10c2c0faf398e2185b92b8e2f301bd64e443b`. It contains R6-B2b (`pgsql_migrate`), R6-B3 (apply and check), PB-7 (the
role-test cluster), R6-B4 (#715, `1c7a6555`: host switch, migrate step, preflight, rollback guard, isolation gate),
R6-B3c (#716, `d855732f`: check 19, the pinned PostgreSQL 16 baseline and its per-minor deltas), N5 (#717,
`eb7c5b78`: the foreign-key actions as a failing check) and the follow-ups (#721, `97d10c2c`: F-PB8-1 design S1,
F-PB8-2, D-15, D-16). A later merge that touches a cited file moves its line numbers: re-verify before any use.

## 2. Placeholders

This repository is public. No production host name, address, account, role, key, database or path appears here.

| Placeholder | Meaning |
|---|---|
| `<runtime role>` | the application's database login (web, queue, timers); the `DB_USERNAME` login |
| `<owner role>` | the NOLOGIN owner role of rule 245 |
| `<migration login>` | the LOGIN role used only by migrations, peer-authenticated through a map (OD-R6-1) |
| `<read-only role>` | the SELECT-only login of rule 245 (out of scope, section 1) |
| `<bootstrap superuser>` | the PostgreSQL bootstrap superuser role |
| `<PostgreSQL OS account>` | the OS account the PostgreSQL server runs as (its name is fixed in code, `scripts/lib/r6-migrate.sh:57@97d10c2c`) |
| `<runtime OS account>`, `<runtime group>` | the application's OS identity (`deploy/runtime-identity.conf`) |
| `<migration OS account>` | the dedicated OS account of OD-R6-1 |
| `<administrator account>` | the rule 235 administrator (sudo only with the owner's password) |
| `<application database>` | the production application database |
| `<app dir>` | the application directory |
| `<PostgreSQL socket dir>` | the **canonical** path of the server's Unix socket directory |
| `<port>` | the server port |
| `<map name>` | the `pg_ident` map name for the migration login |
| `<window dir>` | the checklist's staging directory for the window: `root:root 0700`, on a trusted directory chain (section 3) |
| `<pin dir>` | the checklist's root-only directory for the pinned pre-window dump, outside the application tree and every prune |
| `<window tag>` | the `application_name` the forward and inverse sessions carry (section 3) |
| `<A0 SHA>`, `<deploy-id>` | the release commit that carries every dependency, and its deploy |
| `<environment file>` | the application's environment file (its literal name is never written in this repository) |

The real values live only in the restricted evidence pack. IAR-0 is the checklist's recorded production pre-state.
Times are WITA (UTC+8).

## 3. Conventions

**Where a step runs.** WORKSTATION (repository only, never production); PROD-RO (production, read-only, owner-run);
PROD-W (production, **inside the authorised window only**, owner-run, from staged and hash-checked artefacts); SYN-VM
and R6-C1 (disposable, synthetic rehearsal hosts and clusters, OD-R6-2).

**Nothing here is rehearsed.** Every command form in this runbook is a specification for the checklist's rehearsal on
SYN-VM or R6-C1. A form is usable on production only after its rehearsal is recorded as PASS.

**The held sessions.** Inside the window every production command runs from the **held root shell** (`id -u` = 0,
`TMOUT` unset, `set +o history` so that role and account names stay out of root's shell history) in `<app dir>`. That
shell has **never sourced the environment file**. A second, independent superuser `psql` session is held open beside
it (OD-R6-2 row B3). Root is reached only through `<administrator account>` and its sudo password (rule 235); see
section 13.

**`<window dir>` trust.** `sha256sum -c` and the later read of a staged file are two separate opens, so `<window dir>`
must be `root:root 0700` and every directory above it owned by root and not group- or other-writable, the same rule
the switch file's directory follows (section 8).

**pgsu — the superuser client, pinned to the application cluster.** Every `PG*` variable is cleared first, as
`_dms_r6_root_psql` does (`scripts/lib/r6-migrate.sh:542,555@97d10c2c`); the socket directory and port are explicit;
the client is the pinned binary the preflight uses (`_dms_r6_pg_bindir`, `:60`), never one found through `PATH`.
Arguments before `--` are exported into the cleared environment; SQL travels on stdin, so no role name reaches a
command line:

```bash
pgsu() {  # pgsu [NAME=value ...] -- <psql arguments>
  ( for v in $(compgen -e); do case "$v" in PG*) unset "$v" ;; esac; done
    while [ "$1" != "--" ]; do export "$1"; shift; done; shift
    exec runuser -u <PostgreSQL OS account> -- /usr/lib/postgresql/16/bin/psql -X -v ON_ERROR_STOP=1 \
      -h <PostgreSQL socket dir> -p <port> -d <application database> "$@" ) ; }
r1() { pgsu PGOPTIONS='-c default_transaction_read_only=on' -- -At -f - ; }   # R1: read-only SQL (OD-R6-2 row B1 form)
```

**The R1 probe**, run first and after every PostgreSQL reload:

```bash
r1 <<'SQL'
select current_user, rolsuper, current_setting('default_transaction_read_only'), current_setting('port')
  from pg_catalog.pg_roles where rolname = current_user;
select pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(
  (select s.system_identifier from pg_catalog.pg_control_system() s)::text || '|' || pg_catalog.current_setting('data_directory'),
  'UTF8')), 'hex');
SQL
```

Expected: `<bootstrap superuser>|t|on|<port>`, then the cluster digest recorded at IAR-0 (it proves which cluster
answered; no value is printed). Any difference is abort #11.

**V — privilege verification as the runtime outside a deploy: BLOCKED.**

- **The defect (F-PB8-1).** The check and the grant dry run read both role names from configuration
  (`config/runtime_privilege_classes.php:38-41@97d10c2c`). Production caches its configuration. The deploy removes the
  cache before its migrate step, supplies both names only inside that step, and rebuilds the cache afterwards without
  them (`scripts/deploy-vps.sh:474,496,603@97d10c2c`; `scripts/lib/r6-migrate.sh:948-951@97d10c2c`).
- **Expected consequence** (not verified: the environment file was not read): outside a deploy the owner name is empty,
  so the check answers CANNOT VERIFY (`app/Support/Database/DatabasePrivilegeCheck.php:106-108@97d10c2c`) and the grant
  dry run refuses (`app/Console/Commands/FoundationDbPrivilegeApplyCommand.php:60-66@97d10c2c`).
- **Before the split the check cannot run on production at all.** The owner role does not exist yet, so the check
  answers CANNOT VERIFY (`DatabasePrivilegeCheck.php:141-143@97d10c2c`). The pre-split state is verified with the R1
  probes of section 4.
- **The required path** after R6-D is the F-PB8-1 standalone verification, design S1, approved by the owner as D-13
  (2026-11-30). It is **merged** (#721, base `97d10c2c`) and **not released**: production (`417d788c`) does not carry
  it. As merged, `cd <app dir> && sudo -n bash scripts/r6-privilege-verify.sh`:
  - **Entry** (`scripts/r6-privilege-verify.sh:74-106@97d10c2c`): it takes no argument and no value from the
    environment, runs only as root and only from `<app dir>` (the directory above its own). Before sourcing anything it
    requires itself, `scripts/lib/runtime-privsep.sh`, `scripts/lib/r6-migrate.sh` and `deploy/runtime-identity.conf`
    to be root-owned regular files writable by nobody else, in a directory chain writable by nobody else except a
    sticky directory (`:40-60,82-84`). It sources both libraries, locks the R6-B4 constants as the deploy does
    (`:89-92`), reads the runtime OS account from `deploy/runtime-identity.conf` and refuses one that is empty, `root`
    or a declared forbidden account (`:94-102`).
  - **Root, read-only** (`scripts/lib/r6-migrate.sh:1046-1083@97d10c2c`): `artisan` must be a regular file and
    `<app dir>` a directory chain no other account can write; both names come from the trusted switch file through the
    deploy's own reader (`_dms_r6_switch_value_read`). An absent, untrusted or malformed file, switch 0, or a missing
    owner or runtime role is CANNOT VERIFY. The environment file is trust-checked (`dms_privsep_assert_trusted_file`).
    As merged in #721 its values are never read by root; since #726 root runs D-16's guard on it (see "D-16" below),
    which reads its lines and sources it in a subshell with all output discarded, and prints no value.
  - **The runtime hop** (`:1085-1104`): a fresh `0700` directory of the runtime's under `/run`
    (`dms-r6-verify.XXXXXX`), removed by an EXIT trap on every path; all five Laravel cache paths point inside it, so
    the configuration loads uncached and the live `bootstrap/cache` is never loaded, written, regenerated or deleted. The
    hop runs as the runtime OS account with an **emptied environment plus exactly this allowlist**: `PATH`,
    `HOME=/nonexistent`, **`LOG_CHANNEL=stderr`** (owner decision **D-15**: an exception reaching Laravel's handler is
    reported to the hop's stderr, which the output filter withholds, never to the live `storage/logs`), the five cache
    paths, `DB_MIGRATE_OWNER_ROLE` and `DB_PRIVILEGE_RUNTIME_ROLE` (from the switch file). Everything else the
    application reads, including the database connection, comes from its own environment file.
  - **First, F-PB8-2** (`:1106-1120`): `foundation:db-privilege-check --session-identity` as the runtime; its digest
    is compared with the digest of the switch file's `DMS_PRIVILEGE_RUNTIME_ROLE`. It prints exactly one of
    `RUNTIME IDENTITY: MATCH (the switch file's runtime role is the application's database login, acting as itself)`,
    `RUNTIME IDENTITY: MISMATCH` (a well-formed digest that differs) or `RUNTIME IDENTITY: UNKNOWN` (no usable
    answer). On MISMATCH or UNKNOWN the privilege check is **not run**.
  - **Then the check** (`:1122-1138`): `foundation:db-privilege-check` as the runtime. Only lines beginning `PASS  `,
    `NOTE  `, `FAIL  `, `ERROR ` (indented) and `DB PRIVILEGE CHECK: ` are printed (they withhold role names); every
    other line is withheld and only counted (`(<n> other output line(s) of the check withheld)`).
  - **Output and exit codes** (`scripts/lib/r6-migrate.sh:1016-1027@97d10c2c`; `scripts/r6-privilege-verify.sh:62-72`):
    the run opens with `== R6 privilege verification (read-only; F-PB8-1 S1 + F-PB8-2) ==` and ends with one
    verdict line. **Exit 0** `R6 PRIVILEGE VERIFY: MATCH`, only when the check exits 0 and prints
    `DB PRIVILEGE CHECK: MATCH`. **Exit 1** `R6 PRIVILEGE VERIFY: DRIFT`, only when the check exits 1 **and** prints
    `DB PRIVILEGE CHECK: DRIFT` (a PHP failure that exits 1 is never DRIFT). **Exit 2** `R6 PRIVILEGE VERIFY: CANNOT
    VERIFY` for everything else: an entry refusal, any CANNOT VERIFY above, an identity MISMATCH or UNKNOWN, a failed
    hop, an answer it cannot read, and any unexpected exit status of the entry script (its EXIT trap maps every status
    other than 0, 1 and 2 to 2). Refusal reasons go to stderr and name no value. Before R6-D there is no switch file,
    so the answer is CANNOT VERIFY by design; CANNOT VERIFY is never a pass.
  - **D-16 in V: as merged in #721, not part of V; since #726, part of V.** As merged in #721 (the text below):
    the D-16 refusal of a non-empty `DB_URL` lives in the deploy: the preflight's `_dms_r6_db_url_guard` (the
    deploy's own environment, the environment file's text and the variable it assigns, and the live compiled
    configuration; `scripts/lib/r6-migrate.sh:784-802,836@97d10c2c`), the migrate
    step's `_dms_r6_effective_url_check` (`foundation:db-privilege-check --url-state` as the runtime; `:805-821,875`),
    the strict split-state probe (`:563-573`) and the preflight's runtime-role probe (`:653-674`). V calls none of
    them. Its hop passes no `DB_URL` from root, but the application reads its own environment file, so a `DB_URL`
    there would decide which login and database V checks. F-PB8-2 then answers MISMATCH unless that login is the
    switch file's runtime role acting as itself; nothing in V ties the database it checks to the one the deploy's
    probes reach. A URL check before V is therefore a checklist row (section 15).
  - **Since #726 (D-16 follow-up; line numbers not pinned here, re-verify at the merged base):** V refuses a database
    URL itself. After the switch file and the environment file's trust, and before the private directory exists, V
    calls the deploy's own `_dms_r6_db_url_guard` (the process environment; every line of the environment file
    scanned for a `DB_URL` assignment in any form phpdotenv accepts, fail closed so that only a bare `DB_URL=`
    passes, with a bare carriage return treated as a line break; the file sourced in a subshell with all output
    discarded; the live compiled configuration);
    then, in the hop and before F-PB8-2, `foundation:db-privilege-check --url-state` must exit 0 with
    `url_state=empty` exactly. Any other answer is `R6 PRIVILEGE VERIFY: CANNOT VERIFY` (exit 2) with the check not
    run, and no value is printed. This closes, for V, the gap the paragraph above describes; it still proves only
    that no URL reaches the application, not which database host the application's own connection names.
- **Until F-PB8-1 is released and rehearsed, every step of this runbook that runs the privilege check, the grant dry
  run or the runtime's `--identity` outside a deploy is BLOCKED.** It is not run, and its row cannot pass (fail
  closed). No other invocation is a substitute; in particular, exporting the names by hand around a cached
  configuration is not. V covers the privilege check and F-PB8-2 only: the grant dry run and the runtime's
  `--identity` still have no trusted path outside a deploy (section 15).

**MG — a read-only hop as the migration account**, the same hop the preflight makes: root's environment is cleared
before the uid switch and only an allowlist travels (`scripts/lib/r6-migrate.sh:328-346,583-604@97d10c2c`):

```bash
( for v in $(compgen -e); do unset "$v" 2>/dev/null; done
  export PATH=/usr/bin:/bin PGHOST='<PostgreSQL socket dir>' PGPORT='<port>' PGDATABASE='<application database>' \
         PGUSER='<migration login>' PGCONNECT_TIMEOUT=10 \
         PGOPTIONS='-c role=<owner role> -c default_transaction_read_only=on -c search_path=pg_catalog'
  cd / && exec /usr/sbin/runuser -u <migration OS account> -- /usr/lib/postgresql/16/bin/psql -X -At -v ON_ERROR_STOP=1 -f - ) <<'SQL'
select current_user = '<owner role>', session_user = '<migration login>', inet_server_addr() is null, system_user like 'peer:%';
SQL
```

After any MG hop, run the containment check M9 (section 5): nothing of the account may outlive a step.

**Never**, on production, in this procedure:

```text
php artisan tinker                                                   -- never (CG-14)
psysh, or any other REPL                                             -- never (CG-14)
php artisan migrate:fresh / db:wipe / schema:drop / migrate:reset    -- never (CG-09)
a GRANT, REVOKE, ALTER … OWNER, CREATE ROLE or ALTER ROLE typed by hand   -- never
REASSIGN OWNED or DROP OWNED as a rollback                           -- never
php artisan migrate --database=pgsql_migrate typed by hand           -- never (only the deploy's migrate step runs it)
a password for the migration login, or a TCP route for it            -- never
printing, copying or pasting any credential or environment-file value      -- never
```

**Order of execution.** Sections 5–8 are grouped by subject. The approved checklist fixes the order; in its latest
draft it is:

1. **Repository:** R6-B4, its follow-ups (P3), R6-B3c and every other release dependency are merged (P1).
2. **Release:** `<A0 SHA>` goes out through the normal deploy, switch absent (P2). Then the read-only pre-state
   collection (IAR-0) and the deploy freeze (P10) start.
3. **Rehearsal, off production:** R6-C1 is built from IAR-0. F and T are generated, linted and rehearsed. The host
   steps are rehearsed on SYN-VM, and so is a full switch-1 deploy end to end.
4. **Decision and preflight:** the owner's OD-R6-5 decision, then the window preflight (Gate B: held sessions, staged
   artefacts, clients stopped, backups verified, no session `idle in transaction`).
5. **The window**, in this order:
   1. F (section 7), then the post-forward digest;
   2. the account, `pg_ident` and `pg_hba` (sections 5 and 6);
   3. only if the grants are not embedded in F, the staged `--apply`;
   4. verification part 1 (section 9, steps 1–5);
   5. the switch set to 1 and read back (section 8), then section 9, steps 6–7;
   6. the application restarted, then verification part 2 (section 9, step 8, smoke);
   7. the owner's written GO or rollback decision.
6. **After the window:** the watch and section 9 step 9. The freeze lasts until the owner ends it. Production's first
   switch-1 deploy comes only after that, and preferably carries no pending migration.

Between F's commit and the `pg_hba` reload the old authentication rules apply to the new `<migration login>`; P9
excludes the one way they could match it. The checklist may instead load the reject and `peer map=` lines before F: a
rule for a role that does not exist yet is harmless.

## 4. Preconditions

Each precondition is checked read-only and recorded in the restricted pack. **Any result other than the expected one
is an abort** (section 14). Precondition checks on production run only under the owner's collection authorisation
(OD-R6-2 row A24).

### P1 — The code is merged (WORKSTATION)

```bash
git fetch origin
BASE=origin/feature/sprint-26-phase-26-8-stabilization-closure-go-watch-no-go-report
for f in config/database.php app/Support/Database/MigrationConnection.php \
         app/Console/Commands/FoundationDbPrivilegeApplyCommand.php app/Console/Commands/FoundationDbPrivilegeCheckCommand.php \
         scripts/lib/r6-migrate.sh app/Support/Database/RuntimePrivilegeSurface.php \
         tests/Fixtures/r6/pg16-runtime-baseline.txt tests/Fixtures/r6/pg16-runtime-baseline-deltas.txt \
         scripts/r6-privilege-verify.sh; do
  git cat-file -e "$BASE:$f" && echo "present $f" || echo "MISSING $f"
done
git show "$BASE:app/Console/Commands/FoundationDbPrivilegeCheckCommand.php" \
  | grep -c -e '{--split-state ' -e '{--identity ' -e '{--session-identity ' -e '{--url-state ' -e '{--print-baseline '
```

Expected: every line `present`; the count is `5` (R6-B4 adds `--split-state` and `--identity`,
`app/Console/Commands/FoundationDbPrivilegeCheckCommand.php:25-26@97d10c2c`; F-PB8-2 adds `--session-identity`, `:27`;
D-16 adds `--url-state`, `:28`; R6-B3c adds `--print-baseline`, `:30`). Measured at `97d10c2c` (2026-12-01): every
line `present`, count `5` → **PASS** for the repository. P1 still needs the follow-ups of P3 merged.

### P2 — The code is released (PROD-RO)

1. The operator's `verify <deploy-id>` action for the release that carries `<A0 SHA>` answers `DEPLOY RUNNER OK`
   ([production-host-identity](production-host-identity.md), sections 6b and 6g).
2. On the host:

   ```bash
   git -c safe.directory=<app dir> -C <app dir> rev-parse HEAD
   git -c safe.directory=<app dir> -C <app dir> cat-file -e HEAD:scripts/lib/r6-migrate.sh && echo r6-migrate-present
   git -c safe.directory=<app dir> -C <app dir> cat-file -e HEAD:app/Support/Database/RuntimePrivilegeSurface.php && echo surface-present
   git -c safe.directory=<app dir> -C <app dir> cat-file -e HEAD:scripts/r6-privilege-verify.sh && echo verify-present
   ```

   Expected: `<A0 SHA>`, `r6-migrate-present`, `surface-present`, `verify-present`.

### P3 — The R6-B4 follow-ups are merged and released before the switch is ever 1 (WORKSTATION + PROD-RO)

Every item below must be done **before `DMS_R6_MIGRATOR=1` is ever written**:

| Item | Content | State at `97d10c2c` (2026-12-01) |
|---|---|---|
| F1 (MEDIUM) | the account can still persist without a running process: other world-writable directories (the containment scan covers only `/tmp /var/tmp /dev/shm /run/lock`, `scripts/lib/r6-migrate.sh:63,404-411@97d10c2c`), its home and the per-deploy cache directory before removal (`:892-893,932`), and the saved uid (`pgrep` matches effective and real uid only, `:351-358`). Preferred fix: a `systemd-run` sandbox (`RestrictSUIDSGID`, `KillMode=control-group`, `PrivateTmp`, `ProtectSystem=strict`, `ProtectHome`) | not in the base (the code cited is unchanged) |
| F2 (LOW) | the `find` race under churn in the containment scan | not in the base |
| F3 (LOW) | `nsswitch.conf` lines with leading whitespace (`_dms_r6_local_accounts_only`, `:112-130`, matches `passwd:` only at column 1) | not in the base (still column 1) |
| F6 | the test gaps named by the R6-B4 review | not in the base |
| F-PB8-1 | the standalone, fail-closed privilege verification (design S1, section 3 V) | APPROVED (D-13); **merged** (#721, `97d10c2c`; `scripts/r6-privilege-verify.sh`, `scripts/lib/r6-migrate.sh:1016-1139@97d10c2c`); release and a real-root rehearsal outstanding |
| F-PB8-2 | the switch file's `DMS_PRIVILEGE_RUNTIME_ROLE` must equal the runtime's actual database login acting as itself (`session_user` = `current_user`): in the preflight before the first mutation (root probe `_dms_r6_root_psql`), and again in the migrate step before `migrate` and any grant (`foundation:db-privilege-check --session-identity`, a digest compared without printing the name); a mismatch or no answer is NOT GO with nothing granted (section 8) | required by the owner before the first switch-on; **merged** (#721, `97d10c2c`; preflight `scripts/lib/r6-migrate.sh:653-674,842@97d10c2c`, migrate step `:915-921`); release outstanding |
| HF4 atomic write | the staged HF4 step writes a temporary file in `/etc/dms-r6`, fsyncs it and renames it over the switch file | required in the checklist's host script; not written |

Verify: each fix commit is an ancestor of `<A0 SHA>` (`git merge-base --is-ancestor <fix commit> <A0 SHA>` exits 0) and
its tests ran in CI on `<A0 SHA>` with zero skips (the PB-7 step prints `PB-7 ROLE SEPARATION: GO`,
`scripts/ci/r6-role-test-cluster.sh:216@97d10c2c`). At `97d10c2c`: F-PB8-1 and F-PB8-2 merged; F1, F2, F3, F6 and the
atomic HF4 write not → **FAIL**.

### P4 — The PostgreSQL 16 minor is covered by the pinned baseline (PROD-RO)

```bash
r1 <<'SQL'
show server_version_num;
SQL
/usr/lib/postgresql/16/bin/psql --version
stat -c '%U:%G %a %F' /usr/lib/postgresql/16/bin/psql
```

Expected:
- the server answers `160015` or `160016`;
- the pinned client is of the **same minor as the server, and 16.15 or later** (the one client rule; abort #3);
- the client is `root:root 755 regular file`, not a symlink, with no group or other write anywhere up its directory
  chain (`scripts/lib/r6-migrate.sh:461-476@97d10c2c`).

**Why the minor matters.** Check 19 compares the runtime's surface with the base fixture, a fresh 16.15 initdb
(`base|160015`), adjusted by the reviewed deltas through `reviewed-through|160016`
(`tests/Fixtures/r6/pg16-runtime-baseline-deltas.txt:19-21@97d10c2c`). A server outside that range prints a NOTE and is
compared with the nearest known set, so any new catalog difference is DRIFT
(`app/Support/Database/DatabasePrivilegeCheck.php:1136-1144@97d10c2c`). A server that is not PostgreSQL 16 is CANNOT
VERIFY (`:158-161`).

**The preflight does not check the client version** (OD-R6-2 row A26 item 5 is open), so this manual check is the
only one.

**The server's minor is not its catalog's minor.** The delta file itself notes that a cluster whose binaries are
updated in place keeps the catalog its own initdb wrote. R6-C1, built from a dump, carries a fresh initdb catalog of
its own. Before the split, check 19 cannot run on production (section 3 V), so production's built-in surface is first
compared after F's commit. A difference there is a false DRIFT and forces rollback: the safe direction, but a lost
window. Gate A therefore needs one of these (not yet defined; section 15):
- a read-only comparison of production's `pg_catalog` and `information_schema` ACL surface with the baseline (a query
  pack, or a reviewed surface-only mode that needs no owner role);
- or the initdb minor, recorded from the cluster's creation evidence.

### P5 — `pg_stat_statements` 1.10, never moved (PROD-RO)

```bash
r1 <<'SQL'
select e.extname, e.extversion, n.nspname from pg_catalog.pg_extension e
join pg_catalog.pg_namespace n on n.oid = e.extnamespace order by 1;
SQL
```

Expected exactly: `pg_stat_statements|1.10|public` and `plpgsql|1.0|pg_catalog`. Any other extension is outside the
allowlist (`ALLOWED_EXTENSIONS`, `app/Support/Database/DatabasePrivilegeCheck.php:85@97d10c2c`); another version
changes the pinned surface (the baseline header pins `pg_stat_statements 1.10`). Placement in `public` is accepted by
the migration backstop (`app/Support/Database/MigrationConnection.php:289-317@97d10c2c`) and does not change a
surface line; **moving or updating the extension is not authorised** by this runbook.

### P6 — No other database carries runtime grants, or the owner has decided on each (PROD-RO)

```bash
r1 <<'SQL'
select s.deptype, count(*) from pg_catalog.pg_shdepend s
where s.refclassid = 'pg_catalog.pg_authid'::pg_catalog.regclass
  and s.dbid not in (0, (select oid from pg_catalog.pg_database where datname = pg_catalog.current_database()))
  and pg_catalog.pg_has_role('<runtime role>', s.refobjid, 'MEMBER')
group by 1 order by 1;
select count(*) from pg_catalog.pg_database
where datname not in (pg_catalog.current_database(), 'template0', 'template1', 'postgres');
SQL
```

Expected: the first query returns **no row**. The second is recorded: every such database (a restore target or a
rollback database, for example) is named in the approved forward's PUBLIC CONNECT/TEMPORARY revocation. A row in the
first query means the runtime owns or holds a privilege in another database: check 19 reports it as an extra
`object in another database|OTHER_DATABASE …` item, so it is DRIFT
(`app/Support/Database/RuntimePrivilegeSurface.php:272-277@97d10c2c`). It needs an owner decision before Gate A; a
backup or rollback database is **never** dropped by this procedure (CG-15).

### P7 — No role or database default beyond the three safe pins (PROD-RO)

```bash
r1 <<'SQL'
select s.setdatabase = 0 as every_database, s.setrole = 0 as every_role, cfg
from pg_catalog.pg_db_role_setting s cross join lateral pg_catalog.unnest(s.setconfig) as cfg
where s.setrole in (0, (select oid from pg_catalog.pg_roles where rolname = '<runtime role>'))
  and s.setdatabase in (0, (select oid from pg_catalog.pg_database where datname = pg_catalog.current_database()));
SQL
```

Expected: no row, or only `session_replication_role=origin`, `lo_compat_privileges=off`,
`standard_conforming_strings=on` (`SAFE_SETTINGS`, `app/Support/Database/DatabasePrivilegeCheck.php:88@97d10c2c`;
permitted lines, `RuntimePrivilegeSurface.php:406-412@97d10c2c`). Any other setting is DRIFT after provisioning and
needs an owner decision before Gate A.

### P8 — The pre-split state (PROD-RO)

```bash
r1 <<'SQL'
select count(*) filter (where pg_catalog.pg_get_userbyid(c.relowner) = '<runtime role>') as runtime_owned, count(*) as tables
from pg_catalog.pg_class c join pg_catalog.pg_namespace n on n.oid = c.relnamespace
where n.nspname = 'public' and c.relkind in ('r', 'p');
select count(*) from pg_catalog.pg_roles where rolname in ('<owner role>', '<migration login>');
select count(*) from pg_catalog.pg_largeobject_metadata;
SQL
stat /etc/dms-r6/migrator.conf
```

Expected:
- `runtime_owned` = `tables` > 0: split state 0 (`_dms_r6_split_sql`, `scripts/lib/r6-migrate.sh:429-445@97d10c2c`).
  Any mix of owners is "unknown", and every deploy is then refused (`:695-703`): stop.
- `0` roles.
- `0` large objects. Any large object needs an owner decision before Gate A: with `lo_compat_privileges=off`, a large
  object transferred to `<owner role>` breaks the runtime's `pg_dump`, which both the scheduled backup and the
  pre-deploy dump use.
- `stat` fails with `No such file or directory`: an absent switch reads as 0 (`:206-208`).

### P9 — The R6-B4 host preconditions (PROD-RO)

```bash
d=<app dir>; while :; do stat -c '%U:%G %a %n' "$d"; [ "$d" = / ] && break; d=$(dirname "$d"); done
grep -nE '^[[:space:]]*(passwd|group|initgroups):' /etc/nsswitch.conf
for a in <each account the isolation gate tests>; do env -i PATH=/usr/sbin:/usr/bin /usr/sbin/runuser -u "$a" -- true; echo "$a $?"; done
getent passwd <migration login>
```

Expected:
- every directory is owned by root and not group- or other-writable (`_dms_r6_trusted_ancestry`,
  `scripts/lib/r6-migrate.sh:91-104@97d10c2c`; the root-run probe checks the ancestry of `<app dir>`, `:537`);
- the name service lists only `files` and `systemd` for `passwd`, `group` and `initgroups` (`:112-130`). Check the
  leading-whitespace form by eye (F3);
- every gate account answers `0` (the gate canary, `scripts/verify-runtime-isolation.sh:567-575@97d10c2c`);
- `getent passwd <migration login>` prints nothing. Otherwise a local OS account named like the new login could
  peer-authenticate as it under the old `pg_hba` rules between F and the reload. The one exception: once HF1 has run,
  the migration OS account itself may carry that name.

### P10 — The deploy freeze holds (PROD-RO)

The freeze starts with the pre-state collection (IAR-0) and lasts until the owner closes it after the window (OD-R6-2
deploy freeze): no deploy, migration, provisioning or host change except the checklist's rows. Verify: the operator's
`status` action names `<deploy-id>` as the latest deploy, `verify <deploy-id>` answers `DEPLOY RUNNER OK`, and
`git -c safe.directory=<app dir> -C <app dir> rev-parse HEAD` is still `<A0 SHA>`.

### P11 — Backups verified, never assumed (PROD-RO)

1. **The last scheduled database backup completed.** Prove it from its own evidence (the service journal of that run
   and the file it produced), not from a timer's trigger time.
2. **The pre-window plain dump the checklist requires:**
   - **Pinned and hashed by root.** It is made under the checklist and pinned root-only in `<pin dir>`. Root computes
     its sha256 when it is made and records it in the restricted pack, as the deploy root-hashes its own dump
     (`scripts/deploy-vps.sh:400-414@97d10c2c`). Immediately before F, root re-checks it:
     `sha256sum -c <pin dir>/<pre-window dump>.sha256` → `OK`.
   - **Complete.** Its last line is `-- PostgreSQL database dump complete`
     (`tail -n 1 <pin dir>/<pre-window dump>`). It is also proven by its use: R6-C1 is built from it.
   - **Accepted by NSF-10, through a copy.** The verifier accepts only `.sql` paths under `storage/app/backups/deploy`
     (`config/backup_governance.php:15-19@97d10c2c`), so it reads a copy:
     - the copy lives in a dedicated subdirectory there, which the scheduled prune does not reach (it works at depth 1
       only, `scripts/backup-vps.sh:61-78@97d10c2c`);
     - it is written the way the deploy writes its own dump: root reads, the runtime writes (`deploy-vps.sh:408-414`).
       Root never writes inside `storage/` (rule 233);
     - its sha256 equals the pin's.

   ```bash
   ( cd <app dir> && umask 027 && exec runuser -u <runtime OS account> -- php artisan foundation:backup-verify \
       --path=storage/app/backups/deploy/<window subdir>/<pre-window dump> )
   ```

   Expected: `Decision: GO`, exit 0. Do not rely on the exit code alone:
   - `WATCH` exits 0 too (`app/Console/Commands/FoundationBackupVerifyCommand.php:8-14,25-33@97d10c2c`;
     `app/Services/Foundation/BackupVerificationService.php:111@97d10c2c`); WATCH and FAIL are both abort #4;
   - NSF-10 checks only the location, the extension, a minimum size of 1,024 bytes, freshness and a 4 KiB header sniff,
     so a truncated dump can still answer `GO`. The root digest and the completeness line are the proof.

   No restore into production is claimed by this runbook.

### P12 — Governance rows (OWN)

- **OD-R6-5:** the decision is recorded, names the approved OD-R6-2 checklist by sha256, and fixes the window (WITA).
- **Gate A:** every row is PASS.
- **Administrator path:** proven with `sudo -k; sudo -v` and the owner's password, typed by the owner and never
  recorded.
- **Held sessions:** open (section 3).
- **Sudo-independent recovery:** the question is decided (section 13).
- **BK-2 package-maker:** its database identity is recorded as NOT VERIFIED in the architecture document (section 7).
  It is either verified read-only (by reading its unit and its script; BK-2 is not run, rule 232) or explicitly waived
  by the owner, before the role change.

**None of these is inferred.**

## 5. The migration OS account (OD-R6-1)

### Specification

| # | Requirement | Enforced by | Read-only verification | Expected |
|---|---|---|---|---|
| M1 | its own uid: not 0, not the runtime's, no second account name with the same uid | `scripts/lib/r6-migrate.sh:137-152@97d10c2c` | `id -u <migration OS account>`; `getent passwd \| awk -F: -v u="$(id -u <migration OS account>)" '$3 == u' \| wc -l` | a non-zero uid; `1` |
| M2 | not a shared, system, build or administrator account (by name and by uid) | `:70,143-147`; the build and administrator accounts are added by `scripts/deploy-vps.sh:261-262@97d10c2c` | compare the name and uid with those accounts | different |
| M3 | no login shell | `r6-migrate.sh:153-157` | `getent passwd <migration OS account> \| cut -d: -f7` | `/usr/sbin/nologin` (or `/sbin/nologin`, `/bin/false`, `/usr/bin/false`) |
| M4 | a locked password | operator check only | `passwd -S <migration OS account> \| awk '{print $2}'` | `L` |
| M5 | no SSH key, and no home it owns (F1) | operator check only | `getent passwd <migration OS account> \| cut -d: -f6`; `test -e /nonexistent; echo $?`; for every `AuthorizedKeysFile` that `sshd -T` reports, no file for the account | `/nonexistent`; `1`; none |
| M6 | a primary group of its own: no other account has it as primary group, no second group name shares its gid, it has no other member | `r6-migrate.sh:171-176` | with `g=$(id -g <migration OS account>)`: `getent passwd \| awk -F: -v g="$g" '$4 == g' \| wc -l`; `getent group \| awk -F: -v g="$g" '$3 == g' \| wc -l`; `getent group "$g" \| cut -d: -f4` | `1`; `1`; empty (or only the account itself) |
| M7 | no supplementary group; never in `<runtime group>` (primary or supplementary, compared by number) | `r6-migrate.sh:158-170` | `id -G <migration OS account>`; `id -g <migration OS account>` | the same single gid; not the runtime gid |
| M8 | no sudoers entry | operator check only | `sudo -l -U <migration OS account>` (from the held root shell); `grep -rl -- '<migration OS account>' /etc/sudoers /etc/sudoers.d` | "… is not allowed to run sudo …"; no file |
| M9 | nothing of it outlives a step: no process (effective or real uid), no cron, at or linger entry, no file of its uid or gid in a shared writable directory, no database session | `r6-migrate.sh:375-422` (F1 widens the directory set) | `pgrep -u <uid>; pgrep -U <uid>` (exit 1 each); for each of `/var/spool/cron/crontabs /var/spool/cron/atjobs /var/lib/systemd/linger`: `find <dir> -mindepth 1 -maxdepth 1 -user <uid>` and `test -e <dir>/<migration OS account>; echo $?`; `find / -xdev \( -uid <uid> -o -gid <gid> \) -print` per local file system; R1: `select count(*) from pg_catalog.pg_stat_activity where usename = '<migration login>';` | no process; no output and `1` for each directory; no file; `0` |
| M10 | it cannot read the environment file, `bootstrap/cache/config.php` or any private path, cannot write `bootstrap/cache` or `storage`, and can read `artisan` and `vendor/autoload.php` | `r6-migrate.sh:711-733` | `env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin runuser -u <migration OS account> -- test -r <app dir>/<path>; echo $?` (and `test -w`) | `1` for every forbidden read or write; `0` for the two code files |
| M11 | the host lists local accounts only | `r6-migrate.sh:112-130` (F3 open) | P9 | `files`/`systemd` only |

"System account" in the code's refusal means the named shared accounts of `_dms_r6_shared_accounts`, not a uid
range.

### Creation (PROD-W, window step HF1, only from the staged host script)

The form follows the repository's own identity pattern (`scripts/provision-deploy-identities.sh:134@97d10c2c`; the
R6-B4 tests model the account as `…::/nonexistent:/usr/sbin/nologin`):

```bash
useradd --system --user-group --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin <migration OS account>
```

Before it runs, the name (and, if the change set fixes them, the uid and gid) must be absent from all four account
databases (the HF1 row of section 11). `--system` allocates no subordinate id range and leaves the password locked.
The exact form, and every file it changes, are fixed by the approved change set (OD-R6-2 row A8) and rehearsed on
SYN-VM. Then run M1–M11. No password is set, no key is installed, no sudoers file is written, no group membership is
added, ever.

## 6. PostgreSQL authentication

**Target.** The migration login authenticates **only** by local peer from `<migration OS account>`, through a map;
every TCP attempt is rejected. `pgsql_migrate` refuses a password and any TCP session on its own side as well
(`app/Support/Database/MigrationConnection.php:149-151,244-246@97d10c2c`).

```text
# pg_ident: exactly one line for the map
<map name>    <migration OS account>    <migration login>

# pg_hba: the bootstrap superuser's rule stays unchanged and first; these lines come before any line that could match <migration login>
local   <application database>   <migration login>                peer map=<map name>
local   all                      <migration login>                reject
host    all                      <migration login>   0.0.0.0/0    reject
host    all                      <migration login>   ::/0         reject
```

`host` matches every TCP connection, with or without SSL. The `local all … reject` line is defence in depth (the
database privileges already deny other databases); whether it is used is fixed by the approved change set.

### Steps (PROD-W, window steps HF2–HF3)

1. **Before installing:** the live `pg_hba` and `pg_ident` files, and every file they include, still equal their IAR-0
   record (`sha256sum -c <window dir>/hba-ident-pre.sha256` → `OK` for each; the paths come from `show hba_file`,
   `show ident_file` and `pg_hba_file_rules.file_name`). Then install the staged files (sha256 checked first) and keep
   content copies of the originals.
2. **Validate the files on disk before any reload.** These views read the files, not the loaded rules; `rule_number`
   orders the rules across included files (PostgreSQL 16):

   ```bash
   r1 <<'SQL'
   select count(*) from pg_catalog.pg_hba_file_rules where error is not null;
   select count(*) from pg_catalog.pg_ident_file_mappings where error is not null;
   select map_name, sys_name, pg_username from pg_catalog.pg_ident_file_mappings where map_name = '<map name>';
   select rule_number, type, database, user_name, address, auth_method, options
     from pg_catalog.pg_hba_file_rules where '<migration login>' = any(user_name) order by rule_number;
   select count(*) from pg_catalog.pg_hba_file_rules r
    where r.rule_number < (select min(rule_number) from pg_catalog.pg_hba_file_rules where '<migration login>' = any(user_name))
      and ('all' = any(r.user_name)
           or exists (select 1 from pg_catalog.unnest(r.user_name) u where u like '+%' or u like '/%' or u like '@%'));
   SQL
   ```

   Expected:
   - `0` and `0`: no error in either file;
   - exactly one map row: `<map name>|<migration OS account>|<migration login>`;
   - the four rules above, with `peer` and `{map=<map name>}` first and three `reject` after it;
   - `0`: no earlier `all`, group, regular-expression or file entry can capture the login.

   The superuser's rule is the first rule and equals its copy.
3. **Any non-zero error count or other difference is abort #7: stop** (section 14). Do not reload; nothing is changed
   further. F has already committed at this point (section 3 order), so the only permitted mutation is the
   checklist's exact inverse, whose host inverse restores these files from their copies. Anything else, including
   restoring the copies and continuing the forward, is an owner decision.
4. **Before the reload, prove that nothing else is pending.** A reload also applies every pending `postgresql.conf`
   or `ALTER SYSTEM` change, so:
   - the server configuration files, and every file they include, equal the IAR-0 manifest;
   - `r1 <<<'select count(*) from pg_catalog.pg_file_settings where error is not null;'` → `0`;
   - the rows of
     `select name, sourcefile, sourceline, applied from pg_catalog.pg_file_settings where not applied order by name, seqno;`
     equal the IAR-0 record. A row can show `applied = f` only because a later entry of the same name overrides it;
     any other row is a stop.

   Then reload: `pgsu -- -At -c 'select pg_catalog.pg_reload_conf()'` → `t`. Re-run the R1 probe (section 3).
5. **Authentication tests** (the roles exist since F):
   - **positive:** MG (section 3) → `t|t|t|t`;
   - **wrong OS account:** the MG hop with `runuser -u <runtime OS account>` instead →
     `FATAL:  Peer authentication failed for user "<migration login>"`, exit 2;
   - **TCP:** the MG hop with `PGHOST=127.0.0.1` →
     `FATAL:  pg_hba.conf rejects connection … user "<migration login>" …`, exit 2;
   - **bare login:** the MG hop with `PGOPTIONS='-c default_transaction_read_only=on'` and
     `select has_schema_privilege('public', 'CREATE');` → `f` (`MigrationConnection.php:260-262@97d10c2c`).

   Then M9. Any unexpected answer is a stop.

## 7. The role layout and its SQL

### Target layout and the check that proves each element

| Element | Target | Proven by |
|---|---|---|
| `<owner role>` | NOLOGIN; no SUPERUSER, CREATEDB, CREATEROLE, REPLICATION, BYPASSRLS; owns schema `public` and every application object in it | `MigrationConnection.php:206-262,277-327@97d10c2c` (owner cannot log in, no elevated attribute; nothing in `public` owned by another role after a migration); apply refuses while a table or sequence is foreign-owned (`FoundationDbPrivilegeApplyCommand.php:193-195,225-232@97d10c2c`) |
| `<migration login>` | LOGIN, no password, no elevated attribute; member of `<owner role>` WITH INHERIT FALSE, SET TRUE, ADMIN FALSE; cannot create in `public` itself | `MigrationConnection.php:206-262@97d10c2c` |
| `<runtime role>` | LOGIN; no elevated attribute; never a member of `<owner role>`; member of exactly `pg_read_all_stats` and `pg_read_all_settings` WITH INHERIT TRUE; owns nothing in any database; USAGE on `public`, no CREATE anywhere, no TEMPORARY; exactly its class grants | checks 1–5, 14, 19 (`DatabasePrivilegeCheck.php:24-62,77@97d10c2c`; expected set `RuntimePrivilegeSurface.php:307-362@97d10c2c`) |
| application database | owned by `<bootstrap superuser>` (N-9); no CREATE or TEMPORARY for PUBLIC; CONNECT for the runtime and the migration login | checks 5 and 6 (`DatabasePrivilegeCheck.php:627-662@97d10c2c`) |
| every other database | PUBLIC CONNECT and TEMPORARY revoked (template0 keeps its default; it accepts no connection) | check 5 (`:644-655`), check 19 permitted set (`RuntimePrivilegeSurface.php:401-403@97d10c2c`) |
| guard functions | owned by `<owner role>`, not SECURITY DEFINER, plpgsql, `proconfig` exactly `search_path=pg_catalog, pg_temp`, body sha256 as pinned; every guard trigger present and firing | check 7/11 (`DatabasePrivilegeCheck.php:94,664-733@97d10c2c`; pins `config/runtime_privilege_classes.php:52-90@97d10c2c`) |
| default privileges | after the forward, `pg_default_acl` has **zero rows** (OD-R6-2); the checks accept zero rows or the bounded floor | check 15 (`DatabasePrivilegeCheck.php:82,1088-1104@97d10c2c`), permitted set (`RuntimePrivilegeSurface.php:413-417@97d10c2c`) |
| runtime class grants | exactly the registry's class per table and column; sequences USAGE, SELECT | check 4; `foundation:db-privilege-apply` |

PB-7 is the synthetic model of this layout on a fresh cluster
(`scripts/ci/r6-role-test-cluster.sh:122-142,178-204@97d10c2c`). It is **not** the production SQL:
- production starts from objects the runtime owns and needs an ownership transfer; the CI model creates the objects as
  the owner from the start;
- PB-7 never exercises the zero-row default-privilege state. R6-C1 must.

### How the SQL is produced (never typed by hand)

1. The forward **F** and its exact inverse **T** are written by the OD-R6-2 generator **G** from IAR-0 and the
   approved change set (A8), off the production host, once.
2. F and T are linted by **L**, an allowlist of statement forms:
   - one object per statement, and schema-qualified names;
   - `CREATE ROLE` without `PASSWORD`;
   - always rejected: `REASSIGN OWNED`, `DROP OWNED`, `ALTER SYSTEM`, `DISABLE TRIGGER`, any setting of
     `session_replication_role`, `COPY` and DML.
3. They are rehearsed on R6-C1 (a disposable cluster whose pre-state digest equals IAR-0's), reviewed, and their
   sha256 recorded. The staged files are the rehearsed files, byte for byte.
4. If F embeds the runtime grants, it embeds **only** the grant and revoke lines of
   `foundation:db-privilege-apply --print-sql` at `<A0 SHA>`. It never embeds that output's header, `BEGIN`, the two
   `SET LOCAL` lines, its `DO $guard$` block or `COMMIT` (`app/Support/Database/RuntimeGrantPlan.php:201-217@97d10c2c`;
   that block raises unless the session is `<owner role>`).

### What F contains (the change set decides the exact list)

- **Session settings first:** F's first three statements are `SET LOCAL lock_timeout`, `SET LOCAL statement_timeout`
  (the checklist's values) and `SET LOCAL search_path = pg_catalog, pg_temp`. The embedded grant lines drop
  `--print-sql`'s own timeouts, so without these F could wait indefinitely behind a session's lock.
- **Roles:** `CREATE ROLE` for `<owner role>` (NOLOGIN) and `<migration login>` (LOGIN), each with explicit `NOSUPERUSER
  NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS` and no password.
- **Memberships:** `<migration login>` in `<owner role>` WITH INHERIT FALSE, SET TRUE, ADMIN FALSE; `<runtime role>` in
  `pg_read_all_stats` and in `pg_read_all_settings`, each WITH INHERIT TRUE.
- **Ownership transfer**, object by object (`ALTER <kind> <qualified name> OWNER TO <owner role>`), schema `public`
  included; the application database's owner set to `<bootstrap superuser>`. `pg_stat_statements`' members are not
  touched (P5).
- **Schema `public`:** `REVOKE CREATE ON SCHEMA public FROM PUBLIC`; `GRANT USAGE ON SCHEMA public TO <runtime role>`.
- **Database privileges:** `REVOKE CREATE, TEMPORARY ON DATABASE <application database> FROM PUBLIC`; CONNECT for
  `<runtime role>` and `<migration login>`; `REVOKE CONNECT, TEMPORARY … FROM PUBLIC` on **every** other database that
  accepts connections (P6).
- **Guard functions:** `ALTER FUNCTION <guard> SET search_path = pg_catalog, pg_temp` for every one, exactly that
  value.
- **Default privileges:** every IAR-0 row removed (zero rows after F).
- **The runtime class grants:** either the embedded lines, or a staged `--apply` after HF3 (section 3 order).
- **Not in F:** a revocation of any PostgreSQL built-in PUBLIC grant, of a guard function's PUBLIC EXECUTE or of a row
  type's PUBLIC USAGE; any role or database setting beyond IAR-0; any extension change; any trigger state change. Each
  of these would make check 19 DRIFT (section 9).

**Running F.** F runs as **one transaction**, with two assertions: before it, the catalog digest equals IAR-0; after
it, the digest equals the rehearsed post-state. It is run through the held root shell, tagged so that W0 can find its
backend (section 11). Gate B has already proven that no backup run and no other client session is active, and that no
session is `idle in transaction`.

```bash
sha256sum -c <window dir>/<F>.sha256
pgsu PGAPPNAME='<window tag>' -- --single-transaction -f - < <window dir>/<F>
```

Any error rolls the whole transaction back (section 11).

### The runtime grants and the privilege check

- **The apply.** `foundation:db-privilege-apply --apply` executes only on `pgsql_migrate` as `<owner role>`, in one
  transaction that re-checks the grants and rolls back on any difference
  (`app/Console/Commands/FoundationDbPrivilegeApplyCommand.php:56-57,169-223@97d10c2c`). In the window its effect comes
  from the vehicle the approved checklist stages: the embedded lines in F, or a staged `--apply` after HF3. Afterwards
  every switch-1 deploy runs it as the migration account (`scripts/lib/r6-migrate.sh:928-931@97d10c2c`). A staged
  `--apply` can be repeated: a second apply changes nothing (`scripts/ci/r6-role-test-cluster.sh:209-211@97d10c2c`).
  F cannot be repeated (it creates roles).
- **The grant dry run is BLOCKED** outside a deploy (section 3 V). It would answer `objects_to_change: 0`,
  `objects_not_owned_by_the_owner_role: 0` and `apply_would_refuse: false`
  (`FoundationDbPrivilegeApplyCommand.php:133-163@97d10c2c`). A MATCH through V proves the same facts: check 4 requires
  every class exactly, and check 3 requires that the runtime owns nothing.
- **The privilege check is BLOCKED** until V is released (section 3 V). Through V, the expected result is:
  - `RUNTIME IDENTITY: MATCH (…)` first;
  - every check a `PASS` line, then `DB PRIVILEGE CHECK: MATCH`, then `R6 PRIVILEGE VERIFY: MATCH`, exit 0;
  - among the `PASS` lines, check 19's `PASS  the runtime's privilege surface equals the expected set exactly: the
    pinned PostgreSQL 16 baseline, the registry and the layout (R6-B3c)` (`DatabasePrivilegeCheck.php:1126@97d10c2c`),
    and N5's `PASS  every foreign key of a table that is not FULL_DML and has no guard trigger is RESTRICT or NO ACTION
    on update and on delete (round 2, N5; OD-N5-3)` (`:1161`).

  Exit 1 (DRIFT), exit 2 (CANNOT VERIFY), an identity MISMATCH or UNKNOWN, or a `NOTE` about the server's minor is a
  stop. A foreign-key action of that kind is no longer a `NOTE`: since N5 (#717, owner decision OD-N5-3) it is a `FAIL`
  line and DRIFT (`:1128-1161`).

## 8. The host switch file

| Property | Rule (as `scripts/lib/r6-migrate.sh@97d10c2c` enforces it) |
|---|---|
| Path | `/etc/dms-r6/migrator.conf`, fixed in code (`:51`), never taken from the environment or the environment file; the constants are made read-only after sourcing (`:77-84`; `scripts/deploy-vps.sh:260`, `scripts/rollback-vps.sh:301`) |
| Absent | reads as switch 0: today's behaviour (`:206-208`) |
| Type | a regular file, not a symlink; opened once and the open file is checked (`:209-221`) |
| Owner and mode | owner uid 0 (`_dms_r6_trusted_uid`, `:55`); the code accepts any mode without group write, group execute or any bit for others (`mode & 037` = 0, `:223-227`), and does not check the group. **This runbook requires exactly `root:root 0600`** |
| Directories above | every directory up to `/` owned by root and not group- or other-writable, unless sticky (`:228-232`, `:91-104`). This runbook requires `/etc/dms-r6` as `root:root 0700` |
| Format | read, never sourced: blank lines and `#` comments; otherwise `KEY=value` (`:236-253`) |
| Keys | only `DMS_R6_MIGRATOR DMS_R6_MIGRATION_OS_USER DMS_MIGRATE_SOCKET_DIR DMS_MIGRATE_PORT DMS_MIGRATE_DATABASE DMS_MIGRATE_USERNAME DMS_MIGRATE_OWNER_ROLE DMS_PRIVILEGE_RUNTIME_ROLE` (`:67`); each at most once (`:244-247`) |
| Values | non-empty, only `[A-Za-z0-9_./-]` (`:249-251`); `DMS_R6_MIGRATOR` is `0` or `1` (`:255-259`); with `1` every key is required (`:261-266`), the socket directory absolute and the port numeric (`:267-268`). **The reader checks shape, not content:** a well-formed wrong value, or a file cut short inside its last value, is accepted |
| Socket | its directory is given by its own canonical path (`readlink -f` equals it, `:283-287`); on a Debian-family host that is `/run/postgresql`, and `/var/run/postgresql` is refused because `/var/run` is a symlink. The socket is owned by `<PostgreSQL OS account>` (`:293-302`). The directory is owned by root or that account and is not other-writable; it may be group-writable only when its group's gid is in neither `id -G <migration OS account>` nor `id -G <runtime OS account>` (`:308-315`; the packaged Debian directory is group-writable and setgid, and passes when neither account is in its group). Its ancestors are owned by root or that account and are not group- or other-writable unless sticky (`:304-307`) |
| A refusal | NOT GO before the deploy's first mutation (`scripts/deploy-vps.sh:252-266@97d10c2c`); the preflight changes nothing except that it kills a lingering process of the migration account before refusing (`r6-migrate.sh:379-395`). Since D-16 the preflight also refuses, for every switch value, a database URL in the deploy's environment, any `DB_URL` line in the environment file that is not a bare empty assignment, or a URL in the live compiled configuration (`:784-802`, called at `:836`). An untrusted file also makes the rollback guard refuse every target (`:971`) |

**The runtime-role value: checked in the merged code, not yet on production.** The preflight proves the socket,
port, database, login and owner role through the migration connection
(`scripts/lib/r6-migrate.sh:583-604@97d10c2c`). The migrate step uses `DMS_PRIVILEGE_RUNTIME_ROLE` in the apply's
allowlist (`:900`) and in the final check (`:949`). Without F-PB8-2, a well-formed wrong value naming another plain
login:
- passes the apply's own guard (`FoundationDbPrivilegeApplyCommand.php:175-182@97d10c2c`);
- has that role's class grants applied and committed;
- is caught only by the final check (CANNOT VERIFY), after the grants, and the deploy ends NOT GO.

F-PB8-2 (P3; owner directive 2026-11-30 §7) is merged at `97d10c2c` and closes this in the code: nothing is migrated
or granted unless the value is the runtime's actual login acting as itself (`session_user` and `current_user`):
- in the preflight, before the first mutation, through the root-run read-only probe (`_dms_r6_runtime_role_check`,
  `scripts/lib/r6-migrate.sh:653-674@97d10c2c`, called at `:842`). It runs the probe in strict mode, so a `DB_URL`
  line or value in the environment file refuses as well (review L-2; D-16 reuses the same check);
- in the migrate step, before `migrate` and any grant, by comparing digests from
  `foundation:db-privilege-check --session-identity` run as the runtime (`:915-921`).

Production (`417d788c`) carries none of it, so P3 requires its release before the switch is ever 1. Two further
controls stay:
- the read-back below proves the content, not only the shape;
- V (once released) proves the value: it feeds the check from the file, its `RUNTIME IDENTITY:` line answers first
  (section 3 V), and the check itself refuses unless the session's login equals the configured runtime role
  (`DatabasePrivilegeCheck.php:135-137@97d10c2c`).

Content with switch 1 (placeholders only here):

```text
# R6-B4 host switch for the migrator (scripts/lib/r6-migrate.sh). Written only at OD-R6-2 step HF4.
DMS_R6_MIGRATOR=1
DMS_R6_MIGRATION_OS_USER=<migration OS account>
DMS_MIGRATE_SOCKET_DIR=<PostgreSQL socket dir>
DMS_MIGRATE_PORT=<port>
DMS_MIGRATE_DATABASE=<application database>
DMS_MIGRATE_USERNAME=<migration login>
DMS_MIGRATE_OWNER_ROLE=<owner role>
DMS_PRIVILEGE_RUNTIME_ROLE=<runtime role>
```

**The switch must agree with the database** (`_dms_r6_state_agrees`, `scripts/lib/r6-migrate.sh:695-703@97d10c2c`; checked in the preflight `:846` and
again in the migrate step `:877-878`):

| Switch | Split state (runtime owns every table = 0; none = 1) | Deploy |
|---|---|---|
| absent or 0 | 0 | runs today's runtime migrate, unchanged |
| absent or 0 | 1 | refused: "the migrator switch is off but the database is already split" |
| 1 | 0 | refused: "the database is not split yet (R6-D comes first)" |
| 1 | 1 | migrates as the migration account through `pgsql_migrate`, applies the grants, checks MATCH |
| any | unknown (a mix, or unreadable) | refused |

**When to set the switch to 1:** only after R6-D is verified. In OD-R6-2 terms that is step HF4, after the post-forward
digest and the SQL and host verification of W2 part 1, and before the application restarts.

Consequences:
- between F's commit and HF4 every deploy is refused, which is safe while frozen;
- after the inverse, the switch returns to its recorded pre-state (absent), or every deploy is refused.

The staged HF4 step writes the file atomically: a temporary file in `/etc/dms-r6`, fsync, rename (P3).

**Read-back after HF4** (PROD-W, read-only; counts only, no value printed):

```bash
stat -c '%U:%G %a %F %n' /etc/dms-r6 /etc/dms-r6/migrator.conf
( cd /etc/dms-r6 && sha256sum -c <window dir>/migrator.conf.sha256 )
grep -vE '^(#|$)' /etc/dms-r6/migrator.conf | cut -d= -f1 | sort | uniq -c
grep -cx 'DMS_R6_MIGRATOR=1' /etc/dms-r6/migrator.conf
grep -cxFf <window dir>/migrator.conf.expected-lines /etc/dms-r6/migrator.conf
readlink -f <PostgreSQL socket dir>
```

Expected:
- `root:root 700 directory` and `root:root 600 regular file`;
- `migrator.conf: OK`: the installed file equals the rehearsed staged file, whose digest is recorded;
- eight keys, each with count `1`;
- `1`;
- `8`: every `KEY=value` line equals the restricted pack's expected line;
- the configured socket directory, unchanged.

## 9. Verification after provisioning

Run in this order; record every output in the restricted pack. Any unexpected result is an abort (section 14). Inside
the window, the owner's W3 rule applies: any W1 or W2 FAIL means rollback, without diagnosing first. **Steps 3, 4 and
the runtime side of step 6 are BLOCKED until F-PB8-1 is released** (merged at `97d10c2c`; section 3 V), so W2 cannot
pass today.

1. **Post-forward digest** (W1): F's postcondition passed, and the catalog digest from a new session equals the
   rehearsed post-state.
2. **Split state**, read-only through R1 with the P8 query: `runtime_owned` = `0` and `tables` > 0 (split state 1);
   `<owner role>` and `<migration login>` exist.
3. **Grant dry run: BLOCKED** (section 7).
4. **Privilege check through V: BLOCKED.** Expected once released: `RUNTIME IDENTITY: MATCH (…)`,
   `DB PRIVILEGE CHECK: MATCH` with check 19 PASS, `R6 PRIVILEGE VERIFY: MATCH`, exit 0 (section 7).
5. **Authentication** (section 6 step 5): all four answers as expected; then M9.
6. **The preflight, verified dry** (after the switch is set to 1, before any deploy). The repository has no standalone
   preflight entry point, so its checks (`dms_r6_preflight`, `scripts/lib/r6-migrate.sh:831-848@97d10c2c`, in that
   order) are re-proven one by one, read-only:

   | Preflight function (`scripts/lib/r6-migrate.sh@97d10c2c`) | Read-only proof | Expected |
   |---|---|---|
   | `dms_r6_switch_read` (`:185-190`) | the section 8 read-back, M1–M8 and M11 | as stated |
   | `_dms_r6_db_url_guard` (D-16; `:784-802`) | none: it reads the environment file and the compiled configuration, which this runbook never reads or prints by hand. Its authoritative run is the first deploy's preflight; since #726 V runs the same guard (section 3 V), and V stays BLOCKED until it is released and rehearsed | — |
   | `_dms_r6_socket_check` (`:281-317`) | `readlink -f <PostgreSQL socket dir>`; `stat -c '%U %G %a %F' <PostgreSQL socket dir> <PostgreSQL socket dir>/.s.PGSQL.<port>`; `id -G <migration OS account>`; `id -G <runtime OS account>`; the P9 ancestry loop started at the socket directory's parent | as the section 8 socket row states |
   | `_dms_r6_no_migrator_process` (`:375-422`) | M9 | nothing |
   | `_dms_r6_migrator_isolated` (`:711-733`) | M10 | as stated |
   | `_dms_r6_runtime_role_check` (F-PB8-2; `:653-674`) | V's `RUNTIME IDENTITY:` line, fed from the file (**BLOCKED** until V is released) | `RUNTIME IDENTITY: MATCH (…)` |
   | `_dms_r6_migration_connection_check` (`:583-604`), compared as the migrate step compares it (`:908-914`) | **runtime side** (**BLOCKED** outside a deploy): the runtime's `foundation:db-privilege-check --identity` line. **Migration side:** MG with the query below. Compare the two in the shell (`[ "$r" = "$m" ] && echo same-instance`) without printing either | `same-instance`, and the positive MG test `t\|t\|t\|t` |
   | `_dms_r6_state_agrees` (`:695-703`) | step 2 and the switch read-back | split state 1 and `DMS_R6_MIGRATOR=1` |

   The migration side computes the same digest as `DatabasePrivilegeCheck::identity()`
   (`app/Support/Database/DatabasePrivilegeCheck.php:237-247@97d10c2c`):

   ```sql
   select 'identity=' || pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(
     'r6-b4-identity|' || (select s.system_identifier from pg_catalog.pg_control_system() s)::text
     || '|' || extract(epoch from pg_catalog.pg_postmaster_start_time())::bigint::text
     || '|' || pg_catalog.current_database()::text, 'UTF8')), 'hex');
   ```

   Then M9 again. The authoritative run of `dms_r6_preflight` is the first deploy after the freeze ends. It refuses
   before its first mutation if any of these fails (`scripts/deploy-vps.sh:252-266@97d10c2c`).
7. **Isolation gate** (read-only):

   ```bash
   bash <app dir>/scripts/verify-runtime-isolation.sh --app-dir <app dir> \
     --identity-file <app dir>/deploy/runtime-identity.conf \
     --additional-forbidden-users <migration OS account> --require-host
   ```

   Expected: exit 0, no `FAIL`, and no `SKIP` for complete account enumeration. In particular:
   - `no other account has '<runtime group>' as its primary group` and `no other group name shares the gid of
     '<runtime group>'` (`scripts/verify-runtime-isolation.sh:217-238@97d10c2c`);
   - `<path> carries no extended ACL` for every private path (`:479-493`). The release removes extended ACLs inside the
     declared private trees only (`scripts/lib/runtime-privsep.sh:374-375@97d10c2c`);
   - for `<migration OS account>`: the canary passes, and the account cannot read the environment file, cannot read or
     traverse any private path, and cannot read `bootstrap/cache/config.php` (`scripts/verify-runtime-isolation.sh:567-609@97d10c2c`).

   The deploy and the rollback add the account to the forbidden list only while the switch is 1
   (`scripts/deploy-vps.sh:651`, `scripts/rollback-vps.sh:532-539@97d10c2c`).
8. **The owner's read-only R6-A pack** ([database-least-privilege-r6](../architecture/database-least-privilege-r6.md),
   section 9), run as the architecture document prescribes. Expected:
   - every runtime attribute false except login (inherit as recorded);
   - no membership in `<owner role>`;
   - zero objects owned by the runtime;
   - zero UPDATE, DELETE or TRUNCATE on append-only tables;
   - every guard trigger `tgenabled = 'O'`.

   Then smoke (W2 part 2).
9. **After the window** (the watch): the next scheduled backup completed, proven as P11 item 1 states, and the deploy's
   pre-deploy dump (`scripts/deploy-vps.sh:400-414@97d10c2c`) succeeds at the first deploy after the freeze. Both run
   with the runtime's credentials, after the ownership transfer.

### False-DRIFT behaviours (safe direction)

The check fails closed: each of these makes it report DRIFT although the state grants nothing extra or is a
hardening. None is fixed by editing the check, the baseline or the registry in the window. Each is avoided by the
approved forward; if one appears, **stop** (section 14).

| Behaviour | What the check prints | Meaning |
|---|---|---|
| a hardening `REVOKE` of a PostgreSQL built-in PUBLIC grant (a `pg_catalog` function, a language, a system view) | `surface: missing <baseline line>` | the pinned baseline line is required; removing it is a reviewed baseline change, not a provisioning step |
| `REVOKE` of a guard function's PUBLIC EXECUTE or of a table row type's PUBLIC USAGE | `surface: missing function\|public.<guard>()\|EXECUTE\|PUBLIC\|NO` or `type\|public.<table>\|USAGE\|PUBLIC\|NO` | the expected set requires these PostgreSQL defaults (`RuntimePrivilegeSurface.php:350-361@97d10c2c`); a trigger function cannot be called directly |
| the runtime's CONNECT on the application database, or its USAGE on `public`, held only through PUBLIC | `surface: missing database\|CURRENT_DATABASE\|CONNECT\|RUNTIME\|NO` or `surface: missing schema\|public\|USAGE\|RUNTIME\|NO` | the expected set requires both as direct grants (`RuntimePrivilegeSurface.php:367-368@97d10c2c`) |
| `pg_stat_statements` at a version other than 1.10 | extra or missing extension-member lines | the baseline pins 1.10 (P5) |
| monitoring memberships other than exactly the two, WITH INHERIT TRUE | `surface: missing membership\|pg_read_all_stats\|INHERIT\|RUNTIME\|NO` (or an extra membership); check 2 also flags a SET-only membership | D-Q1 allows exactly these two, inherited; SET is optional |
| a default-privilege row that narrows a built-in default and lists the entries it keeps (for example PUBLIC EXECUTE on new functions), or any default privilege beyond the floor | `surface: extra default privilege\|…` and check 15 | the forward leaves zero rows |
| a role or database default beyond the three safe pins | `surface: extra role setting\|…` | P7 |
| a redundant direct grant to the runtime that duplicates a PUBLIC default (for example USAGE on `pg_catalog`) | `surface: extra …\|RUNTIME\|…` | the surface is exact; a duplicate is an extra item |
| PUBLIC CONNECT or TEMPORARY left on `postgres`, `template1` or another database, or PUBLIC TEMPORARY on the application database | `surface: extra database\|…\|PUBLIC\|NO` and check 5 | the forward revokes them on every other database |
| a runtime grant or ownership in another database | `surface: extra object in another database\|OTHER_DATABASE …` | P6 |
| a server minor outside `160015`–`160016`, or a catalog written by an older initdb | a `NOTE` about the minor, or DRIFT on any built-in difference | P4; a new minor needs a reviewed delta PR |

The reverse is also accepted by design: the runtime can always make the check report DRIFT (for example by creating a
large object it then owns). That stops a deploy, the safe direction; it never yields a false MATCH
(`DatabasePrivilegeCheck.php:64-66@97d10c2c`).

## 10. Rollback

1. **A code rollback never undoes roles.** `scripts/rollback-vps.sh` rolls code back only (CG-15); the layout, the
   memberships and the switch stay.
2. **While split, a code rollback below R6-B4 is refused.** The guard (`scripts/lib/r6-migrate.sh:968-986@97d10c2c`,
   called at `scripts/rollback-vps.sh:294-305@97d10c2c`):
   - reads the switch first; an untrusted file refuses every target;
   - allows a target that carries `scripts/lib/r6-migrate.sh`;
   - refuses when the switch is 1;
   - otherwise probes the split state read-only, without application code;
   - refuses before the backup and the checkout.

   Such a target would migrate as the runtime, which can no longer create anything. Note: the guard runs after the
   rollback's privilege-separation preflight and trust check (`rollback-vps.sh:267,271@97d10c2c`), not before every
   mutation (OD-R6-2 row A12 item 1 is open).
3. **The privilege inverse is OD-R6-2's exact inverse, never improvised.** It is one transaction, run through `pgsu`
   with `PGAPPNAME='<window tag>'` exactly like F:
   - **T1** reverses every difference inside the digest scope: owners, ACL entries with their grantors, default
     privileges, memberships, function settings, role and database settings, database grants;
   - **T2** then drops exactly the roles R6-D created, each behind a guard;
   - its precondition is "digest = post-state", its postcondition "digest = IAR-0".

   **The host inverse**, in the checklist's order around T:
   - the switch file returns to its recorded pre-state (absent);
   - `pg_hba` and `pg_ident` are restored from their copies, validated, reloaded, and the R1 probe re-run;
   - `<migration OS account>` is removed, only after proving that it owns no file and runs no process.

   **Order on a rollback:**
   1. the client stop is re-established;
   2. the switch is restored;
   3. T;
   4. the authentication files;
   5. the account;
   6. the manifest is compared;
   7. the post-inverse state is proven (digest = IAR-0; the restore tooling classifies the cluster as pre-split;
      smoke);
   8. the client restore.
4. **Not an inverse:**
   - `foundation:db-privilege-apply --print-sql --rollback` only prints, and covers only the runtime grants' inverse,
     without the grantor (`FoundationDbPrivilegeApplyCommand.php:23-24,52-53@97d10c2c`;
     `RuntimeGrantPlan.php:30-33@97d10c2c`).
   - `REASSIGN OWNED` moves ownership only, and also reassigns the databases the role owns. It is an emergency fallback
     under the owner's NEITHER procedure, with its residual difference recorded, and never the rollback.
   - The architecture document's REASSIGN-based outline
     ([database-least-privilege-r6](../architecture/database-least-privilege-r6.md), section 8) is superseded for
     execution by the OD-R6-2 exact inverse.
5. **Validity.** T is valid only while production's digest equals the post-state. After the first change inside the
   digest scope (for example the first switch-1 deploy that migrates), only a forward fix or the owner's fallback
   remains; a post-window inverse needs the checklist's mini Gate B first.

## 11. Interrupted execution

"Detect" commands are read-only. A reboot at any point goes to the checklist's after-reboot procedure first, then to
W0. That procedure re-establishes the client stop, the locks and the held sessions; it runs only under the approved
checklist.

Column "Without a new owner decision" applies the definition of stop (section 14):
- before F has committed, nothing further;
- after F has committed, only the exact inverse.

Column "Options the owner may order" lists what the owner can choose; the operator never picks one alone.

**W0 (state classification) begins with the orphan check.** A client lost while F or T runs, or while COMMIT is in
flight, can leave the backend running, holding locks, and possibly still committing. Before the digest is read, all of
these must answer `0`:

```bash
r1 <<'SQL'
select count(*) from pg_catalog.pg_stat_activity where application_name = '<window tag>';
select count(*) from pg_catalog.pg_locks where not granted;
select count(*) from pg_catalog.pg_prepared_xacts;
SQL
```

A non-zero answer means wait and re-read. Ending a backend is a mutation and an owner decision. Only after three
zeros is the digest read from a new session (PRE = IAR-0, POST = post-state, or NEITHER), with both split
definitions: whether the owner role exists, and the split state of P8.

| Step | Atomic? | What an interruption can leave | Detect | Without a new owner decision | Options the owner may order |
|---|---|---|---|---|---|
| Gate B (held sessions, staging, client stop) | no | some clients stopped, staged files present | the host manifest against its pre-state; unit states | nothing (F has not run) | the checklist's client restore and Gate B abort disposition |
| F (forward SQL) | **yes**, one transaction | PRE (rolled back) or POST (committed); an orphaned backend may still hold locks or commit | W0 | PRE: nothing. POST: the exact inverse (the W3 rule) | PRE: retry F (it is **not** idempotent, so only from PRE, after a new W0, before the latest forward start) or close the window. POST: continue at W1/W2. NEITHER: the owner's NEITHER procedure |
| runtime grants embedded in F | as F | as F | as F | as F | as F |
| runtime grants by a staged `--apply` | **yes**, one transaction with an in-transaction re-check (`FoundationDbPrivilegeApplyCommand.php:184-213@97d10c2c`) | all or nothing | V (**BLOCKED**), or the digest | the exact inverse | re-run it (a second apply changes nothing) |
| HF1 account | no (`useradd --user-group` creates the group first) | **absent**: no passwd, group, shadow or gshadow entry for the name (nor, if fixed, for the uid or gid); **conforming**: M1–M11 pass; **partial**: any other combination, for example a group without its user | for `db` in `passwd group shadow gshadow`: `getent "$db" <migration OS account> \| cut -d: -f1` (names only); `getent passwd <uid>`, `getent group <gid>` if fixed; M1–M11 | the exact inverse (its host inverse removes only what exists, after proof) | absent: re-run HF1. Conforming: continue. Partial: a repair the owner orders, or the inverse |
| HF2 `pg_ident`, HF3 `pg_hba` before reload | no | old or new file on disk, not loaded; a malformed file | sha256 against the staged file and the copy; the error counts of section 6 | the exact inverse (restores the copies) | reinstall the staged file and re-validate |
| HF3 reload | yes (server side) | new rules active, or the previous rules kept if the files were invalid | R1 probe; section 6 step 5 | the exact inverse | continue if both tests pass |
| HF4 switch file | no (unless written atomically, P3) | absent, old, new or truncated file. **A file cut short inside its last value, or one with a well-formed wrong value, is accepted by the reader.** Only a malformed line, a missing key or an untrusted file is refused | the section 8 read-back (sha256 against the staged file, and the value counts) | the exact inverse (restores the pre-state) | write the staged file again, atomically |
| application restart and smoke (W2 part 2) | no | the application serving on the split database | smoke; V (**BLOCKED**) | the exact inverse (the W3 rule: any W2 FAIL means rollback) | — |
| client restore after a GO (W6) | no | some clients restored | the manifest against the post-state | nothing | finish the remaining client-restore steps |
| T (inverse SQL) | **yes**, one transaction | POST (rolled back) or PRE; an orphaned backend may still hold locks or commit | W0 | finish the exact inverse: retry T only from POST, after a new W0 | NEITHER: the owner's NEITHER procedure |
| host inverse: switch and authentication files | no | some entries restored | the manifest against the pre-state | finish the exact inverse from the content copies | — |
| host inverse: account removal | no | the account partly removed (the HF1 partial states) | as HF1; the file scan of M9 | finish the removal as the inverse specifies, after proof | — |
| the first switch-1 deploy (after the freeze) | no (runner steps; each migration in its own transaction; the apply in one transaction) | some migrations applied; the deploy NOT GO before smoke if the apply or the check failed (`scripts/lib/r6-migrate.sh:924-955@97d10c2c`) | the operator's `verify <deploy-id>`; V (**BLOCKED** until it is released) | nothing (the deploy runbooks' recovery is itself owner-ordered) | the deploy runbooks' recovery ([vps-deploy-evidence-timeout-recovery-runbook](vps-deploy-evidence-timeout-recovery-runbook.md), [vps-deploy-rollback-runbook](vps-deploy-rollback-runbook.md)); never a hand-run migrate; never switch 0 to get past a refusal (refused while split) |

## 12. Role lifecycle

1. **Creation:** only by the approved forward F, inside the authorised window: `CREATE ROLE` with every elevated
   attribute explicitly off and no password.
2. **Grant changes:** only through reviewed releases:
   - a new table declares its class in its migration (`#[RuntimePrivilegeClass]`); historical tables are classified in
     `config/runtime_privilege_classes.php`;
   - every switch-1 deploy applies the classes with `foundation:db-privilege-apply --apply` as the migration account,
     and stops unless `foundation:db-privilege-check` is MATCH (`scripts/lib/r6-migrate.sh:928-955@97d10c2c`);
   - a change of a guard trigger or guard function updates its pin in the same PR;
   - never a hand-typed grant.
3. **Membership rules:**
   - `<migration login>` is a member of `<owner role>` only, with INHERIT FALSE, SET TRUE, ADMIN FALSE;
   - `<runtime role>` is a member only of `pg_read_all_stats` and `pg_read_all_settings`, with INHERIT TRUE;
   - `<runtime role>` is never a member of `<owner role>`;
   - no other membership, no grant option, no ADMIN OPTION (check 14).
4. **Never, for any application role:**
   - SUPERUSER, CREATEDB, CREATEROLE, BYPASSRLS or REPLICATION (rule 245 #5);
   - a login for `<owner role>`;
   - a password or a TCP route for `<migration login>`;
   - SECURITY DEFINER without the rule 245 conditions.
5. **Decommissioning:** a role R6-D created is dropped only by the exact inverse T2, behind its guard (no ownership,
   no ACL reference, no membership left). Outside the inverse, a role may be made NOLOGIN, but only by a reviewed,
   staged, hash-checked statement under a recorded owner decision, run through `pgsu` from a new administrator session;
   it is then kept until an explicit owner decision. `DROP OWNED` is never used.
6. **Credentials:** `<migration login>` has none (peer only). The runtime's database credential stays where it is,
   in the environment file. No command in this runbook prints, copies or records it, and every refusal of the R6 code
   withholds configured values. **No credential rotation is authorised now**: a rotation is a separate owner decision.

## 13. Administrative recovery

| Breakage | Effect | What the operator does |
|---|---|---|
| the migration login (peer refused, map error, role missing) | the preflight refuses the deploy before its first mutation; the running release is untouched | no deploy; diagnose read-only (the section 6 views, the MG tests, the R1 probe). Repair only by a recorded, reviewed host change under an owner decision, or by the exact inverse; never a password, never a TCP rule |
| the switch file, untrusted or malformed (a missing key, an unknown or duplicated line) | every deploy and every rollback is refused (`r6-migrate.sh:971@97d10c2c`) | inside the window: as part of the exact inverse, or by rewriting the staged file under an owner decision. After the window: a reviewed, staged, hash-checked step under a recorded owner decision, from a new administrator session. Then the section 8 read-back |
| the switch file with a well-formed wrong value, or cut short inside its last value | **not refused by the reader**: it checks shape only. A wrong `DMS_PRIVILEGE_RUNTIME_ROLE` is refused before any grant by F-PB8-2 (merged at `97d10c2c`, not released; section 8); without it, the next switch-1 deploy would grant another role and commit before its final check fails | found by the section 8 read-back (sha256 against the staged file, and the value counts), by V's `RUNTIME IDENTITY:` line, or by F-PB8-2 in the next deploy's preflight once released. Repair as the row above |
| peer authentication (uid changed, map lost after a package update) | as the migration login | as the migration login; the account's uid is part of the recorded manifest |
| the privilege check (DRIFT, CANNOT VERIFY) after the window | a switch-1 deploy stops after its migrate step, before smoke (`r6-migrate.sh:946-955@97d10c2c`) | no further deploy; record the output of the check through V (**BLOCKED** until it is released) in the restricted pack; remediate through a reviewed release, or by the exact inverse while it is valid; never a hand grant |
| the held root shell lost in the window | host steps impossible | database state only through the held superuser session (the checklist's path 2, with its staged copy); the host inverse waits for a root route |
| both held sessions, or SSH, lost | no route | the provider console reaches the same OS login. Root is reached again only through `<administrator account>` and its sudo password; then the after-reboot procedure and W0 |
| sudo or the administrator password broken | **no privileged route at all** | none on the host. Root's password is locked and root has no SSH login (rule 235); the console reaches the same login |

**Plainly: a sudo-independent recovery route is NOT established.**
- No provider answer is recorded.
- No such route has been demonstrated.
- The risk acceptance that would stand in for it is an **open owner decision** (RA-A9, not approved).

Until one of them is resolved, database superuser access, the exact inverse and any host fix depend on sudo and,
failing that, on provider assistance of unknown availability. That is why the root shell and the superuser session are
held open, on independent transports, for the whole window. They are closed only after both are re-proven from new
logins at the end of the window.

## 14. Operator abort conditions

**Stop immediately** on any of these:

1. any `DRIFT` or `CANNOT VERIFY` from the privilege check, or any check line other than `PASS` (a `NOTE` only as
   section 7 allows);
2. any refusal of the R6-B4 preflight, the migrate step or the rollback guard (a line ending `NOT GO`);
3. `server_version_num` other than `160015` or `160016`, a `NOTE` about the server's minor, or a pinned client that is
   older than 16.15 or of another minor than the server;
4. a backup or the pre-window dump not verified as P11 requires (`WATCH` and `FAIL` included);
5. an unknown client connection: any session in `pg_stat_activity` that the window's allowlist does not name, a
   session `idle in transaction`, a prepared transaction, or a transaction older than the checklist's bound;
6. a changed SSH host key (stop and escalate; never accept or re-fetch it, CG-14);
7. an error count above zero in `pg_hba_file_rules`, `pg_ident_file_mappings` or `pg_file_settings`;
8. any sha256 mismatch of a staged or installed artefact, or any lint failure;
9. a digest that equals neither the pre-state nor the post-state (NEITHER), or a non-zero answer of the W0 orphan
   check that does not clear;
10. a precondition of section 4 not PASS, or any changed pre-state value;
11. `PRODUCTION_TARGET` not `VERIFIED`, an R1 probe whose port or cluster digest differs from IAR-0, or any doubt
    about the target host;
12. a process, cron, at or linger entry, file or database session of `<migration OS account>` that a step did not
    expect;
13. a held session lost, or the administrator password not proven;
14. a time bound of the window passed: the latest forward start before F began, or the latest rollback start without a
    written decision;
15. a step that is BLOCKED (section 3 V) and is required for the row being run.

**What "stop" means, everywhere in this runbook: no further mutation.**
- Record the time (WITA), the step and the output in the restricted pack. Do not diagnose by changing anything.
- **Exactly one mutation stays permitted without a new owner decision:** once F has committed, the approved
  checklist's exact inverse (T with its host inverse, in the checklist's order, ending with the client restore).
  Inside the window, the owner's W3 rule ("any W1 or W2 FAIL means rollback") is that decision, made in advance.
- **Before F has committed, no mutation is permitted at all.**
- **Everything else after a stop is an owner decision, recorded before it happens.** That includes restoring a copy,
  re-running or retrying a step (F included), reloading, restoring clients after a Gate B abort, ending a backend,
  continuing the forward sequence, and the owner's NEITHER procedure. Section 11 lists the options the owner may
  choose from.
- Never retry a refused command with different options. Never edit the switch, the check, the baseline or the
  registry to obtain MATCH. Never infer the owner's decision.

## 15. Gaps before this runbook can be executed

| Gap | Where it stands at `97d10c2c` (2026-12-01) |
|---|---|
| R6-B4 (#715) merged and released | merged (`1c7a6555`); not released (production `417d788c`) |
| R6-B3c (#716) merged and released | merged (`d855732f`); not released |
| N5 (#717: the `trx_rme_payments` foreign keys restricted; a foreign-key action of that kind fails the check) released | merged (`eb7c5b78`); not released |
| R6-B4 follow-ups F1, F2, F3, F6 | not in the base |
| F-PB8-1: the standalone privilege verification (design S1); until it is released and rehearsed every privilege verification outside a deploy is BLOCKED | APPROVED (D-13); merged (#721, `97d10c2c`); not released, not rehearsed |
| the grant dry run and the runtime's `--identity` outside a deploy: V covers neither, so both still lack a trusted path | open |
| a database-URL check before V: as merged in #721, V does not run D-16's refusal (section 3 V), so the checklist must prove, read-only and without printing a value, that no `DB_URL` reaches the application before V is trusted | closed in code by #726 (V runs D-16's guard and the hop's `--url-state`; section 3 V); not released, not rehearsed |
| F-PB8-2: `DMS_PRIVILEGE_RUNTIME_ROLE` against the runtime's actual `session_user`/`current_user`, before any grant | required before the first switch-on; merged (#721, `97d10c2c`); not released |
| D-15 (`LOG_CHANNEL=stderr` in V's hop) and D-16 (no database URL in the deploy, every switch value) | merged (#721, `97d10c2c`); not released |
| the atomic HF4 write | required in the checklist's host script; not written |
| OD-R6-2: an approved version; the generator G, the lint L, the catalog digest, the host scripts and the staged artefacts | not approved; none of these exists in the repository |
| a Gate A comparison of production's built-in catalog surface with the baseline, or the cluster's recorded initdb minor (P4) | not defined |
| a read-only preflight entry point (section 9 step 6 re-proves the checks by hand) | none |
| the preflight's client-version check (OD-R6-2 A26 item 5) and the rollback guard before every mutation (A12 item 1) | open |
| a full switch-1 deploy rehearsed end to end on SYN-VM | not done |
| `<read-only role>`: authentication, credential custody and verification, if the change set creates it | out of scope here; not specified |
| the BK-2 package-maker's database identity (P12) | NOT VERIFIED; owner decision |
| sudo-independent recovery (A9-S) or the RA-A9 decision | open |

## 16. Related documents

[database-least-privilege-r6](../architecture/database-least-privilege-r6.md),
[rme-lab-fee-approval-1-owner-design-lock](../decisions/rme-lab-fee-approval-1-owner-design-lock.md),
[dms-spn4-ready-pilot-1](../sprints/dms-spn4-ready-pilot-1.md),
[production-host-identity](production-host-identity.md),
[dedicated-runtime-identity-runbook](dedicated-runtime-identity-runbook.md),
[vps-deploy-rollback-runbook](vps-deploy-rollback-runbook.md),
[vps-deploy-evidence-timeout-recovery-runbook](vps-deploy-evidence-timeout-recovery-runbook.md),
[full-development-production-testing-policy](../governance/full-development-production-testing-policy.md).
