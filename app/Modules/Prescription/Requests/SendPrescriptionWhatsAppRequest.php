<?php

namespace App\Modules\Prescription\Requests;

use App\Modules\RME\Requests\Concerns\RefusesOutOfEncounterScopeBeforeValidation;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;

/**
 * FIX-02 — sending is an explicit operator action. Resending an already
 * delivered prescription must be asked for deliberately.
 */
class SendPrescriptionWhatsAppRequest extends FormRequest
{
    use RefusesOutOfEncounterScopeBeforeValidation;

    /**
     * Rule 243 §2.10 (b) — RmePrescriptionController::sendWhatsApp asks
     * `sendWhatsApp`; a prescription out of the doctor encounter scope is refused
     * with 404 before validation, like an id that does not exist.
     */
    public function authorize(): Response|bool
    {
        return $this->refuseOutOfEncounterScope('sendWhatsApp', [$this->route('rmePrescription')]);
    }

    public function rules(): array
    {
        return [
            'confirm' => ['accepted'],
            'resend' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'confirm.accepted' => 'Konfirmasi pengiriman resep ke WhatsApp pasien terlebih dahulu.',
        ];
    }
}
