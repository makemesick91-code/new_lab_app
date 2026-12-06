<?php

namespace App\Providers;

use App\Models\User;
use App\Modules\AccessControl\Interfaces\PermissionRepositoryInterface;
use App\Modules\AccessControl\Interfaces\RoleRepositoryInterface;
use App\Modules\AccessControl\Policies\RolePolicy;
use App\Modules\AccessControl\Repositories\PermissionRepository;
use App\Modules\AccessControl\Repositories\RoleRepository;
use App\Modules\Branch\Interfaces\BranchRepositoryInterface;
use App\Modules\Branch\Models\Branch;
use App\Modules\Branch\Policies\BranchPolicy;
use App\Modules\Branch\Repositories\BranchRepository;
use App\Modules\Clinic\Interfaces\ClinicRepositoryInterface;
use App\Modules\Clinic\Models\Clinic;
use App\Modules\Clinic\Policies\ClinicPolicy;
use App\Modules\Clinic\Repositories\ClinicRepository;
use App\Modules\ClinicalPhoto\Interfaces\RmeClinicalPhotoRepositoryInterface;
use App\Modules\ClinicalPhoto\Models\RmeClinicalPhoto;
use App\Modules\ClinicalPhoto\Policies\RmeClinicalPhotoPolicy;
use App\Modules\ClinicalPhoto\Repositories\RmeClinicalPhotoRepository;
use App\Modules\ClinicOversight\Interfaces\OversightBillingCorrectionRepositoryInterface;
use App\Modules\ClinicOversight\Interfaces\OversightClinicalRecordRepositoryInterface;
use App\Modules\ClinicOversight\Interfaces\OversightKpiRepositoryInterface;
use App\Modules\ClinicOversight\Interfaces\OversightMonitoringRepositoryInterface;
use App\Modules\ClinicOversight\Interfaces\OversightZeroValueClosureRepositoryInterface;
use App\Modules\ClinicOversight\Policies\ClinicOversightPolicy;
use App\Modules\ClinicOversight\Repositories\OversightBillingCorrectionRepository;
use App\Modules\ClinicOversight\Repositories\OversightClinicalRecordRepository;
use App\Modules\ClinicOversight\Repositories\OversightKpiRepository;
use App\Modules\ClinicOversight\Repositories\OversightMonitoringRepository;
use App\Modules\ClinicOversight\Repositories\OversightZeroValueClosureRepository;
use App\Modules\ClinicRoom\Interfaces\ClinicRoomRepositoryInterface;
use App\Modules\ClinicRoom\Models\ClinicRoom;
use App\Modules\ClinicRoom\Policies\ClinicRoomPolicy;
use App\Modules\ClinicRoom\Repositories\ClinicRoomRepository;
use App\Modules\ClinicVisit\Interfaces\ClinicVisitRepositoryInterface;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\ClinicVisit\Policies\ClinicVisitPolicy;
use App\Modules\ClinicVisit\Repositories\ClinicVisitRepository;
use App\Modules\Consent\Interfaces\RegistrationConsentServiceInterface;
use App\Modules\Consent\Interfaces\RmeRegistrationConsentRepositoryInterface;
use App\Modules\Consent\Interfaces\RmeVisitConsentRepositoryInterface;
use App\Modules\Consent\Models\RmeRegistrationConsent;
use App\Modules\Consent\Models\RmeVisitConsent;
use App\Modules\Consent\Policies\RmeRegistrationConsentPolicy;
use App\Modules\Consent\Policies\RmeVisitConsentPolicy;
use App\Modules\Consent\Repositories\RmeRegistrationConsentRepository;
use App\Modules\Consent\Repositories\RmeVisitConsentRepository;
use App\Modules\Consent\Services\RmeRegistrationConsentService;
use App\Modules\Delivery\Interfaces\DeliveryRepositoryInterface;
use App\Modules\Delivery\Models\Delivery;
use App\Modules\Delivery\Policies\DeliveryPolicy;
use App\Modules\Delivery\Repositories\DeliveryRepository;
use App\Modules\Doctor\Interfaces\DoctorRepositoryInterface;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\Doctor\Policies\DoctorPolicy;
use App\Modules\Doctor\Repositories\DoctorRepository;
use App\Modules\DoctorAccess\Interfaces\DoctorBranchCoverRepositoryInterface;
use App\Modules\DoctorAccess\Interfaces\DoctorBranchLockRepositoryInterface;
use App\Modules\DoctorAccess\Interfaces\DoctorBranchLockRequestRepositoryInterface;
use App\Modules\DoctorAccess\Interfaces\DoctorBreakGlassGrantRepositoryInterface;
use App\Modules\DoctorAccess\Interfaces\DoctorEstateResilienceRepositoryInterface;
use App\Modules\DoctorAccess\Interfaces\DoctorFleetReadinessRepositoryInterface;
use App\Modules\DoctorAccess\Interfaces\DoctorSessionLeaseRepositoryInterface;
use App\Modules\DoctorAccess\Models\DoctorBranchCover;
use App\Modules\DoctorAccess\Models\DoctorBranchLockRequest;
use App\Modules\DoctorAccess\Policies\DoctorBranchCoverPolicy;
use App\Modules\DoctorAccess\Policies\DoctorBranchLockRequestPolicy;
use App\Modules\DoctorAccess\Repositories\DoctorBranchCoverRepository;
use App\Modules\DoctorAccess\Repositories\DoctorBranchLockRepository;
use App\Modules\DoctorAccess\Repositories\DoctorBranchLockRequestRepository;
use App\Modules\DoctorAccess\Repositories\DoctorBreakGlassGrantRepository;
use App\Modules\DoctorAccess\Repositories\DoctorEstateResilienceRepository;
use App\Modules\DoctorAccess\Repositories\DoctorFleetReadinessRepository;
use App\Modules\DoctorAccess\Repositories\DoctorSessionLeaseRepository;
use App\Modules\DoctorDevice\Interfaces\DoctorDeviceAuthorizationRepositoryInterface;
use App\Modules\DoctorDevice\Interfaces\DoctorDeviceRepositoryInterface;
use App\Modules\DoctorDevice\Interfaces\DoctorDeviceRolloutReadinessRepositoryInterface;
use App\Modules\DoctorDevice\Interfaces\DoctorDeviceWebAuthnCredentialRepositoryInterface;
use App\Modules\DoctorDevice\Interfaces\DoctorWebAuthnLiveProofRepositoryInterface;
use App\Modules\DoctorDevice\Models\DoctorDevice;
use App\Modules\DoctorDevice\Models\DoctorDeviceAuthorization;
use App\Modules\DoctorDevice\Policies\DoctorDeviceAuthorizationPolicy;
use App\Modules\DoctorDevice\Policies\DoctorDevicePolicy;
use App\Modules\DoctorDevice\Repositories\DoctorDeviceAuthorizationRepository;
use App\Modules\DoctorDevice\Repositories\DoctorDeviceRepository;
use App\Modules\DoctorDevice\Repositories\DoctorDeviceRolloutReadinessRepository;
use App\Modules\DoctorDevice\Repositories\DoctorDeviceWebAuthnCredentialRepository;
use App\Modules\DoctorDevice\Repositories\DoctorWebAuthnLiveProofRepository;
use App\Modules\Inventory\Interfaces\GoodsReceiptRepositoryInterface;
use App\Modules\Inventory\Interfaces\InventoryActivityLogRepositoryInterface;
use App\Modules\Inventory\Interfaces\InventoryAnalyticsRepositoryInterface;
use App\Modules\Inventory\Interfaces\InventoryBatchActionLogRepositoryInterface;
use App\Modules\Inventory\Interfaces\InventoryBatchDisposalRequestRepositoryInterface;
use App\Modules\Inventory\Interfaces\InventoryBatchRepositoryInterface;
use App\Modules\Inventory\Interfaces\InventoryLocationRepositoryInterface;
use App\Modules\Inventory\Interfaces\InventoryMovementRepositoryInterface;
use App\Modules\Inventory\Interfaces\LocationProductMinimumRepositoryInterface;
use App\Modules\Inventory\Interfaces\ProductCategoryRepositoryInterface;
use App\Modules\Inventory\Interfaces\ProductRepositoryInterface;
use App\Modules\Inventory\Interfaces\ProductUnitRepositoryInterface;
use App\Modules\Inventory\Interfaces\PurchaseOrderRepositoryInterface;
use App\Modules\Inventory\Interfaces\PurchaseRequestRepositoryInterface;
use App\Modules\Inventory\Interfaces\StockOpnameRepositoryInterface;
use App\Modules\Inventory\Interfaces\StockTransferRepositoryInterface;
use App\Modules\Inventory\Interfaces\SupplierRepositoryInterface;
use App\Modules\Inventory\Models\GoodsReceipt;
use App\Modules\Inventory\Models\InventoryActivityLog;
use App\Modules\Inventory\Models\InventoryBatch;
use App\Modules\Inventory\Models\InventoryBatchDisposalRequest;
use App\Modules\Inventory\Models\InventoryLocation;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Models\LocationProductMinimum;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\ProductCategory;
use App\Modules\Inventory\Models\ProductUnit;
use App\Modules\Inventory\Models\PurchaseOrder;
use App\Modules\Inventory\Models\PurchaseRequest;
use App\Modules\Inventory\Models\StockOpname;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Inventory\Models\Supplier;
use App\Modules\Inventory\Policies\GoodsReceiptPolicy;
use App\Modules\Inventory\Policies\InventoryActivityLogPolicy;
use App\Modules\Inventory\Policies\InventoryBatchDisposalRequestPolicy;
use App\Modules\Inventory\Policies\InventoryBatchPolicy;
use App\Modules\Inventory\Policies\InventoryLocationPolicy;
use App\Modules\Inventory\Policies\InventoryMovementPolicy;
use App\Modules\Inventory\Policies\LocationProductMinimumPolicy;
use App\Modules\Inventory\Policies\ProductCategoryPolicy;
use App\Modules\Inventory\Policies\ProductPolicy;
use App\Modules\Inventory\Policies\ProductUnitPolicy;
use App\Modules\Inventory\Policies\PurchaseOrderPolicy;
use App\Modules\Inventory\Policies\PurchaseRequestPolicy;
use App\Modules\Inventory\Policies\StockOpnamePolicy;
use App\Modules\Inventory\Policies\StockTransferPolicy;
use App\Modules\Inventory\Policies\SupplierPolicy;
use App\Modules\Inventory\Repositories\GoodsReceiptRepository;
use App\Modules\Inventory\Repositories\InventoryActivityLogRepository;
use App\Modules\Inventory\Repositories\InventoryAnalyticsRepository;
use App\Modules\Inventory\Repositories\InventoryBatchActionLogRepository;
use App\Modules\Inventory\Repositories\InventoryBatchDisposalRequestRepository;
use App\Modules\Inventory\Repositories\InventoryBatchRepository;
use App\Modules\Inventory\Repositories\InventoryLocationRepository;
use App\Modules\Inventory\Repositories\InventoryMovementRepository;
use App\Modules\Inventory\Repositories\InventorySummaryAnalyticsRepository;
use App\Modules\Inventory\Repositories\LocationProductMinimumRepository;
use App\Modules\Inventory\Repositories\ProductCategoryRepository;
use App\Modules\Inventory\Repositories\ProductRepository;
use App\Modules\Inventory\Repositories\ProductUnitRepository;
use App\Modules\Inventory\Repositories\PurchaseOrderRepository;
use App\Modules\Inventory\Repositories\PurchaseRequestRepository;
use App\Modules\Inventory\Repositories\StockOpnameRepository;
use App\Modules\Inventory\Repositories\StockTransferRepository;
use App\Modules\Inventory\Repositories\SupplierRepository;
use App\Modules\Invoice\Interfaces\InvoiceRepositoryInterface;
use App\Modules\Invoice\Interfaces\PaymentRepositoryInterface;
use App\Modules\Invoice\Models\Invoice;
use App\Modules\Invoice\Models\Payment;
use App\Modules\Invoice\Policies\InvoicePolicy;
use App\Modules\Invoice\Policies\PaymentPolicy;
use App\Modules\Invoice\Repositories\InvoiceRepository;
use App\Modules\Invoice\Repositories\PaymentRepository;
use App\Modules\LabCapacity\Interfaces\LabTechnicianCapacityRepositoryInterface;
use App\Modules\LabCapacity\Repositories\LabTechnicianCapacityRepository;
use App\Modules\LabOrder\Interfaces\AttachmentRepositoryInterface;
use App\Modules\LabOrder\Interfaces\AuditLogRepositoryInterface;
use App\Modules\LabOrder\Interfaces\LabOperationalAnalyticsRepositoryInterface;
use App\Modules\LabOrder\Interfaces\LabOrderRepositoryInterface;
use App\Modules\LabOrder\Interfaces\LabPickupTaskRepositoryInterface;
use App\Modules\LabOrder\Interfaces\StatusLogRepositoryInterface;
use App\Modules\LabOrder\Models\Attachment;
use App\Modules\LabOrder\Models\LabCaseCandidate;
use App\Modules\LabOrder\Models\LabDeliveryTask;
use App\Modules\LabOrder\Models\LabOrder;
use App\Modules\LabOrder\Models\LabPickupTask;
use App\Modules\LabOrder\Models\LabWorkflowEvidence;
use App\Modules\LabOrder\Policies\AttachmentPolicy;
use App\Modules\LabOrder\Policies\LabCaseCandidatePolicy;
use App\Modules\LabOrder\Policies\LabDeliveryTaskPolicy;
use App\Modules\LabOrder\Policies\LabOrderPolicy;
use App\Modules\LabOrder\Policies\LabPickupTaskPolicy;
use App\Modules\LabOrder\Policies\LabWorkflowEvidencePolicy;
use App\Modules\LabOrder\Repositories\AttachmentRepository;
use App\Modules\LabOrder\Repositories\AuditLogRepository;
use App\Modules\LabOrder\Repositories\LabOperationalAnalyticsRepository;
use App\Modules\LabOrder\Repositories\LabOrderRepository;
use App\Modules\LabOrder\Repositories\LabPickupTaskRepository;
use App\Modules\LabOrder\Repositories\StatusLogRepository;
use App\Modules\LabService\Interfaces\LabServiceRepositoryInterface;
use App\Modules\LabService\Models\LabService;
use App\Modules\LabService\Policies\LabServicePolicy;
use App\Modules\LabService\Repositories\LabServiceRepository;
use App\Modules\LegacyImport\Completeness\Interfaces\LegacyPatientArchiveCompletenessRepositoryInterface;
use App\Modules\LegacyImport\Completeness\Repositories\LegacyPatientArchiveCompletenessRepository;
use App\Modules\LegacyImport\Interfaces\LegacyImportDailyQuotaRepositoryInterface;
use App\Modules\LegacyImport\MassUpload\Models\LegacyMassUploadBatch;
use App\Modules\LegacyImport\MassUpload\Policies\LegacyMassUploadBatchPolicy;
use App\Modules\LegacyImport\Repositories\LegacyImportDailyQuotaRepository;
use App\Modules\LegacyOdontogram\Interfaces\LegacyOdontogramImportRepositoryInterface;
use App\Modules\LegacyOdontogram\Interfaces\LegacyOdontogramNativeReferenceRepositoryInterface;
use App\Modules\LegacyOdontogram\Interfaces\LegacyOdontogramPatientRepositoryInterface;
use App\Modules\LegacyOdontogram\Interfaces\LegacyOdontogramRecordRepositoryInterface;
use App\Modules\LegacyOdontogram\Models\LegacyOdontogramImport;
use App\Modules\LegacyOdontogram\Models\LegacyOdontogramRecord;
use App\Modules\LegacyOdontogram\Policies\LegacyOdontogramImportPolicy;
use App\Modules\LegacyOdontogram\Policies\LegacyOdontogramRecordPolicy;
use App\Modules\LegacyOdontogram\Repositories\LegacyOdontogramImportRepository;
use App\Modules\LegacyOdontogram\Repositories\LegacyOdontogramNativeReferenceRepository;
use App\Modules\LegacyOdontogram\Repositories\LegacyOdontogramPatientRepository;
use App\Modules\LegacyOdontogram\Repositories\LegacyOdontogramRecordRepository;
use App\Modules\LegacyOdontogram\Services\LegacyOdontogramAuditService;
use App\Modules\LegacyRme\Interfaces\LegacyRmeImportRepositoryInterface;
use App\Modules\LegacyRme\Interfaces\LegacyRmeMalwareScannerInterface;
use App\Modules\LegacyRme\Interfaces\LegacyRmePdfInspectorInterface;
use App\Modules\LegacyRme\Interfaces\LegacyRmePdfRasterizerInterface;
use App\Modules\LegacyRme\Interfaces\LegacyRmeRecordRepositoryInterface;
use App\Modules\LegacyRme\Models\LegacyRmeImport;
use App\Modules\LegacyRme\Models\LegacyRmeMigrationWave;
use App\Modules\LegacyRme\Models\LegacyRmeRecord;
use App\Modules\LegacyRme\Policies\LegacyRmeImportPolicy;
use App\Modules\LegacyRme\Policies\LegacyRmeMigrationWavePolicy;
use App\Modules\LegacyRme\Policies\LegacyRmeRecordPolicy;
use App\Modules\LegacyRme\Repositories\LegacyRmeImportRepository;
use App\Modules\LegacyRme\Repositories\LegacyRmeRecordRepository;
use App\Modules\LegacyRme\Services\LegacyRmeAuditService;
use App\Modules\LegacyRme\Services\Pdf\ConfiguredLegacyRmeMalwareScanner;
use App\Modules\LegacyRme\Services\Pdf\PopplerLegacyRmePdfInspector;
use App\Modules\LegacyRme\Services\Pdf\PopplerLegacyRmePdfRasterizer;
use App\Modules\MedicalRecord\Interfaces\ClinicalDiagnosisRepositoryInterface;
use App\Modules\MedicalRecord\Interfaces\MedicalRecordHandwritingRepositoryInterface;
use App\Modules\MedicalRecord\Interfaces\MedicalRecordRepositoryInterface;
use App\Modules\MedicalRecord\Interfaces\UnifiedMedicalRecordIndexRepositoryInterface;
use App\Modules\MedicalRecord\Models\MedicalRecord;
use App\Modules\MedicalRecord\Policies\MedicalRecordPolicy;
use App\Modules\MedicalRecord\Repositories\ClinicalDiagnosisRepository;
use App\Modules\MedicalRecord\Repositories\MedicalRecordHandwritingRepository;
use App\Modules\MedicalRecord\Repositories\MedicalRecordRepository;
use App\Modules\MedicalRecord\Repositories\UnifiedMedicalRecordIndexRepository;
use App\Modules\Odontogram\Interfaces\OdontogramRepositoryInterface;
use App\Modules\Odontogram\Models\Odontogram;
use App\Modules\Odontogram\Policies\OdontogramPolicy;
use App\Modules\Odontogram\Repositories\OdontogramRepository;
use App\Modules\Patient\Interfaces\PatientDocumentProvenanceRepositoryInterface;
use App\Modules\Patient\Interfaces\PatientRepositoryInterface;
use App\Modules\Patient\Interfaces\PatientRmPaperCardRegistrationRepositoryInterface;
use App\Modules\Patient\Interfaces\PatientRmSequenceRepositoryInterface;
use App\Modules\Patient\Models\Patient;
use App\Modules\Patient\Models\PatientDocument;
use App\Modules\Patient\Policies\PatientDocumentPolicy;
use App\Modules\Patient\Policies\PatientPolicy;
use App\Modules\Patient\Repositories\PatientDocumentProvenanceRepository;
use App\Modules\Patient\Repositories\PatientRepository;
use App\Modules\Patient\Repositories\PatientRmPaperCardRegistrationRepository;
use App\Modules\Patient\Repositories\PatientRmSequenceRepository;
use App\Modules\PatientMerge\Interfaces\PatientDuplicateCandidateRepositoryInterface;
use App\Modules\PatientMerge\Interfaces\PatientMergeCaseRepositoryInterface;
use App\Modules\PatientMerge\Interfaces\PatientMergeOwnershipRepositoryInterface;
use App\Modules\PatientMerge\Interfaces\PatientRmAliasRepositoryInterface;
use App\Modules\PatientMerge\Models\PatientMergeCase;
use App\Modules\PatientMerge\Policies\PatientMergeCasePolicy;
use App\Modules\PatientMerge\Repositories\PatientDuplicateCandidateRepository;
use App\Modules\PatientMerge\Repositories\PatientMergeCaseRepository;
use App\Modules\PatientMerge\Repositories\PatientMergeOwnershipRepository;
use App\Modules\PatientMerge\Repositories\PatientRmAliasRepository;
use App\Modules\PaymentMethod\Interfaces\PaymentMethodRepositoryInterface;
use App\Modules\PaymentMethod\Models\PaymentMethod;
use App\Modules\PaymentMethod\Policies\PaymentMethodPolicy;
use App\Modules\PaymentMethod\Repositories\PaymentMethodRepository;
use App\Modules\PerformedTreatment\Interfaces\RmePerformedTreatmentRepositoryInterface;
use App\Modules\PerformedTreatment\Repositories\RmePerformedTreatmentRepository;
use App\Modules\Prescription\Interfaces\RmePrescriptionRepositoryInterface;
use App\Modules\Prescription\Models\RmePrescription;
use App\Modules\Prescription\Policies\RmePrescriptionPolicy;
use App\Modules\Prescription\Repositories\RmePrescriptionRepository;
use App\Modules\Production\Interfaces\AssignmentRepositoryInterface;
use App\Modules\Production\Interfaces\ProductionStepRepositoryInterface;
use App\Modules\Production\Interfaces\WorkLogRepositoryInterface;
use App\Modules\Production\Policies\AssignmentPolicy;
use App\Modules\Production\Policies\ProductionPolicy;
use App\Modules\Production\Policies\ProductionStepPolicy;
use App\Modules\Production\Policies\WorkLogPolicy;
use App\Modules\Production\Repositories\AssignmentRepository;
use App\Modules\Production\Repositories\ProductionStepRepository;
use App\Modules\Production\Repositories\WorkLogRepository;
use App\Modules\QualityControl\Interfaces\ChecklistRepositoryInterface;
use App\Modules\QualityControl\Interfaces\QualityControlRepositoryInterface;
use App\Modules\QualityControl\Interfaces\RemakeRequestRepositoryInterface;
use App\Modules\QualityControl\Models\QualityControl;
use App\Modules\QualityControl\Policies\ChecklistPolicy;
use App\Modules\QualityControl\Policies\QualityControlPolicy;
use App\Modules\QualityControl\Policies\RemakePolicy;
use App\Modules\QualityControl\Repositories\ChecklistRepository;
use App\Modules\QualityControl\Repositories\QualityControlRepository;
use App\Modules\QualityControl\Repositories\RemakeRequestRepository;
use App\Modules\Reporting\Interfaces\ReportingRepositoryInterface;
use App\Modules\Reporting\Policies\ReportingPolicy;
use App\Modules\Reporting\Repositories\ReportingRepository;
use App\Modules\RmeAmendment\Interfaces\RmeAmendmentRepositoryInterface;
use App\Modules\RmeAmendment\Interfaces\RmeRecordVersionRepositoryInterface;
use App\Modules\RmeAmendment\Models\RmeAmendment;
use App\Modules\RmeAmendment\Policies\RmeAmendmentPolicy;
use App\Modules\RmeAmendment\Repositories\RmeAmendmentRepository;
use App\Modules\RmeAmendment\Repositories\RmeRecordVersionRepository;
use App\Modules\RmeInvoice\Interfaces\RmeBillingDisputeRepositoryInterface;
use App\Modules\RmeInvoice\Interfaces\RmeBillingDisputeReviewerRepositoryInterface;
use App\Modules\RmeInvoice\Interfaces\RmeInvoiceCorrectionRepositoryInterface;
use App\Modules\RmeInvoice\Interfaces\RmeInvoiceRepositoryInterface;
use App\Modules\RmeInvoice\Interfaces\RmeOverpaymentObligationRepositoryInterface;
use App\Modules\RmeInvoice\Interfaces\RmeOwnerApprovalReferenceRepositoryInterface;
use App\Modules\RmeInvoice\Interfaces\RmePaymentRepositoryInterface;
use App\Modules\RmeInvoice\Interfaces\RmePaymentSubmissionRepositoryInterface;
use App\Modules\RmeInvoice\Interfaces\RmeReceiptSnapshotRepositoryInterface;
use App\Modules\RmeInvoice\Interfaces\RmeRefundRequestRepositoryInterface;
use App\Modules\RmeInvoice\Interfaces\RmeRefundSettlementRepositoryInterface;
use App\Modules\RmeInvoice\Models\RmeBillingDispute;
use App\Modules\RmeInvoice\Models\RmeInvoice;
use App\Modules\RmeInvoice\Models\RmeInvoiceCorrection;
use App\Modules\RmeInvoice\Models\RmeInvoiceDocumentVersion;
use App\Modules\RmeInvoice\Models\RmeRefundRequest;
use App\Modules\RmeInvoice\Models\RmeRefundSettlement;
use App\Modules\RmeInvoice\Policies\RmeBillingDisputePolicy;
use App\Modules\RmeInvoice\Policies\RmeInvoiceCorrectionPolicy;
use App\Modules\RmeInvoice\Policies\RmeInvoicePolicy;
use App\Modules\RmeInvoice\Policies\RmeRefundRequestPolicy;
use App\Modules\RmeInvoice\Policies\RmeRefundSettlementPolicy;
use App\Modules\RmeInvoice\Repositories\RmeBillingDisputeRepository;
use App\Modules\RmeInvoice\Repositories\RmeBillingDisputeReviewerRepository;
use App\Modules\RmeInvoice\Repositories\RmeInvoiceCorrectionRepository;
use App\Modules\RmeInvoice\Repositories\RmeInvoiceRepository;
use App\Modules\RmeInvoice\Repositories\RmeOverpaymentObligationRepository;
use App\Modules\RmeInvoice\Repositories\RmeOwnerApprovalReferenceRepository;
use App\Modules\RmeInvoice\Repositories\RmePaymentRepository;
use App\Modules\RmeInvoice\Repositories\RmePaymentSubmissionRepository;
use App\Modules\RmeInvoice\Repositories\RmeReceiptSnapshotRepository;
use App\Modules\RmeInvoice\Repositories\RmeRefundRequestRepository;
use App\Modules\RmeInvoice\Repositories\RmeRefundSettlementRepository;
use App\Modules\RmeOnlineContext\Interfaces\BranchChangeRequestRepositoryInterface;
use App\Modules\RmeOnlineContext\Interfaces\DailyBranchContextRepositoryInterface;
use App\Modules\RmeOnlineContext\Interfaces\UserOnlineContextRepositoryInterface;
use App\Modules\RmeOnlineContext\Models\BranchChangeRequest;
use App\Modules\RmeOnlineContext\Policies\BranchChangeRequestPolicy;
use App\Modules\RmeOnlineContext\Repositories\BranchChangeRequestRepository;
use App\Modules\RmeOnlineContext\Repositories\DailyBranchContextRepository;
use App\Modules\RmeOnlineContext\Repositories\UserOnlineContextRepository;
use App\Modules\Tariff\Interfaces\TariffRepositoryInterface;
use App\Modules\Tariff\Models\Tariff;
use App\Modules\Tariff\Policies\TariffPolicy;
use App\Modules\Tariff\Repositories\TariffRepository;
use App\Modules\Technician\Interfaces\TechnicianRepositoryInterface;
use App\Modules\Technician\Models\Technician;
use App\Modules\Technician\Policies\TechnicianPolicy;
use App\Modules\Technician\Repositories\TechnicianRepository;
use App\Modules\Treatment\Interfaces\TreatmentRepositoryInterface;
use App\Modules\Treatment\Models\Treatment;
use App\Modules\Treatment\Policies\TreatmentPolicy;
use App\Modules\Treatment\Repositories\TreatmentRepository;
use App\Modules\TreatmentCategory\Interfaces\TreatmentCategoryRepositoryInterface;
use App\Modules\TreatmentCategory\Models\TreatmentCategory;
use App\Modules\TreatmentCategory\Policies\TreatmentCategoryPolicy;
use App\Modules\TreatmentCategory\Repositories\TreatmentCategoryRepository;
use App\Modules\User\Interfaces\UserRepositoryInterface;
use App\Modules\User\Policies\UserPolicy;
use App\Modules\User\Repositories\UserRepository;
use App\Modules\WaReminderTemplate\Interfaces\WaReminderTemplateRepositoryInterface;
use App\Modules\WaReminderTemplate\Models\WaReminderTemplate;
use App\Modules\WaReminderTemplate\Policies\WaReminderTemplatePolicy;
use App\Modules\WaReminderTemplate\Repositories\WaReminderTemplateRepository;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Spatie\Permission\Models\Role;

/**
 * Wires the modular monolith together:
 *  - binds repository interfaces to concrete implementations (ADR-004),
 *  - registers module policies,
 *  - grants Super Admin an implicit bypass for every ability.
 */
class RepositoryServiceProvider extends ServiceProvider
{
    /**
     * @var array<class-string, class-string>
     */
    private array $repositories = [
        UserRepositoryInterface::class => UserRepository::class,
        RoleRepositoryInterface::class => RoleRepository::class,
        PermissionRepositoryInterface::class => PermissionRepository::class,
        ClinicRepositoryInterface::class => ClinicRepository::class,
        // Sprint 19 — Clinic Master Data
        ClinicRoomRepositoryInterface::class => ClinicRoomRepository::class,
        DoctorDeviceRepositoryInterface::class => DoctorDeviceRepository::class,
        DoctorDeviceAuthorizationRepositoryInterface::class => DoctorDeviceAuthorizationRepository::class,
        // REVISION-DOCTOR-PWA-WEBAUTHN-ONLY-ACCESS-1 Stage 2 — break-glass
        DoctorBreakGlassGrantRepositoryInterface::class => DoctorBreakGlassGrantRepository::class,
        DoctorDeviceWebAuthnCredentialRepositoryInterface::class => DoctorDeviceWebAuthnCredentialRepository::class,
        DoctorWebAuthnLiveProofRepositoryInterface::class => DoctorWebAuthnLiveProofRepository::class,
        DoctorDeviceRolloutReadinessRepositoryInterface::class => DoctorDeviceRolloutReadinessRepository::class,
        // Sprint 20 — RME: Clinic Visit Queue
        ClinicVisitRepositoryInterface::class => ClinicVisitRepository::class,
        TreatmentCategoryRepositoryInterface::class => TreatmentCategoryRepository::class,
        TreatmentRepositoryInterface::class => TreatmentRepository::class,
        TariffRepositoryInterface::class => TariffRepository::class,
        PaymentMethodRepositoryInterface::class => PaymentMethodRepository::class,
        WaReminderTemplateRepositoryInterface::class => WaReminderTemplateRepository::class,
        DoctorRepositoryInterface::class => DoctorRepository::class,
        // DOCTOR-ACCESS-SINGLE-SESSION-BRANCH-LOCK-1 — home lock, approved
        // temporary cover, and the one-active-session lease. Bound here and
        // nowhere else: this array is PRIVATE and is applied by the loop below,
        // and there is no AuthServiceProvider in this codebase, so a
        // stock-Laravel copy onto another class would register nothing.
        DoctorBranchLockRepositoryInterface::class => DoctorBranchLockRepository::class,
        DoctorFleetReadinessRepositoryInterface::class => DoctorFleetReadinessRepository::class,
        DoctorEstateResilienceRepositoryInterface::class => DoctorEstateResilienceRepository::class,
        DoctorBranchLockRequestRepositoryInterface::class => DoctorBranchLockRequestRepository::class,
        DoctorBranchCoverRepositoryInterface::class => DoctorBranchCoverRepository::class,
        DoctorSessionLeaseRepositoryInterface::class => DoctorSessionLeaseRepository::class,
        PatientRepositoryInterface::class => PatientRepository::class,
        // DMS-RME-COMPREHENSIVE-CLOSURE-1 / memo M4.1 (rule 244) — automatic Nomor RM counters
        PatientRmSequenceRepositoryInterface::class => PatientRmSequenceRepository::class,
        // Rule 244 §4.3 (PR-3b) — the paper-card reason (append and read only).
        PatientRmPaperCardRegistrationRepositoryInterface::class => PatientRmPaperCardRegistrationRepository::class,
        // SECURITY-PATIENT-KTP-ARCHIVE-BRANCH-ISOLATION-1 — capture-branch backfill
        PatientDocumentProvenanceRepositoryInterface::class => PatientDocumentProvenanceRepository::class,
        // FEATURE-PATIENT-DUPLICATE-RESOLUTION-MERGE-1
        PatientMergeCaseRepositoryInterface::class => PatientMergeCaseRepository::class,
        PatientRmAliasRepositoryInterface::class => PatientRmAliasRepository::class,
        PatientMergeOwnershipRepositoryInterface::class => PatientMergeOwnershipRepository::class,
        PatientDuplicateCandidateRepositoryInterface::class => PatientDuplicateCandidateRepository::class,
        LabServiceRepositoryInterface::class => LabServiceRepository::class,
        TechnicianRepositoryInterface::class => TechnicianRepository::class,
        LabOrderRepositoryInterface::class => LabOrderRepository::class,
        LabOperationalAnalyticsRepositoryInterface::class => LabOperationalAnalyticsRepository::class,
        LabTechnicianCapacityRepositoryInterface::class => LabTechnicianCapacityRepository::class,
        LabPickupTaskRepositoryInterface::class => LabPickupTaskRepository::class,
        AttachmentRepositoryInterface::class => AttachmentRepository::class,
        AuditLogRepositoryInterface::class => AuditLogRepository::class,
        // FEATURE-DAILY-BRANCH-CONTEXT-LOCK-1 — the durable daily working-branch
        // authority and its Super Admin approval trail.
        DailyBranchContextRepositoryInterface::class => DailyBranchContextRepository::class,
        BranchChangeRequestRepositoryInterface::class => BranchChangeRequestRepository::class,
        StatusLogRepositoryInterface::class => StatusLogRepository::class,
        AssignmentRepositoryInterface::class => AssignmentRepository::class,
        WorkLogRepositoryInterface::class => WorkLogRepository::class,
        ProductionStepRepositoryInterface::class => ProductionStepRepository::class,
        QualityControlRepositoryInterface::class => QualityControlRepository::class,
        ChecklistRepositoryInterface::class => ChecklistRepository::class,
        RemakeRequestRepositoryInterface::class => RemakeRequestRepository::class,
        DeliveryRepositoryInterface::class => DeliveryRepository::class,
        InvoiceRepositoryInterface::class => InvoiceRepository::class,
        PaymentRepositoryInterface::class => PaymentRepository::class,
        ReportingRepositoryInterface::class => ReportingRepository::class,
        // Sprint 9 — Multi Branch Foundation
        BranchRepositoryInterface::class => BranchRepository::class,
        // Sprint 12 - Inventory Core
        InventoryBatchActionLogRepositoryInterface::class => InventoryBatchActionLogRepository::class,
        InventoryBatchDisposalRequestRepositoryInterface::class => InventoryBatchDisposalRequestRepository::class,
        InventoryBatchRepositoryInterface::class => InventoryBatchRepository::class,
        InventoryLocationRepositoryInterface::class => InventoryLocationRepository::class,
        ProductCategoryRepositoryInterface::class => ProductCategoryRepository::class,
        ProductUnitRepositoryInterface::class => ProductUnitRepository::class,
        ProductRepositoryInterface::class => ProductRepository::class,
        SupplierRepositoryInterface::class => SupplierRepository::class,
        InventoryMovementRepositoryInterface::class => InventoryMovementRepository::class,
        // Sprint 13 - Stock Opname
        StockOpnameRepositoryInterface::class => StockOpnameRepository::class,
        // Sprint 14 - Stock Transfer
        StockTransferRepositoryInterface::class => StockTransferRepository::class,
        // Sprint 16.1 - Purchase Request
        PurchaseRequestRepositoryInterface::class => PurchaseRequestRepository::class,
        // Sprint 16.2 - Purchase Order
        PurchaseOrderRepositoryInterface::class => PurchaseOrderRepository::class,
        // Sprint 16.3 - Goods Receipt
        GoodsReceiptRepositoryInterface::class => GoodsReceiptRepository::class,
        // Sprint 16.6 - Inventory Activity Log
        InventoryActivityLogRepositoryInterface::class => InventoryActivityLogRepository::class,
        // Sprint 17.8 - Minimum Stock per Room
        LocationProductMinimumRepositoryInterface::class => LocationProductMinimumRepository::class,
        // Sprint 20 Phase 1.2.2
        MedicalRecordRepositoryInterface::class => MedicalRecordRepository::class,
        UnifiedMedicalRecordIndexRepositoryInterface::class => UnifiedMedicalRecordIndexRepository::class,
        // FEATURE-FINANCE-KLINIK-DATA-ANALYST-ROLES-1 — read-only oversight module
        OversightKpiRepositoryInterface::class => OversightKpiRepository::class,
        OversightMonitoringRepositoryInterface::class => OversightMonitoringRepository::class,
        OversightClinicalRecordRepositoryInterface::class => OversightClinicalRecordRepository::class,
        // SATUSEHAT-4A — structured diagnosis master
        ClinicalDiagnosisRepositoryInterface::class => ClinicalDiagnosisRepository::class,
        // Sprint 20 Phase 1.3.1
        OdontogramRepositoryInterface::class => OdontogramRepository::class,
        // FEATURE-RME-DOCTOR-PERFORMED-TREATMENTS-1 (rule 219)
        RmePerformedTreatmentRepositoryInterface::class => RmePerformedTreatmentRepository::class,
        RmePrescriptionRepositoryInterface::class => RmePrescriptionRepository::class,
        // FIX-RME-CONSENT-WORKFLOW-PRINT-UX-2 / FIX-01 — signed consent as the payment gate
        RmeVisitConsentRepositoryInterface::class => RmeVisitConsentRepository::class,
        // RME-PREVISIT-CONSENT-GATE-1 PR-C — the pre-visit General Consent (68jx §2)
        RmeRegistrationConsentRepositoryInterface::class => RmeRegistrationConsentRepository::class,
        RegistrationConsentServiceInterface::class => RmeRegistrationConsentService::class,
        // DMS memo M4.4 / M1.x, PTM PR4 (rule 242) — clinical photos
        RmeClinicalPhotoRepositoryInterface::class => RmeClinicalPhotoRepository::class,
        // Sprint 66.0 — RME online context
        UserOnlineContextRepositoryInterface::class => UserOnlineContextRepository::class,
        // Sprint 20 Phase 1.8
        MedicalRecordHandwritingRepositoryInterface::class => MedicalRecordHandwritingRepository::class,
        // Sprint 20 Phase 1.10 — RME Cashier Billing
        RmeInvoiceRepositoryInterface::class => RmeInvoiceRepository::class,
        // Sprint 20 Phase 1.11 — RME Payment
        RmePaymentRepositoryInterface::class => RmePaymentRepository::class,
        RmePaymentSubmissionRepositoryInterface::class => RmePaymentSubmissionRepository::class,
        // FEATURE-RME-INVOICE-CORRECTION-RECEIPT-FOUNDATION-1 — invoice corrections + frozen document versions
        RmeInvoiceCorrectionRepositoryInterface::class => RmeInvoiceCorrectionRepository::class,
        RmeOverpaymentObligationRepositoryInterface::class => RmeOverpaymentObligationRepository::class,
        RmeOwnerApprovalReferenceRepositoryInterface::class => RmeOwnerApprovalReferenceRepository::class,
        RmeRefundRequestRepositoryInterface::class => RmeRefundRequestRepository::class,
        RmeRefundSettlementRepositoryInterface::class => RmeRefundSettlementRepository::class,
        RmeReceiptSnapshotRepositoryInterface::class => RmeReceiptSnapshotRepository::class,
        // DMS-RME-COMPREHENSIVE-CLOSURE-1 memo M3.3 (rule 240 §5) — immutable record versions.
        RmeRecordVersionRepositoryInterface::class => RmeRecordVersionRepository::class,
        // DMS-RME-COMPREHENSIVE-CLOSURE-1 memo M3.3 PR4 (rule 240 §6) — supervised amendments.
        RmeAmendmentRepositoryInterface::class => RmeAmendmentRepository::class,
        // IMPLEMENTATION-RME-BILLING-DISPUTE-ESCALATION-OPS-OQ-1 (rule 203).
        RmeBillingDisputeRepositoryInterface::class => RmeBillingDisputeRepository::class,
        RmeBillingDisputeReviewerRepositoryInterface::class => RmeBillingDisputeReviewerRepository::class,
        OversightBillingCorrectionRepositoryInterface::class => OversightBillingCorrectionRepository::class,
        OversightZeroValueClosureRepositoryInterface::class => OversightZeroValueClosureRepository::class,
        // LEGACY-RME-PDF-1A — legacy (historical) RME PDF archive
        LegacyRmeImportRepositoryInterface::class => LegacyRmeImportRepository::class,
        LegacyRmeRecordRepositoryInterface::class => LegacyRmeRecordRepository::class,

        // FIX-04b — legacy ODONTOGRAM chart archive. Its own repositories,
        // deliberately not shared with the legacy RME archive above.
        LegacyOdontogramImportRepositoryInterface::class => LegacyOdontogramImportRepository::class,
        LegacyOdontogramRecordRepositoryInterface::class => LegacyOdontogramRecordRepository::class,
        LegacyOdontogramNativeReferenceRepositoryInterface::class => LegacyOdontogramNativeReferenceRepository::class,
        // BUGFIX-LEGACY-ODONTOGRAM-PATIENT-LOOKUP-1 — the module's only door to mst_patients.
        LegacyOdontogramPatientRepositoryInterface::class => LegacyOdontogramPatientRepository::class,

        // FEATURE-LEGACY-IMPORT-HUB-1 — the cross-capability daily quota
        // ledger. One binding, shared by all three importers, so the
        // ceiling cannot be enforced by three slightly different counters.
        LegacyImportDailyQuotaRepositoryInterface::class => LegacyImportDailyQuotaRepository::class,
        // FEATURE-LEGACY-PATIENT-DOCUMENT-COMPLETENESS-1 — the read-only
        // completeness report. The interface exposes no write method, so the
        // monitor cannot mutate a legacy lifecycle even by accident.
        LegacyPatientArchiveCompletenessRepositoryInterface::class => LegacyPatientArchiveCompletenessRepository::class,
        // LEGACY-RME-PDF-1B — PDF inspection, rendering and optional scanning.
        // Bound as interfaces so a test can swap in a deterministic fake and the
        // suite never depends on Poppler being installed.
        LegacyRmePdfInspectorInterface::class => PopplerLegacyRmePdfInspector::class,
        LegacyRmePdfRasterizerInterface::class => PopplerLegacyRmePdfRasterizer::class,
        LegacyRmeMalwareScannerInterface::class => ConfiguredLegacyRmeMalwareScanner::class,
    ];

    /**
     * Production workflow gate abilities (LabOrder already has LabOrderPolicy,
     * so production checks are registered as named gates instead of model policies).
     *
     * @var array<string, array{0: class-string, 1: string}>
     */
    private array $gates = [
        // FEATURE-FINANCE-KLINIK-DATA-ANALYST-ROLES-1 (rule 186) — READ-only
        // oversight abilities. There is deliberately no write ability here.
        'clinic-oversight.view-dashboard' => [ClinicOversightPolicy::class, 'viewDashboard'],
        'clinic-oversight.view-clinical-records' => [ClinicOversightPolicy::class, 'viewClinicalRecords'],
        'clinic-oversight.view-monitoring' => [ClinicOversightPolicy::class, 'viewMonitoring'],
        'clinic-oversight.view-visit' => [ClinicOversightPolicy::class, 'viewVisit'],
        'clinic-oversight.view-medical-record' => [ClinicOversightPolicy::class, 'viewMedicalRecord'],
        'clinic-oversight.view-legacy-rme' => [ClinicOversightPolicy::class, 'viewLegacyRme'],
        'clinic-oversight.view-legacy-odontogram' => [ClinicOversightPolicy::class, 'viewLegacyOdontogram'],
        'clinic-oversight.export' => [ClinicOversightPolicy::class, 'export'],
        // FEATURE-RME-INVOICE-CORRECTION-RECEIPT-FOUNDATION-1 — read-only BILLING CORRECTION area
        'clinic-oversight.view-billing-corrections' => [ClinicOversightPolicy::class, 'viewBillingCorrections'],
        'clinic-oversight.view-billing-correction' => [ClinicOversightPolicy::class, 'viewBillingCorrection'],
        'production.viewAny' => [ProductionPolicy::class, 'viewAny'],
        'production.view' => [ProductionPolicy::class, 'view'],
        'production.start' => [ProductionPolicy::class, 'start'],
        'production.pause' => [ProductionPolicy::class, 'pause'],
        'production.resume' => [ProductionPolicy::class, 'resume'],
        'production.complete' => [ProductionPolicy::class, 'complete'],
        'production.sendToQc' => [ProductionPolicy::class, 'sendToQc'],
        'production.assign' => [AssignmentPolicy::class, 'assign'],
        'production.reassign' => [AssignmentPolicy::class, 'reassign'],
        'production.cancelAssignment' => [AssignmentPolicy::class, 'cancel'],
        'production.steps.update' => [ProductionStepPolicy::class, 'update'],
        'production.worklogs.view' => [WorkLogPolicy::class, 'view'],
        // Sprint 5 — Quality Control
        'qc.viewAny' => [QualityControlPolicy::class, 'viewAny'],
        'qc.view' => [QualityControlPolicy::class, 'view'],
        'qc.start' => [QualityControlPolicy::class, 'start'],
        'qc.pass' => [QualityControlPolicy::class, 'pass'],
        'qc.reject' => [QualityControlPolicy::class, 'reject'],
        'qc.uploadEvidence' => [QualityControlPolicy::class, 'uploadEvidence'],
        'qc.checklists.update' => [ChecklistPolicy::class, 'updateChecklist'],
        'qc.requestRemake' => [RemakePolicy::class, 'requestRemake'],
        // Sprint 6 - Delivery & POD
        'delivery.viewAny' => [DeliveryPolicy::class, 'viewAny'],
        'delivery.view' => [DeliveryPolicy::class, 'view'],
        'delivery.create' => [DeliveryPolicy::class, 'create'],
        'delivery.assignCourier' => [DeliveryPolicy::class, 'assignCourier'],
        'delivery.startDelivery' => [DeliveryPolicy::class, 'startDelivery'],
        'delivery.markDelivered' => [DeliveryPolicy::class, 'markDelivered'],
        'delivery.completeDelivery' => [DeliveryPolicy::class, 'completeDelivery'],
        'delivery.uploadPod' => [DeliveryPolicy::class, 'uploadPod'],
        // Sprint 8 - Reporting & Dashboard
        'reporting.dashboard' => [ReportingPolicy::class, 'viewDashboard'],
        'reporting.orders' => [ReportingPolicy::class, 'viewOrderReport'],
        'reporting.production' => [ReportingPolicy::class, 'viewProductionReport'],
        'reporting.qc' => [ReportingPolicy::class, 'viewQcReport'],
        'reporting.delivery' => [ReportingPolicy::class, 'viewDeliveryReport'],
        'reporting.invoices' => [ReportingPolicy::class, 'viewInvoiceReport'],
        'reporting.payments' => [ReportingPolicy::class, 'viewPaymentReport'],
        'reporting.export' => [ReportingPolicy::class, 'exportReport'],
    ];

    /**
     * @var array<class-string, class-string>
     */
    private array $policies = [
        User::class => UserPolicy::class,
        Role::class => RolePolicy::class,
        Clinic::class => ClinicPolicy::class,
        // Sprint 19 — Clinic Master Data
        ClinicRoom::class => ClinicRoomPolicy::class,
        DoctorDevice::class => DoctorDevicePolicy::class,
        DoctorDeviceAuthorization::class => DoctorDeviceAuthorizationPolicy::class,
        // Sprint 20 — RME: Clinic Visit Queue
        ClinicVisit::class => ClinicVisitPolicy::class,
        MedicalRecord::class => MedicalRecordPolicy::class,
        // Sprint 20 Phase 1.3.1 — Odontogram Placeholder
        Odontogram::class => OdontogramPolicy::class,
        RmePrescription::class => RmePrescriptionPolicy::class,
        // FIX-RME-CONSENT-WORKFLOW-PRINT-UX-2 / FIX-01
        RmeVisitConsent::class => RmeVisitConsentPolicy::class,
        // RME-PREVISIT-CONSENT-GATE-1 PR-C — the pre-visit General Consent
        RmeRegistrationConsent::class => RmeRegistrationConsentPolicy::class,
        // DMS memo M4.4 / M1.x, PTM PR4 (rule 242)
        RmeClinicalPhoto::class => RmeClinicalPhotoPolicy::class,
        // Sprint 20 Phase 1.10 — RME Cashier Billing
        RmeInvoice::class => RmeInvoicePolicy::class,
        // FEATURE-RME-INVOICE-CORRECTION-RECEIPT-FOUNDATION-1 (rule 190)
        RmeInvoiceCorrection::class => RmeInvoiceCorrectionPolicy::class,
        RmeInvoiceDocumentVersion::class => RmeInvoiceCorrectionPolicy::class,
        RmeBillingDispute::class => RmeBillingDisputePolicy::class,
        RmeRefundRequest::class => RmeRefundRequestPolicy::class,
        RmeRefundSettlement::class => RmeRefundSettlementPolicy::class,
        // Memo M3.3 PR4 (rule 240 §6) — Gate::before skips it for Super Admin, so
        // the separation-of-duties rules live in RmeAmendmentService's transaction.
        RmeAmendment::class => RmeAmendmentPolicy::class,
        TreatmentCategory::class => TreatmentCategoryPolicy::class,
        Treatment::class => TreatmentPolicy::class,
        Tariff::class => TariffPolicy::class,
        PaymentMethod::class => PaymentMethodPolicy::class,
        WaReminderTemplate::class => WaReminderTemplatePolicy::class,
        Doctor::class => DoctorPolicy::class,
        Patient::class => PatientPolicy::class,
        PatientDocument::class => PatientDocumentPolicy::class,
        PatientMergeCase::class => PatientMergeCasePolicy::class,
        LabService::class => LabServicePolicy::class,
        Technician::class => TechnicianPolicy::class,
        LabOrder::class => LabOrderPolicy::class,
        LabPickupTask::class => LabPickupTaskPolicy::class,
        LabDeliveryTask::class => LabDeliveryTaskPolicy::class,
        LabWorkflowEvidence::class => LabWorkflowEvidencePolicy::class,
        LabCaseCandidate::class => LabCaseCandidatePolicy::class,
        Attachment::class => AttachmentPolicy::class,
        Delivery::class => DeliveryPolicy::class,
        Invoice::class => InvoicePolicy::class,
        Payment::class => PaymentPolicy::class,
        // Sprint 9 — Multi Branch Foundation (skeleton; no routes authorize against it yet)
        Branch::class => BranchPolicy::class,
        InventoryBatch::class => InventoryBatchPolicy::class,
        InventoryBatchDisposalRequest::class => InventoryBatchDisposalRequestPolicy::class,
        InventoryLocation::class => InventoryLocationPolicy::class,
        Product::class => ProductPolicy::class,
        ProductCategory::class => ProductCategoryPolicy::class,
        ProductUnit::class => ProductUnitPolicy::class,
        Supplier::class => SupplierPolicy::class,
        InventoryMovement::class => InventoryMovementPolicy::class,
        StockOpname::class => StockOpnamePolicy::class,
        StockTransfer::class => StockTransferPolicy::class,
        PurchaseRequest::class => PurchaseRequestPolicy::class,
        PurchaseOrder::class => PurchaseOrderPolicy::class,
        GoodsReceipt::class => GoodsReceiptPolicy::class,
        InventoryActivityLog::class => InventoryActivityLogPolicy::class,
        // Sprint 17.8 — per-room minimum/maximum stock threshold configuration
        LocationProductMinimum::class => LocationProductMinimumPolicy::class,
        // LEGACY-RME-PDF-1A — legacy (historical) RME PDF archive
        LegacyRmeImport::class => LegacyRmeImportPolicy::class,
        LegacyRmeRecord::class => LegacyRmeRecordPolicy::class,
        // FEATURE-LEGACY-RME-ODONTOGRAM-MASS-UPLOAD-1 — one policy for both
        // mass surfaces; it picks the upload permission from the row's own
        // import_type and introduces no new permission of its own.
        LegacyMassUploadBatch::class => LegacyMassUploadBatchPolicy::class,
        LegacyOdontogramImport::class => LegacyOdontogramImportPolicy::class,
        LegacyOdontogramRecord::class => LegacyOdontogramRecordPolicy::class,
        // LEGACY-RME-PDF-ROLL-4 — migration operations control plane
        LegacyRmeMigrationWave::class => LegacyRmeMigrationWavePolicy::class,
        // FEATURE-DAILY-BRANCH-CONTEXT-LOCK-1
        BranchChangeRequest::class => BranchChangeRequestPolicy::class,
        // DOCTOR-ACCESS-SINGLE-SESSION-BRANCH-LOCK-1 — the two approval
        // workflows that may move a doctor's effective branch.
        //
        // NEITHER POLICY DECLARES A before() HOOK, on purpose. The single global
        // Gate::before below already short-circuits every ability for a Super
        // Admin; a second, policy-level one would shadow it and become an
        // easily-missed bypass. It also means every clause in these two classes
        // is skipped for a Super Admin, which is exactly why the self-approval
        // comparisons that must hold for everyone live inside the approval
        // services' transactions and not here.
        DoctorBranchLockRequest::class => DoctorBranchLockRequestPolicy::class,
        DoctorBranchCover::class => DoctorBranchCoverPolicy::class,
    ];

    public function register(): void
    {
        foreach ($this->repositories as $interface => $concrete) {
            $this->app->bind($interface, $concrete);
        }

        // LEGACY-RME-OPS-CLI-1 — the legacy audit facade is a SINGLETON.
        //
        // It carries one piece of scoped state: the surface (HTTP or CLI) that
        // asked for the lifecycle operation currently running. The lifecycle
        // service sets that around a canonical service call — and those canonical
        // services receive their own injected copy of the facade. Without a
        // shared instance the channel would be set on one object and read from
        // another, so every audit row would silently lose the tag. The state is
        // always scoped by `withChannel()` and restored in a `finally`, so a
        // long-lived queue worker cannot inherit a stale value.
        $this->app->singleton(LegacyRmeAuditService::class);

        // FIX-04b — one audit facade per request, so the payload allow-list is
        // applied by a single instance rather than by several that could drift.
        $this->app->singleton(LegacyOdontogramAuditService::class);

        // Sprint 16.8.4 — analytics repository swap via feature flag (default: live ledger)
        $this->app->bind(InventoryAnalyticsRepositoryInterface::class, function ($app) {
            if (config('inventory.analytics_summary_enabled')) {
                return $app->make(InventorySummaryAnalyticsRepository::class);
            }

            return $app->make(InventoryAnalyticsRepository::class);
        });
    }

    public function boot(): void
    {
        // Polymorphic alias so sys_attachments/sys_audit_logs store entity_type
        // as the table name (e.g. "trx_lab_orders") instead of the FQCN.
        // Non-enforcing: other morphs (e.g. Spatie roles) keep their defaults.
        Relation::morphMap([
            LabOrder::ENTITY_TYPE => LabOrder::class,
            QualityControl::ENTITY_TYPE => QualityControl::class,
            Delivery::ENTITY_TYPE => Delivery::class,
            Invoice::ENTITY_TYPE => Invoice::class,
            Payment::ENTITY_TYPE => Payment::class,
            // Sprint 16.6 — inventory activity log subjects (table-name keys)
            (new PurchaseRequest)->getTable() => PurchaseRequest::class,
            (new PurchaseOrder)->getTable() => PurchaseOrder::class,
            (new GoodsReceipt)->getTable() => GoodsReceipt::class,
            (new StockTransfer)->getTable() => StockTransfer::class,
            (new StockOpname)->getTable() => StockOpname::class,
            (new InventoryMovement)->getTable() => InventoryMovement::class,
            (new InventoryBatch)->getTable() => InventoryBatch::class,
        ]);

        foreach ($this->policies as $model => $policy) {
            Gate::policy($model, $policy);
        }

        foreach ($this->gates as $ability => $callback) {
            Gate::define($ability, $callback);
        }

        // FIX-CLINIC-OPS-BRANCH-CONTEXT-WA-1 (FIX-08) — SATUSEHAT is a Super
        // Admin-only module. Defined once here and consumed by BOTH the route
        // group (`can:satusehat.access`) and the sidebar, so the menu and the
        // server-side boundary can never drift apart. The per-feature SATUSEHAT
        // permissions are intentionally left in place: they still tier what a
        // Super Admin may do inside the module, and they gate the non-SATUSEHAT
        // clinical-diagnosis routes that share some of them.
        Gate::define('satusehat.access', fn (User $user) => $user->hasRole('Super Admin'));

        // FEATURE-DAILY-BRANCH-CONTEXT-LOCK-1 — who may decide a working-branch
        // change request. Defined once and consumed by BOTH the approver route
        // group (`can:branch-change-request.approve`) and the sidebar, so the
        // menu and the server-side boundary cannot drift apart. Deliberately a
        // role check and not a new permission: approval authority here IS the
        // canonical Super Admin role, and inventing a permission would let it be
        // granted to someone the daily lock is meant to constrain.
        //
        // This gate answers "may you reach the approval surface at all". It does
        // NOT decide self-approval — Gate::before short-circuits it for a Super
        // Admin. That comparison lives in BranchChangeApprovalService.
        Gate::define('branch-change-request.approve', fn (User $user) => $user->hasRole('Super Admin'));

        // Super Admin can do everything (PRD §5).
        Gate::before(function (User $user, string $ability) {
            return $user->hasRole('Super Admin') ? true : null;
        });
    }
}
