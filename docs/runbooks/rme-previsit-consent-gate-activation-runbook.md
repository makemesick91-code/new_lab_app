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

**Sprint:** [RME-PREVISIT-CONSENT-GATE-1](../sprints/rme-previsit-consent-gate-1.md).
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

## 1. Activation preconditions (all, recorded in the sprint record before step A1)

| # | Precondition | Evidence |
|---|---|---|
| AP-1 | OD-PVC-2 General Consent wording approved by the Owner after Clinic Management → Clinical Lead → IT | Owner decision recorded; shipped template `wording_status=approved`, no draft marker |
| AP-2 | Emergency SOP approved (OD-PVC-5) — see "Emergency SOP — requirements" | Owner/clinical decision recorded |
| AP-3 | UAT U1–U13 PASS with dedicated, clearly marked test identities (rule 221); NOT RUN is never PASS | UAT record per item |
| AP-4 | Release with PR-B…PR-D deployed and verified (rule 236 §6g signed approval; `verify <deploy-id>` → `DEPLOY RUNNER OK`) | Deploy id, SHA |
| AP-5 | Backup taken by the deploy runner for that release | Runner log |
| AP-6 | `PermissionSeeder` → `RoleSeeder` → `permission:cache-reset` run after the release (CG-15) | Output |
| AP-7 | No visit in `registered` or `waiting` at any RME branch (activation after clinic hours). The owner command re-checks and refuses otherwise | Dry-run output |
| AP-8 | R6-D status stated as-is in the activation record (before R6-D the database guard is a bug guard, not protection against a compromised runtime) | Statement |
| AP-9 | Preflight P-1…P-3 PASS (§2) | Output |
| AP-10 | A separate explicit owner activation decision, with the time window | Sprint record |

Any precondition not met → **STOP**. Do not activate "temporarily" or "for testing" on production.

## 2. Preflight P-1…P-3 (read-only, owner-run, before and after any change)

Same pattern as the PR-A release preflight. Run after `bash scripts/production-target-check.sh --remote` reports
`PRODUCTION_TARGET=VERIFIED`, in the app directory, as the runtime user. Read-only: never print the environment
file's contents, never change the application environment, never rebuild the cache here.

| # | Check | PASS when |
|---|---|---|
| P-1 | `php artisan env`, run as the runtime user | prints that the application environment is `production` |
| P-2 | `test -f bootstrap/cache/config.php && echo CONFIG_CACHED` | `CONFIG_CACHED` |
| P-3 | list only the NAMES of environment-file variants in the app directory (never contents) | none, or only names the Owner recognises; a local, stress or testing variant → STOP and report |

Any failure is a NO-GO for the step that follows.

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

`SUSPENDED` is always allowed (no wording or queue precondition). From then on the database refuses every visit insert
(SQLSTATE DMG01) and the service refuses with the suspension message.

**R3 — check.** `foundation:previsit-consent-gate-check` reports `Switch previsit_consent_gate: SUSPENDED` and, with the flag OFF, `Consistency: SUSPENDED` (flag ON while suspended is `DRIFT_FLAG_ON_SWITCH_SUSPENDED`). Every registration attempt
is refused (verify with a test identity only).

**R4 — record.** Incident, reason, actor, WITA time. Signed consents, visit links and audit rows are **never removed**.
While `SUSPENDED` the system registers no visits; any clinic fallback is a clinical/management procedure that needs
its own owner decision (never inferred here).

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

Treated as a new activation: all §1 preconditions again (with the defect fixed, released and verified), then A1–A5 with
`--state=ACTIVE`. Separate owner decision.

## 7. Evidence per step

Per step: operator account (role, never a personal name in the repository), WITA time, command, exit code, the check's
summary line, deploy id/SHA where relevant, verdict. No patient data, no identity numbers, no environment-file
contents, no screenshots carrying unmasked identity. NOT RUN is never PASS; a WATCH is reported as WATCH (CG-21).

## Emergency SOP — requirements (PENDING; no clinical content here)

The emergency SOP is a clinical and governance document owned by Clinic Management and the Clinical Lead, approved by
the Owner (OD-PVC-5). Engineering does not write its clinical content. Before activation for real patients it must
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

Until it is approved: AP-2 is not met and activation for real patients is NO-GO.
