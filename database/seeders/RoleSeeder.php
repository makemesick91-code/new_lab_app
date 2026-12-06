<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RoleSeeder extends Seeder
{
    /**
     * Official roles (PROJECT_RULES §17) mapped to their initial permissions.
     *
     * Super Admin is granted every permission. The remaining roles receive only
     * the coarse permissions relevant to their domain. Run after PermissionSeeder.
     */
    /**
     * Permissions Front Office holds WITHOUT inheriting them from Kasir or Admin
     * Klinik. Front Office is otherwise exactly their union (FrontOfficeRoleTest);
     * an owner decision that names Front Office alone lands here, and nowhere else.
     *
     * FEATURE-RME-BILLING-REFUND-REQUEST-APPROVAL-1 (owner RF-1, 2026-10-31): the
     * refund maker is Front Office only — never Kasir, never Admin Klinik.
     */
    public const FRONT_OFFICE_ONLY_PERMISSIONS = [
        'request_rme_refund',
    ];

    /**
     * FEATURE-RME-REFUND-SETTLEMENT-1 (rule 216; owner RF-10, 2026-10-31) — permissions
     * granted to NO role, and kept out of Super Admin's '*' grant. Gate::before still
     * answers can() true for Super Admin, so this is not what stops a payout: the
     * explicit owner designation of a person (config/rme_refund_settlement.php
     * pilot.settlers, shipped empty) is. No role carries the capability by seeding.
     */
    public const NO_ROLE_PERMISSIONS = [
        'settle_rme_refund',
    ];

    public const ROLE_PERMISSIONS = [
        'Super Admin' => '*', // all permissions except NO_ROLE_PERMISSIONS
        // FIX-ADMIN-LAB-LAB-ONLY-ACCESS (2026-07-11) — Admin Lab is a LAB-ONLY
        // operational role. It receives ONLY permissions inside the Lab module and
        // Lab Workflow V2 (orders, cabang requests, pickup oversight, receive at
        // lab, model analysis, technician assignment, production, QC, external lab,
        // delivery, evidence, lab notifications) plus the legacy dental-lab billing
        // + reporting module (all Lab-scoped). It MUST NOT hold any RME, Inventory,
        // Procurement, master-data (patients/doctors/clinics/branches/treatments),
        // owner/branch-dashboard, dev-console, or system permission. Shared patient/
        // doctor/branch labels are surfaced through Lab services, not CRUD grants.
        // The removed non-Lab permissions are catalogued in ADMIN_LAB_REVOKED_NON_LAB
        // below so the repair/audit command can strip them from live accounts.
        // QC segregation of duty (a producing technician cannot pass/fail their own
        // QC) is enforced by the Lab Workflow V2 state machine, not by withholding
        // Admin Lab's QC permissions.
        'Admin Lab' => [
            // Legacy dental-lab reporting dashboard landing gate (reports.dashboard)
            'view_dashboard',
            // Master Lab data (Lab domain only)
            'manage lab services',
            'manage technicians',
            // Lab orders (legacy + V2)
            'manage lab orders',
            'manage_lab_orders',
            'view_lab_orders',
            'create_lab_orders',
            'update_lab_orders',
            'cancel_lab_orders',
            // LAB-PROD-2 — Operational Analytics & KPI (Lab-scoped, read-only)
            'view_lab_operational_analytics',
            // LAB-PROD-3 — Technician Capacity Planning (Lab-scoped)
            'view_lab_technician_capacity',
            'manage_lab_technician_capacity',
            'export_lab_technician_capacity',
            // LAB-WORKFLOW-V2 Phase 2 — cabang request + pickup oversight + receive
            'create_lab_branch_requests',
            'manage_lab_pickups',
            // Production
            'manage_production',
            'view_production',
            'assign_technicians',
            'reassign_technicians',
            'start_production_work',
            'pause_production_work',
            'resume_production_work',
            'complete_production_work',
            'send_to_qc',
            // Quality Control (segregation enforced by the V2 state machine)
            'manage_quality_control',
            'view_quality_control',
            'start_qc',
            'pass_qc',
            'reject_qc',
            'request_remake',
            'update_qc_checklist',
            'upload_qc_evidence',
            // Delivery
            'manage_delivery',
            'view_delivery',
            'create_delivery',
            'assign_courier',
            'start_delivery',
            'mark_delivered',
            'complete_delivery',
            'upload_pod',
            // Legacy dental-lab billing (Lab-domain invoice/payment — NOT RME cashier)
            'manage_invoice',
            'view_invoice',
            'create_invoice',
            'issue_invoice',
            'void_invoice',
            'manage_payment',
            'view_payment',
            'create_payment',
            // Legacy dental-lab reporting module (all Lab-scoped)
            'manage_report',
            'view_order_report',
            'view_production_report',
            'view_qc_report',
            'view_delivery_report',
            'view_invoice_report',
            'view_payment_report',
            'export_report',
            // Legacy coarse Lab permissions
            'manage assignments',
            'view reports',
        ],
        'Admin Klinik' => [
            // ACTIVATION-RME-INVOICE-CORRECTION-PREPAYMENT-2 (rule 195) — owner D1:
            // Admin Klinik APPROVES a correction within their working branch, and
            // under owner D1a approving APPLIES it in the same transaction. The
            // service refuses an approver who requested the correction.
            'approve_rme_invoice_correction',
            'view dashboard',
            'view_branch_dashboard',
            'manage patients',
            // Memo M4.2 (rule 244 §5.3, plan default 2: Front Office) — the
            // no-phone exception at a new registration. Granted to the registration
            // half of Front Office so the Front Office = Admin Klinik + Kasir union
            // stays exact (FrontOfficeRoleTest).
            'register_patient_without_phone',
            // FEATURE-PATIENT-DUPLICATE-RESOLUTION-MERGE-1 — duplicate patient resolution.
            'view_patient_duplicate_resolution',
            'request_patient_merge',
            // LAB-WORKFLOW-V2 Phase 2 — Cabang lab pickup request
            'create_lab_branch_requests',
            'view_clinic_master_data',
            // Sprint 20 - RME: Clinic Visit Queue
            'view_clinic_visits',
            'manage_clinic_visits',
            // Sprint 20 Phase 1.10 — RME Cashier Billing
            'manage_rme_billing',
            // FIX-RME-CONSENT-WORKFLOW-PRINT-UX-2 / FIX-01 — capture and read the
            // signed PERSETUJUAN TINDAKAN MEDIS that gates RME payment.
            'view_rme_consents',
            'manage_rme_consents',
            // RME-PREVISIT-CONSENT-GATE-1 (OD-PVC-12) — capture and read the pre-visit
            // General Consent (Persetujuan Umum) at registration.
            'manage_registration_consents',
            'view_registration_consents',
            // Hotfix 66.2.6 — Admin Klinik may view/export/print patient reports only
            'view_rme_patient_reports',
            // SATUSEHAT-4A — limited branch-scoped remediation (patient data
            // completeness) — no waiver, no mapping governance, no send.
            'view_satusehat_readiness',
            'manage_satusehat_remediation',
            // SATUSEHAT-4C — branch-scoped readiness + remediation only.
            // No pilot configuration/approval/rehearsal (those are governance).
            'view_satusehat_branch_readiness',
            'manage_satusehat_branch_remediation',
            // SATUSEHAT-4D — read the comparative multi-branch matrix (own scope).
            'view_satusehat_multi_branch_readiness',
            // LEGACY-RME-PDF-ROLL-4-WAVE-1 — the branch INTAKE OPERATOR for a
            // legacy archive migration wave. Upload the historical PDF and see
            // the imports for the branch this account is pinned to; nothing more.
            //
            // Deliberately NOT granted here: review, publish, void, and every
            // migration-operations permission. Intake is the "maker" half of a
            // maker-checker pair — the account that files a document must not
            // also be the one that certifies and publishes it, nor the one that
            // approves the wave it is filing under.
            //
            // This is not the security boundary on its own. A holder still has
            // to pass, server-side: the feature flag, ROLL-3 branch admission,
            // the wave operator assignment for the RM-DERIVED branch, the
            // workspace branch scope, and the date/duplicate rules.
            'view_legacy_rme_imports',
            'create_legacy_rme_imports',
            // REVISION-LEGACY-VISIT-BOUND-PREVERIFIED-INGESTION-1 — may attest
            // the historical dates once, at a real visit, so the checker does
            // not re-enter them. Still NOT review/publish/void.
            'verify_legacy_dates_at_ingestion',

            // FEATURE-LEGACY-IMPORT-HUB-1 — the legacy ODONTOGRAM archive, granted
            // to exactly the same duties as the legacy RME archive above.
            //
            // WHY THIS WAS MISSING. FIX-04b created these permissions but assigned
            // them to no role, so a capability that shipped complete was reachable
            // only by Super Admin — and the Master Data RME sidebar group excludes
            // Admin Klinik, so this role could not even see the legacy RME entry it
            // already held. The hub surfaced both gaps.
            //
            // INTAKE ONLY. Review, publish and void are deliberately withheld here
            // for the same reason they are withheld for legacy RME: the operator who
            // files a chart must not be the one who certifies it into patient
            // history. The same server-side gates still apply — the feature flag,
            // the RM-derived branch, the workspace scope, and the date/duplicate
            // rules.
            'view_legacy_odontogram_imports',
            'create_legacy_odontogram_imports',
            // FEATURE-LEGACY-PATIENT-DOCUMENT-COMPLETENESS-1 — read the legacy
            // archive completeness report for this account's own branch.
            //
            // The clinic admin is the operator who has to work the migration
            // backlog, so they are the page's primary audience. Reading it
            // widens nothing: the permission appears in no
            // GOVERNANCE_PERMISSIONS list, so this role stays pinned to its own
            // resolved BranchContext branch and sees no other clinic's patients.
            'view_legacy_patient_archive_completeness',
        ],
        'Technician' => [
            'view dashboard',
            'manage assignments',
            'view_lab_orders',
            // LAB-PROD-2 — technician self-scope operational KPI (own data only)
            'view_own_lab_operational_analytics',
            // LAB-PROD-3 — technician self-scope capacity planning (own data only)
            'view_own_lab_technician_capacity',
            'view_production',
            'start_production_work',
            'pause_production_work',
            'resume_production_work',
            'complete_production_work',
            'send_to_qc',
            'view_quality_control',
            'view_delivery',
            'view_invoice',
            'view_payment',
            'view_dashboard',
            'view_production_report',
            'view_inventory',
        ],
        'Quality Control' => [
            'view dashboard',
            'manage qc',
            'view_lab_orders',
            'view_production',
            'view_quality_control',
            'start_qc',
            'pass_qc',
            'reject_qc',
            'request_remake',
            'update_qc_checklist',
            'upload_qc_evidence',
            'view_delivery',
            'view_invoice',
            'view_payment',
            'view_dashboard',
            'view_qc_report',
            'view_inventory',
        ],
        'Delivery Coordinator' => [
            'view dashboard',
            'view_lab_orders',
            'manage_delivery',
            'view_delivery',
            'create_delivery',
            'assign_courier',
            'start_delivery',
            'mark_delivered',
            'complete_delivery',
            'upload_pod',
            'view_invoice',
            'view_payment',
            'view_dashboard',
            'view_delivery_report',
        ],
        'Courier' => [
            'view dashboard',
            'manage deliveries',
            'view_lab_orders',
            'view_delivery',
            'start_delivery',
            'mark_delivered',
            'upload_pod',
            // LAB-WORKFLOW-V2 Phase 2 — courier pickup leg
            'manage_lab_pickups',
        ],
        'Finance' => [
            'view dashboard',
            'manage invoices',
            'manage payments',
            'manage_invoice',
            'view_invoice',
            'create_invoice',
            'issue_invoice',
            'void_invoice',
            'manage_payment',
            'view_payment',
            'create_payment',
            'view reports',
            'view_lab_orders',
            'view_dashboard',
            'view_invoice_report',
            'view_payment_report',
            'export_report',
        ],
        'Doctor' => [
            'view dashboard',
            // Sprint 20 Phase 1.12 — RME pilot: doctor workflow (no cashier billing)
            'view_clinic_visits',
            'manage_clinic_visits',
            'complete_rme_examination',
            'send_prescription_whatsapp',
            // Sprint 58.6 — treatment room worklist
            'view_treatment_worklist',
            // FIX-RME-CONSENT-WORKFLOW-PRINT-UX-2 / FIX-01 — read the signed
            // PERSETUJUAN TINDAKAN MEDIS. DMS memo M1.1–M1.3 PR2 (rule 241 §4;
            // owner default 1, 2026-11-17): the Doctor no longer CAPTURES the
            // patient's signature (`manage_rme_consents` removed) — the front
            // office, Kasir and Admin Klinik do, Supervisor RME as fallback; the
            // doctor countersigns instead.
            'view_rme_consents',
            // DMS memo M1.1–M1.3, PR1 (rule 241 §1) — countersign the PTM of the
            // doctor's own visit (identity, not role, is decided in the service).
            'countersign_rme_consents',
            // RME-PREVISIT-CONSENT-GATE-1 (OD-PVC-12) — the General Consent status
            // only (no capture, no signature image: the policy and service decide).
            'view_registration_consents',
            // DMS-RME-COMPREHENSIVE-CLOSURE-1 memo M3.3 (rule 240 §6) — request a
            // supervised amendment of a final record; only as its doctor of record
            // or finalizer (RmeAmendmentService). Never the approve permission.
            'request_rme_amendments',
            // DMS memo M4.4 / M1.x, PTM PR4 (rule 242) — clinical photos (flag OFF).
            'upload_rme_clinical_photos',
            'view_rme_clinical_photos',
            // FIX-PRE-68-45 Scope C — a doctor sees ONLY their own performance/income.
            'view_own_doctor_performance_report',
            // SATUSEHAT-4B — a doctor may use the reasoned, audited emergency
            // override on a pilot_enforced branch so patient care is never
            // blocked; the missing-diagnosis issue stays open for review.
            'override_diagnosis_requirement',
            // LEGACY-RME-PDF-1D — a doctor may READ a patient's published
            // historical archive while treating them, scoped to the branches
            // they practise in. Read only: this grants no upload, review,
            // publish or void, and it is not a governance permission.
            //
            // LEGACY-RME-PDF-HISTORY-1B — that branch scope is the doctor's
            // assigned practice set (mst_doctor_branches ∩ active RME-enabled
            // branches), not a single BranchContext branch: doctors are
            // multi-branch, and resolving them through the operator's current
            // working branch both denied real reads (no online session falls
            // back to MAIN) and ignored their other practice branches. The
            // treating-relationship gate still applies on top, so this is never
            // wider than the patient's native record.
            'view_legacy_rme_archive',
        ],
        // Sprint 22 Phase 22.1 — Pilot clinic roles (least-privilege hardening)
        'Owner' => [
            'view dashboard',
            'view_owner_dashboard',
            // FEATURE-RME-BILLING-REFUND-REQUEST-APPROVAL-1 (owner RF-8a, 2026-10-31) —
            // READ the billing-correction oversight area (corrections, obligations,
            // refund requests). Deliberately NOT export_oversight_data and no write
            // permission: Owner is never a refund maker, reviewer or payer.
            'view_billing_correction_oversight',
            // LAB-PROD-2 — executive cross-branch operational KPI (read-only)
            'view_lab_operational_analytics',
            // LAB-PROD-3 — executive cross-branch capacity planning (read-only)
            'view_lab_technician_capacity',
            'export_lab_technician_capacity',
            'manage_report',
            'view_dashboard',
            'view_order_report',
            'view_production_report',
            'view_qc_report',
            'view_delivery_report',
            'view_invoice_report',
            'view_payment_report',
            'view_inventory_executive_dashboard',
            'view_inventory_cross_branch_analytics',
            'view_clinic_visits',
            // Sprint 23 Phase 23.5 — Owner sees both RME report families
            'view_rme_patient_reports',
            'view_rme_payment_reports',
            // FIX-PRE-68-45 Scope C — Owner (executive) sees every doctor's income.
            'view_doctor_performance_report',
            // Sprint 23 Phase 23.7 — Owner manages Master Data Cabang
            'view_branch_master_data',
            'manage_branch_master_data',
            // SATUSEHAT-1 — executive oversight of the controlled submission
            // filter: view + review only (no send, no mapping/settings governance).
            'view_satusehat_submissions',
            'review_satusehat_submissions',
            // SATUSEHAT-4A — executive read-only view of operational readiness.
            'view_satusehat_readiness',
            // SATUSEHAT-4B — executive read-only view of diagnosis adoption.
            'view_diagnosis_adoption',
            // IMPLEMENTATION-RME-BILLING-DISPUTE-ESCALATION-OPS-OQ-1 (rule 203) —
            // the Owner sees the billing dispute queue read-only (escalations
            // need the Owner's case-specific decision). Not review: resolving a
            // dispute is not granted to any operational role (OPS-OQ-1a).
            'view_rme_billing_disputes',
            // SATUSEHAT-4C — executive read-only view of branch readiness +
            // pilot operations metrics (no pilot configuration/approval).
            'view_satusehat_branch_readiness',
            'view_satusehat_pilot_metrics',
            // SATUSEHAT-4D — read-only executive/owner aggregate + matrix.
            'view_satusehat_multi_branch_readiness',
            'view_satusehat_executive_readiness',
            // LEGACY-RME-PDF-ROLL-4-WAVE-1 — read-only oversight of a migration
            // wave: counts, quotas, branch labels and reconciliation codes. The
            // operations dashboard carries no clinical content, so this gives an
            // owner visibility into a rollout without any ability to change it.
            //
            // Read only by construction: no upload, no review, no publish, no
            // void, no wave management, and no approval authority.
            'view_legacy_rme_migration_operations',
            // DMS-RME-COMPREHENSIVE-CLOSURE-1 / memo M4.1 (rule 244 §4.3, PR-3b;
            // owner decision 2026-11-17) — READ the stored paper-card reasons
            // (code and note), read only: the Owner never enters a paper card.
            'view_patient_rm_paper_card_reasons',
        ],
        'Kasir' => [
            'view dashboard',
            'view_clinic_visits',
            'manage_rme_billing',
            // ACTIVATION-RME-INVOICE-CORRECTION-PREPAYMENT-2 (rule 195) — owner D1:
            // the cashier SUBMITS a pre-payment invoice correction. Never approve
            // or apply: the checker is a different account (enforced per account
            // in RmeInvoiceCorrectionService, Super Admin included).
            'request_rme_invoice_correction',
            // FIX-RME-CONSENT-WORKFLOW-PRINT-UX-2 / FIX-01 — capture and read the
            // signed PERSETUJUAN TINDAKAN MEDIS that gates RME payment.
            'view_rme_consents',
            'manage_rme_consents',
            // RME-PREVISIT-CONSENT-GATE-1 (OD-PVC-12) — the General Consent status
            // only (no capture, no signature image: the policy and service decide).
            'view_registration_consents',
            // Sprint 23 Phase 23.5 — Kasir may view RME payment reports only
            'view_rme_payment_reports',
        ],
        /*
        | DAENGTISIAMS-SUNU-FINAL-RELEASE-CANDIDATE-1 / D2 — the merged front desk.
        |
        | Cabang Sunu staffs ONE person who both registers patients and takes
        | payment. This role is the measured UNION of `Admin Klinik` (20) and
        | `Kasir` (6) above: 21 distinct permissions, the 5 they already shared
        | counted once. Nothing here is invented — every entry appears in one of
        | those two lists, and `Sprint66FrontOfficeRoleTest` re-derives the union
        | from them so the three lists can never drift apart silently.
        |
        | The role already exists in production as id 10 with a stale 5-permission
        | subset and no users, created 2026-06-10 and never added to this seeder.
        | Seeding by NAME adopts that row rather than creating a second one, which
        | is what "reuse role id 10" means in practice.
        |
        | `Admin Klinik` and `Kasir` are deliberately LEFT INTACT above. They are
        | the rollback path, and deleting a Spatie role orphans the historical
        | `model_has_roles` rows that record who held what. Inactive means no user
        | holds them — see App\Support\AccessControl\FrontOfficeRole::LEGACY.
        |
        | Front Office is resolved through the ADMIN CLINIC online context, so the
        | daily branch lock keeps engaging. See FrontOfficeRole for why that is
        | load-bearing rather than an implementation detail.
        */
        'Front Office' => [
            // --- shared by both legacy roles -------------------------------
            'view dashboard',
            'view_clinic_visits',
            'manage_rme_billing',
            'view_rme_consents',
            'manage_rme_consents',
            // RME-PREVISIT-CONSENT-GATE-1 (OD-PVC-12) — capture and read the pre-visit
            // General Consent (Persetujuan Umum) at registration.
            'manage_registration_consents',
            'view_registration_consents',
            // --- from Admin Klinik -----------------------------------------
            'manage patients',
            // Memo M4.2 (rule 244 §5.3, plan default 2) — the no-phone exception.
            'register_patient_without_phone',
            // FEATURE-PATIENT-DUPLICATE-RESOLUTION-MERGE-1 — duplicate patient resolution.
            'view_patient_duplicate_resolution',
            'request_patient_merge',
            'manage_clinic_visits',
            'view_branch_dashboard',
            'view_clinic_master_data',
            'view_rme_patient_reports',
            'create_lab_branch_requests',
            'create_legacy_rme_imports',
            'view_legacy_rme_imports',
            'create_legacy_odontogram_imports',
            'view_legacy_odontogram_imports',
            // REVISION-LEGACY-VISIT-BOUND-PREVERIFIED-INGESTION-1 — same narrow
            // date-attestation right as Admin Klinik; no review/publish/void.
            'verify_legacy_dates_at_ingestion',
            // FEATURE-LEGACY-PATIENT-DOCUMENT-COMPLETENESS-1 — read the legacy
            // archive completeness report, branch-scoped like everything else
            // this role does.
            //
            // GRANTED HERE BECAUSE THIS ROLE *IS* ADMIN KLINIK. Front Office is
            // defined as the exact union of the two legacy roles it merged
            // (FrontOfficeRole::LEGACY_ADMIN_CLINIC and LEGACY_KASIR), and
            // FrontOfficeRoleTest derives that union from their arrays
            // specifically so "a permission added to Admin Klinik later must
            // not silently skip the merged role". Production carries ZERO
            // Admin Klinik accounts — all four branch clinic admins hold this
            // role — so granting Admin Klinik alone would both break the tested
            // invariant and reach nobody.
            //
            // The measured consequence, stated rather than glossed: the four
            // generic front-desk accounts that also hold this role gain the
            // page too. They already hold `manage patients`,
            // `view_rme_patient_reports` and the two legacy intake view
            // permissions, so the report discloses no patient field they cannot
            // already reach — and it stays pinned to their own branch. If the
            // owner would rather restrict it, the reversal is to drop this line
            // and provision real Admin Klinik accounts.
            'view_legacy_patient_archive_completeness',
            'view_satusehat_readiness',
            'manage_satusehat_remediation',
            'view_satusehat_branch_readiness',
            'manage_satusehat_branch_remediation',
            'view_satusehat_multi_branch_readiness',
            // --- from Kasir --------------------------------------------------
            'view_rme_payment_reports',
            // ACTIVATION-RME-INVOICE-CORRECTION-PREPAYMENT-2 (rule 195) — owner
            // decision 2026-10-21 ("Front Office request+approve"): the merged
            // front desk inherits BOTH halves of D1 — Kasir's request and Admin
            // Klinik's approve — because this role IS their exact union
            // (FrontOfficeRoleTest). Holding both permissions does NOT let one
            // person approve their own request: maker != checker is enforced per
            // ACCOUNT under the invoice row lock. Within one branch, Front Office
            // A may approve Front Office B's request, never their own.
            'request_rme_invoice_correction',
            'approve_rme_invoice_correction',
            // FEATURE-RME-BILLING-REFUND-REQUEST-APPROVAL-1 (owner RF-1, 2026-10-31) —
            // the refund MAKER is Front Office only: never Kasir or Admin Klinik, so
            // this is the one permission of FRONT_OFFICE_ONLY_PERMISSIONS below.
            'request_rme_refund',
        ],
        'Perawat' => [
            'view dashboard',
            'manage patients',
            'view_clinic_visits',
            'manage_clinic_visits',
            'complete_rme_examination',
            // DMS memo M4.4 / M1.x, PTM PR4 (rule 242) — clinical photos (flag OFF).
            'upload_rme_clinical_photos',
            'view_rme_clinical_photos',
            // Sprint 58.6 — treatment room worklist
            'view_treatment_worklist',
            // LAB-WORKFLOW-V2 Phase 2 — Cabang lab pickup request
            'create_lab_branch_requests',
        ],
        // Sprint 58.1 — Admin Warehouse: inventory-focused role that lands on
        // the Inventory Executive Dashboard after login (least-privilege).
        'Admin Warehouse' => [
            'view dashboard',
            'view_inventory_executive_dashboard',
            'view_inventory_cross_branch_analytics',
            'view_inventory_activity_log',
            'manage_inventory',
            'view_inventory',
            'download_stock_transfer_checklist',
            'approve_inventory_purchase_request',
            'approve_inventory_purchase_order',
        ],
        // FIX-PRE-68-45 Scope G — Kepala Cabang: branch PR flow ONLY. Can create /
        // edit / submit a branch Purchase Request (Reguler or Darurat) and view PRs,
        // but CANNOT create Purchase Orders. Intentionally EXCLUDES
        // manage_purchase_order, manage_inventory, manage master data, and the
        // approve_* permissions so the PurchaseOrderPolicy::create chokepoint denies
        // PO creation server-side. Scoped to one branch via users.branch_id.
        'Kepala Cabang' => [
            'view dashboard',
            'view_inventory',
            'view_purchase_request',
            'manage_purchase_request',
            // FEATURE-RME-BILLING-REFUND-REQUEST-APPROVAL-1 (owner RF-1, 2026-10-31) —
            // the refund REVIEW of its own managed branch (users.branch_id), and
            // nothing else of RME: no visit, medical record, cashier or billing
            // permission. The service resolves the branch from the persisted
            // account and refuses every other branch.
            'approve_rme_refund',
        ],
        // Hotfix — Supervisor RME: full access to the entire RME module only.
        // Aggregates every permission that gates an RME route (clinic visits,
        // medical record, odontogram, treatment worklist, cashier/receivable/
        // follow-up billing, RME reports, patient audit) plus `manage patients`
        // for patient register/edit + KTP scan documents that feed the RME
        // workflow. Intentionally excludes Lab, Inventory, Procurement, Access
        // Control, Owner/branch dashboards, and system settings.
        'Supervisor RME' => [
            'view dashboard',
            // FEATURE-RME-BILLING-REFUND-REQUEST-APPROVAL-1 (owner RF-1) — refund
            // REVIEW within its authorized scope; never the maker (no request_rme_refund).
            'approve_rme_refund',
            // Patient registration/edit + KTP scan documents (RME entry point)
            'manage patients',
            // DMS-RME-COMPREHENSIVE-CLOSURE-1 / memo M4.1 (rule 244 §4, plan
            // defaults 1 and 4) — old paper-card Nomor RM and the legacy patient
            // CSV commit. Supervisor RME only (not Admin Klinik, so the Front
            // Office = Admin Klinik + Kasir union is untouched).
            'register_patient_paper_card_rm',
            // Rule 244 §4.3 (PR-3b) — read the stored paper-card reason and note.
            'view_patient_rm_paper_card_reasons',
            // FEATURE-PATIENT-DUPLICATE-RESOLUTION-MERGE-1 — duplicate patient resolution.
            'view_patient_duplicate_resolution',
            'request_patient_merge',
            'approve_patient_merge',
            // Clinic visit queue, RM, odontogram, print bundle, room assignment
            'view_clinic_visits',
            'manage_clinic_visits',
            'complete_rme_examination',
            'send_prescription_whatsapp',
            // Doctor/Perawat treatment room worklist
            'view_treatment_worklist',
            // Cashier RME: billing, payment, receivables, follow-ups
            'manage_rme_billing',
            // FIX-RME-CONSENT-WORKFLOW-PRINT-UX-2 / FIX-01 — capture and read the
            // signed PERSETUJUAN TINDAKAN MEDIS that gates RME payment.
            'view_rme_consents',
            'manage_rme_consents',
            // DMS-RME-COMPREHENSIVE-CLOSURE-1 (OD-5-8) — supervised consent void.
            'void_rme_consents',
            // RME-PREVISIT-CONSENT-GATE-1 (OD-PVC-12) — capture and read the pre-visit
            // General Consent (Persetujuan Umum) at registration.
            'manage_registration_consents',
            'view_registration_consents',
            // DMS-RME-COMPREHENSIVE-CLOSURE-1 memo M3.3 (rule 240 §6) — the checker of a
            // supervised amendment; never the maker (no request_rme_amendments), never
            // on a record it is the doctor of or finalized (RmeAmendmentService).
            'approve_rme_amendments',
            // DMS memo M4.4 / M1.x, PTM PR4 (rule 242) — READ clinical photos and
            // VOID them (supervised, never one this account uploaded; PR4b, §9);
            // upload is Doctor and Perawat (flag OFF).
            'view_rme_clinical_photos',
            'void_rme_clinical_photos',
            // RME reports + patient data completeness audit
            'view_rme_patient_reports',
            'view_rme_payment_reports',
            // FIX-PRE-68-45 Scope C — Supervisor RME (executive) sees doctor income.
            'view_doctor_performance_report',
            // REVISION-DOCTOR-AUTO-DEVICE-APPROVAL-APP-ONLY-LOGIN-1 — the
            // operational approver for "may this doctor use this device?".
            //
            // Note what is deliberately ABSENT: `view_doctor_devices` and
            // `manage_doctor_devices`. Supervisor RME decides doctor access, not
            // the physical device registry, and it gains no enforcement and no
            // production authority from these two. That split is the whole
            // reason the approval inbox is a separate surface from Master Data
            // -> Device Dokter.
            'view_doctor_device_authorizations',
            'manage_doctor_device_authorizations',
            // DAENGTISIAMS-SUNU-FINAL-RELEASE-CANDIDATE-1 / D11 — Supervisor RME
            // may now FILE a new tablet, so a replacement device no longer
            // waits on a Super Admin to be typed into the registry.
            //
            // This does NOT undo the split described above. The filed row is
            // PENDING_APPROVAL and cannot log anyone in; enrolling its
            // credential and approving it into service both remain
            // `manage_doctor_devices`, which this role still does not hold.
            // Two parties are still required before a tablet is trusted:
            // Supervisor RME files it, Super Admin approves it.
            'register_doctor_devices',
            // SATUSEHAT-1 — RME operational owner of the controlled submission
            // filter + mapping/identifier governance (view/review/send/manage).
            'view_satusehat_submissions',
            'review_satusehat_submissions',
            'send_satusehat_submissions',
            'manage_satusehat_mappings',
            'manage_satusehat_settings',
            // SATUSEHAT-4A — RME operational owner of the readiness/data-quality
            // workspace: remediation + waivers + structured diagnosis master.
            'view_satusehat_readiness',
            'manage_satusehat_remediation',
            'manage_satusehat_readiness_waivers',
            'manage_structured_diagnoses',
            // SATUSEHAT-4B — clinical terminology reviewer + rollout owner +
            // adoption analytics + emergency override authority. Self-approval
            // stays impossible: separation of duties is enforced server-side.
            'review_clinical_terminology',
            'configure_diagnosis_rollout',
            'view_diagnosis_adoption',
            'override_diagnosis_requirement',
            // SATUSEHAT-4C — RME operational owner of branch readiness & the
            // internal pilot: full remediation, pilot configuration/approval,
            // rehearsal, and metrics. Still NO external send / production.
            'view_satusehat_branch_readiness',
            'manage_satusehat_branch_remediation',
            'configure_satusehat_internal_pilot',
            'approve_satusehat_internal_pilot',
            'run_satusehat_pilot_rehearsal',
            'view_satusehat_pilot_metrics',
            // SATUSEHAT-4D — full multi-branch scale-up & operational governance.
            // Still NO external send / production.
            'view_satusehat_multi_branch_readiness',
            'view_satusehat_executive_readiness',
            'manage_satusehat_rollout_waves',
            'approve_satusehat_rollout_wave',
            'promote_satusehat_branch',
            'manage_satusehat_change_control',
            'record_satusehat_uat_signoff',
            // LEGACY-RME-PDF-ROLL-4-WAVE-1 — the CHECKER half of the legacy
            // migration maker-checker pair, and the wave's governance approver.
            //
            // Reviews and publishes what an intake operator filed, and signs a
            // wave as governance-approved. `approve_legacy_rme_migration_wave`
            // is deliberately split from `manage_legacy_rme_migration_operations`
            // (which this role does NOT get) so the separation-of-duties rule
            // has something to enforce: with LEGACY_RME_REQUIRE_SEPARATE_APPROVER
            // on, the approver must differ from the wave's creator, and that is
            // checked server-side in LegacyRmeWaveGovernanceService::approve().
            //
            // Withholding `manage` is the point, not an oversight — a role that
            // could both create and approve a wave would satisfy the letter of
            // the rule while defeating it.
            'view_legacy_rme_imports',
            'review_legacy_rme_imports',
            'publish_legacy_rme_imports',
            'view_legacy_rme_migration_operations',
            'approve_legacy_rme_migration_wave',

            // FEATURE-LEGACY-IMPORT-HUB-1 — the legacy ODONTOGRAM archive, granted
            // to exactly the same duties as the legacy RME archive above: certify
            // and publish, never file. `create_legacy_odontogram_imports` is
            // withheld deliberately so this tier cannot review its own intake —
            // the separation is the point, not an oversight.
            //
            // `void_legacy_odontogram_records` is also withheld: retracting
            // published clinical evidence is a heavier act than publishing it, and
            // it stays with Super Admin until an owner asks otherwise.
            'view_legacy_odontogram_imports',
            'review_legacy_odontogram_imports',
            'publish_legacy_odontogram_imports',

            // FEATURE-LEGACY-PATIENT-DOCUMENT-COMPLETENESS-1 — read the legacy
            // archive completeness report across every RME branch.
            //
            // This role is the archive's checker tier, so it already holds
            // review + publish for both capabilities — which is exactly what
            // puts it in LegacyImportHubService::GOVERNANCE_PERMISSIONS and
            // therefore gives it the estate-wide view on this page. The
            // completeness permission itself contributes nothing to that scope;
            // it only opens the report.
            'view_legacy_patient_archive_completeness',

            // DOCTOR-ACCESS-SINGLE-SESSION-BRANCH-LOCK-1 — the branch-cover and
            // home-branch tier for a doctor's permanent home branch and for
            // temporary branch cover.
            //
            // OWNER DECISION, 2026-09-11: `manage_doctor_branch_locks` IS
            // GRANTED HERE. Super Admin and Supervisor RME may BOTH file a
            // temporary branch cover, and both may approve one. The earlier
            // shape — withholding `manage_` so that only Super Admin could file
            // — made the maker tier a single-occupant tier and coupled the
            // workflow to how the estate happens to be staffed today.
            //
            // SEPARATION OF DUTIES IS THEREFORE ACTOR-BASED, NEVER ROLE-BASED.
            // The invariant is `requester_user_id !== approving user id`, and it
            // is enforced inside the approval transaction after the doctor row
            // is locked (DoctorBranchLockApprovalService::lockPendingRequest()
            // and DoctorBranchCoverApprovalService::lockPendingCover()) — NOT by
            // which permissions this seeder hands out, and NOT only in a policy,
            // because the single global Gate::before returns true for a Super
            // Admin before any policy method runs, so for that actor every
            // permission check here and in the policies is skipped entirely.
            //
            // Nothing here says "Super Admin is the maker" or "Supervisor RME is
            // the checker". Either tier may be either party on any given row,
            // provided the two parties are two different accounts.
            //
            // `release_doctor_session_leases` ends a LOGIN SESSION only: no
            // device, no DoctorDeviceAuthorization and no WebAuthn credential is
            // revoked (ruling P17). It rides with the approver tier by intent,
            // but stays a separate grant so it can be audited and withdrawn on
            // its own.
            //
            // Super Admin needs no entry: it is synced from the full permission
            // list via '*' below. No other role gets any of these four.
            'view_doctor_branch_locks',
            'manage_doctor_branch_locks',
            'approve_doctor_branch_locks',
            'release_doctor_session_leases',
            // Break-glass: the same role that already decides doctor access and may
            // end a doctor's session. Owner is deliberately NOT given it — an
            // emergency path nobody reachable can operate is not an emergency path.
            'grant_doctor_break_glass_access',
        ],
        // Sprint 23 Phase 23.5 — Dedicated separated RME report viewers
        'Laporan Pasien RME' => [
            'view dashboard',
            'view_rme_patient_reports',
        ],
        'Laporan Pembayaran RME' => [
            'view dashboard',
            'view_rme_payment_reports',
        ],
        // FEATURE-FINANCE-KLINIK-DATA-ANALYST-ROLES-1 (rule 186) — two
        // INDEPENDENT read-only oversight roles. They start with an identical
        // permission set (OVERSIGHT_INITIAL_PERMISSIONS) but are separate role
        // records, so each can later diverge without touching the other.
        //
        // `Finance Klinik` is NOT the existing `Finance` role above: that one
        // belongs to LABORATORY billing and holds write permissions; it is
        // deliberately left exactly as it was.
        //
        // Neither role holds `view dashboard` (the Owner/branch dashboard),
        // `view_clinic_visits`, `manage_*`, `view_rme_consents` or any KTP /
        // legacy-governance permission. Everything they reach goes through the
        // dedicated GET-only oversight module and its own branch scope.
        'Finance Klinik' => self::OVERSIGHT_INITIAL_PERMISSIONS,
        'Data Analyst' => self::OVERSIGHT_INITIAL_PERMISSIONS,
    ];

    /**
     * FEATURE-FINANCE-KLINIK-DATA-ANALYST-ROLES-1 — the initial (identical)
     * permission set of the two oversight roles. A shared starting point only:
     * RoleSeeder assigns it to two separate role rows, so a later change to one
     * role's permissions never reaches the other.
     */
    public const OVERSIGHT_INITIAL_PERMISSIONS = [
        'view_finance_analytics_dashboard',
        'view_clinical_records_readonly',
        'view_operational_monitoring',
        'export_oversight_data',
        // FEATURE-RME-INVOICE-CORRECTION-RECEIPT-FOUNDATION-1 (rule 190) — the
        // BILLING CORRECTION oversight area (owner-approved scope, audit §16):
        // read the correction list and history, print/export through the
        // existing export_oversight_data. No correction mutation of any kind.
        'view_billing_correction_oversight',
    ];

    /**
     * FIX-ADMIN-LAB-LAB-ONLY-ACCESS — the non-Lab permissions that were historically
     * granted to Admin Lab and are now revoked. Kept as a canonical list so the
     * `rbac:admin-lab-lab-only-audit` command can strip these from any live Admin Lab
     * account (direct or role-inherited) without guessing. These permission
     * DEFINITIONS remain in PermissionSeeder — they are still used by other roles;
     * only Admin Lab's grant of them is removed.
     */
    public const ADMIN_LAB_REVOKED_NON_LAB = [
        'view dashboard',
        'view_branch_dashboard',
        'manage master data',
        'manage clinics',
        'manage doctors',
        'manage patients',
        'view_clinic_master_data',
        'manage_clinic_master_data',
        'view_clinic_visits',
        'manage_clinic_visits',
        'manage_rme_billing',
        'manage_inventory',
        'view_inventory',
        'view_inventory_executive_dashboard',
        'view_inventory_cross_branch_analytics',
        'view_inventory_activity_log',
        'download_stock_transfer_checklist',
        'approve_inventory_purchase_request',
        'approve_inventory_purchase_order',
    ];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::ROLE_PERMISSIONS as $roleName => $permissions) {
            $role = Role::firstOrCreate([
                'name' => $roleName,
                'guard_name' => 'web',
            ]);

            $role->syncPermissions(self::grantsFor($permissions));
        }
    }

    /**
     * The permissions a ROLE_PERMISSIONS entry actually grants: '*' is every seeded
     * permission except NO_ROLE_PERMISSIONS. The one expansion of '*' — the seeder,
     * the access-control seed snapshot and its tests all read it here.
     *
     * @param  '*'|list<string>  $declared
     * @return list<string>
     */
    public static function grantsFor(string|array $declared): array
    {
        if ($declared === '*') {
            return array_values(array_diff(array_unique(PermissionSeeder::PERMISSIONS), self::NO_ROLE_PERMISSIONS));
        }

        return array_values($declared);
    }
}
