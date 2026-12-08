# ROLL-5 — Backup & Restore Drill Runbook

Part of **ROLL-5-1 — Five Branch Controlled Production Rollout Readiness** and
**ROLL-5-1A — Staging Restore Drill Evidence & Stage-1 GO Clearance**.

> ⚠️ **Production DB must NEVER be overwritten by a restore drill.** A restore
> drill is performed **only** against a staging/test/disposable database.
> `migrate:fresh`, `db:wipe`, `schema:drop`, and `migrate:reset` are forbidden on
> any environment. `production_overwrite` in the evidence MUST be exactly `false`.

The ROLL-5 readiness command detects and **validates** restore-drill evidence:

```bash
php artisan rollout:restore-drill-evidence            # validate evidence (GO/WATCH/FAIL)
php artisan rollout:restore-drill-evidence --json
php artisan rollout:restore-drill-evidence --strict   # exit non-zero on FAIL
php artisan rollout:five-branch-readiness --json | jq '.signals[] | select(.key=="restore_drill_evidence")'
```

If no evidence is found, the `restore_drill_evidence` signal is **WATCH** (never a
fake GO). Missing/stale/incomplete = WATCH; unsafe (production overwrite, failed
restore, invalid schema, leaked secret/PII) = **FAIL**. It must be **GO** before
declaring Stage-1 GO.

---

## 1. Backup file location

- Automated deploy backups: `storage/app/backups/deploy/*.sql` (ENT-12, written by `scripts/backup-vps.sh` / `scripts/deploy-vps-runner.sh`).
- Manual backup: `bash scripts/backup-vps.sh` (fail-fast, `pg_dump`, retention prune).

## 2. Restore target — staging / test / disposable ONLY

Two supported safe options. Prefer **Option 2** (the isolated VM drill) when an isolated drill host
is available; production is never touched.

**Option 1 — dedicated staging VPS/database:** restore the latest production
backup into the staging database only, verify app boot + health/read-only routes
+ migrations, and record the ROLL-5-1A evidence JSON.

**Option 2 — the isolated VM drill (R6-B6; owner directive "R6-B6 ISOLATED RESTORE DRILL", 2026-11-25):**
the only supported way to replay a backup for a drill. Design and evidence:
[r6-b6-isolated-restore-drill-design](../architecture/r6-b6-isolated-restore-drill-design.md).

- **The in-place drill is retired (finding A-1).** `scripts/rollout-restore-drill.sh` used to replay the backup as
  the PostgreSQL superuser on the host's own cluster. It now verifies the backup read-only (trusted digest, source
  checks, staged copy, pinned client, owner roles, runtime ownership gate), then refuses with exit 3. It creates,
  replays and drops nothing, and writes no evidence.
- **The drill runs only on an isolated drill host, in a disposable VM** (D1): never on the production host, which the
  orchestrator refuses. Each drill boots one fresh VM from a pinned, digest-verified image, with no network device, at
  most 1 vCPU, 2 GiB RAM, a 10 GiB disk and 30 minutes, one drill at a time (D6). Inside the VM, the replay runs in a
  systemd system unit under DynamicUser (D2), as a non-superuser role (D4), in psql restricted mode with the load
  guard (D5).
- **Inputs:**
  - the backup, which must be a **pg_dump 16 custom-format archive** (`pg_dump -Fc`). A plain-SQL backup is refused
    (PR-6). Its TOC must hold only the object types the application produces, the `public` schema, owners from the
    manifest and allowlisted extensions;
  - its SHA-256 from an independent record;
  - a role manifest signed with `ssh-keygen -Y sign -n dms-restore-role-manifest` by a principal of the drill host's
    trust anchor (D3), and not listed in the drill host's revocation list. The VM never connects to production
    PostgreSQL.
  - **Manifest contract 3 (R6-B6-REOPEN-1; pending reacceptance, rule 250).** Contract 2's keys plus
    `DMS_ROLE_MANIFEST_DEFAULT_ACL_ONLY_ROLES` (roles that may own default-privilege entries and nothing else) and
    `DMS_ROLE_MANIFEST_GRANT_ONLY_ROLES` (roles that receive privileges and own nothing), each a role list or `none`.
    Both lists are subsets of `ROLES` and never overlap. The R6 owner role is never grant-only; the runtime is
    grant-only only after R6 (`R6_OWNER_ROLE` set). Under contract 2 both read as `none`, and any `DEFAULT ACL` entry
    is refused. Classify the roles from the IAR-0 inventory only: a role listed wrongly fails closed (an owning role
    listed as grant-only is refused at the TOC; an owning role left out gives `toc_owners=subset`).
  - **Which TOC entries are accepted (rule 250 #7):** at most one `SCHEMA - public <owner>` line (the runtime before
    R6, the R6 owner after), and `DEFAULT ACL` lines only for TABLES or SEQUENCES in no schema or `public`, granting
    only SELECT, INSERT, UPDATE, DELETE (tables) or USAGE, SELECT, UPDATE (sequences). PUBLIC, REVOKE and WITH GRANT
    OPTION are refused. The guest never runs these entries' text: the restore role re-creates their effect from the
    host-parsed fields.
- **Output:** two records per drill, a STARTED record and its outcome (GO, FAIL, REFUSED or ABORTED). Records of
  evidence contract 6 (R6-B6-REOPEN-1) also carry the archive's TOC facts, or a marker for each (below). They are signed
  by the drill host's **separate signer account**, published atomically, chained by sha256 and appended to the
  independent witness (D10, PR-9, contract 4). The drill prints each record's head digest: copy it to a store outside
  the drill host. A record is not ROLL-5-1A JSON. The
  readiness service does not read it yet (a separate change), so `restore_drill_evidence` stays at WATCH until then.
- **Drill host provisioning (owner; not automated).** Never on the production host. The reference layout is
  `deploy/restore-drill-vm/ci/provision-drill-host.sh` (CI only); the design is in design §0.12.
  - All drill code installed **root-owned** outside any checkout (`/usr/local/lib/dms-restore-drill/`), in
    directories no other identity can write. The signer verifies this itself and records
    `INSTALL=root:<code digest>,config:<configuration digest>`; it refuses a GO from any other install, and a GO whose
    install changed since the run started. The code digest covers the drill code and the QEMU, qemu-img and pg_restore
    binaries. The configuration digest covers `/etc/dms-restore-drill/*.conf`, the manifest anchor and revocation list,
    and the drill's sudoers rules (`/etc/dms-restore-drill/sudoers`).
  - Accounts, each owning only its own state, with no login and no other sudo right:
    - the **operator**, a person, who places the backup (`pg_dump -Fc`) and the signed manifest in the **inbox**
      (`/var/lib/dms-restore-drill/inbox`, group `dmsdrill-inbox`, mode 2770, files 0640);
    - the **runner** (`dmsdrill-runner`, also in `dmsdrill-inbox`), which runs the installed orchestrator. Its work
      directory must be a tmpfs, and the host must have **no swap**: the staged copy and the input disk are
      plaintext-equivalent. The orchestrator refuses to run while swap is active;
    - the **signer** (signing key, `allowed_signers` with `namespaces="dms-restore-drill-evidence"`, store, head log);
    - the **witness** (the append-only head log).
    The signer's state directory (store, head log and working files) and the witness's log directory are each a
    **mount point of a file system of their own**: a small dedicated partition, not a subvolume or thin volume that
    shares space. Then nobody else can fill them and stop a publication half way. The signer verifies the mount points
    and refuses a GO otherwise.
    - the **QEMU** account (a member of `kvm`; `/dev/kvm` root:kvm 0660; no sudoers rule). Its VM work directory is a
      **file system of its own**, for example a dedicated partition of at least 12 GiB, under a root-owned parent
      directory. The supervisor refuses otherwise, so a full VM disk can never fill the evidence store.
  - The **supervisor** (`restore-drill-supervisor.sh`, run as root by the runner only) starts the archive inspection in
    a DynamicUser system unit and QEMU in the system unit `dmsqemu.service`: no network, cgroup killed at the time
    limit, no swap, no core dump, no socket of any kind (no host daemon such as the DNS resolver is reachable), no
    io_uring and no namespaces, a private `/dev/shm`, bounded CPU, I/O and file size. It starts one VM at a time, and each run's VM boots only once. No AppArmor
    exception and no lingering user manager are needed.
  - Root-owned configuration in `/etc/dms-restore-drill/`, mode 0644 (paths only, no secret): `drill.conf`,
    `signer.conf` (`DMS_SIGNER_PROFILE=drill-host`, `DMS_SIGNER_IMAGE_SHA256` the allowed image digests),
    `witness.conf`, `qemu.conf` (the pinned image and digest, the QEMU binaries) and `supervisor.conf`. The drill image
    is root-owned.
  - Exactly these sudoers rules. Use `Defaults!<the four commands> !use_pty, !log_input, !log_output`, and the same
    commands' `rlimit_*` defaults exactly as `provision-drill-host.sh` writes them: `rlimit_nproc=infinity`,
    `rlimit_cpu=infinity`, `rlimit_as=infinity`, `rlimit_data=infinity`, `rlimit_fsize=infinity`,
    `rlimit_locks=infinity`, `rlimit_nofile=65536`, `rlimit_stack=8388608`, `rlimit_memlock=8388608`, `rlimit_core=0`.
    Then a caller's resource limits never reach the drill identities. The orchestrator and the signer refuse to run
    when the process, CPU or address-space limit is not unlimited. No SETENV, and `secure_path` set. The rules live in `/etc/dms-restore-drill/sudoers`: check it with `visudo -c` at mode 0440,
    then make it 0444 so the signer can digest it. The drop-in `/etc/sudoers.d/dms-restore-drill` (0440) holds only
    `@include /etc/dms-restore-drill/sudoers`:
    - operator → runner: the orchestrator `*`;
    - operator → witness: `show` (the operator has **no** route to the signer);
    - runner → signer: `sign`, `verify`;
    - runner → root: the supervisor's `inspect *` and `vm *`;
    - runner → witness: `show`;
    - signer → witness: `append *`, `show`.
  - Before the first drill: write down the signer key's fingerprint outside the host (it is the anchor every exported
    store is verified against), and the expected INSTALL digest of this host's install. The configuration part names
    this host's accounts, so it is per host, not per release.
  - After every drill: copy the witness log (`show`) off the host. It is the independently retained record of every
    evidence digest. `show` ends after 30 seconds, so read it to the end at once (a reader that stalls gets a
    truncated copy and exit 137).
  - **A record published but not witnessed** (the signer says so, and every later record is refused): root runs the
    signer's `recover-head` **as the signer account through sudo**, so the pinned limits apply. It refuses unless the
    store verifies and the witness and the head log are each at most one record behind. If an environmental stall (a hung disk,
    sudo or PAM) leaves a drill hanging after its VM, only root can end it; its run is then closed by the next start as
    `ABORTED:unclosed_after_boot`.
  - `DMS_DRILL_LOCALE` must equal the production database's locale. Generated values and indexes depend on it.
  - The image is built by `scripts/restore-drill-vm-image.sh` with the drill host's extension allowlist, and the image
    keeps exactly those extensions. For production it is **`pg_stat_statements`**, production's only extension (R6-B8):
    - build the image with the allowlist `pg_stat_statements` (from the verified Ubuntu archive, `host-apt`);
    - set `DMS_DRILL_EXTENSION_ALLOWLIST=pg_stat_statements` in `drill.conf`;
    - record the image properties and pin the image digest in `qemu.conf`.
    Every extension the archive creates must be named in the signed contract's `DMS_ENV_EXTENSIONS` at the image's
    exact version, or the drill is refused before boot. The guest creates only the archive's own extensions.
    Every other extension stays refused. Widening the allowlist further needs a production-side check first that no
    table belongs to an extension (`pg_stat_statements` owns only views and functions).
- **Reading a FAIL with SQLSTATE 42883** (undefined function) in pre-data or post-data: a DEFAULT, CHECK, generated
  column or index names a function of the dump. The restore order keeps every dump function out of the database until
  the end, so no code from the backup can run (P5-1). For an honest schema, it means the schema uses its own
  functions outside triggers, which the drill does not accept.
- **Restore Environment Compatibility Contract (F3, RECORD AND PIN).** A drill reports GO only for production's
  restore environment as recorded in a contract the owner signed. Specification: `scripts/lib/restore-envcontract.sh`.
  - **Collect** production's values read-only with `scripts/restore-env-contract-collect.sh <database>`. Only with a
    separate owner authorization, on the production database host, as the account and connection settings of the
    real restore. It prints an UNSIGNED DRAFT and changes nothing.
  - **Review** every line. Fill in the id (8–64 of `a-z0-9-`), the issuing principal and the validity window (at most
    90 days).
  - **Sign** offline with the owner key: `ssh-keygen -Y sign -f <owner key> -n dms-restore-env-contract <file>`.
    Never edit the file after signing; a signature on another namespace is refused. The manifest anchor serves both
    namespaces: a `namespaces="…"` restriction on its line must list `dms-restore-role-manifest` and
    `dms-restore-env-contract`, or contracts are refused.
  - **Bind:** the next role manifest (contract 2) names the contract's sha256 in
    `DMS_ROLE_MANIFEST_ENV_CONTRACT_SHA256`. Copy both, with their `.sig` files, into the inbox.
  - **Classes, checked before any VM boots:**
    - exact, against the drill image's properties: PG major, UTF8, libc provider, collate = ctype, collation version,
      glibc, ICU, tzdata, extensions, locales present;
    - compatible: same major, image minor 16.15 or later and never older than production's. A GO carries over only
      to a restore on a PostgreSQL minor at least the drill image's: before a recovery relies on a drill GO, patch
      the target to that minor, or drill on an image of the target's exact minor.
    - pinned: sixteen restore-session settings, applied to every restore session. The guest measures the environment
      at the end of each of the six restore sessions (behind a per-session nonce the archive cannot forge) and once
      more in a fresh one; any difference reports `inconsistent`. A setting the archive changes and resets within one
      session is not seen; production's restore runs the same statements.
    - `xmloption` must be `content` and `standard_conforming_strings` must be `on`: pg_restore's own preamble sets
      both in every restore session, in production as in the drill. The collector notes another server value on
      stderr; the verifier refuses it.
    - collation version: `none` for C, POSIX and C.* locales; otherwise the image's glibc version. A database that
      recorded another (stale) version is refused before boot.
  - **Evidence store:** records of evidence contract 5 carry the environment contract. A store holding records of an
    earlier contract cannot be extended; start a new store (new store id) and keep the old one, with its witness
    copies, for reference. Exception: evidence contract 6 (R6-B6-REOPEN-1) extends a contract-5 store; the verifier
    accepts both contracts in one store and chain, and every new record is written as contract 6.
  - **Retention:** keep every signed role manifest and environment contract, with its `.sig`, for as long as a record
    naming its sha256 is kept. An independent verifier needs them to check a record.
  - **When production changes** (PostgreSQL minor or major, OS packages, locale, server or role settings), collect and
    sign a new contract. Revoke the old one in the revocation list (`revoked <id>`). If the drill image no longer
    matches, rebuild it so its properties do.
- **Reading an environment refusal or FAIL:**
  - `REFUSED:env_contract`: the contract is missing, unsigned, expired, revoked, or not the one the manifest names.
  - `REFUSED:env_compatibility`: the drill image cannot reproduce production's environment (the message names the
    property). Rebuild the image or record a new contract.
  - `FAIL:env_mismatch`: the guest did not report the contract's environment, or a restore session ended in another
    one (`inconsistent`: the archive itself changed a pinned setting).
  - `FAIL:image_properties_mismatch`: the booted image is not the one whose properties were checked.
- **Reading the TOC facts (evidence contract 6, OD-TOC option (i); owner directive 2026-11-30 §8).** Read them only
  from a store copy that `dms_evidence_verify_store` verified. The facts are collected together at the start of
  `archive_size`:
  - `toc_sha256` with `pg_restore_version`: the sha256 of the validated TOC listing, produced under `TZ=UTC` and
    `LC_ALL=C`. Two records of the same archive under the same `pg_restore` version must be equal; a mismatch is an
    incident of the drill host. Under different versions both are kept and neither is a mismatch;
  - `toc_owners` (`equal` or `subset`), `toc_owners_sha256` and `toc_owners_missing`: the TOC owner set against the
    manifest's owning roles (`ROLES` minus `GRANT_ONLY_ROLES`). No record names a role;
  - `data_bytes`, `d6_working_mib` and `d6_fits`: the uncompressed data size and its D6 verdict.
  Which form each record carries (the custody log copies the same token):

  | Outcome record | Each of the three facts |
  |---|---|
  | STARTED | no fact field |
  | REFUSED or ABORTED at any stage before `archive_size` (`lock` … `archive_p5`) | `NOT_REACHED:<stage>` |
  | `ABORTED:archive_size` | `UNAVAILABLE:archive_size` |
  | `REFUSED:archive_size` (D6 only; no input disk, no VM boot) | the values, `d6_fits=no` |
  | REFUSED or ABORTED at `input_disk`, for any reason | `UNAVAILABLE:input_disk` |
  | `ABORTED:vm`, `REFUSED:vm_launch`, `ABORTED:vm_no_status`, GO, FAIL | the values, `d6_fits=yes` |
  | `ABORTED:unclosed`, `ABORTED:unclosed_after_boot` (written by the signer) | `UNAVAILABLE:<that stage>` |

  A refusal before the run is recordable (`arguments`, `production_host`, `configuration`, lock contention, a start the
  signer will not open) produces no record. A record whose facts depart from this table is refused by the signer and
  the verifier. A marker is never a fact: it never satisfies an acceptance or custody rule.
- **RSM custody log (R6-C2 runs only).** Before any result of an R6-C2 run counts, write to the custody log the record's
  sequence number, its sha256, the witnessed head digest (kept off-host), and each of the three facts as signed: the
  value, or the marker with its stage. `dms_evidence_custody_facts` (`scripts/lib/restore-evidence.sh`) prints that line
  from a verified record, or from `-` for a run with no record; it changes nothing. The RSM's fact fields take values
  only from a record past the staged copy's re-hash (`ABORTED:vm`, `REFUSED:vm_launch`, `ABORTED:vm_no_status`, GO,
  FAIL); the values of `REFUSED:archive_size` and every marker go to the custody log only, and the fields stay "not yet
  established". A run that produced no outcome record gets the entry `signed_record=NOT_REACHED`, each fact
  `NOT_REACHED`, and no result of it counts. R6-C2 acceptance needs `toc_owners=equal`; `subset` or any marker sets
  `counts=no`. Treat any R6-C2 `REFUSED:input_disk` as a possible integrity event until its cause is established.
- **Reading an archive refusal or FAIL (R6-B6-REOPEN-1):**
  - `REFUSED:archive_toc`: a TOC or `DEFAULT ACL` statement outside the accepted forms (a second schema, a SCHEMA
    line of another form, FUNCTIONS, TYPES or SCHEMAS defaults, PUBLIC, REVOKE, WITH GRANT OPTION, an owner outside
    the manifest, an entry owned by a grant-only role). No facts: the record carries `NOT_REACHED:archive_toc`.
  - `REFUSED:archive_size`: the data does not fit D6 (`d6_fits=no`). The record carries the facts; no VM booted.
  - FAIL with a schema-owner or default-privilege mismatch, or a DEFAULT-ACL-only or grant-only role owning an object:
    the guest's catalog is not what the host parsed from the archive. Never GO.
- **Reading a load-guard refusal (`FAIL:unit_exit_21`) or `environment_dependent` (`FAIL:unit_exit_22`):** a CHECK,
  generated column, partition key or index of the schema depends on the session or the cluster. Examples are the
  clock, the role, an XML expression, a value converted through its text form, or an object-id type such as
  `regclass` (full-text search ids included). The drill also re-evaluates every CHECK, generated column and index
  over the restored rows under several session settings; a difference FAILs as `environment_dependent`. Such an expression can hold in the drill and fail in a real restore, so the drill does not accept it.

```bash
# On the ISOLATED DRILL HOST only (never on production), as the operator, with both files in the inbox:
sudo -n -u dmsdrill-runner -- /usr/local/lib/dms-restore-drill/drill/scripts/restore-drill-vm.sh \
  --expected-sha256 <hex> --manifest /var/lib/dms-restore-drill/inbox/<manifest> \
  --env-contract /var/lib/dms-restore-drill/inbox/<environment contract> /var/lib/dms-restore-drill/inbox/<archive.dump>
# The witness log, to copy off the host after every drill (one line per evidence record; the last line is the head):
sudo -n -u dmsdrill-witness -- /usr/local/lib/dms-restore-drill/witness/restore-drill-evidence-witness.sh show
# Only after the signer reported a record published but not witnessed (root, as the signer account):
sudo -n -u dmsdrill-signer -- /usr/local/lib/dms-restore-drill/signer/restore-drill-evidence-signer.sh recover-head
# Production-side verification only (no replay; exit 3 by design):
bash scripts/rollout-restore-drill.sh --deploy-id <YYYYmmdd-HHMMSS>
```

Not authorised without a separate owner decision: building the drill VM on the production VPS, running any drill
against production data, and wiring the evidence into readiness.

**Option 3 — no safe restore target available:** do **not** fake GO. Leave the
`restore_drill_evidence` signal at WATCH and complete the action checklist below
when a staging/disposable target becomes available.

- The ENT-12 rehearsal harness `scripts/restore-rehearsal.sh` (DR rehearsal,
  different `restore-rehearsal.json` schema) remains available for ENT-12 DR
  readiness — it is **not** ROLL-5-1A evidence and is not parsed as such.
- The production restore helper `scripts/restore_postgres.sh <backup>` is a
  **separate, explicit, human-run** step — never invoked by a drill.

## 3. Required safety checks before ANY restore attempt

1. Print current production DB name (`echo "$DB_DATABASE"`).
2. Print target restore DB name.
3. Assert target DB name **is not equal** to the production DB name → else STOP.
4. Assert target name contains `restore_drill`, `staging`, or `test` → else STOP.
5. Assert the production host/DB is **not** overwritten (drill restores into the
   disposable target only).
6. Assert the backup file exists and is non-zero.
7. Restore command summary must **hide the password** (use `PGPASSWORD` env, never
   echo it into logs/evidence).
8. Use `createdb`/`dropdb` for the disposable target **only**, never production.
9. If any check fails → **STOP** (the drill script aborts with `set -euo pipefail`).

## 4. Production DB never overwritten

- No drill step targets the production database.
- No drill step calls `scripts/restore_postgres.sh`.
- No drill step runs `migrate:fresh`, `db:wipe`, `schema:drop`, or `migrate:reset`.

## 5. Verification checklist (on the staging/disposable restore)

- [ ] DB connectivity to the restored disposable DB.
- [ ] Migration table present / migrations consistent — no pending destructive drift.
- [ ] App/artisan boots (`php artisan --version`) — **no patient PII printed**.
- [ ] Health endpoints resolve: `/health/live` 200, `/health/ready` 200.
- [ ] Read-only sample counts only (branches / users / patients count — **no names, no KTP/NIK**).
- [ ] No KTP/NIK/raw patient notes/secrets exposed in any drill output or evidence file.

## 6. RPO / RTO draft (5-branch controlled rollout)

| Objective | Draft target (5 branches) | Notes |
|---|---|---|
| **RPO** (Recovery Point Objective) | ≤ 24 h | Daily automated backup before each deploy; increase frequency per branch load. |
| **RTO** (Recovery Time Objective) | ≤ 4 h | Single VPS pilot restore from latest `pg_dump`; revisit for HA/national scale. |

> These are **controlled-rollout drafts**, not an HA/DR certification. National
> scale RPO/RTO requires a separate scale-validation sprint.

## 7. Canonical evidence (ROLL-5-1A)

Evidence is written to `storage/app/readiness/restore-drills/latest.json`
(schema in `docs/evidence/rollout/restore-drill-template.md`). Create a blank
non-GO template with `php artisan rollout:restore-drill-evidence --create-template`.

```json
{
  "schema_version": 1,
  "drill_id": "roll-5-1a-YYYYMMDD-HHMMSS",
  "environment": "staging",
  "source_backup_path": "storage/app/backups/deploy/pre_auto_deploy_YYYYMMDD-HHMMSS.sql",
  "source_backup_size_bytes": 0,
  "restore_target": "daengtisiams_restore_drill_YYYYMMDD-HHMMSS",
  "production_overwrite": false,
  "started_at": "YYYY-MM-DDTHH:MM:SSZ",
  "completed_at": "YYYY-MM-DDTHH:MM:SSZ",
  "duration_seconds": 0,
  "operator": "ops",
  "commands_summary": ["sanitized command summary only — no secrets"],
  "verification": {
    "db_connectivity": "GO",
    "migration_consistency": "GO",
    "app_boot": "GO",
    "health_routes": "GO",
    "sample_readonly_queries": "GO",
    "pii_redaction_confirmed": true
  },
  "decision": "GO",
  "notes": ["no secrets, no raw PII, disposable DB dropped after evidence captured"]
}
```

After a successful drill, re-run and confirm Stage-1 clearance:

```bash
php artisan rollout:restore-drill-evidence --strict
php artisan rollout:five-branch-readiness --stage=1
```

### 7.1 Timestamp contract (RESTORE-DRILL-TIMESTAMP-FAITHFULNESS-1)

`completed_at` is the ONLY field the freshness verdict is derived from, and it has
exactly one legal form — the one `scripts/rollout-restore-drill.sh` writes with
`date -u +%Y-%m-%dT%H:%M:%SZ`:

```
YYYY-MM-DDTHH:MM:SSZ        UTC, second precision, literal trailing Z
```

The validator parses it format-exactly and requires an exact round-trip, so a
timestamp is accepted only when it faithfully identifies the instant it claims.
Anything the parser would have to change to make legal is rejected rather than
silently becoming a plausible date. Rejected examples: `2026-02-30T10:00:00Z`
(invalid calendar date), `2026-00-15T10:00:00Z` (month zero — rolls *backward*),
`2026-08-00T10:00:00Z` (day zero), `2026-08-20T25:00:00Z` (out-of-range hour),
`2025-01-01T00:00:00Z +2 years` (relative modifier), `yesterday`, `now`, a bare
epoch integer, an offset such as `+08:00`, and any surrounding whitespace.

`--json` reports the trust state as `timestamp_status`:

| `timestamp_status` | `age_hours` | Verdict | What the operator does |
|---|---|---|---|
| `valid` | number | `GO` if `age_hours <= 720`, else `WATCH` (`evidence_stale`) | nothing / re-run when stale |
| `missing` | `null` | `WATCH` (`evidence_timestamp_missing`) | re-run the drill so `completed_at` is written |
| `unparseable` | `null` | `WATCH` (`evidence_timestamp_unparseable`) | fix the producer/hand-edited evidence and re-run |
| `future` | `null` | `WATCH` (`evidence_timestamp_future`) | check host clock/NTP, then re-run |

**Malformed evidence is UNKNOWN, not OLD.** `evidence_stale` means "the drill
expired, run it again"; `evidence_timestamp_*` means "this evidence's own timestamp
cannot be trusted, so its age is unknown". Do not treat them as the same signal.

A drill cannot complete in the future, so a future-dated `completed_at` is never
"fresh". Only ordinary clock jitter is tolerated, bounded by
`ROLLOUT_RESTORE_DRILL_FUTURE_SKEW_MINUTES` (default 5).

**Never hand-edit `completed_at` to clear a WATCH.** The freshness verdict is
evidence, not a target — the only way to make it GO is to run a real drill.

and confirm `restore_drill_evidence` is now **GO** and Stage-1 clears (independent
of the Stage-3 five-branch count, which stays WATCH until 5 branches are RME-enabled).

### 7.2 Read-state contract (RESTORE-DRILL-EVIDENCE-READ-STATE-1)

`php artisan rollout:restore-drill-evidence` now tells you **at which stage** the
evidence stopped being trustworthy. Before this contract, any failure to obtain
the bytes — a missing permission, an I/O error — was reported as "JSON tidak
dapat diurai", which sent operators to edit a document whose format was fine.

Read the `issues` code and the `read_state` detail, not the prose:

| `issues` code | `read_state` | What actually happened | What to fix |
|---|---|---|---|
| `evidence_absent` | `absent` | No evidence file at any candidate path | Run the drill (§2–§5), then re-validate |
| `evidence_empty` | `empty` | The file exists but holds 0 bytes | Re-run the drill; the previous run wrote nothing |
| `evidence_unreadable` | `unreadable` | The file is there; the app runtime may not read it | Fix ownership/permissions so the runtime identity can read it. **Do not edit the file's contents** |
| `evidence_read_failed` | `read_failed` | The read was attempted and failed | Check storage/mount health; the file may be changing while it is read |
| `invalid_json` | `ok` | Bytes were read and the decoder rejected them | Fix the JSON syntax against the evidence template |
| `evidence_not_an_object` | `ok` | Valid JSON, but not an evidence object | Replace with a real evidence payload, not a bare value |
| `missing_<field>` | `ok` | Valid evidence object, required field absent | Complete the field |
| `evidence_timestamp_*` | `ok` | `completed_at` is not a faithful canonical UTC literal (§7.1) | Rewrite as `YYYY-MM-DDTHH:MM:SSZ` |
| `evidence_stale` | `ok` | Trusted evidence, older than the freshness window | Re-run the drill |

Every one of these is non-GO. The distinction is the remediation, not the
verdict.

**Never do this to reproduce a state on production:** do not `chmod` the
canonical evidence file, do not truncate or corrupt it, and do not run a restore
to see what the validator says. The validator only ever reads. Exercise states
with a throwaway file and `--path`, which leaves the canonical evidence
untouched.
