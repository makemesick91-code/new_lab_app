<?php

namespace App\Modules\ClinicVisit\Requests;

use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\RME\Requests\Concerns\RefusesOutOfEncounterScopeBeforeValidation;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TransitionStatusRequest extends FormRequest
{
    use RefusesOutOfEncounterScopeBeforeValidation;

    /**
     * Rule 243 §2.10 (b) — ClinicVisitController::transitionStatus asks `transition`
     * on the visit; a visit out of the doctor encounter scope is refused with 404
     * before validation, like an id that does not exist. Since rule 243 §2.10 (c)
     * (2026-12-01) a visit outside the account's working branch too, for every
     * account.
     */
    public function authorize(): Response|bool
    {
        return $this->refuseOutOfVisitScope('transition');
    }

    public function rules(): array
    {
        return [
            // Sprint 62.1 — the manual transition surface can move a visit toward
            // the cashier ("Selesai Pemeriksaan" = cashier_pending) but can NEVER
            // request `completed` ("Selesai Visit"); completion is payment-driven.
            'status' => ['required', 'string', Rule::in([
                ClinicVisit::STATUS_WAITING,
                ClinicVisit::STATUS_IN_PROGRESS,
                ClinicVisit::STATUS_CASHIER_PENDING,
                ClinicVisit::STATUS_CANCELLED,
            ])],
        ];
    }
}
