<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class PermissionSeeder extends Seeder
{
    /**
     * Initial permission set for Sprint 0 (Foundation).
     *
     * Kept intentionally minimal/coarse-grained. Fine-grained permissions are
     * introduced alongside their features in later sprints.
     */
    public const PERMISSIONS = [
        'view dashboard',
        'manage users',
        'manage roles',
        'manage permissions',
        'manage master data',
        'manage clinics',
        'manage doctors',
        'manage patients',
        // SECURITY-PATIENT-KTP-ARCHIVE-BRANCH-ISOLATION-1 — read a stored KTP
        // card captured at ANY branch. Granted to NO role: Super Admin holds it
        // through '*', anyone else (e.g. one Supervisor RME account) only by an
        // explicit per-account assignment. Without it, KTP access is confined to
        // the operator's server-resolved working branch.
        'view_cross_branch_patient_ktp_documents',
        'manage lab services',
        'manage technicians',
        // Sprint 3 — Lab Order (underscore convention per sprint_3_technical_design.md)
        'manage_lab_orders',
        'view_lab_orders',
        'create_lab_orders',
        'update_lab_orders',
        'cancel_lab_orders',
        // LAB-WORKFLOW-V2 Phase 2 — Cabang lab request + courier pickup
        'create_lab_branch_requests',
        'manage_lab_pickups',
        // Sprint 4 — Production Workflow
        'manage_production',
        'view_production',
        'assign_technicians',
        'reassign_technicians',
        'start_production_work',
        'pause_production_work',
        'resume_production_work',
        'complete_production_work',
        'send_to_qc',
        // Sprint 5 — Quality Control
        'manage_quality_control',
        'view_quality_control',
        'start_qc',
        'pass_qc',
        'reject_qc',
        'request_remake',
        'update_qc_checklist',
        'upload_qc_evidence',
        // Sprint 6 - Delivery & POD
        'manage_delivery',
        'view_delivery',
        'create_delivery',
        'assign_courier',
        'start_delivery',
        'mark_delivered',
        'complete_delivery',
        'upload_pod',
        // Sprint 7 - Invoice & Payment
        'manage_invoice',
        'view_invoice',
        'create_invoice',
        'issue_invoice',
        'void_invoice',
        'manage_payment',
        'view_payment',
        'create_payment',
        // Sprint 8 - Reporting & Dashboard
        'manage_report',
        'view_dashboard',
        'view_order_report',
        'view_production_report',
        'view_qc_report',
        'view_delivery_report',
        // LAB-PROD-2 — Operational Analytics & KPI (read-only)
        'view_lab_operational_analytics',
        'view_own_lab_operational_analytics',
        // LAB-PROD-3 — Technician Capacity Planning
        'view_lab_technician_capacity',
        'view_own_lab_technician_capacity',
        'manage_lab_technician_capacity',
        'export_lab_technician_capacity',
        'view_invoice_report',
        'view_payment_report',
        'export_report',
        // Sprint 12 - Inventory Core
        'manage_inventory',
        'view_inventory',
        // Sprint 13+ - Inventory granular permissions (role assignment UI)
        'view_stock_opname',
        'manage_stock_opname',
        'view_inventory_batch_lot',
        'manage_inventory_batch_lot',
        'view_stock_alert',
        'manage_stock_alert',
        'view_inventory_analytics',
        'manage_inventory_analytics',
        'view_inventory_executive_dashboard',
        'view_inventory_cross_branch_analytics',
        'view_inventory_activity_log',
        'view_stock_transfer',
        'manage_stock_transfer',
        'download_stock_transfer_checklist',
        // Sprint 16.1 - Purchase Request
        'approve_inventory_purchase_request',
        'view_purchase_request',
        'manage_purchase_request',
        // Sprint 16.2 - Purchase Order
        'approve_inventory_purchase_order',
        'view_purchase_order',
        'manage_purchase_order',
        // Sprint 16.3 - Goods Receipt
        'view_goods_receipt',
        'manage_goods_receipt',
        // Sprint 19 - Clinic Master Data
        'view_clinic_master_data',
        'manage_clinic_master_data',
        // Sprint 20 - RME: Clinic Visit Queue
        'view_clinic_visits',
        'manage_clinic_visits',
        // FIX-CLINIC-OPS-BRANCH-CONTEXT-WA-1 (FIX-05) — "Selesai Pemeriksaan".
        // Separated from manage_clinic_visits so the front office keeps
        // registration and room placement while only clinically responsible
        // roles may close a doctor's examination and hand it to the cashier.
        'complete_rme_examination',
        // FIX-CLINIC-OPS-BRANCH-CONTEXT-WA-1 (FIX-02) — hand a prescription to
        // the patient over the official WhatsApp Business Platform.
        'send_prescription_whatsapp',
        // FIX-RME-CONSENT-WORKFLOW-PRINT-UX-2 / FIX-01 — signed PERSETUJUAN
        // TINDAKAN MEDIS. Separated from manage_clinic_visits on purpose: the
        // consent is captured at the cashier, and Kasir holds only
        // view_clinic_visits, so reusing a clinic-visit management permission
        // would 403 exactly the role that has to complete the payment.
        'view_rme_consents',
        'manage_rme_consents',
        // DMS-RME-COMPREHENSIVE-CLOSURE-1 (OD-5-8) — the supervised consent void.
        // Its own permission, never the signing one (Supervisor RME only).
        'void_rme_consents',
        // DMS memo M1.1–M1.3, PR1 (rule 241 §1) — the treating doctor's
        // countersignature on the PTM (Doctor only; identity decided in the service).
        'countersign_rme_consents',
        // RME-PREVISIT-CONSENT-GATE-1 (OD-PVC-12) — the pre-visit General Consent
        // ("Persetujuan Umum"), a different document from the PTM: capture it at
        // registration, and read its status and document. The void reuses
        // void_rme_consents (supervised). Policy and service decide again.
        'manage_registration_consents',
        'view_registration_consents',
        // DMS-RME-COMPREHENSIVE-CLOSURE-1 memo M3.3 (rule 240 §6) — the supervised
        // amendment of a final sheet or finalized odontogram. Request: Doctor (the
        // service further binds the doctor of record or the finalizer). Approve:
        // Supervisor RME, never on their own request, nor as the doctor of record or
        // the finalizer of the record (creator ≠ approver).
        'request_rme_amendments',
        'approve_rme_amendments',
        // DMS memo M4.4 / M1.x, PTM PR4 (rule 242) — clinical photos behind the
        // risky flag rme.clinical_photos (OFF). Upload: Doctor and Perawat (the
        // service allowlist binds every other role, Super Admin included). Read:
        // Doctor, Perawat, Supervisor RME; never Front Office, Kasir or Admin Klinik.
        'upload_rme_clinical_photos',
        'view_rme_clinical_photos',
        // PTM PR4b (rule 242 §9) — the supervised void of a clinical photo (Supervisor
        // RME; never the uploader, decided in the service).
        'void_rme_clinical_photos',
        // Sprint 20 Phase 1.10 — RME Cashier Billing
        'manage_rme_billing',
        // Sprint 58.6 — Doctor/Perawat treatment room worklist
        'view_treatment_worklist',
        // Sprint 22 Phase 22.1 — Pilot dashboard hardening
        'view_owner_dashboard',
        'view_branch_dashboard',
        // Sprint 23 Phase 23.5 — Separated RME report access
        'view_rme_patient_reports',
        'view_rme_payment_reports',
        // FIX-PRE-68-45 Scope C — Doctor Performance / Income report. Executive
        // tier sees all doctors; own tier is a linked doctor scoped to self.
        'view_doctor_performance_report',
        'view_own_doctor_performance_report',

        // FEATURE-DOCTOR-ACCOUNT-PERFORMANCE-INCOME-LINKAGE-1 — deciding which login
        // account represents which doctor is narrower than doctor master-data
        // maintenance, because a wrong link exposes another doctor's income.
        'manage_doctor_account_links',
        // Sprint 23 Phase 23.7 — Master Data Cabang (RME + Inventory branches)
        'view_branch_master_data',
        'manage_branch_master_data',
        'manage lab orders',
        'manage assignments',
        'manage qc',
        'manage deliveries',
        'manage invoices',
        'manage payments',
        'view reports',
        // ENT-7 — Developer Assistance Console (Super Admin only by default)
        'view_developer_console',
        // FEATURE-DOCTOR-TRUSTED-ANDROID-DEVICE-LOCK-1 Phase 2 — Device Dokter.
        // Security-administration surface for the clinic device registry.
        // Granted to NO role in RoleSeeder: only Super Admin reaches it via
        // the global Gate::before, exactly like view_developer_console.
        'view_doctor_devices',
        'manage_doctor_devices',
        // DAENGTISIAMS-SUNU-FINAL-RELEASE-CANDIDATE-1 / D11 — open the
        // new-device registration workflow without opening the trust decision.
        //
        // A THIRD authority, deliberately weaker than `manage_doctor_devices`:
        // it may FILE a new tablet into the registry and read the list, and
        // nothing else. It cannot enrol a WebAuthn credential, cannot approve
        // a filed device into service, cannot disable, reactivate or revoke.
        //
        // Safe because a filed row lands PENDING_APPROVAL, and the login gate
        // opens with a strict allowlist (`if (! $device->isActive())` in
        // DoctorAppLoginGate::deviceProofDenyReason), so a pending row is
        // refused at the first check for BOTH the Android-keystore and the
        // WebAuthn proof. Filing a device therefore grants no access to
        // anyone; only a Super Admin's approval does.
        'register_doctor_devices',
        // REVISION-DOCTOR-AUTO-DEVICE-APPROVAL-APP-ONLY-LOGIN-1 —
        // Approval → Approval Device Dokter.
        //
        // A SEPARATE authority from the device registry above: this is the
        // operational "may this doctor use this device?" inbox, not physical
        // hardware security administration. RoleSeeder grants BOTH to
        // Supervisor RME (and to no other role); Super Admin reaches them via
        // the global Gate::before, as with every permission.
        'view_doctor_device_authorizations',
        'manage_doctor_device_authorizations',
        // DOCTOR-ACCESS-SINGLE-SESSION-BRANCH-LOCK-1 — a doctor's permanent home
        // branch, temporary branch cover, and the approver's lease-release
        // action. Kept contiguous with the doctor-device family above because
        // they are the same estate: who a clinician is, where they may work,
        // and on what device.
        //
        // FOUR permissions, not one, because filing and deciding must be
        // separate grants: `manage_` files a request or a cover, `approve_`
        // decides it. RoleSeeder gives Supervisor RME the second and
        // deliberately NOT the first, so the approver of a branch move is never
        // also the person who proposed it. The policies enforce the same split
        // (DoctorBranchLockRequestPolicy::create vs ::decide) and the approval
        // services re-enforce it inside the transaction, because Gate::before
        // returns true for Super Admin before any policy method runs.
        //
        // `release_doctor_session_leases` is separate again (ruling P17): it
        // ends a LOGIN SESSION and nothing else — no device, no authorization
        // and no WebAuthn credential is touched — so it is granted to exactly
        // the approver tier while staying separately auditable.
        'view_doctor_branch_locks',
        'manage_doctor_branch_locks',
        'approve_doctor_branch_locks',
        'release_doctor_session_leases',
        // REVISION-DOCTOR-PWA-WEBAUTHN-ONLY-ACCESS-1 Stage 2. Deliberately its
        // OWN permission and not folded into manage_doctor_device_authorizations:
        // admitting a doctor with NO device proof is a strictly stronger act than
        // authorizing a device, and reusing that permission would have silently
        // granted the bypass to everyone who already holds it.
        'grant_doctor_break_glass_access',
        // SATUSEHAT-1 — Readiness foundation & controlled submission filter.
        // Separate view/review/send + mapping/settings governance permissions.
        // send is intentionally very restricted (no auto-send exists yet).
        'view_satusehat_submissions',
        'review_satusehat_submissions',
        'send_satusehat_submissions',
        'manage_satusehat_mappings',
        'manage_satusehat_settings',
        // SATUSEHAT-4A — credential-independent operational readiness &
        // data-quality workspace. Waivers deliberately have their own
        // permission (hard issues can never be waived at all).
        'view_satusehat_readiness',
        'manage_satusehat_remediation',
        'manage_satusehat_readiness_waivers',
        'manage_structured_diagnoses',
        // SATUSEHAT-4B — structured diagnosis adoption & clinical terminology
        // rollout. Terminology review is separated from master data entry
        // (separation of duties); rollout configuration and the emergency
        // override each have a dedicated permission.
        'review_clinical_terminology',
        'configure_diagnosis_rollout',
        'view_diagnosis_adoption',
        'override_diagnosis_requirement',
        // SATUSEHAT-4C — branch readiness remediation & internal pilot
        // operations. Branch remediation, pilot configuration, pilot approval,
        // and rehearsal each have a dedicated permission (least privilege).
        // NONE of these grant external send / production activation.
        'view_satusehat_branch_readiness',
        'manage_satusehat_branch_remediation',
        'configure_satusehat_internal_pilot',
        'approve_satusehat_internal_pilot',
        'run_satusehat_pilot_rehearsal',
        'view_satusehat_pilot_metrics',

        // SATUSEHAT-4D — multi-branch readiness scale-up & operational governance.
        // Credential-independent; NONE grant external send / production.
        'view_satusehat_multi_branch_readiness',
        'view_satusehat_executive_readiness',
        'manage_satusehat_rollout_waves',
        'approve_satusehat_rollout_wave',
        'promote_satusehat_branch',
        'manage_satusehat_change_control',
        'record_satusehat_uat_signoff',

        // LEGACY-RME-PDF-1A — legacy (historical) RME PDF archive.
        // Deliberately granted to NO role by default: the archive is operated by
        // Super Admin from Master Data RME (Super Admin passes via Gate::before).
        // A later sprint may grant them explicitly once the runtime ships.
        'view_legacy_rme_imports',
        'create_legacy_rme_imports',
        'review_legacy_rme_imports',
        'publish_legacy_rme_imports',
        'void_legacy_rme_imports',

        // REVISION-LEGACY-VISIT-BOUND-PREVERIFIED-INGESTION-1 — verify the
        // historical DATES on a legacy document at the point of a real visit.
        //
        // NARROW ON PURPOSE. It grants exactly one new thing: the right to
        // attest, at a real visit, that the dates entered match the source
        // document — so the downstream checker never re-enters them. It does
        // NOT grant review, publish or void, and it creates no path to any of
        // them: LEGACY-RME-SOD-1 stays armed and the uploader still cannot
        // certify their own document.
        //
        // Granted to the two front-desk roles that ALREADY hold
        // create_legacy_*_imports (Admin Klinik, Front Office), so the cohort
        // that can file a document is exactly the cohort that can attest its
        // dates. No role gains the ability to file anything it could not file
        // before.
        'verify_legacy_dates_at_ingestion',

        // LEGACY-RME-PDF-1D — clinical READ of a published archive.
        //
        // A separate permission on purpose. The five above are the INTAKE side
        // (upload, review, publish, retract) held by the Super Admin operator;
        // granting one of them to a doctor just so the archive is readable
        // would hand out archive management with it. This one grants reading
        // and nothing else, and it is deliberately NOT in
        // LegacyRmeWorkspaceScope::GOVERNANCE_PERMISSIONS, so its holder stays
        // pinned to their own BranchContext branch instead of widening to
        // every RME branch.
        'view_legacy_rme_archive',

        // LEGACY-RME-PDF-ROLL-4 — migration OPERATIONS (the rollout control
        // plane), deliberately separate from the import lifecycle above.
        //
        // Running a wave is a governance duty, not an intake duty. Keeping them
        // apart lets an owner read the operational picture — counts, quota,
        // backlog, reconciliation — without gaining any ability to upload,
        // review or publish a clinical document, and conversely lets an intake
        // operator do their job without being able to open a branch or close a
        // wave.
        //
        // `approve` is split from `manage` so separation of duties has
        // something to enforce: with `require_separate_approver` on, the
        // approver must also differ from the wave's creator.
        //
        // Granted to NO role by default, like the 1A set: the pilot is operated
        // by Super Admin (who passes via Gate::before), and widening this is an
        // explicit later decision rather than a side effect of shipping.
        'view_legacy_rme_migration_operations',
        'manage_legacy_rme_migration_operations',
        'approve_legacy_rme_migration_wave',

        // FIX-04b — legacy (historical) ODONTOGRAM chart archive.
        //
        // A SEPARATE SET from the legacy RME archive above, on purpose: the two
        // capabilities are independent, and holding one must never imply the
        // other. An operator may be trusted with old RME documents and not with
        // odontogram charts, or the reverse.
        //
        // Granted to NO role by default. The archive is operated by Super Admin
        // from Master Data RME, who passes via the single global Gate::before;
        // widening this to an operational role is an explicit later decision
        // rather than a side effect of shipping the runtime.
        'view_legacy_odontogram_imports',
        'create_legacy_odontogram_imports',
        'review_legacy_odontogram_imports',
        'publish_legacy_odontogram_imports',
        'void_legacy_odontogram_records',

        // Clinical READ of a published odontogram archive.
        //
        // A separate permission on purpose. The five above are the INTAKE side
        // (upload, review, publish, retract); granting one of them to a doctor
        // just so the archive is readable would hand out archive management
        // with it. This one grants reading and nothing else, and it is
        // deliberately NOT in LegacyOdontogramWorkspaceScope::GOVERNANCE_PERMISSIONS,
        // so its holder stays pinned to their own branches instead of widening
        // to every RME branch.
        'view_legacy_odontogram_archive',

        // FEATURE-LEGACY-PATIENT-DOCUMENT-COMPLETENESS-1 — READ the legacy
        // archive completeness report (Kelengkapan Arsip Pasien Legacy).
        //
        // A DEDICATED READ PERMISSION, NOT A REUSED INTAKE ONE. Every branch
        // upload operator holds `view_legacy_*_imports`, so reusing one of
        // those would have decided this page's audience as a side effect of who
        // may upload. This grants reading one report and nothing else: no
        // upload, no review, no publish, no void, no wave governance and no
        // cross-branch management.
        //
        // It is deliberately ABSENT from every GOVERNANCE_PERMISSIONS list, so
        // granting it can never widen a holder's branch scope — the same reason
        // `view_legacy_odontogram_archive` above is kept out of the odontogram
        // workspace scope's governance set.
        'view_legacy_patient_archive_completeness',

        // FEATURE-PATIENT-DUPLICATE-RESOLUTION-MERGE-1 — duplicate patient
        // resolution. Three tiers so separation of duties has something to
        // enforce: an operator may REQUEST a merge, only a reviewer may APPROVE
        // it, and the service additionally refuses an approver who filed the
        // case (Super Admin passes every policy through Gate::before, so that
        // rule cannot live in a policy).
        'view_patient_duplicate_resolution',
        'request_patient_merge',
        'approve_patient_merge',

        // DMS-RME-COMPREHENSIVE-CLOSURE-1 / memo M4.1 (rule 244 §4; plan defaults
        // 1 and 4, owner 2026-11-17) — the ONLY way to store a typed Nomor RM:
        // registering a patient under an old paper-card number (with a written
        // reason, claimed under the branch-year counter lock, audited without
        // the number) and committing a legacy patient CSV batch. Granted to
        // Supervisor RME only; Super Admin holds it through '*'. Everyone else
        // gets the automatic number.
        'register_patient_paper_card_rm',
        // Rule 244 §4.3 (PR-3b; owner decision 2026-11-17, "PAPER-CARD REASON:
        // store text, restricted") — READ the stored paper-card reason code and
        // note, branch-scoped, on a private no-store page. Supervisor RME and
        // Owner only; Super Admin through '*'. Entering the reason stays with
        // register_patient_paper_card_rm. No write: the rows are immutable.
        'view_patient_rm_paper_card_reasons',
        // Memo M4.2 (rule 244 §5.3; plan default 2, owner 2026-11-17 "a controlled
        // exception for patients without a phone") — register a NEW patient with
        // neither a phone nor a WhatsApp number, with a reason code (a note for
        // LAINNYA), audited with ids and the code only and closed once a number
        // is recorded. Front Office (granted through Admin Klinik, its half, so
        // the union stays exact); Super Admin through '*'.
        'register_patient_without_phone',

        // FEATURE-FINANCE-KLINIK-DATA-ANALYST-ROLES-1 (rule 186) — the
        // read-only cross-branch OVERSIGHT surface used by the Finance Klinik
        // and Data Analyst roles. Four cohesive permissions, so the two roles
        // can later diverge along a real boundary (e.g. a Data Analyst kept on
        // the dashboard but withdrawn from identified clinical records):
        //
        //   view_finance_analytics_dashboard — the five-KPI dashboard + JSON feed
        //   view_clinical_records_readonly   — native + PUBLISHED legacy RME and
        //                                      odontogram, every RME branch
        //   view_operational_monitoring      — dental rooms, patients/billed
        //                                      treatments per room, queues
        //   export_oversight_data            — print / PDF / CSV of whatever
        //                                      the holder may already VIEW
        //
        // These are READ permissions of the oversight module ONLY. They grant
        // no mutation anywhere, they are NOT reused by any existing route or
        // policy, and they are deliberately absent from every legacy
        // GOVERNANCE_PERMISSIONS list (rules 173/174) — the oversight module
        // carries its own branch scope instead of widening a shared one.
        'view_finance_analytics_dashboard',
        'view_clinical_records_readonly',
        'view_operational_monitoring',
        'export_oversight_data',

        // FEATURE-RME-INVOICE-CORRECTION-RECEIPT-FOUNDATION-1 (rule 190) — RME
        // invoice correction. Three SEPARATE operational capabilities so the
        // owner's authority decision (D1) can be expressed exactly. NONE of
        // them is granted to any role here (Super Admin holds them through
        // RoleSeeder's '*'); `manage_rme_billing` grants none of them, and
        // holding `approve` never lets an account decide its own request
        // (enforced in the service, under the invoice row lock).
        //
        //   request_rme_invoice_correction — file / withdraw one's own request
        //   approve_rme_invoice_correction — approve or reject another's request
        //   apply_rme_invoice_correction   — apply an APPROVED correction
        //
        // `view_billing_correction_oversight` is the fifth READ area of the
        // oversight module (BILLING CORRECTION group, rule 186/188 approved
        // scope) — read/print/export only, never a mutation.
        'request_rme_invoice_correction',
        'approve_rme_invoice_correction',
        'apply_rme_invoice_correction',
        'view_billing_correction_oversight',
        // FEATURE-RME-BILLING-REFUND-REQUEST-APPROVAL-1 (Sprint 4/7, rule 215; owner
        // RF-1) — the refund REQUEST and its decision. Never money (settlement is
        // the separate permission below).
        //   request_rme_refund — file / withdraw one's own request (Front Office only)
        //   approve_rme_refund — approve, reject or revoke another's request
        //                        (Supervisor RME, Kepala Cabang; Super Admin via '*')
        // Holding either is necessary, never sufficient: the service also checks
        // the role and its server-resolved branch scope, and maker != checker.
        'request_rme_refund',
        'approve_rme_refund',
        // FEATURE-RME-REFUND-SETTLEMENT-1 (Sprint 5/7, rule 216; owner RF-9/RF-10)
        // — record that an APPROVED refund was actually paid out. Granted to NO
        // operational role (the Owner has not appointed the settler role; Super
        // Admin holds it through '*'). Necessary, never sufficient: the account
        // must also be explicitly designated for the branch in
        // config/rme_refund_settlement.php (ships EMPTY) and is never the
        // request's approver.
        'settle_rme_refund',
        // IMPLEMENTATION-RME-BILLING-DISPUTE-ESCALATION-OPS-OQ-1 (owner OPS-OQ-1,
        // rule 203) — billing disputes. REPORTING reuses manage_rme_billing (the
        // accounts that could collect a known-wrong amount are the ones that can
        // stop it). REVIEW (take into review, escalate to the Owner, resolve) is
        // granted to NO operational role — Super Admin holds it through '*'; the
        // branch-level reviewer is answered by OPS-OQ-1a (rule 204): an explicit
        // per-account, per-branch DESIGNATION, never a role. VIEW is read-only
        // queue visibility (Owner). None of them grants any power over an
        // invoice's amount, status, payment, correction or refund.
        'review_rme_billing_disputes',
        'view_rme_billing_disputes',
        // HARDENING-RME-BILLING-DISPUTE-BRANCH-REVIEWER-CONTROL-PAYMENT-1 (owner
        // OPS-OQ-1a, rule 204) — designate and revoke branch billing dispute
        // reviewers. Granted to NO operational role: Super Admin holds it through
        // '*'. It grants no dispute, invoice or payment power by itself.
        'manage_rme_billing_dispute_reviewers',
        // FEATURE-RME-BRANCH-TARIFF-AUTHORITY-1 (owner D21, rule 192) — the two
        // SPECIFIC authorizations a strict-mode price exception needs. Granted
        // to NO role: the exception approver (D21b) is undecided. Necessary but
        // not sufficient — exceptions are also switched off in
        // config/rme_tariff_authority.php until D21b–D21f are decided, which
        // keeps them closed for Super Admin's wildcard too.
        'override_rme_tariff_price',
        'authorize_rme_tariff_discount',
    ];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::PERMISSIONS as $permission) {
            Permission::firstOrCreate([
                'name' => $permission,
                'guard_name' => 'web',
            ]);
        }
    }
}
