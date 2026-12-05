<?php

use App\Modules\Branch\Models\Branch;
use Database\Seeders\BranchSeeder;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    seedAccessControl();
    test()->seed(BranchSeeder::class);
    $this->branch = Branch::where('code', Branch::MAIN_CODE)->firstOrFail();
});

/**
 * Every permission that gates an RME route. Supervisor RME must hold all of them.
 */
const SUPERVISOR_RME_PERMISSIONS = [
    'view dashboard',
    'manage patients',
    // FEATURE-PATIENT-DUPLICATE-RESOLUTION-MERGE-1 — reviewer of patient merges.
    'view_patient_duplicate_resolution',
    'request_patient_merge',
    'approve_patient_merge',
    // DMS-RME-COMPREHENSIVE-CLOSURE-1 / memo M4.1 (rule 244 §4, plan defaults 1
    // and 4) — old paper-card Nomor RM and the legacy patient CSV commit.
    'register_patient_paper_card_rm',
    // Rule 244 §4.3 (PR-3b) — read the stored paper-card reason and note.
    'view_patient_rm_paper_card_reasons',
    'view_clinic_visits',
    'manage_clinic_visits',
    'complete_rme_examination',
    'send_prescription_whatsapp',
    'view_treatment_worklist',
    'manage_rme_billing',
    'view_rme_patient_reports',
    'view_rme_payment_reports',
    // FIX-PRE-68-45 Scope C — Supervisor RME (executive) sees doctor income.
    'view_doctor_performance_report',
    // REVISION-DOCTOR-AUTO-DEVICE-APPROVAL-APP-ONLY-LOGIN-1 — the operational
    // approver for "may this doctor use this device?". Note the two that are
    // deliberately NOT here: `view_doctor_devices` and `manage_doctor_devices`.
    // Deciding doctor access is not the same authority as administering the
    // physical device estate, and this exact-list pin is what keeps them apart.
    'view_doctor_device_authorizations',
    'manage_doctor_device_authorizations',
    // DAENGTISIAMS-SUNU-FINAL-RELEASE-CANDIDATE-1 / D11 — the FILING authority,
    // so a replacement tablet no longer waits on a Super Admin to be typed in.
    //
    // The split described immediately above SURVIVES this addition, and that is
    // the whole reason it is a third permission instead of a widening of the
    // two named there. What this grants is the right to file a tablet as
    // PENDING_APPROVAL — a status the login gate refuses at its first check
    // (`if (! $device->isActive())` in DoctorAppLoginGate::deviceProofDenyReason).
    // Admitting that tablet, enrolling its credential, editing it, disabling,
    // reactivating, revoking it, and approving an Android pairing code ALL
    // remain `manage_doctor_devices`, which is still absent from this list.
    // Two parties are therefore still required before any tablet is trusted.
    'register_doctor_devices',
    // SATUSEHAT-1 — RME operational owner of the controlled submission filter
    // + mapping/identifier governance. (The exact-list pin below was stale
    // since SATUSEHAT-1; repinned in SATUSEHAT-4A.)
    'view_satusehat_submissions',
    'review_satusehat_submissions',
    'send_satusehat_submissions',
    'manage_satusehat_mappings',
    'manage_satusehat_settings',
    // SATUSEHAT-4A — readiness/data-quality workspace ownership.
    'view_satusehat_readiness',
    'manage_satusehat_remediation',
    'manage_satusehat_readiness_waivers',
    'manage_structured_diagnoses',
    // SATUSEHAT-4B — terminology reviewer + rollout owner + adoption analytics
    // + emergency override authority (separation of duties stays server-side).
    'review_clinical_terminology',
    'configure_diagnosis_rollout',
    'view_diagnosis_adoption',
    'override_diagnosis_requirement',
    // SATUSEHAT-4C — RME operational owner of branch readiness & internal pilot.
    'view_satusehat_branch_readiness',
    'manage_satusehat_branch_remediation',
    'configure_satusehat_internal_pilot',
    'approve_satusehat_internal_pilot',
    'run_satusehat_pilot_rehearsal',
    'view_satusehat_pilot_metrics',
    // SATUSEHAT-4D
    'view_satusehat_multi_branch_readiness',
    'view_satusehat_executive_readiness',
    'manage_satusehat_rollout_waves',
    'approve_satusehat_rollout_wave',
    'promote_satusehat_branch',
    'manage_satusehat_change_control',
    'record_satusehat_uat_signoff',
    // LEGACY-RME-PDF-ROLL-4-WAVE-1 — the checker half of the legacy archive
    // maker-checker pair, plus wave approval authority. Note what is absent:
    // `create_legacy_rme_imports` (that is the intake operator's) and
    // `manage_legacy_rme_migration_operations` (a wave creator may not also
    // approve their own wave). Both omissions are load-bearing.
    'view_legacy_rme_imports',
    'review_legacy_rme_imports',
    'publish_legacy_rme_imports',
    'view_legacy_rme_migration_operations',
    'approve_legacy_rme_migration_wave',
    // FEATURE-LEGACY-IMPORT-HUB-1 — the checker half of the legacy ODONTOGRAM
    // archive, mirroring the legacy RME pair immediately above. The same two
    // omissions are load-bearing here: `create_legacy_odontogram_imports` (that
    // is the intake operator's, so this tier cannot review its own filing) and
    // `void_legacy_odontogram_records` (retracting published clinical evidence
    // is heavier than publishing it and stays with Super Admin).
    'view_legacy_odontogram_imports',
    'review_legacy_odontogram_imports',
    'publish_legacy_odontogram_imports',
    // FEATURE-LEGACY-PATIENT-DOCUMENT-COMPLETENESS-1 — read-only legacy archive
    // completeness report. Grants no upload, review, publish or void, and is
    // absent from every GOVERNANCE_PERMISSIONS list so it widens no scope.
    'view_legacy_patient_archive_completeness',
    // FIX-RME-CONSENT-WORKFLOW-PRINT-UX-2 / FIX-01 — capture and read the signed
    // PERSETUJUAN TINDAKAN MEDIS that gates RME payment. Supervisor RME holds the
    // full RME operational surface, so it holds both; the same pair also goes to
    // Doctor, Kasir and Admin Klinik, which this exact-list pin does not cover.
    'view_rme_consents',
    'manage_rme_consents',
    // DMS-RME-COMPREHENSIVE-CLOSURE-1 (OD-5-8) — the supervised consent void.
    'void_rme_consents',
    // RME-PREVISIT-CONSENT-GATE-1 PR-D (OD-PVC-12) — the pre-visit General Consent,
    // capture (fallback) and status; its void is `void_rme_consents` above.
    'manage_registration_consents',
    'view_registration_consents',
    // DMS-RME-COMPREHENSIVE-CLOSURE-1 memo M3.3 (rule 240 §6) — the checker of a
    // supervised amendment of a final record. Deliberately NOT request_rme_amendments:
    // this tier never files an amendment, and the service refuses it as the
    // requester, the doctor of record or the finalizer of the record it decides.
    'approve_rme_amendments',
    // DMS memo M4.4 / M1.x, PTM PR4 (rule 242) — READ clinical photos (flag OFF)
    // and the supervised void (PR4b, §9); upload stays Doctor and Perawat.
    'view_rme_clinical_photos',
    'void_rme_clinical_photos',
    // DOCTOR-ACCESS-SINGLE-SESSION-BRANCH-LOCK-1 — doctor home-branch
    // assignment/transfer and temporary branch cover, plus the manual session
    // release that ends a login session and nothing else.
    //
    // OWNER DECISION, 2026-09-11: `manage_doctor_branch_locks` IS in this list.
    // Super Admin and Supervisor RME may BOTH file a cover and BOTH approve one,
    // so this tier holds `manage_` and `approve_` together on purpose. That is
    // NOT a maker-checker regression: the separation is ACTOR-based, enforced
    // inside the approval transaction as `requester_user_id !== approver id`
    // (DoctorBranchLockApprovalService::lockPendingRequest() and
    // DoctorBranchCoverApprovalService::lockPendingCover()), and it therefore
    // also binds a Super Admin, for whom the single global Gate::before skips
    // every permission check this list describes.
    'view_doctor_branch_locks',
    'manage_doctor_branch_locks',
    'approve_doctor_branch_locks',
    'release_doctor_session_leases',
    // REVISION-DOCTOR-PWA-WEBAUTHN-ONLY-ACCESS-1 Stage 2 — break-glass. Its own
    // permission rather than a reuse of manage_doctor_device_authorizations,
    // because admitting a doctor with NO device proof is a strictly stronger
    // act than authorizing a device.
    'grant_doctor_break_glass_access',
    // FEATURE-RME-BILLING-REFUND-REQUEST-APPROVAL-1 (owner RF-1, 2026-10-31) — refund
    // REVIEW within its authorized scope. Never the maker: no request_rme_refund.
    'approve_rme_refund',
];

it('creates the Supervisor RME role after seeding', function () {
    expect(Role::where('name', 'Supervisor RME')->where('guard_name', 'web')->exists())->toBeTrue();
});

it('is idempotent — re-running the seeder keeps a single role with the same permissions', function () {
    seedAccessControl();
    seedAccessControl();

    expect(Role::where('name', 'Supervisor RME')->count())->toBe(1);

    $role = Role::findByName('Supervisor RME');

    expect($role->permissions->pluck('name')->sort()->values()->all())
        ->toBe(collect(SUPERVISOR_RME_PERMISSIONS)->sort()->values()->all());
});

it('grants Supervisor RME every RME-related permission', function () {
    $role = Role::findByName('Supervisor RME');

    foreach (SUPERVISOR_RME_PERMISSIONS as $permission) {
        expect($role->hasPermissionTo($permission))->toBeTrue("missing RME permission: {$permission}");
    }
});

it('does not grant Supervisor RME unrelated Lab module permissions', function () {
    $role = Role::findByName('Supervisor RME');

    foreach (['view_lab_orders', 'manage_lab_orders', 'create_lab_orders', 'manage_production', 'manage_quality_control'] as $permission) {
        expect($role->hasPermissionTo($permission))->toBeFalse("unexpected lab permission: {$permission}");
    }
});

it('does not grant Supervisor RME unrelated Inventory or Procurement permissions', function () {
    $role = Role::findByName('Supervisor RME');

    foreach (['view_inventory', 'manage_inventory', 'view_inventory_executive_dashboard', 'manage_purchase_request', 'manage_purchase_order', 'manage_goods_receipt'] as $permission) {
        expect($role->hasPermissionTo($permission))->toBeFalse("unexpected inventory/procurement permission: {$permission}");
    }
});

it('does not grant Supervisor RME Access Control, Owner dashboard, or branch master data', function () {
    $role = Role::findByName('Supervisor RME');

    foreach (['manage users', 'manage roles', 'manage permissions', 'view_owner_dashboard', 'manage_branch_master_data'] as $permission) {
        expect($role->hasPermissionTo($permission))->toBeFalse("unexpected admin permission: {$permission}");
    }
});

it('lets a Supervisor RME user reach representative RME pages', function () {
    $user = userInRole('Supervisor RME');

    $this->actingAs($user)->get(route('rme.dashboard'))->assertOk();
    $this->actingAs($user)->get(route('rme.visits.index'))->assertOk();
    $this->actingAs($user)->get(route('rme.visits.create'))->assertOk();
    $this->actingAs($user)->get(route('rme.patient-queue.index'))->assertOk();
    $this->actingAs($user)->get(route('rme.treatment-room-worklist.index'))->assertOk();
    $this->actingAs($user)->get(route('rme.medical-records.index'))->assertOk();
    $this->actingAs($user)->get(route('rme.cashier.index'))->assertOk();
    $this->actingAs($user)->get(route('rme.cashier.receivables'))->assertOk();
    $this->actingAs($user)->get(route('rme.reports.patients'))->assertOk();
    $this->actingAs($user)->get(route('rme.reports.payments'))->assertOk();
    $this->actingAs($user)->get(route('settings.patients.index'))->assertOk();
    $this->actingAs($user)->get(route('settings.patients.create'))->assertOk();
    $this->actingAs($user)->get(route('rme.patients.audit'))->assertOk();
});

it('forbids a Supervisor RME user from unrelated Lab and Inventory pages', function () {
    $user = userInRole('Supervisor RME');

    $this->actingAs($user)->get(route('lab-orders.index'))->assertForbidden();
    $this->actingAs($user)->get(route('lab-case-candidates.index'))->assertForbidden();
});
