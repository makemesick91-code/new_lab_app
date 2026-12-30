# General Consent R2 — simplified closure path (Rule 255)

**Candidate (unchanged):** DGI-PU-2026-12-17-R2
**Commit D (do not modify):** `c22bf52a332288f35d52f2a9785b9c9a12742bb6`
**Config SHA-256:** `9aca558f178d00495f5566701f023d122c51843a38c336759c16ce6a6381f442`
**Clause-text SHA-256:** `437dbf0e95d5193fd64f84fdeba2d55b5593cb30fe42b56dfc5db63a8f3178c6`
**PR #773:** last independently verified OPEN DRAFT (re-verify before merge).
**Formal tracker:** remains **7/10**. OD-PVC-2 wording is **CLOSED** after `SECTION_15_BINDING_PASS` and PR #776 merge. That does **not** complete UAT (step 8).

Old B3 criterion: 12/12 including unverifiable Clinical Lead appointment (F-B3-01).
New B3 criterion under Rule 255: H7G wet register extract and signer initials **removed** as approval gates. Accepted C1–C9 / L1–L7 / identical-text **content** stays. If the appointment effective date versus AR-2 (`18/12/2026 19:26`) is not already evidenced, the Owner records that **fact gap** in the digital OD-PVC-2 decision — no invented appointment, no backdate, no new paper pack.
AP2: paper 52-page multi-signature workflow **replaced** by digital substantive checklist below. AP2 is **not** effective until those substantive items are evidenced.

H7G six PDFs (52 pages) are **historical preparation**. Do not rebuild another large PDF pack. Do not collect further wet signatures.

## Independent tracks

B3 / OD-PVC-2 wording **may progress without AP2**.
AP2 **may progress without** B3 wet supplements.
Technical feature activation requires wording, automated AP-3 verification, Rule 236 release, R6-D, AP-11/AP-12, and Rule 252
fail-closed controls before AP-10. Manual human UAT is optional and is not a technical-activation blocker. AP-10 is the separate Owner activation decision and is not a prerequisite
for itself. Activation execution follows AP-10. Technical activation does not authorize processing real patients.
AP2 Owner approval, if still required, is a Pilot GO / real-patient readiness act, not a deploy act.
Real-patient processing and Pilot GO still require the emergency SOP effective, SIM221, K1–K10, R6-C2, Gate A,
Path B, G12/G13, and a separate Owner Pilot GO decision.

**Rule 256.** After Rule 256 is EFFECTIVE, General Consent R2 follows `docs/governance/simple-development-continuous-deployment-policy.md`. Rule 252 fail-closed consent, wording identity, automated AP-3 verification, SIM221/AP2 evidence, activation, and Pilot GO remain. Manual human UAT is OPTIONAL by default. Unperformed manual UAT is `OPTIONAL / NOT RUN` and is never PASS. Unperformed SIM221/AP2 stay NOT RUN. This note is not activation and not Pilot GO. The Sunu Lean P0 overlay remains a historical NOT EFFECTIVE instrument; Rule 256 supersedes its conflicting routine administrative gates.

## Recorded Owner decision (ODAS-255-CONSENT-R2-20261220)

Rule 255 adopted. F-B3-01 = **UNKNOWN**, option **1**. UNKNOWN is not VERIFIED. See `docs/governance/odas-255-digital-owner-approval-20261220.md`.

**2026-12-21:** `OD-PVC-2-SECTION-1.5-R2` records the formal 68kv §1.5 wording
declaration. See `docs/governance/od-pvc-2-section-15-r2-declaration.md`.
This does **not** by itself close OD-PVC-2 or declare AP2 effective.

**LOCAL UNPUBLISHED REVISION 2026-12-22 — NOT EFFECTIVE.** Owner directives to
simplify SIM221 and `ODAS-SUNU-PILOT-SIMPLIFICATION-15` are recorded here as a
local governance delta only. Canonical `bea04253` remains binding until dedicated
publication, required CI, independent review, and a later exact-SHA Owner merge
approval. Do not treat this revision as AP2 evidence, SIM221 PASS, UAT PASS,
activation, or formal acceptance. This directive is not Pilot GO.

H7H on stacked PR #774: **BINDING_PASS** (policy content). Canonical publication
is the independent CG-01 PR under `ODAS-255-CANONICAL-PUBLICATION-R2`. Do not
merge PR #774 into the Consent branch. See `docs/governance/rule-255-cg01-equivalence-matrix.md`.

## Shortest safe path (do not execute unauthorized steps)

| # | Step | Status after Rule 255 | Authorization to execute now |
|---|---|---|---|
| 1 | B3 factual reviews (clinical C1–C9, legal L1–L7, identical-text content) | ACCEPTED (H7F) | none — reuse |
| 2 | B3-05 / H7G-B3-R1 **wet** co-signatures and initials | SUPERSEDED | do not collect |
| 3 | Owner digital OD-PVC-2 / 68kv §1.5 citing Commit D identities, H7F B3-02/B3-03/B3-04, and F-B3-01 **UNKNOWN** (option 1) | **ACCEPTED** `OD-PVC-2-SECTION-1.5-R2`; OD-PVC-2 wording **CLOSED** | none — reuse |
| 4 | Independent verification that the §1.5 record binds D / hashes / no wording change (H7H-style; not a signature hunt) | **SECTION_15_BINDING_PASS** (`7ef1af15…`) | none — reuse |
| 5 | Documentation-only Commit E (`wording_status` record as required by 68kv §1.4 step 4) | **PUBLISHED** on PR #773 `4ef4fe643033c65cc0c4f29aa4b89b3c04c00c31` (docs-only; D ancestor preserved). Independent `COMMIT_E_DELTA_*` **pending** | `OD-PVC-2-COMMIT-E-CONSOLIDATED-R3`; implementing session must not self-certify |
| 6 | PR #773 merge readiness + post-merge verification | **HOLD** | R3 conditional: this closure merged; Commit E independent PASS; required CI on exact E SHA; branch protection |
| 7 | AP2 digital readiness (below) | NOT MET | evidence collection, not wet signatures. AP2 is not a deploy prerequisite |
| 8 | Formal manual UAT U1–U13 (rule 221 test identities) | OPTIONAL / NOT RUN | optional; AP-3 is automated verification. Isolated technical U1–U13 results may be reused after coverage verification |
| 9 | Rule 236 release of the merged SHA | NOT AUTHORIZED | Owner cryptographic/local signed release |
| 10 | R6-D | BLOCKED / NOT AUTHORIZED | separate Owner act |
| 11 | Owner activation authorization (AP-10) | NOT AUTHORIZED | after pre-authorization technical prerequisites AP-1, AP-3, AP-4, AP-5, AP-6, AP-7, AP-8, AP-9, AP-11 and AP-12 substantive; AP-10 is not a prerequisite for itself; activation execution follows AP-10; AP-2 remains a real-patient / Pilot GO control |
| 12 | Formal acceptance (tracker step 10) | OPEN | after activation evidence |

## AP2 digital evidence checklist (substantive; all four RME branches)

Retain and record digitally. Do **not** declare AP2 effective until each is met.

1. Attributable staff roster and required-role coverage (FO, Admin Klinik, Supervisor RME, Kasir, Dokter, reconciliation officer); denominator recorded.
2. Verified external emergency contact **number** and four-step procedure (not a document citation).
3. Reconciliation assignment actually filled (LDK2/ATG3 currently empty; SPN4 dual-role note retained as operational fact); backup/escalation named.
4. Named storage location, lock mechanism, key holders; SOP copy location.
5. Rule 221 FAC: dedicated test device identity and registration; non-production host/DB; synthetic test identities; no operational clinic device. IT (or equivalent) **verifies**; Owner **authorizes** digitally (two records, one approver).
6. SIM221: S1–S9 observed results, evidence refs, WITA times; failure and reassessment rows. Do not shrink S1–S9.
7. Competency matrix per rostered staff (K1–K10 with 68kv applicability: K2–K5 on authorized test device; K6 Supervisor only). Assessor is not the subject. Reuse valid evidence; no per-employee printed sheets.
8. SPN4 reevaluation fact (OD-2) if applicable; CA-6 Supervisor reachability as an operational attestation.
9. Legal retention amendment (OD-3 already ACCEPTED) — factual record only; no new Legal Reviewer co-signature.
10. One Owner DIGITAL OWNER APPROVAL for AP2 readiness after the facts above exist. Honest remaining-gap text. **Not** effective if gaps remain. AP2 is a Pilot GO / real-patient readiness act, not a deploy act.

H7G PDF field mapping (historical → digital): ROS→(1); EMG→(2); ASN→(3); STO→(4); FAC→(5); SIM221→(6); K sheets→(7); REV→(8); RET-S→(9); AP2-07→(10). COVER/footer reprints and standalone TIME sheets → CONSOLIDATE into the records above.

## Unpublished Sunu AP2 / SIM221 / UAT successor (NOT EFFECTIVE)

Canonical four-branch AP2 and staff-observed SIM221 above remain binding until this successor is published, required CI passes, it is independently reviewed, and a later exact-SHA Owner merge approval is executed. After that merge, Sunu AP2 is SPN4-only. TLK1, LDK2 and ATG3 AP2 are deferred until their respective rollout. Preserve existing evidence from all branches. Do not declare deferred branches ready. Do not disable other branches.

1. Actual Sunu pilot participants and required-role coverage. Reuse verified employee master data, branch assignments and current schedules; do not invent assignments.
2. Verified external emergency contact number and four-step procedure. Reuse a valid existing company emergency SOP if it provides adequate clinical coverage. Do not invent contacts or declare an unverified SOP effective.
3. Reconciliation assignment actually filled from verified current assignments; backup/escalation named.
4. Named storage location, lock mechanism, key holders; SOP copy location.
5. Rule 221 FAC remains required. Dedicated devices remain required for K2–K5, UAT, other device testing, and SIM221 at TLK1, LDK2 and ATG3. For the SPN4 Sunu-pilot SIM221 IT technical run only, suitable isolated IT test equipment may replace a dedicated physical tablet solely for that run, provided equivalent isolation and security are established.
6. SIM221: TLK1, LDK2 and ATG3 deferred, not PASS. SPN4: one consolidated IT-led technical simulation covering substantive S1–S9 safety, including no-backdate, locked log, no visit plus emergency log, and same-day escalation. One concise technical result. SIM221 remains NOT_RUN until governance is effective and execution is authorized.
7. Role-based briefing and practical demonstration for actual Sunu participants covering substantive K1–K10. One consolidated record. Do not fabricate competency. IT must not certify human competency.
8. Current verified SPN4 operational evidence may replace redundant historical date-clarification paperwork. Do not backdate. CA-6 remains if still material.
9. Legal retention amendment remains a factual record only.
10. One consolidated Sunu AP2 readiness confirmation and one Owner DIGITAL OWNER APPROVAL after the facts exist. Not effective if gaps remain.

Formal UAT successor, also NOT EFFECTIVE: historical unpublished successor. After Rule 256's manual-UAT amendment is EFFECTIVE, mandatory manual UAT is not restored. Canonical AP-3 is automated verification. Manual UAT status remains OPTIONAL / NOT RUN unless actually performed.

## Unpublished Sunu successor notes for remaining amendments (NOT EFFECTIVE)

These notes do not waive Path B, Gate A, R6-C2, R6-D, Rule 236 signed exact-SHA release, AP-10/AP-11/AP-12, G12, G13, or formal acceptance.

- R6-C1: reuse valid merged PR and independent-review evidence; do not reopen PR1–PR8 without material invalidation; local synthetic PASS is not production acceptance.
- R6-D: one controlled IT-led sequence only where the effective contract permits; AP-12 procedure remains mandatory and is still missing on canonical.
- R6-C2: one integrated restore drill covering every applicable Rule 250 criterion; VM qualification is not drill PASS; PASS remains mandatory before Pilot GO.
- 68t1: one evidence-based production health assessment; do not assume recovery; production access remains a separate authorization.
- Trusted device: Sunu participating doctors/devices only; do not globally weaken enforcement; do not fabricate registration.
- Rule 236: automate preparation only; signed exact-SHA approval remains.
- Final acceptance: one concise GO/NO-GO record only after prerequisites; this directive is not Pilot GO.

## SIMPLIFIED PILOT READINESS — 2026-12-30

Owner directive under Rule 256.

1. Formal SIM221 S1-S9 scenario-by-scenario exercises
   are OPTIONAL by default.

2. Formal K1-K10 individual competency assessment
   matrices are OPTIONAL by default.

3. Neither formal exercise package is a mandatory gate
   for development, testing, CI, merge, deployment,
   technical activation, or Pilot GO.

4. Reuse valid automated test evidence, production
   smoke evidence, existing staff briefings, emergency
   simulations and demonstrated operational readiness.

5. Actual staff readiness, emergency SOP effectiveness,
   patient safety, legally required competence and
   consent, PTM countersignatures, privacy, RBAC,
   BranchContext and fail-closed enforcement remain
   required.

6. No replacement administrative checklist, repetitive
   simulation, duplicate competency form or additional
   routine approval ceremony shall be introduced.

7. Preserve existing results. Record unperformed formal
   scenarios or assessments as OPTIONAL / NOT RUN.
   Never classify unperformed activities as PASS.

8. This amendment supersedes conflicting requirements
   for mandatory formal SIM221 S1-S9 and K1-K10
   exercise packages in earlier governance, pilot
   contracts, runbooks, rules and acceptance matrices.

9. Mandatory automated testing, substantive recovery
   verification and separate Owner authorization for
   real-patient processing and Pilot GO remain.

10. Publication, applicable CI and canonical merge
    upon genuine CI GREEN are authorized.

Effective upon canonical merge.
