<?php

namespace App\Modules\Consent\Requests;

use App\Modules\Consent\Models\RmeRegistrationConsent;
use App\Modules\Consent\Services\RegistrationConsentPanelPresenter;
use App\Modules\Patient\Models\Patient;
use App\Modules\Prescription\Services\PrescriptionCanvasDecoder;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * RME-PREVISIT-CONSENT-GATE-1 PR-D — capture of the pre-visit General Consent.
 *
 * Not accepted here: a branch, a patient id, a status, a signed flag, a time,
 * a capture device or a consent number. The patient is the route-bound one,
 * the branch and the device come from the server authority, the time from
 * ClinicalClock; RmeRegistrationConsentService (PR-C) re-decides the template,
 * the signer rules (minor, guardian) and the signature itself. A crafted
 * request can add fields but cannot add authority.
 */
class StoreRmeRegistrationConsentRequest extends FormRequest
{
    /**
     * The policy decides BEFORE the payload is validated (as the PTM request
     * does): a refused account gets its 403/404 whatever it sends.
     */
    public function authorize(): Response
    {
        $patient = $this->route('patient');

        if (! $patient instanceof Patient) {
            return Response::denyAsNotFound();
        }

        return Gate::forUser($this->user())->inspect('create', [RmeRegistrationConsent::class, $patient]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // The template the capture page showed; the service refuses any other.
            'template_code' => ['required', 'string', 'max:64'],
            'template_version' => ['required', 'string', 'max:32'],

            'consenter_relationship' => ['required', 'string', Rule::in(array_keys(RegistrationConsentPanelPresenter::RELATIONSHIPS))],
            // For "Pasien sendiri" the service copies the patient's own data.
            'consenter_name' => ['nullable', 'required_unless:consenter_relationship,self', 'string', 'max:255'],
            'consenter_age' => ['nullable', 'string', 'max:20'],
            'consenter_gender' => ['nullable', 'string', 'max:20'],
            'consenter_address' => ['nullable', 'string', 'max:1000'],
            // Optional, as on the PTM (OD-PVC-4); never flashed (dontFlash), never
            // rendered in full (OD-PVC-10).
            'consenter_identity_number' => ['nullable', 'string', 'max:50'],
            'guardian_basis' => ['nullable', 'required_if:consenter_relationship,wali', 'string', 'max:500'],

            // The patient's own drawing, bound at the edge like the PTM's.
            'signature' => ['required', 'string', 'max:'.PrescriptionCanvasDecoder::MAX_SIGNATURE_PAYLOAD_LENGTH],
            'read_confirmed' => ['accepted'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'template_code.required' => 'Form persetujuan umum tidak dikenali. Muat ulang halaman.',
            'template_version.required' => 'Versi form persetujuan umum tidak dikenali. Muat ulang halaman.',
            'consenter_relationship.required' => 'Pemberi persetujuan wajib dipilih.',
            'consenter_relationship.in' => 'Pemberi persetujuan tidak dikenal.',
            'consenter_name.required_unless' => 'Nama pemberi persetujuan wajib diisi.',
            'guardian_basis.required_if' => 'Dasar kewenangan wali wajib diisi.',
            'signature.required' => 'Tanda tangan pasien atau wali wajib diisi.',
            'signature.max' => 'Ukuran gambar tanda tangan melebihi batas yang diizinkan.',
            'read_confirmed.accepted' => 'Pasien atau wali wajib menyatakan telah membaca persetujuan umum.',
        ];
    }

    /**
     * The service payload (contract 68jx §2): exactly the keys it reads.
     *
     * @return array<string, mixed>
     */
    public function consentData(): array
    {
        $data = $this->validated();

        return [
            'template_code' => (string) $data['template_code'],
            'template_version' => (string) $data['template_version'],
            'consenter_relationship' => (string) $data['consenter_relationship'],
            'consenter_name' => $data['consenter_name'] ?? null,
            'consenter_age' => $data['consenter_age'] ?? null,
            'consenter_gender' => $data['consenter_gender'] ?? null,
            'consenter_address' => $data['consenter_address'] ?? null,
            'consenter_identity_number' => $data['consenter_identity_number'] ?? null,
            'guardian_basis' => $data['guardian_basis'] ?? null,
            'signature' => (string) $data['signature'],
            'read_confirmed' => true,
            // Never from the request: the service resolves the enrolled device.
            'capture_device_id' => null,
        ];
    }
}
