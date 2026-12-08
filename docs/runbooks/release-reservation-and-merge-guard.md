# Release reservation lock and auto-merge guard

Companion to the rule 236 signed-release flow (runbook section 6g). Two incidents motivated it:
a docs/rules PR merged onto the base while a signed target was not yet deployed (the release
guard, `scripts/lib/release-approval.sh` section 9, then denied the release: only approval
records and `docs/**/*.md` may follow the approved commit), and a PR merged while one required
check (NSF-9) was still pending.

## Reservation lock — `scripts/ops/release-reservation.sh`

State is kept outside the repository (`$DMS_RESERVATION_DIR`, default
`~/.local/state/daengtisiams/release-reservations/`; one file per id plus an append-only
`reservations.log`).

    release-reservation.sh reserve --release-id ID --target-sha FULL_SHA --not-after APPROVAL_NOT_AFTER
    release-reservation.sh status                                          # flags EXPIRED reservations
    release-reservation.sh check-merge --pr N                              # or --paths-from-ref REF / --paths-file F
    release-reservation.sh release --release-id ID --deploy-id YYYYMMDD-HHMMSS   # deploy verified and closed
    release-reservation.sh release --release-id ID --cancel --reason TEXT        # abandoned / expired

`--not-after` is the approval's `not_after` (canonical UTC, future, at most 72 h ahead). An expired
reservation is flagged by `status` and still blocks `check-merge` until it is released or cancelled.
`reserve`/`release` take the same `flock` as `auto-merge-guard.sh --execute`. For `--pr`, a truncated
`gh` file list (more than 100 files: `changedFiles` != listed files) refuses while a reservation is active.

Optional central reservation (off by default): `DMS_RESERVATION_CENTRAL_REMOTE=origin` also pushes
`refs/release-reservations/<id>` (pointing at the target SHA) and makes `status`/`check-merge` read the
union of local and central reservations, so a reservation taken on one machine blocks merges guarded
from another; an unreadable remote refuses. Local files stay a cache holding `not_after`.
Turning it on is an owner decision (it writes a ref to the public repository).

While a reservation is active, `check-merge` exits 1 for any change set containing a path
outside the release guard's allowlist (`deploy/release-approvals/<id>.approval[.sig]`, `docs/**/*.md`).
Docs-only PRs stay mergeable. The allowlist is duplicated from the guard on purpose (the guard is
host-installed); a Pest test (`ReleaseReservationMergeGuardTest`) asserts both agree.

## Central host backend (OD-MG-CENTRAL-HOST-1) — optional, OFF by default

`DMS_RESERVATION_CENTRAL_HOST=<ssh destination of the rule-235 deploy operator key>`
makes `release-reservation.sh` also hold the reservation on the production host,
through three new entrypoint actions that run `scripts/ops/host-reservation.sh` as root:

| Request (exact words) | Effect |
|---|---|
| `reservation-status` | read-only: `RESERVATION_STORE=OK`, one `RESERVATION …` line per reservation, `ACTIVE_RESERVATIONS=N` |
| `reservation-reserve --release-id <id> --target-sha <40-hex> --base-sha <40-hex> --not-after <YYYYmmdd-HHMMSS UTC>` | acquire (at most one active reservation; ≤72h) |
| `reservation-release --release-id <id> --deploy-id <YYYYmmdd-HHMMSS>` / `--cancel-code <superseded\|aborted\|expired\|install-verification\|other> --reason-commit <64-hex>` | release / cancel (creator key only) |

- The gateway appends `--creator <sha256 of the authenticating public key>` from
  `SSH_USER_AUTH` (requires `ExposeAuthInfo yes` for the operator account); the
  caller cannot supply it. The operator account holds ONE key, so the creator
  identifies that key, not a person.
- Store: root 0700 directory, one file per active reservation, `released/`
  history, append-only `audit.log`; writers hold `flock -x`, status `flock -s`.
- An expired reservation stays active and blocks until released or cancelled.
- Fail closed: missing/foreign/group-writable store, an unexpected entry or a
  record that does not parse exactly → `RESERVATION_STORE=INCONSISTENT|UNAVAILABLE`,
  exit 3, nothing written. On the client, an unreachable host, a non-zero exit or
  any status line outside the documented format → REFUSE (check-merge exit 1).
- `reserve` needs `--base-sha` when the host backend is on. A cancel sends only
  a fixed code (`--reason-code`, default `other`) and a SALTED commitment
  `sha256("dms-reason-v1:" salt ":" reason)` with a fresh 256-bit random salt.
  The text and the salt are written only to the workstation's own
  `reservations.log` (`CANCEL <id> reason_commit=… reason_salt=… reason=…`), so the
  host record cannot be confirmed by guessing short reasons (68p2 N-2), yet the
  owner of the workstation log can still prove which text it was. With the backend OFF,
  `--base-sha` and `--reason-code` are unknown arguments, exactly as before.
- Only the key that created a host reservation may release or cancel it (exit 6
  otherwise). The host script accepts a reserve or creator release ONLY with the
  provenance marker the dispatcher sets (`DMS_RESERVATION_VIA=operator-channel`
  in its `env -i` environment); any other write is refused (exit 2). The marker
  stops an administrator writing a creator-attributed line by mistake; it is not
  a cryptographic guard against a deliberate root/sudo forgery (residual R2,
  corroborate with the host's sudo log).
- **Break-glass** for a lost key (68p2 N-1): the administrator, with their own
  sudo, runs
  `sudo bash /var/www/<app>/scripts/ops/host-reservation.sh release --release-id <id> (--deploy-id <stamp> | --cancel-code <code>) --break-glass`.
  Omit `--reason-commit` (stored as `reason_commit=none`) and keep the reason in
  your own record: never hash a reason yourself — an unsalted digest is exactly
  what 68p2 N-2 removed.
  It takes NO `--creator`, requires a named non-root `SUDO_USER`, and is audited
  as `event=<RELEASE|CANCEL>_BREAK_GLASS … by=admin:<account> record_creator=<fp> break_glass=1`
  (also `released_by=admin:<account>` in `released/`). It can never be sent
  through the channel: the gateway, the dispatcher and the sudoers rule all
  refuse the word. Corroborate with the host's sudo log.
- The gateway reads the `SSH_USER_AUTH` file once: the path is lstat-ed, the
  file opened, and every property (inode, type, owner, mode, size) and the
  content are taken from the open descriptor; a path swapped in between is
  refused (68p2 N-3).
- A crash between the temp write and the rename leaves `.tmp-<id>` in the store,
  which then reports INCONSISTENT (fail closed). Recovery (administrator, root):
  inspect it, then `rm -- /var/lib/daengtisiams-release/reservations/.tmp-<id>`.
- Unset the variable to return to the local-only reservation. The backend is
  useful only after the host install described in the OD-MG-CENTRAL-HOST-1
  production change contract (separately approved).

## Auto-merge guard — `scripts/ops/auto-merge-guard.sh`

    auto-merge-guard.sh --pr N --head-sha FULL_SHA [--execute]

Prints one verdict line. GO requires: base branch is the canonical base, PR head equals the SHA,
mergeStateStatus CLEAN, every REQUIRED check present and passed (CICD-CTRL Gate Classifier, NSF-R012
Quality Gate, NSF-R011 Critical Test Gate — one runner variant —, Phase 3 Android Clinic App Gate,
NSF-9 Release Safety & Automated Smoke Gate, NSF-10 Release Evidence Gate; an ABSENT required check
refuses), every other check terminal and success (or a by-design skip: NSF-R011 Full Suite Gate,
CICD-CTRL Selective Module Gate, the inactive Critical Test Gate variant), and `check-merge` passing.

Without `--execute` it prints `gh pr merge N --squash --match-head-commit SHA`. With `--execute` the
whole sequence runs under an exclusive `flock` on the reservation dir; head and base tip are re-read
immediately before merging (refuse if either moved), the merge is pinned with `--match-head-commit`,
and afterwards the merge commit's first parent must equal the validated base — GitHub cannot pin the
base in `gh pr merge`, so a mismatch prints `POST-MERGE ALERT` and exits 3.

## Not an enforcement boundary

Both scripts are voluntary: the web UI, a bare `gh pr merge`, or another machine bypass them. Docs-only
merges during a reservation are safe for rule 236: the required CI run is matched by `head_sha` of the
approved commit (`scripts/lib/release-approval.sh`, mode `runs`), and a later merge commit has a
different SHA, so it cannot become the "newest" run of the approved SHA.

## Known residuals

- **L3 (workflow pin is not an impersonation barrier from inside the workflow).** The guard accepts a
  required check only when it comes from the pinned workflow name. A PR can edit that workflow file
  itself, so a PR-modified workflow can emit green checks under the pinned name. The pin stops a
  *different* workflow impersonating a check; it does not stop the pinned workflow being rewritten.
  The barriers for that are branch protection and review of changes to `.github/workflows/`.
- **L4 (accepted skips depend on classifier output the guard cannot read).** The guard accepts a
  skipped `CICD-CTRL Selective Module Gate` and `NSF-R011 Full Suite Gate` as by design, and a skipped
  `NSF-R011 Critical Test Gate` variant when the other passed. Whether a skip is legitimate depends on
  the classifier's output (`scripts/ci/resolve-gates.sh`), which the guard does not see. A wrongly
  classified PR would have a skip accepted that should have been a run.

## GD-1 (fixed): large gh JSON

`gh` JSON is passed to python on stdin only, never through an environment variable or argv, so a PR
with many files or a large merge commit cannot trigger `Argument list too long`.

## Proposal (NOT applied — owner decision): native enforcement

The repository is public, so branch protection and rulesets are available on the free plan. Base:
`feature/sprint-26-phase-26-8-stabilization-closure-go-watch-no-go-report` (currently unprotected, no rulesets).

Required checks = the job `name:` values above (one context each; the two Critical Test Gate
variants share one context). A job skipped by an `if:` reports SUCCESS to branch protection, so the
always-skipped variant does not block — but it also means a run in which BOTH variants skipped would
satisfy the context; the guard's "at least one variant passed" rule stays the only check of that.
Full Suite and Selective Module are deliberately NOT required (by-design skips).

`strict: true` (branch must be up to date) closes the stale-base gap natively but forces a CI re-run
after every base move (~90 min critical gate) and serialises merges; `strict: false` keeps current
throughput and relies on the guard's base re-read. Recommended: `strict: false` until merge volume
justifies the cost; revisit after the first incident.

Option A — classic branch protection:

    gh api -X PUT repos/makemesick91-code/new_lab_app/branches/feature%2Fsprint-26-phase-26-8-stabilization-closure-go-watch-no-go-report/protection \
      --input - <<'JSON'
    {"required_status_checks":{"strict":false,"checks":[
      {"context":"CICD-CTRL Gate Classifier","app_id":15368},
      {"context":"NSF-R012 Quality Gate","app_id":15368},
      {"context":"NSF-R011 Critical Test Gate","app_id":15368},
      {"context":"Phase 3 Android Clinic App Gate","app_id":15368},
      {"context":"NSF-9 Release Safety & Automated Smoke Gate","app_id":15368},
      {"context":"NSF-10 Release Evidence Gate","app_id":15368}]},
     "enforce_admins":false,"required_pull_request_reviews":null,"restrictions":null,
     "allow_force_pushes":false,"allow_deletions":false,"required_linear_history":true}
    JSON

(`app_id` 15368 = GitHub Actions; pins the context to Actions so another app cannot satisfy it.
`enforce_admins:false` keeps an owner break-glass; set true to remove it.)

Option B — repository ruleset (preferable: auditable, can be put in `evaluate` mode first):

    gh api -X POST repos/makemesick91-code/new_lab_app/rulesets --input - <<'JSON'
    {"name":"base-required-checks","target":"branch","enforcement":"evaluate",
     "conditions":{"ref_name":{"include":["refs/heads/feature/sprint-26-phase-26-8-stabilization-closure-go-watch-no-go-report"],"exclude":[]}},
     "rules":[{"type":"deletion"},{"type":"non_fast_forward"},
      {"type":"required_status_checks","parameters":{"strict_required_status_checks_policy":false,
       "required_status_checks":[
        {"context":"CICD-CTRL Gate Classifier","integration_id":15368},
        {"context":"NSF-R012 Quality Gate","integration_id":15368},
        {"context":"NSF-R011 Critical Test Gate","integration_id":15368},
        {"context":"Phase 3 Android Clinic App Gate","integration_id":15368},
        {"context":"NSF-9 Release Safety & Automated Smoke Gate","integration_id":15368},
        {"context":"NSF-10 Release Evidence Gate","integration_id":15368}]}}]}
    JSON

Flip `enforcement` to `active` after one observed PR. Neither option enforces the release reservation
(no native "freeze unless docs" rule on the free plan); that stays the guard plus process.
