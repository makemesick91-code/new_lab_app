<?php

namespace App\Modules\MedicalRecord\Requests;

use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\MedicalRecord\Models\MedicalRecord;
use App\Modules\MedicalRecord\Models\MedicalRecordDiagnosis;
use App\Modules\RME\Requests\Concerns\RefusesOutOfEncounterScopeBeforeValidation;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMedicalRecordDiagnosisRequest extends FormRequest
{
    use RefusesOutOfEncounterScopeBeforeValidation;

    /**
     * Rule 243 §2.10 (b) — MedicalRecordDiagnosisController::store refuses a sheet of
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
            'clinical_diagnosis_id' => ['required', 'integer', 'exists:mst_clinical_diagnoses,id'],
            'diagnosis_role' => ['required', 'string', Rule::in(MedicalRecordDiagnosis::ROLES)],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
