---
kb_status: current
kb_verified_against: 50dc0984
kb_updated: 2026-12-08
---

# R6-B6-REOPEN-1 — Reopening of R6-B6 under rule 250 (OD-H1 (a) + OD-TOC (i) + grant-only roles)

| Field | Value |
|---|---|
| Unit id | `R6-B6-REOPEN-1` (inside DMS-SPN4-READY-PILOT-1; tracked as its own unit) |
| Status | **IMPLEMENTATION COMPLETE LOCALLY (T1–T9) — NOT PUSHED, NOT REACCEPTED.** Rule 250's amendments are pending the owner's reacceptance |
| Owner decision | D-10, signed by the owner 2026-12-06 19:36 WITA, subject to the owner's directive of 2026-11-30 §8 (NOT REACHED / UNAVAILABLE markers), made binding by D-14 (2026-12-06 20:55 WITA). Record sha256 `bebff9197a438881d4049fb8a0a872afb9d492b18762b85374a29c152c474b4e`; scope annex sha256 `21bc298c62fc28ff8e5bb57798c42270e65ecb71c66c073e822b690b6fc34be9` (restricted evidence pack) |
| Start decisions | Q5 (canary-only crafting generator), Q7 (signer `pg_restore` digest attribution recorded as a residual), Q8 (one non-force push for one gate run); start instruction effective 2026-12-06 22:38 WITA |
| Base at cut | `50dc098443a8ea4c0ac0fc30d7f4cea020132663`; rebased at T10 onto `ece1dd8eca2a9cc5f169be5516bfc8607a48896c` |
| Branch / PR | `feature/r6-b6-reopen-1` / opened at T10 against the base branch (owner approval 2026-12-08); not merged |
| Final code SHA | the exact pushed head of this branch at T10 (a commit cannot name its own SHA; recorded in the restricted evidence pack with the T10 gate run) |
| Validation head that ran the gates | `2c147cefa0544056ac2dca4165bd39f08c8b8f1a` on `validation/r6-b6-reopen-1-t8` (= T8 head `4dae0e50` + the validation-only gate workflow + `s-unit-env-gate.sh` + the gate's contract-6 fix) |
| Foundation-First category | BACKUP / RESTORE / MONITORING / CI-CD GATES · SECURITY FIX |
| BK-2 | SKIPPED (rule 232; never a gate) |

**Status vocabulary:** PASS · FAIL · BLOCKED · NOT RUN · OWNER DECISION. **NOT RUN is never PASS. A skipped test is
never counted as a pass.**

## 1. Why (findings)

- H-1: the released drill refused an archive of production's recorded shape (`SCHEMA - public <owner>` ownership and
  `DEFAULT ACL` entries).
- V7-M1 / V6-M2: no released code established the archive's TOC listing hash, owner-set equality and data size.

## 2. Scope (record item 2) — nothing else

- (a) Archive check: one whole-line `SCHEMA public` entry; bounded `DEFAULT ACL` (TABLES/SEQUENCES; schema none or
  `public`; parsed, never executed; PUBLIC, REVOKE, WITH GRANT OPTION refused); manifest contract 3
  (`DEFAULT_ACL_ONLY_ROLES`, `GRANT_ONLY_ROLES`); re-creation by the non-superuser restore role from parsed fields
  (schema owner before pre-data, default privileges after the ACL phase); host-against-guest fidelity.
- (b) TOC evidence: the three facts in every GO and FAIL record and in `REFUSED:archive_size` (evidence contract 6);
  every other outcome carries the `NOT_REACHED:<stage>` / `UNAVAILABLE:<stage>` form of the directive §8 table
  (`dms_evidence_fact_form`).
- No inspection-only mode, no new execution mode, no new outcome kind.

## 3. Invariants preserved (record item 3)

Archive integrity, the TOC allowlist (widened only as rule 250 #7 states), the per-table row digest, the extension
allowlist, trusted-copy enforcement, digest verification, TOCTOU protection, privileged restore isolation (VM,
DynamicUser, non-superuser replay, psql restricted mode, QEMU identity, no network), the D6 limits, signed, witnessed
and hash-chained evidence, the restore order (P5-1), P4P-3 and D-Q6-a. After the lock marker, no statement runs as any
superuser in the isolated guest.

## 4. Changes (files)

| Area | Files | Commits |
|---|---|---|
| Manifest | `scripts/lib/restore-manifest.sh` | T1 `473b9f96` |
| Fixtures | `tests/Fixtures/restore-drill/` (synthetic archives; the same-length DEFAULT ACL canary only, Q5) | T2 `f44e2333` |
| Archive / grammar | `scripts/lib/restore-archive.sh` | T3 `947bcb5f`, T4 `285aeccc`, review fixes `a6937b10`…`d12d9d45` |
| Evidence contract 6 | `scripts/lib/restore-evidence.sh`, signer | T5 `654e0128` |
| Orchestrator | `scripts/restore-drill-vm.sh` | T6 `99cae3cd` |
| Guest | guest / inner script, VM transport | T7 `979e6755`…`95aecf39` |
| SU-2 (AC-23) | `scripts/restore-drill-sandbox-inner.sh` (guest-only superuser-after-lock log check, fail closed) | T8 `1a6e69e8` |
| Gates | `deploy/restore-drill-vm/ci/real-sandbox-gate.sh`, `vm-boot-gate.sh`, `s-unit-env-gate.sh` | T8 `5e428d2f`, `4dae0e50`; contract-6 gate fix `2c147cef` carried; T9 G5b tightening |
| Rule / docs / CI | rule 250 (pending reacceptance); runbook; design doc; transition plan Q-9; `config/ci_runner.php` | T9 |
| Drill image packages (AC-43) | `scripts/restore-drill-vm-image.sh` (host-apt fetches the pinned packages from the signed Ubuntu snapshot) | `0cef2445` |
| Final remediation (owner 68pp) | `vm-boot-gate.sh`: F-7 (tampered staged copy), V27 (oversize, D6, generated per run on a throwaway cluster), V29 (grant-only GO); V2, V10, V11 assert their signed record's markers or values; each check reads the record its own transcript names. Tests: F-7 unit case, gate static cases, AC-43 isolation options | T12 |

`.claude/rules/deploy-infra.md` is deliberately not changed (owner decision). The validation-only gate workflow is not
carried to this branch.

## 5. Tests and gates

| Item | Evidence | Result |
|---|---|---|
| system-mode sandbox gate | run `47926272683` on `2c147cef`: pass=97 fail=0 limitation=2 (G0 identity separation and the S-unit-env row are LIMITs, never PASS); S-unit-env step 6/6 | PASS (on the validation head) |
| real-unit runtime suites | run `47926272683`: 906 tests, 0 failures, 0 errors, **0 skipped**; SU-2 active | PASS (on the validation head) |
| vm-boot gate (KVM) | run `47926272683`: pass=41 fail=0 limitation=0; image built in-run from the checked-out tree | PASS (on the validation head) |
| Gates on `0cef2445` (T11) | run `48012090820` on its validation head (parent `0cef2445`, the workflow file only): vm-boot pass=41 fail=0; system pass=97 fail=0 limitation=2; S-unit-env 6/6; real-unit 907 tests, 0 skipped | PASS (superseded by T12) |
| NSF-R011 critical gate on `0cef2445` (T10/T11) | PR run `48012051358`, merge ref: 14524 passed, 205 skipped, 0 failed | PASS (superseded by T12) |
| Gates and required CI on the final T12 SHA | one genuine KVM gate run and the PR's required CI, recorded in the evidence pack (68pq) | see the pack; never inferred here |
| Focused Pest (`RestoreDrill*`), local | T9 and T12 records in the evidence pack | recorded there |
| CriticalGateSuiteCoverageTest | local, T9 | recorded in the evidence pack |
| Full Suite | — | **NOT RUN (deferred)** |

## 6. Reviews

The T8 independent review (pack 68nn) and the independent verification of run 2 (pack 68ot, sha256
`270e5d1ec087b2bed4841f06be5d486e5eb427e2b453fe4ee0e60a99b8e9b0e3`): no open HIGH; MEDIUM-1 and MEDIUM-2 closed by the
run-2 evidence. LOW items: LOW-B (G5b accepted any refusal) and LOW-1 (no test for the server stop before the SU-2
check) are fixed in T9; LOW-A is an open owner decision (§8).

## 7. Acceptance criteria

The 48-item register is in the restricted evidence pack. Moved to PASS after independent verification (pack 68ox):

| AC | Evidence | Result |
|---|---|---|
| AC-23 | Registered wording (pack 68o2): after the lock marker, no statement runs as any superuser in the isolated guest and no new superuser statement exists; the guest's connection log shows zero superuser authentications after the lock marker; any such authentication, accepted or refused, is FAIL (exit 30, `su_after_lock`); a missing, incomplete, unparseable or unverifiable log fails closed. Evidence: real-unit SU-2 active, skipped=0; VM image built from the `2c147cef` tree; SU-4(b) S-canary GO | PASS |
| AC-24 | S-canary GO tables=2 under ON_ERROR_STOP; the canary text provably not executed | PASS |
| AC-26 | V1-complete, V25, V26, S-preshape/S-postshape fidelity 0; each mismatch its own FAIL reason | PASS |

Every other criterion stays as recorded in the register; nothing not run is PASS.

## 8. Residuals and limitations (attached at reacceptance)

- A-1 permanent limitations (rule 250 "A-1 closure"), unchanged.
- RES-NEW-1…RES-NEW-10 (RES-NEW-5 withdrawn; RES-NEW-9 narrowed by the Q5 canary).
- Q7: the signer's INSTALL digest covers the drill install's `pg_restore`, not the supervisor's listing binary; the
  version comes from the supervisor's inspection unit. Waives no invariant.
- RES-19: the pinned archive's TOC facts are established only at the first R6-C2 run.
- SU-2's negative path (superuser after lock → exit 30) is proven on a real PostgreSQL 16 log and by unit tests, not
  through a full drill. S-canary is not part of the VM gate. G0 identity separation is not provable on a CI runner.
- LOW-A (DEFERRED at T10; the owner allowed it only if verifiable, low-cost and in scope): the image's source commit is
  bound only by the CI job log, not by image properties or signed evidence. Not implemented because (a) the image
  properties parser accepts an exact, required key set (`DMS_IMAGE_PROPERTY_KEYS`), so a new key refuses every existing
  properties file unless it is made optional; (b) a commit string is a claim of the build context (the image build need not
  run in a git checkout), not a fact of the image, whose bytes are already bound by `DMS_IMAGE_SHA256`; (c) carrying it
  into signed evidence would change evidence contract 6 and rule 250's amendment text, which is fixed for reacceptance.

## 9. What this unit does NOT do

- No production archive decrypted, inspected or restored; no production database change; no deploy; no GO tag.
- R6-C2 stays required and is never waived. R6-D stays BLOCKED. Clinical DR and Full Operational Readiness: NO-GO.

## 10. Reacceptance (owner)

| Criterion | Evidence | State |
|---|---|---|
| (1) changes + adversarial regression tests | §4, §6 | done locally |
| (2) review pair, no open HIGH | §6 | no open HIGH |
| (3) gates green on the exact final SHA, validation branch only | T11 run `48012090820` on `0cef2445`; the T12 final SHA's single run is recorded in the evidence pack (68pq); the validation branch `validation/r6-b6-reopen-1-t11` accepted by the owner (68pp §2) | per the pack |
| (4) required CI green on the exact SHA | PR CI on the T12 head, including the NSF Merge Gate, recorded in the pack | per the pack |
| (5) merge approved by the owner | — | PENDING |
| (6) owner's dated reacceptance decision (limitations + residuals re-attached) | — | **PENDING** |

Until (6), R6-B6 stays out of the SPN4 engineering numerator (one item; the denominator stays 14).
