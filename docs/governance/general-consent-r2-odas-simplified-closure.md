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
Activation still requires **both** plus UAT, Rule 236 release, R6-D, and Owner activation (Rule 252).

## Recorded Owner decision (ODAS-255-CONSENT-R2-20261220)

Rule 255 adopted. F-B3-01 = **UNKNOWN**, option **1**. UNKNOWN is not VERIFIED. See `docs/governance/odas-255-digital-owner-approval-20261220.md`.

**2026-12-21:** `OD-PVC-2-SECTION-1.5-R2` records the formal 68kv §1.5 wording
declaration. See `docs/governance/od-pvc-2-section-15-r2-declaration.md`.
This does **not** by itself close OD-PVC-2 or declare AP2 effective.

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
| 7 | AP2 digital readiness (below) | NOT MET | evidence collection, not wet signatures |
| 8 | Formal UAT U1–U13 (rule 221 test identities) | NOT RUN | separate Owner UAT authorization |
| 9 | Rule 236 release of the merged SHA | NOT AUTHORIZED | Owner cryptographic/local signed release |
| 10 | R6-D | BLOCKED / NOT AUTHORIZED | separate Owner act |
| 11 | Owner activation authorization (AP-10) | NOT AUTHORIZED | after AP-1…AP-12 substantive |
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
10. One Owner DIGITAL OWNER APPROVAL for AP2 readiness after the facts above exist. Honest remaining-gap text. **Not** effective if gaps remain.

H7G PDF field mapping (historical → digital): ROS→(1); EMG→(2); ASN→(3); STO→(4); FAC→(5); SIM221→(6); K sheets→(7); REV→(8); RET-S→(9); AP2-07→(10). COVER/footer reprints and standalone TIME sheets → CONSOLIDATE into the records above.
