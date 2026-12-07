# R2-2 privacy remediation — value-free `failed_jobs.exception` and worker log path

**Status: IMPLEMENTED ON BRANCH `security/r2-2-privacy-remediation` — NOT pushed, NOT merged, NOT released, NOT
deployed.** No GO tag. The queue worker stays disabled (OD-PROD-QUEUE-WORKER-1 KEEP DISABLED).

**Authority.** OD-R22-DESIGN-1 rev.1 (owner approval effective 2026-12-07 13:01 WITA; design only; options REG-A,
LOG-A, SECURITY FIX) binding 68lu §3.2 as modified by 68m4 (sha256
`e5d78f88f0e0f83a35d78b28e943cd50604899c58ac81f17a2bfb6b725c1981f`) and 68ma (sha256
`b9eb3274f7954e54bec34f1e2dbe31934ea2cbafc8b8f1ea371b448852edceef`); OD-R22-IMPL-1 (one worktree, one branch,
synthetic fixtures only, PostgreSQL 16 tests). The implementation record with every AC and test mapping is pack file
`68my-r2-2-implementation-record.md`. Durable rule: `.cursor/rules/253-failed-job-exception-value-free.mdc`.

**Base.** `feature/sprint-26-phase-26-8-stabilization-closure-go-watch-no-go-report` at
`bfc99abb39adf8fe3e7cb6d1560c3c39e050cc03`.

## What changed

- `queue.failer` is decorated by `App\Support\Queue\SanitizingFailedJobProvider`; `failed_jobs.exception` holds the
  grammar-G descriptor from `App\Support\Queue\FailedJobExceptionSanitizer`. Payload byte-identical, one row per
  failure, `database-uuids` unchanged.
- REG-A: generated `App\Support\Queue\Diagnostics\SchemaIdentifierRegistry` plus the dev-only
  `diagnostics:schema-identifier-registry` generator.
- LOG-A: `RedactQueueWorkerExceptionsProcessor` in the existing `RedactDatabaseErrors` tap, active only in a
  `queue:work` process; legacy `processing_failed` records carry sanitiser fields; the process runner logs stderr size,
  line count and a prefix class only.
- Tests: `tests/Feature/Queue/QueueFailedJob{ExceptionRedaction,DiagnosticAllowlist,PayloadInventory,WorkerLogRedaction}Test.php`.

## QFJ-CI pinned workflow states (proposed amendment, CG-22)

The critical-gate filter gains one token, `QueueFailedJob`, inserted after `PatientRegisterBranchIsolation` in both
critical variants (no other workflow change). Approved states, recorded in `tests/Feature/Cicd/CiTriggerRemovalGovernanceTest.php`
and in `docs/governance/go-tag-exceptions.md`:

- QFJ-CI (applied to the FS16-CI file): `0a5db0265fab28f60d3435167398ad6dd8d304c38f1ff7f6937071ac6c2a05f2`
- QFJ-CI B5 rollback target (applied to the FS16-CI pre-removal file):
  `813f860cd3bfdefc6ec4ec4e39a2736f2820d9bd4ec0f6703ff7b45e0a8239fa`

The owner's merge of this amendment is the decision; nothing here is approved by being written.
