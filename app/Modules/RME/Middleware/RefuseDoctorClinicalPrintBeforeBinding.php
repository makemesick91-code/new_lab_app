<?php

namespace App\Modules\RME\Middleware;

use App\Models\User;
use App\Modules\RME\Services\DoctorPrintRefusalService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rule 243 §2.10 residual 2 (doctor print), OD-243-M1 — alias
 * `clinical-print.doctor-deny:<door>`. The Doctor print/download refusal of a
 * clinical document door answers BEFORE route-model binding and before the
 * controller looks the record up, so an account it refuses (a Doctor; rule 138
 * §18, rule 243 §1) gets the same 403 for an id that exists and one that does
 * not. It reads the account and the door's raw route key only; it never grants
 * anything: an account it passes still meets the route permission, binding, the
 * policy and the controller exactly as before. Raised above SubstituteBindings
 * in bootstrap/app.php, after the account gates. The doors and their route
 * parameters: {@see DoctorPrintRefusalService::DOOR_PARAMETERS}.
 */
class RefuseDoctorClinicalPrintBeforeBinding
{
    public function __construct(private readonly DoctorPrintRefusalService $refusal) {}

    public function handle(Request $request, Closure $next, string $door): Response
    {
        $parameter = DoctorPrintRefusalService::parameterFor($door);
        $user = $request->user();

        if ($user instanceof User) {
            $this->refusal->refuseBeforeLookup($user, $door, $request->route()?->parameter($parameter));
        }

        return $next($request);
    }
}
