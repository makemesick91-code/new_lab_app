<?php

namespace App\Modules\RME\Middleware;

use App\Models\User;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\MedicalRecord\Models\MedicalRecord;
use App\Modules\Odontogram\Models\Odontogram;
use App\Modules\RME\Services\DoctorPatientScopeService;
use App\Modules\RmeOnlineContext\Services\RmeWorkingBranchScope;
use App\Support\AccessControl\FrontOfficeRole;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rule 228 §16 — alias `clinical-document.branch`, on the medical-record and
 * odontogram write routes. Applies the clinical-document branch scope (§5) to a
 * context-bound account without a clinical role, before the room gate and
 * validation; out of scope answers not found. It only refuses: whoever passes
 * still meets the policy and the service exactly as before.
 */
class RefuseOutOfBranchClinicalWrite
{
    public function __construct(
        private readonly RmeWorkingBranchScope $branches,
        private readonly DoctorPatientScopeService $scope,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User
            && $this->branches->isContextBound($user)
            && ! $user->hasAnyRole(FrontOfficeRole::CLINICAL_ROLES)) {
            // In URL order, as route-model binding resolves them.
            foreach ($request->route()?->parameters() ?? [] as $record) {
                if (($record instanceof ClinicVisit || $record instanceof MedicalRecord || $record instanceof Odontogram)
                    && ! $this->branches->allowsClinicalDocument($user, $record->branch_id)) {
                    $this->scope->routeRecordNotFound($user, $record)->authorize();
                }
            }
        }

        return $next($request);
    }
}
