<?php

namespace App\Modules\ClinicVisit\Middleware;

use App\Models\User;
use App\Modules\RME\Services\DoctorRoomScopeService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rule 243 §2.10 residual 2 (doctor print), OD-243-M1 — the clinical print
 * refusal of `rme.visits.print` and `rme.visits.pdf` answers BEFORE route-model
 * binding, so an account it refuses (a Doctor; rule 138 §18, rule 243 §1) gets
 * the same 403 for a visit id that exists and one that does not. It reads the
 * account and the raw route key only; it never grants anything: an account it
 * passes still meets the route permission, binding, the policy and the
 * controller exactly as before. Raised above SubstituteBindings in
 * bootstrap/app.php, after the account gates.
 */
class RefuseDoctorVisitPrintBeforeBinding
{
    public function __construct(private readonly DoctorRoomScopeService $printDeny) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User) {
            $this->printDeny->refuseVisitPrintBeforeBinding($user, $request->route()?->parameter('clinicVisit'));
        }

        return $next($request);
    }
}
