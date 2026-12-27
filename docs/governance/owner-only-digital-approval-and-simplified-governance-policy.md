# OWNER-ONLY DIGITAL APPROVAL AND SIMPLIFIED GOVERNANCE POLICY (ODAS)

**Rule:** 255
**Identifier:** DMS-GOV-ODAS-255
**Title:** OWNER-ONLY DIGITAL APPROVAL AND SIMPLIFIED GOVERNANCE POLICY (ODAS)
**Status:** PARTIALLY SUPERSEDED by Rule 256 where administrative gates conflict. Owner-only digital authority remains ACTIVE.
**Authority:** DaengtisiaMS Owner mandate, 2026-12-20 — "OWNER ONLY — DIGITAL ONLY — APPROVAL ONCE — EVIDENCE FIRST."
**Canonical mirrors:** `.cursor/rules/255-owner-only-digital-approval.mdc`, `.cursor/rules/daengtisiams-governance.mdc`
**Template:** `docs/governance/digital-owner-approval-template.md`

Rule 256 (`docs/governance/simple-development-continuous-deployment-policy.md`) is the canonical development, merge, and routine deploy workflow after 2026-12-27. This document remains the Owner-only digital approval record. Conflicting repeated packets, later exact-hash ceremonies, and per-release routine signing are superseded by Rule 256.
Historical packs, templates and sprint records remain evidence. They do not reintroduce superseded
administrative co-signatures.

## A. Sole internal approval authority

The DaengtisiaMS Owner is the **sole formal internal project approval authority**.

No mandatory administrative co-signature from Clinic Management, Clinical Lead, Legal Reviewer,
Head of Branch (Kepala Cabang), Secretariat, IT personnel, Supervisor RME, developers, reviewers,
or operational personnel.

Those personnel **may** provide factual assessments, technical verification and operational evidence.
Evidence must remain attributable where necessary. They are **not** additional internal project
approval authorities.

## B. Digital approval only

All internal governance approvals must be digital.

Remove as mandatory for internal project governance:

- wet signatures
- handwritten initials
- printing approval documents
- scanning approval documents
- physical signature collection
- repeated administrative acknowledgments

Use existing authenticated digital channels (Owner message, recorded DIGITAL OWNER APPROVAL,
rule 236 owner-signed release where that control applies). Do not introduce a new signature
platform unless an external obligation requires it.

A DIGITAL OWNER APPROVAL record must identify: Owner; actual timestamp and timezone; approved
scope; evidence references; authorized actions; applicable restrictions; decision; approval
provenance.

Do not fabricate timestamps or authentication evidence.
Do not represent an ordinary chat message as a cryptographic digital signature.
Rule 236's owner-key signed release remains a **technical control**, not a duplicate
Clinic-Management co-signature.

## C. Approval once

A single Owner approval may cover multiple related workstreams, sprints, phases and routine
execution steps already inside its scope.

Do not request additional approval for actions already covered by valid authorization.

Require new approval only when:

1. the authorized scope materially changes;
2. an applicable external obligation requires it;
3. a high-risk or irreversible action is not already authorized;
4. the previous authorization has expired, been revoked, or is no longer applicable.

Consolidate release-related Owner decisions where permitted **without** removing mandatory
release conditions (exact SHA, CI on that SHA, backup, rollback, Rule 236).

This 2026-12-20 mandate authorizes **local governance revision only**. It does **not** authorize
production access, deployment, activation, repository publication, merge, commit, push, rebase,
CI dispatch, R6-D, feature-flag or database-switch changes, or modification of Commit D /
General Consent wording.

## D. Evidence first

Replace unnecessary administrative approval forms with concise digital evidence.
Reuse valid evidence. Do not repeat unchanged tests, reviews, audits or accepted assessments
without a material reason.

Owner approval does **not** establish that an unperformed activity occurred.
Do not mark tests, training, simulations, clinical assessments or operational readiness as
completed without sufficient evidence.

## E. Minimum necessary governance

Every retained requirement must serve an identifiable objective: security, legal compliance,
patient safety, data integrity, technical quality, production reliability, operational
readiness, auditability, or rollback capability.

Remove or consolidate procedures that do not provide a meaningful control objective.

## F. Scope and exceptions

Applies to internal DaengtisiaMS project governance across all modules.

Does **not** remove:

- legally required patient consent
- patient or guardian signatures
- legally required clinical signatures or professional attestations (including PTM doctor countersignature, rule 241)
- medical record integrity requirements
- external regulatory obligations
- required segregation of duties in **operational application workflows** (RBAC, inventory maker-checker, billing/ICFR, lab-fee approval)
- mandatory technical and security verification (rules 221, 236, 247–252, BranchContext, fail-closed gates)

Owner-only **project** approval is not permission to bypass application RBAC, inventory
approval workflows, financial controls, or clinical responsibilities.

## G. Supersession

Conflicting legacy administrative requirements are superseded as classified in
`docs/governance/rule-255-legacy-supersession-matrix.md`.

Preserve historical documents and evidence. Do not silently delete governance history.
Do not use historical sprint sign-off templates (including Sprint 32–47 operational
sign-off sections) as current internal approval procedure.

External preparation packs (68kv, 68ln, 68v4, 68s8, 68sd, H7G PDF packages) remain
historical/requirement-origin records. Where they demand non-Owner wet co-signatures
for **internal project approval**, this rule supersedes those demands.

## H. Agent compatibility

Cursor, Claude Code, Codex and ChatGPT follow this same canonical policy.
Do not create separate conflicting approval systems per tool.
Treat the Claude Code Session Policy as agent-neutral: preserve context, evidence,
authorization and session-continuity controls without requiring Claude Code history.

## I. Non-negotiable safeguards (unchanged)

BranchContext and room isolation; RBAC and policy enforcement; immutable inventory ledger;
billing integrity; RME and patient privacy; patient consent protections; clinical record
integrity; audit trails; Rule 221 isolated testing; Rule 236 release safeguards and
exact-SHA binding; Rule 252 fail-closed General Consent gate; applicable independent
review; mandatory regression and security testing; backup and rollback readiness;
production access controls.

No production SSH, database access, configuration change, deployment, activation,
feature-flag or switch change, or R6-D execution under this rule alone.

## J. Sunu Lean P0 overlay — NOT EFFECTIVE

Canonical overlay text: `docs/governance/sunu-lean-p0-execution-overlay.md`.
This is a Sunu-only overlay on existing Rule 255 / Production First / successor
effectiveness. No new sprint. No new rule number.

**Status: NOT EFFECTIVE.** Pending a later Owner exact-hash effectiveness decision.
Publication, required PR CI, independent review, and merge do not make this overlay
effective.

Until this overlay is published, independently reviewed, merged, **and** declared
effective, canonical AP-7 remains empty `registered`/`waiting` at every RME branch.
After effectiveness, SPN4 technical activation requires empty `registered`/`waiting`
at SPN4 only. Other branches keep current operational behavior. Canonical
every-RME-branch AP-7 remains for any non-SPN4 activation. Publication or merge
alone does not make P0-16 effective. This overlay does not activate consent.

After effectiveness, P0-1 through P0-16 of the overlay document prevail for Sunu
execution procedure only. They do not weaken Rules 221, 236, 245, 250, 252, v20,
Path B, CG-16, CG-22, AP-2, AP-3, AP-11, R6-C2 before Pilot GO, Rule 252 fail-closed
consent, or Production First separation of deploy / activation / Pilot GO.

One Owner message may carry distinct Approval IDs for sequential Sunu acts only
after effectiveness, and only when each ID keeps exact target, permitted actions,
expiry, prerequisites, and stop conditions. Unobserved CI, UAT, deploy, or
acceptance is never pre-approved. Rule 236 Owner-key signing remains mandatory
and Owner-only.
