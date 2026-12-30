# ADLMS Codex Agent Instructions

You are working on Asia Dental Lab Management System.

## Enabled Skill Modes

Always use these internal modes when relevant:

- context-mode
- claude-mem
- frontend-design
- skill-creator
- superpower

## context-mode

Before coding:
- Read docs/architecture/foundation-first-sprint-lock-governance.md
- Read docs/project_rules.md
- Read docs/system_architecture.md
- Read docs/inventory_rules.md
- Read docs/sprint_history.md
- Read docs/ai_bootstrap_prompt.md
- Understand current sprint status before modifying files.
- Do not break completed sprint contracts.
- Foundation-first sprint lock is active: non-foundation work is POST-FOUNDATION BACKLOG until FOUNDATION GO.

## claude-mem

Use these memory files as long-term project context:

- .cursor/memory/project.md
- .cursor/memory/architecture.md
- .cursor/memory/inventory.md
- .cursor/memory/sprint-history.md

If memory files are missing, infer only from docs and existing code. Do not invent facts.

## frontend-design

For UI, Blade, sidebar, layout, and dashboard work:
- Keep UI clean and operational-friendly.
- Do not show too many menus in sidebar.
- Preserve permission gates.
- Preserve mobile responsiveness.
- Prevent sidebar flicker or layout jump on refresh.
- Canonical sidebar file: resources/views/layouts/sidebar.blade.php

## skill-creator

When asked to create a new skill:
- Create reusable instructions.
- Store Cursor rules in .cursor/rules/
- Store memory in .cursor/memory/
- Store skill docs in .cursor/skills/
- Keep instructions specific to ADLMS.

## superpower

Before finalizing work:
- Inspect related files first.
- Make minimal safe changes.
- Add or update tests.
- Run quality gates when possible:
  - php artisan test
  - ./vendor/bin/pint
  - php artisan route:list
  - npm run build for frontend changes

## ADLMS Core Rules

- Laravel modular monolith.
- PostgreSQL.
- Multi-branch system.
- Use BranchContext when applicable.
- Never leak branch data.
- Inventory must be ledger-based.
- Do not add mutable stock columns.
- Stock = SUM(in) - SUM(out).
- Use Form Requests for validation.
- Use Policies for authorization.
- Use Services for business logic.
- Follow existing module conventions.


## Simple development and continuous deployment (rule 256)

- Canonical: `docs/governance/simple-development-continuous-deployment-policy.md`.
- Default workflow: Owner request → implement → test → CI GREEN → merge → automatic production deploy → automated verification.
- Standing Owner authorization covers routine merge and routine deploy when required CI on the exact SHA is genuinely GREEN.
- Owner-only digital approval (rule 255) remains. Do not request non-Owner administrative signatures.
- Does not remove patient/clinical signatures, RBAC, inventory/financial maker-checker, or rules 221/252.
- Manual UAT optional. AP-3 is required automated functional and regression verification. Unperformed manual UAT is `OPTIONAL / NOT RUN`, never PASS.
- Exceptional Owner authorization remains for destructive or irreversible changes, R6-D production mutation, consent activation, and Pilot GO.

## Deployment security (rule 233)

- Deploy and rollback run only on the production VPS through `scripts/deploy-vps-runner.sh` (CLAUDE.md CG-15).
- Never run application PHP (artisan, composer scripts) as root, and never chmod/chown/write a path in `storage/` or
  `bootstrap/cache` as root: use the runtime user (`.cursor/rules/233-deploy-privilege-separation.mdc`).
- Routine releases bind the exact SHA and required CI GREEN (rules 229/256). Exceptional releases remain owner-signed (rules 231/236). BK-2 is manual-only (rule 232).
- No account holds passwordless sudo (rule 235): deploys and read-only checks go through the deploy operator alias,
  whose key runs only the root-owned entrypoint's allowlisted actions; the administrator's sudo needs the owner's
  password (rollback, restore, provisioning). composer/npm run only as the sandboxed build identity; restores need
  trusted digest evidence (`.cursor/rules/235-deploy-least-privilege-sudo.mdc`).
- Release approval: where the host accepts approval contract 5 (rule 256), standing authorization plus host-verified
  CI GREEN on the exact SHA is sufficient for a routine deploy. Where the host accepts contract 3, the owner signs
  locally (`scripts/release-approval-sign.sh`, owner only) and the operator submits it (`submit-approval`). The host
  always re-verifies the exact SHA and the target's CI (`.cursor/rules/236-direct-signed-release-approval.mdc`).

## Developer toolchain (rule 234)

- Check the workstation with `bash scripts/dev/toolchain-readiness-check.sh` (read-only); install missing tools only
  as `docs/runbooks/dev-toolchain-readiness.md` says (owner-run, pinned, official sources). A missing tool's step is
  NOT RUN, never passed.

## Output Format

After every task, report:
- Files changed
- Tests added/updated
- Commands run
- Assumptions
- Risks

## graphify

This project has a knowledge graph at graphify-out/ with god nodes, community structure, and cross-file relationships.

When the user types `/graphify`, invoke the `skill` tool with `skill: "graphify"` before doing anything else.

Rules:
- For codebase questions, first run `graphify query "<question>"` when graphify-out/graph.json exists. Use `graphify path "<A>" "<B>"` for relationships and `graphify explain "<concept>"` for focused concepts. These return a scoped subgraph, usually much smaller than GRAPH_REPORT.md or raw grep output.
- Dirty graphify-out/ files are expected after hooks or incremental updates; dirty graph files are not a reason to skip graphify. Only skip graphify if the task is about stale or incorrect graph output, or the user explicitly says not to use it.
- If graphify-out/wiki/index.md exists, use it for broad navigation instead of raw source browsing.
- Read graphify-out/GRAPH_REPORT.md only for broad architecture review or when query/path/explain do not surface enough context.
- After modifying code, run `graphify update .` to keep the graph current (AST-only, no API cost).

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
