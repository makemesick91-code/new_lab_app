---
kb_status: current
kb_verified_against: b560005c
kb_updated: 2026-11-30
---

# R6 database role provisioning runbook (PB-8)

Back to [00-INDEX](../00-INDEX.md). Rule: `.cursor/rules/245-database-least-privilege.mdc`. Architecture:
[database-least-privilege-r6](../architecture/database-least-privilege-r6.md). Sprint record:
[dms-spn4-ready-pilot-1](../sprints/dms-spn4-ready-pilot-1.md). Host identity and access:
[production-host-identity](production-host-identity.md).

> **STATUS: NOT AUTHORISED.** Nothing in this runbook may be executed on production until **all** of these hold:
>
> 1. the owner has given a **separate, explicit, dated written authorisation of R6-D** (the OD-R6-5 decision);
> 2. an **approved OD-R6-2 checklist** exists (a restricted document; as of 2026-11-30 no version of it is approved);
> 3. every precondition of section 4 is PASS on production.
>
> This runbook authorises nothing by itself. It is the public, code-verified view of the provisioning. Where it and
> the approved OD-R6-2 checklist differ, the checklist governs (the stricter text wins) and the difference is reported
> as a defect of this runbook. **Today the procedure cannot be executed at all**: R6-B4 and R6-B3c are unmerged, the
> R6-B4 follow-ups are not started, and the OD-R6-2 artefacts (generator, lint, catalog digest, host scripts) do not
> exist in the repository (section 15).

## 1. Purpose, scope and authority

**Purpose.** Prepare and verify, on production, the rule 245 four-role layout and the R6-B4 migration path:

- `<owner role>` (NOLOGIN) owns schema `public` and every application object;
- `<migration login>` (LOGIN, local peer only) reaches `<owner role>` only through `SET ROLE`, never by inheritance;
- `<runtime role>` (the application's database login) owns nothing and holds exactly its class grants;
- `<read-only role>` (SELECT only) only if the approved change set lists it (rule 245 #4; backup identity change
  deferred, A-18);
- deploys migrate as the dedicated `<migration OS account>` through `pgsql_migrate`, behind the R6-B4 host switch.

**Scope.** The migration OS account, PostgreSQL authentication for it, the role layout and its SQL, the host switch
file, verification, rollback, interruption, the role lifecycle, administrative recovery and the abort conditions.
**Out of scope:** BK-2 (manual-only, rule 232; never run, altered or gated here), any data change, credential
rotation, and any change to the backup identity.

**Authority.** Owner decisions (CG-22) and the approved OD-R6-2 checklist decide what is done and when; the code at
the SHAs below decides how the system behaves (verify a claim there before acting on it); this runbook only describes
both. A role, membership or ownership change is owner-approved provisioning, **never a Laravel migration**
(CG-09, rule 245). Production checks are read-only unless a step says otherwise and the window is authorised.

**Verified against** (cited as `file:line@sha`):

| Alias | Commit | Content |
|---|---|---|
| `@b560005c` | base tip `b560005cd92eec3e9895268b08e2208d0884180e` | R6-B2b `pgsql_migrate`, R6-B3 apply/check, PB-7 role-test cluster (merged) |
| `@6cf14788` | PR #715 tested head `6cf14788bee24d4c3304ce2977071518f1253a20` | R6-B4: host switch, migrate step, preflight, rollback guard, isolation gate (**not merged**) |
| `@0cfe0e35` | PR #716 tested head `0cfe0e358499368380f26ba3e7235b03998457ae` | R6-B3c: check 19, pinned PostgreSQL 16 baseline and per-minor delta (**not merged**) |

PR #715 and PR #716 both edit `DatabasePrivilegeCheck.php`, `FoundationDbPrivilegeCheckCommand.php` and
`FoundationGovernanceDbPrivilegeTest.php`. After their
squash merges the line numbers move: re-verify every `@6cf14788` and `@0cfe0e35` citation against the merged SHA
before any use, and move `kb_verified_against` with it.

## 2. Placeholders

This repository is public. No production host name, address, account, role, key, database or path appears here.

| Placeholder | Meaning |
|---|---|
| `<runtime role>` | the application's database login (web, queue, timers); the `DB_USERNAME` login |
| `<owner role>` | the NOLOGIN owner role of rule 245 |
| `<migration login>` | the LOGIN role used only by migrations, peer-authenticated through a map (OD-R6-1) |
| `<read-only role>` | the SELECT-only login of rule 245, only if the change set creates it |
| `<bootstrap superuser>` | the PostgreSQL bootstrap superuser role |
| `<PostgreSQL OS account>` | the OS account the PostgreSQL server runs as (its name is fixed in code, `scripts/lib/r6-migrate.sh:50@6cf14788`) |
| `<runtime OS account>`, `<runtime group>` | the application's OS identity (`deploy/runtime-identity.conf`) |
| `<migration OS account>` | the dedicated OS account of OD-R6-1 |
| `<administrator account>` | the rule 235 administrator (sudo only with the owner's password) |
| `<application database>` | the production application database |
| `<app dir>` | the application directory |
| `<PostgreSQL socket dir>` | the **canonical** path of the server's Unix socket directory |
| `<port>` | the server port |
| `<map name>` | the `pg_ident` map name for the migration login |
| `<A0 SHA>`, `<deploy-id>` | the release commit that carries every dependency, and its deploy |
| `<environment file>` | the application's environment file (its literal name is never written in this repository) |

The real values live only in the restricted evidence pack. Times are WITA (UTC+8).

## 3. Conventions

**Where a step runs.** WORKSTATION (repository only, never production); PROD-RO (production, read-only, owner-run);
PROD-W (production, **inside the authorised window only**, owner-run, from staged and hash-checked artefacts); SYN-VM
and R6-C1 (disposable, synthetic rehearsal hosts and clusters, OD-R6-2).

**The held sessions.** Inside the window every production command runs from the **held root shell** (`id -u` = 0,
`TMOUT` unset) in `<app dir>`, which has **never sourced the environment file**, while a second, independent
superuser `psql` session is held open (OD-R6-2 row B3). Root is reached only through `<administrator account>` and
its sudo password (rule 235); see section 13.

**R1 — read-only SQL as the bootstrap superuser** (OD-R6-2 row B1 form). SQL travels on stdin, so no role name
reaches a command line:

```bash
r1() { runuser -u <PostgreSQL OS account> -- env PGOPTIONS='-c default_transaction_read_only=on' \
         /usr/lib/postgresql/16/bin/psql -X -At -v ON_ERROR_STOP=1 -d <application database> -f - ; }
r1 <<'SQL'
select current_user, rolsuper, current_setting('default_transaction_read_only') from pg_catalog.pg_roles where rolname = current_user;
SQL
```

Expected: `<bootstrap superuser>|t|on`. Re-run this probe after every PostgreSQL reload. The client is the pinned
binary the preflight uses (`_dms_r6_pg_bindir`, `scripts/lib/r6-migrate.sh:53@6cf14788`), never one found through
`PATH`.

**RT — application code as the runtime.** Production caches its configuration, and the deploy supplies the owner
role's name to the check only inside its migrate step, before the cache is rebuilt
(`scripts/deploy-vps.sh:463,580@6cf14788`; `scripts/lib/r6-migrate.sh:654-662,700-703@6cf14788`). A check run
outside a deploy therefore needs the cache bypassed and the two names supplied through the environment (never on a
command line):

```bash
( cd <app dir> && umask 027 \
  && export APP_CONFIG_CACHE=/nonexistent/config.php DB_MIGRATE_OWNER_ROLE='<owner role>' DB_PRIVILEGE_RUNTIME_ROLE='<runtime role>' \
  && exec runuser -u <runtime OS account> -- php artisan foundation:db-privilege-check )
```

Without the owner role name the check answers CANNOT VERIFY
(`app/Support/Database/DatabasePrivilegeCheck.php:106-108@0cfe0e35`; roles from
`config/runtime_privilege_classes.php:38-41@b560005c`). RT relies on Laravel reading `APP_CONFIG_CACHE` and on its
immutable environment repository (process values win over the environment file). **RT is not yet rehearsed: rehearse
it on SYN-VM before the window** (section 15).

**MG — a read-only hop as the migration account**, the same hop the preflight makes: root's environment is cleared
before the uid switch and only an allowlist travels (`scripts/lib/r6-migrate.sh:318-336,525-546@6cf14788`):

```bash
( for v in $(compgen -e); do unset "$v" 2>/dev/null; done
  export PATH=/usr/bin:/bin PGHOST='<PostgreSQL socket dir>' PGPORT='<port>' PGDATABASE='<application database>' \
         PGUSER='<migration login>' PGCONNECT_TIMEOUT=10 \
         PGOPTIONS='-c role=<owner role> -c default_transaction_read_only=on -c search_path=pg_catalog'
  cd / && exec /usr/sbin/runuser -u <migration OS account> -- /usr/lib/postgresql/16/bin/psql -X -At -v ON_ERROR_STOP=1 -f - ) <<'SQL'
select current_user = '<owner role>', session_user = '<migration login>', inet_server_addr() is null, system_user like 'peer:%';
SQL
```

After any MG hop, run the containment check of section 5 step M9: nothing of the account may outlive a step.

**Order of execution.** Sections 5–8 are grouped by subject; the approved checklist fixes the order, which in its
latest draft is:

1. repository: R6-B4, its follow-ups, R6-B3c and every other release dependency merged (P1, P3);
2. release `<A0 SHA>` through the normal deploy, switch absent (P2); then the read-only pre-state collection (IAR-0)
   and the deploy freeze (P10);
3. off production: R6-C1 built from IAR-0, F and T generated, linted and rehearsed; the host steps rehearsed on SYN-VM;
4. the owner's OD-R6-5 decision, then the window preflight (Gate B: held sessions, staged artefacts, clients stopped,
   backups verified);
5. the window: F (section 7) → post-forward digest → the account, `pg_ident` and `pg_hba` (sections 5, 6) →
   verification part 1 (section 9, steps 1–5) → the switch set to 1 and read back (section 8) → section 9, steps 6–7
   → the application restarted → verification part 2 (section 9, step 8, smoke) → the owner's written GO or rollback
   decision;
6. after the window: the watch, and the freeze until the owner ends it; the first switch-1 deploy only after that.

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

## 4. Preconditions

Each precondition is checked read-only and recorded in the restricted pack. **Any result other than the expected one
stops the procedure** (section 14). Precondition checks on production run only under the owner's collection
authorisation (OD-R6-2 row A24).

### P1 — The code is merged (WORKSTATION)

```bash
git fetch origin
BASE=origin/feature/sprint-26-phase-26-8-stabilization-closure-go-watch-no-go-report
for f in config/database.php app/Support/Database/MigrationConnection.php \
         app/Console/Commands/FoundationDbPrivilegeApplyCommand.php app/Console/Commands/FoundationDbPrivilegeCheckCommand.php \
         scripts/lib/r6-migrate.sh app/Support/Database/RuntimePrivilegeSurface.php \
         tests/Fixtures/r6/pg16-runtime-baseline.txt tests/Fixtures/r6/pg16-runtime-baseline-deltas.txt; do
  git cat-file -e "$BASE:$f" && echo "present $f" || echo "MISSING $f"
done
git show "$BASE:app/Console/Commands/FoundationDbPrivilegeCheckCommand.php" | grep -c -e '{--split-state ' -e '{--identity ' -e '{--print-baseline '
```

Expected: every line `present`; the count is `3` (R6-B4 adds `--split-state` and `--identity`,
`FoundationDbPrivilegeCheckCommand.php:17-18@6cf14788`; R6-B3c adds `--print-baseline`, `:26@0cfe0e35`; the merge of
the two PRs must keep all three). Today: R6-B2b and R6-B3 present; R6-B4 and R6-B3c MISSING → **FAIL**.

### P2 — The code is released (PROD-RO)

1. The operator's `verify <deploy-id>` action for the release that carries `<A0 SHA>` answers `DEPLOY RUNNER OK`
   ([production-host-identity](production-host-identity.md), sections 6b and 6g).
2. On the host:

   ```bash
   git -c safe.directory=<app dir> -C <app dir> rev-parse HEAD
   git -c safe.directory=<app dir> -C <app dir> cat-file -e HEAD:scripts/lib/r6-migrate.sh && echo r6-migrate-present
   git -c safe.directory=<app dir> -C <app dir> cat-file -e HEAD:app/Support/Database/RuntimePrivilegeSurface.php && echo surface-present
   ```

   Expected: `<A0 SHA>`, `r6-migrate-present`, `surface-present`.

### P3 — The R6-B4 follow-ups are merged and released before the switch is ever 1 (WORKSTATION + PROD-RO)

The R6-B4 review left four items that must be fixed **before `DMS_R6_MIGRATOR=1` is ever written**:

| Item | Content |
|---|---|
| F1 (MEDIUM) | the account can still persist without a running process: other world-writable directories (the containment scan covers only `/tmp /var/tmp /dev/shm /run/lock`, `scripts/lib/r6-migrate.sh:56,394-401@6cf14788`), its home and the per-deploy cache directory before removal (`:678-684`), and the saved uid (`pgrep` matches effective and real uid only, `:341-348`). Preferred fix: run the step in a `systemd-run` sandbox (`RestrictSUIDSGID`, `KillMode=control-group`, `PrivateTmp`, `ProtectSystem=strict`, `ProtectHome`) |
| F2 (LOW) | the `find` race under churn in the containment scan |
| F3 (LOW) | `nsswitch.conf` lines with leading whitespace (`_dms_r6_local_accounts_only`, `:102-120`, matches `passwd:` only at column 1) |
| F6 | the test gaps named by the review |

Verify: each fix commit is an ancestor of `<A0 SHA>` (`git merge-base --is-ancestor <fix commit> <A0 SHA>` exits 0) and
its tests ran in CI on `<A0 SHA>` with zero skips (the PB-7 step prints `PB-7 ROLE SEPARATION: GO`). Today: **not
started → FAIL**.

### P4 — The PostgreSQL 16 minor is covered by the pinned baseline (PROD-RO)

```bash
r1 <<'SQL'
show server_version_num;
SQL
/usr/lib/postgresql/16/bin/psql --version
stat -c '%U:%G %a %F' /usr/lib/postgresql/16/bin/psql
```

Expected: `160015` or `160016`; a client of the same minor, 16.15 or later; `root:root 755 regular file` (not a
symlink; no group or other write anywhere up its directory chain, `scripts/lib/r6-migrate.sh:451-466@6cf14788`).

Why: check 19 compares the runtime's surface with the base fixture (a fresh 16.15 initdb, `base|160015`) adjusted by
the reviewed deltas through `reviewed-through|160016`
(`tests/Fixtures/r6/pg16-runtime-baseline-deltas.txt:20-22@0cfe0e35`). A server outside that range prints a NOTE and
is compared with the nearest known set, so any new catalog difference is DRIFT
(`app/Support/Database/DatabasePrivilegeCheck.php:997-1005@0cfe0e35`); a server that is not PostgreSQL 16 is CANNOT
VERIFY (`:158-161`). Note: the preflight itself does not check the client version (OD-R6-2 row A26 item 5 is open),
so this manual check is the only one.

### P5 — `pg_stat_statements` 1.10, never moved (PROD-RO)

```bash
r1 <<'SQL'
select e.extname, e.extversion, n.nspname from pg_catalog.pg_extension e
join pg_catalog.pg_namespace n on n.oid = e.extnamespace order by 1;
SQL
```

Expected exactly: `pg_stat_statements|1.10|public` and `plpgsql|1.0|pg_catalog`. Any other extension is outside the
allowlist (`ALLOWED_EXTENSIONS`, `app/Support/Database/DatabasePrivilegeCheck.php:85@0cfe0e35`); another version
changes the pinned surface (the baseline header pins `pg_stat_statements 1.10`). Placement in `public` is accepted by
the migration backstop (`app/Support/Database/MigrationConnection.php:289-317@6cf14788`) and does not change a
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
(`app/Support/Database/RuntimePrivilegeSurface.php:272-277@0cfe0e35`). It needs an owner decision before Gate A; a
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
`standard_conforming_strings=on` (`SAFE_SETTINGS`, `app/Support/Database/DatabasePrivilegeCheck.php:88@0cfe0e35`;
permitted lines, `RuntimePrivilegeSurface.php:406-412@0cfe0e35`). Any other setting is DRIFT after provisioning and
needs an owner decision before Gate A.

### P8 — The pre-split state (PROD-RO)

```bash
r1 <<'SQL'
select count(*) filter (where pg_catalog.pg_get_userbyid(c.relowner) = '<runtime role>') as runtime_owned, count(*) as tables
from pg_catalog.pg_class c join pg_catalog.pg_namespace n on n.oid = c.relnamespace
where n.nspname = 'public' and c.relkind in ('r', 'p');
select count(*) from pg_catalog.pg_roles where rolname in ('<owner role>', '<migration login>');
SQL
stat /etc/dms-r6/migrator.conf
```

Expected: `runtime_owned` = `tables` > 0 (split state 0, `_dms_r6_split_sql`, `scripts/lib/r6-migrate.sh:419-435@6cf14788`);
`0` roles; `stat` fails with `No such file or directory` (an absent switch reads as 0,
`:196-198`). Any mix of owners is "unknown": every deploy is then refused (`:548-557`) — stop.

### P9 — The R6-B4 host preconditions (PROD-RO)

```bash
d=<app dir>; while :; do stat -c '%U:%G %a %n' "$d"; [ "$d" = / ] && break; d=$(dirname "$d"); done
grep -nE '^[[:space:]]*(passwd|group|initgroups):' /etc/nsswitch.conf
for a in <each account the isolation gate tests>; do env -i PATH=/usr/sbin:/usr/bin /usr/sbin/runuser -u "$a" -- true; echo "$a $?"; done
```

Expected: every directory owned by root and not group- or other-writable (`_dms_r6_trusted_ancestry`,
`scripts/lib/r6-migrate.sh:81-94@6cf14788`; the root-run probe checks `<app dir>`'s ancestry, `:493`); the name service
lists only `files` and `systemd` for `passwd`, `group` and `initgroups` (`:102-120`; check the leading-whitespace form by eye, F3); every
gate account answers `0` (the gate canary, `scripts/verify-runtime-isolation.sh:524-532@6cf14788`).

### P10 — The deploy freeze holds (PROD-RO)

The freeze starts with the pre-state collection (IAR-0) and lasts until the owner closes it after the window (OD-R6-2
deploy freeze): no deploy, migration, provisioning or host change except the checklist's rows. Verify: the operator's
`status` action names `<deploy-id>` as the latest deploy, `verify <deploy-id>` answers `DEPLOY RUNNER OK`, and
`git -c safe.directory=<app dir> -C <app dir> rev-parse HEAD` is still `<A0 SHA>`.

### P11 — Backups verified, never assumed from a schedule (PROD-RO)

1. The last scheduled database backup **completed**: proven from its own evidence (the service journal of that run and
   the file it produced), not from the timer's next or last trigger time.
2. The pre-window plain dump required by the approved checklist exists, is pinned outside every retention rule, and
   verifies:

   ```bash
   ( cd <app dir> && umask 027 && exec runuser -u <runtime OS account> -- php artisan foundation:backup-verify --path=<pre-window dump> )
   ```

   Expected: decision `PASS`, exit 0 (`app/Console/Commands/FoundationBackupVerifyCommand.php:18,25-33@b560005c`).
   Anything else is "a backup not verified" (section 14). No restore of that dump is claimed by this runbook.

### P12 — Governance rows (OWN)

The OD-R6-5 decision is recorded, names the approved OD-R6-2 checklist by sha256 and fixes the window (WITA); every
Gate A row is PASS; the administrator path is proven (`sudo -k; sudo -v` with the owner's password, typed by the owner
and never recorded); the held sessions are open (section 3); the sudo-independent recovery question is decided
(section 13). **None of these is inferred.**

## 5. The migration OS account (OD-R6-1)

### Specification

| # | Requirement | Enforced by | Read-only verification | Expected |
|---|---|---|---|---|
| M1 | its own uid: not 0, not the runtime's, no second account name with the same uid | `scripts/lib/r6-migrate.sh:127-142@6cf14788` | `id -u <migration OS account>`; `getent passwd \| awk -F: -v u="$(id -u <migration OS account>)" '$3 == u' \| wc -l` | a non-zero uid; `1` |
| M2 | not a shared, system, build or administrator account (by name and by uid) | `:63,133-137`; the build and administrator accounts are added by `scripts/deploy-vps.sh:261-262@6cf14788` | compare the name and uid with those accounts | different |
| M3 | no login shell | `:143-147` | `getent passwd <migration OS account> \| cut -d: -f7` | `/usr/sbin/nologin` (or `/sbin/nologin`, `/bin/false`, `/usr/bin/false`) |
| M4 | a locked password | operator check only | `passwd -S <migration OS account> \| awk '{print $2}'` | `L` |
| M5 | no SSH key, and no home it owns (F1) | operator check only | `getent passwd <migration OS account> \| cut -d: -f6`; `test -e /nonexistent; echo $?`; for every `AuthorizedKeysFile` that `sshd -T` reports, no file for the account | `/nonexistent`; `1`; none |
| M6 | a primary group of its own: no other account has it as primary group, it has no other member | `:161-166` | `getent group "$(id -g <migration OS account>)"` | the account's own group, no member list |
| M7 | no supplementary group; never in `<runtime group>` (primary or supplementary, compared by number) | `:148-160` | `id -G <migration OS account>`; `id -g <migration OS account>` | the same single gid; not the runtime gid |
| M8 | no sudoers entry | operator check only | `sudo -l -U <migration OS account>` (from the held root shell); `grep -rl -- '<migration OS account>' /etc/sudoers /etc/sudoers.d` | "… is not allowed to run sudo …"; no file |
| M9 | nothing of it outlives a step: no process (effective or real uid), no cron, at or linger entry, no file of its uid or gid in a shared writable directory, no database session | `:365-412` (F1 widens the directory set) | `pgrep -u <uid>; pgrep -U <uid>` (exit 1 each); `ls /var/spool/cron/crontabs /var/spool/cron/atjobs /var/lib/systemd/linger`; `find / -xdev \( -uid <uid> -o -gid <gid> \) -print` per local file system; R1: `select count(*) from pg_catalog.pg_stat_activity where usename = '<migration login>';` | no process; no entry; no file; `0` |
| M10 | it cannot read the environment file, `bootstrap/cache/config.php` or any private path, cannot write `bootstrap/cache` or `storage`, and can read `artisan` and `vendor/autoload.php` | `:565-587` | `env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin runuser -u <migration OS account> -- test -r <app dir>/<path>; echo $?` (and `test -w`) | `1` for every forbidden read or write; `0` for the two code files |
| M11 | the host lists local accounts only | `:102-120` (F3 open) | P9 | `files`/`systemd` only |

"System account" in the code's refusal means the named shared accounts of `_dms_r6_shared_accounts`, not a uid
range.

### Creation (PROD-W, window step HF1, only from the staged host script)

The form follows the repository's own identity pattern (`scripts/provision-deploy-identities.sh:134@b560005c`; the
R6-B4 tests model the account as `…::/nonexistent:/usr/sbin/nologin`):

```bash
useradd --system --user-group --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin <migration OS account>
```

`--system` allocates no subordinate id range and leaves the password locked. The exact form, and every file it
changes, are fixed by the approved change set (OD-R6-2 row A8) and rehearsed on SYN-VM. Then run M1–M11. No password
is set, no key is installed, no sudoers file is written, no group membership is added, ever.

## 6. PostgreSQL authentication

**Target.** The migration login authenticates **only** by local peer from `<migration OS account>`, through a map;
every TCP attempt is rejected. `pgsql_migrate` refuses a password and any TCP session on its own side as well
(`app/Support/Database/MigrationConnection.php:149-151,244-246@b560005c`).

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

1. Install the staged `pg_ident` and `pg_hba` files (sha256 checked first; content copies of the originals kept).
2. **Validate the files on disk before any reload** (these views read the files, not the loaded rules):

   ```bash
   r1 <<'SQL'
   select count(*) from pg_catalog.pg_hba_file_rules where error is not null;
   select count(*) from pg_catalog.pg_ident_file_mappings where error is not null;
   select map_name, sys_name, pg_username from pg_catalog.pg_ident_file_mappings where map_name = '<map name>';
   select line_number, type, database, user_name, address, auth_method, options
     from pg_catalog.pg_hba_file_rules where '<migration login>' = any(user_name) order by line_number;
   select count(*) from pg_catalog.pg_hba_file_rules r
    where r.line_number < (select min(line_number) from pg_catalog.pg_hba_file_rules where '<migration login>' = any(user_name))
      and ('all' = any(r.user_name) or exists (select 1 from pg_catalog.unnest(r.user_name) u where u like '+%'));
   SQL
   ```

   Expected: `0`; `0`; exactly one row `<map name>|<migration OS account>|<migration login>`; the four lines above
   with `peer` + `{map=<map name>}` first and three `reject`; `0` (no earlier `all` or group line can capture the
   login). The superuser's line is the first line and equals its copy.
3. **Abort before reloading** on any non-zero error count or any other difference: restore the copies, re-validate.
   Never reload PostgreSQL while either view shows an error.
4. Reload: `runuser -u <PostgreSQL OS account> -- /usr/lib/postgresql/16/bin/psql -X -At -d <application database> -c 'select pg_catalog.pg_reload_conf()'` → `t`. Re-run the R1 probe (section 3).
5. Authentication tests (after section 7 has created the roles):
   - positive: MG (section 3) → `t|t|t|t`;
   - negative, wrong OS account: the MG hop with `runuser -u <runtime OS account>` instead → `FATAL:  Peer authentication failed for user "<migration login>"`, exit 2;
   - negative, TCP: the MG hop with `PGHOST=127.0.0.1` → `FATAL:  pg_hba.conf rejects connection … user "<migration login>" …`, exit 2;
   - negative, bare login: the MG hop with `PGOPTIONS='-c default_transaction_read_only=on'` and
     `select has_schema_privilege('public', 'CREATE');` → `f` (`MigrationConnection.php:260-262@b560005c`).

   Then M9. Any unexpected answer stops the procedure.

## 7. The role layout and its SQL

### Target layout and the check that proves each element

| Element | Target | Proven by |
|---|---|---|
| `<owner role>` | NOLOGIN; no SUPERUSER, CREATEDB, CREATEROLE, REPLICATION, BYPASSRLS; owns schema `public` and every application object in it | `MigrationConnection.php:206-262,277-308@b560005c` (owner cannot log in, no elevated attribute; nothing in `public` owned by another role after a migration); apply refuses while a table or sequence is foreign-owned (`FoundationDbPrivilegeApplyCommand.php:193-195,225-232@b560005c`) |
| `<migration login>` | LOGIN, no password, no elevated attribute; member of `<owner role>` WITH INHERIT FALSE, SET TRUE, ADMIN FALSE; cannot create in `public` itself | `MigrationConnection.php:206-262@b560005c` |
| `<runtime role>` | LOGIN; no elevated attribute; never a member of `<owner role>`; member of exactly `pg_read_all_stats` and `pg_read_all_settings` WITH INHERIT TRUE; owns nothing in any database; USAGE on `public`, no CREATE anywhere, no TEMPORARY; exactly its class grants | checks 1–5, 14, 19 (`DatabasePrivilegeCheck.php:24-62,77@0cfe0e35`; expected set `RuntimePrivilegeSurface.php:307-362@0cfe0e35`) |
| `<read-only role>` | only if the change set lists it: LOGIN, SELECT only | the owner's R6-A query pack ([database-least-privilege-r6](../architecture/database-least-privilege-r6.md), section 9) |
| application database | owned by `<bootstrap superuser>` (N-9); no CREATE or TEMPORARY for PUBLIC; CONNECT for the runtime and the migration login | checks 5 and 6 (`DatabasePrivilegeCheck.php:491-526@0cfe0e35`) |
| every other database | PUBLIC CONNECT and TEMPORARY revoked (template0 keeps its default; it accepts no connection) | check 5 (`:508-519`), check 19 permitted set (`RuntimePrivilegeSurface.php:401-403@0cfe0e35`) |
| guard functions | owned by `<owner role>`, not SECURITY DEFINER, plpgsql, `proconfig` exactly `search_path=pg_catalog, pg_temp`, body sha256 as pinned; every guard trigger present and firing | check 7/11 (`DatabasePrivilegeCheck.php:94,528-597@0cfe0e35`; pins `config/runtime_privilege_classes.php:52-90@b560005c`) |
| default privileges | after the forward, `pg_default_acl` has **zero rows** (OD-R6-2); the checks accept zero rows or the bounded floor | check 15 (`DatabasePrivilegeCheck.php:82,952-968@0cfe0e35`), permitted set (`RuntimePrivilegeSurface.php:413-417@0cfe0e35`) |
| runtime class grants | exactly the registry's class per table and column; sequences USAGE, SELECT | check 4; `foundation:db-privilege-apply` |

PB-7 is the synthetic model of this layout on a fresh cluster (`scripts/ci/r6-role-test-cluster.sh:119-139,172-194@b560005c`).
It is **not** the production SQL: production starts from objects the runtime owns and needs an ownership transfer;
the CI model creates the objects as the owner from the start.

### How the SQL is produced (never typed by hand)

1. The forward **F** and its exact inverse **T** are written by the OD-R6-2 generator **G** from the recorded
   production pre-state (IAR-0) and the approved change set (A8), off the production host, once.
2. F and T are linted by **L**, an allowlist of statement forms (one object per statement, schema-qualified names;
   `CREATE ROLE` without `PASSWORD`; `REASSIGN OWNED`, `DROP OWNED`, `ALTER SYSTEM`, `DISABLE TRIGGER`, any setting
   of `session_replication_role`, `COPY` and DML always rejected).
3. They are rehearsed on R6-C1 (a disposable cluster whose pre-state digest equals IAR-0's), reviewed, and their
   sha256 recorded. The staged files are the rehearsed files, byte for byte.
4. If F embeds the runtime grants, it embeds **only** the grant and revoke lines of
   `foundation:db-privilege-apply --print-sql` at `<A0 SHA>`: never its header, `BEGIN`, the two `SET LOCAL` lines,
   its `DO $guard$` block or `COMMIT` (`app/Support/Database/RuntimeGrantPlan.php:201-217@b560005c`; that block
   raises unless the session is `<owner role>`).

### What F contains (the change set decides the exact list)

- `CREATE ROLE` for `<owner role>` (NOLOGIN) and `<migration login>` (LOGIN), each with explicit `NOSUPERUSER
  NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS` and no password; `<read-only role>` only if listed.
- Memberships: `<migration login>` in `<owner role>` WITH INHERIT FALSE, SET TRUE, ADMIN FALSE; `<runtime role>` in
  `pg_read_all_stats` and in `pg_read_all_settings`, each WITH INHERIT TRUE.
- Ownership transfer, object by object (`ALTER <kind> <qualified name> OWNER TO <owner role>`), schema `public`
  included; the application database's owner set to `<bootstrap superuser>`. `pg_stat_statements`' members are not
  touched (P5).
- `REVOKE CREATE ON SCHEMA public FROM PUBLIC`; `GRANT USAGE ON SCHEMA public TO <runtime role>`.
- Database privileges: `REVOKE CREATE, TEMPORARY ON DATABASE <application database> FROM PUBLIC`; CONNECT for
  `<runtime role>` and `<migration login>`; `REVOKE CONNECT, TEMPORARY … FROM PUBLIC` on **every** other database
  that accepts connections (P6).
- `ALTER FUNCTION <guard> SET search_path = pg_catalog, pg_temp` for every guard function, exactly that value.
- Default privileges: every IAR-0 row removed (zero rows after F).
- The runtime class grants (embedded lines, or the apply below).
- **Not** in F: a revocation of any PostgreSQL built-in PUBLIC grant, of a guard function's PUBLIC EXECUTE or of a
  row type's PUBLIC USAGE; any role or database setting beyond IAR-0; any extension change; any trigger state change.
  Each of these would make check 19 DRIFT (section 9).

F runs as **one transaction** with a precondition assertion (the catalog digest equals IAR-0) and a postcondition
assertion (it equals the rehearsed post-state), through the held root shell:

```bash
sha256sum -c <window dir>/<F>.sha256
runuser -u <PostgreSQL OS account> -- /usr/lib/postgresql/16/bin/psql -X -v ON_ERROR_STOP=1 --single-transaction \
  -d <application database> -f - < <window dir>/<F>
```

Any error rolls the whole transaction back (section 11).

### The runtime grants and the privilege check

- `foundation:db-privilege-apply --apply` executes only on `pgsql_migrate` as `<owner role>`, in one transaction that
  re-checks the grants and rolls back on any difference
  (`app/Console/Commands/FoundationDbPrivilegeApplyCommand.php:56-57,169-223@b560005c`). In the window its effect comes
  from the vehicle the approved checklist stages (the embedded lines in F, or a staged run); afterwards every
  switch-1 deploy runs it as the migration account (`scripts/lib/r6-migrate.sh:680-683@6cf14788`). It is idempotent:
  a second apply changes nothing (`scripts/ci/r6-role-test-cluster.sh:199-201@b560005c`).
- Dry run, read-only, through RT with `foundation:db-privilege-apply` in place of the check:
  expected `DRY RUN: nothing is executed.`, `objects_to_change: 0`, `objects_not_owned_by_the_owner_role: 0`,
  `apply_would_refuse: false` (`FoundationDbPrivilegeApplyCommand.php:133-163@b560005c`).
- `foundation:db-privilege-check` through RT: exit 0, last line `DB PRIVILEGE CHECK: MATCH`, every check a `PASS`
  line, including check 19's `PASS  the runtime's privilege surface equals the expected set exactly: the pinned
  PostgreSQL 16 baseline, the registry and the layout (R6-B3c)` (`DatabasePrivilegeCheck.php:990@0cfe0e35`). Exit 1
  (DRIFT) or 2 (CANNOT VERIFY) stops the procedure. A `NOTE` about the server's minor stops it too; the foreign-key
  `NOTE` (`:1019`) is acceptable only if the owner's N5 decision says so.

## 8. The host switch file

| Property | Rule (as `scripts/lib/r6-migrate.sh@6cf14788` enforces it) |
|---|---|
| Path | `/etc/dms-r6/migrator.conf`, fixed in code (`:44`), never taken from the environment or the environment file; the constants are made read-only after sourcing (`:70-74`; `scripts/deploy-vps.sh:260`, `scripts/rollback-vps.sh:294`) |
| Absent | reads as switch 0: today's behaviour (`:196-198`) |
| Type | a regular file, not a symlink; opened once and the open file is checked (`:199-211`) |
| Owner and mode | owner uid 0 (`_dms_r6_trusted_uid`, `:48`); mode with no group write, no group execute and nothing for others, i.e. **0640 at most** (`:213-217`). Use `root:root 0600` |
| Directories above | every directory up to `/` owned by root and not group- or other-writable, unless sticky (`:218-222`, `:81-94`). Use `/etc/dms-r6` as `root:root 0700` |
| Format | read, never sourced: blank lines and `#` comments; otherwise `KEY=value` (`:226-243`) |
| Keys | only `DMS_R6_MIGRATOR DMS_R6_MIGRATION_OS_USER DMS_MIGRATE_SOCKET_DIR DMS_MIGRATE_PORT DMS_MIGRATE_DATABASE DMS_MIGRATE_USERNAME DMS_MIGRATE_OWNER_ROLE DMS_PRIVILEGE_RUNTIME_ROLE` (`:60`); each at most once (`:234-237`) |
| Values | non-empty, only `[A-Za-z0-9_./-]` (`:239-241`); `DMS_R6_MIGRATOR` is `0` or `1` (`:245-249`); with `1` every key is required (`:251-256`), the socket directory absolute and the port numeric (`:257-258`) |
| Socket directory | its own canonical path (`readlink -f` equals it; `:273-277`). On a Debian-family host that is `/run/postgresql`: `/var/run/postgresql` is refused because `/var/run` is a symlink. The socket must be owned by `<PostgreSQL OS account>` (`:283-292`) in a directory owned by root or that account, never other-writable (`:293-306`) |
| Any refusal | NOT GO before the deploy's first mutation (`scripts/deploy-vps.sh:252-266@6cf14788`), and the rollback guard refuses every target (`r6-migrate.sh:723`) |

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

**The switch must agree with the database** (`_dms_r6_state_agrees`, `:548-557`; checked in the preflight `:608` and
again in the migrate step `:634-637`):

| Switch | Split state (runtime owns every table = 0; none = 1) | Deploy |
|---|---|---|
| absent or 0 | 0 | runs today's runtime migrate, unchanged |
| absent or 0 | 1 | refused: "the migrator switch is off but the database is already split" |
| 1 | 0 | refused: "the database is not split yet (R6-D comes first)" |
| 1 | 1 | migrates as the migration account through `pgsql_migrate`, applies the grants, checks MATCH |
| any | unknown (a mix, or unreadable) | refused |

Consequences: **set the switch to 1 only after R6-D is verified** (OD-R6-2: after the post-forward digest and the SQL
and host verification of W2 part 1, at step HF4, before the application restarts). Between F's commit and HF4 every
deploy is refused, which is safe while frozen. After the inverse, the switch returns to its recorded pre-state
(absent), or every deploy is refused.

Read-back after HF4 (PROD-W, read-only):

```bash
stat -c '%U:%G %a %F %n' /etc/dms-r6 /etc/dms-r6/migrator.conf
grep -vE '^(#|$)' /etc/dms-r6/migrator.conf | cut -d= -f1 | sort | uniq -c
grep -cvE '^(#.*)?$|^(DMS_R6_MIGRATOR|DMS_R6_MIGRATION_OS_USER|DMS_MIGRATE_SOCKET_DIR|DMS_MIGRATE_PORT|DMS_MIGRATE_DATABASE|DMS_MIGRATE_USERNAME|DMS_MIGRATE_OWNER_ROLE|DMS_PRIVILEGE_RUNTIME_ROLE)=[A-Za-z0-9_./-]+$' /etc/dms-r6/migrator.conf
readlink -f <PostgreSQL socket dir>
```

Expected: `root:root 700 directory`, `root:root 600 regular file`; eight keys with count `1`; `0`; the configured
socket directory, unchanged.

## 9. Verification after provisioning

Run in this order; record every output in the restricted pack. Any unexpected result is an abort (section 14) and,
inside the window, means rollback (W3: any W1 or W2 FAIL means rollback, without diagnosing first).

1. **Post-forward digest** (W1): F's postcondition passed and the catalog digest from a new session equals the
   rehearsed post-state.
2. **Split state** through RT with `foundation:db-privilege-check --split-state` → `split=1`, exit 0
   (`FoundationDbPrivilegeCheckCommand.php:31-37@6cf14788`).
3. **Grant dry run** (section 7) → `objects_to_change: 0`.
4. **Privilege check** through RT → `DB PRIVILEGE CHECK: MATCH` with check 19 PASS (section 7).
5. **Authentication** (section 6 step 5) → all four answers as expected; then M9.
6. **The preflight, verified dry** (after the switch is set to 1, before any deploy). The repository has no standalone preflight entry
   point; its checks are re-proven one by one, read-only:

   | Preflight function (`scripts/lib/r6-migrate.sh@6cf14788`) | Read-only proof | Expected |
   |---|---|---|
   | `dms_r6_switch_read` (`:175-180`) | the read-back of section 8 and M1–M8, M11 | as stated |
   | `_dms_r6_socket_check` (`:271-307`) | `readlink -f`; `stat -c '%U %a %F' <PostgreSQL socket dir>/.s.PGSQL.<port>`; the ancestry loop of P9 on the socket directory | canonical; owned by `<PostgreSQL OS account>`, a socket; no foreign-writable directory |
   | `_dms_r6_no_migrator_process` (`:365-412`) | M9 | nothing |
   | `_dms_r6_migrator_isolated` (`:565-587`) | M10 | as stated |
   | `_dms_r6_migration_connection_check` (`:525-546`) | MG with `select s.system_identifier::text, pg_catalog.current_database()::text, extract(epoch from pg_catalog.pg_postmaster_start_time())::bigint::text from pg_catalog.pg_control_system() s;` piped to `sha256sum`, and the same query through R1 piped to `sha256sum` | equal digests (no value printed); the positive MG test `t|t|t|t` |
   | `_dms_r6_state_agrees` (`:548-557`) | step 2 and the switch read-back | `split=1` and `DMS_R6_MIGRATOR=1` |

   Then M9 again. The authoritative run of `dms_r6_preflight` is the first deploy after the freeze ends, which refuses
   before its first mutation if any of these fails (`scripts/deploy-vps.sh:252-266@6cf14788`).
7. **Isolation gate** (read-only):

   ```bash
   bash <app dir>/scripts/verify-runtime-isolation.sh --app-dir <app dir> \
     --identity-file <app dir>/deploy/runtime-identity.conf \
     --additional-forbidden-users <migration OS account> --require-host
   ```

   Expected: exit 0, no `FAIL`, no `SKIP` for complete account enumeration, and in particular: `no other account has
   '<runtime group>' as its primary group` and `no other group name shares the gid of '<runtime group>'`
   (`scripts/verify-runtime-isolation.sh:217-238@6cf14788`); `<path> carries no extended ACL` for every private path
   (`:479-493`; the release removes extended ACLs inside the declared private trees only,
   `scripts/lib/runtime-privsep.sh:374-375@6cf14788`); for `<migration OS account>`: the canary passes and it cannot
   read the environment file, cannot read or traverse any private path and cannot read `bootstrap/cache/config.php`
   (`:524-566`). The deploy and the rollback add the account to the forbidden list only while the switch is 1
   (`scripts/deploy-vps.sh:628`, `scripts/rollback-vps.sh:510-517@6cf14788`).
8. **The owner's read-only R6-A pack** ([database-least-privilege-r6](../architecture/database-least-privilege-r6.md),
   section 9) as the runtime: every runtime attribute false except login (inherit as recorded), no membership in
   `<owner role>`, zero objects owned by the runtime, zero UPDATE/DELETE/TRUNCATE on append-only tables, every guard
   trigger `tgenabled = 'O'`. Then smoke (W2 part 2).

### False-DRIFT behaviours (safe direction)

The check fails closed: each of these makes it report DRIFT although the state grants nothing extra or is a
hardening. None is fixed by editing the check, the baseline or the registry in the window. Each is avoided by the
approved forward; if one appears, **stop** (section 14).

| Behaviour | What the check prints | Meaning |
|---|---|---|
| a hardening `REVOKE` of a PostgreSQL built-in PUBLIC grant (a `pg_catalog` function, a language, a system view) | `surface: missing <baseline line>` | the pinned baseline line is required; removing it is a reviewed baseline change, not a provisioning step |
| `REVOKE` of a guard function's PUBLIC EXECUTE or of a table row type's PUBLIC USAGE | `surface: missing function\|public.<guard>()\|EXECUTE\|PUBLIC\|NO` or `type\|public.<table>\|USAGE\|PUBLIC\|NO` | the expected set requires these PostgreSQL defaults (`RuntimePrivilegeSurface.php:350-361@0cfe0e35`); a trigger function cannot be called directly |
| `pg_stat_statements` at a version other than 1.10 | extra or missing extension-member lines | the baseline pins 1.10 (P5) |
| monitoring memberships other than exactly the two, WITH INHERIT TRUE | `surface: missing membership\|pg_read_all_stats\|INHERIT\|RUNTIME\|NO` (or an extra membership); check 2 also flags a SET-only membership | D-Q1 allows exactly these two, inherited; SET is optional |
| a default-privilege row that narrows a built-in default and lists the entries it keeps (for example PUBLIC EXECUTE on new functions), or any default privilege beyond the floor | `surface: extra default privilege\|…` and check 15 | the forward leaves zero rows |
| a role or database default beyond the three safe pins | `surface: extra role setting\|…` | P7 |
| a redundant direct grant to the runtime that duplicates a PUBLIC default (for example USAGE on `pg_catalog`) | `surface: extra …\|RUNTIME\|…` | the surface is exact; a duplicate is an extra item |
| PUBLIC CONNECT or TEMPORARY left on `postgres`, `template1` or another database, or PUBLIC TEMPORARY on the application database | `surface: extra database\|…\|PUBLIC\|NO` and check 5 | the forward revokes them on every other database |
| a runtime grant or ownership in another database | `surface: extra object in another database\|OTHER_DATABASE …` | P6 |
| a server minor outside `160015`–`160016` | a `NOTE` about the minor, then DRIFT on any catalog difference | P4; a new minor needs a reviewed delta PR |

The reverse is also accepted by design: the runtime can always make the check report DRIFT (for example by creating a
large object it then owns). That stops a deploy, the safe direction; it never yields a false MATCH
(`DatabasePrivilegeCheck.php:64-66@0cfe0e35`).

## 10. Rollback

1. **A code rollback never undoes roles.** `scripts/rollback-vps.sh` rolls code back only (CG-15); the layout, the
   memberships and the switch stay.
2. **While split, a code rollback below R6-B4 is refused.** The guard reads the switch first (an untrusted file
   refuses every target), allows a target that carries `scripts/lib/r6-migrate.sh`, refuses when the switch is 1, and
   otherwise probes the split state read-only without application code; it refuses before the backup and the checkout
   (`scripts/lib/r6-migrate.sh:720-738@6cf14788`, called at `scripts/rollback-vps.sh:287-298@6cf14788`). Such a target
   would migrate as the runtime, which can no longer create anything. Note: the guard runs after the rollback's
   privilege-separation preflight and trust check (`rollback-vps.sh:260,264@6cf14788`), not before every mutation
   (OD-R6-2 row A12 item 1 is open).
3. **The privilege inverse is OD-R6-2's exact inverse, never improvised.** T reverses every difference inside the
   digest scope (T1: owners, ACL entries with their grantors, default privileges, memberships, function settings,
   role and database settings, database grants) and then drops exactly the roles R6-D created, each behind a guard
   (T2), in **one transaction**, with precondition "digest = post-state" and postcondition "digest = IAR-0". It runs
   through the held root shell exactly like F. The host inverse restores the switch file to its recorded pre-state
   (absent), then `pg_hba`/`pg_ident` from their copies (validated, reloaded, R1 probe re-run), then removes
   `<migration OS account>` only after proving it owns no file and runs no process. Order on a rollback: client stop
   re-established, switch restored, T, the authentication files, the account, the manifest compared, then the
   post-inverse state (digest = IAR-0; the restore tooling classifies the cluster as pre-split; smoke).
4. **Not an inverse:** `foundation:db-privilege-apply --print-sql --rollback` prints only the runtime grants' inverse,
   without the grantor, and only prints (`FoundationDbPrivilegeApplyCommand.php:23-24,52-53@b560005c`;
   `RuntimeGrantPlan.php:30-33@b560005c`). `REASSIGN OWNED` moves ownership only and also reassigns databases the role
   owns: it is an emergency fallback under the owner's NEITHER procedure, with its residual difference recorded, and
   never the rollback. The architecture document's REASSIGN-based outline
   ([database-least-privilege-r6](../architecture/database-least-privilege-r6.md), section 8) is superseded for
   execution by the OD-R6-2 exact inverse.
5. **Validity.** T is valid only while production's digest equals the post-state. After the first change inside the
   digest scope (for example the first switch-1 deploy that migrates), only a forward fix or the owner's fallback
   remains; a post-window inverse needs the checklist's mini Gate B first.

## 11. Interrupted execution

"Detect" commands are read-only. A reboot at any point goes to the checklist's after-reboot procedure first
(re-establish the client stop, the locks and the held sessions), then to the state classification (W0).

| Step | Atomic? | What an interruption can leave | Detect | The only permitted continuations |
|---|---|---|---|---|
| Gate B (held sessions, staging, client stop) | no | some clients stopped, staged files present | the host manifest against its pre-state; unit states | restore every client that was stopped, then the Gate B abort disposition; never the forward |
| HF1 account | no (several account files) | no account; a conforming account; a partial or non-conforming one | `getent passwd <migration OS account>`, `getent group …`, M1–M11 | absent: re-run HF1; conforming: continue; anything else: stop, owner decision; removal only as the host inverse states |
| HF2 `pg_ident`, HF3 `pg_hba` before reload | no | old or new file on disk, not loaded; a malformed file | sha256 against the staged file and the copy; the error counts of section 6 | install the staged file again, or restore the copy; **never reload with an error** |
| HF3 reload | yes (server side) | new rules active, or the old ones kept if the files were invalid | R1 probe; section 6 step 5 | proceed only if both tests pass; otherwise restore the copies, re-validate, reload, R1 probe |
| F (forward SQL) | **yes**, one transaction | PRE (rolled back) or POST (committed); a connection lost at commit leaves it unknown until classified | W0: the digest from a new session, plus both split definitions (owner-role existence and `--split-state`) | PRE: retry only as W0 allows, with the cause recorded, before the latest forward start, else close the window; POST: continue at W1/W2 or decide rollback; NEITHER: stop every change, owner decision (checklist NEITHER procedure) |
| runtime grants (in F, or `--apply`) | **yes**, one transaction with an in-transaction re-check (`FoundationDbPrivilegeApplyCommand.php:184-213@b560005c`) | all or nothing | the dry run (`objects_to_change`) | re-run the staged vehicle; it is idempotent |
| HF4 switch file | no (a file write) | absent, old, new or truncated file; a malformed or incomplete file is refused by every reader (fail closed) | section 8 read-back | GO path: write the staged file again; rollback path: restore the recorded pre-state |
| application restart and smoke (W2 part 2) | no | the application serving on the split database | smoke, RT check | any FAIL means rollback (W3) |
| T (inverse SQL) | **yes**, one transaction | POST (rolled back) or PRE | as F | as F; NEITHER: owner decision |
| host inverse | no | some host entries restored | the manifest against its pre-state | finish the remaining host-inverse steps from the content copies |
| the first switch-1 deploy (after the freeze) | no (runner steps; each migration in its own transaction; the apply one transaction) | some migrations applied; the deploy NOT GO before smoke if the apply or the check failed (`scripts/lib/r6-migrate.sh:676-707@6cf14788`) | the operator's `verify <deploy-id>`; RT check; `migrate:status` through RT | the deploy runbooks' recovery ([vps-deploy-evidence-timeout-recovery-runbook](vps-deploy-evidence-timeout-recovery-runbook.md), [vps-deploy-rollback-runbook](vps-deploy-rollback-runbook.md)); never a hand-run migrate; never switch 0 to get past a refusal (refused while split) |

## 12. Role lifecycle

1. **Creation:** only by the approved forward F, inside the authorised window: `CREATE ROLE` with every elevated
   attribute explicitly off and no password.
2. **Grant changes:** only through reviewed releases. A new table declares its class in its migration
   (`#[RuntimePrivilegeClass]`), historical tables are classified in `config/runtime_privilege_classes.php`; every
   switch-1 deploy applies the classes with `foundation:db-privilege-apply --apply` as the migration account and stops
   unless `foundation:db-privilege-check` is MATCH (`scripts/lib/r6-migrate.sh:680-707@6cf14788`). A guard trigger or
   guard function change updates its pin in the same PR. Never a hand-typed grant.
3. **Membership rules:** `<migration login>` in `<owner role>` only, INHERIT FALSE, SET TRUE, ADMIN FALSE;
   `<runtime role>` only in `pg_read_all_stats` and `pg_read_all_settings`, INHERIT TRUE; `<runtime role>` is never a
   member of `<owner role>`; no other membership, no grant option, no ADMIN OPTION (check 14).
4. **Never, for any application role:** SUPERUSER, CREATEDB, CREATEROLE, BYPASSRLS or REPLICATION (rule 245 #5); a
   login for `<owner role>`; a password or a TCP route for `<migration login>`; SECURITY DEFINER without the rule 245
   conditions.
5. **Decommissioning:** a role R6-D created is dropped only by the exact inverse T2, behind its guard (no ownership,
   no ACL reference, no membership left). Outside the inverse, a role is made NOLOGIN and kept until an explicit owner
   decision; `DROP OWNED` is never used.
6. **Credentials:** `<migration login>` has none (peer only). The runtime's database credential stays where it is,
   in the environment file; no command in this runbook prints, copies or records it, and every refusal of the R6 code
   withholds configured values. **No credential rotation is authorised now**: a rotation is a separate owner decision.

## 13. Administrative recovery

| Breakage | Effect | What the operator does |
|---|---|---|
| the migration login (peer refused, map error, role missing) | the preflight refuses the deploy before its first mutation; the running release is untouched | no deploy; diagnose read-only (section 6 views, MG tests, R1 probe); repair only by a recorded, reviewed host change or the exact inverse; never a password, never a TCP rule |
| the switch file (untrusted, malformed, wrong value) | every deploy and every rollback refused (`r6-migrate.sh:723@6cf14788`) | restore it from its recorded copy through the held root shell, then the section 8 read-back |
| peer authentication (uid changed, map lost after a package update) | as the migration login | as the migration login; the account's uid is part of the recorded manifest |
| the privilege check (DRIFT, CANNOT VERIFY) after the window | a switch-1 deploy stops after its migrate step, before smoke (`r6-migrate.sh:698-707@6cf14788`) | no further deploy; record the `--json` output in the restricted pack; remediate through a reviewed release or the exact inverse while it is valid; never a hand grant |
| the held root shell lost in the window | host steps impossible | database state only through the held superuser session (the checklist's path 2, with its staged copy); the host inverse waits for a root route |
| both held sessions, or SSH, lost | no route | the provider console reaches the same OS login; root again only through `<administrator account>` and its sudo password; then the after-reboot procedure and W0 |
| sudo or the administrator password broken | **no privileged route at all** | none on the host. Root's password is locked and root has no SSH login (rule 235); the console reaches the same login |

**Plainly: a sudo-independent recovery route is NOT established.** No provider answer is recorded, no such route has
been demonstrated, and the risk acceptance that would stand in for it is an **open owner decision** (RA-A9, not
approved). Until one of them is resolved, database superuser access, the exact inverse and any host fix depend on sudo
and, failing that, on provider assistance of unknown availability. That is why the root shell and the superuser
session are held open, on independent transports, for the whole window, and closed only after both are re-proven from
new logins at the end of the window.

## 14. Operator abort conditions

**Stop immediately** on any of these:

1. any `DRIFT` or `CANNOT VERIFY` from `foundation:db-privilege-check`, or any check line other than `PASS` (a
   `NOTE` only as section 7 allows);
2. any refusal of the R6-B4 preflight, the migrate step or the rollback guard (a line ending `NOT GO`);
3. `server_version_num` other than `160015` or `160016`, a `NOTE` about the server's minor, or a client older than
   16.15;
4. a backup or the pre-window dump not verified from its own evidence;
5. an unknown client connection: any session in `pg_stat_activity` that the window's allowlist does not name, a
   prepared transaction, or a transaction older than the checklist's bound;
6. a changed SSH host key (stop and escalate; never accept or re-fetch it, CG-14);
7. an error count above zero in `pg_hba_file_rules` or `pg_ident_file_mappings`;
8. any sha256 mismatch of a staged artefact, or any lint failure;
9. a digest that equals neither the pre-state nor the post-state (NEITHER);
10. a precondition of section 4 not PASS, or any changed pre-state value;
11. `PRODUCTION_TARGET` not `VERIFIED`, or any doubt about the target host;
12. a process, cron, at or linger entry, file or database session of `<migration OS account>` that a step did not
    expect;
13. a held session lost, or the administrator password not proven;
14. a time bound of the window passed: the latest forward start before F began (F is then not started), or the latest
    rollback start without a written decision (the owner decides; nothing else changes).

**What "stop" means:** no further mutation of any kind. Record the time (WITA), the step and the output in the
restricted pack. Do not diagnose by changing anything. If the forward has committed, the only permitted change is the
exact inverse under the approved checklist (inside the window, any W1 or W2 FAIL means rollback); a NEITHER state goes
to the owner. Never retry a refused command with different options, never edit the switch, the check, the baseline
or the registry to obtain MATCH, and never infer the owner's decision.

## 15. Gaps before this runbook can be executed

| Gap | Where it stands (2026-11-30) |
|---|---|
| R6-B4 (PR #715) merged and released | not merged |
| R6-B3c (PR #716) merged and released, after #715 (they conflict in two files) | not merged |
| R6-B4 follow-ups F1, F2, F3, F6 | not started |
| OD-R6-2: an approved version; the generator G, the lint L, the catalog digest, the host scripts and the staged artefacts | not approved; none of these exists in the repository |
| RT (section 3) rehearsed on SYN-VM, or the owner role name supplied to the runtime's configuration by a reviewed change | not done; outside a deploy the check is CANNOT VERIFY with the cached configuration |
| a read-only preflight entry point (section 9 step 6 re-proves the checks by hand) | none |
| the preflight's client-version check (OD-R6-2 A26 item 5) and the rollback guard before every mutation (A12 item 1) | open |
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
