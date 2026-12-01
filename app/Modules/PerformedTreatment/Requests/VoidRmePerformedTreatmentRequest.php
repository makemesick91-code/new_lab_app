<?php

declare(strict_types=1);

namespace App\Modules\PerformedTreatment\Requests;

use App\Modules\PerformedTreatment\Models\RmePerformedTreatment;
use App\Modules\PerformedTreatment\Services\RmePerformedTreatmentService;
use App\Modules\RME\Requests\Concerns\RefusesOutOfEncounterScopeBeforeValidation;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;

/** Rule 219 — void (never edit, never delete) one performed treatment, with a reason. */
class VoidRmePerformedTreatmentRequest extends FormRequest
{
    use EnsuresPerformedTreatmentAdmission;
    use RefusesOutOfEncounterScopeBeforeValidation;

    protected function prepareForValidation(): void
    {
        $this->ensurePerformedTreatmentAdmission();
    }

    /**
     * Rule 243 §2.10 (c), owner decision 2026-12-01 (FIX TO 404) — after the
     * admission 404 (prepareForValidation, the flag and the pilot) and before
     * validation: a visit outside the account's working branch, or out of the
     * doctor encounter scope, answers the 404 of a missing visit, so an invalid
     * body cannot answer 422 for an existing visit and 404 for a missing one.
     * Every other answer is left to validation and the controller, as before.
     */
    public function authorize(): Response|bool
    {
        if ($this->user() === null) {
            return false;
        }

        return $this->refuseOutOfVisitScope(RmePerformedTreatmentService::ABILITY);
    }

    public function rules(): array
    {
        return [
            'void_reason' => ['required', 'string', 'max:'.RmePerformedTreatment::VOID_REASON_MAX],
        ];
    }

    public function messages(): array
    {
        return [
            'void_reason.*' => 'Alasan pembatalan tindakan wajib diisi (maksimal '.RmePerformedTreatment::VOID_REASON_MAX.' karakter).',
        ];
    }
}
