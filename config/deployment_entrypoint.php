<?php

/**
 * DEPLOY-HARDEN-1 — Immutable Deployment Entrypoint & Self-Update Safety.
 *
 * Read-only registry declaring what a safe deployment ENTRYPOINT must enforce,
 * so App\Support\Deploy\DeploymentEntrypointScanner and
 * App\Services\Foundation\DeploymentEntrypointGovernanceService can validate the
 * bootstrap, the deploy script, the rollback script and the runner against it —
 * without mutating anything or running a single deployment command.
 *
 * THE INVARIANT
 *
 *     RUNNING_DEPLOY_PROGRAM != MUTABLE_REPOSITORY_FILE
 *
 * A deployment rewrites the working tree, including the deployment scripts
 * themselves. bash reads a script incrementally and keeps a byte offset into the
 * open file, so rewriting those bytes under a running interpreter is undefined
 * behaviour. Two production releases had to be rescued with a manual pre-pull.
 * The permanent fix is an immutable execution snapshot: once a deployment starts
 * executing its program, that program cannot change for the duration of the run.
 *
 * SAFETY
 *  - Every marker literal lives HERE, so the deploy/rollback/bootstrap scripts
 *    and the app code never carry the contract inline (ENT-9/ENT-10/ENT-11
 *    config-not-code convention).
 *  - The scanner only reads files and config. It never deploys, never rolls
 *    back, never takes a lock and never removes a snapshot.
 */
return [
    'sprint' => 'DEPLOY-HARDEN-1',

    // Master switch for the DEPLOY-HARDEN-1 governance surface.
    'enabled' => (bool) env('DEPLOYMENT_ENTRYPOINT_GOVERNANCE_ENABLED', true),

    // When true, warning-level findings are treated as failures by default in
    // the governance command (mirrors the ENT-10/ENT-11 configs).
    'strict' => (bool) env('DEPLOYMENT_ENTRYPOINT_GOVERNANCE_STRICT', false),

    // Entrypoint files the gate inspects. Missing any of these is a hard FAIL:
    // without the bootstrap there is no safe way to run a deployment at all.
    'entrypoint_files' => [
        'bootstrap' => 'scripts/deploy-immutable-exec.sh',
        'deploy_script' => 'scripts/deploy-vps.sh',
        'rollback_script' => 'scripts/rollback-vps.sh',
        'runner_script' => 'scripts/deploy-vps-runner.sh',
    ],

    // The trusted bootstrap contract. These markers prove the five properties
    // that make a deployment entrypoint safe: exclusive lock, pinned target,
    // immutable snapshot taken from a git OBJECT (never the working tree),
    // verified trust boundary, and guaranteed cleanup with a preserved exit
    // code.
    'bootstrap_expectations' => [
        'required_fail_fast_marker' => 'set -euo pipefail',

        // Exclusive, kernel-backed, auto-released-on-crash deployment lock.
        'required_lock_markers' => [
            'flock -n 9',
            'DEPLOY_LOCK_ACQUIRED',
        ],

        // The lock/snapshot root must be a trusted, non-runtime-writable path.
        // storage/ and bootstrap/cache are writable by the application runtime
        // user, so a lock or an execution payload living there could be replaced
        // by the very process the deploy constrains (or by the co-tenant).
        'required_trusted_root_markers' => [
            '/run/daengtisiams-deploy',
            '/var/lock/daengtisiams-deploy',
        ],

        // Exact-target pinning. A remote branch that moves after this point
        // belongs to a LATER deployment, never to the running one.
        'required_pin_markers' => [
            'DEPLOY_TARGET_PINNED',
            'rev-parse --verify',
        ],

        // The snapshot is exported from the commit object, so it can never be
        // poisoned by a dirty checkout and never changes afterwards.
        'required_snapshot_markers' => [
            'git archive',
            'DEPLOY_SNAPSHOT_CREATED',
            'DEPLOY_EXECUTION_SOURCE',
        ],

        // Trust boundary: root/deploy-owned, restricted mode, symlink-checked.
        'required_trust_markers' => [
            'DEPLOY_SNAPSHOT_TRUSTED',
            'assert_trusted',
            'is a symlink',
        ],

        // Cleanup must be trap-driven (so a crash still cleans up), guarded
        // (so `rm -rf` can only ever remove this run's own snapshot) and must
        // never rewrite the real exit code.
        'required_cleanup_markers' => [
            'trap cleanup EXIT',
            'purge_snapshot',
            'DEPLOY_SNAPSHOT_CLEANED',
        ],

        // Hash proof that the snapshot matched its source at capture time.
        'required_hash_markers' => [
            'SOURCE_DEPLOY_SCRIPT_SHA256',
            'SNAPSHOT_DEPLOY_SCRIPT_SHA256',
        ],

        // Unique per-run identity (timestamp alone can collide).
        'required_run_id_marker' => 'DEPLOY_RUN_ID',
    ],

    // Both mutating entrypoints (deploy and rollback) must hand over to the
    // bootstrap BEFORE they touch the repository, must refuse to run outside the
    // snapshot, must pin an exact target, and must verify HEAD landed on it.
    'mutating_entrypoints' => ['deploy_script', 'rollback_script'],

    'mutating_entrypoint_expectations' => [
        'required_fail_fast_marker' => 'set -euo pipefail',

        // Hands over to the trusted bootstrap when not already inside a snapshot.
        'required_handover_markers' => [
            'DMS_DEPLOY_SNAPSHOT_DIR',
            'deploy-immutable-exec.sh',
        ],

        // Fail closed: a tree without the bootstrap must abort rather than fall
        // back to the old self-modifying path, and a forged environment variable
        // must not be able to talk the script into running in-tree.
        'required_refusal_markers' => [
            'immutable deployment bootstrap missing',
            'not running from the immutable snapshot',
        ],

        // Exact-SHA target, never a moving branch tip resolved mid-run.
        'required_pin_marker' => 'DMS_DEPLOY_TARGET_SHA',

        // Fail-closed HEAD verification against the pinned target.
        'required_head_verification_markers' => [
            'git rev-parse --verify HEAD',
            'does not match the pinned',
        ],

        // A dirty tracked checkout must stop the run rather than silently
        // deploying something other than the pinned commit. Never resolved by
        // discarding work.
        'required_dirty_guard_marker' => 'git status --porcelain --untracked-files=no',

        // Post-mutation helpers must be invoked from the immutable snapshot.
        'required_snapshot_tool_marker' => 'DEPLOY_TOOLS_DIR',
    ],

    // Helper invocations that would re-read a script out of the working tree the
    // deployment has just rewritten. That is the same self-modification defect,
    // one indirection removed, so these literals must never reappear in the
    // deploy or rollback script — the snapshot copy must be used instead.
    // Case-insensitive substring scan.
    //
    // Deliberately limited to real invocations of the post-mutation security
    // helpers. The entrypoints' own paths are NOT listed here: both scripts
    // legitimately print `bash scripts/rollback-vps.sh ...` in their usage text,
    // and self-invocation is already prevented by the mandatory handover +
    // snapshot-refusal markers above.
    'forbidden_working_tree_invocations' => [
        'bash scripts/harden-secret-permissions.sh',
        'bash scripts/verify-runtime-isolation.sh',
    ],

    // The deployment closure: every script the deploy/rollback path executes
    // across the repository mutation must be carried inside the snapshot.
    'execution_closure' => [
        'snapshot_paths' => ['scripts', 'deploy'],
        'closure_members' => [
            'scripts/deploy-vps.sh',
            'scripts/rollback-vps.sh',
            'scripts/harden-secret-permissions.sh',
            'scripts/verify-runtime-isolation.sh',
            // SECURITY-F8-PRIVATE-STORAGE-PATHS-1: sourced by the deploy and the
            // verifier to merge the target release's private paths.
            'scripts/lib/private-paths.sh',
            'deploy/runtime-identity.conf',
            // DMS-POST-MIGRATION-DEV-INFRA-ALIGNMENT-1: the on-host production
            // preflight and the host authority it reads, both taken from the
            // snapshot (never the mutable tree) before the first mutation.
            'scripts/lib/production-host-preflight.sh',
            'deploy/production-host.conf',
            // DMS-DEPLOY-PRIVSEP-HARDENING-1 (rule 233): privilege separation —
            // run-as-runtime helpers, drift repair and gates — sourced by both
            // scripts from the snapshot before the first mutation.
            'scripts/lib/runtime-privsep.sh',
            // DMS-DEPLOY-PRIVSEP-PHASE-2 (rule 235): the build identity's
            // hand-over, sandboxed run and claim for composer and npm.
            'scripts/lib/build-privsep.sh',
            // DMS-SPN4-READY-PILOT-1 R6-B4: the migrator switch, its preflight,
            // the migrate step and the rollback guard, sourced by both scripts.
            'scripts/lib/r6-migrate.sh',
            // OD-ENVECHO-2: the application-parser check of the environment
            // file, sourced by both scripts before their first artisan run.
            'scripts/lib/env-parse-check.sh',
        ],
        // The live runtime identity authority is overlaid onto the snapshot
        // after the export: rolling the CODE back must never roll the RUNTIME
        // IDENTITY back onto the shared co-tenant account (INFRA-SEC-RUNTIME-1).
        'required_overlay_marker' => 'deploy/runtime-identity.conf',
    ],

    // The operator interface must stay a single canonical command, and starting
    // it must never be mistaken for a finished deployment.
    //
    // DMS-DEV-INFRA-REMEDIATION-2 (B-R1): the completion criterion moved from
    // "exit=0 and DEPLOY OK" to the run's own six-fact evidence — `verify
    // <deploy-id>` reporting DEPLOY RUNNER OK. exit=0 and DEPLOY OK are still
    // necessary but no longer sufficient (a copied status file has both), so
    // the runner must name the stronger criterion, not the old one.
    'runner_expectations' => [
        'required_markers' => [
            'deploy-runner: started detached',
            'deployment is NOT complete; do NOT treat as GO until',
            'reports DEPLOY RUNNER OK',
        ],
        'canonical_command' => 'bash scripts/deploy-vps-runner.sh start --release-id <release-id> --approved-sha <approved-sha>',
    ],

    // DMS-RME-REVISION-PROGRAM-8D-APPROVED-SHA-GUARD-1 (rule 229) — exact
    // approved release SHA. A deploy is bound to the commit a merged release
    // approval record approves, verified from git objects by the runner before
    // it launches anything and by the bootstrap inside the lock before the
    // snapshot; the branch tip is never substituted. Each list is a set of
    // literals that must stay in the named file; `forbidden_markers` must never
    // reappear. DeploymentEntrypointScanner::approvalGuardPosture() enforces it.
    'approval_guard_expectations' => [
        'files' => [
            'guard_library' => [
                'path' => 'scripts/lib/release-approval.sh',
                'required_markers' => [
                    'dms_release_approval_verify',
                    'deploy/release-approvals',
                    'merge-base --is-ancestor',
                    'DMS_APPROVAL_TARGET_TREE',
                    'DMS_APPROVAL_NOT_AFTER',
                    'only release approval records and documentation follow it',
                    'no substitution',
                    'DEPLOYMENT=DENIED',
                    'RELEASE APPROVAL: GO',
                    // Independent review (8D PR2): private fetch ref, fail-closed
                    // listing, regular files only, GitHub-only origin.
                    'refs/dms-release-approval/',
                    'could not list the changes',
                    'dms_release_approval_regular_file',
                    'is not a GitHub URL',
                    // Rule 231 (DMS-RELEASE-GUARD-TRUST-HARDENING-1): signed
                    // approvals verified against a host trust anchor outside the
                    // repository, bound to the host key, spent by one deploy.
                    'DMS_RELEASE_APPROVAL_CONTRACT=2',
                    'ssh-keygen -Y verify',
                    'dms-release-approval',
                    'an unsigned record is not an approval',
                    'DMS_APPROVAL_HOST_KEY_SHA256',
                    'dms_trusted_file "release trust anchor"',
                    'dms_release_approval_spent "$authority" "$app_dir" "$deploy_uid" "$release_id"',
                    // DMS-RELEASE-APPROVAL-DIRECT-1: contract 3 — a stored,
                    // owner-signed approval decides alone (no fallback), its
                    // approval id is spent once, and the host checks the
                    // required CI of the exact commit itself.
                    'DMS_RELEASE_APPROVAL_DIRECT_CONTRACT=3',
                    'dms_release_approval_direct_select',
                    'dms_release_approval_parse_direct',
                    'dms_release_approval_ci_verify "$prod_repo" "$approved_sha" "$branch"',
                    'no fallback to another contract',
                    'spent/approval-',
                    // CI-CD-PR-ONLY-POLICY-1 phase B: the required CI accepts the
                    // events the authority lists (push, workflow_dispatch) on the
                    // exact commit only, and never a CI-PERF-04 evaluation run.
                    'dms_release_approval_ci_events "$declared_events"',
                    'r.get("event") in accepted',
                    'r.get("head_sha") == sha',
                    'an evaluation run is never release evidence (rule 212)',
                    'declares no evaluation step (DMS_PRODUCTION_CI_EVALUATION_STEP)',
                ],
            ],
            'trusted_path_library' => [
                'path' => 'scripts/lib/trusted-path.sh',
                'required_markers' => [
                    'dms_trusted_dir',
                    'dms_trusted_ancestors',
                    'dms_trusted_entry',
                    'lies inside the application checkout',
                    'readlink -m',
                ],
            ],
            'bootstrap' => [
                'path' => 'scripts/deploy-immutable-exec.sh',
                'required_markers' => [
                    'dms_release_approval_verify',
                    '--approved-sha',
                    'DEPLOY_APPROVED_SHA=',
                    '--target-sha is not accepted for a deploy',
                    '--snapshot-ref is not accepted for a deploy',
                    'runs only its own program',
                    'only deploy/runtime-identity.conf may be overlaid',
                    'DMS_DEPLOY_APPROVED_SHA',
                    // Rule 231: one lock for deploy and rollback, the pre-231
                    // role locks held too, recovery of interrupted runs.
                    'LOCK_FILE="${LOCK_DIR}/release.lock"',
                    'exec 8>"${LOCK_DIR}/deploy.lock"',
                    'exec 7>"${LOCK_DIR}/rollback.lock"',
                    'DEPLOY_APPROVAL_SIGNER=',
                    'DEPLOY_STALE_SNAPSHOT_RECONCILED',
                    'stale git lock',
                    'dms_release_approval_record_spent',
                    // DMS-RELEASE-APPROVAL-DIRECT-1: a contract-3 run names its
                    // stored approval in the log and spends its approval id.
                    'DEPLOY_APPROVAL_ID=',
                    'DEPLOY_APPROVAL_CI_RUN_ID=',
                    '"${DMS_RELEASE_APPROVAL_ID:-}" "${DMS_RELEASE_APPROVAL_RECORD_SHA256:-}"',
                ],
                'forbidden_markers' => [
                    'LOCK_FILE="${LOCK_DIR}/${ROLE}.lock"',
                ],
            ],
            'deploy_script' => [
                'path' => 'scripts/deploy-vps.sh',
                'required_markers' => [
                    '--approved-sha "$APPROVED_SHA"',
                    'DMS_DEPLOY_APPROVED_SHA',
                    'DEPLOYMENT=DENIED',
                    'not running under the deploy lock',
                    "is not this run's trusted snapshot",
                    '"${DEPLOY_LOCK_ROOT}/release.lock"',
                ],
            ],
            'runner_script' => [
                'path' => 'scripts/deploy-vps-runner.sh',
                'required_markers' => [
                    'approve_or_deny',
                    'dms_release_approval_verify',
                    'approved_sha=',
                    'DEPLOY_SCRIPT="${RUNNER_DIR}/deploy-vps.sh"',
                    // Rule 231: trusted evidence directory from the authority,
                    // exclusive run claims, signer and host key recorded.
                    'DMS_PRODUCTION_DEPLOY_EVIDENCE_DIR',
                    'dms_trusted_dir_prepare',
                    'claim_run_id',
                    'set -C',
                    'approval_signer_key=',
                    'host_key_sha256=',
                    'launcher_pid=',
                    'launcher_start=',
                    // DMS-RELEASE-APPROVAL-DIRECT-1: the record names the
                    // approval contract and, for contract 3, the stored approval.
                    'approval_contract=',
                    'approval_record_sha256=',
                    'approval_store_path=',
                    'approval_ci_run_id=',
                ],
                // The deploy program is never taken from the environment again,
                // and evidence never again lives in the runtime-writable tree.
                'forbidden_markers' => [
                    '${DEPLOY_SCRIPT:-',
                    'RUN_DIR="storage/logs/deploy-runner"',
                ],
            ],
            'runner_evidence' => [
                'path' => 'scripts/lib/deploy-runner-evidence.sh',
                'required_markers' => [
                    'DMS_RUNNER_EVIDENCE_CONTRACT=4',
                    'dms_runner_assert_approval_log',
                    'dms_runner_assert_approval_blob',
                    'dms_runner_assert_trusted_run',
                    'dms_runner_assert_signature_blob',
                    'INTERRUPTED',
                    // DMS-RELEASE-APPROVAL-DIRECT-1: a contract-3 run is proven
                    // by its log and by re-hashing the stored approval.
                    'dms_runner_assert_direct_log',
                    'dms_runner_assert_direct_store',
                ],
            ],
            'release_wrapper' => [
                'path' => 'scripts/sprint-release.sh',
                'required_markers' => [
                    '--approved-sha "${APPROVED_SHA}"',
                    'git tag -a "${TAG}" "${APPROVED_SHA}"',
                    'APPROVED_GO_TAG',
                ],
                'forbidden_markers' => [
                    'GO tag \'${TAG}\' at HEAD',
                ],
            ],
            'rollback_script' => [
                'path' => 'scripts/rollback-vps.sh',
                'required_markers' => [
                    'merge-base --is-ancestor "$ROLLBACK_TARGET_SHA"',
                    'not running under the rollback lock',
                    '"${ROLLBACK_LOCK_ROOT}/release.lock"',
                    'is ambiguous',
                    'is an abbreviated commit id',
                    'refs/tags/${TARGET_REF}^{commit}',
                ],
                'forbidden_markers' => [
                    'git fetch --tags --prune origin',
                ],
            ],
        ],
        // The host authority must declare the facts the guard checks.
        'authority_file' => 'deploy/production-host.conf',
        'required_authority_keys' => [
            'DMS_PRODUCTION_REPOSITORY',
            'DMS_PRODUCTION_DEPLOY_BRANCH',
            'DMS_PRODUCTION_RELEASE_APPROVERS',
            'DMS_PRODUCTION_HOST_KEY_SHA256',
            'DMS_PRODUCTION_HOST_KEY_FILE',
            'DMS_PRODUCTION_RELEASE_TRUST_ANCHOR',
            'DMS_PRODUCTION_DEPLOY_EVIDENCE_DIR',
            // DMS-RELEASE-APPROVAL-DIRECT-1 (contract 3).
            'DMS_PRODUCTION_RELEASE_APPROVAL_CONTRACTS',
            'DMS_PRODUCTION_RELEASE_APPROVAL_STORE',
            'DMS_PRODUCTION_CI_WORKFLOW',
            'DMS_PRODUCTION_CI_REQUIRED_JOBS',
            'DMS_PRODUCTION_CI_REQUIRED_STEP',
            'DMS_PRODUCTION_CI_FORBIDDEN_STEP',
            // CI-CD-PR-ONLY-POLICY-1 phase B (rule 236 §2.3).
            'DMS_PRODUCTION_CI_EVENTS',
            'DMS_PRODUCTION_CI_EVALUATION_STEP',
        ],
        // Rule 231: these facts are fixed for production. The trust anchor and the
        // evidence directory live outside the checkout and outside anything the
        // runtime user owns; the guard re-checks ownership and modes at run time.
        'pinned_authority_values' => [
            'DMS_PRODUCTION_HOST_KEY_FILE' => '/etc/ssh/ssh_host_ed25519_key.pub',
            'DMS_PRODUCTION_RELEASE_TRUST_ANCHOR' => '/etc/daengtisiams/release-approvers.allowed_signers',
            'DMS_PRODUCTION_DEPLOY_EVIDENCE_DIR' => '/var/lib/daengtisiams-deploy/runner',
            // DMS-RELEASE-APPROVAL-DIRECT-1: root's approval store, beside the evidence.
            'DMS_PRODUCTION_RELEASE_APPROVAL_STORE' => '/var/lib/daengtisiams-deploy/approvals',
            'DMS_PRODUCTION_CI_WORKFLOW' => '.github/workflows/foundation-evidence-gates.yml',
            // CI-CD-PR-ONLY-POLICY-1 phase B: which runs count, and the step only a
            // CI-PERF-04 evaluation run takes (it must never count).
            'DMS_PRODUCTION_CI_EVENTS' => 'push workflow_dispatch',
            'DMS_PRODUCTION_CI_EVALUATION_STEP' => 'NSF-R011 Critical Test Gate:Start resource sampler (CI-PERF-04 evaluation)',
        ],
        // deploy-vps.sh pins its branch as a literal; it must be the authority's.
        'deploy_branch_assignment_prefix' => 'BRANCH="',
    ],

    // Manual pre-pull must not be a permanent prerequisite: the entrypoint has
    // to bring a stale production checkout to the pinned target by itself.
    'stale_checkout_expectations' => [
        'required_marker' => 'git merge --ff-only',
    ],

    // Release-evidence artifact (auditability; kept optional so a missing file
    // can never fail the NSF-10 gate on its own).
    'evidence' => [
        'artifact' => 'deployment-entrypoint-check.json',
        'optional_in_profiles' => ['ci', 'vps'],
    ],

    // Release-safety pre-deploy gate (config/release_safety.php) must include
    // this command name (base name, options ignored).
    'required_pre_deploy_gate_command' => 'foundation:deployment-entrypoint-check',
];
