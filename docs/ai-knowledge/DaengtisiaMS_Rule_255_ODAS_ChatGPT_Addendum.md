# ChatGPT / orchestrator source addendum — Rule 255 ODAS

**Add this file to the DENTAL CLINIC project sources.** It updates how assistants
request approvals. It does not replace Source-First Master Rules, Session Policy,
or Rule 254 TEHE.

## Stop doing this

- Do not request Clinic Management, Clinical Lead, Legal Reviewer, Secretariat,
  Head of Branch, Supervisor RME, IT, developer, or operational **administrative
  signatures** for internal DaengtisiaMS project approval.
- Do not request wet signatures, handwritten initials, printed approval forms,
  or scanned approval documents for internal governance.
- Do not re-request Owner approval for actions already inside a valid authorization.
- Do not treat H7G's six PDF packs as a continuing signature collection workflow.
- Do not increase General Consent formal progress (still 7/10) merely because
  governance documents changed.

## Do this instead

- Owner-only, digital-only, approval-once, evidence-first (Rule 255).
- Record DIGITAL OWNER APPROVAL (`docs/governance/digital-owner-approval-template.md`).
- Keep factual assessments attributable (clinical review, legal review, technical
  verification, competency, emergency contacts).
- Keep legally required **patient/guardian** signatures and **PTM doctor**
  countersignature.
- Keep application RBAC, inventory maker-checker, billing/ICFR, BranchContext,
  Rule 221, Rule 236 exact-SHA, Rule 252 fail-closed.
- Canonical document: `docs/governance/owner-only-digital-approval-and-simplified-governance-policy.md`.

## Unchanged session rules

Source-First, agent-neutral Session Policy, TEHE (one orchestrator, ≤3 workers),
Rule 251 reporting with NOT MEASURABLE, no production/deploy/activation without
a separate Owner authorization.

## Recorded Owner approval (do not re-request)

`ODAS-255-CONSENT-R2-20261220` — APPROVED 20 Desember 2026 (Owner-stated jam 24:01).
Rule 255 adopted; F-B3-01 option 1; historical authority **UNKNOWN** (not VERIFIED).
`ODAS-255-CANONICAL-PUBLICATION-R2` — APPROVED 20/12/2026 23:19; Rule 255
effective on CG-01 `54e4cf99c67d5a834d06d4ca922e7a66111603f3` (PR #775 MERGED).
`OD-PVC-2-SECTION-1.5-R2` — APPROVED 21/12/2026 03:45. Independent
`SECTION_15_BINDING_PASS`. Canonical declaration merge PR #776 `51cb933d…`.
`OD-PVC-2-COMMIT-E-CONSOLIDATED-R3` — APPROVED 21/12/2026 03:59.
OD-PVC-2 wording **CLOSED** once the closure record is merged to CG-01.
F-B3-01 remains **UNKNOWN** option 1 (not VERIFIED).
AP2 remains NOT MET. Tracker remains 7/10.
No deploy, activation, or merge of PR #774. Merge of PR #773 remains
conditional on Commit E validation, required CI, and independent Commit E review.

Historical stacked identities:

- Overlay commits `710673ae4bcb9a2a2023df4bf556e6786429d661` and `f1314969ee6cf4ed3e933817717f0a88aab591c2`
- PR https://github.com/makemesick91-code/new_lab_app/pull/774 (DRAFT, DO NOT MERGE)
- Commit D / PR #773 `c22bf52a332288f35d52f2a9785b9c9a12742bb6` frozen

Canonical Rule 255:

- CG-01 HEAD at Rule 255 adoption `54e4cf99c67d5a834d06d4ca922e7a66111603f3`
- PR https://github.com/makemesick91-code/new_lab_app/pull/775 MERGED

Do not ask again for non-Owner administrative signatures or wet internal approvals
covered by this authorization.
