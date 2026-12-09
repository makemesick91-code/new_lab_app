# Runbook — Queue Worker Activation (conservative, single process)

**Owner:** Foundation / Ops. **Cadence:** review each deploy that changes queue behavior.
**Governance:** `foundation:queue-worker-runtime-check`, ENT-5 `foundation:queue-retry-failed-job-check`.

## When to run

After a successful deploy with green governance gates, when queue worker
processing is wanted on the VPS pilot. The deploy script NEVER starts the worker
(ENT-5); activation is an explicit, operator-run step.

## Current production state

On Biznet the worker was installed and deliberately off (reopening condition C5)
until OD-PROD-QUEUE-WORKER-1 (owner decision, 2026-12-09). Under that decision it
is **running**: the owner's action (i) started it once, followed by a 24-hour
WATCH. **Boot enablement is owner action (ii)**, a separate signed decision, and
is never a deploy step. Stopping it, and disabling it if it was enabled, remain
owner actions under the same decision's stop criteria. Read the live state with
`systemctl show -p ActiveState,UnitFileState,MainPID,NRestarts
daengtisiams-queue-worker.service` rather than inferring it from this page.

While the worker runs, **every deploy is followed by `queue:restart` and its
verification** (see "Restart after a code deploy" below and
`docs/runbooks/production-host-identity.md` §6b step 7).

## Prerequisites (must all be green)

- `php artisan foundation:queue-worker-runtime-check --strict` → GO
- `php artisan foundation:queue-retry-failed-job-check --strict` → GO
- Queue connection is broker-backed (database or redis), never `sync`:
  `php artisan config:show queue.default` → `database`
- `failed_jobs` table exists: `php artisan queue:failed` returns cleanly.

## Install / enable the service

```bash
sudo cp deploy/systemd/daengtisiams-queue-worker.service \
  /etc/systemd/system/daengtisiams-queue-worker.service
sudo systemctl daemon-reload
sudo systemctl enable --now daengtisiams-queue-worker.service
```

## The tracked unit changed — RE-INSTALL IT

**The deploy does not install this unit.** By ENT-5 design the deploy script
never installs or starts a worker, so editing
`deploy/systemd/daengtisiams-queue-worker.service` in the repository and
deploying changes **nothing** on the host: systemd keeps running the previously
installed copy.

That is how a queue can silently lose its consumer. If the unit's `--queue=`
list changed — for example when a module adds a dedicated queue — copy it again:

```bash
sudo cp deploy/systemd/daengtisiams-queue-worker.service \
  /etc/systemd/system/daengtisiams-queue-worker.service
sudo systemctl daemon-reload
sudo systemctl try-restart daengtisiams-queue-worker.service
```

`try-restart` restarts the unit only if it is already running. A plain `restart`
**starts a stopped unit**, so on a host where the worker is stopped it
would activate the worker as a side effect of re-installing its file
(DMS-RME-REVISION-PROGRAM-7 OPS-01; corrected in DMS-RME-REVISION-PROGRAM-8).

Then confirm what systemd actually runs, not what the repository says:

```bash
systemctl cat daengtisiams-queue-worker.service | grep -- --queue
```

`legacy-rme:rollout-readiness` reads the INSTALLED unit first for exactly this
reason and falls back to the tracked file only when it is absent.

### The signal that tells you re-installation is pending

Since BUGFIX-LEGACY-ODONTOGRAM-QUEUE-CONSUMER-1 the ENT-5 gate reports this
directly, for every queue rather than only the Legacy RME one:

```bash
php artisan foundation:queue-retry-failed-job-check
```

An `Installed worker unit (operational note — does not affect the decision)`
section appears whenever the installed unit does not yet consume a queue the
application produces. That is the expected state between a unit-changing deploy
and this re-installation step, and it clears once the `cp` + `daemon-reload` +
`restart` above have run.

It is deliberately an observation rather than a check: the deploy is forbidden
from installing a worker, so this state occurs on **every** unit-changing
deploy. When it was briefly a warning, ENT-5 went `WATCH`, that cascaded through
ENT-8/9/10/11, and the deploy — which asserts ENT-11 is `GO` — aborted before it
could finish, leaving the unit uninstallable. Read the note, run the steps
above, and confirm with `systemctl cat`.

A **failure** (not a warning) on `ENT5-Q009-PRODUCER-CONSUMER-PARITY` means the
*tracked* unit is missing a produced queue. That is a repository defect: fix the
unit file, not the host.

### A document stuck at QUEUED

If a legacy import (RME or odontogram) sits at `QUEUED` and its backend job shows
`attempts = 0` with `reserved_at` NULL and nothing in `failed_jobs`, the job was
never reserved — no worker consumed its queue.

Restore the consumer using the steps above and let the **existing** job drain
naturally. Do **not** retry, redispatch, re-upload, or change the domain status
by hand: an unattempted job is fully recoverable, and retrying destroys the
evidence of which side was actually broken. Confirm recovery by watching
`attempts` increment on its own.

## Restart after a code deploy

The deploy does **not** signal a restart: no script under `scripts/` runs
`queue:restart` (verified in DMS-RME-REVISION-PROGRAM-8). A running worker
therefore keeps executing the previous release's code until `--max-time`
recycles it. When the worker is running — which on production it is, under
OD-PROD-QUEUE-WORKER-1 — this is a **standing obligation after every deploy**:
signal a graceful restart yourself; the worker finishes its current job, exits,
and systemd (`Restart=always`) starts it again on the new code:

```bash
sudo -u daengtisiams php artisan queue:restart
sleep 15
systemctl show --no-pager -p ActiveState,MainPID,NRestarts daengtisiams-queue-worker.service
# expect: ActiveState=active, a new MainPID, NRestarts +1
```

Record the time and the new MainPID with the deploy evidence. Each recorded
`queue:restart` accounts for exactly one restart in the worker's restart budget;
an unrecorded extra restart is a stop criterion.

Do not add `systemctl restart` here: on a host where the worker is stopped it
would start the worker.

## Check status

```bash
systemctl is-enabled daengtisiams-queue-worker.service
systemctl is-active daengtisiams-queue-worker.service
sudo systemctl status daengtisiams-queue-worker.service --no-pager
journalctl -u daengtisiams-queue-worker.service -n 100 --no-pager
```

## Inspect / retry / clear failed jobs (manual, operator only)

```bash
php artisan queue:failed
php artisan queue:retry all      # re-queue failed jobs
# queue:flush / queue:forget are manual, operator-run ONLY — never automated.
```

## Smoke

```bash
php artisan foundation:queue-worker-smoke            # dispatch a harmless job
# The running worker consumes it; then confirm:
php artisan queue:failed                              # expect empty
journalctl -u daengtisiams-queue-worker.service -n 20 --no-pager | grep queue-worker-smoke
```

Locally / in CI (no running worker), process inline:

```bash
php artisan foundation:queue-worker-smoke --process --strict
```

The smoke job only writes one bounded, non-PII log line — it never sends
WhatsApp, creates a LabOrder, or touches inventory/payments/patient data.

## Rollback / disable / emergency stop

```bash
sudo systemctl stop daengtisiams-queue-worker.service
sudo systemctl disable daengtisiams-queue-worker.service
```

Disabling the worker loses no data — pending jobs wait in the `jobs` table
until a worker runs again — but it is **not** free of consequences. Business
jobs do exist: the Legacy RME and Legacy Odontogram PDF renders
(`ProcessLegacyRmePdfImport`, `ProcessLegacyOdontogramPdfImport`) and the three
SATUSEHAT jobs. While no worker runs, a new legacy import stays `QUEUED` and
keeps occupying the patient's single-active-document slot. Recover by restoring
the consumer and letting the existing job drain (see above), never by retrying
or editing the status. The DMS-RME-REVISION-PROGRAM-7 §3.6 timing finding (OPS-Q:
`retry_after` and `TimeoutStopSec` below the 240 s render timeout) is fixed in the
repository by DMS-RME-COMPREHENSIVE-CLOSURE-1: `retry_after` defaults to 300 s and
the unit's `TimeoutStopSec` is 270 s. Before a first activation, re-install the
unit from the release (it reaches the host only through provisioning, a root step)
and confirm the environment file does not pin `DB_QUEUE_RETRY_AFTER` below 300.

## Expected

- Worker `active`, one process, running as `daengtisiams`. `enabled` only once
  boot enablement has been approved (on production: OD-PROD-QUEUE-WORKER-1
  owner action (ii)).
- `queue:failed` empty (or a documented pre-existing safe state).
- No new Laravel log errors from worker activation.
