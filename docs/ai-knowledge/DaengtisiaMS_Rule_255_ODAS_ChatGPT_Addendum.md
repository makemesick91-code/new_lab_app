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
`ODAS-255-CANONICAL-PUBLICATION-R2` — APPROVED 20/12/2026 23:19.
Standalone governance PR against CG-01 authorized; merge of **that** PR is
conditional on mandatory checks and independent delta verification.
OD-PVC-2 remains OPEN. AP2 remains NOT MET.
No deploy, activation, Commit E, or merge of PR #773 / #774.
H7H BINDING_PASS on stacked PR #774 is reused for policy content; it does not
self-certify the new CG-01 SHA. Do not merge PR #774 into the Consent branch.

Historical stacked identities (not canonical effectiveness):

- Overlay commits `710673ae4bcb9a2a2023df4bf556e6786429d661` and `f1314969ee6cf4ed3e933817717f0a88aab591c2`
- PR https://github.com/makemesick91-code/new_lab_app/pull/774 (DRAFT, DO NOT MERGE)
- Commit D / PR #773 `c22bf52a332288f35d52f2a9785b9c9a12742bb6` frozen

Canonical CG-01 candidate identities (not yet repository-wide effective until merge):

- Base `55627865a130beba24384654f70a7fe2100eae1b`
- Head `fd6a1e9a2627c57cef49b1874373e81a74864b8b`
- PR https://github.com/makemesick91-code/new_lab_app/pull/775

Do not ask again for non-Owner administrative signatures or wet internal approvals
covered by this authorization.
