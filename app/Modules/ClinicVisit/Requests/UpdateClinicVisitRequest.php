<?php

namespace App\Modules\ClinicVisit\Requests;

use App\Modules\RME\Requests\Concerns\RefusesOutOfEncounterScopeBeforeValidation;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateClinicVisitRequest extends FormRequest
{
    use RefusesOutOfEncounterScopeBeforeValidation;

    /**
     * Rule 243 §2.10 (b) — ClinicVisitController::update asks `update` on the visit; a
     * visit out of the doctor encounter scope is refused with 404 before validation,
     * like an id that does not exist. Since rule 243 §2.10 (c) (2026-12-01) a visit
     * outside the account's working branch too, for every account.
     */
    public function authorize(): Response|bool
    {
        return $this->refuseOutOfVisitScope('update');
    }

    /**
     * AUDIT-RME-CLINIC-VISIT-BRANCH-AUTHORITY-1 — `clinic_room_id` and
     * `doctor_id` are NOT editable here. They were accepted since Sprint 20
     * (checked only for existence), before room assignment gained its rules
     * (same-branch active room, not on a terminal visit, the doctor derived from
     * the room — Sprint 58.6 / 60.8 / 66.1.4). The edit form never sent them, so
     * the only use was a crafted request bypassing every one of those rules; an
     * arbitrary `doctor_id` also widened that doctor's patient scope. Room and
     * doctor are written ONLY by ClinicVisitService::assignRoom()
     * (`rme.visits.assign-room`), and the service strips both here too.
     */
    public function rules(): array
    {
        return [
            'chief_complaint' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'initial_treatment_id' => ['sometimes', 'nullable', 'integer', Rule::exists('mst_treatments', 'id')->where('is_active', true)],
            'initial_service_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}
