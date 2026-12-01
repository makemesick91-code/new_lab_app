<?php

namespace App\Modules\Patient\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Branch\Services\BranchService;
use App\Modules\Clinic\Services\ClinicService;
use App\Modules\Doctor\Services\DoctorService;
use App\Modules\Patient\Models\Patient;
use App\Modules\Patient\Requests\StorePatientRequest;
use App\Modules\Patient\Requests\UpdatePatientRequest;
use App\Modules\Patient\Services\KtpScanService;
use App\Modules\Patient\Services\PatientDocumentCaptureBranchResolver;
use App\Modules\Patient\Services\PatientService;
use App\Modules\Patient\Support\PatientCoreFields;
use App\Modules\RmeOnlineContext\Services\RmeWorkingBranchScope;
use App\Support\Clinical\ClinicalClock;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PatientController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly PatientService $patientService,
        private readonly ClinicService $clinicService,
        private readonly DoctorService $doctorService,
        private readonly BranchService $branchService,
        private readonly KtpScanService $ktpScans,
        private readonly PatientDocumentCaptureBranchResolver $captureBranches,
        private readonly RmeWorkingBranchScope $workingBranchScope,
        private readonly ClinicalClock $clock,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Patient::class);

        return view('settings.patients.index', [
            'patients' => $this->patientService->list($request->user(), [
                'search' => $request->string('search')->toString() ?: null,
                'clinic_id' => $request->integer('clinic_id') ?: null,
                'doctor_id' => $request->integer('doctor_id') ?: null,
            ], 10),
            'search' => $request->string('search')->toString(),
            'clinicId' => $request->integer('clinic_id') ?: null,
            'doctorId' => $request->integer('doctor_id') ?: null,
            'clinics' => $this->clinicService->listAll(),
            'doctors' => $this->doctorService->listAll(),
        ]);
    }

    public function create(Request $request): View
    {
        $this->authorize('create', Patient::class);

        // PR-2 review F2 (CG-05) — offer only the branches the operator may
        // register into (a context-bound desk account: its working branch).
        $allowed = $this->workingBranchScope->branchIdsFor($request->user());

        return view('settings.patients.create', [
            'clinics' => $this->clinicService->listAll(),
            'doctors' => $this->doctorService->listAll(),
            'rmeBranches' => $this->branchService->listRmeEnabled()
                ->filter(fn ($branch): bool => in_array((int) $branch->id, $allowed, true))
                ->values(),
            // Rule 244 §2.8 — the RM year shown on the form is the clinical year.
            'clinicalYear' => $this->clock->today()->format('Y'),
            // Rule 244 §4.3 — the paper-card reason list (config-driven labels).
            'paperCardReasons' => $this->patientService->paperCardReasons(),
        ]);
    }

    public function store(StorePatientRequest $request): RedirectResponse
    {
        $this->authorize('create', Patient::class);

        $data = $request->validated();
        $ktpScanToken = $data['ktp_scan_token'] ?? null;
        $paperCard = array_intersect_key($data, array_flip(PatientService::PAPER_CARD_FIELDS));
        unset($data['ktp_scan_token'], $data['duplicate_override_reason'], $data['ktp_ocr_applied'], $data['ktp_ocr_verified']);
        $data = array_diff_key($data, $paperCard);

        // Rule 244 §4 — the Supervisor RME paper-card exception; every other
        // registration takes the automatic number.
        if ($request->hasPaperCardInput()) {
            $this->authorize('registerWithPaperCardNumber', Patient::class);

            $patient = $this->patientService->createWithPaperCardNumber(
                $data,
                $request->user(),
                (int) $paperCard['paper_card_year'],
                (string) $paperCard['paper_card_sequence'],
                (string) ($paperCard['paper_card_reason_code'] ?? ''),
                $paperCard['paper_card_reason_note'] ?? null,
            );
        } else {
            $patient = $this->patientService->create($data, $request->user());
        }

        // Rule 244 §2.8 — the automatic Nomor RM is shown once it exists (the
        // form never previews one).
        $redirect = redirect()->route('settings.patients.index')
            ->with('status', 'Pasien berhasil dibuat dengan Nomor RM '.$patient->medical_record_number.'.');

        // Sprint 61.1 — promote a scanned KTP (if any) into the patient's
        // private document folder. Registration never fails because of the
        // scan, but a photo that was NOT archived is reported, never silent
        // (AUDIT-PATIENT-KTP-ARCHIVE-PERSISTENCE-1).
        if (is_string($ktpScanToken) && $ktpScanToken !== ''
            && $this->ktpScans->attachTempToPatient(
                $patient,
                $ktpScanToken,
                (int) $request->user()->id,
                $this->captureBranches->forMasterDataRegistration($request->user(), $patient),
            ) === null) {
            $redirect->with('warning', KtpScanService::NOT_ATTACHED_WARNING);
        }

        return $redirect;
    }

    public function edit(Patient $patient): View|RedirectResponse
    {
        $this->authorize('manageInRegister', $patient);

        // FEATURE-PATIENT-DUPLICATE-RESOLUTION-MERGE-1 — a merged patient is a
        // read-only pointer; its identity is maintained on the canonical row.
        if ($patient->isMerged()) {
            return redirect()->route('settings.patients.edit', $patient->merged_into_patient_id)
                ->with('status', 'Pasien '.$patient->medical_record_number.' telah digabungkan. Anda dialihkan ke pasien hasil penggabungan.');
        }

        return view('settings.patients.edit', [
            'patient' => $patient,
            'clinics' => $this->clinicService->listAll(),
            'doctors' => $this->doctorService->listAll(),
            'rmeBranches' => $this->branchService->listRmeEnabled(),
        ]);
    }

    public function update(UpdatePatientRequest $request, Patient $patient): RedirectResponse
    {
        $this->authorize('manageInRegister', $patient);

        $this->patientService->update($patient, $request->validated(), $request->user());

        return redirect()->route('settings.patients.index')->with('status', 'Pasien berhasil diperbarui.');
    }

    public function destroy(Request $request, Patient $patient): RedirectResponse
    {
        $this->authorize('manageInRegister', $patient);

        $this->patientService->delete($patient, $request->user());

        return redirect()->route('settings.patients.index')->with('status', 'Pasien berhasil dihapus.');
    }

    public function activate(Request $request, Patient $patient): RedirectResponse
    {
        $this->authorize('manageInRegister', $patient);

        $this->patientService->activate($patient, $request->user());

        return redirect()->route('settings.patients.index')->with('status', 'Pasien berhasil diaktifkan.');
    }

    public function deactivate(Request $request, Patient $patient): RedirectResponse
    {
        $this->authorize('manageInRegister', $patient);

        $this->patientService->deactivate($patient, $request->user());

        return redirect()->route('settings.patients.index')->with('status', 'Pasien berhasil dinonaktifkan.');
    }

    /**
     * DMS-RME-COMPREHENSIVE-CLOSURE-1 / memo M4.1 (rule 244 §4.3, PR-3b) — the
     * stored paper-card registrations, WITHOUT the note, in the reader's branch
     * scope. The route carries the read permission and `private, no-store`; the
     * policy and the service re-assert it (CG-06).
     *
     * Rule 244 §5.3 (RM PR-4b, re-review L2) — and the OPEN no-phone exceptions
     * in the same scope, also without the note: how the readers reach a note.
     */
    public function paperCardRegistrations(Request $request): View
    {
        $this->authorize('viewAnyPaperCardRegistrations', Patient::class);

        return view('settings.patients.paper-card-registrations.index', [
            'registrations' => $this->patientService->paperCardRegistrationList($request->user()),
            'reasons' => $this->patientService->paperCardReasons(),
            'noPhoneExceptions' => $this->patientService->openNoPhoneExceptionList($request->user()),
            'noPhoneReasons' => PatientCoreFields::noPhoneReasons(),
            'clinicalTimezone' => $this->clock->timezone(),
        ]);
    }

    /**
     * Rule 244 §4.3 — one patient's paper-card registrations, notes included.
     * Out of the reader's branch scope: 404 from the service (CG-05).
     */
    public function paperCardRegistrationsForPatient(Request $request, Patient $patient): View
    {
        $this->authorize('viewPaperCardRegistrations', $patient);

        return view('settings.patients.paper-card-registrations.show', [
            'patient' => $patient,
            'registrations' => $this->patientService->paperCardRegistrationsFor($patient, $request->user()),
            'reasons' => $this->patientService->paperCardReasons(),
            'clinicalTimezone' => $this->clock->timezone(),
        ]);
    }
}
