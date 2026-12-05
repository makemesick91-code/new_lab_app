<?php

namespace App\Modules\Satusehat\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Branch\Models\Branch;
use App\Modules\Branch\Services\BranchService;
use App\Modules\Satusehat\Exceptions\SyntheticRehearsalWriteRefusedException;
use App\Modules\Satusehat\Models\SatusehatBranchPilotProfile;
use App\Modules\Satusehat\Requests\InternalPilotActionRequest;
use App\Modules\Satusehat\Requests\ReadinessThresholdRequest;
use App\Modules\Satusehat\Services\Pilot\SatusehatBranchReadinessProfileService;
use App\Modules\Satusehat\Services\Pilot\SatusehatPilotConfigurationService;
use App\Modules\Satusehat\Services\Pilot\SatusehatPilotRehearsalService;
use App\Modules\Satusehat\Services\Pilot\SatusehatReadinessThresholdService;
use App\Modules\Satusehat\Support\SatusehatWorkspaceScope;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * SATUSEHAT-4C — internal pilot lifecycle write actions.
 *
 * Every action is branch-scoped (the branch must be inside the actor's
 * server-resolved scope — never trusts a raw request branch id to cross a
 * boundary), policy-gated per least-privilege ability, and delegated to a
 * transactional+audited service. Nothing here ever enables external submission
 * or production; a rehearsal is credential-independent and network-silent.
 */
class SatusehatInternalPilotController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly SatusehatPilotConfigurationService $config,
        private readonly SatusehatReadinessThresholdService $thresholds,
        private readonly SatusehatPilotRehearsalService $rehearsal,
        private readonly SatusehatBranchReadinessProfileService $profiles,
        private readonly BranchService $branches,
        private readonly SatusehatWorkspaceScope $scope,
    ) {}

    public function select(Request $request, int $branch): RedirectResponse
    {
        $model = $this->resolveBranch($request, $branch, 'configure');
        $this->config->selectCandidate($model, $request->user());

        return back()->with('status', 'Cabang dipilih sebagai kandidat pilot internal.');
    }

    public function approve(Request $request, int $branch): RedirectResponse
    {
        $model = $this->resolveBranch($request, $branch, 'approve');
        $this->config->approvePilot($model, $request->user());

        return back()->with('status', 'Cabang disetujui untuk pilot internal (INTERNAL GO). Kesiapan eksternal tetap terpisah.');
    }

    public function suspend(InternalPilotActionRequest $request, int $branch): RedirectResponse
    {
        $model = $this->resolveBranch($request, $branch, 'configure');
        $this->config->suspendPilot($model, (string) $request->validated('reason'), $request->user());

        return back()->with('status', 'Pilot cabang ditangguhkan.');
    }

    public function resume(Request $request, int $branch): RedirectResponse
    {
        $model = $this->resolveBranch($request, $branch, 'configure');
        $this->config->resumePilot($model, $request->user());

        return back()->with('status', 'Pilot cabang dilanjutkan. Perlu persetujuan ulang.');
    }

    public function setThresholds(ReadinessThresholdRequest $request, int $branch): RedirectResponse
    {
        $this->resolveBranch($request, $branch, 'configure');
        $profile = $this->profiles->profileFor($branch);
        $this->thresholds->setOverrides(
            $profile,
            (array) $request->validated('thresholds', []),
            (string) $request->validated('reason'),
            $request->user(),
        );

        return back()->with('status', 'Ambang batas kesiapan cabang diperbarui.');
    }

    public function rehearse(InternalPilotActionRequest $request, int $branch): RedirectResponse
    {
        // PR-A final review LOW-1 — authorised on an unsaved profile (as the
        // read-only `show` page does), so a request that is then refused, or a
        // dry run, writes no profile row first.
        $model = $this->resolveBranchWithoutWriting($request, $branch, 'rehearse');
        // RME-PREVISIT-CONSENT-GATE-1 PR-A — an omitted dry_run is a DRY RUN.
        // A persisted run must be asked for explicitly, and the service refuses
        // it outside local/testing (403, nothing written).
        $dryRun = (bool) ($request->validated('dry_run') ?? true);

        try {
            $result = $this->rehearsal->run($model, $request->user(), $dryRun);
        } catch (SyntheticRehearsalWriteRefusedException $e) {
            abort(403, $e->getMessage());
        }

        return back()->with('status', sprintf(
            'Rehearsal pilot %s selesai — status akhir: %s (tidak ada pengiriman eksternal).',
            $dryRun ? '(dry-run)' : 'tercatat',
            $result['result'],
        ));
    }

    private function resolveBranchWithoutWriting(Request $request, int $branch, string $ability): Branch
    {
        $branchIds = $this->scope->branchIdsFor($request->user());
        abort_unless(in_array($branch, $branchIds, true), 404);

        $profile = $this->profiles->existingProfile($branch)
            ?? new SatusehatBranchPilotProfile([
                'environment' => (string) config('satusehat.environment'),
                'branch_id' => $branch,
                'pilot_status' => SatusehatBranchPilotProfile::STATUS_NONE,
                'readiness_stage' => SatusehatBranchPilotProfile::STAGE_NOT_STARTED,
            ]);
        $this->authorize($ability, $profile);

        $model = $this->branches->find($branch);
        abort_if($model === null, 404);

        return $model;
    }

    private function resolveBranch(Request $request, int $branch, string $ability): Branch
    {
        $branchIds = $this->scope->branchIdsFor($request->user());
        abort_unless(in_array($branch, $branchIds, true), 404);

        $profile = $this->profiles->profileFor($branch);
        $this->authorize($ability, $profile);

        $model = $this->branches->find($branch);
        abort_if($model === null, 404);

        return $model;
    }
}
