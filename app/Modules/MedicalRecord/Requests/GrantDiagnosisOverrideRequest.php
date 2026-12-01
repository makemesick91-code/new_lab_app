<?php

namespace App\Modules\MedicalRecord\Requests;

use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\MedicalRecord\Models\MedicalRecord;
use App\Modules\RME\Requests\Concerns\RefusesOutOfEncounterScopeBeforeValidation;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;

/** SATUSEHAT-4B — reasoned emergency override of the diagnosis requirement. */
class GrantDiagnosisOverrideRequest extends FormRequest
{
    use RefusesOutOfEncounterScopeBeforeValidation;

    /**
     * Rule 243 §2.10 (b) — DiagnosisRolloutController::override refuses a sheet of
     * another visit with 404 and then asks `editSheet` on the sheet (rule 240 §1);
     * with the doctor encounter scope applying, both 404s come before validation, like
     * an id that does not exist. The policy and the controller still decide.
     */
    public function authorize(): Response|bool
    {
        $visit = $this->route('clinicVisit');
        $sheet = $this->route('medicalRecord');

        return $this->refuseOutOfEncounterScope(
            'editSheet',
            [$sheet],
            $visit instanceof ClinicVisit && $sheet instanceof MedicalRecord && (int) $sheet->clinic_visit_id === (int) $visit->id,
        );
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ];
    }
}
