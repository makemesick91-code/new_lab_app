---
kb_status: unverified
kb_verified_against: fd517f34
kb_updated: 2026-12-06
---

# Runbook — Pre-visit General Consent gate: activation, suspension, rollback

> **Reconciled with the code (2026-12-06).** The commands, options, flag key, environment key and output lines below
> are the ones shipped by PR-B (schema and database guards), PR-C (domain, gate, owner command, check) and PR-D (UI,
> permissions), as combined on the local integration branch; none is merged or deployed yet, so they do not exist on
> production. **DRAFT** remains only on the emergency SOP (below) and on the OD-PVC-2 wording (AP-1). **Nothing in
> this runbook is authorised by being written down.** Every step in §3–§6 needs its own explicit owner decision (CG-22).

**Sunu Lean P0 overlay — NOT EFFECTIVE.** Overlay: `docs/governance/sunu-lean-p0-execution-overlay.md`. Until this overlay is published, independently reviewed, merged, **and** declared effective by a later Owner exact-hash decision, every §3–§6 step still needs its own explicit Owner decision (CG-22), and canonical AP-7 remains empty `registered`/`waiting` at every RME branch. After effectiveness, one Owner message may carry distinct Approval IDs for sequential Sunu acts already inside authorized scope (P0-4); CG-22 remains; unobserved prerequisites are never pre-approved. Publication or merge alone does not make this overlay effective. This note does not authorize activation.

**Sprint:** [RME-PREVISIT-CONSENT-GATE-1](../sprints/rme-previsit-consent-gate-1.md).

**Production First boundary.** A production deploy of the reviewed consent-gate SHA may complete under Rule 236,
required CI, independent review, signed release, deploy-runner backup, migrate, PermissionSeeder → RoleSeeder →
permission:cache-reset, and a recorded rollback path, with the gate remaining OFF / `INACTIVE` unless a later
activation decision exists. Clinic roster, SOP storage, emergency-number administration, CA-6, K1–K10 administration,
AP2, SIM221, and formal UAT are not deploy prerequisites. This note does not authorize deploy, activation, or Pilot GO.
**Rule:** `.cursor/rules/252-rme-previsit-general-consent-gate.mdc`.
**Capture SOP:** [rme-general-consent-capture-sop](rme-general-consent-capture-sop.md).
**Host identity and access:** [production-host-identity](production-host-identity.md) (CG-14). Never on the
write-frozen legacy host. Never an interactive REPL on production (CG-14).

---

## 0. Controls and states

| Control | Where | Who changes it | Default |
|---|---|---|---|
| Flag `rme.previsit_consent_gate` | config, read through `FeatureFlagService`; environment override captured at config build (CG-08). Environment key `FEATURE_RME_PREVISIT_CONSENT_GATE` | Owner, by editing the environment file and rebuilding the config cache as the runtime user | OFF |
| Switch row `previsit_consent_gate` in `sys_enforcement_switches` | database, read by the application and by the database insert guard | Owner only, through the owner command `rme:previsit-consent-gate:enforce` (dry run, then `--apply --actor=<id>`) over the owner connection `pgsql_migrate` | `INACTIVE` |

| Switch | Flag | Result |
|---|---|---|
| `INACTIVE` | OFF | Gate off. Allowed only before the first activation |
| `INACTIVE` | ON | Gate on in the application only; DRIFT, reported WATCH |
| `ACTIVE` | ON | Gate on in the application and the database (target state) |
| `ACTIVE` | OFF | Gate still on (the application reads the switch, the database enforces); DRIFT |
| `SUSPENDED` | any | **Every new clinical visit registration is refused, with or without a consent** (AM-1) |

After the first activation no state registers a visit without a valid consent. **Rollback means stop, never "open".**
The owner command offers no return to `INACTIVE`.

**LOCAL UNPUBLISHED 2026-12-22 — NOT EFFECTIVE.** After dedicated publication, required CI, independent review, implementation, and a later exact-SHA Owner merge approval of the branch-scoped successor, SPN4 uses `--branch=SPN4`. An absent branch row is `INACTIVE`. Global `ACTIVE` still enforces every RME branch unless that branch row is `SUSPENDED`. Global `SUSPENDED` still stops every branch. Canonical §§0–6 remain binding until that merge. This note does not authorize production activation.

## 1. Activation preconditions (recorded in the sprint record before step A1)

| # | Precondition | Evidence |
|---|---|---|
| AP-1 | OD-PVC-2 General Consent wording approved by the Owner (rule 255 digital). Factual clinical/legal reviews are evidence, not extra approvers | Owner DIGITAL OWNER APPROVAL recorded; shipped template `wording_status=approved`, no draft marker |
| AP-2 | Emergency SOP approved (OD-PVC-5) — see "Emergency SOP — requirements". Required before activation for real patients. Not a technical-activation or deploy precondition. SOP is not effective merely because a file hash matches | Owner/clinical decision recorded; page-3 effectiveness evidence |
| AP-3 | Required automated functional and regression verification of the substantive U1–U13 criteria on the release SHA. Valid isolated U1–U13 technical results may be reused after applicability and coverage verification. Manual human UAT is OPTIONAL and is not an activation blocker. If manual UAT has not been performed, record `MANUAL UAT: OPTIONAL / NOT RUN`. Never record unperformed manual UAT as PASS. Does not require a clinic roster pack, CA-6 form, or K1–K10 sheets | Automated test record; isolated technical U1–U13 record when reused; manual UAT status line |
| AP-3 unpublished Sunu successor | **NOT EFFECTIVE.** Historical unpublished successor. After Rule 256's manual-UAT amendment is EFFECTIVE, this row does not restore mandatory manual UAT. Canonical AP-3 is automated verification | Historical unpublished record |
| AP-4 | Release with PR-B…PR-D deployed and verified (rule 236 §6g signed approval; `verify <deploy-id>` → `DEPLOY RUNNER OK`) | Deploy id, SHA |
| AP-5 | Backup taken by the deploy runner for that release | Runner log |
| AP-6 | `PermissionSeeder` → `RoleSeeder` → `permission:cache-reset` run after the release (CG-15) | Output |
| AP-7 | No visit in `registered` or `waiting` at any RME branch (activation after clinic hours). The owner command re-checks and refuses otherwise | Dry-run output |
| AP-7 unpublished Sunu successor | **NOT EFFECTIVE.** After dedicated publication, required CI, independent review, implementation, and a later exact-SHA Owner merge approval, SPN4 activation requires an empty registered/waiting queue at SPN4 only. Other branches keep their current operational behavior. Canonical AP-7 remains binding until then | Dry-run output |
| AP-7 Sunu Lean P0 overlay | **NOT EFFECTIVE.** Until the overlay `docs/governance/sunu-lean-p0-execution-overlay.md` is published, independently reviewed, merged, **and** declared effective by a later Owner exact-hash decision, canonical AP-7 remains empty `registered`/`waiting` at every RME branch. After effectiveness, SPN4 technical activation requires empty `registered`/`waiting` at SPN4 only. Other branches keep current operational behavior. Canonical every-RME-branch AP-7 remains for any non-SPN4 activation. Publication or merge alone does not make this row effective. This row does not activate consent | Dry-run output |
| AP-8 | R6-D status stated as-is in the activation record (before R6-D the database guard is a bug guard, not protection against a compromised runtime) | Statement |
| AP-9 | Preflight P-1…P-3 and C-1…C-4 PASS (§2) | Output |
| AP-10 | A separate explicit owner activation decision, with the time window | Sprint record |
| AP-11 | R6-D completed and verified, and the R6 migrator switch is `1` (rule 245). The `--apply` of A2 and of R2 writes only over the owner connection `pgsql_migrate`, which production configures only under switch `1`; the deploy refuses switch `1` while the database is not split ("R6-D comes first"). At the last recorded check production had no switch file, i.e. switch `0`. This row states a prerequisite, not R6-D progress | R6-D record; C-1…C-4 PASS (§2); the latest deploy run under switch `1` printed `R6 migrator switch: 1 (migrations as the dedicated migration OS account through pgsql_migrate)` and `R6-B4 preflight: switch 1, the database state agrees`, and `verify <deploy-id>` → `DEPLOY RUNNER OK` |
| AP-12 | An owner-approved procedure that runs the `--apply` of A2 and R2 as the dedicated migration OS account, through `pgsql_migrate` with peer authentication: never as the runtime user, never with a password or a URL. The connection names come only from the root-owned migrator switch file, never from the environment file. The procedure sets its environment deliberately: the deploy's migrator environment (`APP_ENV=production`, no feature flag key) is not a model, because P-1 requires `pilot` and the command's plan and check lines would read the flag at its default (OFF). Approved procedure: `scripts/ap12-previsit-consent-gate-apply.sh` sha256 `5e3a195696b6d28b4efdb581fcf122bd56d51232e6740bed8bca22adb6c2fef3`. Fail-closed suite: `scripts/ci/ap12-failclosed-test.sh` sha256 `cb5e960e6d27a8edc0f3a48c0b356d86720b67f688e13ee05b5cc6cd4210ed67`. Sunu path: `--isolated --branch=SPN4`. Production apply remains separately authorized. This binding does not by itself make AP-12 MET | `scripts/ap12-previsit-consent-gate-apply.sh`; `scripts/ci/ap12-failclosed-test.sh` |

Sequence, not circular: (1) pre-authorization technical prerequisites AP-1, AP-3, AP-4, AP-5, AP-6, AP-7, AP-8, AP-9, AP-11 and AP-12 must hold before AP-10; (2) AP-10 is the separate Owner technical-activation decision and is not a prerequisite for itself; (3) activation execution A1–A5 may start only after AP-10 and those technical prerequisites hold; (4) post-activation verification is the check exiting 0, with AP-11 and AP-12 remaining true while `ACTIVE`. Any of AP-1, AP-3, AP-4, AP-5, AP-6, AP-7, AP-8, AP-9, AP-11 or AP-12 not met → **STOP**. After those hold, missing AP-10 → **STOP** before A1. Do not activate "temporarily" or "for testing" on production. AP-2 remains required before real-patient operation; unmet AP-2 does not by itself STOP technical activation. Technical activation does not authorize processing real patients.

AP-11 and AP-12 must remain true for as long as the switch is `ACTIVE`: `SUSPENDED` is the only stop for every
registration, and flag OFF alone does not lift an `ACTIVE` switch. Any change to the migrator switch or the role split
while the switch is `ACTIVE` needs its own Owner decision first.

Without AP-11 and AP-12 the `--apply` of A2 **and** of R2 (`SUSPENDED`) refuses before any write, exit 1, nothing
written: `REFUSED: the owner connection pgsql_migrate is not configured. The switch is never written over the runtime
connection outside the local and testing environments.` That is the expected answer while R6-D is not done. Never run
`--apply` as a probe: if the connection worked, it would write the switch. The dry runs (A1, the first R2 line) never
open `pgsql_migrate`, so they cannot show whether an apply would succeed.

## 2. Preflight P-1…P-3 (read-only, owner-run, before and after any change)

Same pattern as the PR-A release preflight, as revised by the Owner-approved model PF-R1 (OD-PVC-PRA-PREFLIGHT-REV1):
the legal application environment of production is `pilot`. Run after `bash scripts/production-target-check.sh --remote`
reports `PRODUCTION_TARGET=VERIFIED`, on the production host in the app directory, P-1…P-3 as the runtime user
(`sudo -u daengtisiams`): before A1, after A3, and after every deploy once `verify <deploy-id>` reports
`DEPLOY RUNNER OK`. Read-only, names and metadata only: never print the environment file's contents, never change the
application environment, an environment file (content, name, owner or mode) or the cache here. No production change
outside the approved deploy runner (CG-15) and the owner steps of §3–§4.

| # | Check | PASS when |
|---|---|---|
| P-1 | `sudo -u daengtisiams php artisan about --only=environment,cache` | Environment is exactly `pilot`, Debug Mode `OFF` and Maintenance Mode `OFF`. Any other environment value, `production` included, or `ENABLED` → STOP |
| P-2 | the same output | Config is `CACHED` (the deploy runner caches it; A3 and R1 rebuild it as the runtime user), with P-1's Debug Mode and Maintenance Mode still `OFF`. `NOT CACHED` → STOP; never rebuild it here |
| P-3 | environment-file variants, fail closed: name listing L-1, then metadata check M-1 (below; names and metadata only, never contents) | L-1 prints only `D4_FOUND` lines whose name set equals the Owner's sealed reference set for this host, kept outside the repository (`D4_NONE` only when that set is empty); M-1 prints `M1_DONE` as its last line; no STOP condition below |

L-1, names only:

```bash
sudo -u daengtisiams sh -c 'L=$(ls -1a) || { echo D4_LISTING_ERROR; exit 1; }; M=$(printf "%s\n" "$L" | grep -E "^\.env\."); rc=$?; if [ $rc -eq 1 ]; then echo D4_NONE; elif [ $rc -eq 0 ]; then printf "D4_FOUND %s\n" $M; else echo D4_FILTER_ERROR; exit 1; fi'
```

M-1, type, mode, links, owner, group, size, time and name only:

```bash
sudo -u daengtisiams sh -c 'L=$(ls -lad --time-style=+%Y-%m-%dT%H:%M .env .env.* 2>&1) || { echo M1_ERROR; printf "%s\n" "$L"; exit 1; }; printf "%s\n" "$L"; echo M1_DONE'
```

P-3 is STOP on any of: `D4_LISTING_ERROR`, `D4_FILTER_ERROR`, `M1_ERROR`, any other output or no output; a name added to
or missing from the sealed reference set; a dangerous override file, that is any of `.env.pilot`, `.env.production`,
`.env.local`, `.env.testing`, `.env.stress`, `.env.development`, `.env.staging` (the framework loads such a file instead of
the environment file when that environment is selected); an entry whose type is not a regular file (first character
of the mode not `-`), a symlink (`->`), an ACL marker (`+`) or a link count other than 1; the environment file not
exactly `-rw-r-----` owner `root` group `daengtisiams`; a backup copy (any other name of the sealed set except the
template) not exactly `-rw-------` owner `root` group `daengtisiams`, or with a size or time that differs from the
sealed reference; the template (`.env.example`) not owned by root, or with a group or other write bit.

**C-1…C-4 — activation connection (read-only; necessary, not sufficient; before A2 and before the `--apply` of R2).**
Rule 245 and AP-11/AP-12: the runtime never holds the migrator connection, and the switch file, not the environment
file, names it. C-1 checks less than the deploy's switch-file reader (directory chain, whole-file validity, the other
keys), and C-1…C-4 do not check the migration account, its socket or its isolation; the deploy evidence of AP-11 covers
those. Run in the app directory; admin `sudo` asks for the Owner's password. Each prints a token or a count, never a
value; never print the content of the switch file or of the environment file.

```bash
sudo sh -c 'f=/etc/dms-r6/migrator.conf; if [ -L "$f" ] || [ ! -f "$f" ]; then echo C1_SWITCH_ABSENT_OR_NOT_REGULAR; exit 1; fi; r=$(find "$f" \( ! -user root -o -perm /037 \) -print) || { echo C1_FIND_ERROR; exit 1; }; if [ -n "$r" ]; then echo C1_SWITCH_UNTRUSTED; exit 1; fi; if [ "$(grep -cx "DMS_R6_MIGRATOR=1" "$f")" = 1 ]; then echo C1_SWITCH_ON; else echo C1_SWITCH_NOT_ON; exit 1; fi'
sudo grep -c 'DB_MIGRATE_' .env; echo "C2_EXIT=$?"
sudo -u daengtisiams php -r '$c = require "bootstrap/cache/config.php"; $m = $c["database"]["connections"]["pgsql_migrate"] ?? null; echo (is_array($m) && trim((string)($m["username"] ?? "")) !== "" && trim((string)($m["host"] ?? "")) !== "") ? "PGSQL_MIGRATE=CONFIGURED" : "PGSQL_MIGRATE=UNCONFIGURED", PHP_EOL;'
sudo -u daengtisiams php artisan foundation:db-privilege-check --split-state | tail -n 1
```

| # | Check | PASS when |
|---|---|---|
| C-1 | migrator switch file: a regular root-owned file, no group write, no other access, switch on (necessary, not sufficient) | `C1_SWITCH_ON`. Anything else → STOP |
| C-2 | lines of the environment file that mention a migrator key anywhere (an `export` prefix, indentation, quotes and comments included; a count only) | `0` and `C2_EXIT=1`. A count of 1 or more (migrator names placed where the runtime can read them) or `C2_EXIT=2` → STOP |
| C-3 | the enforce command's own connection test, on the runtime's compiled configuration | `PGSQL_MIGRATE=UNCONFIGURED` (the runtime can never apply). `CONFIGURED`, an error or no line → STOP |
| C-4 | role split state (the deploy's own read-only probe) | `split=1`. `split=0`, `split=unknown` or no line → STOP |

Any failure is a NO-GO for the step that follows. A STOP is never repaired inside this runbook: no chmod, chown, delete,
rename or edit of an environment file or the switch file without a separate Owner decision.

## 3. Activation (owner; order is mandatory: switch, then flag)

Options of the owner command: `--state=ACTIVE|SUSPENDED` (never `INACTIVE`), `--reason=` (10–1000 characters),
`--activation-ref=` (optional owner decision reference), `--actor=` (id of an active user account; **required with
`--apply`**, so the audit row names who changed the switch), `--apply` (without it nothing is written). With `--apply`
it writes the switch row and an append-only audit row in one transaction over the owner connection `pgsql_migrate`, and
refuses if that connection is not configured. Exit 0 on a dry run, "no change" or an apply; exit 1 on any `REFUSED:`
line.

**A1 — switch dry run.**

```bash
php artisan rme:previsit-consent-gate:enforce --state=ACTIVE --reason="<owner decision ref>" --activation-ref="<owner decision ref>"
```

Expect, exit 0: `Switch previsit_consent_gate: INACTIVE -> ACTIVE`, `General Consent wording activatable: yes`,
`Open queue (registered/waiting) at RME branches: 0`, `DRY RUN: nothing written.` Any `REFUSED:` line → STOP.

**A2 — switch apply.**

```bash
php artisan rme:previsit-consent-gate:enforce --state=ACTIVE --reason="<owner decision ref>" --activation-ref="<owner decision ref>" --actor=<owner account id> --apply
```

Expect, exit 0: `APPLIED: previsit_consent_gate INACTIVE -> ACTIVE (audited).` The queue is counted again under a
write lock in the same transaction. From this moment the database refuses a consent-less visit insert (SQLSTATE
DMG02), and the application reads the switch as enforcing.

**A3 — flag ON.** Set the flag's environment key to `true` in the environment file; re-assert the file's ownership and
mode required by CG-15; rebuild the config cache **as the runtime user**. Never edit the deployed code tree.

**A4 — check.**

```bash
php artisan foundation:previsit-consent-gate-check
```

Read-only (a READ ONLY transaction, rolled back); `--json` prints the same report as JSON. PASS = exit 0 with
`Flag rme.previsit_consent_gate: ON`, `Switch previsit_consent_gate: ACTIVE`, `Consistency: CONSISTENT_ON`, zero
visits without consent, zero mismatches, zero evidence failures, and `OK: no drift, no anomaly.` Any `FINDING:` line
(for example `DRIFT_FLAG_OFF_SWITCH_ACTIVE`, `ENFORCED_WITHOUT_APPROVED_WORDING`,
`VISITS_WITHOUT_CONSENT_AFTER_ACTIVATION`, `CONSENT_VISIT_MISMATCH`, `EVIDENCE_VERIFICATION_FAILED`) and exit 1 →
§5 stop conditions.

**A5 — smoke (rule 221).** With a dedicated test identity only: register without consent → refused with the block
message; sign → register → linked. Never a real patient. Record in WITA.

**A1–A5 unpublished Sunu successor (NOT EFFECTIVE).** After dedicated publication, required CI, independent review, implementation, and a later exact-SHA Owner merge approval, SPN4 activation uses the same order with `--branch=SPN4`. Dry run expects `Branch switch previsit_consent_gate SPN4: INACTIVE -> ACTIVE` and `Open queue (registered/waiting) at this branch: 0`. Apply expects `APPLIED: previsit_consent_gate SPN4 INACTIVE -> ACTIVE (audited).` Other RME branches keep current operations. Canonical A1–A5 remain binding until that merge. This successor does not authorize production activation.

## 4. Suspension (rollback of a defective gate) — AM-1

Use when the gate misbehaves (for example refuses valid consents) or any §5 stop condition is met. **Suspension stops
all new visit registrations.** It never reopens registration without consent.

**R1 — flag OFF.** Set the flag's environment key to `false`; re-assert ownership and mode (CG-15); rebuild the config
cache as the runtime user. With the switch still `ACTIVE` the gate stays on (fail closed); no consent-less window
opens.

**R2 — switch dry run, then apply.**

```bash
php artisan rme:previsit-consent-gate:enforce --state=SUSPENDED --reason="<incident ref, ≥ 10 characters>"
php artisan rme:previsit-consent-gate:enforce --state=SUSPENDED --reason="<incident ref, ≥ 10 characters>" --actor=<owner account id> --apply
```

`SUSPENDED` is always allowed (no wording or queue precondition), but its `--apply` has the same prerequisites as A2
(AP-11, AP-12, C-1…C-4). From then on the database refuses every visit insert (SQLSTATE DMG01) and the service refuses
with the suspension message.

**R3 — check.** `foundation:previsit-consent-gate-check` reports `Switch previsit_consent_gate: SUSPENDED` and, with the flag OFF, `Consistency: SUSPENDED` (flag ON while suspended is `DRIFT_FLAG_ON_SWITCH_SUSPENDED`). Every registration attempt
is refused (verify with a test identity only).

**R4 — record.** Incident, reason, actor, WITA time. Signed consents, visit links and audit rows are **never removed**.
While `SUSPENDED` the system registers no visits; any clinic fallback is a clinical/management procedure that needs
its own owner decision (never inferred here).

**R1–R4 unpublished Sunu successor (NOT EFFECTIVE).** After dedicated publication, required CI, independent review, implementation, and a later exact-SHA Owner merge approval, SPN4 rollback uses `--branch=SPN4 --state=SUSPENDED`. That stops SPN4 only. The allowlist does not block that rollback after SPN4 has left `INACTIVE`. Global `SUSPENDED` remains the estate stop. Canonical R1–R4 remain binding until that merge.

**Code rollback** (`scripts/rollback-vps.sh <commit>` on the host, CG-15) is a separate owner decision. The triggers
stay installed; set the switch to `SUSPENDED` **before** any code rollback, because older code does not supply a
consent link. Never `migrate:rollback` or a `down()` in production (CG-09); never delete a consent or a signature file.

## 5. Stop conditions (registrations stay blocked; escalate; no silent recovery)

- Any DRIFT between flag and switch.
- Any signature-file or document-hash verification failure.
- Clinical evidence disk not writable.
- `foundation:previsit-consent-gate-check` exits non-zero after activation.
- The database guard raises on a path the application did not refuse (a bypass writer exists).

Escalate to the Owner and the Supervisor RME. Do not "fix" by switching to `INACTIVE`, by editing rows, or by any
direct SQL (CG-13).

## 6. Re-activation after suspension

Treated as a new activation: the technical §1 preconditions again (AP-1, AP-3, AP-4, AP-5, AP-6, AP-7, AP-8, AP-9, AP-11, AP-12, and a separate AP-10 decision), with the defect fixed, released and verified, then A1–A5 with
`--state=ACTIVE`. AP-2 remains required before real-patient processing. Separate owner decision.

## 7. Evidence per step

Per step: operator account (role, never a personal name in the repository), WITA time, command, exit code, the check's
summary line, deploy id/SHA where relevant, verdict. No patient data, no identity numbers, no environment-file
contents, no screenshots carrying unmasked identity. NOT RUN is never PASS; a WATCH is reported as WATCH (CG-21).

## Emergency SOP — requirements (PENDING; no clinical content here)

The emergency SOP is a clinical procedure. Clinical Lead may author factual clinical content.
Internal project approval of the SOP is the Owner under rule 255 (OD-PVC-5). Engineering does not write its clinical content. Before activation for real patients it must
exist and state, at minimum:

1. **Scope:** what counts as an emergency for this clinic, and who decides that it applies.
2. **No system bypass:** it must not rely on, request or describe any way to register a visit in the system without a
   valid General Consent, any role exception, or any data edit. `visit_type=emergency` stays unselectable.
3. **Care pathway** outside the system while consent cannot be obtained (stabilise, refer, or treat under the
   applicable clinical/legal basis), owned by the Clinical Lead.
4. **Consent afterwards:** when and by whom the General Consent and the PTM are obtained once possible, and how the
   visit is then registered through the normal gate (same-day rule).
5. **Documentation outside the system** for the interval: what is recorded, where, by whom, how it is kept private,
   and how it is reconciled later — without back-dating, fabricating or editing system records (CG-13).
6. **Interaction with `SUSPENDED`:** what the clinic does when the system refuses all registrations.
7. **Roles, training, review cadence, and the approval record** (roles only in the repository).

Until it is approved: AP-2 is not met and activation for real patients is NO-GO. Technical feature activation does not
authorize processing real patients.
