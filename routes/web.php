<?php

use App\Http\Controllers\DeveloperConsoleController;
use App\Http\Controllers\FiveBranchRolloutReadinessController;
use App\Http\Controllers\FoundationMonitoringController;
use App\Http\Controllers\HealthCheckController;
use App\Http\Controllers\HomeDashboardController;
use App\Http\Controllers\LoadBalancerHealthController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ProfileController;
use App\Modules\AccessControl\Controllers\PermissionController;
use App\Modules\AccessControl\Controllers\RoleController;
use App\Modules\Branch\Controllers\BranchController;
use App\Modules\Clinic\Controllers\ClinicController;
use App\Modules\ClinicalPhoto\Controllers\RmeClinicalPhotoController;
use App\Modules\ClinicOversight\Controllers\OversightBillingCorrectionController;
use App\Modules\ClinicOversight\Controllers\OversightClinicalRecordController;
use App\Modules\ClinicOversight\Controllers\OversightDashboardController;
use App\Modules\ClinicOversight\Controllers\OversightLegacyArchiveController;
use App\Modules\ClinicOversight\Controllers\OversightMonitoringController;
use App\Modules\ClinicOversight\Controllers\OversightOverpaymentObligationController;
use App\Modules\ClinicOversight\Controllers\OversightRefundRequestController;
use App\Modules\ClinicOversight\Controllers\OversightRefundSettlementController;
use App\Modules\ClinicOversight\Controllers\OversightZeroValueClosureController;
use App\Modules\ClinicRoom\Controllers\ClinicRoomController;
use App\Modules\ClinicVisit\Controllers\ClinicVisitController;
use App\Modules\Consent\Controllers\RmeRegistrationConsentController;
use App\Modules\Consent\Controllers\RmeVisitConsentController;
use App\Modules\Delivery\Controllers\DeliveryController;
use App\Modules\Doctor\Controllers\DoctorAccountLinkController;
use App\Modules\Doctor\Controllers\DoctorController;
use App\Modules\DoctorAccess\Controllers\DoctorBranchLockController;
use App\Modules\DoctorAccess\Controllers\DoctorBreakGlassController;
use App\Modules\DoctorDevice\Controllers\DoctorDeviceAuthorizationController;
use App\Modules\DoctorDevice\Controllers\DoctorDeviceController;
use App\Modules\DoctorDevice\Controllers\DoctorDeviceLoginController;
use App\Modules\DoctorDevice\Controllers\DoctorDeviceRegistrationWorkflowController;
use App\Modules\DoctorDevice\Controllers\DoctorDeviceWebAuthnController;
use App\Modules\DoctorDevice\Controllers\DoctorDeviceWebAuthnLoginController;
use App\Modules\FrontOfficeDevice\Controllers\FrontOfficeDeviceWebAuthnLoginController;
use App\Modules\Inventory\Controllers\GoodsReceiptController;
use App\Modules\Inventory\Controllers\InventoryActivityLogController;
use App\Modules\Inventory\Controllers\InventoryAlertController;
use App\Modules\Inventory\Controllers\InventoryAnalyticsController;
use App\Modules\Inventory\Controllers\InventoryBatchActionLogController;
use App\Modules\Inventory\Controllers\InventoryBatchController;
use App\Modules\Inventory\Controllers\InventoryBatchDisposalReportController;
use App\Modules\Inventory\Controllers\InventoryBatchDisposalRequestController;
use App\Modules\Inventory\Controllers\InventoryBatchMonthlyClosingPackController;
use App\Modules\Inventory\Controllers\InventoryDashboardController;
use App\Modules\Inventory\Controllers\InventoryExecutiveDashboardController;
use App\Modules\Inventory\Controllers\InventoryLocationController;
use App\Modules\Inventory\Controllers\InventoryReportController;
use App\Modules\Inventory\Controllers\InventoryStockController;
use App\Modules\Inventory\Controllers\LocationProductMinimumController;
use App\Modules\Inventory\Controllers\ProductCategoryController;
use App\Modules\Inventory\Controllers\ProductController as InventoryProductController;
use App\Modules\Inventory\Controllers\ProductImportController;
use App\Modules\Inventory\Controllers\ProductUnitController;
use App\Modules\Inventory\Controllers\PurchaseOrderController;
use App\Modules\Inventory\Controllers\PurchaseRequestController;
use App\Modules\Inventory\Controllers\PurchaseRequestWorkflowController;
use App\Modules\Inventory\Controllers\StockCardController;
use App\Modules\Inventory\Controllers\StockOpnameController;
use App\Modules\Inventory\Controllers\StockTransferController;
use App\Modules\Inventory\Controllers\SupplierController as InventorySupplierController;
use App\Modules\Invoice\Controllers\InvoiceController;
use App\Modules\Invoice\Controllers\PaymentController;
use App\Modules\LabCapacity\Controllers\LabCapacityConfigController;
use App\Modules\LabCapacity\Controllers\LabTechnicianCapacityController;
use App\Modules\LabOrder\Controllers\AttachmentController;
use App\Modules\LabOrder\Controllers\AttachmentDownloadController;
use App\Modules\LabOrder\Controllers\ExternalLabController;
use App\Modules\LabOrder\Controllers\LabCaseCandidateController;
use App\Modules\LabOrder\Controllers\LabDeliveryTaskController;
use App\Modules\LabOrder\Controllers\LabOperationalAnalyticsController;
use App\Modules\LabOrder\Controllers\LabOrderController;
use App\Modules\LabOrder\Controllers\LabPickupTaskController;
use App\Modules\LabOrder\Controllers\LabV2OrderController;
use App\Modules\LabOrder\Controllers\LabWorkflowEvidenceController;
use App\Modules\LabOrder\Controllers\LabWorkflowOperationalDashboardController;
use App\Modules\LabOrder\Controllers\LabWorkflowRequestController;
use App\Modules\LabService\Controllers\LabServiceController;
use App\Modules\LegacyImport\BatchPublish\Controllers\LegacyOdontogramBatchPublishController;
use App\Modules\LegacyImport\BatchPublish\Controllers\LegacyRmeBatchPublishController;
use App\Modules\LegacyImport\BatchReview\Controllers\LegacyOdontogramBatchReviewController;
use App\Modules\LegacyImport\BatchReview\Controllers\LegacyRmeBatchReviewController;
use App\Modules\LegacyImport\Completeness\Controllers\LegacyPatientArchiveCompletenessController;
use App\Modules\LegacyImport\Controllers\LegacyImportHubController;
use App\Modules\LegacyImport\Controllers\VisitBoundLegacyIngestionController;
use App\Modules\LegacyImport\MassUpload\Controllers\LegacyOdontogramMassUploadController;
use App\Modules\LegacyImport\MassUpload\Controllers\LegacyRmeMassUploadController;
use App\Modules\LegacyOdontogram\Controllers\LegacyOdontogramImportController;
use App\Modules\LegacyOdontogram\Controllers\LegacyOdontogramRecordController;
use App\Modules\LegacyRme\Controllers\LegacyRmeImportController;
use App\Modules\LegacyRme\Controllers\LegacyRmeMigrationOperationsController;
use App\Modules\LegacyRme\Controllers\LegacyRmeRecordController;
use App\Modules\MedicalRecord\Controllers\ClinicalDiagnosisController;
use App\Modules\MedicalRecord\Controllers\DiagnosisRolloutController;
use App\Modules\MedicalRecord\Controllers\MedicalRecordController;
use App\Modules\MedicalRecord\Controllers\MedicalRecordDiagnosisController;
use App\Modules\MedicalRecord\Controllers\MedicalRecordHandwritingController;
use App\Modules\MedicalRecord\Controllers\MedicalRecordHandwritingImageController;
use App\Modules\Observability\Controllers\ObservabilityConsoleController;
use App\Modules\Odontogram\Controllers\OdontogramController;
use App\Modules\Patient\Controllers\LegacyPatientImportController;
use App\Modules\Patient\Controllers\PatientAuditController;
use App\Modules\Patient\Controllers\PatientController;
use App\Modules\Patient\Controllers\PatientDocumentController;
use App\Modules\PatientMerge\Controllers\PatientMergeCaseController;
use App\Modules\PatientMerge\Controllers\PatientMergeHistoryController;
use App\Modules\PatientMerge\Controllers\PatientMergeOverviewController;
use App\Modules\PatientMerge\Controllers\PatientMergeReviewController;
use App\Modules\PaymentMethod\Controllers\PaymentMethodController;
use App\Modules\PerformedTreatment\Controllers\RmePerformedTreatmentController;
use App\Modules\Prescription\Controllers\RmePrescriptionCanvasController;
use App\Modules\Prescription\Controllers\RmePrescriptionController;
use App\Modules\Production\Controllers\AssignmentController as ProductionAssignmentController;
use App\Modules\Production\Controllers\ProductionStepController;
use App\Modules\Production\Controllers\ProductionWorkflowController;
use App\Modules\Production\Controllers\WorkLogController;
use App\Modules\QualityControl\Controllers\ChecklistController as QcChecklistController;
use App\Modules\QualityControl\Controllers\QualityControlController;
use App\Modules\QualityControl\Controllers\RemakeController as QcRemakeController;
use App\Modules\Reporting\Controllers\DashboardController as ReportingDashboardController;
use App\Modules\Reporting\Controllers\ExportReportController;
use App\Modules\Reporting\Controllers\ReportController;
use App\Modules\RmeAmendment\Controllers\RmeAmendmentController;
use App\Modules\RmeDashboard\Controllers\RmeDashboardController;
use App\Modules\RmeInvoice\Controllers\DoctorPerformanceReportController;
use App\Modules\RmeInvoice\Controllers\RmeBillingDisputeController;
use App\Modules\RmeInvoice\Controllers\RmeBillingDisputeReviewerController;
use App\Modules\RmeInvoice\Controllers\RmeInvoiceController;
use App\Modules\RmeInvoice\Controllers\RmeInvoiceCorrectionController;
use App\Modules\RmeInvoice\Controllers\RmePaymentController;
use App\Modules\RmeInvoice\Controllers\RmeReceivableFollowUpController;
use App\Modules\RmeInvoice\Controllers\RmeRefundRequestController;
use App\Modules\RmeInvoice\Controllers\RmeRefundSettlementController;
use App\Modules\RmeInvoice\Controllers\RmeReportController;
use App\Modules\RmeInvoice\Controllers\RmeZeroValueClosureController;
use App\Modules\RmeOnlineContext\Controllers\BranchChangeRequestController;
use App\Modules\RmeOnlineContext\Controllers\OnlineContextController;
use App\Modules\Satusehat\Controllers\SatusehatBranchGovernanceController;
use App\Modules\Satusehat\Controllers\SatusehatBranchReadinessController;
use App\Modules\Satusehat\Controllers\SatusehatChangeControlController;
use App\Modules\Satusehat\Controllers\SatusehatDentalController;
use App\Modules\Satusehat\Controllers\SatusehatDiagnosisAdoptionController;
use App\Modules\Satusehat\Controllers\SatusehatIdentifierController;
use App\Modules\Satusehat\Controllers\SatusehatInternalPilotController;
use App\Modules\Satusehat\Controllers\SatusehatMappingController;
use App\Modules\Satusehat\Controllers\SatusehatMultiBranchReadinessController;
use App\Modules\Satusehat\Controllers\SatusehatReadinessController;
use App\Modules\Satusehat\Controllers\SatusehatRemediationController;
use App\Modules\Satusehat\Controllers\SatusehatRolloutWaveController;
use App\Modules\Satusehat\Controllers\SatusehatSubmissionController;
use App\Modules\Satusehat\Controllers\SatusehatUatController;
use App\Modules\Tariff\Controllers\TariffController;
use App\Modules\Technician\Controllers\TechnicianController;
use App\Modules\Treatment\Controllers\TreatmentController;
use App\Modules\TreatmentCategory\Controllers\TreatmentCategoryController;
use App\Modules\User\Controllers\UserController;
use App\Modules\WaReminderTemplate\Controllers\WaReminderTemplateController;
use App\Support\Routing\DatabaseRouteKey;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route('login');
});

// LB-1 — minimal, unauthenticated health endpoint for load balancer checks.
if (config('load_balancer.health_endpoint_enabled')) {
    Route::get(config('load_balancer.health_endpoint_path', '/health/lb'), LoadBalancerHealthController::class)
        ->name('health.lb');
}

// ENT-8 — Observability & Health Check Pack: minimal, unauthenticated,
// non-sensitive liveness/readiness endpoints. GET only; no PII/secret output.
if (config('health_check.enabled', true)) {
    if (config('health_check.liveness.enabled', true)) {
        Route::get(config('health_check.liveness.path', '/health/live'), [HealthCheckController::class, 'live'])
            ->name('health.live');
    }

    if (config('health_check.readiness.enabled', true)) {
        Route::get(config('health_check.readiness.path', '/health/ready'), [HealthCheckController::class, 'ready'])
            ->name('health.ready');
    }
}

Route::get('/dashboard', [HomeDashboardController::class, 'index'])
    ->middleware(['auth', 'verified', 'permission:view dashboard|view_owner_dashboard'])
    ->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    // SECURITY-F2: no self-service account deletion. Hard-deleting a user nulls
    // clinical attribution and cascades audit trails; an administrator
    // deactivates an account instead (Settings -> Users).

    // LAB-WORKFLOW-V2 Phase 5 — in-app notification inbox (strictly self-scoped).
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'read'])->name('notifications.read');
});

/*
|--------------------------------------------------------------------------
| Sprint 1 — User & Access Management (Settings)
|--------------------------------------------------------------------------
| Access is gated per-permission via Spatie's permission middleware.
*/
Route::middleware('auth')->prefix('settings')->name('settings.')->group(function () {
    // User Management (TASK-0101, TASK-0104)
    Route::middleware('permission:manage users')->group(function () {
        Route::resource('users', UserController::class)->except(['show']);
        Route::patch('users/{user}/activate', [UserController::class, 'activate'])->name('users.activate');
        Route::patch('users/{user}/deactivate', [UserController::class, 'deactivate'])->name('users.deactivate');
    });

    // Role Management + Permission Assignment (TASK-0102, TASK-0103)
    Route::resource('roles', RoleController::class)
        ->except(['show'])
        ->middleware('permission:manage roles');

    // Permission listing (TASK-0103)
    Route::get('permissions', [PermissionController::class, 'index'])
        ->name('permissions.index')
        ->middleware('permission:manage permissions');

    /*
    |----------------------------------------------------------------------
    | Sprint 2 — Master Data
    |----------------------------------------------------------------------
    */
    // Clinics (TASK-0201)
    Route::middleware('permission:manage clinics')->group(function () {
        Route::resource('clinics', ClinicController::class)->except(['show']);
        Route::patch('clinics/{clinic}/activate', [ClinicController::class, 'activate'])->name('clinics.activate');
        Route::patch('clinics/{clinic}/deactivate', [ClinicController::class, 'deactivate'])->name('clinics.deactivate');
    });

    // FEATURE-DOCTOR-ACCOUNT-PERFORMANCE-INCOME-LINKAGE-1 — Relasi Akun Dokter.
    // Declared before the doctors resource so the static `account-links` segment
    // is never shadowed by a wildcard doctor route. Gated by its own narrower
    // permission: `manage doctors` alone must not confer the right to decide
    // which account can read which doctor's history and income.
    Route::middleware('permission:manage_doctor_account_links')
        ->prefix('doctors/account-links')
        ->name('doctors.account-links.')
        ->group(function () {
            Route::get('/', [DoctorAccountLinkController::class, 'index'])->name('index');
            Route::post('{doctor}', [DoctorAccountLinkController::class, 'store'])->name('store')
                ->where('doctor', DatabaseRouteKey::PATTERN);
            Route::delete('{doctor}', [DoctorAccountLinkController::class, 'destroy'])->name('destroy')
                ->where('doctor', DatabaseRouteKey::PATTERN);
        });

    // Doctors (TASK-0202)
    //
    // DMS-RME-REVISION-PROGRAM-4 / R-23 — `{doctor}` binds mst_doctors.id
    // (bigint, implicit binding). Unconstrained, a non-key segment reached
    // `where "id" = '<segment>'` and PostgreSQL answered 22P02/22003 (HTTP
    // 500 plus an ERROR line) for ANY signed-in account, because binding runs
    // before the permission middleware; a leading-zero alias opened, updated
    // or deactivated a real doctor. `doctor` is a generic name, so it is
    // constrained per route with DatabaseRouteKey::PATTERN (rule 222 §1.6).
    Route::middleware('permission:manage doctors')->group(function () {
        Route::resource('doctors', DoctorController::class)->except(['show'])
            ->where(['doctor' => DatabaseRouteKey::PATTERN]);
        Route::patch('doctors/{doctor}/activate', [DoctorController::class, 'activate'])->name('doctors.activate')
            ->where('doctor', DatabaseRouteKey::PATTERN);
        Route::patch('doctors/{doctor}/deactivate', [DoctorController::class, 'deactivate'])->name('doctors.deactivate')
            ->where('doctor', DatabaseRouteKey::PATTERN);
    });

    // Patients (TASK-0203)
    Route::middleware('permission:manage patients')->group(function () {
        // Sprint 62.3 — Legacy RME Patient Batch Import (staging + preview + commit).
        // Declared before the resource so the static `import` segment is not
        // shadowed by any wildcard patient route.
        Route::prefix('patients/import')->name('patients.import.')->group(function () {
            Route::get('/', [LegacyPatientImportController::class, 'index'])->name('index');
            Route::get('template', [LegacyPatientImportController::class, 'template'])->name('template');
            Route::post('/', [LegacyPatientImportController::class, 'store'])->name('store');
            Route::get('{batch}', [LegacyPatientImportController::class, 'show'])->name('show');
            Route::get('{batch}/errors', [LegacyPatientImportController::class, 'errors'])->name('errors');
            // Rule 244 §4 (plan default 4) — the commit stores typed Nomor RM:
            // paper-card permission only (Supervisor RME; Super Admin via '*').
            Route::post('{batch}/commit', [LegacyPatientImportController::class, 'commit'])->name('commit')
                ->middleware('permission:register_patient_paper_card_rm');
            Route::post('{batch}/rollback', [LegacyPatientImportController::class, 'rollback'])->name('rollback');
            Route::delete('{batch}', [LegacyPatientImportController::class, 'destroy'])->name('destroy');
        });

        // DMS-RME-REVISION-PROGRAM-4 / R-17 — `{patient}` binds mst_patients.id
        // (bigint, implicit binding). Unconstrained, a non-key segment (a
        // pasted Nomor RM, `abc`) reached `where "id" = '<segment>'`: PostgreSQL
        // 22P02/22003, HTTP 500 plus an ERROR line, for any signed-in account
        // (binding runs before `permission:manage patients`); a leading-zero
        // alias opened, updated or deactivated a real patient. `patient` is a
        // generic name (the oversight route resolves it as an `int`), so each
        // route takes DatabaseRouteKey::PATTERN, never a global pattern.
        Route::resource('patients', PatientController::class)->except(['show'])
            ->where(['patient' => DatabaseRouteKey::PATTERN]);
        Route::patch('patients/{patient}/activate', [PatientController::class, 'activate'])->name('patients.activate')
            ->where('patient', DatabaseRouteKey::PATTERN);
        Route::patch('patients/{patient}/deactivate', [PatientController::class, 'deactivate'])->name('patients.deactivate')
            ->where('patient', DatabaseRouteKey::PATTERN);

        // Sprint 61.1 — Direct KTP Scanner Capture & Compression.
        // Temp upload (patient may not exist yet) + private document access.
        Route::post('patients/ktp-scan/upload-temp', [PatientDocumentController::class, 'uploadTemp'])
            ->middleware('throttle:ktp-scan')
            ->name('patients.ktp-scan.upload-temp');
        // REVISION-REGISTRATION-KTP-CAMERA-OCR-1 — parse OCR text read in the
        // browser into validated suggestions. Writes nothing.
        Route::post('patients/ktp-scan/parse-ocr', [PatientDocumentController::class, 'parseOcr'])
            ->middleware('throttle:ktp-scan')
            ->name('patients.ktp-scan.parse-ocr');
        // SECURITY-PATIENT-KTP-ARCHIVE-BRANCH-ISOLATION-1 — `manage patients`
        // admits the request; the per-document, per-branch decision is made in
        // the controller by PatientDocumentAccessService (404 when refused).
        // Throttled so a denied-request loop cannot flood the audit trail.
        // Both keys are database keys: on PostgreSQL a non-numeric `{patient}`
        // (e.g. a Nomor RM) would reach `where id = '…'` and fail the bigint
        // cast with a 500 that writes the RM into the error log; constrained,
        // it never matches and answers 404 like any other unknown document.
        //
        // DMS-RME-REVISION-PROGRAM-4 / R-17, R-18 — these carried
        // `whereNumber` (`[0-9]+`), which still admitted a number beyond bigint
        // (22003: HTTP 500 plus an ERROR line) and a leading-zero alias that
        // streamed — and on DELETE removed — a real KTP image under a
        // non-canonical URL. Both now take DatabaseRouteKey::PATTERN
        // (mst_patients.id, mst_patient_documents.id, both bigint).
        Route::get('patients/{patient}/documents/{document}', [PatientDocumentController::class, 'show'])
            ->where(['patient' => DatabaseRouteKey::PATTERN, 'document' => DatabaseRouteKey::PATTERN])
            ->middleware('throttle:patient-document')
            ->name('patients.documents.show');
        Route::delete('patients/{patient}/documents/{document}', [PatientDocumentController::class, 'destroy'])
            ->where(['patient' => DatabaseRouteKey::PATTERN, 'document' => DatabaseRouteKey::PATTERN])
            ->middleware('throttle:patient-document')
            ->name('patients.documents.destroy');
    });

    // DMS-RME-COMPREHENSIVE-CLOSURE-1 / memo M4.1 (rule 244 §4.3, PR-3b; owner
    // decision 2026-11-17, "PAPER-CARD REASON: store text, restricted") — the
    // stored paper-card reasons. Deliberately OUTSIDE `manage patients`: the
    // Owner reads them without managing patients. The read permission is on the
    // route, the policy and the service (CG-06); `private, no-store` because the
    // note may carry personal data; the per-patient page answers 404 outside the
    // reader's working-branch scope (CG-05). `{patient}` is mst_patients.id
    // (rule 222: DatabaseRouteKey::PATTERN per route). Rule 244 §5.3 (owner
    // decision 2026-11-17) — the per-patient page also shows the open no-phone
    // exception note, under the same three layers.
    Route::middleware(['permission:view_patient_rm_paper_card_reasons', 'cache.headers:private;no_store;max_age=0'])->group(function () {
        Route::get('patients/paper-card-registrations', [PatientController::class, 'paperCardRegistrations'])
            ->name('patients.paper-card-registrations.index');
        // PR-3b review B3 — a soft-deleted patient keeps its reason (and the
        // list links to it), so the binding includes trashed rows; the branch
        // scope is unchanged.
        Route::get('patients/{patient}/paper-card-registrations', [PatientController::class, 'paperCardRegistrationsForPatient'])
            ->where('patient', DatabaseRouteKey::PATTERN)
            ->withTrashed()
            ->name('patients.paper-card-registrations.show');
    });

    // FEATURE-LEGACY-IMPORT-HUB-1 — Import Data Legacy (the landing page).
    //
    // ONE read-only page over the three legacy importers below it. It reports
    // status, the daily ceiling, what has been used today and what is left; it
    // decides nothing. The authoritative ceiling is taken inside the
    // transaction that writes each record, never from anything rendered here.
    //
    // The middleware accepts the union of the three capabilities' own view
    // permissions, so the hub can never be reached by an actor who could not
    // already reach at least one importer. It grants no authority of its own —
    // the controller re-checks reachability, and every card is rendered from
    // the actor's own server-resolved branch scope.
    Route::get('legacy-imports', [LegacyImportHubController::class, 'index'])
        ->name('legacy-imports.index')
        ->middleware('permission:manage patients|view_legacy_rme_imports|create_legacy_rme_imports|view_legacy_odontogram_imports|create_legacy_odontogram_imports');

    // FEATURE-LEGACY-PATIENT-DOCUMENT-COMPLETENESS-1 — Kelengkapan Arsip Pasien
    // Legacy.
    //
    // ONE read-only GET, and that is the whole module. There is no store,
    // update, destroy, review, publish, void or cancel route anywhere in it:
    // the page monitors legacy lifecycles and has no authority over any of
    // them. A test asserts that this remains the only route it registers.
    //
    // A DEDICATED PERMISSION, NOT A REUSED ONE. The intake permissions
    // (`view_legacy_*_imports`) are held by every branch upload operator, so
    // reusing one would decide this page's audience as a side effect of who may
    // upload. `view_legacy_patient_archive_completeness` grants reading this
    // report and nothing else — notably no upload, review, publish, void or
    // wave governance — and it is deliberately absent from every
    // GOVERNANCE_PERMISSIONS list so granting it can never widen a branch
    // scope.
    //
    // THE NAME SHARES NO PREFIX WITH ITS SIBLINGS, ON PURPOSE. The hub's
    // sidebar entry marks itself active with
    // `routeIs('settings.legacy-imports.*')`, so naming this page
    // `settings.legacy-imports.patient-completeness` would highlight BOTH menu
    // entries whenever an operator was on this one — the same active-state
    // collision the mass-upload sprint had to avoid for `legacy-imports.mass.*`.
    // `settings.legacy-patient-completeness.*` cannot collide with any of them.
    //
    // A sibling path rather than a nested one also matches how "Upload Legacy
    // Pasien" already sits in this nav group under `settings.patients.import.*`:
    // the group is a menu, not a URL hierarchy.
    Route::get('legacy-patient-completeness', [LegacyPatientArchiveCompletenessController::class, 'index'])
        ->name('legacy-patient-completeness.index')
        ->middleware('permission:view_legacy_patient_archive_completeness');

    // LEGACY-RME-PDF-1B — Impor Arsip RME Lama (historical PDF archive).
    //
    // Deliberately its OWN group rather than nested inside `manage patients`:
    // 1A defines the five named legacy permissions as THE boundary for this
    // capability, and inheriting a second, unrelated requirement would make
    // those permissions insufficient on their own.
    //
    // The controller independently re-checks the feature flag (OFF by default,
    // so the surface 404s) and the policy (which adds the per-row branch scope)
    // on every action. `create` is declared before the numeric `{import}`
    // routes so the static segment is never captured as an id.
    //
    // DMS-RME-REVISION-PROGRAM-4 / R-16 — `{import}` is an `int` argument
    // looked up as stg_rme_legacy_imports.id (bigint). `whereNumber` admitted
    // a number beyond PHP's integer (TypeError: HTTP 500 plus an ERROR line)
    // and a leading-zero alias that opened, retried or cancelled a real
    // import, so each route reuses DatabaseRouteKey::PATTERN (rule 222 §1.6:
    // `import` is a generic name, constrained per route, never globally).
    Route::prefix('rme/legacy-imports')->name('rme.legacy-imports.')->group(function () {
        Route::get('/', [LegacyRmeImportController::class, 'index'])
            ->name('index')
            ->middleware('permission:view_legacy_rme_imports|create_legacy_rme_imports');

        Route::get('create', [LegacyRmeImportController::class, 'create'])
            ->name('create')
            ->middleware('permission:create_legacy_rme_imports');

        Route::post('/', [LegacyRmeImportController::class, 'store'])
            ->name('store')
            ->middleware('permission:create_legacy_rme_imports');

        Route::middleware('permission:view_legacy_rme_imports|create_legacy_rme_imports')->group(function () {
            Route::get('{import}', [LegacyRmeImportController::class, 'show'])->name('show')->where('import', DatabaseRouteKey::PATTERN);
            Route::get('{import}/status', [LegacyRmeImportController::class, 'status'])->name('status')->where('import', DatabaseRouteKey::PATTERN);
            // Rule 243 §2.10 residual 2 — the Doctor source refusal, before the lookup.
            Route::get('{import}/source', [LegacyRmeImportController::class, 'source'])->middleware('clinical-print.doctor-deny:legacy-rme-import.source')->name('source')->where('import', DatabaseRouteKey::PATTERN);
            Route::get('{import}/pages/{page}', [LegacyRmeImportController::class, 'page'])->name('pages.show')->where('import', DatabaseRouteKey::PATTERN)->where('page', DatabaseRouteKey::PAGE_NUMBER_PATTERN);
        });

        Route::middleware('permission:create_legacy_rme_imports')->group(function () {
            Route::post('{import}/retry', [LegacyRmeImportController::class, 'retry'])->name('retry')->where('import', DatabaseRouteKey::PATTERN);
            Route::post('{import}/cancel', [LegacyRmeImportController::class, 'cancel'])->name('cancel')->where('import', DatabaseRouteKey::PATTERN);
        });

        // LEGACY-RME-PDF-1C — review-before-publish. Each stage carries its own
        // named permission so reviewing and publishing are separable duties;
        // the policy then adds the per-row branch scope and the 1A transition
        // gate (PUBLISHED is only reachable from REVIEWED).
        Route::post('{import}/review', [LegacyRmeImportController::class, 'review'])
            ->name('review')
            ->where('import', DatabaseRouteKey::PATTERN)
            ->middleware('permission:review_legacy_rme_imports');

        Route::post('{import}/publish', [LegacyRmeImportController::class, 'publish'])
            ->name('publish')
            ->where('import', DatabaseRouteKey::PATTERN)
            ->middleware('permission:publish_legacy_rme_imports');
    });

    // FIX-04b — Impor Arsip Odontogram Lama (historical paper odontogram chart).
    //
    // Its OWN group and its OWN permissions, deliberately parallel to (never
    // nested inside) the legacy RME intake group above: the two capabilities
    // are independent, so holding one must never imply the other.
    //
    // Declared inside the `settings` prefix/name group, so these resolve to
    // /settings/rme/legacy-odontograms/* under settings.rme.legacy-odontograms.*.
    //
    // The controller independently re-checks the feature flag (OFF by default,
    // so the whole surface 404s) and the policy (which adds the per-row branch
    // scope) on every action. `create` is declared before the numeric
    // `{import}` routes so the static segment is never captured as an id.
    // `{import}` (stg_odontogram_legacy_imports.id, bigint) takes
    // DatabaseRouteKey::PATTERN for the same reason as the group above (R-16).
    Route::prefix('rme/legacy-odontograms')->name('rme.legacy-odontograms.')->group(function () {
        Route::get('/', [LegacyOdontogramImportController::class, 'index'])
            ->name('index')
            ->middleware('permission:view_legacy_odontogram_imports|create_legacy_odontogram_imports');

        Route::get('create', [LegacyOdontogramImportController::class, 'create'])
            ->name('create')
            ->middleware('permission:create_legacy_odontogram_imports');

        Route::post('/', [LegacyOdontogramImportController::class, 'store'])
            ->name('store')
            ->middleware('permission:create_legacy_odontogram_imports');

        Route::middleware('permission:view_legacy_odontogram_imports|create_legacy_odontogram_imports')->group(function () {
            Route::get('{import}', [LegacyOdontogramImportController::class, 'show'])->name('show')->where('import', DatabaseRouteKey::PATTERN);
            Route::get('{import}/pages/{page}', [LegacyOdontogramImportController::class, 'page'])->name('pages.show')->where('import', DatabaseRouteKey::PATTERN)->where('page', DatabaseRouteKey::PAGE_NUMBER_PATTERN);
        });

        Route::middleware('permission:create_legacy_odontogram_imports')->group(function () {
            Route::post('{import}/retry', [LegacyOdontogramImportController::class, 'retry'])->name('retry')->where('import', DatabaseRouteKey::PATTERN);
            Route::post('{import}/cancel', [LegacyOdontogramImportController::class, 'cancel'])->name('cancel')->where('import', DatabaseRouteKey::PATTERN);
        });

        // Review and publish carry their own named permissions so the two
        // duties are separable; the policy then adds the per-row branch scope
        // and the transition gate (PUBLISHED is only reachable from REVIEWED).
        Route::post('{import}/review', [LegacyOdontogramImportController::class, 'review'])
            ->name('review')
            ->where('import', DatabaseRouteKey::PATTERN)
            ->middleware('permission:review_legacy_odontogram_imports');

        Route::post('{import}/publish', [LegacyOdontogramImportController::class, 'publish'])
            ->name('publish')
            ->where('import', DatabaseRouteKey::PATTERN)
            ->middleware('permission:publish_legacy_odontogram_imports');
    });

    // LEGACY-RME-PDF-ROLL-4 — Operasi Migrasi Arsip RME Lama.
    //
    // The control plane for a wave-based migration: register a wave, enroll the
    // approved branches, assign operators, set quotas, pause/resume/drain, and
    // sign a branch off against its reconciliation.
    //
    // Its own permissions, deliberately separate from the import lifecycle:
    // running a rollout is a governance duty, not an intake duty, and an owner
    // who wants oversight should be able to read this without gaining any
    // ability to upload, review or publish a clinical document.
    //
    // The static `waves` segment is declared before the numeric `{wave}` routes
    // so it is never captured as an id. The controller independently re-checks
    // the feature flag (404 while the capability is off) and the policy.
    /*
    |----------------------------------------------------------------------
    | FEATURE-LEGACY-RME-ODONTOGRAM-MASS-UPLOAD-1
    |----------------------------------------------------------------------
    |
    | Mass Upload Legacy RME and Mass Upload Legacy Odontogram.
    |
    | ADDITIVE. The single-upload surfaces above are untouched and remain the
    | right tool for a one-patient correction, a VOID replacement, a retry or a
    | small manual migration (§2).
    |
    | PERMISSIONS ARE REUSED, NOT WIDENED. Mass upload is the same act in bulk,
    | so it requires the same `create_legacy_*_imports` permission as creating
    | one document by hand. No mass-specific permission exists, because a role
    | grant to make a menu appear is how privilege creeps. Nothing here grants
    | review, publish or VOID — those stay on the individual document (§4, §32).
    |
    | THE ROUTE NAMES ARE DELIBERATELY DISJOINT from the single-upload ones.
    | The sidebar marks itself active with routeIs('...legacy-imports.*'), so
    | naming these `legacy-imports.mass.*` would light up the SINGLE upload menu
    | item while an operator was on a mass page (§35). `legacy-mass-imports` and
    | `legacy-mass-odontograms` share no prefix with their siblings.
    |
    | Static segments (`create`, `manifest-template`) are declared before the
    | `{batch}` routes so they are never captured as a batch uuid.
    */
    Route::prefix('rme/legacy-mass-imports')->name('rme.legacy-mass-imports.')->group(function () {
        Route::get('/', [LegacyRmeMassUploadController::class, 'index'])
            ->name('index')
            ->middleware('permission:create_legacy_rme_imports');

        Route::get('create', [LegacyRmeMassUploadController::class, 'create'])
            ->name('create')
            ->middleware('permission:create_legacy_rme_imports');

        Route::get('manifest-template', [LegacyRmeMassUploadController::class, 'manifestTemplate'])
            ->name('manifest-template')
            ->middleware('permission:create_legacy_rme_imports');

        Route::post('/', [LegacyRmeMassUploadController::class, 'store'])
            ->name('store')
            ->middleware('permission:create_legacy_rme_imports');

        Route::middleware('permission:create_legacy_rme_imports')->group(function () {
            Route::get('{batch}', [LegacyRmeMassUploadController::class, 'show'])->name('show');
            Route::get('{batch}/report', [LegacyRmeMassUploadController::class, 'report'])->name('report');
            Route::post('{batch}/confirm', [LegacyRmeMassUploadController::class, 'confirm'])->name('confirm');
            Route::post('{batch}/dispatch', [LegacyRmeMassUploadController::class, 'dispatchItems'])->name('dispatch');
            Route::post('{batch}/cancel', [LegacyRmeMassUploadController::class, 'cancel'])->name('cancel');
        });
    });

    Route::prefix('rme/legacy-mass-odontograms')->name('rme.legacy-mass-odontograms.')->group(function () {
        Route::get('/', [LegacyOdontogramMassUploadController::class, 'index'])
            ->name('index')
            ->middleware('permission:create_legacy_odontogram_imports');

        Route::get('create', [LegacyOdontogramMassUploadController::class, 'create'])
            ->name('create')
            ->middleware('permission:create_legacy_odontogram_imports');

        Route::get('manifest-template', [LegacyOdontogramMassUploadController::class, 'manifestTemplate'])
            ->name('manifest-template')
            ->middleware('permission:create_legacy_odontogram_imports');

        Route::post('/', [LegacyOdontogramMassUploadController::class, 'store'])
            ->name('store')
            ->middleware('permission:create_legacy_odontogram_imports');

        Route::middleware('permission:create_legacy_odontogram_imports')->group(function () {
            Route::get('{batch}', [LegacyOdontogramMassUploadController::class, 'show'])->name('show');
            Route::get('{batch}/report', [LegacyOdontogramMassUploadController::class, 'report'])->name('report');
            Route::post('{batch}/confirm', [LegacyOdontogramMassUploadController::class, 'confirm'])->name('confirm');
            Route::post('{batch}/dispatch', [LegacyOdontogramMassUploadController::class, 'dispatchItems'])->name('dispatch');
            Route::post('{batch}/cancel', [LegacyOdontogramMassUploadController::class, 'cancel'])->name('cancel');
        });
    });

    /*
    |--------------------------------------------------------------------------
    | FEATURE-LEGACY-BATCH-REVIEW-PUBLISH-1 (PR1) — batch review workspace
    |--------------------------------------------------------------------------
    |
    | ADDITIVE. The single-item review action on each archive above is untouched
    | and remains the right tool for one document, a re-check or a correction.
    |
    | PERMISSIONS ARE REUSED, NOT WIDENED. Batch review is the same act in bulk,
    | so it requires the same `review_legacy_*_imports` permission as reviewing
    | one document by hand. There is no batch-specific permission, because a
    | role grant that exists only to make a menu appear is how privilege creeps.
    | Nothing here grants create, publish or VOID.
    |
    | THE ROUTE NAMES ARE DELIBERATELY DISJOINT from both sibling families. The
    | sidebar marks itself active with routeIs('...legacy-imports.*') and
    | routeIs('...legacy-odontograms.*'), so `legacy-review-imports` and
    | `legacy-review-odontograms` share no prefix with either — being on a batch
    | review page must not light up the single-upload menu item.
    |
    | A session is addressed by UUID, never by numeric id, so the handle an
    | operator pastes around is not a guessable sequence. The session segment is
    | constrained to the uuid character class for the same reason.
    */
    Route::prefix('rme/legacy-review-imports')->name('rme.legacy-review-imports.')
        ->middleware('permission:review_legacy_rme_imports')
        ->group(function () {
            Route::get('/', [LegacyRmeBatchReviewController::class, 'index'])->name('index');
            Route::post('/', [LegacyRmeBatchReviewController::class, 'store'])->name('store');

            Route::get('{session}', [LegacyRmeBatchReviewController::class, 'show'])
                ->name('show')->where('session', '[0-9a-fA-F\-]{36}');
            Route::post('{session}/decide', [LegacyRmeBatchReviewController::class, 'decide'])
                ->name('decide')->where('session', '[0-9a-fA-F\-]{36}');
            Route::post('{session}/clear-triage', [LegacyRmeBatchReviewController::class, 'clearTriage'])
                ->name('clear-triage')->where('session', '[0-9a-fA-F\-]{36}');
            Route::post('{session}/submit', [LegacyRmeBatchReviewController::class, 'submit'])
                ->name('submit')->where('session', '[0-9a-fA-F\-]{36}');
            Route::post('{session}/abandon', [LegacyRmeBatchReviewController::class, 'abandon'])
                ->name('abandon')->where('session', '[0-9a-fA-F\-]{36}');
        });

    Route::prefix('rme/legacy-review-odontograms')->name('rme.legacy-review-odontograms.')
        ->middleware('permission:review_legacy_odontogram_imports')
        ->group(function () {
            Route::get('/', [LegacyOdontogramBatchReviewController::class, 'index'])->name('index');
            Route::post('/', [LegacyOdontogramBatchReviewController::class, 'store'])->name('store');

            Route::get('{session}', [LegacyOdontogramBatchReviewController::class, 'show'])
                ->name('show')->where('session', '[0-9a-fA-F\-]{36}');
            Route::post('{session}/decide', [LegacyOdontogramBatchReviewController::class, 'decide'])
                ->name('decide')->where('session', '[0-9a-fA-F\-]{36}');
            Route::post('{session}/clear-triage', [LegacyOdontogramBatchReviewController::class, 'clearTriage'])
                ->name('clear-triage')->where('session', '[0-9a-fA-F\-]{36}');
            Route::post('{session}/submit', [LegacyOdontogramBatchReviewController::class, 'submit'])
                ->name('submit')->where('session', '[0-9a-fA-F\-]{36}');
            Route::post('{session}/abandon', [LegacyOdontogramBatchReviewController::class, 'abandon'])
                ->name('abandon')->where('session', '[0-9a-fA-F\-]{36}');
        });

    /*
    |--------------------------------------------------------------------------
    | FEATURE-LEGACY-BATCH-REVIEW-PUBLISH-1 (PR2) — batch publish workspace
    |--------------------------------------------------------------------------
    |
    | ADDITIVE. The single-item publish action on each archive above is
    | untouched and remains the right tool for one document or a correction.
    |
    | PERMISSIONS ARE REUSED, NOT WIDENED (§13). Batch publish is the same act
    | in bulk, so it requires the same `publish_legacy_*_imports` permission as
    | publishing one document by hand. There is deliberately no batch-publish
    | super-permission: a grant that exists only to make a menu appear is how
    | privilege creeps. Nothing here grants create, review or VOID.
    |
    | THE ROUTE NAMES ARE DELIBERATELY DISJOINT from all three sibling families.
    | The sidebar marks itself active with routeIs('...legacy-imports.*'),
    | '...legacy-mass-imports.*' and '...legacy-review-imports.*', so
    | `legacy-publish-imports` and `legacy-publish-odontograms` share a prefix
    | with none of them — being on a batch publish page must not light up the
    | upload, mass-upload or review menu item.
    |
    | A run is addressed by UUID, never a numeric id, and the segment is
    | constrained to the uuid character class so the handle an operator pastes
    | around is not a guessable sequence.
    */
    Route::prefix('rme/legacy-publish-imports')->name('rme.legacy-publish-imports.')
        ->middleware('permission:publish_legacy_rme_imports')
        ->group(function () {
            Route::get('/', [LegacyRmeBatchPublishController::class, 'index'])->name('index');
            Route::post('/', [LegacyRmeBatchPublishController::class, 'store'])->name('store');

            Route::get('{run}', [LegacyRmeBatchPublishController::class, 'show'])
                ->name('show')->where('run', '[0-9a-fA-F\-]{36}');
            Route::post('{run}/select', [LegacyRmeBatchPublishController::class, 'select'])
                ->name('select')->where('run', '[0-9a-fA-F\-]{36}');
            Route::post('{run}/publish', [LegacyRmeBatchPublishController::class, 'publish'])
                ->name('publish')->where('run', '[0-9a-fA-F\-]{36}');
            Route::post('{run}/abandon', [LegacyRmeBatchPublishController::class, 'abandon'])
                ->name('abandon')->where('run', '[0-9a-fA-F\-]{36}');
        });

    Route::prefix('rme/legacy-publish-odontograms')->name('rme.legacy-publish-odontograms.')
        ->middleware('permission:publish_legacy_odontogram_imports')
        ->group(function () {
            Route::get('/', [LegacyOdontogramBatchPublishController::class, 'index'])->name('index');
            Route::post('/', [LegacyOdontogramBatchPublishController::class, 'store'])->name('store');

            Route::get('{run}', [LegacyOdontogramBatchPublishController::class, 'show'])
                ->name('show')->where('run', '[0-9a-fA-F\-]{36}');
            Route::post('{run}/select', [LegacyOdontogramBatchPublishController::class, 'select'])
                ->name('select')->where('run', '[0-9a-fA-F\-]{36}');
            Route::post('{run}/publish', [LegacyOdontogramBatchPublishController::class, 'publish'])
                ->name('publish')->where('run', '[0-9a-fA-F\-]{36}');
            Route::post('{run}/abandon', [LegacyOdontogramBatchPublishController::class, 'abandon'])
                ->name('abandon')->where('run', '[0-9a-fA-F\-]{36}');
        });

    Route::prefix('rme/migration-operations')->name('rme.migration-operations.')->group(function () {
        Route::get('/', [LegacyRmeMigrationOperationsController::class, 'index'])
            ->name('index')
            ->middleware('permission:view_legacy_rme_migration_operations|manage_legacy_rme_migration_operations');

        Route::post('waves', [LegacyRmeMigrationOperationsController::class, 'store'])
            ->name('store')
            ->middleware('permission:manage_legacy_rme_migration_operations');

        Route::get('waves/{wave}', [LegacyRmeMigrationOperationsController::class, 'show'])
            ->name('show')
            ->whereNumber('wave')
            ->middleware('permission:view_legacy_rme_migration_operations|manage_legacy_rme_migration_operations');

        // Approval carries its OWN permission so it can be held by someone who
        // does not manage the rollout — that separation is what the
        // approver-is-not-creator rule enforces on top of.
        Route::post('waves/{wave}/approve', [LegacyRmeMigrationOperationsController::class, 'approve'])
            ->name('approve')
            ->whereNumber('wave')
            ->middleware('permission:approve_legacy_rme_migration_wave');

        Route::middleware('permission:manage_legacy_rme_migration_operations')->group(function () {
            Route::post('waves/{wave}/activate', [LegacyRmeMigrationOperationsController::class, 'activate'])
                ->name('activate')->whereNumber('wave');

            Route::post('waves/{wave}/transition', [LegacyRmeMigrationOperationsController::class, 'transition'])
                ->name('transition')->whereNumber('wave');

            Route::post('waves/{wave}/branches/{branch}', [LegacyRmeMigrationOperationsController::class, 'updateBranch'])
                ->name('branches.update')->whereNumber('wave')->whereNumber('branch');

            Route::post('waves/{wave}/operators', [LegacyRmeMigrationOperationsController::class, 'assignOperator'])
                ->name('operators.assign')->whereNumber('wave');

            Route::post('waves/{wave}/operators/{assignment}/revoke', [LegacyRmeMigrationOperationsController::class, 'revokeOperator'])
                ->name('operators.revoke')->whereNumber('wave')->whereNumber('assignment');
        });
    });

    // Lab Services (TASK-0204)
    Route::middleware('permission:manage lab services')->group(function () {
        Route::resource('lab-services', LabServiceController::class)
            ->except(['show'])
            ->parameters(['lab-services' => 'labService']);
        Route::patch('lab-services/{labService}/activate', [LabServiceController::class, 'activate'])->name('lab-services.activate');
        Route::patch('lab-services/{labService}/deactivate', [LabServiceController::class, 'deactivate'])->name('lab-services.deactivate');
    });

    // Technicians (TASK-0205)
    Route::middleware('permission:manage technicians')->group(function () {
        Route::resource('technicians', TechnicianController::class)->except(['show']);
        Route::patch('technicians/{technician}/activate', [TechnicianController::class, 'activate'])->name('technicians.activate');
        Route::patch('technicians/{technician}/deactivate', [TechnicianController::class, 'deactivate'])->name('technicians.deactivate');
    });

    /*
    |----------------------------------------------------------------------
    | Sprint 19 — Clinic Master Data: Rooms (branch-scoped)
    |----------------------------------------------------------------------
    | Group gated by either permission; write actions are further restricted
    | to manage_clinic_master_data via ClinicRoomPolicy.
    */
    /*
    |----------------------------------------------------------------------
    | FEATURE-DOCTOR-TRUSTED-ANDROID-DEVICE-LOCK-1 Phase 2 — Device Dokter
    |----------------------------------------------------------------------
    | The clinic device registry a future Android Clinic App will enrol into.
    | CAPABILITY ONLY: nothing in the authentication path reads it, so an empty
    | registry can never lock a doctor out. Gated by dedicated permissions that
    | RoleSeeder grants to no role, so only Super Admin reaches it via the
    | global Gate::before. There is deliberately NO destroy route — trust is
    | withdrawn with `revoke`, never by deleting security history.
    */
    /*
    | DAENGTISIAMS-SUNU-FINAL-RELEASE-CANDIDATE-1 / D11 — the registration half,
    | opened to the filing authority (`register_doctor_devices`, Supervisor RME).
    |
    | Split into its own group rather than widening the management group below,
    | so the filer cannot even REACH credential enrolment, the lifecycle
    | actions, the Android pairing approval or the metadata editor. The
    | policies would refuse them anyway; this makes the route layer say so too,
    | instead of leaving a single permission list as the only thing standing
    | between a filer and the trust decisions.
    |
    | Filing produces a PENDING_APPROVAL row, which `DoctorAppLoginGate`
    | refuses at its first check, so nothing here admits a device to service.
    */
    Route::middleware('permission:view_doctor_devices|manage_doctor_devices|register_doctor_devices')->group(function () {
        Route::resource('doctor-devices', DoctorDeviceController::class)
            ->only(['index', 'create', 'store', 'show'])
            ->parameters(['doctor-devices' => 'doctorDevice']);
    });

    Route::middleware('permission:view_doctor_devices|manage_doctor_devices')->group(function () {
        // Metadata editing stays with management: renaming or re-branching a
        // trusted tablet is a change to a device already in service.
        Route::resource('doctor-devices', DoctorDeviceController::class)
            ->only(['edit', 'update'])
            ->parameters(['doctor-devices' => 'doctorDevice']);

        // D11 — the second party's admission of a filed tablet.
        Route::post('doctor-devices/{doctorDevice}/approve-registration', [DoctorDeviceController::class, 'approveRegistration'])
            ->name('doctor-devices.approve-registration');

        Route::post('doctor-devices/{doctorDevice}/disable', [DoctorDeviceController::class, 'disable'])
            ->name('doctor-devices.disable');
        Route::post('doctor-devices/{doctorDevice}/reactivate', [DoctorDeviceController::class, 'reactivate'])
            ->name('doctor-devices.reactivate');
        Route::post('doctor-devices/{doctorDevice}/revoke', [DoctorDeviceController::class, 'revoke'])
            ->name('doctor-devices.revoke');

        // Phase 3 — Android pairing approval lives on the SAME device surface,
        // never a second admin screen.
        Route::post('doctor-device-enrollments/{enrollment}/approve', [DoctorDeviceController::class, 'approveEnrollment'])
            ->name('doctor-device-enrollments.approve');
        Route::post('doctor-device-enrollments/{enrollment}/reject', [DoctorDeviceController::class, 'rejectEnrollment'])
            ->name('doctor-device-enrollments.reject');

        /*
        | DOCTOR-PWA-WEBAUTHN-1 — browser enrolment, on the SAME device surface.
        |
        | Deliberately not a separate admin screen and deliberately not a
        | separate permission: the operator who may enrol a browser onto a
        | tablet is the operator who may create, approve, disable and revoke
        | that tablet. Registering a credential never changes a device's
        | status, so this cannot approve anything by itself.
        |
        | There is no destroy route, matching the device registry above: a
        | credential is revoked, never deleted, because deleting it would
        | delete the evidence of what was trusted and when.
        */
        Route::get('doctor-devices/{doctorDevice}/webauthn', [DoctorDeviceWebAuthnController::class, 'create'])
            ->name('doctor-devices.webauthn.create');
        Route::post('doctor-devices/{doctorDevice}/webauthn/options', [DoctorDeviceWebAuthnController::class, 'options'])
            ->name('doctor-devices.webauthn.options');
        Route::post('doctor-devices/{doctorDevice}/webauthn', [DoctorDeviceWebAuthnController::class, 'store'])
            ->name('doctor-devices.webauthn.store');
        Route::post('doctor-devices/{doctorDevice}/webauthn/{credential}/revoke', [DoctorDeviceWebAuthnController::class, 'revoke'])
            ->name('doctor-devices.webauthn.revoke');
    });

    /*
    |----------------------------------------------------------------------
    | DOCTOR-DEVICE-GUIDED-REGISTRATION-WORKFLOW-1 — Pendaftaran Device Dokter
    |----------------------------------------------------------------------
    | A GUIDE over the registry above, not a second copy of it. Every step but
    | one posts to the mutation route that already owns it — filing, metadata,
    | credential enrolment, revocation and registration approval are all the
    | existing endpoints, with their existing policies. Nothing here duplicates
    | a security-sensitive action.
    |
    | The ONE new mutation is `doctors` (step 4): it files PENDING authorization
    | requests with SOURCE_ADMIN so an operator no longer has to wait for a
    | doctor to produce one by attempting a login. It cannot approve them —
    | that stays in Approval Device Dokter behind
    | `manage_doctor_device_authorizations`.
    |
    | The read group admits the FILING authority too, because the workflow is
    | shared by both parties: Supervisor RME files a tablet, Super Admin enrols
    | and admits it. A filer who opens step 2 or 3 sees "Menunggu Super Admin",
    | and the underlying POSTs are unreachable to them at the route layer above
    | as well as at the policy.
    */
    Route::middleware('permission:view_doctor_devices|manage_doctor_devices|register_doctor_devices')
        ->prefix('doctor-device-registration')
        ->name('doctor-device-registration.')
        ->group(function () {
            Route::get('/', [DoctorDeviceRegistrationWorkflowController::class, 'index'])->name('index');
            Route::get('create', [DoctorDeviceRegistrationWorkflowController::class, 'create'])->name('create');

            // `whereNumber` so `create` above is never captured as a device id.
            Route::prefix('{registration}')->whereNumber('registration')->group(function () {
                Route::get('/', [DoctorDeviceRegistrationWorkflowController::class, 'show'])->name('show');
                Route::get('device', [DoctorDeviceRegistrationWorkflowController::class, 'device'])->name('device');
                Route::get('webauthn', [DoctorDeviceRegistrationWorkflowController::class, 'webauthn'])->name('webauthn');
                Route::get('approval', [DoctorDeviceRegistrationWorkflowController::class, 'approval'])->name('approval');
                Route::get('doctors', [DoctorDeviceRegistrationWorkflowController::class, 'doctors'])->name('doctors');
                Route::get('login-test', [DoctorDeviceRegistrationWorkflowController::class, 'loginTest'])->name('login-test');
                Route::get('readiness', [DoctorDeviceRegistrationWorkflowController::class, 'readiness'])->name('readiness');
                Route::get('complete', [DoctorDeviceRegistrationWorkflowController::class, 'complete'])->name('complete');
                Route::get('history', [DoctorDeviceRegistrationWorkflowController::class, 'history'])->name('history');

                // The only new mutation. Its own permission gate, because the
                // read group above deliberately admits the filing authority and
                // filing a tablet is not authorizing doctors onto one.
                Route::post('doctors', [DoctorDeviceRegistrationWorkflowController::class, 'storeDoctors'])
                    ->middleware('permission:manage_doctor_device_authorizations')
                    ->name('doctors.store');
            });
        });

    Route::middleware('permission:view_clinic_master_data|manage_clinic_master_data')->group(function () {
        Route::resource('clinic-rooms', ClinicRoomController::class)
            ->except(['show'])
            ->parameters(['clinic-rooms' => 'clinicRoom']);

        // Sprint 19 Phase 2 — Treatment master data (global, not branch-scoped).
        Route::resource('treatment-categories', TreatmentCategoryController::class)
            ->except(['show'])
            ->parameters(['treatment-categories' => 'treatmentCategory']);
        Route::resource('treatments', TreatmentController::class)
            ->except(['show']);

        // Sprint 19 Phase 3 — Tariff master data (branch-scoped pricing for treatments).
        Route::resource('tariffs', TariffController::class)
            ->except(['show']);

        // Sprint 19 Phase 4 — Payment Method master data (global, not branch-scoped).
        Route::resource('payment-methods', PaymentMethodController::class)
            ->except(['show'])
            ->parameters(['payment-methods' => 'paymentMethod']);

        // Sprint 19 Phase 5 — WA Reminder Template master data (global, not branch-scoped).
        Route::resource('wa-reminder-templates', WaReminderTemplateController::class)
            ->except(['show'])
            ->parameters(['wa-reminder-templates' => 'waReminderTemplate']);
    });

    /*
    |----------------------------------------------------------------------
    | Sprint 23 Phase 23.7 — Master Data Cabang (RME + Inventory branches)
    |----------------------------------------------------------------------
    | Read access via view_branch_master_data; write actions are further
    | restricted to manage_branch_master_data via BranchPolicy. Lab is global
    | and is intentionally not represented in branch master data.
    */
    Route::middleware('permission:view_branch_master_data|manage_branch_master_data')->group(function () {
        Route::resource('branches', BranchController::class)
            ->except(['show']);
    });
});

/*
|--------------------------------------------------------------------------
| Sprint 20 — RME: Clinic Visit Queue
|--------------------------------------------------------------------------
*/
// LEGACY-RME-PDF-1C — the published legacy archive itself.
//
// A published record belongs to the patient's CLINICAL history, so the viewer
// lives under /rme rather than under Master Data (which owns the intake side).
// Its own group, declared BEFORE the general `rme.` group, so `legacy-records`
// is never captured by another route's wildcard segment.
//
// Read-only by design: no update, no delete and no republish route exists. A
// published legacy record is immutable clinical evidence, and its source PDF
// and rendered pages stay private — these policy-gated streaming routes are the
// ONLY way to reach those bytes.
Route::middleware('auth')->prefix('rme/legacy-records')->name('rme.legacy-records.')->group(function () {
    // `permission:` is applied INSIDE the auth group, never chained alongside
    // it: a guest must be sent to the login screen, not told 403 by a
    // permission check that ran before authentication.
    // LEGACY-RME-PDF-1D — reading is open to the intake operator OR a clinical
    // reader (doctor). Neither implies the other and neither implies
    // review/publish/void; branch scope still decides WHICH records are
    // reachable, so a doctor only ever sees their own branch's archive.
    //
    // DMS-RME-REVISION-PROGRAM-3 / R-14, R-15 — `record` and `page` are
    // generic names, constrained per route: `{record}` with the bigint-key
    // pattern, `{page}` with the page-number pattern (int4 `page_number`).
    // `whereNumber` admitted an overflow (HTTP 500), a leading-zero alias that
    // opened a real archive or page, and an out-of-int4 page (22003, HTTP 500).
    Route::middleware('permission:view_legacy_rme_imports|view_legacy_rme_archive')->group(function () {
        Route::get('{record}', [LegacyRmeRecordController::class, 'show'])->name('show')->where('record', DatabaseRouteKey::PATTERN);
        // Rule 243 §2.10 residual 2 — `clinical-print.doctor-deny:<door>` refuses a
        // Doctor the source, print and export doors before the lookup (one 403
        // for an existing and a missing id); the controller still refuses after it.
        Route::get('{record}/source', [LegacyRmeRecordController::class, 'source'])->middleware('clinical-print.doctor-deny:legacy-rme.source')->name('source')->where('record', DatabaseRouteKey::PATTERN);
        Route::get('{record}/pages/{page}', [LegacyRmeRecordController::class, 'page'])->name('pages.show')->where('record', DatabaseRouteKey::PATTERN)->where('page', DatabaseRouteKey::PAGE_NUMBER_PATTERN);

        // Print is a Blade view for window.print(); export streams a dompdf
        // download. Both are GET reads of an archive the caller may already
        // open, and both refuse a VOIDed record exactly like `source`.
        Route::get('{record}/print', [LegacyRmeRecordController::class, 'print'])->middleware(['clinical-print.doctor-deny:legacy-rme.print', 'cache.headers:private;no_store;max_age=0'])->name('print')->where('record', DatabaseRouteKey::PATTERN);
        Route::get('{record}/export', [LegacyRmeRecordController::class, 'export'])->middleware(['clinical-print.doctor-deny:legacy-rme.export', 'cache.headers:private;no_store;max_age=0'])->name('export')->where('record', DatabaseRouteKey::PATTERN);
    });

    // Retracting is a state change with its own named permission — never
    // folded into the read group.
    Route::middleware('permission:void_legacy_rme_imports')->group(function () {
        Route::post('{record}/void', [LegacyRmeRecordController::class, 'void'])->name('void')->where('record', DatabaseRouteKey::PATTERN);
    });
});

// FIX-04b — the published legacy ODONTOGRAM archive itself.
//
// A published record belongs to the patient's CLINICAL history, so the viewer
// lives under /rme rather than under Master Data (which owns the intake side).
// Its own group, declared BEFORE the general `rme.` group, so `legacy-odontograms`
// is never captured by another route's wildcard segment.
//
// Read-only by design: no update, no delete and no republish route exists. A
// published legacy odontogram is immutable clinical evidence, and its source PDF
// and rendered pages stay private — these policy-gated streaming routes are the
// ONLY way to reach those bytes.
Route::middleware('auth')->prefix('rme/legacy-odontograms')->name('rme.legacy-odontograms.')->group(function () {
    // `permission:` is applied INSIDE the auth group, never chained alongside
    // it: a guest must be sent to the login screen, not told 403 by a
    // permission check that ran before authentication.
    //
    // Reading is open to the intake operator OR a clinical reader (doctor).
    // Neither implies the other and neither implies review/publish/void; branch
    // scope still decides WHICH records are reachable, and a doctor
    // additionally needs a real treating relationship with the patient.
    //
    // DMS-RME-REVISION-PROGRAM-3 / R-14, R-15 — same per-route constraints as
    // the legacy RME archive routes above.
    Route::middleware('permission:view_legacy_odontogram_imports|view_legacy_odontogram_archive')->group(function () {
        Route::get('{record}', [LegacyOdontogramRecordController::class, 'show'])->name('show')->where('record', DatabaseRouteKey::PATTERN);
        // Rule 243 §2.10 residual 2 — the Doctor source refusal, before the lookup.
        Route::get('{record}/source', [LegacyOdontogramRecordController::class, 'source'])->middleware('clinical-print.doctor-deny:legacy-odontogram.source')->name('source')->where('record', DatabaseRouteKey::PATTERN);
        Route::get('{record}/pages/{page}', [LegacyOdontogramRecordController::class, 'page'])->name('pages.show')->where('record', DatabaseRouteKey::PATTERN)->where('page', DatabaseRouteKey::PAGE_NUMBER_PATTERN);
    });

    // Retracting is a state change with its own named permission — never folded
    // into the read group.
    Route::middleware('permission:void_legacy_odontogram_records')->group(function () {
        Route::post('{record}/void', [LegacyOdontogramRecordController::class, 'void'])->name('void')->where('record', DatabaseRouteKey::PATTERN);
    });
});

Route::middleware('auth')->prefix('rme')->name('rme.')->group(function () {
    // Sprint 66.0 — Doctor/Admin online context (before permission gates).
    Route::get('online-context/select', [OnlineContextController::class, 'select'])
        ->name('online-context.select');
    Route::get('online-context/rooms', [OnlineContextController::class, 'rooms'])
        ->name('online-context.rooms');
    Route::post('online-context/doctor', [OnlineContextController::class, 'storeDoctor'])
        ->name('online-context.doctor');
    Route::post('online-context/admin-clinic', [OnlineContextController::class, 'storeAdminClinic'])
        ->name('online-context.admin-clinic');
    // RME-BRANCH-SUN4 — Perawat picks a Cabang RME the same way as Admin Klinik.
    Route::post('online-context/perawat', [OnlineContextController::class, 'storePerawat'])
        ->name('online-context.perawat');
    // FIX-CLINIC-OPS-BRANCH-CONTEXT-WA-1 (FIX-03) — cashier working branch context.
    Route::post('online-context/kasir', [OnlineContextController::class, 'storeKasir'])
        ->name('online-context.kasir');
    Route::post('online-context/offline', [OnlineContextController::class, 'offline'])
        ->name('online-context.offline');

    /*
     | FEATURE-DAILY-BRANCH-CONTEXT-LOCK-1 — working-branch change requests.
     |
     | Registered alongside the online-context routes and BEFORE the permission
     | gates, for the same reason those are: a Kasir or Admin Klinik who is
     | locked out of their intended branch must be able to reach the request
     | form without first satisfying a workspace permission they may not hold.
     |
     | Authorization is per action through BranchChangeRequestPolicy; the
     | approver actions additionally sit behind the `branch-change-request.approve`
     | gate, so the route boundary and the sidebar read the same definition.
     */
    Route::get('branch-change-requests/new', [BranchChangeRequestController::class, 'create'])
        ->name('branch-change-requests.create');
    Route::post('branch-change-requests', [BranchChangeRequestController::class, 'store'])
        ->name('branch-change-requests.store');
    Route::post('branch-change-requests/{branchChangeRequest}/cancel', [BranchChangeRequestController::class, 'cancel'])
        ->name('branch-change-requests.cancel')
        ->whereNumber('branchChangeRequest');

    Route::middleware('can:branch-change-request.approve')->group(function () {
        Route::get('branch-change-requests', [BranchChangeRequestController::class, 'index'])
            ->name('branch-change-requests.index');
        Route::post('branch-change-requests/{branchChangeRequest}/approve', [BranchChangeRequestController::class, 'approve'])
            ->name('branch-change-requests.approve')
            ->whereNumber('branchChangeRequest');
        Route::post('branch-change-requests/{branchChangeRequest}/reject', [BranchChangeRequestController::class, 'reject'])
            ->name('branch-change-requests.reject')
            ->whereNumber('branchChangeRequest');
    });

    /*
     | DOCTOR-ACCESS-SINGLE-SESSION-BRANCH-LOCK-1 — a doctor's permanent home
     | branch, temporary branch cover, and the approver's lease-release action.
     |
     | Placed here, immediately after the FEATURE-DAILY-BRANCH-CONTEXT-LOCK-1
     | block, for two reasons:
     |
     |  (a) BEFORE the `permission:view_clinic_visits|manage_clinic_visits`
     |      group opened below, because a doctor filing an assignment request
     |      may hold none of the workspace permissions — bouncing them off a
     |      permission they do not need would make the request surface
     |      unreachable for exactly the people it exists for;
     |  (b) authorization is per action through DoctorBranchLockRequestPolicy
     |      and DoctorBranchCoverPolicy, and every approver action additionally
     |      sits behind an explicit `permission:` gate, so the route boundary
     |      and the sidebar read one definition.
     |
     | ORDERING TRAP, the same one CLAUDE.md records for
     | `inventory.purchase-requests.workflow`: the literal-segment routes
     | (`doctor-branch-locks/new`, `doctor-branch-locks/requests/…`) are
     | declared BEFORE `doctor-branch-locks/{doctor}/release-session`, and that
     | `{doctor}` segment carries DatabaseRouteKey::PATTERN (digits only), so
     | the literal `requests` can never be captured as a doctor id.
     | DMS-RME-REVISION-PROGRAM-4 / R-23 replaced its `whereNumber`: `[0-9]+`
     | still admitted a number beyond bigint (22003, HTTP 500 plus an ERROR
     | line) and a leading-zero alias of a real doctor.
     |
     | These are `permission:` middlewares (the Spatie alias registered at
     | bootstrap/app.php), not `can:` gates: this sprint introduces permissions,
     | so there is nothing to define in RepositoryServiceProvider's $gates.
     */
    Route::get('doctor-branch-locks/new', [DoctorBranchLockController::class, 'create'])
        ->name('doctor-branch-locks.create');
    Route::post('doctor-branch-locks', [DoctorBranchLockController::class, 'store'])
        ->name('doctor-branch-locks.store');
    Route::post('doctor-branch-locks/requests/{doctorBranchLockRequest}/cancel', [DoctorBranchLockController::class, 'cancel'])
        ->name('doctor-branch-locks.cancel')
        ->whereNumber('doctorBranchLockRequest');

    // The queue is READ authority: an operator who may see the standing state —
    // including a lock that has silently stopped applying — need not be able to
    // decide anything.
    Route::middleware('permission:view_doctor_branch_locks|approve_doctor_branch_locks|manage_doctor_branch_locks')->group(function () {
        Route::get('doctor-branch-locks', [DoctorBranchLockController::class, 'index'])
            ->name('doctor-branch-locks.index');
    });

    // Filing on another doctor's behalf, and filing cover at all. Deliberately
    // separate from `approve_`: maker and checker are different permissions.
    Route::middleware('permission:manage_doctor_branch_locks')->group(function () {
        Route::get('doctor-branch-covers/new', [DoctorBranchLockController::class, 'coverCreate'])
            ->name('doctor-branch-covers.create');
        Route::post('doctor-branch-covers', [DoctorBranchLockController::class, 'coverStore'])
            ->name('doctor-branch-covers.store');
    });

    Route::middleware('permission:approve_doctor_branch_locks')->group(function () {
        Route::post('doctor-branch-locks/requests/{doctorBranchLockRequest}/approve', [DoctorBranchLockController::class, 'approve'])
            ->name('doctor-branch-locks.approve')
            ->whereNumber('doctorBranchLockRequest');
        Route::post('doctor-branch-locks/requests/{doctorBranchLockRequest}/reject', [DoctorBranchLockController::class, 'reject'])
            ->name('doctor-branch-locks.reject')
            ->whereNumber('doctorBranchLockRequest');
        Route::post('doctor-branch-covers/{doctorBranchCover}/approve', [DoctorBranchLockController::class, 'coverApprove'])
            ->name('doctor-branch-covers.approve')
            ->whereNumber('doctorBranchCover');
        Route::post('doctor-branch-covers/{doctorBranchCover}/reject', [DoctorBranchLockController::class, 'coverReject'])
            ->name('doctor-branch-covers.reject')
            ->whereNumber('doctorBranchCover');
    });

    // Withdrawing a cover is open to an approver at any time, and to the row's
    // own requester while it is still pending — DoctorBranchCoverPolicy::cancel
    // is the boundary; this middleware only keeps unrelated roles off the URL.
    Route::middleware('permission:approve_doctor_branch_locks|manage_doctor_branch_locks')->group(function () {
        Route::post('doctor-branch-covers/{doctorBranchCover}/cancel', [DoctorBranchLockController::class, 'coverCancel'])
            ->name('doctor-branch-covers.cancel')
            ->whereNumber('doctorBranchCover');
    });

    // Ruling P17 — ends a login session and NOTHING else. No device, no
    // authorization and no WebAuthn credential is touched, so it carries its
    // own permission rather than riding on the approval one.
    Route::middleware('permission:release_doctor_session_leases')->group(function () {
        Route::post('doctor-branch-locks/{doctor}/release-session', [DoctorBranchLockController::class, 'releaseSession'])
            ->name('doctor-branch-locks.release-session')
            ->where('doctor', DatabaseRouteKey::PATTERN);
    });

    /*
     * REVISION-DOCTOR-PWA-WEBAUTHN-ONLY-ACCESS-1 Stage 2 — break-glass.
     *
     * Its OWN permission, not folded into the device-authorization one:
     * admitting a doctor with no device proof is a strictly stronger act than
     * authorizing a device, so reusing that permission would have handed the
     * bypass to everyone who already holds it.
     *
     * The middleware keeps unrelated roles off the URL; the SERVICE is the
     * boundary and re-checks the same permission, so a caller that never
     * reaches a controller cannot file a grant either.
     */
    Route::middleware('permission:grant_doctor_break_glass_access')->group(function () {
        Route::get('doctor-break-glass', [DoctorBreakGlassController::class, 'index'])
            ->name('doctor-break-glass.index');

        Route::post('doctor-break-glass', [DoctorBreakGlassController::class, 'store'])
            ->name('doctor-break-glass.store');

        Route::post('doctor-break-glass/{grant}/revoke', [DoctorBreakGlassController::class, 'revoke'])
            ->name('doctor-break-glass.revoke')
            ->whereNumber('grant');
    });

    Route::middleware('permission:view_clinic_visits|manage_clinic_visits')->group(function () {
        // Sprint 58.4 — Standalone RME dashboard (replaces the Sprint 58.3
        // availability redirect). Aggregate KPI cards + RME shortcuts.
        Route::get('dashboard', [RmeDashboardController::class, 'index'])
            ->name('dashboard');

        Route::get('medical-records', [MedicalRecordController::class, 'index'])
            ->name('medical-records.index');

        // FEATURE-RME-MEDICAL-RECORDS-UNIFIED-NATIVE-LEGACY-1 — patient-keyed,
        // read-only workspace. Keyed by patient id (never a medical record id)
        // so a patient with only a published legacy archive can be opened.
        Route::get('medical-records/patients/{patientId}', [MedicalRecordController::class, 'patient'])
            ->name('medical-records.patients.show')
            ->whereNumber('patientId');

        // Sprint 58.6 — Doctor/Perawat treatment room worklist (room-assigned patients only).
        Route::middleware('permission:view_treatment_worklist')
            ->get('treatment-room-worklist', [ClinicVisitController::class, 'roomWorklist'])
            ->name('treatment-room-worklist.index');

        // Sprint 58.7 — Admin Klinik registered-patient queue (Antrian Pasien).
        Route::get('patient-queue', [ClinicVisitController::class, 'patientQueue'])
            ->name('patient-queue.index');

        Route::get('visits/patient-options', [ClinicVisitController::class, 'patientVisitOptions'])
            ->name('visits.patient-options');

        // REVISION-NEW-VISIT-PATIENT-SEARCH-COMBOBOX-1 — authorized, bounded
        // patient lookup for the single "Kunjungan Baru" combobox. Declared
        // before the visits resource so it is never captured as `visits/{id}`.
        // Authorization is the ClinicVisit `create` ability, applied in the
        // controller; branch scope is server-side and takes no request input.
        Route::get('visits/patient-search', [ClinicVisitController::class, 'patientSearch'])
            ->name('visits.patient-search');

        Route::get('visits/online-doctors', [ClinicVisitController::class, 'onlineDoctors'])
            ->name('visits.online-doctors');

        Route::resource('visits', ClinicVisitController::class)
            ->only(['index', 'create', 'store', 'show', 'edit', 'update'])
            ->parameters(['visits' => 'clinicVisit']);

        Route::middleware('permission:manage_clinic_visits')
            ->post('visits/{clinicVisit}/transition', [ClinicVisitController::class, 'transitionStatus'])
            ->name('visits.transition');

        // Sprint 58.6 — Admin Klinik assigns a treatment room to a queued visit.
        Route::middleware('permission:manage_clinic_visits')
            ->patch('visits/{clinicVisit}/room', [ClinicVisitController::class, 'assignRoom'])
            ->name('visits.assign-room');

        /*
         | REVISION-LEGACY-VISIT-BOUND-PREVERIFIED-INGESTION-1 — Arsip Legacy,
         | opened from a REAL VISIT (point-of-visit migration).
         |
         | Nested under `visits/{clinicVisit}` on purpose: the visit is not a
         | filter the client may drop, it is the route itself. There is no
         | variant of these endpoints that works without one, which is what
         | makes "no real visit, no preverified ingestion" structural rather
         | than a check someone could forget.
         |
         | THE NARROW PERMISSION IS ADDITIONAL, NOT ALTERNATIVE. These sit
         | inside the surrounding `view_clinic_visits|manage_clinic_visits`
         | group AND require `verify_legacy_dates_at_ingestion`, and the
         | FormRequest separately requires `create` on the archive model. A
         | holder of any one of the three still gets nothing.
         |
         | Deliberately absent: any review, publish, finalize or void action.
         | LEGACY-RME-SOD-1 stays armed and the uploader never certifies their
         | own document — the checker uses the existing archive screens.
         */
        // DMS-RME-REVISION-PROGRAM-1 / R-01 — `{clinicVisit}` is constrained
        // globally by App\Support\Routing\DatabaseRouteKey. These routes used
        // to add `->whereNumber('clinicVisit')` (`[0-9]+`), which OVERRIDES the
        // global pattern and still admits a number beyond bigint (a 500 on
        // PostgreSQL); a second, looser authority is how that gap survived.
        Route::middleware('permission:verify_legacy_dates_at_ingestion')->group(function () {
            Route::get('visits/{clinicVisit}/legacy-archive/rme', [VisitBoundLegacyIngestionController::class, 'createRme'])
                ->name('visits.legacy-archive.rme.create');

            Route::post('visits/{clinicVisit}/legacy-archive/rme', [VisitBoundLegacyIngestionController::class, 'storeRme'])
                ->name('visits.legacy-archive.rme.store');

            Route::get('visits/{clinicVisit}/legacy-archive/odontogram', [VisitBoundLegacyIngestionController::class, 'createOdontogram'])
                ->name('visits.legacy-archive.odontogram.create');

            Route::post('visits/{clinicVisit}/legacy-archive/odontogram', [VisitBoundLegacyIngestionController::class, 'storeOdontogram'])
                ->name('visits.legacy-archive.odontogram.store');
        });

        // Hotfix Sprint 60.8 — doctor examination requires an assigned treatment
        // room. The `visit.room` gate blocks RM input on a roomless active visit.
        Route::middleware('visit.room')
            ->get('visits/{clinicVisit}/medical-record', [MedicalRecordController::class, 'show'])
            ->name('visits.medical-record.show');

        Route::middleware(['permission:manage_clinic_visits', 'clinical-document.branch', 'visit.room'])->group(function () {
            Route::post('visits/{clinicVisit}/medical-record', [MedicalRecordController::class, 'store'])
                ->name('visits.medical-record.store');
            Route::patch('visits/{clinicVisit}/medical-record/{medicalRecord}', [MedicalRecordController::class, 'update'])
                ->name('visits.medical-record.update');
            Route::post('visits/{clinicVisit}/medical-record/{medicalRecord}/finalize', [MedicalRecordController::class, 'finalize'])
                ->name('visits.medical-record.finalize');
            // Sprint 20 Phase 1.8 — Handwriting RME
            Route::post('visits/{clinicVisit}/medical-record/{medicalRecord}/handwriting', [MedicalRecordHandwritingController::class, 'store'])
                ->name('visits.medical-record.handwriting.store');
            // SATUSEHAT-4A — structured diagnosis entry (never auto-created;
            // MedicalRecordPolicy::editSheet inside the controller, rule 240 §1).
            Route::post('visits/{clinicVisit}/medical-record/{medicalRecord}/diagnoses', [MedicalRecordDiagnosisController::class, 'store'])
                ->name('visits.medical-record.diagnoses.store');
            Route::delete('visits/{clinicVisit}/medical-record/{medicalRecord}/diagnoses/{diagnosis}', [MedicalRecordDiagnosisController::class, 'destroy'])
                ->name('visits.medical-record.diagnoses.destroy');
            // SATUSEHAT-4B — explicit primary swap (never silent, audited).
            Route::post('visits/{clinicVisit}/medical-record/{medicalRecord}/diagnoses/{diagnosis}/make-primary', [MedicalRecordDiagnosisController::class, 'makePrimary'])
                ->name('visits.medical-record.diagnoses.make-primary');
            // SATUSEHAT-4B — reasoned emergency override of the pilot-enforced
            // diagnosis requirement (dedicated permission + policy re-check).
            Route::middleware('permission:override_diagnosis_requirement')
                ->post('visits/{clinicVisit}/medical-record/{medicalRecord}/diagnosis-override', [DiagnosisRolloutController::class, 'override'])
                ->name('visits.medical-record.diagnosis-override');
        });

        // FEATURE-RME-DOCTOR-PERFORMED-TREATMENTS-1 (rule 219; owner CB-Q1, DPT-Q1) —
        // the treating doctor's structured "Tindakan Dilakukan" record. Gated on the
        // examination authority (never Admin Klinik or Kasir) and the room gate; the
        // FormRequests answer 404 while `rme.doctor_performed_treatments` is OFF, and
        // the service binds the TREATING doctor, the consented live encounter and the
        // visit row lock. No GET route: the section renders on the RME page.
        Route::middleware(['permission:complete_rme_examination', 'visit.room'])->group(function () {
            Route::post('visits/{clinicVisit}/performed-treatments/declaration', [RmePerformedTreatmentController::class, 'declare'])
                ->name('visits.performed-treatments.declaration');
            Route::post('visits/{clinicVisit}/performed-treatments', [RmePerformedTreatmentController::class, 'store'])
                ->name('visits.performed-treatments.store');
            Route::post('visits/{clinicVisit}/performed-treatments/{performedTreatment}/void', [RmePerformedTreatmentController::class, 'void'])
                ->whereNumber('performedTreatment')
                ->name('visits.performed-treatments.void');
        });

        // SATUSEHAT-4A — bounded ACTIVE-only master diagnosis autocomplete for
        // the RME page (JSON; no PII).
        Route::middleware('permission:view_clinic_visits|manage_clinic_visits')
            ->get('diagnoses/search', [MedicalRecordDiagnosisController::class, 'search'])
            ->name('diagnoses.search');

        // Sprint 20 Phase 1.3.1 — Odontogram Placeholder Foundation
        // Hotfix Sprint 60.8 — odontogram input is gated behind room assignment.
        Route::middleware('visit.room')
            ->get('visits/{clinicVisit}/odontogram', [OdontogramController::class, 'show'])
            ->name('visits.odontogram.show');

        // Resep Dokter — doctor prescription canvas per visit.
        Route::middleware('visit.room')
            ->get('visits/{clinicVisit}/prescription', [RmePrescriptionController::class, 'show'])
            ->name('visits.prescription.show');

        Route::middleware(['permission:manage_clinic_visits', 'visit.room'])->group(function () {
            Route::post('visits/{clinicVisit}/prescription', [RmePrescriptionController::class, 'store'])
                ->name('visits.prescription.store');
            Route::patch('prescriptions/{rmePrescription}', [RmePrescriptionController::class, 'update'])
                ->name('prescriptions.update');
        });

        Route::get('prescriptions/{rmePrescription}/print', [RmePrescriptionController::class, 'print'])
            ->middleware('cache.headers:private;no_store;max_age=0')->name('prescriptions.print');
        // FIX-CLINIC-OPS-BRANCH-CONTEXT-WA-1 (FIX-02) — server-to-server delivery
        // of the prescription over the official WhatsApp Business Platform.
        Route::post('prescriptions/{rmePrescription}/whatsapp', [RmePrescriptionController::class, 'sendWhatsApp'])
            ->middleware('permission:send_prescription_whatsapp')
            ->name('prescriptions.whatsapp.send');

        /*
         * FIX-RME-CONSENT-WORKFLOW-PRINT-UX-2 / FIX-01 — signed PERSETUJUAN
         * TINDAKAN MEDIS. Signing is gated by manage_rme_consents and reading by
         * view_rme_consents; both are additionally branch-scoped and
         * timing-gated inside the policy and the service, so route middleware is
         * the outermost guard, never the only one.
         */
        Route::get('visits/{clinicVisit}/consent/create', [RmeVisitConsentController::class, 'create'])
            ->middleware('permission:manage_rme_consents')
            ->name('visits.consent.create');
        Route::post('visits/{clinicVisit}/consent', [RmeVisitConsentController::class, 'store'])
            ->middleware('permission:manage_rme_consents')
            ->name('visits.consent.store');
        Route::get('consents/{consent}', [RmeVisitConsentController::class, 'show'])
            ->middleware('permission:view_rme_consents|manage_rme_consents')
            ->name('consents.show');
        // Rule 243 §2.10 residual 2 — the Doctor PTM print refusal, before binding.
        Route::get('consents/{consent}/print', [RmeVisitConsentController::class, 'print'])
            ->middleware('permission:view_rme_consents|manage_rme_consents')
            ->middleware(['clinical-print.doctor-deny:consent', 'cache.headers:private;no_store;max_age=0'])->name('consents.print');
        // DMS-RME-COMPREHENSIVE-CLOSURE-1 (OD-5-8) — supervised void, own permission.
        Route::post('consents/{consent}/void', [RmeVisitConsentController::class, 'void'])
            ->middleware('permission:void_rme_consents')
            ->where('consent', DatabaseRouteKey::PATTERN)
            ->name('consents.void');
        // DMS memo M1.1–M1.3, PR1 (rule 241 §1) — the treating doctor's
        // countersignature, own permission; identity and state in the service.
        Route::get('consents/{consent}/countersign', [RmeVisitConsentController::class, 'countersignForm'])
            ->middleware('permission:countersign_rme_consents')
            ->middleware('cache.headers:private;no_store;max_age=0')
            ->name('consents.countersign.create');
        // {consent} is constrained globally by DatabaseRouteKey (AIR-RMC-37).
        Route::post('consents/{consent}/countersign', [RmeVisitConsentController::class, 'countersign'])
            ->middleware('permission:countersign_rme_consents')
            ->name('consents.countersign');
        Route::get('consents/{consent}/signature/{kind}', [RmeVisitConsentController::class, 'signature'])
            ->middleware('permission:view_rme_consents|manage_rme_consents')
            ->name('consents.signature');

        /*
         * RME-PREVISIT-CONSENT-GATE-1 PR-D (68jx §4, OD-PVC-12) — the pre-visit
         * General Consent ("Persetujuan Umum"), signed at registration before a
         * visit exists. Route permission first; RmeRegistrationConsentPolicy
         * (branch scope: 404) and RegistrationConsentServiceInterface decide
         * again. `{patient}` is a generic name, constrained per route (rule 222
         * §1.6); `{consent}` is constrained globally (AIR-RMC-37). The image and
         * every page answer no-store.
         */
        Route::get('patients/{patient}/registration-consent/create', [RmeRegistrationConsentController::class, 'create'])
            ->middleware(['permission:manage_registration_consents', 'cache.headers:private;no_store;max_age=0'])
            ->where('patient', DatabaseRouteKey::PATTERN)
            ->name('registration-consents.create');
        Route::get('patients/{patient}/registration-consent/print', [RmeRegistrationConsentController::class, 'printUnsigned'])
            ->middleware(['permission:manage_registration_consents', 'cache.headers:private;no_store;max_age=0'])
            ->where('patient', DatabaseRouteKey::PATTERN)
            ->name('registration-consents.print-unsigned');
        Route::post('patients/{patient}/registration-consent', [RmeRegistrationConsentController::class, 'store'])
            ->middleware('permission:manage_registration_consents')
            ->where('patient', DatabaseRouteKey::PATTERN)
            ->name('registration-consents.store');
        Route::get('registration-consents/{consent}', [RmeRegistrationConsentController::class, 'show'])
            ->middleware(['permission:view_registration_consents|manage_registration_consents', 'cache.headers:private;no_store;max_age=0'])
            ->name('registration-consents.show');
        Route::get('registration-consents/{consent}/print', [RmeRegistrationConsentController::class, 'print'])
            ->middleware(['permission:manage_registration_consents', 'cache.headers:private;no_store;max_age=0'])
            ->name('registration-consents.print');
        Route::get('registration-consents/{consent}/signature', [RmeRegistrationConsentController::class, 'signature'])
            ->middleware('permission:manage_registration_consents')
            ->name('registration-consents.signature');
        Route::post('registration-consents/{consent}/void', [RmeRegistrationConsentController::class, 'void'])
            ->middleware('permission:void_rme_consents')
            ->name('registration-consents.void');

        /*
         * DMS memo M4.4 / M1.x, PTM PR4 (rule 242) — clinical photos. Three
         * layers: the route permission; the FormRequest / controller answering
         * 404 while `rme.clinical_photos` is OFF, then RmeClinicalPhotoPolicy;
         * RmeClinicalPhotoService, which re-decides everything (Doctor/Perawat
         * allowlist, live encounter, executed PTM with clinical documentation YA,
         * visit row locked first) and binds Super Admin. The image is read only
         * here, never from a public URL. `clinicalPhoto` is a generic name, so it
         * is constrained per route (rule 222 §1.6). The gallery UI is PR5.
         */
        // No `visit.room` (review L-2): the room gate only redirects a pre-exam visit,
        // an upload needs the in_progress encounter anyway, and the gate would answer
        // 302 ahead of the flag's 404.
        Route::post('visits/{clinicVisit}/clinical-photos', [RmeClinicalPhotoController::class, 'store'])
            ->middleware('permission:upload_rme_clinical_photos')
            ->name('visits.clinical-photos.store');
        Route::get('clinical-photos/{clinicalPhoto}/image', [RmeClinicalPhotoController::class, 'image'])
            ->middleware(['permission:view_rme_clinical_photos', 'cache.headers:private;no_store;max_age=0'])
            ->where('clinicalPhoto', DatabaseRouteKey::PATTERN)
            ->name('clinical-photos.image');
        // Rule 242 §9 — the supervised void (own permission); there is no delete route.
        Route::post('clinical-photos/{clinicalPhoto}/void', [RmeClinicalPhotoController::class, 'void'])
            ->middleware('permission:void_rme_clinical_photos')
            ->where('clinicalPhoto', DatabaseRouteKey::PATTERN)
            ->name('clinical-photos.void');

        /*
         * STORAGE-PUBLIC-CLINICAL-EVIDENCE-1 — authorised read path for native
         * clinical evidence binaries.
         *
         * These images were previously served straight off the public disk by
         * the web server, with no authentication at all. They are now streamed
         * only here, behind this group's RME permission gate plus the record's
         * own policy (role, branch isolation and doctor/patient scope).
         *
         * Deliberately NOT behind 'visit.room': this reads evidence that already
         * exists, and the cashier and print surfaces must keep working after the
         * encounter is over.
         */
        Route::get('handwritings/{handwriting}/image', [MedicalRecordHandwritingImageController::class, 'legacy'])
            ->name('handwritings.image');
        Route::get('handwriting-pages/{handwritingPage}/image', [MedicalRecordHandwritingImageController::class, 'page'])
            ->name('handwriting-pages.image');
        Route::get('prescriptions/{rmePrescription}/canvas/{kind}', [RmePrescriptionCanvasController::class, 'show'])
            ->name('prescriptions.canvas');

        // Sprint 20 Phase 1.6 — Odontogram Print View
        // Rule 243 §2.10 residual 2 — the Doctor print refusal, before binding.
        Route::get('odontograms/{odontogram}/print', [OdontogramController::class, 'print'])
            ->middleware(['clinical-print.doctor-deny:odontogram', 'cache.headers:private;no_store;max_age=0'])->name('odontograms.print');

        // Sprint 20 Phase 1.7 — RME Visit Print Bundle
        // Rule 243 §2.10 residual 2 — `clinical-print.doctor-deny` refuses a Doctor
        // before binding (one 403 for an existing and a missing id); the policy
        // and the controller still ask the same refusal after it.
        Route::get('visits/{clinicVisit}/print', [ClinicVisitController::class, 'print'])
            ->middleware(['clinical-print.doctor-deny:visit', 'cache.headers:private;no_store;max_age=0'])->name('visits.print');

        // Sprint 21 Phase 21.6 — RME Visit PDF Export
        Route::get('visits/{clinicVisit}/pdf', [ClinicVisitController::class, 'pdf'])
            ->middleware(['clinical-print.doctor-deny:visit', 'cache.headers:private;no_store;max_age=0'])->name('visits.pdf');

        Route::middleware(['permission:manage_clinic_visits', 'clinical-document.branch', 'visit.room'])->group(function () {
            // POST-RME-ODONTOGRAM-STABILIZATION-1 / FIX-01 — the first save for
            // a visit that has no chart yet. Opening the odontogram no longer
            // creates a row, so the write surface can no longer assume one
            // exists to bind to. Visit-scoped, and inside this same group so the
            // manage permission and the Sprint 60.8 room gate apply to a first
            // chart exactly as they do to a revision.
            Route::patch('visits/{clinicVisit}/odontogram', [OdontogramController::class, 'store'])
                ->name('visits.odontogram.store');

            Route::patch('odontograms/{odontogram}', [OdontogramController::class, 'update'])
                ->name('odontograms.update');

            // Sprint 20 Phase 1.3.3 — Odontogram Finalize
            Route::post('odontograms/{odontogram}/finalize', [OdontogramController::class, 'finalize'])
                ->name('odontograms.finalize');
        });
    });

    // Sprint 20 Phase 1.10 — Cashier RME Billing
    Route::middleware('permission:manage_rme_billing')->group(function () {
        Route::get('cashier', [RmeInvoiceController::class, 'index'])->name('cashier.index');
        // Hotfix Sprint 60.7 — Doctor → Cashier sync queue (read-only visibility).
        Route::get('cashier/handoff', [RmeInvoiceController::class, 'handoff'])->name('cashier.handoff');
        Route::get('cashier/receivables', [RmeInvoiceController::class, 'receivables'])->name('cashier.receivables');
        Route::get('cashier/receivables/export', [RmeInvoiceController::class, 'exportReceivables'])->middleware('cache.headers:private;no_store;max_age=0')->name('cashier.receivables.export');
        // Sprint 24 Phase 24.8 — RME receivable follow-up / reminder foundation
        Route::get('cashier/receivables/{rmeInvoice}/follow-ups/create', [RmeReceivableFollowUpController::class, 'create'])->name('cashier.receivables.follow-ups.create');
        Route::post('cashier/receivables/{rmeInvoice}/follow-ups', [RmeReceivableFollowUpController::class, 'store'])->name('cashier.receivables.follow-ups.store');
        Route::get('cashier/{clinicVisit}/billing/create', [RmeInvoiceController::class, 'create'])->name('cashier.create');
        Route::post('cashier/{clinicVisit}/billing', [RmeInvoiceController::class, 'store'])->name('cashier.store');
        Route::get('cashier/{clinicVisit}/billing/{rmeInvoice}', [RmeInvoiceController::class, 'show'])->name('cashier.show');
        Route::get('cashier/{clinicVisit}/billing/{rmeInvoice}/payment/create', [RmePaymentController::class, 'create'])->name('cashier.payment.create');
        Route::post('cashier/{clinicVisit}/billing/{rmeInvoice}/payment', [RmePaymentController::class, 'store'])->name('cashier.payment.store');
        // FEATURE-RME-RP0-CONTROL-CONSULTATION-1 (rule 217) — "Selesai Tanpa Biaya";
        // 404 while rme.zero_value_closure is off (decided in the controller).
        Route::post('cashier/{clinicVisit}/billing/{rmeInvoice}/zero-value-closure', [RmeZeroValueClosureController::class, 'store'])->name('cashier.zero-value-closure.store');
        Route::get('cashier/{clinicVisit}/billing/{rmeInvoice}/receipt', [RmePaymentController::class, 'receipt'])->name('cashier.receipt.show');
        // FIX-RME-CONSENT-WORKFLOW-PRINT-UX-2 / FIX-06 — the same kwitansi as a
        // single-page PDF. Same policy (viewReceipt), same paid-only rule, same
        // data; it exists so the one-page contract is measurable rather than
        // assumed.
        Route::get('cashier/{clinicVisit}/billing/{rmeInvoice}/receipt/pdf', [RmePaymentController::class, 'receiptPdf'])->middleware('cache.headers:private;no_store;max_age=0')->name('cashier.receipt.pdf');
        // FEATURE-RME-POSTPAYMENT-INVOICE-CORRECTION-1 (PP-5) — reprint one issued
        // receipt from its immutable snapshot (GET-only, same viewReceipt policy).
        // DMS-RME-REVISION-PROGRAM-3 / R-10 — `receiptSnapshot` is constrained
        // GLOBALLY by DatabaseRouteKey. The former whereNumber() here overrode
        // it with `[0-9]+`, which admitted an overflow (TypeError on
        // `int $receiptSnapshot`, HTTP 500 even for a guest) and a leading-zero
        // alias that reprinted a real receipt.
        Route::get('cashier/{clinicVisit}/billing/{rmeInvoice}/receipts/{receiptSnapshot}', [RmePaymentController::class, 'receiptSnapshot'])
            ->name('cashier.receipt-snapshots.show');
    });

    /*
    | FEATURE-RME-INVOICE-CORRECTION-RECEIPT-FOUNDATION-1 (rule 190) — RME invoice
    | corrections. Three layers, each refusing on its own:
    |   1. route middleware — the operational correction permissions (NOT
    |      manage_rme_billing: the cashier permission grants none of this);
    |   2. the controller — the RmeInvoiceCorrectionPolicy ability, and a 404
    |      on every MUTATION route while `rme.invoice_correction` is off;
    |   3. the service — flag, permission, branch scope, maker != checker,
    |      fingerprint re-verification, all under the invoice row lock.
    | Read routes (list, detail, frozen document version) are NOT flag-gated:
    | an emergency stop must never hide financial history.
    */
    Route::middleware('permission:request_rme_invoice_correction|approve_rme_invoice_correction|apply_rme_invoice_correction')->group(function () {
        Route::get('invoice-corrections', [RmeInvoiceCorrectionController::class, 'index'])->name('invoice-corrections.index');
        Route::get('invoice-corrections/approvals', [RmeInvoiceCorrectionController::class, 'approvals'])
            ->middleware('permission:approve_rme_invoice_correction')
            ->name('invoice-corrections.approvals');
        Route::get('invoice-corrections/{correction}', [RmeInvoiceCorrectionController::class, 'show'])
            ->whereNumber('correction')->name('invoice-corrections.show');
        Route::get('invoice-corrections/document-versions/{version}', [RmeInvoiceCorrectionController::class, 'documentVersion'])
            ->whereNumber('version')->name('invoice-corrections.document-versions.show');

        Route::middleware('permission:request_rme_invoice_correction')->group(function () {
            Route::get('cashier/{clinicVisit}/billing/{rmeInvoice}/corrections/create', [RmeInvoiceCorrectionController::class, 'create'])
                ->name('invoice-corrections.create');
            Route::post('cashier/{clinicVisit}/billing/{rmeInvoice}/corrections', [RmeInvoiceCorrectionController::class, 'store'])
                ->name('invoice-corrections.store');
            Route::post('invoice-corrections/{correction}/cancel', [RmeInvoiceCorrectionController::class, 'cancel'])
                ->whereNumber('correction')->name('invoice-corrections.cancel');
        });

        Route::middleware('permission:approve_rme_invoice_correction')->group(function () {
            Route::post('invoice-corrections/{correction}/approve', [RmeInvoiceCorrectionController::class, 'approve'])
                ->whereNumber('correction')->name('invoice-corrections.approve');
            Route::post('invoice-corrections/{correction}/reject', [RmeInvoiceCorrectionController::class, 'reject'])
                ->whereNumber('correction')->name('invoice-corrections.reject');
        });

        Route::post('invoice-corrections/{correction}/apply', [RmeInvoiceCorrectionController::class, 'apply'])
            ->middleware('permission:apply_rme_invoice_correction')
            ->whereNumber('correction')->name('invoice-corrections.apply');
    });

    /*
    | FEATURE-RME-BILLING-REFUND-REQUEST-APPROVAL-1 (Sprint 4/7, rule 215) — refund
    | REQUEST and decision. Never money: no settlement route exists (TDD RR-SEC-11).
    | Three layers: route permission, controller 404 when the flag is off or the
    | record is out of scope, and RmeRefundRequestService, which re-asserts the
    | role, the branch scope, the pilot and maker != checker on every mutation.
    */
    Route::middleware('permission:request_rme_refund|approve_rme_refund')->group(function () {
        Route::get('refund-requests', [RmeRefundRequestController::class, 'index'])->name('refund-requests.index');
        Route::get('refund-requests/{refundRequest}', [RmeRefundRequestController::class, 'show'])
            ->whereNumber('refundRequest')->name('refund-requests.show');
        // Withdraw (the maker, REQUESTED) or revoke (a reviewer, APPROVED) — the
        // service decides which, from the request's state and the actor.
        Route::post('refund-requests/{refundRequest}/cancel', [RmeRefundRequestController::class, 'cancel'])
            ->whereNumber('refundRequest')->name('refund-requests.cancel');

        Route::middleware('permission:request_rme_refund')->group(function () {
            Route::get('cashier/{clinicVisit}/billing/{rmeInvoice}/refund-requests/create', [RmeRefundRequestController::class, 'create'])
                ->name('refund-requests.create');
            Route::post('cashier/{clinicVisit}/billing/{rmeInvoice}/refund-requests', [RmeRefundRequestController::class, 'store'])
                ->name('refund-requests.store');
        });

        Route::middleware('permission:approve_rme_refund')->group(function () {
            Route::post('refund-requests/{refundRequest}/approve', [RmeRefundRequestController::class, 'approve'])
                ->whereNumber('refundRequest')->name('refund-requests.approve');
            Route::post('refund-requests/{refundRequest}/reject', [RmeRefundRequestController::class, 'reject'])
                ->whereNumber('refundRequest')->name('refund-requests.reject');
        });
    });

    /*
    | DMS-RME-COMPREHENSIVE-CLOSURE-1 memo M3.3 PR4 (rule 240 §6) — the supervised
    | amendment of a final sheet or a finalized odontogram. Three layers: the route
    | permission (request_rme_amendments: Doctor; approve_rme_amendments:
    | Supervisor RME; Super Admin via '*'), RmeAmendmentPolicy (an amendment the
    | account may not see answers 404), and RmeAmendmentService, which re-decides
    | requester identity, branch scope and maker != checker inside the
    | transaction (binding Super Admin). Every page is private, no-store. Approve
    | and apply is M3.3 PR5.
    */
    Route::middleware(['permission:request_rme_amendments|approve_rme_amendments', 'cache.headers:private;no_store;max_age=0'])->group(function () {
        Route::get('amendments/{amendment}', [RmeAmendmentController::class, 'show'])
            ->where('amendment', DatabaseRouteKey::PATTERN)->name('amendments.show');
        // Rule 240 §8 (M3.3 PR6) — the handwriting correction page an amendment
        // carries: its requester or an approver in scope (404 otherwise), the
        // object verified against its SHA-256, never its key.
        Route::get('amendments/{amendment}/correction-page', [RmeAmendmentController::class, 'correctionPage'])
            ->where('amendment', DatabaseRouteKey::PATTERN)->name('amendments.correction-page');

        Route::middleware('permission:approve_rme_amendments')->group(function () {
            Route::get('amendments', [RmeAmendmentController::class, 'index'])->name('amendments.index');
            Route::post('amendments/{amendment}/reject', [RmeAmendmentController::class, 'reject'])
                ->where('amendment', DatabaseRouteKey::PATTERN)->name('amendments.reject');
            // Rule 240 §7 (M3.3 PR5) — approve AND apply, one transaction.
            Route::post('amendments/{amendment}/approve', [RmeAmendmentController::class, 'approve'])
                ->where('amendment', DatabaseRouteKey::PATTERN)->name('amendments.approve');
        });

        Route::middleware('permission:request_rme_amendments')->group(function () {
            Route::get('medical-records/{medicalRecord}/amendments/create', [RmeAmendmentController::class, 'createForSheet'])
                ->name('amendments.create-sheet');
            Route::post('medical-records/{medicalRecord}/amendments', [RmeAmendmentController::class, 'storeForSheet'])
                ->name('amendments.store-sheet');
            Route::get('odontograms/{odontogram}/amendments/create', [RmeAmendmentController::class, 'createForChart'])
                ->name('amendments.create-chart');
            Route::post('odontograms/{odontogram}/amendments', [RmeAmendmentController::class, 'storeForChart'])
                ->name('amendments.store-chart');
            Route::post('amendments/{amendment}/cancel', [RmeAmendmentController::class, 'cancel'])
                ->where('amendment', DatabaseRouteKey::PATTERN)->name('amendments.cancel');
        });
    });

    /*
    | DMS-RME-COMPREHENSIVE-CLOSURE-1 memo M3.3 PR5 (rule 240 §7) — the version
    | history of a final sheet or a finalized chart, read like the record itself:
    | the clinic-visit read permission here, the record's own `view` policy in
    | RmeAmendmentService (404 outside its scope), private and no-store.
    | `{medicalRecord}` / `{odontogram}` are governed keys, constrained globally
    | (DatabaseRouteKey, AIR-RMC-37: never per route); `{amendment}` takes the
    | bigint key pattern per route and `{version}` a 1-based int4 number (the
    | PAGE_NUMBER_PATTERN bounds), so an out-of-range segment is a 404, never a 500.
    */
    Route::middleware(['permission:view_clinic_visits|manage_clinic_visits', 'cache.headers:private;no_store;max_age=0'])->group(function () {
        Route::get('medical-records/{medicalRecord}/versions', [RmeAmendmentController::class, 'sheetVersions'])
            ->name('amendments.versions.sheet');
        Route::get('medical-records/{medicalRecord}/versions/{version}', [RmeAmendmentController::class, 'sheetVersion'])
            ->where('version', DatabaseRouteKey::PAGE_NUMBER_PATTERN)->name('amendments.versions.sheet.show');
        Route::get('odontograms/{odontogram}/versions', [RmeAmendmentController::class, 'chartVersions'])
            ->name('amendments.versions.chart');
        Route::get('odontograms/{odontogram}/versions/{version}', [RmeAmendmentController::class, 'chartVersion'])
            ->where('version', DatabaseRouteKey::PAGE_NUMBER_PATTERN)->name('amendments.versions.chart.show');
    });

    /*
    | FEATURE-RME-REFUND-SETTLEMENT-1 (Sprint 5/7, rule 216) — recording that an
    | APPROVED refund was actually paid out. Three layers: route permission (the
    | settle permission for every mutation; reviewers may read), controller 404
    | when the capability is off or the record is out of scope, and
    | RmeRefundSettlementService, which re-asserts the designation, the branch,
    | settler != approver and the starter rule under the locks on every mutation.
    */
    Route::middleware('permission:settle_rme_refund|approve_rme_refund')->group(function () {
        Route::get('refund-settlements', [RmeRefundSettlementController::class, 'index'])->name('refund-settlements.index');
        Route::get('refund-settlements/{settlement}', [RmeRefundSettlementController::class, 'show'])
            ->whereNumber('settlement')->name('refund-settlements.show');
        Route::get('refund-settlements/{settlement}/evidence', [RmeRefundSettlementController::class, 'evidence'])
            ->whereNumber('settlement')->name('refund-settlements.evidence');

        Route::middleware('permission:settle_rme_refund')->group(function () {
            Route::get('refund-requests/{refundRequest}/settlement/create', [RmeRefundSettlementController::class, 'create'])
                ->whereNumber('refundRequest')->name('refund-settlements.create');
            Route::post('refund-requests/{refundRequest}/settlements', [RmeRefundSettlementController::class, 'store'])
                ->whereNumber('refundRequest')->name('refund-settlements.store');
            Route::post('refund-settlements/{settlement}/confirm', [RmeRefundSettlementController::class, 'confirm'])
                ->whereNumber('settlement')->name('refund-settlements.confirm');
            Route::post('refund-settlements/{settlement}/outcome-unknown', [RmeRefundSettlementController::class, 'outcomeUnknown'])
                ->whereNumber('settlement')->name('refund-settlements.outcome-unknown');
            Route::post('refund-settlements/{settlement}/abort', [RmeRefundSettlementController::class, 'abort'])
                ->whereNumber('settlement')->name('refund-settlements.abort');
        });
    });

    /*
    | IMPLEMENTATION-RME-BILLING-DISPUTE-ESCALATION-OPS-OQ-1 (owner OPS-OQ-1, rule
    | 203) — billing disputes, ALL branches. Three layers, each refusing on its own:
    |   1. route middleware — the dispute read door (a read permission, or rule 204
    |      an active branch reviewer designation); reporting needs the cashier
    |      permission; notes and review/escalate/resolve their policy doors
    |      (permission OR designation — never a role);
    |   2. the controller — the RmeBillingDisputePolicy ability, and a 404 for any
    |      dispute or invoice outside the caller's branch scope;
    |   3. the service — usability, permission, branch scope, the state machine and
    |      the resolution evidence, all under the invoice row lock.
    | Not feature-flagged: a hold must never be released by a configuration change.
    */
    Route::middleware('can:viewAny,App\Modules\RmeInvoice\Models\RmeBillingDispute')->group(function () {
        Route::get('billing-disputes', [RmeBillingDisputeController::class, 'index'])->name('billing-disputes.index');
        Route::get('billing-disputes/{dispute}', [RmeBillingDisputeController::class, 'show'])
            ->whereNumber('dispute')->name('billing-disputes.show');

        Route::middleware('permission:manage_rme_billing')->group(function () {
            Route::get('cashier/{clinicVisit}/billing/{rmeInvoice}/disputes/create', [RmeBillingDisputeController::class, 'create'])
                ->name('billing-disputes.create');
            Route::post('cashier/{clinicVisit}/billing/{rmeInvoice}/disputes', [RmeBillingDisputeController::class, 'store'])
                ->name('billing-disputes.store');
        });

        Route::post('billing-disputes/{dispute}/notes', [RmeBillingDisputeController::class, 'note'])
            ->middleware('can:noteAny,App\Modules\RmeInvoice\Models\RmeBillingDispute')
            ->whereNumber('dispute')->name('billing-disputes.notes.store');

        Route::middleware('can:reviewAny,App\Modules\RmeInvoice\Models\RmeBillingDispute')->group(function () {
            Route::post('billing-disputes/{dispute}/review', [RmeBillingDisputeController::class, 'review'])
                ->whereNumber('dispute')->name('billing-disputes.review');
            Route::post('billing-disputes/{dispute}/escalate', [RmeBillingDisputeController::class, 'escalate'])
                ->whereNumber('dispute')->name('billing-disputes.escalate');
            Route::post('billing-disputes/{dispute}/resolve', [RmeBillingDisputeController::class, 'resolve'])
                ->whereNumber('dispute')->name('billing-disputes.resolve');
        });
    });

    /*
    | HARDENING-RME-BILLING-DISPUTE-BRANCH-REVIEWER-CONTROL-PAYMENT-1 (owner
    | OPS-OQ-1a, rule 204) — designate / revoke branch billing dispute reviewers.
    | The governance permission is granted to no operational role (Super Admin via
    | '*'); the service re-asserts it on the persisted account, refuses
    | self-designation, the Owner, redundant grants and non-RME branches.
    */
    Route::middleware('permission:manage_rme_billing_dispute_reviewers')->group(function () {
        Route::get('billing-dispute-reviewers', [RmeBillingDisputeReviewerController::class, 'index'])
            ->name('billing-dispute-reviewers.index');
        Route::post('billing-dispute-reviewers', [RmeBillingDisputeReviewerController::class, 'store'])
            ->name('billing-dispute-reviewers.store');
        Route::post('billing-dispute-reviewers/{designation}/revoke', [RmeBillingDisputeReviewerController::class, 'revoke'])
            ->whereNumber('designation')->name('billing-dispute-reviewers.revoke');
    });

    // Sprint 23 Phase 23.5 — Separated RME reports (branch-aware, RME is multi-branch)
    Route::get('reports/patients', [RmeReportController::class, 'patients'])
        ->name('reports.patients')->middleware('permission:view_rme_patient_reports');
    Route::get('reports/patients/export', [RmeReportController::class, 'patientsExport'])
        ->middleware('cache.headers:private;no_store;max_age=0')->name('reports.patients.export')->middleware('permission:view_rme_patient_reports');
    Route::get('reports/patients/print', [RmeReportController::class, 'patientsPrint'])
        ->middleware('cache.headers:private;no_store;max_age=0')->name('reports.patients.print')->middleware('permission:view_rme_patient_reports');
    Route::get('reports/payments', [RmeReportController::class, 'payments'])
        ->name('reports.payments')->middleware('permission:view_rme_payment_reports');
    Route::get('reports/payments/export', [RmeReportController::class, 'paymentsExport'])
        ->middleware('cache.headers:private;no_store;max_age=0')->name('reports.payments.export')->middleware('permission:view_rme_payment_reports');
    Route::get('reports/payments/print', [RmeReportController::class, 'paymentsPrint'])
        ->middleware('cache.headers:private;no_store;max_age=0')->name('reports.payments.print')->middleware('permission:view_rme_payment_reports');

    // FIX-PRE-68-45 Scope C — Doctor Performance / Income report. Read-only.
    // Executive tier (view_doctor_performance_report) sees all doctors + RME
    // branches; a linked doctor (view_own_doctor_performance_report) is forced to
    // their own doctor_id server-side. Sources RME invoice/payment truth only.
    Route::get('reports/doctor-performance', [DoctorPerformanceReportController::class, 'index'])
        ->name('reports.doctor-performance')
        ->middleware('permission:view_doctor_performance_report|view_own_doctor_performance_report');

    // Sprint 61.0 — Patient Data Completeness Audit & RM Gap Review (read-only).
    // Gated to RME report viewers (Owner) OR patient managers (FO/Admin); doctors
    // and cashiers are excluded. Full KTP is never exposed.
    Route::get('patients/audit', [PatientAuditController::class, 'index'])
        ->name('patients.audit')->middleware('permission:view_rme_patient_reports|manage patients');
    Route::get('patients/audit/export', [PatientAuditController::class, 'export'])
        ->middleware('cache.headers:private;no_store;max_age=0')->name('patients.audit.export')->middleware('permission:view_rme_patient_reports|manage patients');
});

/*
|--------------------------------------------------------------------------
| FEATURE-PATIENT-DUPLICATE-RESOLUTION-MERGE-1 — Duplikasi Pasien
|--------------------------------------------------------------------------
|
| Its own group and its own prefix (`patient-merge.*`), so no other menu
| lights up while an operator is here. Three permission tiers:
|   view_patient_duplicate_resolution — read pages
|   request_patient_merge             — select patients, reconcile, submit
|   approve_patient_merge             — review, approve-and-merge, reversal
|
| THE SIDEBAR IS NOT THE BOUNDARY. Every route carries permission middleware,
| every case action re-authorizes through PatientMergeCasePolicy (which also
| requires both patients to be in the actor's branch scope), and the merge
| service re-checks maker-checker and every blocker under row locks. Cases
| are addressed by UUID so case ids cannot be enumerated.
*/
Route::middleware('auth')->prefix('rme/patient-merge')->name('patient-merge.')->group(function () {
    Route::middleware('permission:view_patient_duplicate_resolution')->group(function () {
        Route::get('/', [PatientMergeOverviewController::class, 'dashboard'])->name('dashboard');
        Route::get('candidates', [PatientMergeOverviewController::class, 'candidates'])->name('candidates.index');
        Route::get('aliases', [PatientMergeOverviewController::class, 'aliases'])->name('aliases.index');
        Route::get('history', [PatientMergeHistoryController::class, 'index'])->name('history.index');
        Route::get('cases', [PatientMergeCaseController::class, 'index'])->name('cases.index');
    });

    Route::middleware('permission:request_patient_merge')->group(function () {
        // Static segments are declared before the {patientMergeCase} wildcard.
        Route::get('manual', [PatientMergeCaseController::class, 'manual'])->whereUuid('patientMergeCase')->name('manual.create');
        Route::post('cases', [PatientMergeCaseController::class, 'store'])->name('cases.store');
        Route::put('cases/{patientMergeCase}/resolution', [PatientMergeCaseController::class, 'resolve'])->whereUuid('patientMergeCase')->name('cases.resolve');
        Route::post('cases/{patientMergeCase}/submit', [PatientMergeCaseController::class, 'submit'])->whereUuid('patientMergeCase')->name('cases.submit');
        Route::post('cases/{patientMergeCase}/withdraw', [PatientMergeCaseController::class, 'withdraw'])->whereUuid('patientMergeCase')->name('cases.withdraw');
    });

    Route::middleware('permission:request_patient_merge|approve_patient_merge')
        ->post('cases/{patientMergeCase}/cancel', [PatientMergeCaseController::class, 'cancel'])
        ->whereUuid('patientMergeCase')->name('cases.cancel');

    Route::middleware('permission:approve_patient_merge')->group(function () {
        Route::get('review', [PatientMergeReviewController::class, 'index'])->name('review.index');
        Route::post('cases/{patientMergeCase}/approve', [PatientMergeReviewController::class, 'approve'])->whereUuid('patientMergeCase')->name('cases.approve');
        Route::post('cases/{patientMergeCase}/reject', [PatientMergeReviewController::class, 'reject'])->whereUuid('patientMergeCase')->name('cases.reject');
        Route::post('cases/{patientMergeCase}/reversal', [PatientMergeHistoryController::class, 'requestReversal'])->whereUuid('patientMergeCase')->name('cases.reversal.request');
        Route::post('cases/{patientMergeCase}/reversal/execute', [PatientMergeHistoryController::class, 'executeReversal'])->whereUuid('patientMergeCase')->name('cases.reversal.execute');
        Route::post('cases/{patientMergeCase}/reversal/dismiss', [PatientMergeHistoryController::class, 'dismissReversal'])->whereUuid('patientMergeCase')->name('cases.reversal.dismiss');
    });

    Route::middleware('permission:view_patient_duplicate_resolution')
        ->get('cases/{patientMergeCase}', [PatientMergeCaseController::class, 'show'])
        ->whereUuid('patientMergeCase')->name('cases.show');
});

// SATUSEHAT-1 — Controlled submission filter/review + mapping/identifier
// governance. Readiness foundation only: server-side branch scope, separate
// view/review/send + mapping/settings permissions, and NO external network call
// while the integration is disabled. URL /rme/satusehat; route name satusehat.*
// FIX-CLINIC-OPS-BRANCH-CONTEXT-WA-1 (FIX-08) — SATUSEHAT is Super Admin only.
// `can:satusehat.access` is applied to the whole group, so every current and
// future satusehat.* route is denied to any other role at the route layer,
// regardless of which per-feature permission it also declares.
//
// DMS-RME-REVISION-PROGRAM-4 / R-19..R-22 — `{candidate}`, `{mapping}`,
// `{identifier}` (implicit binding) and `{issue}` (`int` argument) all name a
// bigint `id()` key. Implicit binding runs BEFORE `can:satusehat.access`, so an
// unconstrained non-key segment reached `where "id" = '<segment>'` and
// PostgreSQL answered 22P02/22003 (HTTP 500 plus an ERROR line) for ANY
// signed-in account, not only Super Admin; `{issue}` overflowed its `int`
// argument (TypeError); and a leading-zero alias reached — and could
// deactivate, approve or acknowledge — a real record. Each is a generic name,
// so every route takes DatabaseRouteKey::PATTERN per route (rule 222 §1.6).
Route::middleware(['auth', 'can:satusehat.access'])->prefix('rme/satusehat')->name('satusehat.')->group(function () {
    Route::middleware('permission:view_satusehat_submissions|review_satusehat_submissions|send_satusehat_submissions')->group(function () {
        Route::get('submissions', [SatusehatSubmissionController::class, 'index'])->name('submissions.index');
        Route::post('submissions/bulk', [SatusehatSubmissionController::class, 'bulk'])->name('submissions.bulk');
        Route::get('submissions/{candidate}', [SatusehatSubmissionController::class, 'show'])->where('candidate', DatabaseRouteKey::PATTERN)->name('submissions.show');
        Route::get('submissions/{candidate}/preview', [SatusehatSubmissionController::class, 'preview'])->where('candidate', DatabaseRouteKey::PATTERN)->name('submissions.preview');
        Route::post('submissions/{candidate}/refresh', [SatusehatSubmissionController::class, 'refresh'])->where('candidate', DatabaseRouteKey::PATTERN)->name('submissions.refresh');
        Route::post('submissions/{candidate}/approve', [SatusehatSubmissionController::class, 'approve'])->where('candidate', DatabaseRouteKey::PATTERN)->name('submissions.approve');
        Route::post('submissions/{candidate}/exclude', [SatusehatSubmissionController::class, 'exclude'])->where('candidate', DatabaseRouteKey::PATTERN)->name('submissions.exclude');

        // SATUSEHAT-2 — outbound submission batches. Queuing requires the send
        // permission (re-checked server-side) AND the runtime gateway enabled;
        // while disabled the queue action is refused (fail-closed).
        Route::get('batches', [SatusehatSubmissionController::class, 'batchIndex'])->name('batches.index');
        Route::get('batches/{batch}', [SatusehatSubmissionController::class, 'batchShow'])->name('batches.show');
        Route::post('batches/{batch}/queue', [SatusehatSubmissionController::class, 'queue'])->name('batches.queue');

        // SATUSEHAT-3 — read-only dental coverage matrix (governance visibility).
        Route::get('dental/coverage', [SatusehatDentalController::class, 'coverage'])->name('dental.coverage');
    });

    Route::middleware('permission:manage_satusehat_mappings')->group(function () {
        Route::get('mappings', [SatusehatMappingController::class, 'index'])->name('mappings.index');
        Route::get('mappings/create', [SatusehatMappingController::class, 'create'])->name('mappings.create');
        Route::post('mappings', [SatusehatMappingController::class, 'store'])->name('mappings.store');
        Route::get('mappings/{mapping}', [SatusehatMappingController::class, 'show'])->where('mapping', DatabaseRouteKey::PATTERN)->name('mappings.show');
        Route::post('mappings/{mapping}/review', [SatusehatMappingController::class, 'review'])->where('mapping', DatabaseRouteKey::PATTERN)->name('mappings.review');
        // SATUSEHAT-3 — human verification stamp (required before profile-family activate).
        Route::post('mappings/{mapping}/verify', [SatusehatMappingController::class, 'verify'])->where('mapping', DatabaseRouteKey::PATTERN)->name('mappings.verify');
        Route::post('mappings/{mapping}/activate', [SatusehatMappingController::class, 'activate'])->where('mapping', DatabaseRouteKey::PATTERN)->name('mappings.activate');
        Route::post('mappings/{mapping}/deprecate', [SatusehatMappingController::class, 'deprecate'])->where('mapping', DatabaseRouteKey::PATTERN)->name('mappings.deprecate');
    });

    Route::middleware('permission:manage_satusehat_settings')->group(function () {
        // SATUSEHAT-3 — read-only production-readiness (production stays blocked).
        Route::get('production-readiness', [SatusehatDentalController::class, 'productionReadiness'])->name('production-readiness');
    });

    Route::middleware('permission:manage_satusehat_settings')->group(function () {
        Route::get('identifiers', [SatusehatIdentifierController::class, 'index'])->name('identifiers.index');
        Route::post('identifiers', [SatusehatIdentifierController::class, 'store'])->name('identifiers.store');
        Route::post('identifiers/{identifier}/deactivate', [SatusehatIdentifierController::class, 'deactivate'])->where('identifier', DatabaseRouteKey::PATTERN)->name('identifiers.deactivate');
        // SATUSEHAT-2 — verify an existing IHS identifier against the sandbox
        // (GET-by-id; refused while the integration is disabled).
        Route::post('identifiers/{identifier}/verify', [SatusehatIdentifierController::class, 'verify'])->where('identifier', DatabaseRouteKey::PATTERN)->name('identifiers.verify');
    });

    // SATUSEHAT-4A — credential-independent operational readiness & data-quality
    // workspace. Read side (dashboard + issues) is view-or-manage; every write
    // action needs the remediation permission; waivers need their own
    // permission. Branch scope resolves server-side — never from the request.
    Route::middleware('permission:view_satusehat_readiness|manage_satusehat_remediation')->group(function () {
        Route::get('readiness', [SatusehatReadinessController::class, 'index'])->name('readiness.index');
        Route::get('readiness/issues', [SatusehatReadinessController::class, 'issues'])->name('readiness.issues');
        Route::get('readiness/issues/{issue}', [SatusehatReadinessController::class, 'issueShow'])->where('issue', DatabaseRouteKey::PATTERN)->name('readiness.issues.show');
    });

    Route::middleware('permission:manage_satusehat_remediation')->group(function () {
        Route::post('readiness/recalculate', [SatusehatReadinessController::class, 'recalculate'])->name('readiness.recalculate');
        Route::post('readiness/issues/{issue}/acknowledge', [SatusehatRemediationController::class, 'acknowledge'])->where('issue', DatabaseRouteKey::PATTERN)->name('readiness.issues.acknowledge');
        Route::post('readiness/issues/{issue}/assign', [SatusehatRemediationController::class, 'assign'])->where('issue', DatabaseRouteKey::PATTERN)->name('readiness.issues.assign');
        Route::post('readiness/issues/{issue}/start', [SatusehatRemediationController::class, 'start'])->where('issue', DatabaseRouteKey::PATTERN)->name('readiness.issues.start');
        Route::post('readiness/issues/{issue}/request-review', [SatusehatRemediationController::class, 'requestReview'])->where('issue', DatabaseRouteKey::PATTERN)->name('readiness.issues.request-review');
        Route::post('readiness/issues/{issue}/resolve', [SatusehatRemediationController::class, 'resolve'])->where('issue', DatabaseRouteKey::PATTERN)->name('readiness.issues.resolve');
        Route::post('readiness/issues/{issue}/reopen', [SatusehatRemediationController::class, 'reopen'])->where('issue', DatabaseRouteKey::PATTERN)->name('readiness.issues.reopen');
    });

    Route::middleware('permission:manage_satusehat_readiness_waivers')
        ->post('readiness/issues/{issue}/waive', [SatusehatRemediationController::class, 'waive'])
        ->where('issue', DatabaseRouteKey::PATTERN)
        ->name('readiness.issues.waive');

    // SATUSEHAT-4A — master clinical diagnosis governance (clinical reference
    // data; SATUSEHAT mapping stays a separate reviewed lifecycle).
    // SATUSEHAT-4B — the review actions (approve/reject/activate/deprecate)
    // require the dedicated review_clinical_terminology permission; separation
    // of duties (no self-approval) is re-enforced in the service layer.
    Route::middleware('permission:manage_structured_diagnoses|review_clinical_terminology')->group(function () {
        Route::get('diagnoses', [ClinicalDiagnosisController::class, 'index'])->name('diagnoses.index');
    });
    Route::middleware('permission:manage_structured_diagnoses')->group(function () {
        Route::post('diagnoses', [ClinicalDiagnosisController::class, 'store'])->name('diagnoses.store');
        Route::post('diagnoses/{diagnosis}/submit-review', [ClinicalDiagnosisController::class, 'submitReview'])->name('diagnoses.submit-review');
    });
    Route::middleware('permission:review_clinical_terminology')->group(function () {
        Route::post('diagnoses/{diagnosis}/approve', [ClinicalDiagnosisController::class, 'approve'])->name('diagnoses.approve');
        Route::post('diagnoses/{diagnosis}/reject', [ClinicalDiagnosisController::class, 'reject'])->name('diagnoses.reject');
        Route::post('diagnoses/{diagnosis}/activate', [ClinicalDiagnosisController::class, 'activate'])->name('diagnoses.activate');
        Route::post('diagnoses/{diagnosis}/deprecate', [ClinicalDiagnosisController::class, 'deprecate'])->name('diagnoses.deprecate');
    });

    // SATUSEHAT-4B — branch-scoped rollout configuration (no global switch).
    Route::middleware('permission:configure_diagnosis_rollout')->group(function () {
        Route::get('rollout', [DiagnosisRolloutController::class, 'index'])->name('rollout.index');
        Route::post('rollout/{branch}', [DiagnosisRolloutController::class, 'update'])->name('rollout.update');
    });

    // SATUSEHAT-4B — structured diagnosis adoption dashboard (read-only, PII-free).
    Route::middleware('permission:view_diagnosis_adoption')
        ->get('adoption', [SatusehatDiagnosisAdoptionController::class, 'index'])
        ->name('adoption.index');

    // SATUSEHAT-4C — branch readiness remediation & internal pilot operations.
    // Read side is branch-scoped server-side; every write action maps to a
    // dedicated least-privilege permission. Nothing here enables external
    // submission or production — pilot readiness is INTERNAL only.
    Route::middleware('permission:view_satusehat_branch_readiness|view_satusehat_pilot_metrics|manage_satusehat_branch_remediation')->group(function () {
        Route::get('branches', [SatusehatBranchReadinessController::class, 'index'])->name('branches.index');
        Route::get('branches/pilot-operations', [SatusehatBranchReadinessController::class, 'pilotOperations'])->name('branches.pilot-operations');
        Route::get('branches/{branch}', [SatusehatBranchReadinessController::class, 'show'])->whereNumber('branch')->name('branches.show');
    });

    Route::middleware('permission:manage_satusehat_branch_remediation')->group(function () {
        Route::post('branches/{branch}/recalculate', [SatusehatBranchReadinessController::class, 'recalculate'])->whereNumber('branch')->name('branches.recalculate');
        Route::post('branches/issues/{issue}/assign', [SatusehatBranchReadinessController::class, 'assignIssue'])->where('issue', DatabaseRouteKey::PATTERN)->name('branches.issues.assign');
        Route::post('branches/issues/{issue}/escalate', [SatusehatBranchReadinessController::class, 'escalateIssue'])->where('issue', DatabaseRouteKey::PATTERN)->name('branches.issues.escalate');
        Route::post('branches/issues/{issue}/review', [SatusehatBranchReadinessController::class, 'reviewIssue'])->where('issue', DatabaseRouteKey::PATTERN)->name('branches.issues.review');
    });

    Route::middleware('permission:configure_satusehat_internal_pilot')->group(function () {
        Route::post('branches/{branch}/pilot/select', [SatusehatInternalPilotController::class, 'select'])->whereNumber('branch')->name('branches.pilot.select');
        Route::post('branches/{branch}/pilot/suspend', [SatusehatInternalPilotController::class, 'suspend'])->whereNumber('branch')->name('branches.pilot.suspend');
        Route::post('branches/{branch}/pilot/resume', [SatusehatInternalPilotController::class, 'resume'])->whereNumber('branch')->name('branches.pilot.resume');
        Route::post('branches/{branch}/pilot/thresholds', [SatusehatInternalPilotController::class, 'setThresholds'])->whereNumber('branch')->name('branches.pilot.thresholds');
    });

    Route::middleware('permission:approve_satusehat_internal_pilot')
        ->post('branches/{branch}/pilot/approve', [SatusehatInternalPilotController::class, 'approve'])
        ->whereNumber('branch')->name('branches.pilot.approve');

    Route::middleware('permission:run_satusehat_pilot_rehearsal')
        ->post('branches/{branch}/pilot/rehearse', [SatusehatInternalPilotController::class, 'rehearse'])
        ->whereNumber('branch')->name('branches.pilot.rehearse');

    // SATUSEHAT-4D — multi-branch readiness scale-up & operational governance.
    // Read side is branch-scoped server-side; every write maps to a dedicated
    // least-privilege permission. Nothing here enables external submission or
    // production — readiness is INTERNAL only; the credential blocker is separate.

    // Comparative multi-branch readiness matrix (read-only).
    Route::middleware('permission:view_satusehat_multi_branch_readiness')
        ->get('multi-branch', [SatusehatMultiBranchReadinessController::class, 'index'])
        ->name('multi-branch.index');

    // Executive / owner aggregate dashboard (read-only, PII-free).
    Route::middleware('permission:view_satusehat_executive_readiness')
        ->get('executive', [SatusehatMultiBranchReadinessController::class, 'executive'])
        ->name('executive.index');

    // Rollout waves.
    Route::middleware('permission:view_satusehat_multi_branch_readiness|manage_satusehat_rollout_waves')->group(function () {
        Route::get('waves', [SatusehatRolloutWaveController::class, 'index'])->name('waves.index');
        Route::get('waves/{wave}', [SatusehatRolloutWaveController::class, 'show'])->whereNumber('wave')->name('waves.show');
    });
    Route::middleware('permission:manage_satusehat_rollout_waves')->group(function () {
        Route::post('waves', [SatusehatRolloutWaveController::class, 'store'])->name('waves.store');
        Route::post('waves/{wave}/enroll', [SatusehatRolloutWaveController::class, 'enroll'])->whereNumber('wave')->name('waves.enroll');
        Route::post('waves/{wave}/remove-branch', [SatusehatRolloutWaveController::class, 'removeBranch'])->whereNumber('wave')->name('waves.remove-branch');
        Route::post('waves/{wave}/status', [SatusehatRolloutWaveController::class, 'changeStatus'])->whereNumber('wave')->name('waves.status');
        Route::post('waves/{wave}/suspend', [SatusehatRolloutWaveController::class, 'suspend'])->whereNumber('wave')->name('waves.suspend');
        Route::post('waves/{wave}/resume', [SatusehatRolloutWaveController::class, 'resume'])->whereNumber('wave')->name('waves.resume');
        Route::post('waves/{wave}/close', [SatusehatRolloutWaveController::class, 'close'])->whereNumber('wave')->name('waves.close');
    });
    Route::middleware('permission:approve_satusehat_rollout_wave')
        ->post('waves/{wave}/approve', [SatusehatRolloutWaveController::class, 'approve'])
        ->whereNumber('wave')->name('waves.approve');
    Route::middleware('permission:run_satusehat_pilot_rehearsal')
        ->post('waves/{wave}/rehearse', [SatusehatRolloutWaveController::class, 'rehearse'])
        ->whereNumber('wave')->name('waves.rehearse');

    // Branch readiness promotion / demotion + cross-branch bulk issue governance.
    Route::middleware('permission:promote_satusehat_branch')->group(function () {
        Route::post('branches/{branch}/promote', [SatusehatBranchGovernanceController::class, 'promote'])->whereNumber('branch')->name('branches.promote');
        Route::post('branches/{branch}/demote', [SatusehatBranchGovernanceController::class, 'demote'])->whereNumber('branch')->name('branches.demote');
        Route::post('branches/{branch}/readiness-suspend', [SatusehatBranchGovernanceController::class, 'suspend'])->whereNumber('branch')->name('branches.readiness-suspend');
        Route::post('branches/{branch}/readiness-resume', [SatusehatBranchGovernanceController::class, 'resume'])->whereNumber('branch')->name('branches.readiness-resume');
    });
    Route::middleware('permission:manage_satusehat_branch_remediation')
        ->post('issues/bulk-assign', [SatusehatBranchGovernanceController::class, 'bulkAssignIssues'])
        ->name('issues.bulk-assign');

    // Change-control governance.
    Route::middleware('permission:manage_satusehat_change_control')->group(function () {
        Route::get('change-control', [SatusehatChangeControlController::class, 'index'])->name('change-control.index');
        Route::post('change-control', [SatusehatChangeControlController::class, 'store'])->name('change-control.store');
        Route::post('change-control/{changeRequest}/review', [SatusehatChangeControlController::class, 'review'])->whereNumber('changeRequest')->name('change-control.review');
        Route::post('change-control/{changeRequest}/approve', [SatusehatChangeControlController::class, 'approve'])->whereNumber('changeRequest')->name('change-control.approve');
        Route::post('change-control/{changeRequest}/reject', [SatusehatChangeControlController::class, 'reject'])->whereNumber('changeRequest')->name('change-control.reject');
        Route::post('change-control/{changeRequest}/apply', [SatusehatChangeControlController::class, 'apply'])->whereNumber('changeRequest')->name('change-control.apply');
    });

    // Human operator UAT workflow.
    Route::middleware('permission:record_satusehat_uat_signoff')->group(function () {
        Route::get('uat', [SatusehatUatController::class, 'index'])->name('uat.index');
        Route::get('uat/{run}', [SatusehatUatController::class, 'show'])->whereNumber('run')->name('uat.show');
        Route::post('uat', [SatusehatUatController::class, 'store'])->name('uat.store');
        Route::post('uat/{run}/scenario', [SatusehatUatController::class, 'scenario'])->whereNumber('run')->name('uat.scenario');
        Route::post('uat/{run}/signoff', [SatusehatUatController::class, 'signoff'])->whereNumber('run')->name('uat.signoff');
        Route::post('uat/{run}/finalize', [SatusehatUatController::class, 'finalize'])->whereNumber('run')->name('uat.finalize');
        Route::post('uat/{run}/reject', [SatusehatUatController::class, 'reject'])->whereNumber('run')->name('uat.reject');
    });
});

/*
|--------------------------------------------------------------------------
| Sprint 3 — Lab Order Core
|--------------------------------------------------------------------------
*/
Route::middleware('auth')->group(function () {
    Route::get('lab-orders', [LabOrderController::class, 'index'])
        ->name('lab-orders.index')->middleware('permission:view_lab_orders|manage_lab_orders');
    Route::get('lab-orders/create', [LabOrderController::class, 'create'])
        ->name('lab-orders.create')->middleware('permission:create_lab_orders|manage_lab_orders');
    Route::post('lab-orders', [LabOrderController::class, 'store'])
        ->name('lab-orders.store')->middleware('permission:create_lab_orders|manage_lab_orders');
    Route::get('lab-orders/{labOrder}', [LabOrderController::class, 'show'])
        ->name('lab-orders.show')->middleware('permission:view_lab_orders|manage_lab_orders');
    Route::get('lab-orders/{labOrder}/edit', [LabOrderController::class, 'edit'])
        ->name('lab-orders.edit')->middleware('permission:update_lab_orders|manage_lab_orders');
    Route::put('lab-orders/{labOrder}', [LabOrderController::class, 'update'])
        ->name('lab-orders.update')->middleware('permission:update_lab_orders|manage_lab_orders');
    Route::post('lab-orders/{labOrder}/cancel', [LabOrderController::class, 'cancel'])
        ->name('lab-orders.cancel')->middleware('permission:cancel_lab_orders|manage_lab_orders');

    // Attachments — authorization enforced by LabOrderPolicy in the controller.
    Route::post('lab-orders/{labOrder}/attachments', [AttachmentController::class, 'upload'])
        ->name('lab-orders.attachments.upload');
    Route::delete('lab-orders/{labOrder}/attachments/{attachment}', [AttachmentController::class, 'destroy'])
        ->name('lab-orders.attachments.destroy');

    /*
     * STORAGE-PUBLIC-CLINICAL-EVIDENCE-1 — attachments and legacy PoD
     * signatures used to be linked straight off the publicly served disk.
     * They now stream from the private clinical disk, each authorised against
     * the policy of the entity that owns it.
     */
    Route::get('attachments/{attachment}/download', [AttachmentDownloadController::class, 'show'])
        ->name('attachments.download');
    Route::get('deliveries/{delivery}/receiver-signature', [AttachmentDownloadController::class, 'deliverySignature'])
        ->name('deliveries.receiver-signature');
});

/*
|--------------------------------------------------------------------------
| Sprint 21 Phase 21.3 — Lab Case Candidate Queue (read-only)
|--------------------------------------------------------------------------
| Admin Lab queue of LabCaseCandidate records generated from paid RME invoices.
| Phase 21.4 adds explicit conversion to LabOrder.
*/
// DMS-RME-REVISION-PROGRAM-4 / R-19 — `{candidate}` binds
// trx_lab_case_candidates.id (bigint); it takes DatabaseRouteKey::PATTERN so a
// non-key segment is a 404, never a 22P02/22003 HTTP 500, and a leading-zero
// alias never reaches (or converts) a real candidate.
Route::middleware('auth')->prefix('lab')->name('lab-')->group(function () {
    Route::get('case-candidates', [LabCaseCandidateController::class, 'index'])
        ->name('case-candidates.index')
        ->middleware('permission:view_lab_orders|manage_lab_orders');
    Route::get('case-candidates/{candidate}', [LabCaseCandidateController::class, 'show'])
        ->name('case-candidates.show')
        ->where('candidate', DatabaseRouteKey::PATTERN)
        ->middleware('permission:view_lab_orders|manage_lab_orders');
    Route::post('case-candidates/{candidate}/convert', [LabCaseCandidateController::class, 'convert'])
        ->name('case-candidates.convert')
        ->where('candidate', DatabaseRouteKey::PATTERN)
        ->middleware('permission:create_lab_orders|manage_lab_orders');
});

/*
|--------------------------------------------------------------------------
| LAB-WORKFLOW-V2 Phase 2 — Cabang request, courier pickup, lab receive
|--------------------------------------------------------------------------
| Cabang (branch) V2 request workspace, courier pickup queue, and the
| authorized private evidence stream. Every mutation is additionally guarded
| server-side by the workflow services + state machine (branch/ownership/
| status/evidence) — route permissions are only the first layer.
*/
Route::middleware('auth')->prefix('lab')->group(function () {
    // Cabang (branch nurse / branch admin) workspace
    Route::middleware('permission:create_lab_branch_requests|manage_lab_orders')->group(function () {
        Route::get('workflow-requests', [LabWorkflowRequestController::class, 'index'])
            ->name('lab-workflow-requests.index');
        Route::get('workflow-requests/create', [LabWorkflowRequestController::class, 'create'])
            ->name('lab-workflow-requests.create');
        Route::post('workflow-requests', [LabWorkflowRequestController::class, 'store'])
            ->name('lab-workflow-requests.store');
        Route::get('workflow-requests/{labWorkflowRequest}', [LabWorkflowRequestController::class, 'show'])
            ->name('lab-workflow-requests.show');
        Route::post('workflow-requests/{labWorkflowRequest}/evidence', [LabWorkflowRequestController::class, 'storeEvidence'])
            ->name('lab-workflow-requests.evidence.store');
        Route::post('workflow-requests/{labWorkflowRequest}/submit-pickup', [LabWorkflowRequestController::class, 'submitPickup'])
            ->name('lab-workflow-requests.submit-pickup');
    });

    // Courier pickup queue + lab receive (policy-enforced per action)
    Route::middleware('permission:manage_lab_pickups|manage_lab_orders')->group(function () {
        Route::get('pickup-tasks', [LabPickupTaskController::class, 'index'])
            ->name('lab-pickup-tasks.index');
        Route::get('pickup-tasks/{pickupTask}', [LabPickupTaskController::class, 'show'])
            ->name('lab-pickup-tasks.show');
        Route::post('pickup-tasks/{pickupTask}/accept', [LabPickupTaskController::class, 'accept'])
            ->name('lab-pickup-tasks.accept');
        Route::post('pickup-tasks/{pickupTask}/picked-up', [LabPickupTaskController::class, 'pickedUp'])
            ->name('lab-pickup-tasks.picked-up');
        Route::post('pickup-tasks/{pickupTask}/start-transit', [LabPickupTaskController::class, 'startTransit'])
            ->name('lab-pickup-tasks.start-transit');
        Route::post('pickup-tasks/{pickupTask}/receive', [LabPickupTaskController::class, 'receive'])
            ->name('lab-pickup-tasks.receive');
    });

    // Private evidence stream — policy-authorized (LabWorkflowEvidencePolicy).
    Route::get('workflow-evidence/{evidence}', [LabWorkflowEvidenceController::class, 'show'])
        ->name('lab-workflow-evidence.show');

    // --- LAB-WORKFLOW-V2 Phase 3: lab-side pipeline hub -------------------
    // Analysis / production / QC / external-lab actions. Route permission is
    // layer 1; the state machine + workflow services re-validate everything.
    Route::get('v2-orders', [LabV2OrderController::class, 'index'])
        ->name('lab-v2-orders.index')
        ->middleware('permission:view_lab_orders|manage_lab_orders');
    Route::get('v2-orders/{labV2Order}', [LabV2OrderController::class, 'show'])
        ->name('lab-v2-orders.show')
        ->middleware('permission:view_lab_orders|manage_lab_orders');

    Route::post('v2-orders/{labV2Order}/register', [LabV2OrderController::class, 'registerModel'])
        ->name('lab-v2-orders.register')
        ->middleware('permission:manage_lab_orders');
    Route::post('v2-orders/{labV2Order}/analyze', [LabV2OrderController::class, 'analyze'])
        ->name('lab-v2-orders.analyze')
        ->middleware('permission:manage_lab_orders');

    Route::post('v2-orders/{labV2Order}/assign-technician', [LabV2OrderController::class, 'assignTechnician'])
        ->name('lab-v2-orders.assign-technician')
        ->middleware('permission:assign_technicians|manage_production');
    Route::post('v2-orders/{labV2Order}/steps/start', [LabV2OrderController::class, 'startStep'])
        ->name('lab-v2-orders.steps.start')
        ->middleware('permission:start_production_work|manage_production');
    Route::post('v2-orders/{labV2Order}/steps/complete', [LabV2OrderController::class, 'completeStep'])
        ->name('lab-v2-orders.steps.complete')
        ->middleware('permission:complete_production_work|manage_production');
    Route::post('v2-orders/{labV2Order}/send-to-qc', [LabV2OrderController::class, 'sendToQc'])
        ->name('lab-v2-orders.send-to-qc')
        ->middleware('permission:send_to_qc|manage_production');

    Route::post('v2-orders/{labV2Order}/qc/pass', [LabV2OrderController::class, 'qcPass'])
        ->name('lab-v2-orders.qc-pass')
        ->middleware('permission:pass_qc|manage_quality_control');
    Route::post('v2-orders/{labV2Order}/qc/fail', [LabV2OrderController::class, 'qcFail'])
        ->name('lab-v2-orders.qc-fail')
        ->middleware('permission:reject_qc|manage_quality_control');

    Route::post('v2-orders/{labV2Order}/external/dispatch', [LabV2OrderController::class, 'externalDispatch'])
        ->name('lab-v2-orders.external-dispatch')
        ->middleware('permission:manage_lab_orders');
    Route::post('v2-orders/{labV2Order}/external/sent', [LabV2OrderController::class, 'externalSent'])
        ->name('lab-v2-orders.external-sent')
        ->middleware('permission:manage_lab_orders');
    Route::post('v2-orders/{labV2Order}/external/in-progress', [LabV2OrderController::class, 'externalInProgress'])
        ->name('lab-v2-orders.external-in-progress')
        ->middleware('permission:manage_lab_orders');
    Route::post('v2-orders/{labV2Order}/external/returned', [LabV2OrderController::class, 'externalReturned'])
        ->name('lab-v2-orders.external-returned')
        ->middleware('permission:manage_lab_orders');
    Route::post('v2-orders/{labV2Order}/external/review', [LabV2OrderController::class, 'externalReview'])
        ->name('lab-v2-orders.external-review')
        ->middleware('permission:manage_lab_orders');

    // External lab master data (Admin Lab).
    Route::get('external-labs', [ExternalLabController::class, 'index'])
        ->name('lab-external-labs.index')
        ->middleware('permission:manage_lab_orders');
    Route::post('external-labs', [ExternalLabController::class, 'store'])
        ->name('lab-external-labs.store')
        ->middleware('permission:manage_lab_orders');

    // --- LAB-WORKFLOW-V2 Phase 4: delivery with mandatory proof gates ------
    // Policy-enforced per action; the photo/signature gates are re-verified in
    // LabDeliveryWorkflowService + the state machine (server-side).
    Route::middleware('permission:view_delivery|manage_delivery|manage_lab_orders')->group(function () {
        Route::get('delivery-tasks', [LabDeliveryTaskController::class, 'index'])
            ->name('lab-delivery-tasks.index');
        Route::get('delivery-tasks/{deliveryTask}', [LabDeliveryTaskController::class, 'show'])
            ->name('lab-delivery-tasks.show');
    });
    Route::post('v2-orders/{labV2Order}/delivery-task', [LabDeliveryTaskController::class, 'store'])
        ->name('lab-v2-orders.delivery-task.store')
        ->middleware('permission:create_delivery|manage_delivery|manage_lab_orders');
    Route::post('delivery-tasks/{deliveryTask}/accept', [LabDeliveryTaskController::class, 'accept'])
        ->name('lab-delivery-tasks.accept')
        ->middleware('permission:start_delivery|manage_delivery');
    Route::post('delivery-tasks/{deliveryTask}/handover', [LabDeliveryTaskController::class, 'submitHandover'])
        ->name('lab-delivery-tasks.handover')
        ->middleware('permission:start_delivery|manage_delivery');
    Route::post('delivery-tasks/{deliveryTask}/start-transit', [LabDeliveryTaskController::class, 'startTransit'])
        ->name('lab-delivery-tasks.start-transit')
        ->middleware('permission:start_delivery|manage_delivery');
    Route::post('delivery-tasks/{deliveryTask}/arrived', [LabDeliveryTaskController::class, 'markArrived'])
        ->name('lab-delivery-tasks.arrived')
        ->middleware('permission:start_delivery|manage_delivery');
    Route::post('delivery-tasks/{deliveryTask}/complete', [LabDeliveryTaskController::class, 'complete'])
        ->name('lab-delivery-tasks.complete')
        ->middleware('permission:mark_delivered|manage_delivery');

    // --- LAB-WORKFLOW-V2 Phase 8/9: read-only operational dashboard + SLA ---
    // Branch/role scope is enforced server-side inside the dashboard service.
    Route::get('operational-dashboard', [LabWorkflowOperationalDashboardController::class, 'index'])
        ->name('lab-workflow-dashboard.index')
        ->middleware('permission:view_lab_orders|manage_lab_orders');

    // --- LAB-PROD-2: Operational Analytics & KPI (read-only) ---
    // Tier resolved server-side (full management / own technician). Owner/Admin
    // Lab/Supervisor see all-branch analytics; a linked technician is forced to
    // their own data. No PII in any KPI/drilldown/export.
    Route::get('analytics/operational-kpi', [LabOperationalAnalyticsController::class, 'index'])
        ->name('lab-analytics.operational-kpi.index')
        ->middleware('permission:view_lab_operational_analytics|view_own_lab_operational_analytics|manage_lab_orders');
    Route::get('analytics/operational-kpi/export', [LabOperationalAnalyticsController::class, 'export'])
        ->name('lab-analytics.operational-kpi.export')
        ->middleware('permission:view_lab_operational_analytics|view_own_lab_operational_analytics|manage_lab_orders');

    // --- LAB-PROD-3: Technician Capacity Planning (read-only decision-support) ---
    // Tier resolved server-side (full / own technician). Owner/Admin Lab see all;
    // a linked technician is forced to own data. No PII. No auto-assignment.
    Route::get('capacity-planning', [LabTechnicianCapacityController::class, 'index'])
        ->name('lab-capacity-planning.index')
        ->middleware('permission:view_lab_technician_capacity|view_own_lab_technician_capacity|manage_lab_technician_capacity');
    Route::get('capacity-planning/export', [LabTechnicianCapacityController::class, 'export'])
        ->name('lab-capacity-planning.export')
        ->middleware('permission:view_lab_technician_capacity|view_own_lab_technician_capacity|manage_lab_technician_capacity');

    // Capacity configuration management (manage only).
    Route::middleware('permission:manage_lab_technician_capacity')->group(function () {
        Route::get('capacity-planning/configuration', [LabCapacityConfigController::class, 'index'])
            ->name('lab-capacity-planning.configuration');
        Route::post('capacity-planning/capacity-profiles', [LabCapacityConfigController::class, 'storeCapacityProfile'])
            ->name('lab-capacity-planning.capacity-profiles.store');
        Route::put('capacity-planning/capacity-profiles/{capacityProfile}', [LabCapacityConfigController::class, 'updateCapacityProfile'])
            ->name('lab-capacity-planning.capacity-profiles.update');
        Route::delete('capacity-planning/capacity-profiles/{capacityProfile}', [LabCapacityConfigController::class, 'deactivateCapacityProfile'])
            ->name('lab-capacity-planning.capacity-profiles.deactivate');
        Route::post('capacity-planning/workload-profiles', [LabCapacityConfigController::class, 'storeWorkloadProfile'])
            ->name('lab-capacity-planning.workload-profiles.store');
        Route::put('capacity-planning/workload-profiles/{workloadProfile}', [LabCapacityConfigController::class, 'updateWorkloadProfile'])
            ->name('lab-capacity-planning.workload-profiles.update');
        Route::delete('capacity-planning/workload-profiles/{workloadProfile}', [LabCapacityConfigController::class, 'deactivateWorkloadProfile'])
            ->name('lab-capacity-planning.workload-profiles.deactivate');
        Route::post('capacity-planning/capabilities', [LabCapacityConfigController::class, 'storeCapability'])
            ->name('lab-capacity-planning.capabilities.store');
        Route::delete('capacity-planning/capabilities/{capability}', [LabCapacityConfigController::class, 'removeCapability'])
            ->name('lab-capacity-planning.capabilities.remove');
        Route::post('capacity-planning/availability-overrides', [LabCapacityConfigController::class, 'storeAvailabilityOverride'])
            ->name('lab-capacity-planning.availability.store');
        Route::delete('capacity-planning/availability-overrides/{availabilityOverride}', [LabCapacityConfigController::class, 'removeAvailabilityOverride'])
            ->name('lab-capacity-planning.availability.remove');
    });
});

/*
|--------------------------------------------------------------------------
| Sprint 4 — Production Workflow
|--------------------------------------------------------------------------
*/
Route::middleware('auth')->prefix('production')->name('production.')->group(function () {
    Route::get('/', [ProductionWorkflowController::class, 'board'])
        ->name('board')->middleware('permission:view_production|manage_production');
    Route::get('/{labOrder}', [ProductionWorkflowController::class, 'show'])
        ->name('show')->middleware('permission:view_production|manage_production');

    Route::post('/{labOrder}/assign', [ProductionAssignmentController::class, 'store'])
        ->name('assign')->middleware('permission:assign_technicians|manage_production');
    Route::post('/{labOrder}/reassign', [ProductionAssignmentController::class, 'reassign'])
        ->name('reassign')->middleware('permission:reassign_technicians|manage_production');

    Route::post('/{labOrder}/start', [ProductionWorkflowController::class, 'start'])
        ->name('start')->middleware('permission:start_production_work|manage_production');
    Route::post('/{labOrder}/pause', [ProductionWorkflowController::class, 'pause'])
        ->name('pause')->middleware('permission:pause_production_work|manage_production');
    Route::post('/{labOrder}/resume', [ProductionWorkflowController::class, 'resume'])
        ->name('resume')->middleware('permission:resume_production_work|manage_production');
    Route::post('/{labOrder}/complete', [ProductionWorkflowController::class, 'complete'])
        ->name('complete')->middleware('permission:complete_production_work|manage_production');
    Route::post('/{labOrder}/send-to-qc', [ProductionWorkflowController::class, 'sendToQc'])
        ->name('send-to-qc')->middleware('permission:send_to_qc|manage_production');

    Route::get('/{labOrder}/work-logs', [WorkLogController::class, 'index'])
        ->name('work-logs.index')->middleware('permission:view_production|manage_production');
    Route::patch('/{labOrder}/steps/{step}', [ProductionStepController::class, 'update'])
        ->name('steps.update');
});

/*
|--------------------------------------------------------------------------
| Sprint 5 — Quality Control
|--------------------------------------------------------------------------
*/
Route::middleware('auth')->prefix('quality-control')->name('quality-control.')->group(function () {
    Route::get('/', [QualityControlController::class, 'queue'])
        ->name('queue')->middleware('permission:view_quality_control|manage_quality_control');

    // Static segment before the {labOrder} catch-all.
    Route::patch('/checklists/{checklist}', [QcChecklistController::class, 'update'])
        ->name('checklists.update')->middleware('permission:update_qc_checklist|manage_quality_control');

    Route::get('/{labOrder}', [QualityControlController::class, 'show'])
        ->name('show')->middleware('permission:view_quality_control|manage_quality_control');
    Route::post('/{labOrder}/start', [QualityControlController::class, 'start'])
        ->name('start')->middleware('permission:start_qc|manage_quality_control');
    Route::post('/{labOrder}/pass', [QualityControlController::class, 'pass'])
        ->name('pass')->middleware('permission:pass_qc|manage_quality_control');
    Route::post('/{labOrder}/reject', [QualityControlController::class, 'reject'])
        ->name('reject')->middleware('permission:reject_qc|manage_quality_control');
    Route::post('/{labOrder}/remake', [QcRemakeController::class, 'store'])
        ->name('remake')->middleware('permission:request_remake|manage_quality_control');
    Route::post('/{labOrder}/evidence', [QualityControlController::class, 'evidence'])
        ->name('evidence.store')->middleware('permission:upload_qc_evidence|manage_quality_control');
});

/*
|--------------------------------------------------------------------------
| Sprint 6 - Delivery & POD
|--------------------------------------------------------------------------
*/
Route::middleware('auth')->prefix('deliveries')->name('deliveries.')->group(function () {
    Route::get('/', [DeliveryController::class, 'index'])
        ->name('index')->middleware('permission:view_delivery|manage_delivery');
    Route::post('/', [DeliveryController::class, 'store'])
        ->name('store')->middleware('permission:create_delivery|manage_delivery');
    Route::get('/{delivery}', [DeliveryController::class, 'show'])
        ->name('show')->middleware('permission:view_delivery|manage_delivery');
    Route::post('/{delivery}/assign-courier', [DeliveryController::class, 'assignCourier'])
        ->name('assign-courier')->middleware('permission:assign_courier|manage_delivery');
    Route::post('/{delivery}/reassign-courier', [DeliveryController::class, 'reassignCourier'])
        ->name('reassign-courier')->middleware('permission:assign_courier|manage_delivery');
    Route::post('/{delivery}/start', [DeliveryController::class, 'startDelivery'])
        ->name('start')->middleware('permission:start_delivery|manage_delivery');
    Route::post('/{delivery}/mark-delivered', [DeliveryController::class, 'markDelivered'])
        ->name('mark-delivered')->middleware('permission:mark_delivered|manage_delivery');
    Route::post('/{delivery}/complete', [DeliveryController::class, 'completeDelivery'])
        ->name('complete')->middleware('permission:complete_delivery|manage_delivery');
    Route::post('/{delivery}/pod', [DeliveryController::class, 'uploadPod'])
        ->name('pod')->middleware('permission:upload_pod|manage_delivery');
});

/*
|--------------------------------------------------------------------------
| Sprint 7 - Invoice & Payment
|--------------------------------------------------------------------------
*/
Route::middleware('auth')->group(function () {
    Route::get('invoices', [InvoiceController::class, 'index'])
        ->name('invoices.index')->middleware('permission:view_invoice|manage_invoice');
    Route::get('invoices/create', [InvoiceController::class, 'create'])
        ->name('invoices.create')->middleware('permission:create_invoice|manage_invoice');
    Route::post('invoices', [InvoiceController::class, 'store'])
        ->name('invoices.store')->middleware('permission:create_invoice|manage_invoice');
    Route::get('invoices/{invoice}', [InvoiceController::class, 'show'])
        ->name('invoices.show')->middleware('permission:view_invoice|manage_invoice');
    Route::post('invoices/{invoice}/issue', [InvoiceController::class, 'issue'])
        ->name('invoices.issue')->middleware('permission:issue_invoice|manage_invoice');
    Route::post('invoices/{invoice}/void', [InvoiceController::class, 'void'])
        ->name('invoices.void')->middleware('permission:void_invoice|manage_invoice');
    Route::post('invoices/{invoice}/payments', [PaymentController::class, 'store'])
        ->name('invoices.payments.store')->middleware('permission:create_payment|manage_payment');
});

/*
|--------------------------------------------------------------------------
| Sprint 8 — Reporting & Dashboard (read only)
|--------------------------------------------------------------------------
*/
Route::middleware('auth')->prefix('reports')->name('reports.')->group(function () {
    Route::get('dashboard', [ReportingDashboardController::class, 'index'])
        ->name('dashboard')->middleware('permission:view_dashboard|manage_report');

    Route::get('orders', [ReportController::class, 'orders'])
        ->name('orders')->middleware('permission:view_order_report|manage_report');
    Route::get('production', [ReportController::class, 'production'])
        ->name('production')->middleware('permission:view_production_report|manage_report');
    Route::get('qc', [ReportController::class, 'qualityControl'])
        ->name('qc')->middleware('permission:view_qc_report|manage_report');
    Route::get('delivery', [ReportController::class, 'delivery'])
        ->name('delivery')->middleware('permission:view_delivery_report|manage_report');
    Route::get('invoices', [ReportController::class, 'invoices'])
        ->name('invoices')->middleware('permission:view_invoice_report|manage_report');
    Route::get('payments', [ReportController::class, 'payments'])
        ->name('payments')->middleware('permission:view_payment_report|manage_report');
    Route::get('outstanding', [ReportController::class, 'outstanding'])
        ->name('outstanding')->middleware('permission:view_invoice_report|manage_report');
    Route::get('revenue', [ReportController::class, 'revenue'])
        ->name('revenue')->middleware('permission:view_invoice_report|manage_report');

    // Exports (require export_report + the report's own permission via controller).
    Route::middleware('permission:export_report|manage_report')->group(function () {
        Route::get('orders/export', [ExportReportController::class, 'exportOrders'])->name('orders.export');
        Route::get('production/export', [ExportReportController::class, 'exportProduction'])->name('production.export');
        Route::get('qc/export', [ExportReportController::class, 'exportQualityControl'])->name('qc.export');
        Route::get('delivery/export', [ExportReportController::class, 'exportDelivery'])->name('delivery.export');
        Route::get('invoices/export', [ExportReportController::class, 'exportInvoices'])->name('invoices.export');
        Route::get('payments/export', [ExportReportController::class, 'exportPayments'])->name('payments.export');
        Route::get('outstanding/export', [ExportReportController::class, 'exportOutstanding'])->name('outstanding.export');
        Route::get('revenue/export', [ExportReportController::class, 'exportRevenue'])->name('revenue.export');
    });
});

/*
|--------------------------------------------------------------------------
| Sprint 12 - Inventory Core
|--------------------------------------------------------------------------
*/
Route::middleware('auth')->prefix('inventory')->name('inventory.')->group(function () {
    Route::get('dashboard', [InventoryDashboardController::class, 'index'])->name('dashboard');

    Route::get('alerts', [InventoryAlertController::class, 'index'])->name('alerts.index');

    Route::get('analytics', [InventoryAnalyticsController::class, 'index'])->name('analytics.index');

    Route::get('executive-dashboard', [InventoryExecutiveDashboardController::class, 'index'])->name('executive-dashboard');

    Route::get('activity-logs', [InventoryActivityLogController::class, 'index'])->name('activity-logs.index');
    Route::get('activity-logs/{inventoryActivityLog}', [InventoryActivityLogController::class, 'show'])->name('activity-logs.show');

    Route::get('reports', [InventoryReportController::class, 'index'])->name('reports.index');
    Route::get('reports/export', [InventoryReportController::class, 'export'])->name('reports.export');
    Route::get('reports/batch-disposals', [InventoryBatchDisposalReportController::class, 'index'])->name('reports.batch-disposals.index');
    Route::get('reports/batch-disposals/export', [InventoryBatchDisposalReportController::class, 'export'])->name('reports.batch-disposals.export');
    Route::get('reports/batch-disposals/print', [InventoryBatchDisposalReportController::class, 'print'])->name('reports.batch-disposals.print');
    Route::get('reports/batch-monthly-closing', [InventoryBatchMonthlyClosingPackController::class, 'index'])->name('reports.batch-monthly-closing.index');
    Route::get('reports/batch-monthly-closing/export', [InventoryBatchMonthlyClosingPackController::class, 'export'])->name('reports.batch-monthly-closing.export');
    Route::get('reports/batch-monthly-closing/print', [InventoryBatchMonthlyClosingPackController::class, 'print'])->name('reports.batch-monthly-closing.print');
    Route::get('reports/room-stock/refill-checklist', [InventoryReportController::class, 'downloadRoomStockRefillChecklist'])->name('reports.room-stock.refill-checklist');

    Route::get('stock', [InventoryStockController::class, 'index'])->name('stock.index');

    Route::get('batches', [InventoryBatchController::class, 'index'])->name('batches.index');
    Route::get('batches/{inventoryBatch}', [InventoryBatchController::class, 'show'])->name('batches.show');
    Route::post('batches/{inventoryBatch}/action-logs', [InventoryBatchActionLogController::class, 'store'])->name('batches.action-logs.store');
    Route::post('batches/{inventoryBatch}/disposal-requests', [InventoryBatchDisposalRequestController::class, 'store'])->name('batches.disposal-requests.store');

    Route::get('batch-disposal-requests', [InventoryBatchDisposalRequestController::class, 'index'])->name('batch-disposal-requests.index');
    Route::get('batch-disposal-requests/{batchDisposalRequest}', [InventoryBatchDisposalRequestController::class, 'show'])->name('batch-disposal-requests.show');
    Route::post('batch-disposal-requests/{batchDisposalRequest}/approve', [InventoryBatchDisposalRequestController::class, 'approve'])->name('batch-disposal-requests.approve');
    Route::post('batch-disposal-requests/{batchDisposalRequest}/reject', [InventoryBatchDisposalRequestController::class, 'reject'])->name('batch-disposal-requests.reject');
    Route::post('batch-disposal-requests/{batchDisposalRequest}/finalize-adjustment', [InventoryBatchDisposalRequestController::class, 'finalizeAdjustment'])->name('batch-disposal-requests.finalize-adjustment');
    Route::post('batch-disposal-requests/{batchDisposalRequest}/cancel', [InventoryBatchDisposalRequestController::class, 'cancel'])->name('batch-disposal-requests.cancel');

    Route::get('products/{product}/stock-card', [StockCardController::class, 'show'])->name('products.stock-card');
    Route::get('products/{product}/opening-stock', [InventoryStockController::class, 'openingStock'])->name('products.opening-stock.create');
    Route::post('products/{product}/opening-stock', [InventoryStockController::class, 'storeOpeningStock'])->name('products.opening-stock.store');
    Route::get('products/{product}/receive-stock', [InventoryStockController::class, 'receiveStock'])->name('products.receive-stock.create');
    Route::post('products/{product}/receive-stock', [InventoryStockController::class, 'storeReceiveStock'])->name('products.receive-stock.store');
    Route::get('products/{product}/adjust-in', [InventoryStockController::class, 'adjustIn'])->name('products.adjust-in.create');
    Route::post('products/{product}/adjust-in', [InventoryStockController::class, 'storeAdjustIn'])->name('products.adjust-in.store');
    Route::get('products/{product}/adjust-out', [InventoryStockController::class, 'adjustOut'])->name('products.adjust-out.create');
    Route::post('products/{product}/adjust-out', [InventoryStockController::class, 'storeAdjustOut'])->name('products.adjust-out.store');

    Route::resource('locations', InventoryLocationController::class);
    Route::resource('product-categories', ProductCategoryController::class)
        ->except(['show'])
        ->parameters(['product-categories' => 'productCategory']);
    Route::resource('product-units', ProductUnitController::class)
        ->except(['show'])
        ->parameters(['product-units' => 'productUnit']);
    Route::resource('location-minimums', LocationProductMinimumController::class)
        ->except(['show'])
        ->names('location-minimums')
        ->parameters(['location-minimums' => 'locationProductMinimum']);
    Route::get('products/import/template', [ProductImportController::class, 'template'])->name('products.import.template');
    Route::get('products/import', [ProductImportController::class, 'create'])->name('products.import');
    Route::post('products/import', [ProductImportController::class, 'store'])->name('products.import.store');
    Route::resource('products', InventoryProductController::class);
    Route::resource('suppliers', InventorySupplierController::class);

    Route::resource('stock-opnames', StockOpnameController::class)->only(['index', 'create', 'store', 'show']);
    Route::get('stock-opnames/{stockOpname}/review', [StockOpnameController::class, 'reviewScreen'])->name('stock-opnames.review-screen');
    Route::post('stock-opnames/{stockOpname}/review', [StockOpnameController::class, 'review'])->name('stock-opnames.review');
    Route::post('stock-opnames/{stockOpname}/finalize', [StockOpnameController::class, 'finalize'])->name('stock-opnames.finalize');
    Route::post('stock-opnames/{stockOpname}/cancel', [StockOpnameController::class, 'cancel'])->name('stock-opnames.cancel');
    Route::post('stock-opnames/{stockOpname}/products/{productId}/counted-quantity', [StockOpnameController::class, 'updateCountedQuantity'])->name('stock-opnames.update-counted-quantity');

    Route::resource('stock-transfers', StockTransferController::class)->only(['index', 'create', 'store', 'show', 'edit', 'update']);
    Route::get('stock-transfers/{stockTransfer}/checklist', [StockTransferController::class, 'downloadChecklist'])->name('stock-transfers.checklist');
    Route::post('stock-transfers/{stockTransfer}/submit', [StockTransferController::class, 'submit'])->name('stock-transfers.submit');
    Route::post('stock-transfers/{stockTransfer}/ship', [StockTransferController::class, 'ship'])->name('stock-transfers.ship');
    Route::post('stock-transfers/{stockTransfer}/receive', [StockTransferController::class, 'receive'])->name('stock-transfers.receive');
    Route::post('stock-transfers/{stockTransfer}/cancel', [StockTransferController::class, 'cancel'])->name('stock-transfers.cancel');

    // FIX-PRE-68-45 Scope G — branch PR workflow board (Kepala Cabang → Admin
    // Warehouse). Registered BEFORE the resource so "workflow" is not captured as a
    // {purchaseRequest} id. Read-only board; PR-create-only for Kepala Cabang.
    Route::get('purchase-requests/workflow', [PurchaseRequestWorkflowController::class, 'index'])
        ->name('purchase-requests.workflow');
    Route::resource('purchase-requests', PurchaseRequestController::class)->only(['index', 'create', 'store', 'show', 'edit', 'update']);
    Route::post('purchase-requests/{purchaseRequest}/submit', [PurchaseRequestController::class, 'submit'])->name('purchase-requests.submit');
    Route::post('purchase-requests/{purchaseRequest}/approve', [PurchaseRequestController::class, 'approve'])->name('purchase-requests.approve');
    Route::post('purchase-requests/{purchaseRequest}/reject', [PurchaseRequestController::class, 'reject'])->name('purchase-requests.reject');
    Route::post('purchase-requests/{purchaseRequest}/cancel', [PurchaseRequestController::class, 'cancel'])->name('purchase-requests.cancel');

    Route::resource('purchase-orders', PurchaseOrderController::class)->only(['index', 'create', 'store', 'show', 'edit', 'update']);
    Route::post('purchase-orders/{purchaseOrder}/submit', [PurchaseOrderController::class, 'submit'])->name('purchase-orders.submit');
    Route::post('purchase-orders/{purchaseOrder}/approve', [PurchaseOrderController::class, 'approve'])->name('purchase-orders.approve');
    Route::post('purchase-orders/{purchaseOrder}/send', [PurchaseOrderController::class, 'send'])->name('purchase-orders.send');
    Route::post('purchase-orders/{purchaseOrder}/cancel', [PurchaseOrderController::class, 'cancel'])->name('purchase-orders.cancel');
    Route::get('purchase-orders/{purchaseOrder}/supplier/{supplier}/pdf', [PurchaseOrderController::class, 'supplierPdf'])->name('purchase-orders.supplier-pdf');

    Route::resource('goods-receipts', GoodsReceiptController::class)->only(['index', 'create', 'store', 'show', 'edit', 'update']);
    Route::post('goods-receipts/{goodsReceipt}/submit', [GoodsReceiptController::class, 'submit'])->name('goods-receipts.submit');
    Route::post('goods-receipts/{goodsReceipt}/post', [GoodsReceiptController::class, 'post'])->name('goods-receipts.post');
    Route::post('goods-receipts/{goodsReceipt}/cancel', [GoodsReceiptController::class, 'cancel'])->name('goods-receipts.cancel');
    Route::post('goods-receipts/{goodsReceipt}/void', [GoodsReceiptController::class, 'void'])->name('goods-receipts.void');
});

/*
|--------------------------------------------------------------------------
| ENT-7 — Developer Assistance Console
|--------------------------------------------------------------------------
| Read-only, Super-Admin/permission-gated, audited, PII-masked. GET only —
| the console must never expose a mutating route (ENT7-DC001).
*/
if (config('developer_console.enabled', true)) {
    /*
    | FEATURE-DEV-CONSOLE-OBSERVABILITY-1 — the console is now the DaengtisiaMS
    | Observability Console. Same gate (auth + view_developer_console, Super
    | Admin only), still GET only. `developer-console.index` stays the entry
    | route name (ENT-7 governance looks it up) and now renders Overview; the
    | ENT-7 diagnostic panels moved to `developer-console.diagnostics`.
    */
    Route::middleware(['auth', 'permission:view_developer_console'])
        ->prefix('dev-console')
        ->name('developer-console.')
        ->group(function () {
            Route::get('/', [ObservabilityConsoleController::class, 'overview'])->name('index');
            Route::get('/live-users', [ObservabilityConsoleController::class, 'liveUsers'])->name('live-users');
            Route::get('/errors', [ObservabilityConsoleController::class, 'errors'])->name('errors');
            Route::get('/errors/{event}', [ObservabilityConsoleController::class, 'errorShow'])
                ->whereUuid('event')
                ->name('errors.show');
            Route::get('/slow-requests', [ObservabilityConsoleController::class, 'slowRequests'])->name('slow-requests');
            Route::get('/slow-queries', [ObservabilityConsoleController::class, 'slowQueries'])->name('slow-queries');
            Route::get('/cache', [ObservabilityConsoleController::class, 'cache'])->name('cache');
            Route::get('/diagnostics', [DeveloperConsoleController::class, 'index'])->name('diagnostics');
        });

    // UIX-1 component catalog — dev-only, read-only, same Super-Admin/permission gate.
    Route::middleware(['auth', 'permission:view_developer_console'])
        ->get('/dev/ui-catalog', fn () => view('dev.ui-catalog'))
        ->name('developer-console.ui-catalog');
}

/*
| MON-1 — Foundation Monitoring & Observability (read-only consolidation).
| GET only; reuses the ENT-7 Developer Console permission (Super Admin only via
| Gate::before) — no new permission. Surfaces a single GO/WATCH/FAIL/UNKNOWN
| decision across existing health/deploy/queue/storage/audit signals. Never
| mutates runtime state and never runs heavy audits on a web request.
*/
if (config('foundation_monitoring.enabled', true)) {
    Route::middleware(['auth', 'permission:'.config('foundation_monitoring.ui.permission', 'view_developer_console')])
        ->get('/foundation/monitoring', [FoundationMonitoringController::class, 'index'])
        ->name('foundation.monitoring.index');
}

/*
| ROLL-5-1 — Five Branch Controlled Production Rollout Readiness (read-only).
| GET only; reuses the ENT-7 Developer Console permission (Super Admin only via
| Gate::before) — no new permission. Surfaces one GO/WATCH/FAIL/UNKNOWN decision
| plus per-stage (1 -> 3 -> 5 branch) readiness across app health, branch/role,
| RME/cashier/inventory, backup, restore-drill, monitoring, and deploy signals.
| Never mutates runtime state; never runs heavy audits or the capacity smoke on
| a web request. Certifies CONTROLLED 5-branch rollout only, not national scale.
*/
if (config('rollout_readiness.enabled', true)) {
    Route::middleware(['auth', 'permission:'.config('rollout_readiness.ui.permission', 'view_developer_console')])
        ->get('/foundation/rollout/five-branch-readiness', [FiveBranchRolloutReadinessController::class, 'index'])
        ->name('foundation.rollout.five-branch-readiness');
}

/*
|--------------------------------------------------------------------------
| REVISION-DOCTOR-AUTO-DEVICE-APPROVAL-APP-ONLY-LOGIN-1
|--------------------------------------------------------------------------
|
| APPROVAL → Approval Device Dokter.
|
| Deliberately NOT under `settings.` and not inside Master Data. Master Data →
| Device Dokter manages PHYSICAL hardware and its security lifecycle; this is an
| operational inbox answering "may this doctor use this device?". Merging them
| would have put a daily approval queue behind a security-administration screen.
|
| Authority is the two dedicated permissions, so Super Admin reaches it through
| the global Gate::before and Supervisor RME because RoleSeeder grants exactly
| these — no role-name comparison anywhere. Every write re-authorizes through the
| policy as well: the sidebar is a courtesy, never the boundary.
|
| There is no destroy route. An authorization is security history; trust is
| withdrawn with `revoke`.
*/
Route::middleware(['auth'])->group(function () {
    Route::middleware('permission:view_doctor_device_authorizations|manage_doctor_device_authorizations')
        ->group(function () {
            Route::get('doctor-device-authorizations', [DoctorDeviceAuthorizationController::class, 'index'])
                ->name('doctor-device-authorizations.index');
            Route::get('doctor-device-authorizations/{authorization}', [DoctorDeviceAuthorizationController::class, 'show'])
                ->name('doctor-device-authorizations.show');
        });

    Route::middleware('permission:manage_doctor_device_authorizations')->group(function () {
        Route::post('doctor-device-authorizations/{authorization}/approve',
            [DoctorDeviceAuthorizationController::class, 'approve'])
            ->name('doctor-device-authorizations.approve');
        Route::post('doctor-device-authorizations/{authorization}/reject',
            [DoctorDeviceAuthorizationController::class, 'reject'])
            ->name('doctor-device-authorizations.reject');
        Route::post('doctor-device-authorizations/{authorization}/revoke',
            [DoctorDeviceAuthorizationController::class, 'revoke'])
            ->name('doctor-device-authorizations.revoke');
        Route::post('doctor-device-authorizations/{authorization}/allow-re-request',
            [DoctorDeviceAuthorizationController::class, 'allowReRequest'])
            ->name('doctor-device-authorizations.allow-re-request');
    });
});

/*
| DOCTOR-PWA-WEBAUTHN-1 — the browser's route to the same device binding.
|
| Unauthenticated for the same reason ticket redemption is: there is no session
| yet, and creating one is the whole point. What stands in for a session is a
| short-lived server-side marker naming the account whose PASSWORD already
| verified, plus a one-time challenge bound to that marker's session.
|
| The marker is not a credential. Holding it lets a visitor ask for a challenge
| for an account whose password they already typed; completing the ceremony
| still requires a private key held by an approved clinic device, and the
| device, the doctor authorization and the credential are all re-asserted
| server-side before any session is opened.
|
| Reachable at all only when doctor.trusted_device_enforcement is on AND
| doctor.pwa_webauthn_device_login is on. With either off these routes exist but
| refuse, and a doctor's login behaves exactly as it does today.
*/
Route::middleware('web')->group(function () {
    Route::get('doctor-device-webauthn', [DoctorDeviceWebAuthnLoginController::class, 'show'])
        ->name('doctor-device-webauthn.show');

    /*
    | Throttled because these two are the unauthenticated surface: a visitor
    | holding a pending marker could otherwise mint challenges and attempt
    | assertions without limit.
    |
    | The number is chosen for a CLINIC, not for one person. Tablets sit behind
    | one NAT address, so a per-IP limit is really a per-clinic limit, and a
    | limit tight enough to stop a determined attacker would also be tight
    | enough to lock a busy morning out of their patients. One login costs two
    | requests, so 30/minute is roughly fifteen sign-ins a minute from a single
    | clinic — generous for real use, and still a hard ceiling on grinding.
    |
    | It is a rate limit, not a lockout: nothing is disabled and the window
    | clears on its own.
    */
    Route::middleware('throttle:30,1')->group(function () {
        Route::post('doctor-device-webauthn/options', [DoctorDeviceWebAuthnLoginController::class, 'options'])
            ->name('doctor-device-webauthn.options');
        Route::post('doctor-device-webauthn', [DoctorDeviceWebAuthnLoginController::class, 'store'])
            ->name('doctor-device-webauthn.store');
    });
});

/*
| REVISION-FRONT-OFFICE-BRANCH-DEVICE-LOCK-1 — the front-desk equivalent.
|
| Same shape and the same reasoning as the doctor ceremony above: unauthenticated
| because the denied login destroyed the session, holding only a short-lived
| marker that names the account whose password was already accepted. The marker
| is not a credential — completing the ceremony needs a private key held by an
| APPROVED device whose `branch_id` equals the branch the account is pinned to,
| and all of that is re-asserted server-side before a session exists.
|
| Reachable at all only when `front_office.branch_device_lock` is on AND the
| account is one of the armed ids. With the flag off these routes exist but
| refuse, and every Front Office login behaves exactly as it does today.
|
| Throttled on the same clinic-shaped reasoning recorded above: tablets sit
| behind one NAT address, so a per-IP limit is really a per-clinic limit. One
| login costs two requests. It is a rate limit, not a lockout.
*/
Route::middleware('web')->group(function () {
    Route::get('front-office-device-webauthn', [FrontOfficeDeviceWebAuthnLoginController::class, 'show'])
        ->name('front-office-device-webauthn.show');

    Route::middleware('throttle:30,1')->group(function () {
        Route::post('front-office-device-webauthn/options', [FrontOfficeDeviceWebAuthnLoginController::class, 'options'])
            ->name('front-office-device-webauthn.options');
        Route::post('front-office-device-webauthn', [FrontOfficeDeviceWebAuthnLoginController::class, 'store'])
            ->name('front-office-device-webauthn.store');
    });
});

/*
| Ticket redemption — the ONLY route that can turn a proven device plus valid
| credentials into a session.
|
| Unauthenticated by necessity (there is no session yet) but not unguarded: the
| ticket is a server-minted, hashed-at-rest, single-use, 60-second credential
| bound to user + doctor + device + authorization, all re-asserted here. It can
| only exist while enforcement is ON, and redemption refuses outright when it is
| OFF — so today this route cannot succeed at all.
|
| Throttled because it is an unauthenticated endpoint that ends in a login.
*/
Route::middleware('throttle:10,1')
    ->get('device-login/{ticket}', [DoctorDeviceLoginController::class, 'redeem'])
    ->where('ticket', '[a-f0-9]{64}')
    ->name('doctor-device-login.redeem');

/*
|--------------------------------------------------------------------------
| FEATURE-FINANCE-KLINIK-DATA-ANALYST-ROLES-1 (rule 186) — read-only oversight
|--------------------------------------------------------------------------
| The Finance Klinik and Data Analyst roles' whole surface. GET ONLY: there is
| no POST/PUT/PATCH/DELETE route under this prefix, and a test pins that.
|
| Three layers, none of them the sidebar:
|   1. route middleware — the area's named oversight permission (and
|      export_oversight_data on every print/PDF/CSV route);
|   2. the controller — the named `clinic-oversight.*` gate;
|   3. ClinicOversightScope — every record id is resolved through the
|      server-resolved branch set, so an out-of-scope id is a 404.
| No existing route, policy or branch scope is widened for these roles.
*/
Route::middleware('auth')->prefix('oversight')->name('oversight.')->group(function () {
    Route::middleware('permission:view_finance_analytics_dashboard')->group(function () {
        Route::get('dashboard', [OversightDashboardController::class, 'index'])->name('dashboard');
        Route::get('dashboard/metrics', [OversightDashboardController::class, 'metrics'])->name('dashboard.metrics');
        Route::middleware('permission:export_oversight_data')->group(function () {
            Route::get('dashboard/export', [OversightDashboardController::class, 'export'])->name('dashboard.export');
            Route::get('dashboard/print', [OversightDashboardController::class, 'print'])->name('dashboard.print');
        });
    });

    Route::middleware('permission:view_clinical_records_readonly')->group(function () {
        Route::get('rme', [OversightClinicalRecordController::class, 'index'])->name('rme.index');
        Route::get('rme/lookup', [OversightClinicalRecordController::class, 'lookup'])->name('rme.lookup');
        // DMS-RME-REVISION-PROGRAM-3 / R-11 — `patient` is a generic name, so it
        // is constrained on this route only (never globally: the settings
        // patient routes are outside this revision). `whereNumber` admitted an
        // overflow (TypeError on `int $patient`, HTTP 500) and a leading-zero
        // alias that opened — and audited — a real patient's history.
        Route::get('rme/patients/{patient}', [OversightClinicalRecordController::class, 'patient'])
            ->where('patient', DatabaseRouteKey::PATTERN)->name('rme.patients.show');
        // DMS-RME-REVISION-PROGRAM-2 / R-08 — `visit` is a generic parameter
        // name, so it is constrained per route (never globally) with the
        // canonical bigint-key pattern. `whereNumber` (`[0-9]+`) admitted a
        // number beyond PHP's integer range (TypeError on `int $visit`, HTTP
        // 500) and a leading-zero alias that opened a real visit.
        Route::get('rme/visits/{visit}', [OversightClinicalRecordController::class, 'visit'])
            ->where('visit', DatabaseRouteKey::PATTERN)->name('rme.visits.show');
        // DMS-RME-REVISION-PROGRAM-3 / R-12, R-13 — `handwriting` and
        // `handwritingPage` are constrained GLOBALLY by DatabaseRouteKey; a
        // per-route whereNumber() here would override that with `[0-9]+`
        // (rule 222 §1.4), so these routes carry no constraint of their own.
        Route::get('rme/handwritings/{handwriting}/image', [OversightClinicalRecordController::class, 'handwritingImage'])
            ->name('rme.handwritings.image');
        Route::get('rme/handwriting-pages/{handwritingPage}/image', [OversightClinicalRecordController::class, 'handwritingPageImage'])
            ->name('rme.handwriting-pages.image');

        // DMS-RME-REVISION-PROGRAM-3 / R-14, R-15 — `record` and `page` are
        // generic names, constrained per route. `{record}` is a bigint archive
        // key (DatabaseRouteKey::PATTERN); `{page}` is a 1-based page number
        // compared against an int4 column (DatabaseRouteKey::PAGE_NUMBER_PATTERN).
        Route::get('legacy-rme/{record}', [OversightLegacyArchiveController::class, 'rmeShow'])
            ->where('record', DatabaseRouteKey::PATTERN)->name('legacy.rme.show');
        Route::get('legacy-rme/{record}/pages/{page}', [OversightLegacyArchiveController::class, 'rmePage'])
            ->where(['record' => DatabaseRouteKey::PATTERN, 'page' => DatabaseRouteKey::PAGE_NUMBER_PATTERN])
            ->name('legacy.rme.pages.show');
        Route::get('legacy-odontogram/{record}', [OversightLegacyArchiveController::class, 'odontogramShow'])
            ->where('record', DatabaseRouteKey::PATTERN)->name('legacy.odontogram.show');
        Route::get('legacy-odontogram/{record}/pages/{page}', [OversightLegacyArchiveController::class, 'odontogramPage'])
            ->where(['record' => DatabaseRouteKey::PATTERN, 'page' => DatabaseRouteKey::PAGE_NUMBER_PATTERN])
            ->name('legacy.odontogram.pages.show');

        Route::middleware('permission:export_oversight_data')->group(function () {
            Route::get('rme/export', [OversightClinicalRecordController::class, 'export'])->name('rme.export');
            // O-1 (rule 243 §1.8) — the native prints refuse a Doctor who also holds
            // an oversight role or permission, before the lookup (one 403). The
            // prescription print stays open: a Doctor may print prescriptions.
            Route::get('rme/visits/{visit}/print', [OversightClinicalRecordController::class, 'print'])
                ->where('visit', DatabaseRouteKey::PATTERN)->middleware(['clinical-print.doctor-deny:oversight.visit.print', 'cache.headers:private;no_store;max_age=0'])->name('rme.visits.print');
            Route::get('rme/visits/{visit}/pdf', [OversightClinicalRecordController::class, 'pdf'])
                ->where('visit', DatabaseRouteKey::PATTERN)->middleware(['clinical-print.doctor-deny:oversight.visit.pdf', 'cache.headers:private;no_store;max_age=0'])->name('rme.visits.pdf');
            Route::get('rme/visits/{visit}/odontogram/print', [OversightClinicalRecordController::class, 'odontogramPrint'])
                ->where('visit', DatabaseRouteKey::PATTERN)->middleware(['clinical-print.doctor-deny:oversight.visit.odontogram-print', 'cache.headers:private;no_store;max_age=0'])->name('rme.visits.odontogram.print');
            Route::get('rme/visits/{visit}/prescription/print', [OversightClinicalRecordController::class, 'prescriptionPrint'])
                ->where('visit', DatabaseRouteKey::PATTERN)->middleware('cache.headers:private;no_store;max_age=0')->name('rme.visits.prescription.print');

            // Rule 243 §2.10 residual 2 — a Doctor who also holds an oversight role
            // is refused the archive downloads before the lookup (one 403).
            Route::get('legacy-rme/{record}/source', [OversightLegacyArchiveController::class, 'rmeSource'])
                ->where('record', DatabaseRouteKey::PATTERN)->middleware('clinical-print.doctor-deny:oversight.legacy-rme.source')->name('legacy.rme.source');
            Route::get('legacy-rme/{record}/print', [OversightLegacyArchiveController::class, 'rmePrint'])
                ->where('record', DatabaseRouteKey::PATTERN)->middleware(['clinical-print.doctor-deny:oversight.legacy-rme.print', 'cache.headers:private;no_store;max_age=0'])->name('legacy.rme.print');
            Route::get('legacy-rme/{record}/pdf', [OversightLegacyArchiveController::class, 'rmePdf'])
                ->where('record', DatabaseRouteKey::PATTERN)->middleware(['clinical-print.doctor-deny:oversight.legacy-rme.pdf', 'cache.headers:private;no_store;max_age=0'])->name('legacy.rme.pdf');
            Route::get('legacy-odontogram/{record}/source', [OversightLegacyArchiveController::class, 'odontogramSource'])
                ->where('record', DatabaseRouteKey::PATTERN)->middleware('clinical-print.doctor-deny:oversight.legacy-odontogram.source')->name('legacy.odontogram.source');
            Route::get('legacy-odontogram/{record}/print', [OversightLegacyArchiveController::class, 'odontogramPrint'])
                ->where('record', DatabaseRouteKey::PATTERN)->middleware(['clinical-print.doctor-deny:oversight.legacy-odontogram.print', 'cache.headers:private;no_store;max_age=0'])->name('legacy.odontogram.print');
        });
    });

    // FEATURE-RME-INVOICE-CORRECTION-RECEIPT-FOUNDATION-1 (rule 190) — BILLING
    // CORRECTION oversight: GET-only, read/print/PDF/CSV, no mutation.
    Route::middleware('permission:view_billing_correction_oversight')->prefix('billing-corrections')->name('billing-corrections.')->group(function () {
        Route::get('/', [OversightBillingCorrectionController::class, 'index'])->name('index');
        Route::get('patients', [OversightBillingCorrectionController::class, 'patients'])->name('patients');
        Route::get('{correction}', [OversightBillingCorrectionController::class, 'show'])
            ->whereNumber('correction')->name('show');
        // FEATURE-RME-POSTPAYMENT-INVOICE-CORRECTION-1 (PP-9) — obligations, read-only.
        Route::get('overpayment-obligations', [OversightOverpaymentObligationController::class, 'index'])->name('obligations.index');
        Route::get('overpayment-obligations/{obligation}', [OversightOverpaymentObligationController::class, 'show'])
            ->whereNumber('obligation')->name('obligations.show');
        // FEATURE-RME-BILLING-REFUND-REQUEST-APPROVAL-1 (RF-8/RF-8a) — refund requests, read-only.
        Route::get('refund-requests', [OversightRefundRequestController::class, 'index'])->name('refund-requests.index');
        Route::get('refund-requests/{refundRequest}', [OversightRefundRequestController::class, 'show'])
            ->whereNumber('refundRequest')->name('refund-requests.show');
        // FEATURE-RME-REFUND-SETTLEMENT-1 (RFS-6) — refund payouts and net received, read-only.
        Route::get('refund-settlements', [OversightRefundSettlementController::class, 'index'])->name('refund-settlements.index');
        // HARDENING-RME-RP0-CLOSURE-OWNER-DECISIONS-AND-PAID-TREATMENT-1 (rule 217 §9) — "Tanpa Biaya" closures, read-only.
        Route::get('zero-value-closures', [OversightZeroValueClosureController::class, 'index'])->name('zero-value-closures.index');
        Route::get('refund-settlements/{settlement}', [OversightRefundSettlementController::class, 'show'])
            ->whereNumber('settlement')->name('refund-settlements.show');
        Route::middleware('permission:export_oversight_data')->group(function () {
            Route::get('export', [OversightBillingCorrectionController::class, 'export'])->name('export');
            Route::get('print', [OversightBillingCorrectionController::class, 'print'])->name('print');
            Route::get('{correction}/print', [OversightBillingCorrectionController::class, 'showPrint'])
                ->whereNumber('correction')->name('show.print');
            Route::get('{correction}/pdf', [OversightBillingCorrectionController::class, 'showPdf'])
                ->whereNumber('correction')->name('show.pdf');
        });
    });

    Route::middleware('permission:view_operational_monitoring')->prefix('monitoring')->name('monitoring.')->group(function () {
        Route::get('rooms', [OversightMonitoringController::class, 'rooms'])->name('rooms');
        Route::get('room-patients', [OversightMonitoringController::class, 'roomPatients'])->name('room-patients');
        Route::get('room-treatments', [OversightMonitoringController::class, 'roomTreatments'])->name('room-treatments');
        Route::get('queue', [OversightMonitoringController::class, 'queue'])->name('queue');
        Route::get('queue/branches', [OversightMonitoringController::class, 'queueByBranch'])->name('queue.branches');

        Route::middleware('permission:export_oversight_data')->group(function () {
            Route::get('room-patients/export', [OversightMonitoringController::class, 'roomPatientsExport'])->name('room-patients.export');
            Route::get('room-patients/print', [OversightMonitoringController::class, 'roomPatientsPrint'])->name('room-patients.print');
            Route::get('room-treatments/export', [OversightMonitoringController::class, 'roomTreatmentsExport'])->name('room-treatments.export');
            Route::get('room-treatments/print', [OversightMonitoringController::class, 'roomTreatmentsPrint'])->name('room-treatments.print');
            Route::get('queue/export', [OversightMonitoringController::class, 'queueExport'])->name('queue.export');
            Route::get('queue/print', [OversightMonitoringController::class, 'queuePrint'])->name('queue.print');
        });
    });
});

require __DIR__.'/auth.php';
