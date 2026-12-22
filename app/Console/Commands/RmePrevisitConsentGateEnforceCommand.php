<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\Consent\Services\PrevisitConsentGateOwnerService;
use App\Support\Database\MigrationConnection;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use RuntimeException;
use Throwable;

/**
 * RME-PREVISIT-CONSENT-GATE-1 PR-C (68jm OD-PVC-13, 68jn C, 68jo AM-1) — the
 * Owner's command for the database enforcement switch `previsit_consent_gate`.
 *
 * - Dry run by default: prints the current state, the target, the flag, whether
 *   the General Consent wording is approved and the open queue; writes nothing.
 * - --state=ACTIVE needs approved wording and an empty registered/waiting queue
 *   at every RME branch (counted again under a write lock when applied).
 * - --state=SUSPENDED is the stop state: every registration is refused.
 * - INACTIVE is never offered (the switch never returns to it).
 * - --apply requires --actor (an active user id), so the audit row always
 *   names who changed the switch.
 * - --apply writes the row and an append-only audit row in one transaction over
 *   the owner connection `pgsql_migrate`. Without that connection configured it
 *   refuses, except in the local and testing environments, where the default
 *   connection is used.
 *
 * Owner activation order: switch ACTIVE (this command), then the flag ON, then
 * foundation:previsit-consent-gate-check. Rollback: flag OFF, then this command
 * with --state=SUSPENDED, then the check. Nothing is ever deleted.
 *
 * Exit 0 on a dry run, a no-change or a successful apply; 1 on any refusal.
 */
class RmePrevisitConsentGateEnforceCommand extends Command
{
    protected $signature = 'rme:previsit-consent-gate:enforce
        {--state= : ACTIVE or SUSPENDED (never INACTIVE)}
        {--reason= : Why the switch changes (10 to 1000 characters)}
        {--activation-ref= : Optional reference of the Owner decision}
        {--actor= : Id of the active user account recorded as the actor (required with --apply)}
        {--branch= : Optional RME branch code for branch-scoped activation (pilot default allowlist: SPN4)}
        {--apply : Write the switch (default: dry run, nothing written)}';

    protected $description = 'Owner switch of the pre-visit General Consent gate (ACTIVE or SUSPENDED). Dry run by default; --apply over pgsql_migrate.';

    public function handle(PrevisitConsentGateOwnerService $owner): int
    {
        $target = strtoupper(trim((string) $this->option('state')));
        $reason = trim((string) $this->option('reason'));
        $reference = $this->option('activation-ref');
        $reference = is_string($reference) && trim($reference) !== '' ? mb_substr(trim($reference), 0, 191) : null;

        $branchCode = strtoupper(trim((string) $this->option('branch')));
        $plan = $branchCode === ''
            ? $owner->plan($target, $reason)
            : $owner->planBranch($branchCode, $target, $reason);

        if ($branchCode === '') {
            $this->line('Switch previsit_consent_gate: '.$plan['current'].' -> '.($target === '' ? '(none)' : $target));
        } else {
            $this->line('Branch switch previsit_consent_gate '.$plan['branch_code'].': '.$plan['current'].' -> '.($target === '' ? '(none)' : $target));
        }
        $this->line('Flag rme.previsit_consent_gate: '.($plan['flag'] ? 'ON' : 'OFF'));
        $this->line('General Consent wording activatable: '.($plan['template_activatable'] ? 'yes' : 'no'));
        $this->line($branchCode === ''
            ? 'Open queue (registered/waiting) at RME branches: '.$plan['open_queue']
            : 'Open queue (registered/waiting) at this branch: '.$plan['open_queue']);

        if ($plan['refusals'] !== []) {
            foreach ($plan['refusals'] as $refusal) {
                $this->error('REFUSED: '.$refusal);
            }

            return self::FAILURE;
        }

        if ($plan['no_change']) {
            $this->info('No change: the switch is already '.$target.'. Nothing written.');

            return self::SUCCESS;
        }

        if (! $this->option('apply')) {
            $this->info('DRY RUN: nothing written. Re-run with --apply to change the switch.');

            return self::SUCCESS;
        }

        $actorId = $this->actorId();

        if ($actorId === false || $actorId === null) {
            $this->error('REFUSED: --actor must name an active user account by id (required with --apply, so the audit row names who changed the switch).');

            return self::FAILURE;
        }

        $connection = $this->writeConnection();

        if ($connection === null) {
            $this->error('REFUSED: the owner connection '.MigrationConnection::NAME.' is not configured. The switch is never written over the runtime connection outside the local and testing environments.');

            return self::FAILURE;
        }

        try {
            $result = $branchCode === ''
                ? $owner->apply($target, $reason, $actorId, $reference, $connection)
                : $owner->applyBranch($branchCode, $target, $reason, $actorId, $reference, $connection);
        } catch (RuntimeException $refused) {
            $this->error('REFUSED: '.$refused->getMessage());

            return self::FAILURE;
        } catch (QueryException $exception) {
            $state = preg_match('/SQLSTATE\[([0-9A-Z]{5})\]/', $exception->getMessage(), $m) === 1 ? $m[1] : 'unknown';
            $this->error('REFUSED: the database refused the change (SQLSTATE '.$state.').');

            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->error('REFUSED: unexpected '.class_basename($exception).'.');

            return self::FAILURE;
        }

        $scope = $branchCode === '' ? 'previsit_consent_gate' : 'previsit_consent_gate '.$branchCode;
        $this->info('APPLIED: '.$scope.' '.($result['previous'] ?? 'INACTIVE').' -> '.$target.' (audited). Run foundation:previsit-consent-gate-check next.');

        return self::SUCCESS;
    }

    /** null = no actor; false = an invalid one. */
    private function actorId(): int|false|null
    {
        $raw = $this->option('actor');

        if ($raw === null || $raw === '') {
            return null;
        }

        $id = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($id === false) {
            return false;
        }

        $user = User::query()->find($id);

        return $user !== null && (bool) ($user->is_active ?? true) ? (int) $id : false;
    }

    private function writeConnection(): ?string
    {
        $config = config('database.connections.'.MigrationConnection::NAME);

        if (is_array($config) && trim((string) ($config['username'] ?? '')) !== '' && trim((string) ($config['host'] ?? '')) !== '') {
            return MigrationConnection::NAME;
        }

        return app()->environment(['local', 'testing']) ? (string) config('database.default') : null;
    }
}
