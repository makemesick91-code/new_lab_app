---
kb_status: current
kb_verified_against: fd517f34
kb_updated: 2026-12-06
---

# RME-PREVISIT-CONSENT-GATE-1 — Pre-visit General Consent gate

> **Reconciled with the code (2026-12-06).** Prepared in PR-E (governance) and reconciled on the local integration
> branch `integration/rme-previsit-consent-gate-1`, which combines PR-B, PR-C, PR-D and PR-E. Class, table, column,
> command, flag and permission names, test files and CI tokens below are the shipped ones. Nothing is pushed, merged,
> deployed or activated. **DRAFT** remains only where an owner decision is open (OD-PVC-2 wording, emergency SOP).

| Field | Value |
|---|---|
| Sprint id | `RME-PREVISIT-CONSENT-GATE-1` (SPN4 blocker **C-2**, acceptance criterion **AT-9**) |
| Priority | P0 CRITICAL; mandatory before the SPN4 pilot |
| Status | **OPEN — 2/10.** Requirements accepted and architecture approved (declared). Nothing merged, deployed or activated |
| Manifest | `.sprint/current.yml` unchanged (`DMS-SPN4-READY-PILOT-1`, SECURITY_FIX); C-2 is one of its blockers |
| Base at drafting | `fd517f34fd88a712c6ebb2d1e6bf7077ad76d53b` (= production at drafting) |
| Durable rule | `.cursor/rules/252-rme-previsit-general-consent-gate.mdc` |
| Operator documents | [capture SOP](../runbooks/rme-general-consent-capture-sop.md) · [activation / suspension / rollback runbook](../runbooks/rme-previsit-consent-gate-activation-runbook.md) |
| SPN4 register | [DMS-SPN4-READY-PILOT-1](dms-spn4-ready-pilot-1.md) §3, §4, §13.21 |
| Full Suite | DEFERRED (CG-18): not run, not passed |

**Status vocabulary:** PASS · FAIL · BLOCKED · NOT RUN · OWNER DECISION · DRAFT. **NOT RUN is never PASS.**

## 1. Requirement

Management P0 directive "RME-PREVISIT-CONSENT-GATE-1" (2026-12-05): no clinical visit may be created unless the
patient (or guardian) has first signed the required consent form. Findings of the read-only audit at `fd517f34`:

- The only consent in the system was the PERSETUJUAN TINDAKAN MEDIS (PTM): visit-bound, procedure-specific, signable
  only while the visit is `in_progress`. Signed before the dentist has seen the patient, its clause 1 would be false. It
  cannot serve as a pre-visit consent.
- A new, patient-bound **PERSETUJUAN UMUM (General Consent)** is therefore required, with its own owner-approved
  wording. Without approved wording the gate cannot be activated (same fail-closed pattern as consent template v2026.2).
- One canonical visit writer (`ClinicVisitService::create()`) plus three synthetic writers that bypass it (SATUSEHAT
  synthetic rehearsal, reachable from the web; stress seed; smoke seeder). PR-A closes the synthetic writers.
- No online registration, booking or appointment path exists. Any future online request must create a *request*, never
  a visit.

## 2. Approvals (CG-22; roles only)

| Ref | Decision | Declared | Received | Verification |
|---|---|---|---|---|
| OD-PVC-APPROVE-1 rev.1 + safeguards A–D + AM-1 + OD-PVC-PRA | Requirements accepted; Option B with database guard; P1 validity; OD-PVC-3…13 as amended; local implementation PR-A…PR-E; PR-A as a standalone P0 security correction; revised register (§8) | Owner, 2026-12-05 22:25 WITA | 2026-12-05 22:27:27 WITA | Physical signature **not inspected**; a declaration received through the owner's chat channel (approval-authority delegation practice) |
| OD-PVC-PRA-PUSH + option S-1 | Push of the PR-A branch at `8d775e60` and one PR for review and automatic PR CI; PR-A accepted as one unit despite `sprint:scope-audit` NO-GO (a disposition, **not a PASS**) | Owner, 2026-12-05 23:32 WITA | 2026-12-05 23:35:28 WITA | Not inspected, as above |

Not approved by either decision: merge, release, deploy, `workflow_dispatch`, Full Suite, production migration, flag or
switch change, production UAT, activation.

**Safeguards bound by the approval (S1–S7):**

| # | Safeguard | Where enforced |
|---|---|---|
| S1 | Expiry applies to an **unused** consent only; a consumed consent never expires. "Valid linked consent" at "Mulai Pemeriksaan" = linked, not voided, file and hashes verify; no date test | PR-C |
| S2 | `SUSPENDED` refuses every new clinical visit registration (AM-1, supersedes the earlier `SUSPENDED` = gate off) | PR-B (DB), PR-C (service) |
| S3 | Patient merge preserves snapshot, document, signature, hashes and signing time | PR-B, PR-C |
| S4 | No automatic cancel or re-registration of a visit that holds clinical or financial records | PR-C |
| S5 | An unknown dependent visit table makes correction fail closed | PR-C |
| S6 | No replacement of a consumed consent link | PR-B (link guard), PR-C |
| S7 | No unrestricted emergency bypass | PR-C, PR-D |

**Decisions:**

| Id | Subject | Status |
|---|---|---|
| OD-PVC-1 | Validity P1: one fresh consent per visit, same WITA day, same branch, one visit, unused lapses at day end | APPROVED |
| OD-PVC-2 | General Consent wording | **OPEN.** Clinic Management supplies the official document → Clinical Lead reviews → IT digitises the approved text → Owner approves the final version. Target **2026-12-07** (subject to management confirmation). Blocks activation, not implementation |
| OD-PVC-3 | Rules 241 §0 and 109 §2a stay for the PTM (clarify, not supersede); M1.1–M1.3 not reopened | APPROVED |
| OD-PVC-4 | Guardian `wali`; under 18 may not sign `self`; missing DOB fails closed | APPROVED |
| OD-PVC-5 | Emergency: no system bypass; emergency SOP is a separate clinical decision | APPROVED; **SOP PENDING** (needed before activation) |
| OD-PVC-6 | Consent of a cancelled visit stays consumed | APPROVED |
| OD-PVC-7 | Activation only with no `registered`/`waiting` visit; history never backfilled (amended by safeguard A) | APPROVED |
| OD-PVC-8 | SATUSEHAT synthetic rehearsal refused in production (PR-A) | APPROVED |
| OD-PVC-9 | Database guard in scope from the start | APPROVED |
| OD-PVC-10 | Masked identity only on every General Consent surface | APPROVED |
| OD-PVC-11 | Supervised void; no "replace consent"; lifecycle handling by state (amended by safeguard A) | APPROVED |
| OD-PVC-12 | Permissions `manage_registration_consents`, `view_registration_consents`; void via `void_rme_consents` | APPROVED (grants fixed in PR-D) |
| OD-PVC-13 | Owner-held switch, three states, effective rule, stop conditions (amended by safeguard C and AM-1) | APPROVED |

## 3. Design summary

The binding text is rule 252. In short:

- Option B: new table `trx_rme_registration_consents` (patient- and branch-bound, snapshot, signer, `signature_sha256`,
  `document_sha256` excluding `patient_id`, `signed_at` from `ClinicalClock`, supervised void) and a nullable,
  insert-only link `trx_clinic_visits.registration_consent_id` with a partial UNIQUE. Historical visits stay NULL.
- Gate inside `ClinicVisitService::create()` (consent row locked `FOR UPDATE`, every fact re-derived, binds Super
  Admin) and re-assertion at `waiting → in_progress`.
- PostgreSQL guards: insert guard, link guard, consent-row guard; switch table `sys_enforcement_switches`.
- Effective rule: enforced if the flag is ON or the switch is `ACTIVE`; `SUSPENDED` refuses all new registrations.
- Correction by lifecycle state with a fail-closed foreign-key artefact test; patient merge is the only `patient_id`
  exception; masked identity only; no emergency or role bypass.
- Claims limits: a signature image does not prove who drew it; before R6-D the database guard is a bug guard only.

## 4. Pull request plan and status

| PR | Content | Status (2026-12-06) |
|---|---|---|
| **PR-A** | Bypass remediation: SATUSEHAT synthetic writes refused outside local/testing (service, controller default dry run, production button, CLI); smoke seeder refusal + `ClinicalClock`; stress-seed refusal tests | **PR #750 OPEN**, head `8d775e60`, CI pending at a read-only check on 2026-12-06 (re-check before any merge decision). `sprint:scope-audit` NO-GO, accepted by the Owner as disposition S-1 (not a PASS). **Not merged, not deployed** |
| **PR-B** | Schema + database guards (switch `INACTIVE`): consent table, switch table, link column + partial UNIQUE, four guard functions (seven triggers, DMG01–DMG07), runtime privilege classes, clinical asset-map row, `PatientOwnedRecordRegistry` entry, merge re-pointing | **LOCAL**, head `2b6538d1` (two independent review rounds: 0 HIGH, 0 MEDIUM; IR-1 applied); not pushed |
| **PR-C** | Domain + gate: model, repository, `RmeRegistrationConsentService`, number generator, policy, `ClinicVisitService` gate, `StoreClinicVisitRequest`, flag (OFF), template (`wording_status=pending`), owner command, read-only check | **LOCAL**, head `55881508` (one independent review round: 0 HIGH; fixes applied); not pushed |
| **PR-D** | UI + access: routes, controller, FormRequests, views, consent panel, two-step new-patient flow, masked identity, patient-facing capture, `dontFlash`, permission and role seeders | **LOCAL**, head `eb1498b7` (one independent review round: 0 HIGH; M-1 = merge order B → C → D); not pushed |
| **PR-E** | Governance: rule 252, the `rme-clinical` index line, this record, capture SOP, activation runbook, SPN4 register entries | **LOCAL**, head `7abc80d1`, reconciled on the integration branch; not pushed |
| **Integration** | B → C → D → E merged with `--no-ff`; PR-D stand-ins removed; end-to-end suite on the real service; DMG07 mapped; this reconciliation | **LOCAL** branch `integration/rme-previsit-consent-gate-1`; PostgreSQL 16 focused runs; not pushed |

Each PR: focused tests on PostgreSQL 16, required gates green on the exact candidate SHA (CG-17), new suites selected
in both critical variants (CG-19), separate owner merge decision. Release only through the signed §6g path (rule 236).

**CI selection (resolved).** No new token was added and the workflow is unchanged: each suite is named so that an
EXISTING literal token in both critical runner variants selects it, and each owning PR declares its files in
`config/ci_runner.php` `critical_gate_mandatory_suites` — `FoundationGovernance` (PR-B schema suite, the three PR-C
suites), `PatientMerge` (PR-B merge suite), `FrontOffice` (the two PR-D suites and the integration end-to-end suite).
The planned tokens `RmeRegistrationConsent` / `PrevisitConsent` are not used.

## 5. Ten-step tracker

| # | Step | Status | Evidence |
|---|---|---|---|
| 1 | Requirements acceptance | DONE (declared) | OD-PVC-APPROVE-1 rev.1 opening clause, received 2026-12-05 22:27:27 WITA; signature not inspected |
| 2 | Architecture approval | DONE (declared) | rev.1 (a) + safeguards A–D change note + AM-1, same record |
| 3 | Implementation | OPEN | PR-A open; PR-B, PR-C, PR-D and PR-E complete locally and combined on the local integration branch; nothing pushed |
| 4 | Automated tests | OPEN | §7 matrix |
| 5 | Security review | OPEN | PR-A reviewed (three independent read-only rounds); PR-B…D pending |
| 6 | CI PASS | OPEN | none on a candidate SHA yet |
| 7 | Approved deployment | NOT AUTHORISED | — |
| 8 | Authorised UAT | NOT AUTHORISED | §6 |
| 9 | Feature activation | BLOCKED | OD-PVC-2 wording, emergency SOP, steps 3–8 |
| 10 | Owner acceptance | OPEN | — |

**Progress: 2/10.** Steps 1–2 rest on a declared approval whose physical signature was not inspected.

## 6. UAT acceptance criteria

Production UAT only after its own authorisation; dedicated, clearly marked test identities (rule 221); never a real
patient's record; never presented as operational proof (CG-13). Per item: step, expected result, actual result,
evidence (screenshot with identity masked, consent number, visit number, WITA time), tester account (role), verdict.
**NOT RUN is never PASS.**

| # | Step | Expected |
|---|---|---|
| U1 | Register a visit without a General Consent | Refused with the block message; no visit |
| U2 | Sign → register | Visit created and linked to the consent |
| U3 | Reuse the same consent for a second visit | Refused |
| U4 | Use a consent signed on an earlier day (unused) | Refused |
| U5 | Use a consent signed at another branch | Refused |
| U6 | Guardian signs for a minor; minor tries `self` | Accepted / refused |
| U7 | Void an unused consent, then register | Refused |
| U8 | Void after registration, then "Mulai Pemeriksaan" | Refused |
| U9 | Super Admin registers without consent | Refused |
| U10 | PTM flow (Mulai Pemeriksaan → PTM → countersign → RME → Selesai) | Unchanged |
| U11 | Cashier and payment | Unchanged |
| U12 | Printed General Consent | Identity masked; hashes shown |
| U13 | Read-only gate check | Zero anomalies |
| U14 **[proposed, needs owner acceptance]** | Switch `SUSPENDED`, register with a valid consent (test identity) | Refused (AM-1) |

## 7. Test traceability T01–T53

Sources: requirement audit §9 (T01–T32), decision package §6 (T33–T41), safeguards addendum (T42–T53). PostgreSQL 16;
synthetic fixtures; CI and local only, never against production. "PR" = the PR that owns the test. Suites (under
`tests/Feature/`): **B** = `Foundation/FoundationGovernancePrevisitConsentGateSchemaTest.php` and
`PatientMerge/PatientMergeRegistrationConsentTest.php`; **C** = `Foundation/FoundationGovernancePrevisitConsentGate`
`ServiceTest.php`, `…RegistrationTest.php`, `…CommandsTest.php` (test names carry the T-numbers); **D** =
`RME/FrontOfficeRegistrationConsentUiTest.php`, `RME/FrontOfficeRegistrationConsentVisitPanelTest.php`; integration =
`RME/FrontOfficeRegistrationConsentEndToEndTest.php` (automated analogues of U1–U3, U5 and U14 plus the Kasir signature
403, on the real service; never UAT evidence); **A** =
PR #750's suites.

| # | Case | Expect | PR |
|---|---|---|---|
| T01 | New patient, no consent | patient may exist; visit refused with block message; no visit row | C |
| T02 | Existing patient, no consent | refused, no row | C |
| T03 | `patient_mode=new` with the gate enforced | refused before the patient insert | C |
| T04 | Unsigned / incomplete consent payload | consent not created | C (HTTP validation: D) |
| T05 | Valid signed consent | visit created, link set, `registered` | C |
| T06 | Voided consent | refused | C |
| T07 | Consent of another patient | refused, no existence leak | C |
| T08 | Consent of another branch / operator pinned elsewhere | refused | C |
| T09 | Template not accepted; draft-marked wording | refused / fail-closed log | C |
| T10 | Signature file tampered, missing, or document hash mismatch | refused | C |
| T11 | Reuse of a consumed consent | refused; DB unique proven by direct insert | C (DB part: B) |
| T12 | Unused consent from an earlier clinical day (S1: unused only) | refused; a consumed consent is never expiry-tested | C |
| T13 | Returning patient, second visit | needs a new consent | C |
| T14 | CONTROL visit (`follow_up_of_visit_id`) | needs its own consent | C |
| T15 | Direct POST / crafted `registration_consent_id` | refused by the service | D |
| T16 | Service call without a request (command context) | refused | C |
| T17 | Unauthorised roles capturing or registering | 403 / 404 per CG-05 | D |
| T18 | Super Admin without consent | refused | C |
| T19 | Guardian (`wali`, parent); minor signing `self` | accepted / refused | C |
| T20 | Concurrent registrations on one consent (two connections) | exactly one visit | C |
| T21 | Duplicate submit | one visit; second refused | C |
| T22 | Forced failure after validation | no visit; consent not consumed | C |
| T23 | Historical visits (NULL link) | readable, payable, PTM unchanged; never shown as compliant | C |
| T24 | Pre-activation `registered`/`waiting` visit at activation | re-scoped under amended OD-PVC-7: activation is refused while such a visit exists (T52, Commands suite); PR-C keeps the other half — a pre-gate visit (NULL link) stays readable but cannot start "Mulai Pemeriksaan" while the gate binds (test "T23 T24 OD-PVC-7", Registration suite) | C |
| T25 | No publication field; PTM clause 8 TIDAK still treats and pays | pass | C |
| T26 | Doctor flow Mulai → PTM → countersign → RME → Selesai | unchanged | C |
| T27 | General Consent voided after registration | "Mulai Pemeriksaan" refused | C |
| T28 | Flag OFF and switch `INACTIVE` | behaviour identical to `fd517f34` | C |
| T29 | SATUSEHAT persisted rehearsal outside local/testing | refused | A |
| T30 | Smoke seeder in production | refused | A |
| T31 | Identity number never flashed or logged; masked on screen and print | pass | D |
| T32 | Signature only through the policy route; no public URL | pass | D |
| T33 | Raw insert without a link, switch `ACTIVE` | refused by the DB guard | B |
| T34 | Link UPDATE | refused | B |
| T35 | Consent evidence UPDATE / DELETE / TRUNCATE refused; void-once and merge `patient_id` allowed | pass | B |
| T36 | Flag / switch mismatch states | effective rule holds | C (DB side: B) |
| T37 | Merge preview / execute / reverse with General Consents; hash verifies | pass | C (registry entry: B) |
| T38 | Asset-map query runs; reconcile verifies the digest | pass | B |
| T39 | Runtime privilege registry classifies both tables | pass | B |
| T40 | Synthetic fixture unreachable from production paths | pass | C |
| T41 | SATUSEHAT / seeder refusals | pass | A |
| T42 | Cancel refused when a prescription exists on a `waiting` visit | refused | C |
| T43 | Unknown FK table referencing visits | correction refused (fail closed) | C |
| T44 | Void from `in_progress` onward | refused; discrepancy recorded | C |
| T45 | Discrepancy audit event | written, no patient data | C |
| T46 | Merge re-points `patient_id`; hash verifies | pass | C (trigger: B) |
| T47 | `patient_id` UPDATE without the merge setting | refused | B |
| T48 | Merge setting with a mismatched pair | refused | B |
| T49 | Snapshot / hash / timestamp change inside a merge | refused | B |
| T50 | Reversal restores the pointer and writes its audit row | pass | C |
| T51 | Every row of the state table, **including AM-1: `SUSPENDED` refuses with a valid consent** | as rule 252 §4 | B (DB) + C (service) |
| T52 | Activation with an open `registered`/`waiting` queue | refused | C |
| T53 | Suspension leaves consents, links and audit rows intact | pass | C |
| R | Existing suites: `RmeVisitConsent*`, two-signature gates, cashier/payment, prescription, odontogram, `ClinicVisit*`, PatientMerge | green | B/C/D (focused, CG-18) |

Note on T51: the safeguards addendum listed `SUSPENDED` + flag OFF as "gate off"; AM-1 supersedes that row. T51 must
assert the AM-1 behaviour, at both layers.

## 8. Register changes (owner-approved, 2026-12-05)

Historical figures are unchanged and kept; the revised figures apply from 2026-12-05 (rule 251 §5: previous figures
restated on the new denominator).

| Metric | Before | Now | Reason |
|---|---|---|---|
| SPN4 blockers | 7/13 | **7/14** | + C-2 RME-PREVISIT-CONSENT-GATE-1, OPEN |
| SPN4 pilot acceptance | 7/15 | **7/16** | + AT-9, NOT MET |
| RME Fast-Track | 12/21 | **12/22** | + this item |
| Internal Memo | 20/20/17/14/3 of 20 | unchanged | not a memo item; denominator stays 20 |
| RME-PREVISIT-CONSENT-GATE-1 tracker | 0/10 | **2/10** | steps 1–2 (declared) |

AT-9 text: "No clinical visit can be created without a valid, patient- or guardian-signed General Consent of the same
WITA day; enforced in the service and the database; tested on PostgreSQL 16; activated; Owner-accepted."

## 9. Dependencies

| Area | Effect |
|---|---|
| GPDC manifest | +2 tables (`trx_rme_registration_consents`, `sys_enforcement_switches`); revision 186 → 188 on owner acceptance. In a new clean database the gate is activated deliberately after cutover; no consent is copied from the TEST archive |
| Runtime privileges (rule 245) | consent table APPEND_ONLY_WITH_COLUMNS; switch READ_ONLY_RUNTIME; production grants only via R6-D (not authorised) |
| Patient merge | the new table must be registered, or every merge fails closed |
| Clinical asset backup | new asset-map row for the signature with its digest; restore acceptance needs reconcile CONSISTENT |
| Off-site clinical copy (OD-CAB) | volume grows by one signature per visit; no new kind of dependency |

## 10. Holds

Production `fd517f34`. Flag `rme.previsit_consent_gate` exists only in local code (default OFF), not on production.
Database enforcement exists only in local code (switch row absent = `INACTIVE`), not on production. General Consent wording PENDING (OD-PVC-2). Emergency SOP PENDING. M4.4 DEPLOYED,
INACTIVE. R6-C2 / R6-D BLOCKED. Full Suite DEFERRED. BC/DR 0/8. **SPN4 Pilot NO-GO.**

## 11. Progress report (rule 251)

First report of this sprint; previous figures from the owner-approved register (§8).

| Progress indicator | Previous | Current | Change (pp) | Completed / Total | Remaining | Verdict |
|---|---|---|---|---|---|---|
| 1. Current sprint (RME-PREVISIT-CONSENT-GATE-1) | 0.0% | 20.0% | +20.0 | 2/10 | 8 | OPEN |
| 2. Engineering | NOT MEASURABLE | NOT MEASURABLE | — | — | — | register held in the private evidence pack; not restated here |
| 3. Internal Memo implementation | 100.0% | 100.0% | 0 | 20/20 | 0 | unchanged |
| 4. Internal Memo production deployment | 100.0% | 100.0% | 0 | 20/20 | 0 | unchanged |
| 4a. Internal Memo active in production | 70.0% | 70.0% | 0 | 14/20 | 6 | unchanged |
| 5. Internal Memo user acceptance | 15.0% | 15.0% | 0 | 3/20 | 17 | unchanged |
| 6. Internal Memo overall closure | 85.0% | 85.0% | 0 | 17/20 | 3 | unchanged |
| 7. Fast-Track | 57.1% (12/21); restated on 22: 54.5% | 54.5% | 0 | 12/22 | 10 | denominator +1 |
| 8. SPN4 pilot acceptance | 46.7% (7/15); restated on 16: 43.8% | 43.8% | 0 | 7/16 | 9 | NO-GO |
| 9. Pilot blocker resolution | 53.8% (7/13); restated on 14: 50.0% | 50.0% | 0 | 7/14 | 7 | NO-GO |
| 10. Production operational readiness | NOT MEASURABLE | NOT MEASURABLE | — | — | — | not measured in this record |
| 11. BC/DR readiness | 0.0% | 0.0% | 0 | 0/8 | 8 | unchanged |
| 12. Overall project | NOT MEASURABLE | NOT MEASURABLE | — | — | — | no owner-approved roll-up |

Evidence: the owner approval record (2026-12-05, declared), PR #750 state (read-only check, 2026-12-06), this record.
Remaining work: PR-B…PR-E, CI, security review, release, UAT, activation, acceptance. Critical blockers: OD-PVC-2
wording; emergency SOP; R6-D (for the database layer to be more than a bug guard). Owner actions: OD-PVC-2 through its
responsibility chain; emergency SOP commissioning; merge decision on PR #750. Additional expenditure: none.
Production deployment status: nothing deployed for this sprint. Deadline (rule 251 §8, 2026-12-06 23:59 WITA):
**BLOCKED** for activation — the wording target (2026-12-07) is after it. Earliest defensible completion date: UNKNOWN.
