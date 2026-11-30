<?php

namespace App\Modules\ClinicVisit\Requests;

use App\Modules\RME\Requests\Concerns\RefusesOutOfEncounterScopeBeforeValidation;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AssignRoomRequest extends FormRequest
{
    use RefusesOutOfEncounterScopeBeforeValidation;

    /**
     * Rule 243 §2.10 (b) — ClinicVisitController::assignRoom asks `update` on the
     * visit; a visit out of the doctor encounter scope is refused with 404 before
     * validation, like an id that does not exist.
     */
    public function authorize(): Response|bool
    {
        return $this->refuseOutOfEncounterScope('update', [$this->route('clinicVisit')]);
    }

    public function rules(): array
    {
        return [
            'clinic_room_id' => ['required', 'integer', Rule::exists('mst_clinic_rooms', 'id')],
        ];
    }

    public function messages(): array
    {
        return [
            'clinic_room_id.required' => 'Pilih ruangan untuk pasien.',
            'clinic_room_id.exists' => 'Ruangan yang dipilih tidak valid.',
        ];
    }
}
