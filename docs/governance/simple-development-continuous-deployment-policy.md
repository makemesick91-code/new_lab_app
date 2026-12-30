# SIMPLE DEVELOPMENT AND CONTINUOUS DEPLOYMENT POLICY (SDCD)

**Rule:** 256
**Identifier:** DMS-GOV-SDCD-256
**Title:** SIMPLE DEVELOPMENT AND CONTINUOUS DEPLOYMENT
**Status:** EFFECTIVE after merge of the published Rule 256 SHA. This amendment is CANDIDATE until it is published, required CI is GREEN on the exact SHA, and that SHA is merged to the canonical base. After that merge, this Owner directive makes the amendment EFFECTIVE. No second exact-hash ceremony.
**Authority:** DaengtisiaMS Owner directive, 2026-12-27 WITA — "OWNER DIRECTIVE — COMPLETE GOVERNANCE REFORM", amended by "OWNER DIRECTIVE — MAKE MANUAL UAT OPTIONAL" (`docs/governance/sdcd-256-manual-uat-optional-owner-directive-20261227.md`). Standing authorization for routine merge and production deployment when applicable CI checks are genuinely GREEN.
**Canonical mirrors:** `.cursor/rules/256-simple-development-continuous-deployment.mdc`, `.cursor/rules/daengtisiams-governance.mdc`, `CLAUDE.md` CG-25, `AGENTS.md`.

This document is the single canonical replacement for conflicting administrative gate frameworks. Historical packs, R6-C/R6-D records, ODAS records, Production First records, and sprint evidence remain evidence. They do not reintroduce superseded administrative gates.

Owner approval does **not** establish that an unperformed activity occurred. Incomplete work stays incomplete. Do not mark R6-C, R6-D, A0, A1, Gate A, UAT, SIM221, AP2, activation, or Pilot GO as PASS without sufficient evidence.

## A. Default workflow

Every routine DaengtisiaMS development, revision, bug fix, feature, release, and production deployment follows:

1. Owner request
2. Implement
3. Test and fix
4. CI GREEN on the exact candidate SHA
5. Merge
6. Automatic production deployment of a runtime change
7. Automated production verification

Docs, rules, or tests-only changes close without a deploy and receive no GO tag of their own (CG-16). They are never reported as deployed.

## B. Standing Owner authorization

The 2026-12-27 Owner directive is standing authorization for:

- routine commit, push, pull request, CI dispatch, and merge when required CI checks on the exact SHA are genuinely GREEN;
- routine production deployment of a merged runtime SHA when the host verifies required CI GREEN on that exact SHA;
- automated production verification, backup, health checks, fail-closed refusal, and code rollback already implemented by the canonical deploy runner.

Do not request a new Owner approval for an action already inside this standing scope.

CI GREEN means: required jobs succeeded, required steps actually ran, skipped is not passed, and the run is bound to the exact SHA. A docs-only skip of the critical regression step is not release evidence.

## C. Exceptional authorization

A separate explicit Owner decision remains mandatory for actions outside standing scope:

- destructive or irreversible database operations (`migrate:fresh`, `db:wipe`, `schema:drop`, `migrate:reset`, destructive SQL, production reset);
- production privilege or role mutation that is not part of a routine additive deploy (including R6-D production mutation);
- General Consent activation, feature-flag or switch changes that enable clinical processing, and Pilot GO;
- real-patient processing;
- first deploy on a new host;
- any material scope change, expired or revoked authorization, or external legal obligation.

Exceptional authorization is Owner-only, digital, and once. It is not a return to repeated administrative packets.

## D. Automated CI

Required CI consolidates the essential functional, security, privacy, authorization, data-integrity, and regression checks already enforced by Foundation Evidence Gates:

- NSF-R012 quality (build, Pint, AI instruction contract, Rule 256 contract);
- NSF-R011 critical regression, including BranchContext, RBAC, consent, billing, inventory ledger, privacy, deploy hardening, and restore-drill suites selected by the critical filter;
- NSF-9 release safety, backup/DR, health, and rollback checks;
- NSF-10 release evidence;
- NSF Merge Gate.

Never weaken a classifier, gate, or test to obtain GREEN. Never add `paths-ignore`. Full Suite remains deferred under CG-18 and is never reported as PASS.

## E. Automated deployment pipeline

Production deploys run **on the production host** through `scripts/deploy-vps-runner.sh`. GitHub Actions must not open a production SSH session, read a VPS secret, or invoke deploy or rollback. `.github/workflows/deploy-vps.yml` stays retired and fail-closed.

The canonical runner already:

- takes a pre-deploy backup and verifies it;
- pins the exact SHA;
- runs from an immutable snapshot;
- executes health, backup/DR, and rollback-readiness checks;
- fails closed on any failed gate;
- leaves rollback as `scripts/rollback-vps.sh` (code only; never an automatic data restore).

After Rule 256 is EFFECTIVE **and** the host accepts approval contract 5, a routine runtime release deploys under standing authorization when the host verifies required CI GREEN on the exact merged SHA. Contract 5 does not require a per-release Owner signature. Contracts 2 and 3 remain accepted for exceptional or transitional releases. A stored contract-3 approval still decides that release alone.

Until the host that will run the deploy has installed a guard that accepts contract 5, production continues to enforce the guard currently installed on that host. Shipping contract 5 is itself a runtime release and follows the guard currently installed.

## F. What remains mandatory

Retain, without administrative duplication:

- patient and guardian consent signatures; PTM doctor countersignature (rule 241);
- BranchContext and room isolation; RBAC; inventory ledger; billing integrity; audit trail;
- Rule 221 isolated testing; Rule 245 least privilege; Rule 252 fail-closed General Consent;
- exact-SHA binding; CI truthfulness (CG-17); production host identity (CG-14);
- backup before migrate; fail-closed deploy; code rollback; no automatic data restore;
- no fabricated records, evidence, or PASS.

Rule 236 exact-SHA and host CI verification remain technical controls. Per-release Owner-key signing is no longer required for a routine contract-5 release. It remains available for exceptional releases.

## G. Supersession

Rule 256 supersedes conflicting requirements in:

- Rule 255 ODAS administrative overlays that required repeated Owner packets, independent-review ceremonies, or later exact-hash effectiveness decisions for routine work;
- Sunu Lean P0 overlay clauses that kept per-act Owner packets as mandatory routine gates;
- Production First administrative separation that required a new Owner deploy approval after CI GREEN for a routine release;
- legacy R6-C / R6-D sequences as **mandatory administrative gates** for routine development, merge, or routine deploy;
- Rule 236 / CG-15 / CG-22 clauses that required a new per-release Owner signature or inferred-decision stop for a routine CI-GREEN merge or deploy;
- Rule 251 twelve-indicator completion packets as a merge or deploy gate (progress reporting may continue as evidence; it is not a release gate);
- mandatory independent review as a blocking administrative gate after CI GREEN.

R6-C / R6-D **technical findings** remain historical evidence. Incomplete R6-C items stay NOT PASS. R6-D production mutation stays exceptional authorization.

Preserve historical documents. Do not silently delete governance history. Do not rewrite a historical FAIL or NOT PASS into PASS.

Classification of superseded administrative requirements: `docs/governance/rule-256-supersession-matrix.md`.

## H. Application to General Consent R2 and Sunu pilot

After Rule 256 is EFFECTIVE, General Consent R2 and Sunu pilot readiness follow this workflow.

Still required, because they are safety, legal, or clinical controls rather than administrative ceremony:

- Rule 252 fail-closed consent remains ON until a separate Owner activation;
- wording identity of Commit D / General Consent R2 remains unchanged unless the Owner authorizes a wording change;
- AP-3 is required automated functional and regression verification of the substantive U1–U13 criteria; valid isolated U1–U13 technical results may be reused after applicability and coverage verification;
- manual human UAT is OPTIONAL by default and does not block technical feature activation when automated tests and essential safety requirements are satisfied;
- if manual UAT has not been performed, record `MANUAL UAT: OPTIONAL / NOT RUN`; never falsely record unperformed manual UAT as PASS;
- SIM221, AP2 operational facts, emergency SOP, competency evidence, actual patient or guardian consent, and legal compliance remain independently required for real-patient pilot authorization; unperformed items stay NOT RUN;
- Pilot GO and real-patient processing remain exceptional Owner decisions;
- activation is not deploy, and deploy is not Pilot GO.

Do not resume R6-C administrative collection solely because it was previously prioritized. Do not treat unpublished local revisions as EFFECTIVE.

## I. Agent compatibility

Cursor, Claude Code, Codex, and ChatGPT follow this same canonical policy. Do not create a second governance system per tool.

## J. Effectiveness

This Owner directive authorizes publication, required CI, merge on genuine GREEN, and effectiveness of Rule 256 upon merge of the published SHA. Independent review is not a blocking gate. A later exact-hash Owner message is not required.

Until that merge, current canonical governance remains binding.

The 2026-12-27 manual-UAT amendment uses the same mechanism: publication, required CI GREEN, merge, effectiveness upon merge. Until that merge, the pre-amendment Rule 256 text remains binding.

## K. Manual UAT

Manual human UAT is OPTIONAL by default.

Manual UAT must not block routine development, testing, CI, merge, deployment, or technical feature activation when applicable automated tests and essential safety requirements are satisfied.

AP-3 replaces mandatory manual UAT acceptance with required automated functional and regression verification.

If manual UAT has not been performed, record:

`MANUAL UAT: OPTIONAL / NOT RUN`

Never falsely record unperformed manual UAT as PASS.

For General Consent R2, reuse valid isolated U1–U13 technical results, subject to applicability and coverage verification against the release SHA.

Retain any specific human-only verification that is independently required for clinical safety, actual patient consent, legal compliance, or real-patient pilot authorization.

Remove contradictory mandatory manual UAT clauses from applicable governance and activation contracts through this amendment. Do not introduce replacement administrative gates or repetitive approval ceremonies.

Preserve automated security, privacy, functional, authorization, data-integrity, and regression tests. Preserve separate activation and real-patient authorization boundaries.

## ZERO ADMINISTRATIVE GATES — 2026-12-30

Owner directive: abolish administrative-only processes
that delay development without substantive safety value.

1. No administrative paperwork, repeated approval,
   duplicate evidence pack, administrative checklist,
   or ceremony may block routine development, testing,
   CI, merge, or deployment.

2. Standing Owner authorization covers routine development,
   revisions, fixes, and controlled synthetic testing in
   verified isolated non-production environments.

3. FAC is a technical isolation verification, not a
   separate administrative approval ceremony. SIM221
   synthetic execution in a verified isolated non-production
   environment is within standing authorization.

4. Reuse valid evidence. Accept concise factual records
   and traceable automated evidence. Do not require
   duplicate paperwork.

5. AP2, SIM221, R6-C, R6-C2, Gate A and incomplete
   operational readiness shall not block routine
   development, CI, merge, or deployment.

6. Preserve substantive clinical safety, required recovery
   testing, privacy, RBAC, BranchContext, billing,
   inventory ledger, patient signatures, PTM countersignature,
   exact-SHA CI, backup and fail-closed controls.

7. Real-patient processing, Pilot GO, destructive operations
   and exceptional production mutations retain their
   applicable authorization and substantive safety controls.
   This amendment does not itself grant Pilot GO.

8. Preserve historical evidence. Never represent an
   unperformed activity as PASS.

9. Publication, applicable CI and merge upon genuine
   CI GREEN are authorized by the Owner directive.
   No additional administrative approval is required.

Effective upon canonical merge.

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
