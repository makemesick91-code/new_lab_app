# GO tag naming exceptions (CG-16)

**Authority:** CLAUDE.md CG-16. **Introduced by:** DMS-BIZNET-POST-GO-DOCUMENTATION-CLOSURE-1 (2026-11-04).

## The rule

A GO tag is annotated, named by the lowercase `go_tag` declared in `.sprint/current.yml` (ending `-go`), and created
only after merge, deploy and production verification. An existing tag is never moved, recreated or deleted.

## The one permitted exception

When a **single production deploy releases more than one sprint**, the owner may name the release GO tag **in
writing**, in the deploy authorization. All of the following must hold:

1. The name matches the `go_tag` pattern (`^[a-z0-9]+(?:-[a-z0-9]+)*-go$`).
2. It is still created only after merge, deploy and production verification, on the deployed commit.
3. Every sprint released by that deploy has its manifest `go_tag` listed below as **superseded**. The superseded tags
   are **not created** afterwards unless the owner separately authorizes it.
4. The tag message names the authorization and the superseded `go_tag` values.
5. The tag is entered in the registry below **before** this registry is cited as permitting it.

Nothing else is an exception. In particular:

- A single-sprint deploy uses its manifest `go_tag`, even if the owner prefers another name.
- A docs, rules or tests-only change is closed without a deploy and receives no GO tag of its own.
- An infrastructure release is not exempt merely for being infrastructure: the condition is "more than one sprint in
  one deploy" plus a written owner naming.
- A superseded `go_tag` that later appears on any commit is a governance violation, not a backfill.
- A **CI trigger removal** is closed without a deploy and receives no GO tag of its own (CLAUDE.md CG-16; owner
  decision 18 of CI-CD-PR-ONLY-POLICY-1, `docs/sprints/ci-cd-pr-only-policy-1.md`). It is one change that the owner
  authorises in writing, and every condition below holds.
  1. Its only `.github/` change deletes the whole `push` and `schedule` entries from the `on:` block of
     `.github/workflows/foundation-evidence-gates.yml`. The file equals its base version minus exactly those lines,
     and the pull request records both SHA-256 values.
  2. `pull_request` and `workflow_dispatch` stay, with their branches and inputs unchanged.
  3. Nothing else under `.github/` changes: no job, step, `if`, `permissions`, `concurrency`, `env`, secret use,
     runner selection, classifier input, critical-gate filter, policy file or other workflow.
  4. It touches nothing under `app/`, `config/`, `scripts/`, `deploy/`, `database/`, `routes/`, `resources/`,
     `bootstrap/`, `public/` or `.sprint/`. Its other files are tests, rules and docs that describe it.
  5. The production authority, the release guard, the signer, the runner and every approval contract stay unchanged.
  6. The sprint record names the merge commit and states that the change was not deployed.

  The two approved states of `.github/workflows/foundation-evidence-gates.yml` are pinned here, in the sprint record
  and in `tests/Feature/Cicd/CiTriggerRemovalGovernanceTest.php`:

  | State | SHA-256 |
  |---|---|
  | pre-removal (approved before phase B5) | `978e90c028fe6530b6f4eaf422760e1a1f913ab9400dfb24a70a9310c215d3d4` |
  | post-removal | `4cd0c3dbe7c374e30f05659f89e7c22a2f197005da3d0f92f423124622b98cd0` |

  The removal takes the file from the pre-removal to the post-removal value.

- A **CI trigger restoration**, the rollback of that removal, closes the same way, without a deploy and with no GO tag
  of its own, when every condition below holds.
  1. Its only `.github/` change returns `.github/workflows/foundation-evidence-gates.yml` byte for byte to the
     approved pre-removal version: before the pull request the file has the pinned post-removal SHA-256, after it the
     pinned pre-removal SHA-256. A partial or edited restoration is not a restoration.
  2. Conditions 2 to 5 of the removal hold: no other trigger, job, step, `permissions`, `concurrency`, `env`, secret
     use, runner selection, classifier input, critical-gate filter or release gate changes, and nothing outside
     tests, rules and docs changes.
  3. It is its own pull request with its own written owner approval.
  4. Its CI runs on the exact head and passes before the merge.
  5. It deploys nothing and changes nothing on the VPS.
  6. The sprint record names the merge commit and states that the change was not deployed.

  Neither change is ever reported as deployed or released. The workflow file reaches the production host inertly
  with the next release of another sprint; that release does not release either change and keeps its own manifest
  `go_tag`. The two classes cover no other GitHub Actions change: adding or editing a trigger, job or workflow, a
  partial restoration, or a restoration to any other content is outside them.

  The REM-1 critical-gate selection of DMS-SPN4-READY-PILOT-1 (`docs/sprints/dms-spn4-ready-pilot-1.md` §13.3) is
  **not** one of these classes: it edits the critical-gate filter and is released with its sprint (merge, deploy,
  verification, the sprint GO tag). Once it is applied, the two classes apply to the selected file: the removal takes
  it from `4335c4dc7db9b4d1053b377a3e766b42e17a0ad9d23df81263eee2265a68bdfb` to
  `82150b8b56ec96a23fc9406ea0d406bd4c4e5612a1ea14569429475bd76c555a`, and the restoration takes it back. A change
  that removes the selection again is outside them and weakens a gate (CG-17).

  The O-CI-1 PostgreSQL 16 client alignment of DMS-SPN4-READY-PILOT-1 (`docs/sprints/dms-spn4-ready-pilot-1.md`
  §13.17) is **not** one of these classes either. It adds one pinned block of two steps to the hosted critical gate
  (`tests/Fixtures/ci/o-ci-1-critical-gate-steps.yml.txt`) and is released with its sprint. It applies to the REM-1
  file, giving `4bfd792d070ce26c61fd49899038df12795fdbd526615840d197120c00dceb43`, and to its rollback target, giving
  `b89bfd69b76ef6297e72a990eda35ac6fcf5a871f4e4b57a1ae80970ec5988d3`. Between those two the removal and the
  restoration apply as above. A change that removes the alignment again is outside them.

  The PB-7 role-separation step of DMS-SPN4-READY-PILOT-1 (`docs/sprints/dms-spn4-ready-pilot-1.md` §13.18) is
  **not** one of these classes either. It adds one pinned step to each critical gate
  (`tests/Fixtures/ci/pb-7-critical-gate-step-hosted.yml.txt`, `tests/Fixtures/ci/pb-7-critical-gate-step-self-hosted.yml.txt`)
  and is released with its sprint. It applies to the O-CI-1 file, giving
  `345d59fdb70dcdc5596cda52593d4cfec4622ce81fe4313d97dccc6424194472`, and to its rollback target, giving
  `d11c71af2c4e64653d0435fc915c134cc56a2b68bf955e0444beb557a4dc3c09`. Between those two the removal and the
  restoration apply as above. A change that removes the step again is outside them.

  The M23-CI critical selection of the internal memo program (`docs/sprints/dms-rme-comprehensive-closure-1.md` §12) is
  **not** one of these classes either. It inserts exactly one token, `CrossBranchRmLookup`, after
  `RmeClinicalWriteAuthority` in both critical filters and is released with the memo release candidate. It applies to
  the PB-7 file, giving `0f2807d9c1068590e5069636e3f2ab811f925bb108dfd6b25b738c027bcbeb0d`, and to its rollback target,
  giving `f877f7a93289cebfbd7398691c60c9e766972525d2fe9db66af742ec8863d50e`. Between those two the removal and the
  restoration apply as above. A change that removes the token again is outside them.

  The M25-CI critical selection of the internal memo program (`docs/sprints/dms-rme-comprehensive-closure-1.md` §13) is
  **not** one of these classes either. It inserts exactly one token, `PatientRegisterBranchIsolation`, after
  `CrossBranchRmLookup` in both critical filters and is released with the memo release candidate. It applies to the
  M23-CI file, giving `dda330f0f81c99693555c6523dccf7a17949daaf7a9cc0beb29931afd27388ea`, and to its rollback target,
  giving `a9b5ecb1765320bc69271bd43437d898a9672217038f48f67ac53f80d25681d5`. Between those two the removal and the
  restoration apply as above. A change that removes the token again is outside them.

  The FS16-CI PostgreSQL 16 client alignment of the Full Suite gate of DMS-SPN4-READY-PILOT-1
  (`docs/sprints/dms-spn4-ready-pilot-1.md` §13.20) is **not** one of these classes either. It adds the same pinned
  O-CI-1 block of two steps (`tests/Fixtures/ci/o-ci-1-critical-gate-steps.yml.txt`, byte for byte) after the Poppler
  step of `full_suite_gate` and is released with its sprint. It applies to the M25-CI file, giving
  `e5fb801c7285396fcdcaedc98cdafe3a5c9b7844fa426483cc66de3b507ee96e`, and to its rollback target, giving
  `c5c361a921200c7f2a1dcda3ef6961fe97bf8c2df6e7e222d10aa8851b57e691`. Between those two the removal and the
  restoration apply as above. A change that removes the alignment again is outside them.

  The QFJ-CI critical selection of the R2-2 privacy remediation (`docs/sprints/r2-2-privacy-remediation.md`;
  OD-R22-DESIGN-1 rev.1 §4, OD-R22-IMPL-1) is **not** one of these classes either. It inserts exactly one token,
  `QueueFailedJob`, after `PatientRegisterBranchIsolation` in both critical filters and is released with its sprint.
  It applies to the FS16-CI file, giving `0a5db0265fab28f60d3435167398ad6dd8d304c38f1ff7f6937071ac6c2a05f2`, and to
  its rollback target, giving `813f860cd3bfdefc6ec4ec4e39a2736f2820d9bd4ec0f6703ff7b45e0a8239fa`. Between those two
  the removal and the restoration apply as above. A change that removes the token again is outside them. Proposed
  only: the owner's merge of this amendment is the decision (CG-22).

  The AGG-CI aggregate merge gate of OD-MG-AGG-1 (`scripts/ci/aggregate-merge-gate.sh`) is **not** one of these
  classes either. It appends exactly one job, `NSF Merge Gate`
  (`tests/Fixtures/ci/od-mg-agg-1-merge-gate-job.yml.txt`, SHA-256
  `ed10ccefc4d548d1d110d289c59e35617e2da38ebda9161b84bc4349ef7068ee`, byte for byte), which fails closed over the
  gate jobs and runs no tests. It applies to the QFJ-CI file, giving
  `c7be646234243410a425a0e4ebd77ce8e160b606821a056ee86e37471c964fa2`, and to its rollback target, giving
  `c81e0c24082cf9d20bd4d1a6d6c5131c53cdb19cac6ade060f8fa4e658db7635`. Between those two the removal and the
  restoration apply as above. A change that removes the job again is outside them. Adding it as a required check is a
  separate later step. Proposed only: the owner's merge of this amendment is the decision (CG-22).

  The judge `scripts/ci/aggregate-merge-gate.sh` is pinned with it, SHA-256
  `2f5769cd8ce3e708db50064d8e651efa9b47d1d5e99f9d5f4d9f7968ba189dad` (any edit is a visible re-pin). Residual: on
  `pull_request` the script and the workflow come from the PR, so a PR may edit the script, the test and this pin
  together; branch protection and owner review of every `scripts/ci/` and workflow diff are the barrier. When the
  check is made required it MUST be bound to the exact name `NSF Merge Gate` AND the GitHub Actions app
  (`app_id` 15368) with strict (up-to-date) on, because a name-only match could be satisfied by another workflow
  declaring the same name; a test asserts exactly one job in `.github/workflows/` carries that name.

  The A20 extension of the PostgreSQL 16 role-separation CI job (OD-R6-2 v20 §4.2 item 7) is **not** one of these
  classes either. It adds one pinned step to each critical gate
  (`tests/Fixtures/ci/a20-critical-gate-step-hosted.yml.txt`, `tests/Fixtures/ci/a20-critical-gate-step-self-hosted.yml.txt`)
  after PB-7 and is released with its sprint. It applies to the AGG-CI file, giving
  `8a4355432007f5b74c089c071b755f141dc1dcbbffb33abccd5b5437b0052c43`, and to its rollback target, giving
  `c1ff7c4334dfb2d02cdcf622a205bbc208cfb28b8ebb5e687edf87446e1a4681`. Between those two the removal and the
  restoration apply as above. A change that removes the step again is outside them. The script
  `scripts/ci/r6-a20-role-test-cluster.sh` is pinned with it, SHA-256
  `9549e9ad8d0ace8f27e61cff902d27bc5b66b92abc4502d337a1c2e14e399542`. PB-7's step and script stay unchanged.

  The A27 item 17 pack-equivalence CI step (OD-R6-2 v20 §4.2 item 17) is **not** one of these classes
  either. It adds one pinned step to each critical gate
  (`tests/Fixtures/ci/a27-item17-critical-gate-step-hosted.yml.txt`, `tests/Fixtures/ci/a27-item17-critical-gate-step-self-hosted.yml.txt`)
  after PB-7 and before A20, and is released with its sprint. It applies to the A20 file, giving
  `df19df266e2027638387885d4552ed6f67412ffb862a8edecf08b6143968ca18`, and to its rollback target, giving
  `40d95eda477ebafc3f4d838c32a108a23a2f632c92d128eb45b45d67cb401d88`. Between those two the removal and the
  restoration apply as above. A change that removes the step again is outside them. The script
  `scripts/ci/r6-a27-item17-equivalence.sh` is pinned with it, SHA-256
  `2971e88b1f295dbb8120600bbe4f36360c0ba2ef18147890acf9def608f7f53e`. PB-7's and A20's steps and scripts stay unchanged.

## Registry

### `dms-biznet-first-production-deploy-infra-1-go`

| Field | Value |
|---|---|
| Tag object | `a58aedfeeccd7db826a679f913cceba9fa7aed9e` (annotated) |
| Target commit | `6f22beb77c1648811bf10c2208afc0b75502252c` |
| Created | 2026-11-04T15:35:31Z, after deploy and production verification |
| Authorization | DMS-BIZNET-FIRST-PRODUCTION-DEPLOYMENT-GO-1, §15 (System Owner, written) |
| Deploy | `20261104-151042` on Biznet `DaengtisiaMS`, proven with `verify-transition` |
| Sprints released | DMS-POST-MIGRATION-DEV-INFRA-ALIGNMENT-1 (#586, #587, #588); DMS-SCANNER-AGENT-TRUSTED-ORIGIN-HARDENING-1 (#589) |
| Superseded `go_tag` | `dms-post-migration-dev-infra-alignment-1-go` |
| Superseded `go_tag` | `dms-scanner-agent-trusted-origin-hardening-1-go` |
| Superseded tags created | none |
| Known gap | The tag predates this registry and its message names only `dms-scanner-agent-trusted-origin-hardening-1-go`. This registry is the complete record; the tag is not modified to close the gap (CG-16 forbids recreating it). |
