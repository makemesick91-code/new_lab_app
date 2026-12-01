<?php

declare(strict_types=1);

namespace App\Modules\PerformedTreatment\Requests;

use App\Modules\PerformedTreatment\Models\RmeTreatmentDeclaration;
use App\Modules\PerformedTreatment\Services\RmePerformedTreatmentService;
use App\Modules\RME\Requests\Concerns\RefusesOutOfEncounterScopeBeforeValidation;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Rule 219 / owner DPT-Q1 — the doctor's explicit "Ada Tindakan" / "Tidak Ada
 * Tindakan" answer. "Tidak Ada Tindakan" needs an intentional confirmation: it is
 * a clinical statement and it classifies the visit as operational KONTROL.
 */
class DeclareRmeTreatmentRequest extends FormRequest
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
            'declaration_type' => ['required', 'string', Rule::in(RmeTreatmentDeclaration::TYPES)],
            'confirm_no_treatment' => ['accepted_if:declaration_type,'.RmeTreatmentDeclaration::TYPE_NO_TREATMENT],
        ];
    }

    public function messages(): array
    {
        return [
            'declaration_type.*' => 'Pilih "Ada Tindakan" atau "Tidak Ada Tindakan".',
            'confirm_no_treatment.accepted_if' => 'Centang konfirmasi bahwa tidak ada tindakan medis yang dilakukan pada kunjungan ini.',
        ];
    }

    public function declarationType(): string
    {
        return (string) $this->validated()['declaration_type'];
    }
}
