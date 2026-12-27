---
kb_status: current
kb_verified_against: fd517f34
kb_updated: 2026-12-19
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
| Status | **OPEN — 2/10 at drafting (2026-12-06).** Requirements accepted and architecture approved (declared). Later record: **7/10** (§12, tracker reconciliation); not activated |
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
| OD-PVC-2 | General Consent wording | **CLOSED** 21/12/2026 (wording only). `OD-PVC-2-SECTION-1.5-R2` ACCEPTED; independent `SECTION_15_BINDING_PASS`; canonical declaration merge `51cb933d…` (#776). Binds DGI-PU-2026-12-17-R2, Commit D `c22bf52a…`, config `9aca558f…`, clause `437dbf0e…`, B3-02/03/04 ACCEPTED, F-B3-01 **UNKNOWN** option 1. Does not activate, close AP2, or merge PR #773. Tracker stays **7/10**. AR-1/AR-2/AR-5 remain historical registered packs |
| OD-PVC-3 | Rules 241 §0 and 109 §2a stay for the PTM (clarify, not supersede); M1.1–M1.3 not reopened | APPROVED |
| OD-PVC-4 | Guardian `wali`; under 18 may not sign `self`; missing DOB fails closed | APPROVED |
| OD-PVC-5 | Emergency: no system bypass; emergency SOP is a separate clinical decision | APPROVED; SOP **CONDITIONALLY APPROVED 2026-12-19, not effective**; **AP-2 NOT MET** (§12, AR-6) |
| OD-PVC-6 | Consent of a cancelled visit stays consumed | APPROVED |
| OD-PVC-7 | Activation only with no `registered`/`waiting` visit; history never backfilled (amended by safeguard A) | APPROVED. Canonical AP-7 remains empty `registered`/`waiting` at every RME branch until the Sunu Lean P0 overlay (`docs/governance/sunu-lean-p0-execution-overlay.md`) is published, independently reviewed, merged, **and** declared effective. After effectiveness, SPN4 technical activation requires empty `registered`/`waiting` at SPN4 only. The overlay is **NOT EFFECTIVE** on publication or merge alone |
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
| 7 | Approved deployment | NOT AUTHORISED | Deploy may complete with the gate remaining OFF / `INACTIVE`. Steps 8–10 remain later. Roster, SOP storage, CA-6, K1–K10, AP2, SIM221, and formal UAT are not deploy prerequisites |
| 8 | Authorised UAT | NOT AUTHORISED | §6. After Rule 256's manual-UAT amendment is EFFECTIVE, step 8 is optional manual UAT and does not block technical activation. AP-3 is automated verification. Unperformed manual UAT is `OPTIONAL / NOT RUN`, never PASS |
| 9 | Feature activation | BLOCKED | OD-PVC-2 wording, automated AP-3, and remaining technical activation prerequisites. Manual UAT is optional. Emergency SOP remains required before real-patient processing, not as a technical-activation blocker |
| 10 | Owner acceptance | OPEN | — |

**Progress: 2/10.** Steps 1–2 rest on a declared approval whose physical signature was not inspected.

**Tracker reconciliation (2026-12-19; no new milestone).** The table above is the drafting-time state and is kept
unchanged as history. The later owner-pack closure record of release `dms-pvc-be-bfc99abb-r1` (68nx, deploy
`20261207-095107`, `DEPLOY RUNNER OK`, gate shipped inactive: flag OFF, switch `INACTIVE`, `CONSISTENT_OFF`) records
steps 3–7 as done and the tracker at **7/10**. That is the current recorded figure; this record adds no step.
Remaining: 8 authorised UAT, 9 activation, 10 Owner acceptance. A GO tag for that release was not verified here.

## 6. UAT acceptance criteria

These U1–U13 rows remain the substantive functional criteria for General Consent R2. After Rule 256's manual-UAT
amendment is EFFECTIVE, AP-3 is required automated functional and regression verification of those criteria. Valid
isolated U1–U13 technical results may be reused after applicability and coverage verification. Manual human UAT is
OPTIONAL and does not block technical activation. If manual UAT is performed: dedicated, clearly marked test identities
(rule 221); never a real patient's record; never presented as operational proof (CG-13). Per item: step, expected
result, actual result, evidence, tester account (role), verdict. If manual UAT has not been performed, record
`MANUAL UAT: OPTIONAL / NOT RUN`. **NOT RUN is never PASS.**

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
Database enforcement exists only in local code (switch row absent = `INACTIVE`), not on production. General Consent wording PENDING (OD-PVC-2). Emergency SOP PENDING (2026-12-19: conditionally approved, not effective; §12). M4.4 DEPLOYED,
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

## 12. Approval register and Canonical Snapshot Only (STEP 02H.4A–02H.4B; roles only)

Recorded from the private evidence of STEP 02H.4A and the owner-pack registration record 68v4 (STEP 02H.4B), cited by
step, pack number and digest; the repository never holds the signed files, names or host paths. A visual signature
is not an authenticated identity: all four signed documents (AR-1, AR-2, AR-5, AR-6) are image-only scans with no
cryptographic signature; AR-1 carries no handwritten dates; authority is as declared by the signing roles.

| Ref | Item | Digest (SHA-256) | Status |
|---|---|---|---|
| AR-1 | R1: signed DGI-CONSENT-2026-12-17 Revisi 1 package (23 one-page forms, FORM 01–23; a substitute consolidation package, **not** the 68rp F1–F7 print) | `6a1587366c7e287f2af883b3894247d41b207cb630da677636b35552632b65ba` | **Registered** (pack 68v4, 68s8 §2(d) applied by mapping; per-form extracts hashed separately from the original file). Every form signed by its roles; **no handwritten dates** (identity and time deferred to a register not present). Mapping: F1 → Forms 02–03 (source text, version `DGI-PU-2026-12-17-R1`, reference hash `3006d2e3…`; handover date not recorded); F2 → Form 04 and F3 → Form 05 (conditional reviews; reconciliation with the canonical C1–C9 / L1–L7 outstanding); F4 → Forms 10–12; F5 → Form 14; F6 → none (optional); F7 → Form 18 is an approval **in principle** with commit and clause hash "not yet available", **not accepted as the §1.5 declaration** |
| AR-2 | R2: signed addendum to the Persetujuan Umum text (1 page) | `1f564f608aa30e2a6a4b4885bd0657cb1c0c7d80d377f4361ae9fe9c4e4faf89` | **Registered** (pack 68v4). Signed 2026-12-18 19:26 WITA by Clinic Management, Clinical Lead, legal reviewer, Owner and IT. Adds location Makassar; clauses 1–6 numbered, clause 7 kept as the separate declaration; proposed version `DGI-PU-2026-12-17-R2`; corrects R1 Form 22 to AM-1 (never back to `INACTIVE`). States it is not OD-PVC-2 final and wording stays pending |
| AR-3 | R1 seven-clause source reference | `3006d2e3cd798c92d6f4b83e65c1ef447a200f6d72161396d8b6a2897c9db54e` | Reference input |
| AR-4 | R2 comparator source text (input to `compare-persetujuan-umum.php`); registered as the received-wording transcription `od-pvc-2-wording-received-20261219.txt` (byte-identical; text supported by AR-1 Form 02 and AR-2 §A) | `32f7b7c739ace390bb20f39b68fa8b30b76558170eb0cb5ffd7898e98dba633b` | `VERBATIM_MATCH` (exit 0, 10/10 elements) against candidate config `237a0d21…` (`DGI-PU-2026-12-17-R2`, `pending`). Comparator input hash only: it is **not** the canonical clause hash of 68kv §1.4 step 5 and not a commit binding |
| AR-5 | OD-PVC-2 conditional approval package (STEP 02H.2 rev.1, 4 pages) | `9542e158bd1889a6b83b457a0a13a5cdd898823984ef58d096df899c94e5fb7e` | Signed 2026-12-19 14:41 WITA by Clinic Management, Clinical Lead, legal reviewer, IT and Owner. **CONDITIONAL, not effective.** Does not replace the 68kv §1.5 declaration. OD-PVC-2 stays OPEN |
| AR-6 | Emergency SOP (OD-PVC-5 / AP-2, STEP 02H.3 rev.1, 4 pages) | `d625f0624334cc21feca9c3898904d01d264259db68a303e84776f226482d8ca` | Signed 2026-12-19 14:35 WITA by Clinical Lead, Clinic Management and Owner (legal check: recommended, not present). **CONDITIONAL, not effective.** Hash MATCH is file identity only. AP-2 NOT MET until the page-3 effectiveness evidence is recorded. Required before real-patient processing |
| AR-7 | Canonical Snapshot Only (IR-V3-06) | — | Owner decision, declared 2026-12-19 (STEP 02H.1A) and reaffirmed in AR-5. Recorded below |
| AR-8 | Candidate V3.3 independent engineering acceptance (STEP 02H.1C) | candidate `6d3b9ce3…98cc8`; review `ed563f13…0654` | ADEQUATE; IR-V3-01…06 CLOSED in engineering scope; 1230 tests / 5069 assertions accepted. Review-only candidate: not committed, merged or deployed |
| AR-9 | Non-blocking advisories R7-OBS-1…5 | review `ed563f13…0654` | OPEN (advisory): consenter-label check stricter than capture validation; diagnostic text cites a missing signature for a non-canonical snapshot; no age-below-18 integer case; test argv and exit codes not recorded; first failed PostgreSQL attempt's console output not kept |

**Canonical Snapshot Only (Owner, 2026-12-19).** A stored General Consent prints as a valid signed clinical copy only
when all hold: existing authorization and branch scope; `verifyEvidence` = `EVIDENCE_OK`; structurally readable
historical wording; a canonical snapshot (`wording_status` exactly `approved` and every field the canonical writer
stores: non-blank `code`, `version`, `title`, `declaration`, non-empty string clauses, `signature_labels.consenter`,
`location` key present with a string or null value, integer `minimum_signer_age` ≥ 18); and retrieved signature bytes
that match `signature_sha256`. No version allowlist. Any other authorized request renders a diagnostic page with no
signature image, no signed-copy banner and no print control. Historical rows, hashes, signatures and audit records are
never rewritten. The decision is subordinate to the canonical contracts (68jm §4.1 template contract; the writer and
`templateRefusal()`): a conflicting canonical source reopens IR-V3-06.

**Decision status after this record:** OD-PVC-2 **OPEN**, conditional package AR-5 recorded. Final approval needs the
68kv §1.5 declaration (version, digitisation commit, canonical clause SHA-256, handover / clinical review / legal review
dates, role that confirmed "identical") recorded in the same pull request that sets `wording_status` to `approved`
(68kv §1.4 step 4). OD-PVC-5 APPROVED; emergency SOP **CONDITIONALLY APPROVED, not effective**; AP-2 **NOT MET**.

**W1–W4: two different sets.** The canonical W1–W4 are UAT wording checks (owner pack 68s8 §2(b), accepted by Owner
decision 68sd C2): W1 comparator on the received text against the release-branch config (exit 0, `VERBATIM_MATCH`,
with commit SHA); W2 capture page before approval shows the not-approved state; W3 after approval (non-production)
the capture page shows the approved text exactly; W4 a test consent opened as U12 stores the approved version and shows
its hash. All four are **NOT RUN** (W1 has an engineering analogue on the candidate config only). The W1–W4 used in the
candidate handover and in AR-1 Form 17 / AR-5 (identity, fidelity, rendering, release integrity) are a review
workstream, **not** the canonical UAT checks; AR-1 Form 17 itself requires reconciliation with 68s8.

**Foundation-lock scope.** This sprint executes under the Foundation-First lock only because it is SPN4 blocker C-2 of
the `DMS-SPN4-READY-PILOT-1` manifest, classified SECURITY_FIX (an allowed category before FOUNDATION GO). The
classification covers this sprint's scope only; it is not an exception for any other workstream, and FOUNDATION GO is
not reached.

Not approved by these records: `wording_status` change, merge, release, deploy, `workflow_dispatch`, Full Suite,
production UAT, flag or switch change, activation, R6-D.

## 13. Rule 255 ODAS addendum (2026-12-20)

Internal project approval is Owner-only and digital
(`docs/governance/owner-only-digital-approval-and-simplified-governance-policy.md`).
H7G wet-signature collection is **not** continued. Simplified closure:
`docs/governance/general-consent-r2-odas-simplified-closure.md`.
This addendum does **not** raise the 7/10 tracker, close OD-PVC-2, merge PR #773,
deploy, or activate. Patient General Consent signatures and PTM countersignature
are unchanged. AP2 remains NOT MET on substantive evidence (emergency contacts,
Rule 221 simulations, competency coverage), not on missing Kepala Cabang wet signatures.
A local unpublished 2026-12-22 `ODAS-SUNU-PILOT-SIMPLIFICATION-15` delta would
make Sunu AP2 SPN4-only, replace staff-observed SIM221 with one IT-led technical
run, allow branch-scoped consent activation after implementation, and consolidate
UAT administration without shrinking substantive U1–U13 criteria. It is **not
effective** until dedicated publication, required CI, independent review, and a
later exact-SHA Owner merge approval. Canonical `bea04253` remains binding.
TLK1, LDK2 and ATG3 AP2 are deferred, not declared ready. Competency, UAT
authorization, SOP effectiveness and operational AP2 facts remain. Tracker stays 7/10.

**Recorded 2026-12-20:** Owner DIGITAL OWNER APPROVAL `ODAS-255-CONSENT-R2-20261220` (APPROVED).
Rule 255 adopted. F-B3-01 option 1, historical authority **UNKNOWN** (not VERIFIED).
OD-PVC-2 remains **OPEN**. Formal tracker remains **7/10**. AP2 remains NOT MET.

**Recorded 2026-12-20 23:19:** `ODAS-255-CANONICAL-PUBLICATION-R2` (APPROVED).
Standalone CG-01 republication of Rule 255 is authorized. PR #774 is historical
and must not merge into the Consent branch. PR #773 remains at Commit D.
Canonical effectiveness requires the new CG-01 PR to merge; this sprint note
does not declare it.

## 14. 68kv §1.5 declaration record (2026-12-21)

Owner DIGITAL OWNER APPROVAL `OD-PVC-2-SECTION-1.5-R2` (APPROVED, 21/12/2026 03:45).
Canonical record: `docs/governance/od-pvc-2-section-15-r2-declaration.md`.
Independent packet: `docs/governance/h7h-section-15-independent-review-packet.md`.

OD-PVC-2 wording is **CLOSED** after `SECTION_15_BINDING_PASS` and merge of PR #776
(`51cb933d…`). Formal tracker remains **7/10**. AP2 remains NOT MET.

## 15. OD-PVC-2 wording closure (2026-12-21)

Owner DIGITAL OWNER APPROVAL `OD-PVC-2-COMMIT-E-CONSOLIDATED-R3` (APPROVED, 21/12/2026 03:59)
authorized merge of #776, canonical recording of `SECTION_15_BINDING_PASS`, and wording
closure. Commit E and merge of PR #773 remain separately gated by that same approval's
conditions (CI, independent Commit E verification). This sprint note does not activate.
