<?php

namespace App\Console\Commands;

use App\Modules\Consent\Services\PrevisitConsentGateOwnerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * RME-PREVISIT-CONSENT-GATE-1 PR-C (68jn C, 68jm §2.4 layer 4) — READ-ONLY
 * drift and anomaly check of the pre-visit General Consent gate.
 *
 * Reports the flag, the switch, their consistency (DRIFT on any mismatch), the
 * wording status, and — once the switch was ever ACTIVE — the visits created
 * after the first activation without a consent, with a consent of another
 * patient, branch or clinical day, and every linked consent whose file or
 * digests do not verify. Counts, ids and codes only; never a patient detail.
 *
 * Runs in a READ ONLY transaction that is rolled back. Exit 0 only when there is
 * no finding (flag OFF with the switch INACTIVE or SUSPENDED is "off,
 * consistent"); 1 on any DRIFT or anomaly, so post-deploy verification and the
 * monitoring surface can stop on it.
 */
class FoundationPrevisitConsentGateCheckCommand extends Command
{
    protected $signature = 'foundation:previsit-consent-gate-check
        {--json : Print the report as JSON}';

    protected $description = 'Read-only drift and anomaly check of the pre-visit General Consent gate (flag, switch, post-activation visits, evidence).';

    public function handle(PrevisitConsentGateOwnerService $owner): int
    {
        $connection = DB::connection();
        $connection->beginTransaction();

        try {
            if ($connection->transactionLevel() === 1 && $connection->getDriverName() === 'pgsql') {
                $connection->statement('SET TRANSACTION READ ONLY');
            }

            $report = $owner->healthReport();
        } catch (Throwable $exception) {
            $this->error('CHECK FAILED: '.class_basename($exception).'.');

            return self::FAILURE;
        } finally {
            $connection->rollBack();
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->line('Flag rme.previsit_consent_gate: '.($report['flag'] ? 'ON' : 'OFF'));
            $this->line('Switch previsit_consent_gate: '.$report['switch']);
            $branchSwitches = $report['branch_switches'] ?? [];
            if ($branchSwitches === []) {
                $this->line('Branch switches: none (all absent = INACTIVE)');
            } else {
                foreach ($branchSwitches as $branchId => $state) {
                    $this->line('Branch switch '.$branchId.': '.$state);
                }
            }
            $this->line('Consistency: '.$report['consistency']);
            $this->line('Enforced: '.($report['enforced'] ? 'yes' : 'no').'; suspended: '.($report['suspended'] ? 'yes' : 'no'));
            $this->line('General Consent wording activatable: '.($report['template_activatable'] ? 'yes' : 'no'));
            $this->line('First activation (UTC): '.($report['activated_at_utc'] ?? 'never'));
            $this->line('Visits without consent after activation: '.count($report['anomalies']['null_link_visits']));
            $this->line('Consent/visit mismatches: '.count($report['anomalies']['mismatch_visits']));
            $this->line('Evidence verification failures: '.count($report['anomalies']['evidence_failures']));

            foreach ($report['findings'] as $finding) {
                $this->error('FINDING: '.$finding);
            }

            $report['ok'] ? $this->info('OK: no drift, no anomaly.') : $this->error('NOT OK: see the findings above.');
        }

        return $report['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
