<?php

namespace App\Modules\MedicalRecord\Requests;

use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\MedicalRecord\Models\MedicalRecord;
use App\Modules\MedicalRecord\Services\PatientRmWorkspaceResolver;
use App\Modules\RME\Requests\Concerns\RefusesOutOfEncounterScopeBeforeValidation;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;

class StoreMedicalRecordRequest extends FormRequest
{
    use RefusesOutOfEncounterScopeBeforeValidation;

    /**
     * Rule 243 §2.10 (b) — MedicalRecordController::store asks `create` or
     * `startBook` on the visit the new sheet goes to
     * ({@see PatientRmWorkspaceResolver::newSheetTarget()}, one decision for both);
     * with the doctor encounter scope applying, its 404 comes before validation,
     * like an id that does not exist. Nothing is decided for anyone else.
     */
    public function authorize(): Response|bool
    {
        if (! $this->encounterScopeAppliesToRequester()) {
            return true;
        }

        $visit = $this->route('clinicVisit');

        if (! $visit instanceof ClinicVisit) {
            return Response::denyAsNotFound();
        }

        $target = app(PatientRmWorkspaceResolver::class)->newSheetTarget($visit, $this->user());

        return $this->refuseOutOfEncounterScope($target['ability'], [MedicalRecord::class, $target['visit']]);
    }

    public function rules(): array
    {
        return [
            'subjective' => ['nullable', 'string'],
            'objective' => ['nullable', 'string'],
            'assessment' => ['nullable', 'string'],
            'plan' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ];
    }
}
