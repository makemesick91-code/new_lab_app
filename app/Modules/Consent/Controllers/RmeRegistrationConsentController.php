<?php

namespace App\Modules\Consent\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Branch\Services\BranchContext;
use App\Modules\Branch\Services\BranchService;
use App\Modules\Consent\Interfaces\RegistrationConsentServiceInterface;
use App\Modules\Consent\Models\RmeRegistrationConsent;
use App\Modules\Consent\Requests\StoreRmeRegistrationConsentRequest;
use App\Modules\Consent\Requests\VoidRmeRegistrationConsentRequest;
use App\Modules\Consent\Services\RegistrationConsentPanelPresenter;
use App\Modules\Patient\Models\Patient;
use App\Modules\RmeOnlineContext\Services\UserOnlineContextService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;
use Throwable;

/**
 * RME-PREVISIT-CONSENT-GATE-1 PR-D — the Front Office screens of the pre-visit
 * General Consent ("Persetujuan Umum"). Thin.
 *
 * Three layers (CG-06): the route `permission:` middleware; the consent policy
 * (abilities `create` / `view` on the patient, `view` / `void` on the consent —
 * branch scope answers 404, CG-05); RegistrationConsentServiceInterface (PR-C),
 * which re-decides everything (template, signer rules, signature, branch from
 * the server authority, validity, void window) and binds Super Admin. The views
 * only render what RegistrationConsentPanelPresenter derived. Identity numbers
 * are masked on every screen of this feature (OD-PVC-10).
 */
class RmeRegistrationConsentController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly RegistrationConsentServiceInterface $consents,
        private readonly RegistrationConsentPanelPresenter $panels,
        private readonly UserOnlineContextService $onlineContext,
        private readonly BranchContext $branchContext,
        private readonly BranchService $branches,
    ) {}

    /** The patient-facing capture page. */
    public function create(Request $request, Patient $patient): View|RedirectResponse
    {
        $this->authorize('create', [RmeRegistrationConsent::class, $patient]);

        $user = $request->user();
        $branchId = $this->workingBranchId($user);
        $status = $branchId !== null ? $this->panels->statusView($this->consents->statusFor($patient, $branchId, $user)) : null;

        // One valid, unused consent already covers today's registration (P1):
        // show it instead of collecting a second signature.
        if ($status !== null && $status['registration_consent_id'] !== null) {
            return redirect()
                ->route('rme.registration-consents.show', $status['registration_consent_id'])
                ->with('status', 'Pasien sudah memiliki persetujuan umum yang valid untuk pendaftaran hari ini.');
        }

        $template = $this->consents->captureTemplate();

        return view('rme.registration-consents.create', [
            'patient' => $patient,
            'identity' => $this->panels->patientIdentity($patient),
            'branch' => $branchId !== null ? $this->branches->find($branchId) : null,
            'status' => $status,
            'template' => [
                'code' => (string) ($template['code'] ?? ''),
                'version' => (string) ($template['version'] ?? ''),
                'title' => (string) ($template['title'] ?? 'PERSETUJUAN UMUM'),
                'clauses' => array_values(array_map('strval', (array) ($template['clauses'] ?? []))),
                'declaration' => (string) ($template['declaration'] ?? ''),
                'signature_labels' => [
                    'consenter' => (string) ($template['signature_labels']['consenter'] ?? ''),
                ],
                'location' => (string) ($template['location'] ?? ''),
                // Fail closed: only an explicit true lets the page offer a submit.
                'activatable' => ($template['activatable'] ?? false) === true,
            ],
            'relationships' => RegistrationConsentPanelPresenter::RELATIONSHIPS,
        ]);
    }

    public function store(StoreRmeRegistrationConsentRequest $request, Patient $patient): RedirectResponse
    {
        $this->authorize('create', [RmeRegistrationConsent::class, $patient]);

        $consent = $this->consents->sign($patient, $request->user(), $request->consentData());

        return redirect()
            ->route('rme.registration-consents.show', $consent)
            ->with('status', 'Persetujuan umum tersimpan dengan nomor '.$consent->getAttribute('consent_number').'.');
    }

    public function show(Request $request, RmeRegistrationConsent $consent): View
    {
        $this->authorize('view', $consent);

        $user = $request->user();

        return view('rme.registration-consents.show', [
            'consent' => $consent,
            'document' => $this->panels->forConsentShow($consent, $user),
            // The image is for the capture roles only (OD-PVC-12: Kasir and
            // Doctor read the status, never the signature); the route and the
            // service decide again.
            'canViewSignature' => $user->can('manage_registration_consents'),
            // Print is a capture-role act (SOP step 5 / U12). View permission
            // alone never offers it; the print route decides again.
            'canPrint' => $user->can('print', $consent),
            // A hint for the button; the policy, the route and the service decide.
            'canVoid' => $consent->getAttribute('voided_at') === null
                && $user->can('void', $consent)
                && (int) $consent->getAttribute('signed_by') !== (int) $user->getKey(),
        ]);
    }

    /**
     * Unsigned copy of the current capture template (SOP step 5). Printing
     * never creates a consent record and never presents pending wording as
     * approved clinical text.
     */
    public function printUnsigned(Request $request, Patient $patient): View
    {
        $this->authorize('create', [RmeRegistrationConsent::class, $patient]);

        $template = $this->consents->captureTemplate();

        return view('rme.registration-consents.print-unsigned', [
            'patient' => $patient,
            'document' => $this->panels->forUnsignedPrint($patient, [
                'code' => (string) ($template['code'] ?? ''),
                'version' => (string) ($template['version'] ?? ''),
                'title' => (string) ($template['title'] ?? ''),
                'clauses' => array_values(array_map('strval', (array) ($template['clauses'] ?? []))),
                'declaration' => (string) ($template['declaration'] ?? ''),
                'signature_labels' => [
                    'consenter' => (string) ($template['signature_labels']['consenter'] ?? ''),
                ],
                'location' => (string) ($template['location'] ?? ''),
                'activatable' => ($template['activatable'] ?? false) === true,
            ]),
        ]);
    }

    /**
     * Signed historical print. Authorization first. A valid signed clinical
     * copy requires complete evidence verification, structurally valid
     * historical wording, and successfully retrieved signature bytes.
     * Any other authorized response is diagnostic: explicit reason, no
     * signature embed, no clinical print control, no valid signed banner.
     */
    public function print(Request $request, RmeRegistrationConsent $consent): View
    {
        $this->authorize('print', $consent);

        $user = $request->user();
        $document = $this->panels->forConsentShow($consent, $user);
        $canViewSignature = $user->can('viewSignature', $consent);
        $signatureDataUri = null;
        $signatureReady = false;

        if ($document['clinical_print_eligible'] === true && $canViewSignature) {
            try {
                $png = $this->consents->signaturePng($consent, $user);
                if (is_string($png) && $png !== '') {
                    $signatureDataUri = 'data:image/png;base64,'.base64_encode($png);
                    $signatureReady = true;
                }
            } catch (Throwable) {
                $signatureReady = false;
            }
        }

        return view('rme.registration-consents.print', [
            'consent' => $consent,
            'document' => $document,
            'clinicalPrintEligible' => $signatureReady,
            'canViewSignature' => $canViewSignature,
            'signatureDataUri' => $signatureDataUri,
        ]);
    }

    /** The signature PNG from the private disk; never a public URL. */
    public function signature(Request $request, RmeRegistrationConsent $consent): Response
    {
        // Integration (I1): the real policy's own ability for the image (the
        // capture roles only, branch scope 404); the route and the service
        // decide again.
        $this->authorize('viewSignature', $consent);

        $png = $this->consents->signaturePng($consent, $request->user());

        abort_if($png === null || $png === '', 404);

        return response($png, 200, [
            'Content-Type' => 'image/png',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    public function void(VoidRmeRegistrationConsentRequest $request, RmeRegistrationConsent $consent): RedirectResponse
    {
        $this->authorize('void', $consent);

        $this->consents->void($consent, $request->user(), (string) $request->validated('void_reason'));

        return redirect()
            ->route('rme.registration-consents.show', $consent)
            ->with('status', 'Persetujuan umum dibatalkan. Pasien perlu menandatangani persetujuan umum baru sebelum pendaftaran kunjungan.');
    }

    /** The registration branch as the visit form resolves it (server authority, CG-05). */
    private function workingBranchId(User $user): ?int
    {
        return $this->onlineContext->resolveActiveBranchForAdmin($user) ?? $this->branchContext->forUser($user);
    }
}
