# Sunu Lean P0 execution overlay (Rule 255)

**Status:** HISTORICAL CANDIDATE — **NOT EFFECTIVE** as a separate instrument. Rule 256 supersedes conflicting routine administrative gates after Rule 256 is EFFECTIVE. Incomplete Sunu evidence stays incomplete.
**Scope:** Sunu-only overlay on existing Rule 255 / Production First / successor effectiveness.  
**Rule number:** none. This is not a new sprint and not a new numbered rule.  
**Proposal:** Lean Production Execution Policy minimum P0 amendment (P0-1 through P0-16).  
**Canonical start SHA of this publication:** `81f22103d105e8886040302804456ba3998247bf`.

Publication, required PR CI, independent review, and merge do **not** make this overlay effective. Effectiveness requires a later Owner exact-hash decision after merge. Until that decision, this overlay remains **NOT EFFECTIVE**.

This overlay does not authorize deploy, consent activation, Pilot GO, GO-tag creation or movement, D8, Rule 236 signing, A0 PASS, or production access. Consent remains OFF / `INACTIVE` until AP-10 and a separate execution authorization.

Canonical document of Rule 255: `docs/governance/owner-only-digital-approval-and-simplified-governance-policy.md`.  
Numbered mirror: `.cursor/rules/255-owner-only-digital-approval.mdc`.  
Where this overlay and those files differ on Sunu execution procedure after effectiveness, this overlay governs Sunu execution procedure only.

## Effectiveness gate

Until this overlay is published, independently reviewed, merged, **and** declared effective by a later Owner exact-hash decision:

- this overlay is **NOT EFFECTIVE**;
- canonical AP-7 remains empty `registered`/`waiting` at every RME branch;
- Production First separation of deploy / technical activation / Pilot GO remains binding;
- historical NOT EFFECTIVE banners on Production First files remain historical draft wording and are not rewritten by this overlay.

After that effectiveness decision, P0-1 through P0-16 apply to Sunu execution procedure only.

## P0-1 Zero waste

A Sunu work item is mandatory only if it maps to a named deliverable, production safety, security, legal duty, or a formal AP / Gate / Pilot criterion. Unmapped administrative collection is not a development or activation gate.

## P0-2 Evidence reuse

Valid evidence may be reused while all of these remain true: same scope; same file hashes or tree; same environment class; same test configuration; no later FAIL; no Owner revocation. Evidence is invalid if the bound SHA/tree/hash changes, the environment class changes, a required step was skipped, or the original artifact is missing. Cross-SHA reuse is allowed only when the compared trees are identical, or when a documented equivalence rule names the unchanged paths and the unchanged test configuration. PR CI is never Rule 236 evidence.

## P0-3 Impact-based testing

Targeted tests cover affected components. Mandatory regression, security, adversarial, integration, NSF-R011, and production verification remain. Full Suite stays deferred under CG-18 and is never reported as PASS.

## P0-4 Consolidated Owner authorization

One Owner message may carry distinct Approval IDs for sequential Sunu release or activation acts. Each ID keeps exact target, permitted actions, expiry, prerequisites, and stop conditions. A later ID is executable only after its prerequisite is observed. Unobserved CI, UAT, deploy, or acceptance is never pre-approved. Rule 236 Owner-key signing remains mandatory and Owner-only. CG-22 remains: Owner decisions are never inferred.

## P0-5 Conditional auto-execute

After a valid authorization, the assistant continues the next already-authorized sequential action when its prerequisite passes. Stop on scope change, material failure, invalidated evidence, tip movement, or any unauthorized production action. No routine technical confirmation requests.

## P0-6 Independent review

One independent review of a stable candidate is sufficient unless effective governance names a further high-risk review. Do not repeat review of unchanged hashes. Reviewer independence remains. BINDING_PASS is not merge, D8, signature, deploy, or activation.

## P0-7 Production critical path

Remaining Sunu dependencies are class A, B, or C. Class B or C work must not delay technical activation.

Class A remains mandatory before technical activation and includes AP-1, AP-3, AP-4, AP-5, AP-6, AP-7, AP-8, AP-9, AP-11, AP-12, then AP-10; Rule 236 signed exact-SHA release; A0 / A27 / IAR-0 / R6-C1 / Gate A / R6-D as required by AP-11; and Rule 252 fail-closed controls.

Class B remains mandatory before real-patient pilot operation and includes AP-2 / emergency SOP, SIM221, K1–K10, R6-C2, Gate A as Pilot GO input, and a separate Owner Pilot GO.

Class C remains after pilot.

## P0-8 No administrative development

Roster packs, wet signatures, and non-required administrative extracts stay out of development and technical-activation gates unless a controlling AP / legal / safety clause names them.

## P0-9 Final SHA freeze

Before naming a release SHA, verify: release metadata; declared `go_tag` unused; dependency closure; Rule 236 contract. Do not change the named SHA except for a mandatory gate failure and a new naming approval. CG-16 remains: never move, recreate, or delete an existing GO tag. A docs, rules or tests-only change receives no GO tag of its own and is never reported as deployed.

## P0-10 Integrated release plan

CI, signing, submission, deployment, rollback, verification, and acceptance are one plan. Rule 236 exact-SHA binding and Owner-key signing stay unchanged. Exact-SHA `workflow_dispatch` remains mandatory release evidence. PR CI is not release evidence.

## P0-11 Single evidence manifest

One index points to original immutable artifacts. Do not regenerate a duplicate pack without a material need.

## P0-12 No self-created blockers

Do not invent approval gates, reviews, documents, or prerequisites without a controlling clause.

## P0-13 Parallel execution

Independent authorized work runs in parallel. Shared production state, change windows, and the 25 GB RAM limit stay serial.

## P0-14 Delta reporting

Interim reports are Rule 254 delta-only. Rule 251 full reports remain mandatory at actual milestones and formal acceptance.

## P0-15 Conflict resolution

This overlay prevails for Sunu execution procedure only. It does not weaken Rules 221, 236, 245, 250, 252, v20, Path B, or Production First separation of deploy / activation / Pilot GO.

## P0-16 AP-7 conflict closure

Until this overlay is published, independently reviewed, merged, **and** declared effective, canonical AP-7 remains empty `registered`/`waiting` at every RME branch.

After effectiveness, SPN4 technical activation requires empty `registered`/`waiting` at SPN4 only. Other branches keep current operational behavior. Canonical every-RME-branch AP-7 remains for any non-SPN4 activation.

This is an amendment. It is not a restatement of already-effective law. Publication or merge alone does not make it effective. It does not activate consent.

## Mandatory safeguards preserved

- Rule 236 Owner-key signature, exact SHA/tree, host CI verification, window ≤ 72 h
- Exact-SHA `workflow_dispatch`; PR CI is not release evidence
- CG-16: never move, recreate, or delete an existing GO tag; this overlay receives no GO tag of its own
- Rule 252 fail-closed; first activation rollback is flag OFF + `SUSPENDED`; never return to `INACTIVE`
- AP-3 automated functional and regression verification of U1–U13; manual UAT optional; NOT RUN is never PASS; Rule 221 dedicated devices if optional manual UAT is performed. This overlay remains NOT EFFECTIVE.
- AP-11 / AP-12 / R6-D before technical activation
- AP-2 and emergency SOP before real-patient operation
- R6-C2 before Pilot GO; never waived
- Backup, rollback, BranchContext, RBAC
- CG-22: Owner decisions never inferred
- Consent remains OFF / `INACTIVE` until AP-10 and execution authorization
- AP-7 remains empty `registered`/`waiting` at every RME branch until this overlay is effective
