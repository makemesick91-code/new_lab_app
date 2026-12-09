---
paths:
  - "scripts/*.sh"
  - "deploy/**"
  - "config/deployment_*.php"
  - "config/release_*.php"
  - "config/backup_*.php"
  - "config/filesystems.php"
  - "config/runtime_portability.php"
  - "app/Support/Deploy/**"
  - "app/Support/Backup/**"
  - "app/Support/Storage/**"
  - "app/Services/Auth/**"
  - "tests/Feature/Deploy/**"
  - "tests/Feature/Storage/**"
---

# Deployment, runtime identity & infrastructure security — domain rules

Loaded automatically when you open a file under the paths above. Global rules CG-01…CG-24 live in `CLAUDE.md` and are
not repeated here. Authority: owner decisions > canonical `.cursor/rules/` > this file > archive; code is evidence of
current behaviour. A mismatch is implementation drift: report it.

## Invariants

### Deploy entrypoint and order

- **AIR-DEP-01** `scripts/deploy-vps-runner.sh` detaches the deploy (`setsid` + `nohup`) and records `exit=<code>` in
  its status file; completion is `exit=0` **and** `DEPLOY OK: <stamp>` in the log. "Launcher accepted" and a dropped
  `follow` pipe prove nothing either way. `.github/workflows/deploy-vps.yml` (pipes `deploy-vps.sh` over SSH stdin) is
  superseded and must not be used; no CI job may call a deploy or rollback script. Source:
  `.cursor/rules/92-immutable-deployment-entrypoint.mdc`, `.cursor/rules/91-dedicated-self-hosted-ci-runner.mdc`, archive
  `DEPLOY-HARDEN-1`, `POST-ENT`, `LEGACY-RME-PROGRAM-CLOSURE-1`.
- **AIR-DEP-02** `RUNNING_DEPLOY_PROGRAM != MUTABLE_REPOSITORY_FILE`. `deploy-vps.sh` hands off to
  `scripts/deploy-immutable-exec.sh` before any mutation: `flock` on `/run/daengtisiams-deploy/release.lock` — ONE lock
  for deploy and rollback, plus the pre-231 `deploy.lock`/`rollback.lock` (rule 231; fallback root
  `/var/lock/daengtisiams-deploy` only on a host without a writable `/run`), a second attempt exits `75` before backup, then `git archive <TARGET_SHA> -- scripts
  deploy` into a 0700 root-owned snapshot with the live `deploy/runtime-identity.conf` overlaid. Lock and snapshot
  never live under `storage/` or `bootstrap/cache`. Source: `92-immutable-deployment-entrypoint.mdc`.
- **AIR-DEP-03** After the checkout every helper runs from the snapshot as `bash "${DEPLOY_TOOLS_DIR}/scripts/…"`; a new
  post-checkout helper must be added to `execution_closure.closure_members` in `config/deployment_entrypoint.php`. Never
  `source` or `bash` a working-tree script after the mutation. Source: `92-immutable-deployment-entrypoint.mdc` (rule 4).
- **AIR-DEP-04** Pin the target before mutating: `git merge --ff-only "$TARGET_SHA"`, never `git pull`; assert
  `HEAD == TARGET_SHA` after the checkout and again before `DEPLOY OK`. A dirty tracked tree fails closed (never
  `git reset --hard`); never delete a lock file to unstick a deploy; a manual pre-pull must never become a
  prerequisite again (NO-GO); only merged authority is deployed. Source: `92-immutable-deployment-entrypoint.mdc`.
- **AIR-DEP-05** Keep the order in `scripts/deploy-vps.sh`: secret hardening before the environment file is sourced →
  private DB dump → fast-forward → `migrate --force` → `foundation:backup-verify` → `route:clear` + `config:clear`
  before the route-dependent governance gates (ENT-8 order) → gates → cache rebuild as the runtime user →
  `deploy:auth-landing-smoke --strict` → secret re-verify → `verify-runtime-isolation.sh --require-host` → `DEPLOY OK`.
  A backup failure aborts before migration. Source: `.cursor/rules/60-deployment-rollback-automation.mdc`,
  `.cursor/rules/59-cicd-enterprise-gate.mdc`, `.cursor/rules/82-login-redirect-runtime-permissions.mdc`.
- **AIR-DEP-06** Never add `migrate:fresh`, `migrate:reset`, `migrate:rollback`, `db:wipe`, `schema:drop`,
  `DROP DATABASE` or `TRUNCATE` to a deploy, rollback, backup or CI script. Destructive patterns and required markers
  live in `config/deployment_rollback.php`, `config/cicd_enterprise_gate.php` and `config/deployment_entrypoint.php`,
  never inline in a script or scanner. Source: `60-…`, `59-…`.
- **AIR-DEP-07** `DeploymentRollbackScanner` substring-matches required markers over the whole script, so editing a
  marked line means changing config, both scripts and tests together (a parameterised `chown` once dropped the literal
  and failed CI). The `harden-secret-permissions.sh` and `verify-runtime-isolation.sh` calls are required in both the
  deploy and rollback contracts; removing either fails `foundation:deployment-rollback-check`. Source:
  `.cursor/rules/100-production-secret-file-permission-hardening.mdc`, `.cursor/rules/92-dedicated-runtime-identity-co-tenant-isolation.mdc`,
  archive `FIX-LOGIN-REDIRECT-RUNTIME-PERMISSIONS`.
- **AIR-DEP-08** `scripts/rollback-vps.sh <tag|commit>` resolves the ref to one exact SHA before mutating (locally
  first; only an unknown tag is fetched, alone, into a private ref; a hex-like name that is also a ref is refused as
  ambiguous; never `--tags --prune` — rule 231), takes the shared `release.lock` (never alongside a deploy), builds its snapshot from the CURRENT code (so modern gates run against an older target), dumps the
  database before the checkout, and re-asserts secret and isolation invariants. Rollback never restores data: that is
  the separate, explicit `scripts/restore_postgres.sh`. Source: `60-…`, `92-immutable-deployment-entrypoint.mdc` (rule 20).

### Runtime identity and filesystem

- **AIR-DEP-09** The runtime identity is `daengtisiams`, read only from `deploy/runtime-identity.conf`; resolution fails
  closed and never falls back to the first `user =` in a pool directory, the process table or `www-data`.
  `DMS_FORBIDDEN_RUNTIME_USERS` always includes `root` and `www-data`, and `www-data` is never added to the
  `daengtisiams` group. Source: `92-dedicated-runtime-identity-co-tenant-isolation.mdc`.
- **AIR-DEP-10** The PHP-FPM pool is `[daengtisiams]` on `/run/php/php8.3-fpm-daengtisiams.sock` (`deploy/php-fpm/daengtisiams.conf`),
  never the default `[www]`. nginx stays `www-data` and only *connects* to the socket — never fix a symptom by giving
  `www-data` read access to secrets. The tracked queue-worker and background units declare `User=daengtisiams`.
  Source: `92-dedicated-runtime-identity-co-tenant-isolation.mdc`.
- **AIR-DEP-11** The runtime writes only `storage/` and `bootstrap/cache/`; source, scripts and `vendor/` stay
  root-owned and never `chown -R` the checkout. Directories `2775` (setgid), files `0664`, never `0777`. Every artisan
  command runs as the runtime user (rule 233, AIR-DEP-39), and the CACHE/SESSION/VIEW CACHE/LOG/BOOTSTRAP CACHE
  writable gates fail the deploy. Source: `82-…`, `92-dedicated-…`.
- **AIR-DEP-12** `scripts/provision-runtime-identity.sh` is idempotent and dry-run by default, validates `php-fpm -t`
  and `nginx -t` before any reload, and runs no database command. Its `--rollback` to the shared runtime is incident
  recovery that leaves INFRA-SEC-RUNTIME-1 WATCH/NO-GO. `verify-runtime-isolation.sh` runs with `--require-host` in
  production; `--skip-os-account` is test-only and rejected alongside it. Source: `92-dedicated-…` (rules 19, 23–24).

### Secrets, dumps, backup and restore

- **AIR-DEP-13** The environment file is `root:daengtisiams 0640` — not `0600`, because `config:cache` runs as the
  runtime user and phpdotenv's `safeLoad()` swallows a permission error, silently producing an empty application key
  and database credentials. Other bits always zero; secret-bearing backup copies `0600`; a symlinked secret fails
  closed; prove access with `stat`/`namei`/`test -r`, never by printing contents; never recursive `chmod`. `sed -i`
  recreates the file as `root:root`, so re-assert after any edit. Source: `100-production-secret-file-permission-hardening.mdc`.
- **AIR-DEP-14** Create every database dump through `scripts/lib/private-db-dump.sh` (`dms_write_private_dump`): umask
  077 in a subshell, `.partial` with `noclobber`, atomic rename, published `0600`. The runtime-side `dms_privsep_normalize_modes` then
  normalizes dumps to `0640` and directories to `2750` (runtime user and group): never "fix" that to `0600`, and never
  widen past `0640`. Backup
  directories are `2750` via `dms_prepare_private_backup_dir` (a default ACL is refused); the storage-wide normalization
  prunes `storage/app/backups`; the password reaches `pg_dump` only as `PGPASSWORD`. Tests observe the mode **at
  creation**. (supersedes INFRA-SEC-ENV-1 "chmod the dump immediately after `pg_dump`") Source:
  `.cursor/rules/176-private-database-dump-creation.mdc`.
- **AIR-DEP-15** `scripts/backup-vps.sh` runs `pg_dump` → `foundation:backup-verify` → prune by
  `BACKUP_DR_RETENTION_DAYS` while keeping `min_retained_backups` (`config/backup_dr.php`). It is scheduled by
  `deploy/systemd/daengtisiams-db-backup.{service,timer}` (`OnCalendar=*-*-* 18:30:00 UTC` = 02:30 WITA, as
  verified on Biznet 2026-11-04; `Persistent=true`, `User=daengtisiams`), never through Laravel's scheduler:
  production has no `schedule:run` invoker, so a scheduled task silently never fires. Source:
  `.cursor/rules/61-backup-disaster-recovery-automation.mdc`, archive `FIX-SUNU-GO-LIVE-BLOCKERS-1`.
- **AIR-DEP-16** `restore_postgres.sh` and `restore-rehearsal.sh` restore as the `postgres` superuser, dump on stdin,
  `ON_ERROR_STOP=1`, one transaction, checked `PIPESTATUS`; never grant the app role superuser. `restore_postgres.sh`
  refuses the production DB without `--force-production` and a typed confirmation (`--yes` only by owner
  decision); both need a trusted digest (AIR-DEP-40). The rehearsal uses `<db>_dr_rehearsal_<stamp>`, aborts on
  the production name, drops only it. Drills replay only in a disposable VM (rule 250); absent drill evidence =
  WATCH. Source: `61-…`, archive `FIX-SUNU-GO-LIVE-BLOCKERS-1`, `.cursor/rules/125-final-pre-full-suite-readiness-gate.mdc` (§6).

### Upload limits and request budget

- **AIR-DEP-17** The application is the size authority (`legacy_mass_upload.package.max_bytes`, 500 MiB); infra sits
  just above it. Pool `php_admin_value`: `upload_max_filesize 500M`, `post_max_size 512M`, `max_input_time 900`,
  `memory_limit 256M`; `max_execution_time` stays 30 pool-wide. nginx `client_max_body_size 512m`
  (`deploy/nginx/upload-body-size.conf`) equals `post_max_size`, so nginx is the outer bound (a PHP-level refusal drops
  the CSRF token and shows 419). Never `0` or `-1`. A 413 is infrastructure — name the layer, and never raise nginx
  alone. Source: archive `BUGFIX-MASS-UPLOAD-REQUEST-ENTITY-TOO-LARGE-1`.
- **AIR-DEP-18** The deploy installs neither the pool file nor the nginx include. Install the pool with the isolated
  `install -o root -g root -m 0644` step, `php-fpm8.3 -t`, reload; add the include to the DaengtisiaMS 443 server block
  only, `nginx -t`, reload. Verify with `nginx -T | grep client_max_body_size` and `php-fpm8.3 -tt`, never `php -i`
  (it reports the CLI SAPI and its own ini, not the FPM pool; on Hostinger the CLI PHP also belonged to the
  co-tenant). Source: archive `BUGFIX-MASS-UPLOAD-REQUEST-ENTITY-TOO-LARGE-1`,
  `.cursor/rules/130-raw-sql-driver-parity-and-gate-selection.mdc` (R3).
- **AIR-DEP-19** `set_time_limit()` replaces and restarts the limit, so it may only raise: read
  `ini_get('max_execution_time')` and return when it is `0` (unlimited — the CLI default) or already at least the
  budget, as `LegacyMassUploadController::grantIntakeExecutionBudget()` does. An unconditional call armed a 900-second
  kill timer on the whole Pest process. Source: archive `BUGFIX-MASS-UPLOAD-REQUEST-ENTITY-TOO-LARGE-1`.

### Storage

- **AIR-DEP-20** `App\Support\Storage\ClinicalEvidenceStorage` is the only storage authority for patient-linked
  binaries (disk `clinical_evidence`: private, `serve => false`, `throw => true`). Never write clinical evidence through
  `disk('public')`, `store(…,'public')`, `storeAs(…,'public')`, `storePublicly*` or `public_path()`; the scan in
  `tests/Feature/Storage/ClinicalEvidencePrivacyTest.php` covers `app/` and `database/`. Reads go through
  policy-gated controllers; print and PDF embed inline base64. Source:
  `.cursor/rules/121-clinical-evidence-private-storage.mdc`, `.cursor/rules/121-final-stabilization-residual-audit.mdc` (R5).
- **AIR-DEP-21** The `local` disk has `serve => true`, so private evidence never goes under `storage/app/private`.
  Every private disk (`clinical_evidence`, `legacy_rme_private`, `legacy_odontogram_private`,
  `legacy_mass_upload_private`) keeps `serve => false`, `visibility private`, `throw => true` and no `url`; a storage
  disk is a data authority with no silent fallback. The nginx `location ^~ /storage/ { deny all; }` is permanent.
  Source: `121-clinical-…`, `121-final-…` (R7), archive `LEGACY-RME-PDF-1B`.
- **AIR-DEP-22** `clinical-evidence:migrate-public` keeps object keys verbatim: `--apply` copies and verifies SHA-256,
  `--purge-source` re-verifies before deleting, each phase writes a manifest. The `object` disk stays off
  (`OBJECT_STORAGE_ENABLED=false`, `storage:object-readiness-check` → `disabled_ready`); cutover is its own sprint.
  Adding a `STORAGE-R*` rule means repinning every exact-list and `toHaveCount` pin. Source: archive
  `STORAGE-PUBLIC-CLINICAL-EVIDENCE-1`, `STORAGE-1`, `121-final-…` (R14).

### Auth landing, guards, evidence

- **AIR-DEP-23** Every auth completion path lands through `App\Services\Auth\PostAuthenticationRedirectService`;
  `url.intended` is honored only when internal, well-formed, route-resolvable and authorized against the target
  route's own `permission:`/`role:` middleware. Never fix a landing 403 by granting a dashboard permission; keep
  session regeneration. Source: `82-login-redirect-runtime-permissions.mdc`.
- **AIR-DEP-24** Interactive REPLs are refused twice: `App\Support\Deploy\ProductionShellCommandGuard` scans the
  scripts in `config/release_safety.php` `forbidden_production_commands.scanned_files` (`deploy:forbidden-command-check`
  runs in `scripts/sprint-release.sh` before anything ships), and `ForbiddenConsoleCommandGuard` refuses
  `blocked_console_commands` at `CommandStarting` except in explicitly allowed environments. A runbook line that names
  a forbidden command must carry the `-- never` marker (`ProductionShellCommandGuardTest`). Source: archive
  `PRODUCTION-ANDROID-RELEASE-APK-EVIDENCE-1`, `DOCTOR-PWA-GLOBAL-ROLLOUT-READINESS-1`,
  `REVISION-FRONT-OFFICE-BRANCH-CONTEXT-LOCK-1`.
- **AIR-DEP-25** A new release-evidence artifact needs two registrations: its profile in `config/release_evidence.php`
  and a capture entry in `App\Services\Foundation\ReleaseEvidenceService`, or it is permanently missing and holds the
  profile at WATCH. `release_evidence.forbidden_patterns` bans the environment-file literal, so never write it in rule
  text or a registered runbook. Evidence carries metadata only. Source: archive `DEPLOY-HARDEN-1`, `INFRA-SEC-ENV-1`, `60-…`.
- **AIR-DEP-26** The deploy never starts or enables the queue worker. The tracked unit's `--queue=` list must include
  every produced queue (ENT5-Q009), appended to preserve priority, with `StartLimitIntervalSec` under `[Unit]`
  (ENT5-Q010). Installed-unit drift is reported, never a deploy gate (a gate on it deadlocked deploys). Source:
  `.cursor/rules/133-dedicated-queue-producer-consumer-contract.mdc`, archive `POST-ENT`,
  `BUGFIX-LEGACY-ODONTOGRAM-QUEUE-CONSUMER-1`.
- **AIR-DEP-27** `runtime:stateless-readiness-check` and `deploy:portability-check` are read-only; `file` session or
  cache and `sync` queue are warnings on the single VPS, never errors; runtime writes stay inside
  `allowed_local_write_paths` (`config/runtime_portability.php`). Source: archive `STATELESS-1`.
- **AIR-DEP-28** Verify production over the canonical URL (CG-14). The NSF-9 loopback `/login` probe returns 404 because
  nginx's unknown-host default server answers the loopback (on Hostinger a co-tenant did too) — a known warning, not a
  regression. `systemctl reload nginx` is graceful, so re-verify after
  workers cycle; `grep -r` does not follow the symlinks in `sites-enabled`, so read `nginx -T` before filing a missing
  directive. Source: `121-clinical-…` (traps), `121-final-…` (R11).
- **AIR-DEP-29** Every private local disk and every dump or evidence-manifest directory is listed in
  `DMS_PRIVATE_PATHS`; deploy and rollback prune those trees from the 2775/0664 widening, and the deploy merges the
  target release's list after the fast-forward (union only, via `scripts/lib/private-paths.sh`), because it sources the
  live identity file first. A new private disk fails `RuntimeIdentityIsolationPrivatePathsTest` until listed. Source:
  `.cursor/rules/209-private-storage-paths-declared-and-never-widened.mdc`.
- **AIR-DEP-30** `bootstrap/cache` is a declared private path: `config:cache` writes the database password and the
  application key into `bootstrap/cache/config.php`, so the directory is as secret as the environment file. It is the
  only private path outside `storage/`, admitted by exact name in `scripts/lib/private-paths.sh`; the isolation gate
  fails when another account can read it. Source: `.cursor/rules/211-config-cache-private.mdc`.
- **AIR-DEP-31** Production is the Biznet host `DaengtisiaMS` (`139.190.106.38`); `deploy/production-host.conf` is
  the single authority and `docs/runbooks/production-host-identity.md` explains it. Reach it only through
  `daengtisiams-biznet-deploy` (AIR-DEP-40) or `daengtisiams-biznet-prod` (`dmsadmin`) after
  `scripts/production-target-check.sh` reports `PRODUCTION_TARGET=VERIFIED`. The Hostinger host `srv1730088`
  (`145.79.13.224`) and the alias `daengtisiams-vps` are frozen legacy: never a deploy, migrate, restart or write
  target. Never relax `StrictHostKeyChecking`, never seed a host key with `ssh-keyscan`, and no workflow opens a
  remote session (`forbidden_workflow_remote_access_markers`; the retired `deploy-vps.yml` fails closed). The deploy
  chain restarts only PHP-FPM and reloads only nginx; it never starts the queue worker or a timer. Historical sprint
  records keep their Hostinger names and are not rewritten. Source:
  `.cursor/rules/220-production-host-identity-biznet.mdc`.
- **AIR-DEP-32** `scripts/deploy-vps.sh` and `scripts/rollback-vps.sh` run `dms_production_host_preflight`
  (`scripts/lib/production-host-preflight.sh`, from the snapshot) before the secret file, the backup and the checkout:
  the host must match `deploy/production-host.conf` positively, never carry a frozen hostname or address, run as
  root, and have the whole toolchain (Node and npm included — `npm ci` runs after the checkout). Observed values are
  parameters (`id -u`, `hostname`, `hostname -I`); there is no environment override. The toolchain must also be
  CI's versions (`dms_production_toolchain_versions`: Node 22, npm ≥ 10, PHP CLI 8.3, Composer 2), checked right
  after the preflight and before any mutation. `provision-runtime-identity.sh` uses `systemctl try-restart` for the
  queue worker so a stopped worker stays stopped. Source: `.cursor/rules/220-production-host-identity-biznet.mdc` §4.
- **AIR-DEP-33** A bare `exit=N` is never proof of a deploy. `deploy-vps-runner.sh` writes a binding record
  (`deploy-<id>.host` in the root-only `/var/lib/daengtisiams-deploy/runner`, contract 4; fields in rule 231 —
  AIR-DEP-37) and `verify <id>` / `status` (`scripts/lib/deploy-runner-evidence.sh`) accept a success only when
  host identity, timestamps, identifier, target commit (one pin, the deploy's HEAD == target, checkout still there),
  runner version and result (status == record, preflight GO + DEPLOY OK in the run's own log) all agree; anything
  else exits `4` with a named verdict. Never read `latest.status` raw as a GO criterion. Every deploy is proven with `verify <id>` →
  `DEPLOY RUNNER OK` (§6b; `verify-transition` is spent).
  Source: `.cursor/rules/220-production-host-identity-biznet.mdc` §4.
- **AIR-DEP-34** **SUPERSEDED by AIR-DEP-35 (rule 229, 2026-11-14).** ~~The runner deployed the base-branch tip at
  launch.~~ Full text: `.cursor/rules/220-production-host-identity-biznet.mdc` §4.
- **AIR-DEP-35** A deploy lands only on the exact commit a release approval record **merged on the base** approves:
  `deploy-vps-runner.sh start --release-id <id> --approved-sha <40-hex>`, record
  `deploy/release-approvals/<id>.approval`, written only after the owner's written approval of that full SHA (CG-22).
  `scripts/lib/release-approval.sh` reads it from the fetched commit object (never the working tree), checks
  repository, host, branch, commit and tree, approver (`DMS_PRODUCTION_RELEASE_APPROVERS`), a window of at most 72 h,
  an evidence doc quoting the SHA, merged ancestry with only approval records or `docs/**/*.md` after it, and a
  forward-only move. The runner checks before any launch artifact; the bootstrap re-checks inside the lock before the
  snapshot (deploy refuses `--target-sha`). Any mismatch: `DEPLOYMENT=DENIED`, exit 77, never the tip. Evidence
  contract 3 (`DEPLOY_APPROVED_TARGET_MATCH=YES`); GO tag on the approved commit; rollback targets must be ancestors
  of HEAD. Deploys refuse `--snapshot-ref` and run only `scripts/deploy-vps.sh`; the guard fetches into a private
  ref (never `FETCH_HEAD`); snapshot stages trust `DMS_DEPLOY_*` only with the bootstrap's lock held. The §6c bootstrap
  is spent on Biznet: use §6b. An approval-record PR runs the whole Critical Gate (`unknown_high_risk`, about an hour); never
  reclassify it as documentation (contract 2 only). Rule 231 (AIR-DEP-37) adds signature, host key, single use.
  Source:
  `.cursor/rules/229-exact-approved-release-sha-guard.mdc`.
- **AIR-DEP-36** The BK-2 workstation pull (`dms-bk2-pull.timer`) claims `result=OK`, exit 0 and a local
  `OFF_SERVER=OK` only when that run proved the backup HDD's identity chain up to one read-write mount in **PID 1's**
  mount namespace and confirmed every listed package on the HDD. Otherwise it reports `DEGRADED` (exit 75) or `FAIL`
  (exit 1) with `warn`/`crit` alerts (HDD unavailable > 45 min, pending > 26 h, identity fail state). An absent, locked
  or unmounted HDD is recoverable; a mismatch is fail-closed. Only the custodian unlocks, interactively, typing the
  passphrase into cryptsetup's prompt. `bk2-status.sh` gives the verdict. HDD identifiers stay in the private tree,
  never in this public repository. A restart drill counts only when the first timer run after boot is seen `DEGRADED`
  with a `BK2_ALERT` before the custodian attaches (rule 230 §11). Source:
  `.cursor/rules/230-bk2-offserver-workstation-recovery.mdc`, runbook `docs/runbooks/bk2-offserver-workstation-recovery.md`.

- **AIR-DEP-37** Rule 231. Approval contract 2 adds `DMS_APPROVAL_HOST_KEY_SHA256` (= the pinned and presented host
  key) and `<id>.approval.sig`, the approver's `ssh-keygen -Y sign -n dms-release-approval` signature over the exact
  record, verified against the host trust anchor `/etc/daengtisiams/release-approvers.allowed_signers` (outside repo
  and checkout, root-owned, owner-provisioned per runbook §6d; never commit an allowed-signers file or key). A
  release id deploys once (spend record written inside the lock). Evidence contract 4 lives in root-only
  `/var/lib/daengtisiams-deploy/runner`, runs are claimed with `set -C`, `verify` refuses
  `UNTRUSTED`/`TAMPERED`/`FOREIGN` and reports killed runs `INTERRUPTED`. Deploy and rollback share `release.lock`;
  a leftover git lock is FATAL. Rollback takes a full SHA or a tag, never an abbreviated SHA. Source:
  `.cursor/rules/231-release-guard-trust-hardening.mdc`.
- **AIR-DEP-38** Rule 232 (owner directive `DMS-BK2-MANUAL-ONLY-1`, 2026-11-14): BK-2 is manual-only and never a
  sprint, GO/NO-GO or deploy gate. Runbook §6b step 3 no longer waits on the host BK-2 status or the workstation
  verdict (supersedes rule 230 §9). No agent runs, triggers or schedules BK-2 without an explicit owner order about
  BK-2; "deploy", "merge" or "GO" is not one. The deploy's own verified dump stays mandatory, the db-backup and BK-2
  timers stay ON, existing BK-2 backups are never touched, and an operation whose only qualifying backup would be
  BK-2 is BLOCKED. Sprint reports say `BK-2: SKIPPED — DMS-BK2-MANUAL-ONLY-1 (Owner Directive)`. Source:
  `.cursor/rules/232-bk2-manual-only-not-a-deploy-gate.mdc`.
- **AIR-DEP-39** Rule 233 (closes OD-1). Deploy, rollback and provisioning never run application PHP as root: artisan
  only via `as_runtime`/`runtime_json`, `composer install --no-scripts` (post-autoload-dump replayed as the runtime
  user), dumps written by it; it gets `/dev/null` and pipes, never root's descriptors. Root never opens, writes or
  chmods a path in the runtime trees: it lchowns foreign entries (`find -execdir chown -h`; hardlinks/FIFOs/devices
  refused), claims top-down source entries others own/can write, sources the environment file only if
  root-only-writable. Modes: `dms_privsep_normalize_modes` (refuses root). Gate `DEPLOY_PRIVSEP=ENFORCED`; read-only
  `scripts/privsep-drift-check.sh`; scanner `privilegeSeparationIssues()`.
- **AIR-DEP-40** Rule 235 (OD-6, R1/R2/R4). No passwordless unrestricted sudo: deploys and checks use
  `daengtisiams-biznet-deploy` (forced command; sudo only for the root-owned operator entrypoint, allowlisted
  requests); `dmsadmin` sudo needs its password (owner break-glass). composer/npm only via `dms_build_run`. Restores
  need trusted digest evidence. Gate: `sudo-policy-check.sh` → `SUDO_POLICY=LEAST_PRIVILEGE`.

## Current posture (snapshot 2026-11-04, read-only inspection — verify before relying on it)

- Production is Biznet `DaengtisiaMS` (Ubuntu 24.04, PostgreSQL 16.15 local). The app runs as `daengtisiams` on the
  PHP 8.3 pool; PHP 8.3 is the only PHP installed and the default `www` pool is retired, so there is no co-tenant.
  The queue worker unit is now running (OD-PROD-QUEUE-WORKER-1; was off, C5); the db-backup and BK-2 timers are
  enabled; the installed db-backup units differ from `deploy/systemd/` (owner decision). The first Biznet deploy ran
  on 2026-11-04 (`6f22beb7`, deploy `20261104-151042`, 0 migrations); Node 22 and npm 10 are installed outside the OS
  package manager, so their security updates are manual. Later deploys follow
  `docs/runbooks/production-host-identity.md` §6b. Deployment GO is not a claim about clinical load: the clinics were
  closed during that verification.
- Accepted residuals carried from Hostinger: any `www-data` process (nginx) can reach the FastCGI socket
  (connect ≠ read), and root reads everything.
- Upload limits: AIR-DEP-17.
- Object storage disabled; clinical evidence on the local private disk; restore-drill evidence absent (honest WATCH).
- Re-measured 2026-11-15: `DeployRuntimePermissionsScriptTest` and `DeployAuthLandingSmokeCommandTest` match no
  critical-gate token (Full Suite only); confirm with `pest --list-tests` before relying on CI for them.

## Canonical rules — read the relevant one before changing this area

| Rule | Covers |
|---|---|
| `.cursor/rules/60-deployment-rollback-automation.mdc` | ENT-11 deploy and rollback contract |
| `.cursor/rules/61-backup-disaster-recovery-automation.mdc` | ENT-12 backup, retention, restore rehearsal |
| `.cursor/rules/82-login-redirect-runtime-permissions.mdc` | Post-auth landing, runtime ownership, writable gates |
| `.cursor/rules/92-dedicated-runtime-identity-co-tenant-isolation.mdc` | `daengtisiams` identity, FPM pool, isolation verifier |
| `.cursor/rules/92-immutable-deployment-entrypoint.mdc` | Snapshot, flock, pinned SHA, `DEPLOY OK` |
| `.cursor/rules/229-exact-approved-release-sha-guard.mdc` | Exact approved release SHA, approval record, contract 3, bootstrap |
| `.cursor/rules/230-bk2-offserver-workstation-recovery.mdc` | BK-2 workstation pull: HDD identity states, PID 1 mount, custodian unlock, result/alert semantics |
| `.cursor/rules/231-release-guard-trust-hardening.mdc` | Signed, host-key-bound, single-use approvals; trusted evidence (contract 4); one release lock; rollback resolution |
| `.cursor/rules/232-bk2-manual-only-not-a-deploy-gate.mdc` | BK-2 manual-only: not a sprint, GO or deploy gate; runner dump stays mandatory; only an explicit owner order runs BK-2 |
| `.cursor/rules/233-deploy-privilege-separation.mdc` | No root PHP; no root path mutation of runtime trees; source claim; drift gate; deploy security baseline index |
| `.cursor/rules/235-deploy-least-privilege-sudo.mdc` | Operator entrypoint; password-only admin; build sandbox; restore evidence |
| `.cursor/rules/236-direct-signed-release-approval.mdc` | Approval contract 3: direct signed approval, host-verified CI (exact-SHA dispatch; push historical, §5) |
| `.cursor/rules/250-isolated-restore-drill-vm.mdc` | Disposable-VM drill; in-place replay retired |
| `.cursor/rules/100-production-secret-file-permission-hardening.mdc` | Secret file mode and handling |
| `.cursor/rules/121-clinical-evidence-private-storage.mdc` | Clinical evidence on private disks only |
| `.cursor/rules/176-private-database-dump-creation.mdc` | Dumps private from creation |
| `.cursor/rules/209-private-storage-paths-declared-and-never-widened.mdc` | `DMS_PRIVATE_PATHS` coverage and deploy pruning |
| `.cursor/rules/59-cicd-enterprise-gate.mdc` | ENT-10 gate, cache-clear order |
| `.cursor/rules/133-dedicated-queue-producer-consumer-contract.mdc` | Worker unit queue list |
| `.cursor/rules/121-final-stabilization-residual-audit.mdc` | Public-disk scan, `/storage/` deny, rule pins |
| `.cursor/rules/220-production-host-identity-biznet.mdc` | Biznet production identity, frozen Hostinger, host-key trust |

## History

Verbatim sprint records: `docs/sprints/claude-md-archive/14-deploy-infra-security.md`, plus
`12-foundation-enterprise.md` (`ENT-11`, `ENT-12`, `POST-ENT`, `STORAGE-1`, `STATELESS-1`) and
`06-legacy-import-odontogram-patient.part1.md` (`BUGFIX-MASS-UPLOAD-REQUEST-ENTITY-TOO-LARGE-1`). Grep by sprint id;
never read a whole file.
