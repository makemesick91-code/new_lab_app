<?php

namespace App\Modules\Consent\Requests;

use App\Modules\Consent\Models\RmeRegistrationConsent;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * RME-PREVISIT-CONSENT-GATE-1 PR-D — the supervised void of a General Consent
 * (68jn A, OD-PVC-11). Authorization first (route `void_rme_consents`, then the
 * policy), then a written reason. Maker ≠ checker, the visit state and the
 * discrepancy audit event are decided in the service under the row lock.
 */
class VoidRmeRegistrationConsentRequest extends FormRequest
{
    public const REASON_MIN = 10;

    public const REASON_MAX = 1000;

    public function authorize(): Response
    {
        $consent = $this->route('consent');

        if (! $consent instanceof RmeRegistrationConsent) {
            return Response::denyAsNotFound();
        }

        return Gate::forUser($this->user())->inspect('void', $consent);
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'void_reason' => ['required', 'string', 'min:'.self::REASON_MIN, 'max:'.self::REASON_MAX],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'void_reason.required' => 'Alasan pembatalan wajib diisi.',
            'void_reason.min' => 'Alasan pembatalan minimal '.self::REASON_MIN.' karakter.',
            'void_reason.max' => 'Alasan pembatalan maksimal '.self::REASON_MAX.' karakter.',
        ];
    }
}
