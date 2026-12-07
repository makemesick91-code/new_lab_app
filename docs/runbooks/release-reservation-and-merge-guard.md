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

    release-reservation.sh reserve --release-id ID --target-sha FULL_SHA   # before approving the target
    release-reservation.sh status
    release-reservation.sh check-merge --pr N                              # or --paths-from-ref REF / --paths-file F
    release-reservation.sh release --release-id ID                         # after the deploy is verified and closed

While a reservation is active, `check-merge` exits 1 for any change set containing a path
outside the release guard's allowlist (`deploy/release-approvals/<id>.approval[.sig]`, `docs/**/*.md`).
Docs-only PRs stay mergeable. The allowlist is duplicated from the guard on purpose (the guard is
host-installed); a Pest test (`ReleaseReservationMergeGuardTest`) asserts both agree.

## Auto-merge guard — `scripts/ops/auto-merge-guard.sh`

    auto-merge-guard.sh --pr N --head-sha FULL_SHA [--execute]

Prints one verdict line. GO requires: PR head equals the SHA, mergeStateStatus CLEAN, every check
terminal and success (or a by-design skip: Full Suite Gate, Selective Module Gate, the inactive
Critical Test Gate runner variant while its twin passed), and `check-merge` passing. On GO it prints
`gh pr merge N --squash --match-head-commit SHA`; it runs it only with `--execute`.
Any pending, failed, cancelled or undocumented-skipped check refuses.
