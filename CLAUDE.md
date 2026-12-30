# DaengtisiaMS — Claude Code project instructions

DaengtisiaMS (Daengtisia Management System) is a multi-branch dental clinic and dental lab platform: a Laravel
modular monolith (`app/Modules/*`), PostgreSQL 16 in CI and production, Blade + Tailwind + Alpine. Production is a
single Biznet VPS. By owner declaration (2026-11-05) its database is a TESTING database with no operational clinical
use yet: preserve it, never reset it without an approved procedure, and treat every record as sensitive personal data
(rule 221).

This file holds only what every session needs. Until 2026-10-26 it also carried 240 sprint records
(1.56 MB, ~659K tokens loaded into every session). Those records now live, verbatim, in the archive below.

## Foundation-First Sprint Lock

Status: **FOUNDATION-FIRST LOCK ACTIVE**. All non-foundation work is POST-FOUNDATION BACKLOG and blocked until
FOUNDATION GO. Read `docs/architecture/foundation-first-sprint-lock-governance.md` before planning or implementing
sprint work.

## Where knowledge lives (authority order)

What the system must do is set by owner decisions recorded in `docs/decisions/` and by canonical `.cursor/rules/`;
what it does today is shown by the code. A mismatch is implementation drift: report it with evidence; never restate a
rule to match the code, never read code behaviour as owner approval, and fix it only in an authorized sprint.

1. **Code, migrations, routes, tests, config**: the evidence of current behaviour. Verify a claim there before acting on it.
2. **`.cursor/rules/NNN-*.mdc`**: canonical durable rules, one per sprint or foundation. A later rule that says it
   supersedes an earlier one wins; `SUPERSEDED` markers are authoritative.
3. **`.claude/rules/*.md`**: domain rules. Each loads automatically when you open a file it covers. It summarises
   the domain's invariants and indexes its canonical `.cursor/rules` files. If it disagrees with a canonical rule, the
   canonical rule wins; if the code disagrees with either, report implementation drift.
4. **`docs/`**: the Obsidian knowledge base. Start at `docs/00-INDEX.md` through the `knowledge-base` skill and
   read on demand (never `@`-import it). Check `docs/knowledge-base/doc-status-registry.md`: `SNAPSHOT` and `STALE`
   are hints, not facts. Report doc drift as a proposal (format in `docs/knowledge-base/conventions.md`); never
   rename or move an existing doc, because code, config and tests reference doc paths exactly.
5. **`docs/sprints/claude-md-archive/`**: the former `CLAUDE.md` sprint records, verbatim and `HISTORICAL`.
   Grep by sprint id, e.g. `grep -n 'ENT-10' docs/sprints/claude-md-archive/*.md`; never read a whole file.
   `manifest.json` hashes every section.

Domain rule files in `.claude/rules/`: `rme-clinical`, `rme-billing`, `branch-context`, `patient-identity`,
`legacy-rme`, `legacy-import`, `doctor-device-android`, `doctor-access`, `lab`, `inventory`, `ui`, `satusehat`,
`foundation-governance`, `cicd-testing`, `deploy-infra`, `monitoring`, `database-security`. A rule file loads only
after you open a file it covers. When you plan work in a domain before opening any of its files, read its rule file first.

## Critical global rules

### Repository and git

- **CG-01 Base branch.** All work targets `feature/sprint-26-phase-26-8-stabilization-closure-go-watch-no-go-report`,
  never `main`. Resolve it from `origin` after `git fetch`: local refs are routinely stale
  (`php artisan devflow:base-ref-check`).
- **CG-02 Worktree isolation.** One task gets one new worktree and branch, cut from the remote base. Never edit the
  primary checkout (it is often parked on an old branch) or another session's worktree. Never remove a worktree,
  branch or stash you did not create. The Obsidian vault worktree `/home/fikri/Projects/daengtisiams-kb-vault` is
  locked and detached; never edit it directly. In a new worktree, copy `vendor/` or run `composer install` (never
  symlink it), and unset an upstream that points at the base branch so a bare `git push` cannot hit it.
- **CG-03 Git safety.** Stage explicit paths; never `git add -A`, because agents leave scratch files behind. Never
  force-push a shared branch, never use `--no-verify`, never bypass a required check. PRs squash-merge into the base
  branch.

### Architecture

- **CG-04 Layering.** `Controller (thin) → FormRequest → Service (business logic) → RepositoryInterface → Repository
  → Model`. Never Controller → Model, never View → Service/Repository/Model, never ad hoc DB access across modules.
  Modules live in `app/Modules/<Module>`; bind repositories and policies in `RepositoryServiceProvider`. Multi-write
  operations run inside `DB::transaction`, with row locks where state is contended. Extend established patterns;
  do not introduce frameworks. Blade + Tailwind + Alpine only: no React or Vue, and no business logic in Blade
  (`.cursor/rules/00-adlms-core.mdc`).
- **CG-05 Branch isolation.** The branch always comes from a server authority: `App\Modules\Branch\Services\BranchContext`,
  `RmeWorkingBranchScope`, or the branch derived from a patient's medical-record number for legacy archives. Never
  from a request `branch_id`, which may only narrow. Queries over branch-owned data are branch-scoped. `MAIN` is not
  an RME branch. Cross-branch reads are read-only and permission-gated. Where existence must not leak, an
  out-of-scope record answers 404, not 403.
- **CG-06 Authorization is three layers.** Route middleware, a policy, and a re-assertion in the service. A hidden
  menu or a disabled button is never the boundary. `Gate::before` grants Super Admin every ability, so a rule that
  must also bind Super Admin (separation of duties, workflow state) lives in the service. Audit with effective
  permissions (`$user->can()`), never with direct-only permission queries.
- **CG-07 Separation of duties.** Maker ≠ checker, creator ≠ approver, uploader ≠ publisher wherever a rule requires
  it, enforced inside the transaction rather than by role convention. Account separation is verifiable; human
  separation is not, so never claim it.
- **CG-08 Feature flags.** Read them only through `App\Services\Foundation\FeatureFlagService`: dotted keys break
  `config()` traversal. Risky flags default OFF, and an environment override must be captured at config build
  (`.cursor/rules/92-feature-flag-runtime-override.mdc`).

### Data, privacy and clinical correctness

- **CG-09 Migrations are additive.** Production runs `php artisan migrate --force` only, after a backup. Never
  `migrate:fresh`, `db:wipe`, `schema:drop`, `migrate:reset` or destructive SQL on the VPS.
- **CG-10 Inventory is ledger-only.** Stock is derived from `trx_inventory_movements`; never add or write a mutable
  stock column.
- **CG-11 Patient privacy.** KTP/NIK is masked on every list, search result, report, export, log, audit payload,
  evidence file, doc and test. The full number appears only on the permission-gated patient master-data form and
  the RME consent document. Clinical evidence lives only on private disks through
  `App\Support\Storage\ClinicalEvidenceStorage` and is served by policy-checked controllers, never by a public URL.
  Never put patient data, credentials, tokens or environment-file contents into code, docs, rules, commits or chat.
- **CG-12 Clinical time.** Clinical "today" and every clinical date come from `App\Support\Clinical\ClinicalClock`
  (`Asia/Makassar`); `config/app.php` stays UTC for technical instants. Never derive a clinical date from
  `Carbon::today()` or `now()`. Report clinic-local times as WITA (UTC+8).
- **CG-13 Never fabricate records.** No fake patient, visit, consent, invoice, payment or archive to produce evidence;
  synthetic data belongs in tests, or in controlled production testing under rule 221: dedicated test identities,
  clearly marked, never written into a real patient's record, no real financial transaction made only to test, and
  never presented as operational proof (real-device readiness, migration waves, pilot acceptance, clinical load).
  Lifecycle changes go through the canonical services and commands (dry run first, then `--apply`), never through raw
  SQL or a REPL.

### Production and deployment

- **CG-14 Production identity.** Production is the Biznet Gio host `DaengtisiaMS` (`139.190.106.38`), app at
  `/var/www/asia-dental-lab-v2`, reached only with `ssh daengtisiams-biznet-deploy` (the deploy operator: its key runs
  only the allowlisted entrypoint actions, rule 235) or `ssh daengtisiams-biznet-prod` as the admin `dmsadmin`, whose
  sudo needs the owner's password (break-glass; root has no SSH login). Authority: `deploy/production-host.conf`. Before any
  sensitive operation prove the target with `bash scripts/production-target-check.sh --remote` and proceed only on
  `PRODUCTION_TARGET=VERIFIED`. The Hostinger host `srv1730088` (`145.79.13.224`) is WRITE-FROZEN legacy, a
  historical migration source only: never deploy, migrate, restart or write there, and never treat the alias
  `daengtisiams-vps` (it points at Hostinger) as production. Keep `StrictHostKeyChecking yes` with the pinned host key;
  a changed key is a stop-and-escalate event, never something to accept or re-fetch with `ssh-keyscan`. Canonical URL
  `https://daengtisia.online`; the bare IP and localhost reach nginx's unknown-host default server, so never verify
  there. PHP-FPM runs as `daengtisiams` on PHP 8.3. Never run `php artisan tinker` or psysh on production: it writes
  ERROR lines that hold monitoring at WATCH for 24 hours. Production checks are read-only unless the task explicitly
  authorises a mutation. Guide: `docs/runbooks/production-host-identity.md`. Development, deployment and controlled
  testing on this host are allowed under the owner policy `docs/governance/full-development-production-testing-policy.md`
  (rule 221); never point a test suite, seeder, factory or development migration at the production database. Testing
  on operational clinic devices is frozen (use dedicated test devices), and clinic reopening stays a separate owner
  decision. Unpublished 2026-12-22 Sunu successor is **NOT EFFECTIVE** until publication, required CI, independent
  review, and later exact-SHA Owner merge; canonical `bea04253` remains binding; other branches stay enabled; not Pilot GO.
- **CG-15 Deploy.** Deploy only with `bash scripts/deploy-vps-runner.sh start --release-id <id> --approved-sha <sha>`,
  executed **on the VPS** in the app directory as root, reached through the operator entrypoint
  (`ssh daengtisiams-biznet-deploy start …`, rule 235), never on a workstation or a CI runner. The
  first deploy on a new host needs explicit owner approval and a closed readiness checklist
  (`docs/runbooks/production-host-identity.md` §6). Biznet's first deploy ran on 2026-11-04 (deploy `20261104-151042`,
  commit `6f22beb7`); later deploys follow §6b under the owner's current release governance. Rule 229: the runner
  deploys only the exact named commit and never substitutes the base-branch tip; anything else is `DEPLOYMENT=DENIED`.
  Rule 236: where the host accepts approval contract 3, the owner-signed record is submitted to the host
  (`submit-approval`) instead of merged — no approval PR — and the host verifies the target's CI itself.
  Rule 256: where the host accepts approval contract 5, standing Owner authorization plus required CI GREEN on the
  exact SHA is sufficient for a routine deploy; `deploy/release-approvals/` remains the contract-2 path. A deploy is complete only
  when its status file reports `exit=0` and its log reports `DEPLOY OK`, proven with `verify <deploy-id>` →
  `DEPLOY RUNNER OK` (never read `latest.status` raw); the SSH pipe may drop while the detached runner carries on. The
  runner takes the backup, pins the SHA and runs from an immutable snapshot, so never pre-pull or hand-edit the
  production tree. Rule 233: deploy and rollback run every artisan command as the runtime user, never application PHP
  as root, and never mutate `storage/` or `bootstrap/cache` by path as root. Rule 235: composer and npm run only as
  the sandboxed build identity, and no account holds passwordless sudo. Rollback is `scripts/rollback-vps.sh <commit>` on the host: code only, never an automatic data restore, and never delete a backup or the rollback database. After a permission change run `PermissionSeeder`, then
  `RoleSeeder`, then `permission:cache-reset`. Rebuild config caches as the runtime user. If you edit the environment
  file, re-assert `root:daengtisiams 0640`.
- **CG-16 GO tags.** Annotated, named by the lowercase `go_tag` declared in `.sprint/current.yml` (ending `-go`),
  created only after merge, deploy and production verification. Never move, recreate or delete an existing tag.
  The deploy fetches with `--no-tags`, so fetch tags explicitly before checking a GO tag against the VPS HEAD. A
  docs-only evidence commit after the GO commit is not deployed. One narrow exception: when a single production
  deploy releases more than one sprint, the owner may name the release tag in writing; it still matches the `-go`
  pattern and is registered in `docs/governance/go-tag-exceptions.md`, which lists the superseded `go_tag` values
  (also named in the tag message); those are not created. Nothing else is an exception. Two change classes close
  without a deploy and get no GO tag of their own, and are never reported as deployed: a docs, rules or tests-only
  change, and the owner-authorised CI trigger removal of `docs/governance/go-tag-exceptions.md`. That class covers
  only deleting the `push` and `schedule` triggers of `.github/workflows/foundation-evidence-gates.yml`, and its
  rollback: a separately owner-approved PR, green CI before merge, that restores the file byte for byte to its pinned
  pre-removal SHA-256. Both keep `pull_request` and `workflow_dispatch`, weaken no job or gate, deploy nothing, and
  never extend to another GitHub Actions change.

### CI and testing

- **CG-17 CI truthfulness.** Required gates must pass on the exact candidate SHA. A green job does not mean its tests
  ran, so read the step. Skipped is not passed. Never weaken the classifier, a gate or a test to get green, and never
  add `paths-ignore`.
- **CG-18 Full Suite policy.** The GLOBAL TEMPORARY FULL-SUITE POLICY is ACTIVE
  (`.github/ci-policy/full-suite-policy.json`, `.cursor/rules/107-global-temporary-full-suite-policy.mdc`): a fix
  sprint does not run the Full Suite and reports it as deferred, never as passed. `sprint:test --all-required` and
  `sprint:test --regression` can escalate to the whole suite, so use `sprint:test-plan`, `sprint:test --focused` and
  targeted `php artisan test --filter=…` instead.
- **CG-19 New suites must be selected.** The NSF-R011 critical gate is a name allowlist. A new test file that matches
  no `--filter` token in **both** runner variants never runs in CI. Add the token, and declare the suite in
  `config/ci_runner.php` `critical_gate_mandatory_suites` when it protects a critical invariant.
- **CG-20 Test determinism.** Run one `php artisan test` process per worktree: parallel runs share `Storage::fake`
  disks. Pin clock-dependent fixtures (`Carbon::setTestNow`, `clinicalToday()`). SQLite green is not PostgreSQL
  green, so verify database-sensitive code on PostgreSQL 16. Every temporary file has an owner that removes it. A
  change gets focused Pest tests for the happy path, validation, authorization, branch isolation and, where it
  applies, ledger correctness.

### Working method

- **CG-21 Evidence over claims.** "Pre-existing" requires reproducing the failure on the untouched base. Report
  measured numbers, never estimates dressed as facts. A WATCH is reported as WATCH. Every completed sprint,
  sub-sprint, phase, workstream, milestone or acceptance gate ends with the cumulative progress report of rule 251
  (`docs/governance/mandatory-progress-reporting-policy.md`): twelve indicators counted against canonical registers,
  NOT MEASURABLE rather than an invented figure, the deadline status, and a percentage never overrides a NO-GO gate.
- **CG-22 Owner decisions are never inferred.** Activation, pilot scope, exceptional approvals and production data
  changes need an explicit owner decision, recorded in the sprint doc. Rule 256 standing authorization is the explicit
  Owner decision for routine CI-GREEN merge and routine deploy.
- **CG-23 Keep context small.** Follow the `limit-saver` skill: targeted `grep` or graphify before reading files, and
  never read all of `docs/`, `docs/sprints/`, `.cursor/rules/` or the archive. When `graphify-out/graph.json` exists,
  use `graphify query "<question>"`, `graphify path "<A>" "<B>"` or `graphify explain "<concept>"` before raw reads;
  read `graphify-out/GRAPH_REPORT.md` only for broad architecture review; run `graphify update .` after code changes.
  Check the toolchain with `bash scripts/dev/toolchain-readiness-check.sh` (rule 234); a missing tool's step is NOT RUN.
- **CG-23a Token-efficient hybrid execution (rule 254, `docs/governance/token-efficient-hybrid-execution-policy.md`).** Parallel independent work, sequential shared-critical work, scoped workers, evidence reuse, delta-only interim reports. Never overrides safety, testing or authorization.
- **CG-24 Do not grow this file.** A sprint closure record goes to `docs/sprints/<sprint-id>.md` (the
  `sprint-doc-writer` skill). A durable rule goes to `.cursor/rules/NNN-*.mdc`, plus one line in the matching
  `.claude/rules/<domain>.md`. The GO tag itself is the release record. Edit this file only when a
  global rule changes. `tests/Feature/Foundation/DevflowAiInstructionSystemTest.php` enforces the size budget and the
  presence of every rule above. Two scanners fail CI on doc text: never write the literal environment-file name in
  rule or governance text (write "the environment file"), and a runbook line that names a forbidden command must
  carry this repository's `-- never` marker (`tests/Feature/Deploy/ProductionShellCommandGuardTest.php`).
- **CG-25 Simple development and continuous deployment (rule 256, `docs/governance/simple-development-continuous-deployment-policy.md`).** Default workflow: Owner request, implement, test, CI GREEN, merge, automatic production deploy, automated verification. Standing Owner authorization covers routine merge and deploy when CI is genuinely GREEN. Manual UAT optional; AP-3 is automated functional and regression verification; unperformed manual UAT is `OPTIONAL / NOT RUN`, never PASS. Owner-only digital approval (rule 255) remains: digital, once, evidence-first, no non-Owner co-signatures. Does not remove legally required patient or clinical signatures, application RBAC, inventory or financial maker-checker, or rules 221/252.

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
