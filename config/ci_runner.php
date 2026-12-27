<?php

/**
 * CICD-CTRL-3 — Dedicated Self-Hosted CI Runner contract.
 *
 * Read-only registry that declares the self-hosted runner safety contract so
 * App\Support\Cicd\SelfHostedRunnerScanner and
 * App\Services\Foundation\SelfHostedRunnerGovernanceService can verify the
 * Foundation Evidence Gates workflow, the runner health script, and the
 * production-isolation guard honour it — without mutating anything.
 *
 * SAFETY CONTRACT:
 *  - GitHub Actions stays the authoritative CI control plane. A self-hosted
 *    runner adds execution capacity; it never becomes a second source of truth
 *    and never makes CI independent of a GitHub Actions outage.
 *  - The production VPS is NEVER a general CI runner. Deployment stays on its
 *    own boundary (scripts/deploy-vps-runner.sh, executed ON the VPS).
 *  - The runner holds no production environment file, no production database
 *    credential, and no production SSH private key.
 *  - Heavy jobs opt in by an explicit label set; they never inherit a bare
 *    `self-hosted` label that any other runner could satisfy.
 *  - Runner outage must QUEUE a required job, never let it silently pass.
 *  - Falling back to GitHub-hosted is an explicit operator action and must run
 *    an equivalent gate, never a weaker one.
 */
return [
    'sprint' => 'CICD-CTRL-3',

    // Master switch for the CICD-CTRL-3 governance surface.
    'enabled' => (bool) env('CI_RUNNER_GOVERNANCE_ENABLED', true),

    // Files the governance layer inspects. Missing any is a hard FAIL.
    'files' => [
        'ci_workflow' => '.github/workflows/foundation-evidence-gates.yml',
        'deploy_workflow' => '.github/workflows/deploy-vps.yml',
        'runner_health_script' => 'scripts/ci/self-hosted-runner-health.sh',
        'classifier_script' => 'scripts/ci/resolve-gates.sh',
        'ci_runtime_wrapper' => 'scripts/ci/self-hosted-php.sh',
    ],

    // Identity of the dedicated runner. Registration uses exactly this name so
    // an unrelated runner can never silently pick up DaengtisiaMS heavy jobs.
    'runner' => [
        'name' => env('CI_RUNNER_NAME', 'daengtisia-ci-01'),
        'service_user' => env('CI_RUNNER_SERVICE_USER', 'github-runner'),
        'work_folder' => '_work',
    ],

    /*
     * The label set a heavy self-hosted job must target. `daengtisia-ci` is the
     * custom label that makes the target unambiguous — a bare `self-hosted`
     * runs-on is forbidden (see `forbidden_workflow_markers`).
     */
    'required_labels' => [
        'self-hosted',
        'linux',
        'x64',
        'daengtisia-ci',
    ],

    // The custom label that uniquely identifies this project's runner.
    'custom_label' => 'daengtisia-ci',

    /*
     * Jobs that MUST remain on GitHub-hosted runners. The classifier decides
     * which gates run; it must itself always run on neutral infrastructure so a
     * dead self-hosted runner can never stop the routing decision from being
     * made. Deployment never runs on a general CI runner.
     */
    'always_github_hosted_jobs' => [
        'classify',
        'deploy',
    ],

    /*
     * Heavy jobs approved for self-hosted execution. Migration is incremental
     * (CICD-CTRL-3 starts with the critical regression gate); adding an entry
     * here requires extending the tests and re-running the governance check.
     */
    'self_hosted_heavy_jobs' => [
        'critical_test_gate_self_hosted',
    ],

    /*
     * Runner mode resolution. `github-hosted` is the fail-safe default: if the
     * repository variable is unset, or the runner is decommissioned, CI keeps
     * running on GitHub-hosted infrastructure with no code change.
     */
    'runner_mode' => [
        'default' => 'github-hosted',
        'allowed' => ['github-hosted', 'self-hosted'],
        'repository_variable' => 'CI_RUNNER_MODE',
        'dispatch_input' => 'runner_mode',
    ],

    /*
     * Markers that MUST appear in the workflow for the self-hosted routing to
     * be considered safe.
     */
    'required_workflow_markers' => [
        'daengtisia-ci',
        'runner_mode',
        'ci:assert-non-production-database',
        // The self-hosted variant must execute through the pinned CI runtime,
        // never against the host PHP.
        'scripts/ci/self-hosted-php.sh',
        'REQUIRED_PHP',
    ],

    /*
     * Markers that MUST NEVER appear in the workflow.
     *
     * `runs-on: self-hosted` (bare, unlabelled) would let any self-hosted
     * runner on the account pick up the job. `paths-ignore` is inherited from
     * the CICD-CTRL-1 contract and stays forbidden.
     */
    'forbidden_workflow_markers' => [
        'runs-on: self-hosted',
        'paths-ignore',
    ],

    /*
     * Filter tokens the NSF-R011 critical gate MUST select — CICD-CTRL-3D.
     *
     * The critical filter is a fixed allowlist and the selective gate covers
     * only Inventory/Lab/Ui/Permission/AccessControl, so nothing required ever
     * executed tests/Feature/Cicd. The CI system's own regression tests could
     * therefore break while every required PR gate stayed green — which is
     * exactly what happened: SelfHostedHealthFailClosedTest asserted "no
     * container engine reachable" by pointing PATH at the host's real bin
     * directories, passed on the dedicated runner and on a developer machine,
     * and failed only on GitHub-hosted images that ship /usr/bin/podman. It
     * surfaced three and a half hours later in the full suite, after the merge.
     *
     * A gate that cannot fail on its own tooling is not a gate. Every token
     * here must appear in the filter of BOTH critical gate variants, so the
     * coverage holds whichever runner the job is routed to.
     */
    'critical_gate_required_filters' => [
        'Cicd',

        /*
         * REVISION-LEGACY-PATIENT-STAGED-VERIFICATION-CANCEL-1 — the legacy
         * PATIENT importer. `LegacyRme`, `LegacyOdontogram` and `LegacyImportHub`
         * were all registered; `LegacyPatient` was not, so the only suite that
         * proves an incorrect legacy patient cannot reach the canonical patient
         * estate ran exclusively in the deferred Full Suite. The selective module
         * gate does not reach it either — it branches on Inventory / Lab / Ui /
         * Permission, and `run_rme_tests` is consumed by no job.
         */
        'LegacyPatient',

        // DOCTOR-ACCESS-SINGLE-SESSION-BRANCH-LOCK-1 — the only place the
        // partial unique index behind "one active doctor session" is exercised
        // on PostgreSQL. The local suite runs SQLite, where lockForUpdate()
        // compiles to an empty string and the racing INSERT is never actually
        // contended, so without this token the cardinality invariant is proven
        // nowhere.
        'DoctorAccess',

        // DMS-RME-REVISION-PROGRAM-8A (rule 226) — the prescription suites, the
        // ClinicMasterData suites and the repo-wide compiled-Blade guard matched
        // no token before, so P8-N1 and P8-N3 were provable only in the deferred
        // Full Suite (Program 8 §2.4). Each token is the narrowest that selects
        // its suites (measured with --list-tests: 39, 136 and 3 tests, zero
        // unrelated files).
        'RmePrescription',
        'ClinicMasterData',
        'BladePhpDirectivePairing',

        // DMS-RME-REVISION-PROGRAM-8B (rule 227) — D1 clinical document read
        // scope and D2 serialised invoice/payment/consent numbering. The two
        // other 8B suites (RmePrescriptionPrintedIdentityTest,
        // RmePrescriptionAuthoringRoleMatrixTest) are selected by the existing
        // `RmePrescription` token, which therefore now selects four files.
        'RmeClinicalDocumentReadScope',
        'RmeDocumentNumberSequenceLock',

        // DMS-RME-REVISION-PROGRAM-8C (rule 228) — clinical write authority:
        // prescription + live-encounter room scope, start-examination authority,
        // doctor freeze after the examination, RME/odontogram allowlist. The
        // read-allowlist suite is selected by the existing
        // `RmeClinicalDocumentReadScope` token.
        'RmeClinicalWriteAuthority',

        // Memo M2.3 / OQ-2 (ii) — the Sprint 57 cross-branch Nomor RM lookup suite
        // (tests/Feature/RME/CrossBranchRmLookupTest.php) is cited as M2.3 evidence but
        // matched no token, so it ran only in the deferred Full Suite.
        'CrossBranchRmLookup',

        // MEMO-M25-BRANCH-ISOLATION-1 (memo M2.5, OD-M25) — the patient register follows the
        // working-branch scope; tests/Feature/Patient/PatientRegisterBranchIsolationTest.php.
        'PatientRegisterBranchIsolation',

        // R2-2 (OD-R22-DESIGN-1 rev.1) — failed_jobs.exception and the worker log path are
        // value-free; tests/Feature/Queue/QueueFailedJob*Test.php.
        'QueueFailedJob',
    ],

    /*
     * Test suites the NSF-R011 critical gate MUST actually select —
     * CI-MONITORING-CRITICAL-TOKEN-COVERAGE-1.
     *
     * `critical_gate_required_filters` above declares that a TOKEN is present.
     * That is not the same claim as "this suite runs", and the difference was
     * load-bearing: every file in tests/Unit/Services/Monitoring was selected
     * only because its filename happened to begin with `PilotPerformanceSnapshot`.
     * MonitoringLogSourceResilienceTest — the suite pinning that the monitor
     * reads where the application actually writes — did not, so it was absent
     * from the critical gate while its seven siblings ran. Coverage rested on a
     * filename coincidence, and renaming any sibling would have removed it just
     * as silently.
     *
     * Each entry is a repository-relative test file. The scanner derives the
     * name PHPUnit filters against and requires some token in EVERY critical
     * variant's filter to match it. A declared file that no token selects, or
     * that no longer exists, FAILS the gate — a rename can move coverage, but
     * it can never quietly delete it.
     *
     * Membership is the monitor-truthfulness contract: the suites that keep the
     * production monitor from reporting OK without evidence (log-source
     * resolution, timestamp faithfulness, physical scan coverage, the undated
     * severity ladder, restore-drill timestamps). Scope stays bounded on
     * purpose — tests/Feature/Foundation/FoundationMonitoring* covers the
     * read-only MON-1 console rather than the monitor's own verdict, and is
     * deliberately NOT promoted here. Adding a suite is a governance decision,
     * not a reflex.
     */
    'critical_gate_mandatory_suites' => [
        /*
         * FEATURE-PATIENT-DUPLICATE-RESOLUTION-MERGE-1 — a patient merge moves a
         * person's entire clinical and financial history. These suites pin that
         * nothing is deleted, that a failed merge changes NOTHING (atomicity +
         * conservation), that an unregistered patient foreign key refuses the
         * merge, that a KTP held by a third patient is never taken, that the
         * requester can never approve, that NIK never renders, and that a
         * merged patient receives no new activity. Selected by the
         * `PatientMerge` token, added to BOTH critical-gate variants.
         */
        'tests/Feature/PatientMerge/PatientMergeWorkflowTest.php',
        'tests/Feature/PatientMerge/PatientMergeSafetyTest.php',
        'tests/Feature/PatientMerge/PatientMergeAccessTest.php',
        'tests/Feature/PatientMerge/PatientMergeGuardAndSearchTest.php',
        'tests/Feature/PatientMerge/PatientMergeHardeningTest.php',
        /*
         * DMS-SPN4-READY-PILOT-1 G6 / R6-B1 — the merge guard against unregistered
         * patient foreign keys and DQ1-CONSTRAINT-001 read pg_catalog, so they give
         * the same answer when the runtime role owns no table (rule 245). These
         * suites prove it as a non-owner role on PostgreSQL 16: the guard never
         * fails open, DQ1 never reports a present key missing (which would stop
         * every deploy) nor a missing one present. Selected by the `PatientMerge`
         * and `Dq1` tokens in BOTH critical variants; declared so a rename cannot
         * drop them before the ownership split.
         */
        'tests/Feature/PatientMerge/PatientMergeForeignKeyCatalogRoleSeparationTest.php',
        'tests/Feature/DataQuality/Dq1ForeignKeyCatalogRoleSeparationTest.php',
        /*
         * FEATURE-DEV-CONSOLE-OBSERVABILITY-1 — request telemetry runs on EVERY
         * request (global middleware). Its suites pin that telemetry never
         * stores a raw NIK/phone/password/token/binding, never breaks or slows
         * a request (writes only in terminate()), never records itself, stays
         * bounded (guest cap + retention), and that every console page is
         * Super-Admin-only and GET-only. A regression here is silent — a leak
         * renders a 200. Selected by the `ObservabilityConsole` and
         * `ObservabilityTelemetry` tokens; declared so a rename cannot drop them.
         */
        'tests/Feature/Observability/ObservabilityConsoleTest.php',
        'tests/Feature/Observability/ObservabilityTelemetryTest.php',
        /*
         * FEATURE-RME-MEDICAL-RECORDS-UNIFIED-NATIVE-LEGACY-1 — the unified
         * medical-record read index now folds PUBLISHED legacy archives into a
         * page every clinical role opens. Its suite pins the non-widening
         * property: a legacy archive is listed only under its OWN read
         * permission + branch scope + doctor clinical scope, a branch-scoped
         * actor cannot discover another branch through the union, VOID and
         * staging rows never qualify, and pagination happens after the union.
         *
         * Selected by the `UnifiedMedicalRecord` token. Before it was added the
         * critical filter matched exactly 1 of its tests — and only because
         * one test DESCRIPTION happened to contain "legacy_odontogram".
         */
        'tests/Feature/RME/UnifiedMedicalRecordIndexTest.php',
        /*
         * FIX-LEGACY-ODONTOGRAM-CROSS-BRANCH-READ-SCOPE-1 — upload authority is
         * not global read authority. Pins that a branch intake operator (Admin
         * Klinik, Front Office) reads ONLY their own branch's published
         * odontogram archive through every door: record viewer, private bytes,
         * staging-import viewer, patient history and the unified index. The
         * regression this guards is silent — a widened scope produces a 200,
         * not an error. Selected by the existing `LegacyOdontogram` token;
         * declared so a rename cannot drop it.
         */
        'tests/Feature/LegacyOdontogram/LegacyOdontogramCrossBranchReadScopeTest.php',
        /*
         * FEATURE-LEGACY-RME-ODONTOGRAM-MASS-UPLOAD-1 — bulk legacy intake.
         *
         * Selected by the `LegacyMassUpload` token, which had to be added for
         * them: `LegacyRme` does NOT match `LegacyMassUploadRmeTest`, because
         * --filter matches the test IDENTITY and the substring there is
         * `LegacyMassUploadRme`. Without the new token these 88 tests would
         * have matched no gate at all and run only by accident.
         *
         * Declared here because each holds a property that cannot be recovered
         * from anywhere else:
         *
         *   Package  — Zip Slip, absolute paths, backslash smuggling, symlink
         *              entries, archive bombs, and the refusal of nik/ktp/
         *              branch_id/patient_id manifest columns.
         *   Rme      — a blocked row is never attempted, a stale preflight
         *              becomes BLOCKED rather than a duplicate lifecycle, one
         *              patient twice in a manifest yields one document, and an
         *              unadmitted branch is refused.
         *   Odontogram — the wrong-patient binding gate this sprint ADDED to a
         *              path that previously had none. Losing it would silently
         *              return mass odontogram to having no wrong-patient
         *              defence at all, which is the exposure SOURCE-RM-BINDING-1
         *              closed on the RME side after a real production incident.
         */
        'tests/Feature/LegacyMassUpload/LegacyMassUploadPackageTest.php',
        'tests/Feature/LegacyMassUpload/LegacyMassUploadRmeTest.php',
        'tests/Feature/LegacyMassUpload/LegacyMassUploadOdontogramTest.php',

        /*
         * FEATURE-LEGACY-BATCH-REVIEW-PUBLISH-1 (PR1 review + PR2 publish), and
         * the decision-submission contract that BUGFIX-LEGACY-BATCH-REVIEW-
         * DECISION-NOT-SUBMITTED-1 added.
         *
         * MEASURED, NOT ASSUMED: before this registration the critical filter
         * selected 24 of the 119 tests these files hold. Not zero — which is
         * worse, because partial selection reads like coverage. The matches were
         * accidental: the unrelated `Odontogram` token swept both odontogram
         * files wholesale and caught individual tests elsewhere whose Pest
         * DESCRIPTION happened to contain the word. `LegacyBatchPublishGuardTest`
         * (the publish selection contract) and `LegacyBatchReviewDatabaseInvariant
         * Test` ran NOWHERE at all, and only 1 of 22 `LegacyBatchReviewRmeTest`
         * tests ran.
         *
         * `LegacyRme` does not match `LegacyBatchReviewRmeTest`: --filter matches
         * the test identity and the contiguous substring there is
         * `LegacyBatchReviewRme`. Hence the two new tokens in the workflow, and
         * hence this declaration — the token is what makes them run, this list is
         * what makes a dropped token fail loudly instead of silently.
         */
        /*
         * FEATURE-LEGACY-PATIENT-DOCUMENT-COMPLETENESS-1 — the legacy archive
         * completeness report.
         *
         * NO NEW TOKEN WAS NEEDED, AND THAT IS EXACTLY WHY THESE ARE DECLARED.
         * The existing `LegacyPatient` token already selects all three suites,
         * but only because `LegacyPatientArchiveCompletenessTest` happens to
         * contain `LegacyPatient` as a contiguous substring. That is coverage
         * resting on a filename coincidence — rename the class and the three
         * suites run nowhere, silently. Declaring them here makes the coverage
         * reconciliation fail loudly instead.
         *
         * Each holds a property that cannot be recovered elsewhere:
         *
         *   (base)  — the provenance predicate. Only legacy-IMPORTED patients
         *             appear; a natively registered patient never does, however
         *             old their Nomor RM looks. Also the agreement with the real
         *             single-active-document guard, which is what stops the page
         *             inviting an upload the server would refuse.
         *   Access  — branch isolation (Admin Klinik pinned, crafted branch_id
         *             dropped, unresolvable scope fails closed to nothing) and
         *             the PII boundary on the rendered row.
         *   Query   — the absence of an N+1 over a 1500-patient estate, proven
         *             by measuring the same page at two very different sizes.
         */
        'tests/Feature/LegacyCompleteness/LegacyPatientArchiveCompletenessTest.php',
        'tests/Feature/LegacyCompleteness/LegacyPatientArchiveCompletenessAccessTest.php',
        'tests/Feature/LegacyCompleteness/LegacyPatientArchiveCompletenessQueryTest.php',

        'tests/Feature/LegacyBatchReview/LegacyBatchReviewRmeTest.php',
        'tests/Feature/LegacyBatchReview/LegacyBatchReviewOdontogramTest.php',
        'tests/Feature/LegacyBatchReview/LegacyBatchReviewHttpTest.php',
        'tests/Feature/LegacyBatchReview/LegacyBatchReviewDatabaseInvariantTest.php',
        'tests/Feature/LegacyBatchReview/LegacyBatchReviewSubmissionContractTest.php',
        'tests/Feature/LegacyBatchPublish/LegacyBatchPublishRmeTest.php',
        'tests/Feature/LegacyBatchPublish/LegacyBatchPublishOdontogramTest.php',
        'tests/Feature/LegacyBatchPublish/LegacyBatchPublishHttpTest.php',
        'tests/Feature/LegacyBatchPublish/LegacyBatchPublishGuardTest.php',

        /*
         * REVISION-LEGACY-PATIENT-STAGED-VERIFICATION-CANCEL-1. Both suites are
         * selected by the `LegacyPatient` token above; declared here so the
         * coverage reconciliation fails loudly if that token is ever dropped or a
         * file renamed out from under it.
         *
         * The first holds the rule that a CSV upload cannot import a patient and
         * that one ERROR row refuses the whole batch. The second is the Sprint
         * 62.3 suite whose commit assertions that revision inverted — if it stops
         * running, the inversion stops being pinned.
         */
        'tests/Feature/Patient/LegacyPatientStagedVerificationCancelTest.php',
        'tests/Feature/Patient/LegacyPatientBatchImportTest.php',

        /*
         * FEATURE-FINANCE-KLINIK-DATA-ANALYST-ROLES-1 (rule 186). Two read-only
         * roles see every RME branch, identified clinical records and money, so
         * the suites pinning "GET-only", "out-of-scope id is a 404", "MAIN and a
         * forged branch filter widen nothing", "no KTP/consent", "no write on
         * GET", "Finance (lab) is unchanged" and the five KPI definitions must
         * run on every change. No pre-existing token selects them (the class
         * identities all begin with `ClinicOversight`), hence the new
         * `ClinicOversight` token in BOTH critical-gate variants.
         */
        'tests/Feature/ClinicOversight/ClinicOversightRolePermissionTest.php',
        'tests/Feature/ClinicOversight/ClinicOversightDashboardKpiTest.php',
        'tests/Feature/ClinicOversight/ClinicOversightAccessSecurityTest.php',
        'tests/Feature/ClinicOversight/ClinicOversightClinicalRecordTest.php',
        'tests/Feature/ClinicOversight/ClinicOversightMonitoringTest.php',
        'tests/Feature/ClinicOversight/ClinicOversightGuardLayerTest.php',
        // REVISION-OVERSIGHT-DASHBOARD-DATE-RANGE-1 (rule 187) — the inclusive
        // WITA range, exclusive UTC upper bound, the one compatibility rule,
        // current-balance Piutang and export/print/refresh range consistency.
        // Selected by the existing `ClinicOversight` token; declared here so a
        // rename cannot silently drop it from the critical gate.
        'tests/Feature/ClinicOversight/ClinicOversightDashboardDateRangeTest.php',

        // FEATURE-RME-INVOICE-CORRECTION-RECEIPT-FOUNDATION-1 (rule 190) — invoice
        // corrections: maker != checker under the invoice row lock (incl. Super
        // Admin), the default-OFF capability flag, STALE on payment, frozen
        // original/revised document versions, and the read-only oversight area.
        // Selected by the new `RmeInvoiceCorrection` token in BOTH critical-gate
        // variants; declared here so a rename cannot silently drop them. The
        // concurrency suite needs PostgreSQL row locks: it skips loudly on SQLite
        // and EXECUTES in CI, whose critical gate runs PostgreSQL 16.
        'tests/Feature/RmeInvoiceCorrection/RmeInvoiceCorrectionLifecycleTest.php',
        'tests/Feature/RmeInvoiceCorrection/RmeInvoiceCorrectionAccessTest.php',
        'tests/Feature/RmeInvoiceCorrection/RmeInvoiceCorrectionGovernanceTest.php',
        'tests/Feature/RmeInvoiceCorrection/RmeInvoiceCorrectionConcurrencyTest.php',
        // ACTIVATION-RME-INVOICE-CORRECTION-PREPAYMENT-1 (rule 191) — a payment
        // settles the invoice version the cashier saw. Selected by the existing
        // `RmeInvoiceCorrection` token; its two PostgreSQL races (correction
        // first ⇒ stale form refused / reloaded form accepted) live in the
        // concurrency suite above.
        'tests/Feature/RmeInvoiceCorrection/RmeInvoiceCorrectionPaymentVersionBindingTest.php',
        // FEATURE-RME-BRANCH-TARIFF-AUTHORITY-1 (rule 192) — owner D10 (a pending
        // correction blocks payment on every path) and D21(4) (a correction only
        // within branch tariff authority, D1 contract). Selected by the existing
        // `RmeInvoiceCorrection` token; the D10 PostgreSQL races are in the
        // concurrency suite above.
        'tests/Feature/RmeInvoiceCorrection/RmeInvoiceCorrectionPaymentBlockTest.php',
        'tests/Feature/RmeInvoiceCorrection/RmeInvoiceCorrectionTariffAuthorityTest.php',
        // FEATURE-RME-POSTPAYMENT-INVOICE-CORRECTION-1 (rule 207) — post-payment
        // correction behind its own default-OFF switch: the type derived from the
        // ledger, the mandatory owner approval reference, the three financial
        // outcomes (OPEN obligation / outstanding / balanced), receipt snapshots
        // (PP-5) and the read-only obligation list (PP-9). Selected by the
        // existing `RmeInvoiceCorrection` token; the races (P1–P5) and the
        // database backstops need PostgreSQL and skip loudly on SQLite.
        'tests/Feature/RmeInvoiceCorrection/RmeInvoiceCorrectionPostPaymentLifecycleTest.php',
        'tests/Feature/RmeInvoiceCorrection/RmeInvoiceCorrectionPostPaymentAccessTest.php',
        'tests/Feature/RmeInvoiceCorrection/RmeInvoiceCorrectionPostPaymentConcurrencyTest.php',
        // HARDENING-RME-OWNER-REFERENCE-REGISTRY-1 (rule 214) — the database-backed
        // registry behind PP-2: one Owner approval reference, one decision scope.
        // The concurrency suite proves on PostgreSQL, with the REAL correction
        // service in a second session, that two submissions on two invoices
        // cannot both consume one reference. The `RmeInvoiceCorrection` token does
        // not match these class names, so they carry the new
        // `RmeOwnerReferenceRegistry` token in BOTH critical-gate variants.
        'tests/Feature/RmeOwnerReferenceRegistry/RmeOwnerReferenceRegistryTest.php',
        'tests/Feature/RmeOwnerReferenceRegistry/RmeOwnerReferenceRegistryConcurrencyTest.php',
        // FEATURE-RME-BILLING-REFUND-REQUEST-APPROVAL-1 (rule 215) — the refund request
        // and its decision: maker/checker by role and branch, the two reference
        // registries, staleness, and the PostgreSQL races. Selected by the
        // `RmeRefundRequest` token in BOTH critical-gate variants.
        'tests/Feature/RmeRefundRequest/RmeRefundRequestLifecycleTest.php',
        'tests/Feature/RmeRefundRequest/RmeRefundRequestAuthorityTest.php',
        'tests/Feature/RmeRefundRequest/RmeRefundRequestReferenceTest.php',
        'tests/Feature/RmeRefundRequest/RmeRefundRequestConcurrencyTest.php',
        // FEATURE-RME-REFUND-SETTLEMENT-1 (rule 216) — recording that APPROVED refund
        // money actually left the clinic: settler ≠ approver, deny-all designation,
        // evidence, net received (RFS-1) across every receivable reader, and the
        // PostgreSQL races and backstops. Selected by the `RmeRefundSettlement` token
        // in BOTH critical-gate variants.
        'tests/Feature/RmeRefundSettlement/RmeRefundSettlementLifecycleTest.php',
        'tests/Feature/RmeRefundSettlement/RmeRefundSettlementAuthorityTest.php',
        'tests/Feature/RmeRefundSettlement/RmeRefundSettlementLedgerTest.php',
        'tests/Feature/RmeRefundSettlement/RmeRefundSettlementReviewHardeningTest.php',
        'tests/Feature/RmeRefundSettlement/RmeRefundSettlementConcurrencyTest.php',
        // FEATURE-RME-RP0-CONTROL-CONSULTATION-1 (rule 217) — "Selesai Tanpa Biaya":
        // a legitimate Rp0 Konsultasi / Kontrol closes to NO_CHARGE with no payment
        // row; eligibility, holds, branch, idempotency, reporting and the PostgreSQL
        // races. Selected by the `RmeZeroValueClosure` token in BOTH critical-gate
        // variants.
        'tests/Feature/RmeZeroValueClosure/RmeZeroValueClosureTest.php',
        'tests/Feature/RmeZeroValueClosure/RmeZeroValueClosureReportingTest.php',
        'tests/Feature/RmeZeroValueClosure/RmeZeroValueClosureConcurrencyTest.php',
        // HARDENING-RME-RP0-CLOSURE-OWNER-DECISIONS-AND-PAID-TREATMENT-1 (rule 217 §9) —
        // the revised S6-Q3 eligibility, issuance guard, batch residual and the
        // read-only Rp0 oversight; same `RmeZeroValueClosure` token.
        'tests/Feature/RmeZeroValueClosure/RmeZeroValueClosureHardeningTest.php',
        'tests/Feature/RmeZeroValueClosure/RmeZeroValueClosureOversightTest.php',
        // HARDENING-RME-RP0-CLINICAL-BILLING-CONSISTENCY-1 (rule 218) — the
        // DETECTIVE clinical vs billing cross-check (owner CB-Q2): never refuses,
        // never relaxes eligibility, never says CONSISTENT/CONFIRMED, one snapshot
        // per closure, no free text; same `RmeZeroValueClosure` token.
        'tests/Feature/RmeZeroValueClosure/RmeZeroValueClosureClinicalConsistencyTest.php',
        'tests/Feature/RmeZeroValueClosure/RmeZeroValueClosureClinicalConsistencyOversightTest.php',
        // FEATURE-RME-DOCTOR-PERFORMED-TREATMENTS-1 (rule 219) — the treating
        // doctor's structured "Tindakan Dilakukan" record: treating-doctor-only,
        // consent + in_progress under the visit row lock, empty != "Tidak Ada
        // Tindakan", operational KONTROL != NO_CHARGE, append-only voids, rule 218
        // detective signal, flag OFF unchanged, PostgreSQL races A-M. Selected by
        // the `RmePerformedTreatment` token in BOTH critical-gate variants.
        'tests/Feature/RmePerformedTreatment/RmePerformedTreatmentRecordingTest.php',
        'tests/Feature/RmePerformedTreatment/RmePerformedTreatmentControlClassificationTest.php',
        'tests/Feature/RmePerformedTreatment/RmePerformedTreatmentBillingConsistencyTest.php',
        'tests/Feature/RmePerformedTreatment/RmePerformedTreatmentSecurityTest.php',
        'tests/Feature/RmePerformedTreatment/RmePerformedTreatmentRegressionTest.php',
        'tests/Feature/RmePerformedTreatment/RmePerformedTreatmentConcurrencyTest.php',
        // ACTIVATION-RME-DOCTOR-PERFORMED-TREATMENTS-1 (rule 219 §15) — the one-branch
        // pilot: fail-closed allowlist at the service (re-read under the visit
        // lock), request 404, policy, page, cashier projection, rule 218 evidence
        // and the read-only readiness probe; same `RmePerformedTreatment` token.
        'tests/Feature/RmePerformedTreatment/RmePerformedTreatmentPilotScopeTest.php',
        // ACTIVATION-RME-INVOICE-CORRECTION-PREPAYMENT-2 (rule 195) — owner D1a
        // (approve applies, atomically), maker != checker != applier per account,
        // the fail-closed SPN4 pilot allowlist, the D1/D1b RoleSeeder grants, the
        // exact-cents presentation and the read-only production authorization
        // probe. Selected by the existing `RmeInvoiceCorrection` token in BOTH
        // critical-gate variants; declared here so a rename cannot drop it.
        'tests/Feature/RmeInvoiceCorrection/RmeInvoiceCorrectionPilotActivationTest.php',
        // HARDENING-RME-INVOICE-CORRECTION-PILOT-IDENTITY-PAYMENT-ACTOR-1 (rule
        // 197, owner D1e) — only the designated maker submits and only the
        // designated checker decides, in the service under the lock, Super Admin
        // included; fail-closed allowlist; release paths survive a narrowing.
        // Selected by the existing `RmeInvoiceCorrection` token.
        'tests/Feature/RmeInvoiceCorrection/RmeInvoiceCorrectionPilotIdentityTest.php',
        // FIX-RME-INVOICE-CORRECTION-ZERO-ORIGINAL-GUARD-1 (rule 201) — a Rp0
        // ORIGINAL invoice is never corrected (submit, approve = apply, recovery
        // apply), the original read from persisted data only; every mutation is
        // decided on the persisted active account. The race suite proves, on
        // PostgreSQL with the REAL services in a child process, rejection vs
        // payment (D10) and the deactivation linearization point. Both selected by
        // the existing `RmeInvoiceCorrection` token; declared so a rename cannot
        // silently drop them.
        'tests/Feature/RmeInvoiceCorrection/RmeInvoiceCorrectionZeroOriginalGuardTest.php',
        'tests/Feature/RmeInvoiceCorrection/RmeInvoiceCorrectionRejectionDeactivationRaceTest.php',
        // IMPLEMENTATION-RME-BILLING-DISPUTE-ESCALATION-OPS-OQ-1 (rule 203) — an
        // invoice known to be wrong is not collected: the dispute holds payment on
        // every path (whole-batch refusal), corrects nothing, routes to the branch
        // authority, and resolves only on verifiable evidence. The concurrency
        // suite proves races A–J on PostgreSQL with the REAL services in a child
        // process. Selected by the new `RmeBillingDispute` token in BOTH
        // critical-gate variants; declared so a rename cannot silently drop them.
        'tests/Feature/RmeBillingDispute/RmeBillingDisputePaymentHoldTest.php',
        'tests/Feature/RmeBillingDispute/RmeBillingDisputeLifecycleTest.php',
        'tests/Feature/RmeBillingDispute/RmeBillingDisputeAccessTest.php',
        'tests/Feature/RmeBillingDispute/RmeBillingDisputeCorrectionCompatibilityTest.php',
        'tests/Feature/RmeBillingDispute/RmeBillingDisputeConcurrencyTest.php',
        'tests/Feature/RmeBillingDispute/RmeBillingDisputeGovernanceTest.php',
        // HARDENING-RME-BILLING-DISPUTE-BRANCH-REVIEWER-CONTROL-PAYMENT-1 (rule 204)
        // — the branch reviewer designation (OPS-OQ-1a), the Kontrol-only payment
        // (OPS-OQ-1b) and their PostgreSQL races A–N. Same `RmeBillingDispute`
        // token; declared so a rename cannot silently drop them from the gate.
        'tests/Feature/RmeBillingDispute/RmeBillingDisputeBranchReviewerTest.php',
        'tests/Feature/RmeBillingDispute/RmeBillingDisputeControlOnlyPaymentTest.php',
        'tests/Feature/RmeBillingDispute/RmeBillingDisputeBranchReviewerConcurrencyTest.php',
        // Same sprint — the payment branch scope judges the EXPLICIT cashier,
        // never Auth::user() (which failed OPEN with no session), on every
        // payment path. Selected by the existing `RmePayment` token.
        'tests/Feature/RME/RmePaymentExplicitActorTest.php',
        // FIX-RME-PAYMENT-SUBMISSION-IDEMPOTENCY-1 (rule 205) — one payment form
        // records at most one payment (replay answered with the original result,
        // reuse refused), and the multi-invoice paths decide plan, balances and the
        // amount cap under the row locks, refusing instead of truncating. The
        // concurrency suite proves races A–V on PostgreSQL with the REAL services in
        // a child process. Selected by the existing `RmePayment` token; declared so
        // a rename cannot silently drop them from the gate.
        'tests/Feature/RmePaymentIdempotency/RmePaymentSubmissionIdempotencyTest.php',
        'tests/Feature/RmePaymentIdempotency/RmePaymentSubmissionConcurrencyTest.php',
        // Branch tariff resolution, server-side invoice pricing with recorded
        // provenance, strict refusals, exceptions (built, OFF), import/readiness
        // commands and the release posture. Selected by the new
        // `RmeTariffAuthority` token in BOTH critical-gate variants.
        'tests/Feature/RmeTariffAuthority/RmeTariffAuthorityResolutionTest.php',
        'tests/Feature/RmeTariffAuthority/RmeTariffAuthorityInvoicePricingTest.php',
        'tests/Feature/RmeTariffAuthority/RmeTariffAuthorityCommandsTest.php',
        'tests/Feature/RmeTariffAuthority/RmeTariffAuthorityGovernanceTest.php',
        // FEATURE-RME-BRANCH-TARIFF-PROVISIONING-1 — tariff APPROVAL PROVENANCE:
        // the import refuses to apply without an owner-approval reference bound
        // into its digest, ATTESTs identical-but-unapproved tariffs without
        // touching their price, master-data edits withdraw the approval, and
        // readiness never calls a branch strict-eligible on unapproved prices.
        // The concurrency suite proves the ATTEST row lock and the create-only
        // unique guard on PostgreSQL (skips on SQLite). Selected by the existing
        // `RmeTariffAuthority` token (the directory is part of the test name).
        'tests/Feature/RmeTariffAuthority/RmeTariffProvisioningProvenanceTest.php',
        'tests/Feature/RmeTariffAuthority/RmeTariffProvisioningConcurrencyTest.php',
        // REVISION-RME-MANUAL-PRICING-AUTHORITY-1 — owner D21 revised to manual
        // cashier pricing (rule 194): an invoice or a correction must never again
        // depend on a tariff, malformed money must never become zero, and an issued
        // invoice must stay editable only through the correction workflow. Selected
        // by the new `RmeManualPricing` token in BOTH critical-gate variants.
        'tests/Feature/RmeManualPricing/RmeManualPricingInvoiceTest.php',
        'tests/Feature/RmeManualPricing/RmeManualPricingCorrectionTest.php',
        'tests/Feature/RmeManualPricing/RmeManualPricingGovernanceTest.php',
        'tests/Feature/RmeManualPricing/RmeManualPricingBranchBoundaryTest.php',
        // FIX-RME-INVOICE-BRANCH-SCOPE-EXPLICIT-ACTOR-1 (rule 198) — the invoice
        // service judges the EXPLICIT actor (persisted, active, billing permission)
        // for the cashier read lists, the existing-invoice lookup and invoice
        // creation; never Auth::user(), which failed OPEN with no session. No
        // existing token matches `RmeInvoiceExplicitActorTest`, so the new
        // `RmeInvoiceExplicitActor` token is added to BOTH critical-gate variants.
        'tests/Feature/RME/RmeInvoiceExplicitActorTest.php',

        // AUDIT-RME-CLINIC-VISIT-BRANCH-AUTHORITY-1 (rule 199) — ClinicVisitService
        // takes branch scope, visit-history reach and clinical authority from the
        // EXPLICIT actor (re-read: persisted, active, same policy ability as the
        // controller); never Auth::user(), which failed OPEN with no session.
        // Also pins the prior-visit picker and the RME dashboard to the actor's
        // working branch. No existing token matches `ClinicVisitBranchAuthorityTest`
        // (there is no `ClinicVisit` token at all), so the new
        // `ClinicVisitBranchAuthority` token is added to BOTH critical-gate variants.
        'tests/Feature/RME/ClinicVisitBranchAuthorityTest.php',

        // HARDENING-RME-ACTIVE-USER-PATIENT-SELECTION-1 (rule 200) — a session,
        // a remember-me cookie or an app ticket of a DEACTIVATED account no
        // longer authenticates anything; visit registration re-asserts patient,
        // prior-visit and doctor selection at the service (one rule source with
        // the form); owner decision OD-1 (cross-branch / cross-doctor Kontrol)
        // keeps a branch's receivables out of another branch's payment. No
        // existing token matches these files (`ClinicVisitBranchAuthority` is a
        // different name), so new tokens are added to BOTH critical-gate
        // variants. The two carry-over suites are ADDED to the gate because this
        // sprint changes the service they pin; they previously ran only in the
        // deferred Full Suite.
        'tests/Feature/AccessControl/ActiveAccountSessionTest.php',
        'tests/Feature/RME/ClinicVisitPatientSelectionAuthorityTest.php',
        'tests/Feature/RME/CrossBranchKontrolFinancialOwnershipTest.php',
        'tests/Feature/RME/ClinicVisitRegistrationConcurrencyTest.php',
        'tests/Feature/RME/PatientOutstandingReceivableCarryOverTest.php',
        'tests/Feature/RME/RmeControlVisitReceivableCarryOverPaymentTest.php',

        // DMS-RME-COMPREHENSIVE-CLOSURE-1 / memo M4.1 (rule 244 §1) — the automatic
        // Nomor RM counter: never reissued in any spelling, locked FOR UPDATE when
        // READ inside the registration transaction, seeded GREATEST-never-lower.
        // Selected by the existing `FrontOffice` and
        // `ClinicVisitRegistrationConcurrency` tokens in BOTH critical variants.
        'tests/Feature/RME/FrontOfficePatientRmNumberAllocatorTest.php',
        'tests/Feature/Patient/FrontOfficePatientRmSequenceSeedCommandTest.php',
        'tests/Feature/RME/ClinicVisitRegistrationConcurrencyPatientRmSequenceTest.php',
        // Rule 244 §2 (PR-2) — the automatic number at registration (both forms,
        // clinical year, 9999 → 10000, unique violation → 422) and the legacy
        // CSV import beside it (every spelling, claimed under the counter lock).
        // Selected by the existing `FrontOffice` and `LegacyPatient` tokens in
        // BOTH critical variants.
        'tests/Feature/Patient/FrontOfficePatientRmAutoNumberTest.php',
        'tests/Feature/Patient/LegacyPatientRmAutoNumberCompatibilityTest.php',
        // Rule 244 §4 (PR-3) — the Supervisor RME paper-card exception, the
        // legacy CSV commit gate and the pilot importer claim. Selected by the
        // existing `FrontOffice` token in BOTH critical variants.
        'tests/Feature/Patient/FrontOfficePatientRmPaperCardExceptionTest.php',
        // Rule 244 §2.6 — the Nomor RM claim cap (owner decision 2026-11-17,
        // "refuse jump > +1000"): paper card, legacy CSV commit and pilot import.
        // Selected by the existing `FrontOffice` token in BOTH critical variants.
        'tests/Feature/Patient/FrontOfficePatientRmClaimCapTest.php',
        // Rule 244 §4.3 (PR-3b) — the paper-card reason: structured code and
        // note stored immutably, read only by Supervisor RME and Owner (branch
        // scoped, no-store), never in logs, audit payloads or exports.
        // Selected by the existing `FrontOffice` token in BOTH critical variants.
        'tests/Feature/Patient/FrontOfficePatientRmPaperCardReasonTest.php',
        // Rule 244 §5 (PR-4, memo M4.2) — the required core fields of a NEW
        // patient on both forms (one shared builder), NIK optional, and the
        // no-phone exception (permission, reason, audit without values, closed
        // on a later number); legacy edits never forced. Selected by the
        // existing `FrontOffice` token in BOTH critical variants.
        'tests/Feature/Patient/FrontOfficeNewPatientCoreFieldsTest.php',
        // Rule 244 §5.9 (RM PR-5, memo M4.2) — the KTP OCR place of birth is a
        // suggestion beside the field of both new-patient forms: an empty,
        // hidden slot with no script, URL or OCR text from the server, none on
        // the edit page, and the browser's format rule pinned to the server's.
        // The browser half (never auto-filled, text only, click to apply, no
        // request) is tests/js/ktp-place-of-birth-suggestion.test.mjs (run by
        // the quality gate). Selected by the existing `PatientKtp` token in
        // BOTH critical variants.
        'tests/Feature/RME/PatientKtpPlaceOfBirthSuggestionTest.php',
        /*
         * DMS-SPN4-READY-PILOT-1 G6 / REM-2 (CG-11) — the audited identity-number
         * inputs never reach the session (dontFlash, including the guardian's
         * number on the consent form, R2-6, and the refund request's explicit
         * withInput()) and a database error never writes a query value into the
         * log (the RedactDatabaseErrors tap on every writing channel).
         * A regression is silent: the page still answers 302 or 500 as before.
         * Selected by the `PatientKtp` and `RmeRefundRequest` tokens in BOTH
         * critical variants; declared so a rename cannot drop them.
         */
        'tests/Feature/Patient/PatientKtpNeverFlashedTest.php',
        'tests/Feature/Patient/PatientKtpDatabaseErrorLogRedactionTest.php',
        'tests/Feature/RmeRefundRequest/RmeRefundRequestNikNeverFlashedTest.php',
        'tests/Feature/RME/RmeVisitConsentGuardianIdentityNeverFlashedTest.php',

        // DOCTOR-PWA-WEBAUTHN-1 — the browser device-credential login. A `|Pwa`
        // or `|DoctorDevice` token does not select it: --filter matches the test
        // IDENTITY, and this class is `DoctorPwaWebAuthnTest`, which contains
        // neither. Declared here so the coverage reconciliation fails loudly if
        // the workflow token is ever dropped.
        'tests/Feature/DoctorDeviceWebAuthn/DoctorPwaWebAuthnTest.php',

        // DOCTOR-PWA-WEBAUTHN-PROOF-BINDING-1 — the dual-proof containment
        // regressions. The sibling suite above cannot cover them: every fixture
        // there is a single-proof device, and the defect only exists on a device
        // carrying BOTH an Android keystore key and a WebAuthn credential.
        'tests/Feature/DoctorDeviceWebAuthn/DoctorPwaWebAuthnProofBindingTest.php',

        // SECURITY-DOCTOR-WEBAUTHN-DEVICE-BOUND-FAIL-CLOSED-1 — the device-bound
        // requirement fails closed (env parsing, runtime reader, config-cache
        // round trip) and the SIGNED BE bit is checked on both assertion paths.
        // Selected by the `DoctorPwaWebAuthn` token; declared so a dropped token
        // or a rename fails the coverage reconciliation instead of silently
        // removing the only tests that reproduce both fail-open defects.
        'tests/Feature/DoctorDeviceWebAuthn/DoctorPwaWebAuthnDeviceBoundFailClosedTest.php',

        // DOCTOR-PWA-GLOBAL-ROLLOUT-READINESS-1 — the fleet readiness engine.
        // Selected by the `DoctorDevice` token through its namespace, and
        // declared here so that coverage is a decision rather than a side
        // effect of where the file happens to live.
        'tests/Feature/DoctorDevice/DoctorGlobalRolloutReadinessTest.php',

        // The structural read-only proof. It is the one suite that fails if a
        // future edit gives the readiness engine the ability to act, so losing
        // it silently would be losing the guarantee, not just a test.
        'tests/Feature/DoctorDevice/DoctorGlobalRolloutReadinessNonMutationTest.php',

        // The enforcement posture. It holds both halves of the governance fix:
        // that a live bounded pilot stopped being reported as a failure, and
        // that the flag armed over nobody still is.
        'tests/Feature/DoctorDevice/EnforcementPostureGovernanceTest.php',

        // DOCTOR-ACCESS-GLOBAL-ACTIVATION-BLOCKER-CLOSURE-1 (B2) — the
        // governance-phase matrix. It is the only suite that fails if a future
        // edit lets a Phase-4A-scoped check report PASS on a phase it never
        // evaluated, or lets the phase declaration weaken a check INSIDE
        // phase_4a. Both are silent failures without it.
        'tests/Feature/DoctorAccess/DoctorAccessGovernancePhaseTest.php',

        // (B1) — rollback, performed rather than described. Declared here for
        // the same reason: the `DoctorAccess` token already selects it, and a
        // rollback proof that can be dropped by a filename change is not a
        // proof anybody should rely on during an incident.
        'tests/Feature/DoctorAccess/DoctorAccessEnforcementRollbackTest.php',

        // DOCTOR-ACCESS-SINGLE-SESSION-BRANCH-LOCK-1 PR-C — bulk device
        // authorization. The `DoctorAccess` token selects all four through
        // their namespace; declared here so that coverage is a decision rather
        // than a side effect of where the files happen to live.
        'tests/Feature/DoctorAccess/DoctorDeviceBulkAuthorizationPlanTest.php',
        'tests/Feature/DoctorAccess/DoctorDeviceBulkAuthorizationApplyTest.php',
        'tests/Feature/DoctorAccess/DoctorDeviceBulkAuthorizationCommandTest.php',

        // The structural half, and the one worth naming separately: it is what
        // fails if a future sprint gives a device an active -> pending_approval
        // transition, which is the premise that lets a bulk provisioner reuse
        // an approval path capable of admitting hardware. Losing it silently
        // would be losing the guarantee, not just a test.
        'tests/Feature/DoctorAccess/DoctorDeviceBulkAuthorizationGovernanceTest.php',

        // The runtime refusal of a forbidden console command. This one needed a
        // new workflow token: `Tests\Feature\Deploy\ForbiddenConsoleCommandGuardTest`
        // contains no existing alternative, so before `ForbiddenConsoleCommand`
        // was added to the critical filter it would have been declared mandatory
        // and never actually run.
        'tests/Feature/Deploy/ForbiddenConsoleCommandGuardTest.php',

        // MONITORING-LOG-SOURCE-RESILIENCE-1 — the monitor reads where the
        // application writes; a missing or unreadable source fails closed.
        'tests/Unit/Services/Monitoring/MonitoringLogSourceResilienceTest.php',
        'tests/Unit/Services/Monitoring/PilotPerformanceSnapshotLogSourceTest.php',

        // MONITORING-LOG-TIMESTAMP-ROLLOVER-1 — a malformed date is rejected by
        // literal round-trip, never silently rolled into a valid one.
        'tests/Unit/Services/Monitoring/PilotPerformanceSnapshotTimestampRolloverTest.php',

        // MONITORING-LOG-COVERAGE-ANCHOR-INJECTION-1 — coverage is byte-offset,
        // so log content can never certify bytes that were not read.
        'tests/Unit/Services/Monitoring/PilotPerformanceSnapshotCoverageAnchorTest.php',

        // MONITORING-UNDATED-SEVERITY-ESCALATION-1 — undated and fresh errors
        // share one severity ladder.
        'tests/Unit/Services/Monitoring/PilotPerformanceSnapshotUndatedSeverityTest.php',

        // The analyzer, classifier and resource section behind every verdict,
        // plus the command that is the only production entry point.
        'tests/Unit/Services/Monitoring/PilotPerformanceSnapshotLogAnalyzerTest.php',
        'tests/Unit/Services/Monitoring/PilotPerformanceSnapshotClassifierTest.php',
        'tests/Unit/Services/Monitoring/PilotPerformanceSnapshotResourceSectionTest.php',
        'tests/Unit/Console/PilotPerformanceSnapshotCommandTest.php',

        // RESTORE-DRILL-TIMESTAMP-FAITHFULNESS-1 — drill evidence is only as
        // trustworthy as the timestamp it carries.
        'tests/Feature/Foundation/RestoreDrillTimestampFaithfulnessTest.php',

        // RESTORE-DRILL-EVIDENCE-READ-STATE-1 — an unreadable or unread artifact
        // is never reported as a malformed one, and no read fault is permitted
        // to become more permissive than the flattened state it replaced.
        'tests/Feature/Foundation/RestoreDrillEvidenceReadStateTest.php',

        // DOCTOR-ACCESS-SINGLE-SESSION-BRANCH-LOCK-1 — declared explicitly even
        // though the `DoctorAccess` token selects the whole directory, because
        // the token is what must never be dropped: these three suites are the
        // only proof that a second doctor login is REFUSED, that the FIRST
        // session survives the refusal, that a dead incumbent is reclaimed
        // while an idle one is not, and that force logout ends a session
        // without touching a device, an authorization or a credential.
        // helpers.php is deliberately absent — it is a fixture file, not a
        // suite, and the registry reconciliation fails on a declared path that
        // no token selects.
        'tests/Feature/DoctorAccess/DoctorSingleSessionLeaseTest.php',
        'tests/Feature/DoctorAccess/DoctorSessionForceLogoutTest.php',
        'tests/Feature/DoctorAccess/DoctorSessionLeaseGovernanceTest.php',

        // DOCTOR-ACCESS PR-B — the same reasoning, applied to the branch lock.
        // Declared for the same reason as the three above: the token is what must
        // never be dropped, and these are the only proof that a locked doctor's
        // lists and writes narrow to ONE branch while a doctor with no lock keeps
        // pre-sprint behaviour byte for byte; that cover periods are half-open, so
        // adjacency is ALLOWED and non-overlap is per doctor; that one account can
        // never be both maker and checker even holding the Super Admin bypass; and
        // that a branch decision ends a login session without revoking a device,
        // an authorization or a credential.
        //
        // The registration suite is declared separately below rather than here,
        // because what it defends is PR-A's middleware and not the branch lock.
        'tests/Feature/DoctorAccess/DoctorHomeBranchLockTest.php',
        'tests/Feature/DoctorAccess/DoctorBranchApprovalTest.php',
        'tests/Feature/DoctorAccess/DoctorBranchLockGovernanceTest.php',

        // DOCTOR-ACCESS PR-B, first obligation — the single-session middleware is
        // registered EXACTLY ONCE, in the web group, ahead of the presence touch,
        // and on no route. `route:list` structurally cannot see a group-appended
        // middleware and a production REPL is forbidden, so this suite is the only
        // mechanism that can answer the question at all.
        'tests/Feature/DoctorAccess/DoctorSessionLeaseMiddlewareRegistrationTest.php',

        // STORAGE-PUBLIC-CLINICAL-EVIDENCE-1 — clinical evidence stays off any
        // publicly served disk and is readable only through an authenticated,
        // policy-gated route.
        //
        // This DELIBERATELY BROADENS the registry beyond monitor truthfulness.
        // The precedent is earned: the exposure this suite pins was live in
        // production, was proven with an unauthenticated fetch, and was missed
        // for weeks precisely because nothing in CI asserted it. A control that
        // exists but is never selected by the gate is not a control.
        'tests/Feature/Storage/ClinicalEvidencePrivacyTest.php',
        // DMS-RME-COMPREHENSIVE-CLOSURE-1 PR9 (rule 239, memo M6.2) — the
        // read-only storage usage report prints sizes and counts only: no file
        // name, object key, host path or patient detail, and it writes nothing.
        // Selected by the existing `ClinicalEvidence` token in BOTH variants.
        'tests/Feature/Storage/ClinicalEvidenceStorageUsageReportTest.php',
        /*
         * SECURITY-FIX-DEPLOY-BACKUP-FILE-PERMISSIONS-1 — database dumps must be
         * private from the instant of creation. This suite observes the mode AT
         * CREATION; a rename that dropped it from the gate would let the
         * redirect-then-chmod window return silently.
         */
        'tests/Feature/Deploy/PrivateDatabaseDumpCreationTest.php',
        /*
         * SECURITY-F8-PRIVATE-STORAGE-PATHS-1 — every private disk and dump
         * directory is declared in DMS_PRIVATE_PATHS, the deploy merges the
         * target release's list after the checkout advances, and the real
         * deploy/rollback normalization never widens a private tree. Private
         * disks added after the list was written were left world-readable on the
         * host by every deploy. Selected by the existing
         * `RuntimeIdentityIsolation` token in both critical-gate variants.
         */
        'tests/Feature/Deploy/RuntimeIdentityIsolationPrivatePathsTest.php',
        /*
         * SECURITY-F8B-CONFIG-CACHE-PRIVATE-1 — the isolation gate fails when
         * the declared configuration cache (bootstrap/cache, which holds the
         * database password and the application key once `config:cache` runs)
         * is readable by another local account. Selected by the existing
         * `RuntimeIdentityIsolation` token in both critical-gate variants.
         */
        'tests/Feature/Deploy/RuntimeIdentityIsolationTest.php',
        /*
         * SECURITY-F8C-ENV-COPY-BACKUP-CLASSIFICATION-1 — every secret-bearing
         * environment copy is 0600 and the live file 0640 (INFRA-SEC-ENV-1).
         * This suite matched no critical-gate token before, so the control ran
         * in no required gate. Selected by the `SecretFilePermissionHardening`
         * token in both critical-gate variants.
         */
        'tests/Feature/Deploy/SecretFilePermissionHardeningTest.php',
        /*
         * SECURITY-G7B-APP-KEY-REENCRYPTION-1 — every encrypted model cast is in
         * the rotation registry, values under a previous application key are
         * rewritten and verified, and nothing is written while any value decrypts
         * with no configured key. A rename that dropped this suite from the gate
         * would let a new encrypted column silently keep a retired key alive.
         * Selected by the `AppKeyReencryption` token in both critical variants.
         */
        'tests/Feature/Security/AppKeyReencryptionTest.php',
        /*
         * SECURITY-G7B-APP-KEY-REENCRYPTION-1 — every file that keys an HMAC on
         * the current application key is registered with its rotation
         * behaviour, and the doctor login ticket and device pairing code issued
         * under a previous key are refused (not honoured, not a 500) after
         * rotation. Selected by the `AppKeyReencryption` token in both variants.
         */
        'tests/Feature/Security/AppKeyReencryptionCurrentKeyConsumersTest.php',
        /*
         * SECURITY-G7B-APP-KEY-REENCRYPTION-1 — encrypted cookies and signed
         * URLs made with a previous application key keep working until that key
         * is retired, and are then rejected cleanly (absent cookie, invalid
         * signature, never a 500). The retire step depends on both halves.
         * Selected by the `AppKeyReencryption` token in both variants.
         */
        'tests/Feature/Security/AppKeyReencryptionFrameworkDependenciesTest.php',
        /*
         * SECURITY-G7B-APP-KEY-REENCRYPTION-1 — the recovery paths: every value
         * reads with no previous key once re-encryption is complete; SATUSEHAT
         * snapshots migrate across chunks byte for byte; a backup restored after
         * the old key was retired is refused (nothing written) and recovered with
         * the escrowed key; a rollback after a complete or interrupted
         * re-encryption moves values back; a rollback that drops the new key is
         * refused. Selected by the `AppKeyReencryption` token in both variants.
         */
        'tests/Feature/Security/AppKeyReencryptionRecoveryTest.php',
        /*
         * SECURITY-DEPENDENCY-UPDATES-1 — every package patched for a published
         * advisory stays at or above its first fixed release in composer.lock
         * and package-lock.json, and on the major the application was built
         * for. The audit commands need a live advisory feed; this is the
         * offline half that a lock regression cannot pass. Selected by the
         * `DependencySecurityFloor` token in both critical-gate variants.
         */
        'tests/Feature/Security/DependencySecurityFloorTest.php',

        // FEATURE-DOCTOR-TRUSTED-ANDROID-DEVICE-LOCK-1 Phase 1 — a Doctor is
        // confined to the ACTIVE patients of the treatment room they are online
        // in, and may never print an RME or odontogram.
        //
        // Registered under the ClinicalEvidencePrivacy precedent: this is an
        // authorization boundary, and the only thing standing between a doctor
        // and another room's live patients is a policy guard plus a query scope.
        // Without an explicit token the suite matched no critical filter and 24
        // of its 28 cases ran nowhere in CI — a control nothing selects is not a
        // control.
        'tests/Feature/RME/DoctorRoomScopedAccessAndPrintDenyTest.php',

        // DMS-RME-COMPREHENSIVE-CLOSURE-1 PR8 (rule 238, internal memo
        // 2026-10-17, owner decisions 2026-11-17) — payment totals only with
        // payment authority (M2.5), the planned treatment on the doctor's
        // worklist (M3.2), and a reference for every Bank Transfer payment
        // (M5.1). Selected by the existing `RmePayment` and `DoctorRoomScoped`
        // tokens in BOTH critical variants.
        'tests/Feature/RME/RmePaymentDashboardTotalsVisibilityTest.php',
        'tests/Feature/RME/DoctorRoomScopedWorklistTreatmentTest.php',
        'tests/Feature/RME/RmePaymentTransferReferenceTest.php',

        // DMS-RME-COMPREHENSIVE-CLOSURE-1 memo M2.4 (rule 243 §1, owner revision
        // of rule 93 §12, 2026-11-17) — a Doctor is refused the legacy RME
        // print/export/source PDF, the legacy odontogram source PDF and the PTM
        // print (403, audited), keeps the inline page images and the prescription
        // print; Front Office, Admin Klinik and Supervisor RME keep printing.
        // Selected by the existing `DoctorRoomScoped` token in BOTH critical variants.
        'tests/Feature/RME/DoctorRoomScopedArchiveAndConsentPrintDenyTest.php',

        // DMS-RME-COMPREHENSIVE-CLOSURE-1 memo M2.1/M2.2 (rule 243 §2, PR A1) —
        // the doctor encounter scope behind `rme.doctor_encounter_scope`: flag OFF
        // is the Sprint 66.2 scope exactly; flag ON = in-service window (WITA),
        // read modes, 404 out of scope, writes on the own in-service encounter
        // only, lists mirroring records. Selected by the existing
        // `DoctorPatientScope` token in BOTH critical variants.
        'tests/Feature/RME/DoctorPatientScopeEncounterWindowTest.php',
        // PR A1b (rule 243 §2.5, §2.6) — the sheet write rule re-asserted in the
        // services, histories scoped to the viewer, the access panel and the
        // prior-visit picker status. Same `DoctorPatientScope` token.
        'tests/Feature/RME/DoctorPatientScopeSheetServiceHistoryTest.php',
        // PR A3a (rule 243 §2.11) — the patient's RM workspace under the scope:
        // opened in read mode history or own (the after-service workspace), its
        // sheet navigation, document rail and book page sequence mirroring the
        // sheet read rule, the consent banner never naming another doctor's
        // encounter, the book started on an anchor the doctor may not read
        // (`startBook` = the `appendPage` rule) without naming it or showing its
        // anchor-bound content, a roomless anchor, the working-branch scope at
        // the address, flag OFF parity and the query budget. Same
        // `DoctorPatientScope` token.
        'tests/Feature/RME/DoctorPatientScopePostServiceWorkspaceTest.php',
        // PR A3b (rule 243 §2.11) — the unified RM pages (latest record, patient
        // page, the native leg's count, sort and search), the prescription history
        // and the visit page's follow-up links / the odontogram page's parent card
        // list only records whose visit the doctor may read; flag OFF parity and
        // the index's query count. Same `DoctorPatientScope` token.
        'tests/Feature/RME/DoctorPatientScopeListSurfacesTest.php',
        // Integration onto M3.3 + PTM (rule 243 §2.8, §2.11) — the book's pages
        // by their author stamp (sequence, image routes, version page, print),
        // a book on an unreadable anchor without versions or amendments (the
        // requester included), the PTM banner never describing another doctor's
        // encounter; flag OFF parity. Same `DoctorPatientScope` token.
        'tests/Feature/RME/DoctorPatientScopeAmendmentSurfacesTest.php',
        // Rule 243 §2.12 precondition (b) for ON — the author-stamp filter on
        // EVERY sheet: a per-visit sheet's page written during another doctor's
        // live encounter is neither listed nor served (sequence, both image
        // routes, version page, print; bookless patient, own mode), the writer
        // and the exempt roles unchanged, the stamps resolved in a constant
        // number of queries; flag OFF parity. Same `DoctorPatientScope` token.
        'tests/Feature/RME/DoctorPatientScopeSheetPageAuthorTest.php',
        // Rule 243 §2.12 precondition (a) for ON — the book's anchor content
        // decided on its anchor visit: the doctor of record keeps the book's
        // versions, the amendment, cancel and a new request after the service
        // (WITA boundary); another doctor (own/none), a non-anchor finalizer, a
        // soft-deleted anchor and a context-bound dual role refused, the unlinked
        // 403 kept, Supervisor RME and flag OFF parity. Same `DoctorPatientScope` token.
        'tests/Feature/RME/DoctorPatientScopeBookAnchorContentTest.php',
        // Rule 243 §2.10 "Existence" (precondition for ON) — for a scoped Doctor a
        // missing route-bound visit, sheet or page and a bare abort(404) render the
        // scope's own 404 ("Not Found") byte for byte; flag OFF, the exempt roles
        // and the HTML page unchanged; never a 500. Same `DoctorPatientScope` token.
        'tests/Feature/RME/DoctorPatientScopeNotFoundBodyTest.php',
        // Rule 243 §2.10 "Existence", status-code signal (a) — the online-context
        // gate answers before route-model binding: a session without a context gets
        // the same 403 (JSON) / 302 (HTML) for a missing and an existing id on every
        // context-gated route that binds a record, flag ON and OFF; exempt roles and
        // a live context unchanged; the four session gates one block before binding.
        // Same `DoctorPatientScope` token.
        'tests/Feature/RME/DoctorPatientScopeContextGateExistenceTest.php',
        // Rule 243 §2.10 "Existence", status-code signal (b) — on the ten routes
        // whose FormRequest validated before the policy, a scoped Doctor's invalid
        // body gets the scope's 404 for an out-of-scope record, like a missing id
        // (JSON and HTML, flag ON); flag OFF, the exempt roles, other accounts, the
        // 403s and in-scope validation unchanged. Same `DoctorPatientScope` token.
        'tests/Feature/RME/DoctorPatientScopeValidationExistenceTest.php',
        // Rule 243 §2.10 "Existence", review M-1 and LOW-3 — the route permission /
        // role middleware and the device-session gates answer before route-model
        // binding: the seeded Doctor gets one 403 for a missing and an existing
        // record on a route whose permission it lacks (consent, patient master
        // data, cashier), flag ON and OFF; holders and exempt roles unchanged; an
        // unbound device session one answer for both. Same `DoctorPatientScope` token.
        'tests/Feature/RME/DoctorPatientScopeAccountGateExistenceTest.php',
        // Rule 243 §2.10 residual 2 (68cq) — the Doctor visit print/PDF refusal
        // answers before route-model binding: one 403 for an existing and a
        // missing id, flag ON and OFF; §23 audit kept for an existing visit;
        // print-permitted roles and other refusals unchanged. Same token.
        'tests/Feature/RME/DoctorPatientScopePrintExistenceTest.php',
        // Rule 243 §2.10 residual 2, extension — the odontogram, PTM, legacy
        // archive, staging and oversight download doors refuse a Doctor before
        // the lookup: one 403 for an existing and a missing id, flag ON and OFF;
        // audit rows as before; print-permitted roles unchanged. Same token.
        'tests/Feature/RME/DoctorPatientScopeDocumentPrintExistenceTest.php',
        // O-1 (rule 138 §6, rule 243 §1.8) — the native oversight RME print, PDF and
        // odontogram print refuse a Doctor who also holds an oversight role or the
        // permissions directly: one 403 for any id, flag ON and OFF; oversight and
        // exempt roles, branch scope and the prescription print unchanged; exactly
        // seventeen routes carry the refusal. Same token.
        'tests/Feature/RME/DoctorPatientScopeOversightNativePrintTest.php',
        // Rule 243 §2.10 (c) and (d), owner decisions 2026-12-01 (FIX TO 404) — a
        // visit outside the account's working branch (ClinicVisitPolicy, the visit
        // write requests, the room gate, the service re-assertion) and a
        // clinical-photo upload outside the branch or the doctor-patient scope
        // answer the 404 of a missing visit (status, body, headers; JSON and
        // HTML), before validation, with nothing stored, written or queued;
        // record-independent 403s and every legitimate branch workflow unchanged.
        // Same `DoctorPatientScope` token.
        'tests/Feature/RME/DoctorPatientScopeBranchPhotoExistenceTest.php',
        // Rule 243 §2.10, Finding S (68cq) — the encounter scope answers before the
        // rule 138 room scope: another doctor's visit (any room, branch, state or
        // day) answers a scoped Doctor exactly like a missing id; a readable visit
        // of another room keeps the room 403; permission and print refusals kept;
        // flag OFF and exempt roles unchanged. Same `DoctorPatientScope` token.
        'tests/Feature/RME/DoctorPatientScopeRoomOrderExistenceTest.php',
        // Rule 243 §2.10 (g), PL-1 — the encounter scope answers before the
        // prescription completion lock (rule 228 §8): another doctor's visit in any
        // state, room or branch answers a scoped Doctor's prescription write exactly
        // like a missing id, with nothing written; a readable closed visit keeps the
        // lock; flag OFF and exempt roles unchanged. Same `DoctorPatientScope` token.
        'tests/Feature/RME/DoctorPatientScopePrescriptionLockExistenceTest.php',
        // Rule 243 §2.10 (h), S-OFF — with the flag OFF a visit a Doctor may not read
        // gets one answer whatever its state; the room-rejection audit row is kept.
        // Same `DoctorPatientScope` token.
        'tests/Feature/RME/DoctorPatientScopeStateSignalTest.php',
        // Rule 243 §2.10 (f), N-2 (68cz) — consent void and countersign answer an
        // out-of-scope consent (another doctor's, voided, not in progress, another
        // branch) exactly like a missing consent id; the permission 403 first, the
        // state 403s only for a readable consent; maker ≠ checker and the exempt
        // roles unchanged; flag OFF parity. Same `DoctorPatientScope` token.
        'tests/Feature/RME/DoctorPatientScopeConsentVoidCountersignExistenceTest.php',
        // PR A4 (rule 243 §2.13) — with the flag ON a doctor change on a queued
        // visit or a cancel ends the former doctor's auto_visit row (reason,
        // audited ids only) and an in_progress move only follows its own doctor
        // (refused otherwise, Super Admin bound); the A3 re-review preconditions (a)(b)(c) at the room gate
        // and the workflow tabs; flag OFF parity. Same `DoctorPatientScope` token.
        'tests/Feature/RME/DoctorPatientScopeReassignmentTest.php',
        // PR A4 (rule 243 §2.13) — `rme:doctor-assignments-reconcile`: dry run
        // (counts and visit ids only, the stale open visits and roomless pre-exam
        // anchors reported), digest-confirmed apply setting unassigned_at only,
        // idempotent, sharing its stale predicate with revocation. Same token.
        'tests/Feature/RME/DoctorPatientScopeReconcileCommandTest.php',
        // PR C1 (rule 243 §3, memo M3.1) — doctor-visible patient fields: a
        // Doctor sees the memo list only on every clinical screen (no phone,
        // WhatsApp, email, address or NIK), the consent page masks the NIK and
        // hides the addresses, every other role and the printed consent are
        // unchanged, dual roles get the doctor view; not behind the flag. Same
        // `DoctorPatientScope` token.
        'tests/Feature/RME/DoctorPatientScopeIdentityFieldsTest.php',
        // PR C2 (rule 243 §3) — RM page 1: a new page drawn with the allowed
        // fields only; an old page streamed to a Doctor (clinical and oversight
        // doors, dual roles, inline rows) with the hidden biodata cells blanked
        // (pixel checks), other roles the stored bytes, the stored object never
        // written, a page it cannot redact never served. Same token.
        'tests/Feature/RME/DoctorPatientScopePageOneRedactionTest.php',
        // OD-AGE-1 (owner decision 2026-12-01) — the visit page's "Umur" counts
        // to the clinical (WITA) day through PatientIdentityPresenter, never
        // Patient::age() on the UTC day: 00:00–08:00 WITA birthday, month-end,
        // year-end and 29 February boundaries; parity with the medical-record
        // page. Selected by the existing `ClinicalClock` token in BOTH critical
        // variants.
        'tests/Feature/RME/ClinicalClockVisitPageAgeTest.php',
        // PR A2 (rule 243 §2.10) — the published legacy RME and legacy odontogram
        // archives under the encounter scope: read only inside an own in-service
        // encounter (read mode `history`), 404 outside (rule 99 §1/§2/§11 and
        // rule 97 §5/§6 revised), lists mirroring records, the controller
        // re-assertion past a bypassed policy, flag OFF parity. Selected by the
        // existing `LegacyRme` and `LegacyOdontogram` tokens in BOTH critical variants.
        'tests/Feature/LegacyRme/LegacyRmeDoctorEncounterScopeTest.php',
        'tests/Feature/LegacyOdontogram/LegacyOdontogramDoctorEncounterScopeTest.php',

        // FEATURE-DOCTOR-TRUSTED-ANDROID-DEVICE-LOCK-1 Phase 2 — the clinic
        // device registry: lifecycle, terminal revocation, branch binding,
        // audit, and the guarantee that authentication is NOT coupled to the
        // registry while enforcement is off.
        //
        // Same precedent as the sibling entries above: this is an
        // authorization surface plus a standing no-enforcement contract, and
        // Phase 1 already proved that a suite no filter token selects is a
        // control nothing enforces.
        'tests/Feature/DoctorDevice/DoctorDeviceRegistryTest.php',
        'tests/Feature/DoctorDevice/DoctorDeviceAccessTest.php',

        // FEATURE-DOCTOR-TRUSTED-ANDROID-DEVICE-LOCK-1 Phase 3 — the
        // cryptographic enrolment protocol and the device HTTP channel,
        // including the standing proof that authentication is NOT coupled to
        // the device registry while enforcement is off.
        'tests/Feature/DoctorDevice/DoctorDeviceEnrollmentProtocolTest.php',
        'tests/Feature/DoctorDevice/DoctorDeviceApiAndNoEnforcementTest.php',

        // FEATURE-DOCTOR-TRUSTED-ANDROID-DEVICE-LOCK-1 Phase 3.5 — the release
        // governance that stands between a clinic tablet and a debug-signed,
        // unrecoverably-keyed, un-rollback-able production app.
        //
        // Declared rather than left to the `DoctorDevice` filter token for the
        // reason Phase 1 established: a token match is an accident of naming,
        // and nothing would tell us the day it stopped selecting. What this
        // pins is not hypothetical — a debug-signed release ships a publicly
        // known signing identity, and a lost app signing key destroys every
        // device enrolment in the fleet.
        'tests/Feature/DoctorDevice/DoctorDeviceAndroidReleaseGovernanceTest.php',

        // REVISION-DOCTOR-ANDROID-DIRECT-APK-SIGNING-DISTRIBUTION-1 — the
        // direct-APK release contract. With Google Play out of the chain,
        // nothing between the build and a clinic tablet checks that the
        // artifact is the one DaengtisiaMS signed except this verifier, so the
        // gate has to select the suite that pins it.
        'tests/Feature/DoctorDevice/DoctorDeviceAndroidDirectApkReleaseTest.php',

        // REVISION-ANDROID-RELEASE-READINESS-PHASE4A-PILOT-AUTHORITY-1 — the
        // git trust boundary the readiness gate depends on, and the Phase 4A
        // pilot authorization's bound. Both are the kind of control that fails
        // silently: a wildcard trust exemption still reports GO, and a
        // sign-off read one rung too broadly is a clinic-wide lockout. The
        // gate has to select the suite that would notice.
        'tests/Feature/DoctorDevice/DoctorDeviceAndroidRuntimeIdentityReadinessTest.php',

        // EVIDENCE-PHASE4A-REAL-DEVICE-KEYINFO-PREFLIGHT-1. The hardware gate
        // for the pilot tablet: the key the app generates must measure
        // TRUSTED_ENVIRONMENT or STRONGBOX and be non-exportable, a device
        // capability flag is never accepted as proof of it, and the pass must
        // move signing, enrolment and enforcement not at all.
        'tests/Feature/DoctorDevice/DoctorDeviceAndroidRealDevicePreflightTest.php',

        // PRODUCTION-ANDROID-SIGNING-CUSTODY-READINESS-1. The custody
        // designation for a key that cannot be replaced, and the separation
        // between a destination being READY and a backup EXISTING.
        //
        // Declared rather than left to the `DoctorDevice` filter token for the
        // reason Phase 1 established. The specific failure this selects for is
        // silent in the worst way: config drifting until the scanner announces
        // three encrypted backups that were never written, read by someone
        // deciding whether it is safe to proceed. A gate that stopped running
        // would not say so, and the first evidence of the drift would be a
        // lost key with no recoverable copy.
        'tests/Feature/DoctorDevice/DoctorDeviceAndroidSigningCustodyReadinessTest.php',

        // PRODUCTION-ANDROID-SIGNING-KEY-PROVISIONING-1. The production
        // signing identity now EXISTS, which inverts the risk this registry
        // entry guards. The custody suite above was declared because config
        // could drift into claiming backups nobody wrote; this one is declared
        // because config can now drift into claiming a release is installable.
        //
        // It pins the split between the certificate being RECORDED (evidence
        // that a key exists) and PINNED (the trust anchor that arms
        // android:verify-release), and it proves the verifier does not fall
        // back to the recorded value. If that fallback ever appeared, every
        // install-time authenticity control would be armed by a governance
        // record instead of by an explicit decision — and nothing else in the
        // tree would notice.
        'tests/Feature/DoctorDevice/DoctorDeviceAndroidSigningKeyProvisioningTest.php',

        // PRODUCTION-ANDROID-SIGNING-CERTIFICATE-PIN-1. The trust anchor is
        // now ARMED, which makes this the highest-consequence entry in the
        // list: `android:verify-release` compares a candidate APK against this
        // one config value, and with Google Play out of the chain nothing else
        // stands between a substituted artifact and a clinic tablet.
        //
        // Declared rather than left to the `DoctorDevice` token for the reason
        // Phase 1 established, and for a sharper one. The failure this selects
        // for is a SILENT semantic drift: reporting and enforcement each used
        // to carry their own copy of "is this a fingerprint", and while they
        // disagreed the command printed PINNED=true for a value the verifier
        // was rejecting. The copies are now one class, and these tests are
        // what notices if a future edit reintroduces a second opinion — or
        // widens the accepted form, or lets a prefix match, or lets a
        // substituted signer through.
        'tests/Feature/DoctorDevice/DoctorDeviceAndroidCertificatePinTest.php',

        // PRODUCTION-ANDROID-RELEASE-APK-EVIDENCE-1 — the mechanical guard
        // against running an interactive REPL on production. Registered rather
        // than left to a token match because the prohibition already failed
        // twice as prose, and a guard nothing selects is prose again.
        'tests/Feature/Deploy/ProductionShellCommandGuardTest.php',

        // REVISION-PRODUCTION-SIGNING-CUSTODIAN1-ENCRYPTED-VAULT-1 — declared
        // for the same reason and one sharper one. The suite it replaces the
        // gap in already existed and still passed while `disk_encryption =>
        // true` described a workstation with no encryption on it, so the
        // failure mode here is not a gate that stops running but a gate that
        // keeps running against a boolean nobody measured. These tests pin the
        // host fact as false and force every clause of the vault record to be
        // real, which only helps for as long as they are actually selected.
        'tests/Feature/DoctorDevice/DoctorDeviceCustodian1EncryptedVaultTest.php',

        // REVISION-DOCTOR-AUTO-DEVICE-APPROVAL-APP-ONLY-LOGIN-1 — the
        // doctor/device authorization lifecycle, the automatic request on first
        // app login, the approval inbox's authority, and the app-only gate.
        //
        // Declared rather than left to the `DoctorDevice` filter token for the
        // reason Phase 1 established: a token match is an accident of naming and
        // nothing would tell us the day it stopped selecting. What these pin is
        // not hypothetical in either direction. One direction is a bypass — a
        // refused doctor re-queueing themselves, a session outliving the tablet
        // it was approved on. The other is worse: the enforcement-OFF cases are
        // the only thing standing between shipping this capability and locking
        // every doctor out of a live clinic, and a suite the gate does not run
        // cannot stop that.
        'tests/Feature/DoctorDevice/DoctorDeviceAuthorizationLifecycleTest.php',
        'tests/Feature/DoctorDevice/DoctorDeviceAppLoginRequestTest.php',
        'tests/Feature/DoctorDevice/DoctorDeviceEnforcementGateTest.php',
        'tests/Feature/DoctorDevice/DoctorDeviceApprovalAccessTest.php',

        // REVISION-TELKOMAS-BRANCH-CODE-TKM1-TO-TLK1-1 — the branch-code alias
        // policy and the collision-safe rename that depends on it.
        //
        // This meets the bar the STORAGE-PUBLIC-CLINICAL-EVIDENCE-1 entry set,
        // for the same reason: the failure these pin was LIVE in production, not
        // hypothetical. Production had already been renamed TKM1 -> TLK1 by hand
        // while the code had not, so RM-derived branch derivation resolved to no
        // branch at all and one patient's legacy archive was unreachable — and
        // nothing in CI asserted otherwise. The same drift would have let the
        // branch seeder create a SECOND "Cabang Telkomas", splitting one clinic's
        // patients across two branch ids, which is the isolation boundary.
        //
        // Declared here rather than left to the filter token because branch
        // identity and a collision-safe patient-identifier migration are exactly
        // the controls that must never quietly stop being selected.
        'tests/Feature/Branch/TelkomasBranchCodeAliasTest.php',
        'tests/Feature/Branch/TelkomasBranchCodeMigrationTest.php',

        // REVISION-SUNU-BRANCH-CODE-SUN4-TO-SPN4-1 — the same two controls for
        // the SECOND branch that was renamed, Cabang Sunu.
        //
        // Declared explicitly rather than trusted to a filter token, because a
        // token match is an accident of naming: `Branch` selects these today,
        // and nothing would tell us the day it stopped. The drift these pin was
        // live in production for the same reason Telkomas' was — the branch row
        // read SPN4 while the application still said SUN4, so one patient's
        // Nomor RM named a branch code that existed nowhere and the ACTIVE
        // rollout wave listed a spelling the branch master no longer used,
        // locking an approved branch out of its own wave.
        //
        // That this is the second occurrence is the argument, not a reason to
        // relax: a renamed branch is now a recurring operation, and the alias
        // registry plus the collision-safe migration are what keep it safe.
        'tests/Feature/Branch/SunuBranchCodeAliasTest.php',
        'tests/Feature/Branch/SunuBranchCodeMigrationTest.php',

        // FIX-RECEIPT-PDF-TEXT-CONTIGUITY-1 — the Full Suite baseline contract,
        // and the receipt regression that proved it had a hole.
        //
        // Both are selected today, but only through a filter token that any
        // future edit could drop silently. The one authorised consolidated Full
        // Suite (run 32700184849) reddened on exactly the shape this guard now
        // pins, and it reddened because the guard did not yet cover assertions
        // against PDF-extracted text. Declaring them here makes the selection
        // enforced rather than incidental — the same reasoning the entry above
        // records: a control that exists but is never selected is not a control.
        'tests/Feature/Cicd/FullSuiteBaselineContractTest.php',
        'tests/Feature/RME/RmeReceiptOnePageTest.php',

        // FIX-PDF-TEMPFILE-LEAK-1 — the temporary-file ownership contract for
        // the shared PDF inspection helper.
        //
        // The helper this pins is called by every PDF assertion in the suite,
        // so a regression in it leaks once per assertion rather than once. It
        // is selected today by the `Cicd` token, but the leak it closes was
        // invisible for the same reason the entries above were: nothing
        // required ever asserted the property. Declaring it makes the
        // selection enforced rather than incidental.
        'tests/Feature/Cicd/PdfTempFileLifecycleContractTest.php',

        // FIX-TEST-TEMPFILE-SIBLING-LEAKS-1 — the same ownership contract for
        // the artifacts that must OUTLIVE their creator, which no `finally`
        // can reach. Ten prefixes across eight test files had accumulated 392
        // orphans between them; six of those call sites had no cleanup on any
        // path at all. Declared here for the same reason as the entry above:
        // the property is only protected if something required asserts it.
        'tests/Feature/Cicd/TempFileSiblingLeakContractTest.php',

        // REVISION-RME-CONSENT-ODONTOGRAM-PRECONSENT-EDIT-1 — the clinical
        // authorization boundary this revision moves, and the three conditions
        // it deliberately does NOT move.
        //
        // Declared rather than left to a filter token for the exact reason this
        // registry exists. The suite happens to be selected today by the bare
        // `Odontogram` token, i.e. by a substring of its filename — the same
        // "coverage rested on a filename coincidence" failure the docblock above
        // describes. What it pins is not cosmetic: that charting is permitted
        // before consent, and that the RME gate, the finish-examination gate,
        // the actor/branch/patient scope, the examination-started precondition
        // and the permanent read-only status of historical charts all survive
        // that change. A future rename must move this coverage, never drop it.
        'tests/Feature/RME/RmeConsentOdontogramPreConsentEditTest.php',

        // FIX-CI-GATE-WORKDIR-TEMPFILE-LEAK-1 — R-22. The registry above is the
        // OWNER, but nothing required that governed test code actually go
        // through it, so two release-gate call sites allocated their workdir
        // with a raw mkdir and stranded 18 trees per green run. This suite
        // asserts the property the registry cannot assert about itself: that
        // the surface uses the allocation API at all, under any prefix,
        // including one nobody has registered anywhere.
        'tests/Feature/Cicd/CiGateWorkdirOwnershipContractTest.php',
        // OD-MG-AGG-1 - the aggregate merge gate's fail-closed verdict. Selected by
        // the `Cicd` token; declared so a rename cannot unselect it silently.
        'tests/Feature/Cicd/AggregateMergeGateTest.php',

        // BUGFIX-LEGACY-ODONTOGRAM-QUEUE-CONSUMER-1 — the producer ↔ consumer
        // contract for dedicated queues.
        //
        // Declared here for the reason the entries above record, with a second
        // production incident behind it rather than one. A queue nobody
        // consumes produces no error, no failed job and no log line; the only
        // thing that can catch it is a check that runs. This suite lives under
        // tests/Feature/Queue, which no existing filter token selected, so
        // without both this declaration and its token in the filter it would
        // have been a control that exists and never runs — exactly the shape
        // this sprint was called in to fix.
        'tests/Feature/Queue/QueueProducerConsumerParityTest.php',

        // FEATURE-LEGACY-IMPORT-HUB-1 — the daily admission ceiling on legacy
        // imports, and its wiring into all three importers.
        //
        // DECLARED DELIBERATELY, ON THE STORAGE-PUBLIC-CLINICAL-EVIDENCE-1
        // PRECEDENT. This is a production admission control on a surface that
        // writes patient master data and clinical archives, and its most likely
        // failure is silent: an importer that simply stops calling the counter
        // leaves every quota unit test green while the ceiling stops existing.
        // A mutation run confirmed that shape — unwiring each importer in turn
        // was caught ONLY by the integration suite. Selection is therefore
        // enforced here rather than left to resting on the `LegacyImportHub`
        // filter token, which a future edit could drop silently.
        //
        // The concurrency suite is deliberately NOT declared: it skips on any
        // driver without row locks, and CI runs SQLite, so declaring a suite
        // that can only ever skip there would read as evidence it is not.
        'tests/Feature/LegacyImportHub/LegacyImportHubQuotaTest.php',
        'tests/Feature/LegacyImportHub/LegacyImportHubIntegrationTest.php',

        // REVISION-SUNU-LEGACY-IMPORT-UNLIMITED-ADMIN-ACCESS-1 — the owner's
        // decision that there is NO daily business quota, and the proof that
        // removing the count did not remove a single other gate.
        //
        // DECLARED FOR THE SAME REASON AS THE TWO SUITES ABOVE. The failure
        // this guards against is silent in both directions: a reintroduced
        // ceiling would stall a live migration at 100 records with no error
        // anyone reads as a regression, and a reading of "unlimited" as
        // "ungated" would quietly widen admission, permissions or backpressure
        // while every quota test stayed green. Selection is pinned here rather
        // than resting on the `LegacyImportHub` filter token.
        'tests/Feature/LegacyImportHub/SunuLegacyImportUnlimitedAccessTest.php',

        // BUGFIX-NEW-VISIT-PATIENT-SEARCH-RUNTIME-1 — the patient selector
        // behind "Kunjungan Baru", and the SQL-level guard on the fault that
        // took it down in production.
        //
        // DECLARED ON THE STORAGE-PUBLIC-CLINICAL-EVIDENCE-1 PRECEDENT, and
        // this entry is the reason the precedent keeps earning itself. The
        // combobox suite already existed, already covered branch scope, IDOR,
        // privacy, bounds and wildcards — and matched NO token in either
        // critical filter. It therefore only ever ran where a developer ran it:
        // on SQLite. The one combination that fails is PostgreSQL on PHP <= 8.3,
        // which is exactly what the gate runs and exactly what serves
        // production, so a control that was written correctly still let a total
        // outage of the registration workflow reach real operators.
        //
        // Declaring both files makes that selection enforced instead of
        // incidental: coverage that nothing required is not coverage.
        'tests/Feature/RME/NewVisitPatientSearchComboboxTest.php',
        'tests/Feature/RME/NewVisitPatientSearchRuntimeTest.php',

        // REVISION-NEW-VISIT-GLOBAL-PATIENT-LOOKUP-1 — the global patient
        // identity lookup, and the boundary it deliberately does NOT cross.
        //
        // Declared for the same reason as the two entries above, plus one this
        // sprint adds: it holds a distinction that is easy to erase by accident.
        // Identity lookup is global; visit branch authority is not. A future
        // change that lets the patient's origin branch (or a request branch_id)
        // decide the visit branch would register people at the wrong clinic and
        // would still look correct in every branch-scoped test that remains.
        // The suite also pins the widened scope's disclosure ceiling — four
        // identity fields — which now spans the whole registry rather than one
        // branch, so a leak here is worth more to an attacker than it was.
        'tests/Feature/RME/NewVisitGlobalPatientLookupTest.php',

        // REVISION-REGISTRATION-KTP-CAMERA-OCR-1 — KTP camera capture + OCR
        // suggestions. Pins that OCR can never invent identity data (missing =
        // null, invalid = not offered, NIK never used to fill the birth date),
        // that applied OCR values need an explicit operator confirmation, that
        // the parse endpoint stores/logs nothing and is no duplicate oracle,
        // and the upload hardening (header-checked decompression bomb, per-user
        // temp isolation, retake discard). The `PatientKtp` token also selects
        // the Sprint 61.1 KTP suites, which no critical token reached before.
        'tests/Feature/RME/PatientKtpCameraOcrTest.php',

        // PHASE-1-PATIENT-KTP-CAMERA-OCR-SUPERVISED-PILOT — the server-side pilot
        // gate. Pins that the global flag alone enables NOBODY (no "everyone"
        // mode), that eligibility needs the explicit cohort + the single approved
        // branch resolved server-side + the pilot period + an approved bound
        // tablet, and that every denial hides both the parse endpoint and the
        // camera UI while manual registration keeps working. Selected by the
        // existing `PatientKtp` token; declared here so a rename cannot drop it.
        'tests/Feature/RME/PatientKtpCameraOcrPilotTest.php',

        // REVISION-PATIENT-KTP-OCR-FIELD-BASED-ROI-1 — the server side of the
        // hybrid read. Pins that two disagreeing reads are never resolved by
        // OCR confidence (value null, both listed, nothing pre-selected), that
        // an invalid field read is never offered, that a field read cannot
        // address another field (the server chooses each label), that the NIK
        // cross-check still runs on the reconciled values, and that the field
        // payload is bounded and stays behind the pilot gate. Selected by the
        // existing `PatientKtp` token; declared so a rename cannot drop it.
        'tests/Feature/RME/PatientKtpOcrFieldRoiTest.php',

        // PHASE-3-PATIENT-KTP-ROI-OCR-CLINICAL-PILOT-1 — consent before KTP OCR
        // (pilot decision D7). Pins the approved wording verbatim and versioned
        // (never from the environment, never a partial text), that the parse
        // endpoint refuses OCR text without the KTP holder's consent for the
        // CURRENT wording while the pilot gate still answers 404 first, that a
        // declining holder keeps manual registration, and that no consent record
        // is invented. Selected by the existing `PatientKtp` token; declared so a
        // rename cannot drop it.
        'tests/Feature/RME/PatientKtpOcrConsentTest.php',

        // REVISION-PATIENT-KTP-LIVE-FIELD-OVERLAY-OCR-1 — live field overlay on
        // the camera preview. Pins that the overlay markup is rendered only
        // inside the pilot-gated camera block and after the D7 consent panel,
        // carries no script, URL or server-side state, and that the release adds
        // no route (the parse endpoint still refuses text without consent). The
        // browser logic is pinned by tests/js/ktp-live-overlay.test.mjs (run by
        // the quality gate). Selected by the existing `PatientKtp` token;
        // declared so a rename cannot drop it.
        'tests/Feature/RME/PatientKtpLiveFieldOverlayTest.php',

        // AUDIT-PATIENT-KTP-ARCHIVE-PERSISTENCE-1 — the KTP photo becomes the
        // patient's archive (same bytes, right patient, readable after the
        // session) or the operator is told it did not; filesystem/database
        // consistency (empty temp, checksum identity, read-back, row
        // compensation) and private serving. The browser half (a cleared or
        // replaced photo never stays attached) is pinned by
        // tests/js/ktp-camera-ocr-token.test.mjs (run by the quality gate).
        // Selected by the existing `PatientKtp` token; declared so a rename
        // cannot drop it.
        'tests/Feature/RME/PatientKtpArchivePersistenceTest.php',

        // SECURITY-PATIENT-KTP-ARCHIVE-BRANCH-ISOLATION-1 — a stored KTP card
        // is served only to an operator whose server-resolved working branch is
        // the branch it was captured at, or to an explicitly privileged account;
        // a refusal is a 404 identical to a missing document, provenance is
        // write-once on the document, unknown provenance fails closed, and the
        // evidence backfill writes nothing on a dry run. Its likely regression
        // is silent (a future change reads the patient's editable branch again,
        // or drops the per-document check from the controller) and returns a
        // 200, so it must never drop out of the critical gate. Selected by the
        // existing `PatientKtp` token; declared so a rename cannot drop it.
        'tests/Feature/RME/PatientKtpArchiveBranchIsolationTest.php',

        // GOVERNANCE-PATIENT-KTP-NEW-PATIENT-ONLY-1 — owner decisions (rule 184):
        // KTP capture exists only on the two new-patient registration surfaces;
        // an existing, repeat-visit or legacy-imported patient is registered with
        // no KTP photo, scan or OCR; one global patient identity is reused across
        // branches while the stored image keeps its capture branch through a
        // cross-branch visit and a merge. Every likely regression here is silent
        // (a `required` slips onto the token, a capture section lands on the
        // edit page, a merge rewrites provenance) and blocks a clinic visit or
        // widens an identity-card read, so it must never leave the critical gate.
        // Selected by the existing `PatientKtp` token; declared so a rename
        // cannot drop it.
        'tests/Feature/RME/PatientKtpNewPatientOnlyGovernanceTest.php',

        // FEATURE-DAILY-BRANCH-CONTEXT-LOCK-1 — the daily working-branch lock
        // for Kasir and Admin Klinik, and the Super Admin approval that is the
        // only way past it.
        //
        // DECLARED ON THE SAME PRECEDENT AS THE TWO ENTRIES ABOVE. This is a
        // persistent authorization boundary over a FINANCIAL scope: the branch
        // it pins decides which invoices, receivables and payments a cashier may
        // act on. Its most likely failure is silent — a future caller that moves
        // the working branch without going through the guard, or an
        // `activeContextBranchId()` that stops consulting the durable authority,
        // leaves every unit assertion green while the lock stops existing.
        //
        // Nothing else in the suite would notice: before this sprint the free
        // re-selection was the DOCUMENTED behaviour, so no existing test
        // forbids it. Selection is therefore enforced here rather than left to
        // rest on a filter token a future edit could drop silently.
        //
        // The concurrency suite is deliberately NOT declared, for exactly the
        // reason stated above: it skips on any driver without row locks, and CI
        // runs SQLite.
        'tests/Feature/AccessControl/DailyBranchContextLockTest.php',
        'tests/Feature/AccessControl/DailyBranchContextBypassTest.php',
        'tests/Feature/AccessControl/BranchChangeApprovalTest.php',
        'tests/Feature/LegacyImportHub/LegacyImportHubSurfaceTest.php',

        // REVISION-RME-REPORTS-TODAY-DEFAULT-1 — the RME reports' default period.
        // Declared for the same reason as the branch-lock suites above: the
        // guarantee is a NEGATIVE one (a bare report, and its CSV export, must
        // never return the branch's whole history), and an all-history default
        // was the DOCUMENTED behaviour until this sprint, so no other test
        // forbids it. The suite also carries the branch × date matrix proving a
        // historical filter cannot widen the authorised branch scope.
        'tests/Feature/RME/RmeReportTodayDefaultTest.php',
        /*
         * DMS-SPN4-READY-PILOT-1 G6 / REM-1 (CG-19) — the branch authority and the
         * patient data completeness audit. G4 found these suites matched by no
         * critical token in either variant, so a change to BranchContext, the
         * working-branch scope or the completeness audit could merge without them
         * running; LabIntegrationTest (branch carried onto lab case candidates) ran
         * only in the selective `Lab` job. Selected by the `BranchContext`,
         * `PatientDataCompleteness` and `LabIntegration` tokens added to BOTH
         * critical variants; declared so a rename cannot drop them.
         */
        'tests/Feature/Branch/BranchContextTest.php',
        'tests/Feature/Branch/BranchContextFallbackTest.php',
        'tests/Feature/RME/FixClinicOpsWorkingBranchContextTest.php',
        'tests/Feature/RME/PatientDataCompletenessAuditTest.php',
        'tests/Feature/RME/LabIntegrationTest.php',
        // DMS-SPN4-READY-PILOT-1 R6-B2 (rule 245 #6; owner decisions D-Q3-a, D-Q3-b):
        // every table has exactly one runtime privilege class (the historical
        // registry, or #[RuntimePrivilegeClass] on a later migration); the check
        // against the PostgreSQL 16 schema fails closed; no migration grants,
        // revokes or changes a role. Selected by the `FoundationGovernance` token
        // in BOTH critical variants; declared so a rename cannot drop it.
        'tests/Feature/Foundation/FoundationGovernanceRuntimePrivilegeRegistryTest.php',
        // DMS-SPN4-READY-PILOT-1 R6-B2b (rule 245 #2, A-17; OD-R6-1): the
        // `pgsql_migrate` connection fails closed (no password or URL, Unix socket,
        // valid and distinct roles, `current_user` asserted) on connect and on
        // every reconnect. The PostgreSQL role scenarios run only against a private
        // role-test cluster: no CI job provides one yet, so in CI they SKIP (never
        // reported as a pass) until PB-7 adds the role-separation job. Selected by
        // the `FoundationGovernance` token in BOTH critical variants; declared so a
        // rename cannot drop it.
        'tests/Feature/Foundation/FoundationGovernanceMigrationConnectionTest.php',
        // DMS-SPN4-READY-PILOT-1 R6-B3 (rule 245 #6; D-Q3-b; Design Lock §12.5,
        // §13.4 N-9): foundation:db-privilege-apply prints and applies exactly the
        // class grants (dry run by default, --apply on pgsql_migrate only, one
        // transaction, exact rollback) and foundation:db-privilege-check verifies
        // read-only, as the runtime, that the database matches. The PostgreSQL
        // role scenarios run only against a private role-test cluster: in CI they
        // SKIP (never reported as a pass) until PB-7 adds the role-separation job.
        // Selected by the `FoundationGovernance` token in BOTH critical variants;
        // declared so a rename cannot drop it.
        'tests/Feature/Foundation/FoundationGovernanceDbPrivilegeTest.php',
        // OD-R6-2 v20 §4.2 item 17: the committed A27 method (a) pack, comparison
        // tool and domain-reduction predicate keep their pinned sha256 values.
        // Selected by the `FoundationGovernance` token in BOTH critical variants.
        'tests/Feature/Foundation/FoundationGovernanceA27Item17PackTest.php',

        // BUGFIX-RME-PRECONSENT-FIRST-PAGE-UI-GATE-1 — the clinical UI capability
        // must mirror the server capability for the same act.
        //
        // DECLARED ON THE STORAGE-PUBLIC-CLINICAL-EVIDENCE-1 PRECEDENT, which
        // this entry meets on its own terms: the mismatch it pins was LIVE in
        // production. A doctor with an unconsented in-progress examination was
        // offered "Buat Halaman RM Pertama" and the server refused the create,
        // because the empty state gated on MedicalRecordPolicy::create — a
        // permission — while the act is gated by
        // RmeVisitConsentService::canAuthorRmeForPatient(). Nothing in CI
        // asserted the two agreed, so the drift was invisible for as long as it
        // existed.
        //
        // What makes declaration worth more than the token here is the shape of
        // the likely regression. The failure mode is a UI that becomes MORE
        // permissive than the service, and that direction produces no error, no
        // exception and no log line — only a control that fails when pressed.
        // The suite also pins the two boundaries a careless "align the UI"
        // change would take with it: the odontogram stays editable before
        // consent, and finishing the examination stays refused. Coverage that
        // nothing required is not coverage.
        'tests/Feature/RME/RmePreConsentFirstPageUiGateTest.php',

        // PWA-FOUNDATION-1. The service worker's cache policy is the only thing
        // standing between an installed clinic device and a copy of patient,
        // billing or report content written to disk by the browser, where no
        // Laravel policy, BranchContext scope or audit trail reaches it.
        //
        // Declared rather than left to the `Pwa` filter token for the reason
        // Phase 1 established, and the shape of the likely regression makes the
        // distinction matter more than usual: widening CACHE_ALLOWLIST is a
        // one-line edit that produces no error, no exception and no log line —
        // only clinical data at rest on a device. The suite sweeps the COMPLETE
        // route table and asserts every registered URI is refused, so it is
        // exactly the check that would notice. A rename must move that
        // coverage, never quietly delete it.
        'tests/Feature/Pwa/PwaServiceWorkerCachePolicyTest.php',

        // REVISION-RME-VISIT-DETAIL-INVOICE-REGISTRATION-UX-1. The printed RME
        // invoice is a financial document handed to the patient: every amount
        // must be the stored canonical value, the document must refuse to look
        // settled when it does not reconcile, and a cashier route must refuse an
        // invoice paired with a visit it was not raised for (otherwise one
        // patient's name, RM and phone print beside another patient's money).
        // Every one of those regressions is silent — a wrong number on paper, or
        // a page that renders when it should 404. Selected by the
        // `RmeInvoiceRedesign` token; declared so a rename cannot drop it.
        'tests/Feature/RME/RmeInvoiceRedesignTest.php',

        // Same sprint. The visit type is derived on the server and any
        // client-submitted value is ignored; an explicitly selected but invalid
        // prior visit is rejected, never downgraded to "Baru". A regression here
        // is a tampered request that silently changes control-chain billing.
        // Selected by the `VisitTypeServerDerivation` token; declared so a rename
        // cannot drop it.
        'tests/Feature/RME/VisitTypeServerDerivationTest.php',

        // FEATURE-RME-BILLING-REFUND-1 / Phase 0. A refund is only as trustworthy
        // as the ledger it refunds against. These suites pin that invoice
        // creation and payment recording are audited (PII-free, committed with
        // the fact), that a visit cannot get two active invoices under real
        // concurrency (PostgreSQL row locks — the race suite skips on SQLite and
        // runs here), that paid_at can never lie in the future on any of the
        // three payment paths, and that a recorded payment cannot be re-amounted,
        // re-dated, re-pointed or deleted through the application. Every one of
        // those regressions is silent: an unaudited payment, a duplicate invoice
        // or a rewritten ledger renders a 200. Selected by the `RmeBillingRefund`
        // token, added to BOTH critical-gate variants; declared so a rename
        // cannot drop them.
        'tests/Feature/RME/RmeBillingRefundPhase0FinancialPrerequisitesTest.php',
        'tests/Feature/RME/RmeBillingRefundPhase0InvoiceRaceConcurrencyTest.php',

        // DEV-AI-CLAUDE-MEMORY-OPTIMIZATION-1 — the AI instruction system.
        // CLAUDE.md is loaded into every Claude Code session; this suite keeps
        // it within budget, keeps every critical global rule (CG-01..CG-24)
        // with its content, keeps every .claude/rules/ file validly
        // path-scoped (an unparseable or unscoped rule loads everywhere; a
        // glob that matches nothing never loads) and proves the 240-record
        // archive lossless against its manifest. Every regression here is
        // silent: nothing errors, the next session simply loses a rule or
        // pays for 659K tokens again. Selected by the `Devflow` token;
        // declared so a rename cannot drop it.
        'tests/Feature/Foundation/DevflowAiInstructionSystemTest.php',
        'tests/Feature/Foundation/FoundationGovernanceSimpleDevelopmentCicdTest.php',

        // CICD-GOVERNANCE-EVALUATION-MEMO-1 — one governance evaluation computes
        // each enterprise gate (ENT-5..ENT-16) once. The gates re-verify their
        // predecessors with fresh instances, so the chain doubled at every level
        // and one governance summary rebuilt ENT-5 2,080 times. The memo lives
        // for the outermost evaluation only; this suite pins both that it
        // removes the recomputation and that it never serves a result across
        // evaluations, after an exception, or with the kill switch off. Both
        // failure modes are silent: one is a slow gate, the other a stale GO.
        // Selected by the `FoundationGovernance` token; declared so a rename
        // cannot drop it.
        'tests/Feature/Foundation/FoundationGovernanceEvaluationMemoTest.php',
        // DMS-SPN4-READY-PILOT-1 R6-B5 (rule 248 layer 1; owner decision D-Q4-a):
        // the audit, status-log and financial event tables refuse UPDATE, DELETE
        // and TRUNCATE (model and PostgreSQL trigger); a lab order with status logs
        // and a user with audited actions cannot be deleted; the inventory ledger
        // only takes a first batch link of its own product and branch; the guards
        // hold for a non-owner runtime. Selected by the `FoundationGovernance`
        // token in BOTH critical variants; declared so a rename cannot drop it.
        'tests/Feature/Foundation/FoundationGovernanceAuditAppendOnlyTest.php',
        // DMS-SPN4-READY-PILOT-1 R6-B3 follow-up N5 (owner decisions OD-N5-1,
        // OD-N5-3): the six foreign keys of trx_rme_payments restrict on update
        // and on delete, so re-keying or hard-deleting a parent can never rewrite
        // or erase a payment's branch, invoice, visit, patient, cashier or method
        // with the owner's rights, also for a non-owner runtime; the migration is
        // idempotent, drift-refusing and reverses exactly. A regression is silent:
        // the parent change succeeds and the payment moves. Selected by the
        // `FoundationGovernance` token in BOTH critical variants; declared so a
        // rename cannot drop it.
        'tests/Feature/Foundation/FoundationGovernancePaymentForeignKeyActionsTest.php',
        // RME-PREVISIT-CONSENT-GATE-1 PR-B (68jm §2.4, 68jn B and C, 68jo AM-1):
        // the database layer of the pre-visit General Consent gate. SUSPENDED
        // refuses every new visit; ACTIVE requires an unvoided consent of the same
        // patient and branch signed on the visit's WITA day; one consent, one
        // visit; the visit link is insert-only; a consent is never deleted and its
        // evidence never changes; patient_id moves only for the merge case the
        // transaction names; a switch never returns to INACTIVE. A regression is
        // silent: a visit registers without consent, or evidence is rewritten.
        // Selected by the `FoundationGovernance` token in BOTH critical variants;
        // declared so a rename cannot drop it.
        'tests/Feature/Foundation/FoundationGovernancePrevisitConsentGateSchemaTest.php',
        // The same PR: a patient merge and its reversal re-point the General
        // Consent through the guard, keep every evidence column, and list the
        // moved ids in the append-only audit row. Without it the new foreign key
        // to mst_patients would refuse every merge, or a merge would fail on the
        // guard. Selected by the `PatientMerge` token in BOTH critical variants.
        'tests/Feature/PatientMerge/PatientMergeRegistrationConsentTest.php',
        // RME-PREVISIT-CONSENT-GATE-1 PR-C (68jl §4.3, 68jm §1.3 and §3, 68jn A
        // and C, 68jo AM-1 and S1): the General Consent service and the
        // registration gate. ClinicVisitService::create() registers a visit only
        // on a valid, unused, same-patient, same-branch, same-WITA-day consent
        // whose file and digests verify (no role bypass, Super Admin bound);
        // SUSPENDED refuses every registration; "Mulai Pemeriksaan" needs a linked
        // verifying consent; one consent, one visit under two sessions; the
        // Owner switch command and the read-only check. A regression is silent: a
        // visit registers without consent, or a consent is used twice. Selected
        // by the `FoundationGovernance` token in BOTH critical variants; declared
        // so a rename cannot drop them.
        'tests/Feature/Foundation/FoundationGovernancePrevisitConsentGateServiceTest.php',
        'tests/Feature/Foundation/FoundationGovernancePrevisitConsentGateRegistrationTest.php',
        'tests/Feature/Foundation/FoundationGovernancePrevisitConsentGateCommandsTest.php',
        'tests/Feature/Foundation/FoundationGovernancePrevisitConsentGateBranchScopeTest.php',
        'tests/Feature/Foundation/FoundationGovernancePersetujuanUmumClauseHashPinTest.php',

        // CICD-COMPOSER-CACHE-RELEASE-GATES-1 — every GitHub-hosted job that
        // runs `composer install` restores Composer's download cache first, keyed
        // on composer.lock; nothing caches vendor/, and the self-hosted runner
        // keeps its own persistent cache. A job added without the cache is not
        // an error anywhere else, only a slower run that also fails whenever
        // Packagist is unreachable. Selected by the `Cicd` token; declared so a
        // rename cannot drop it.
        'tests/Feature/Cicd/ComposerCacheCoverageTest.php',

        // SECURITY-F1-CLOSE-PUBLIC-REGISTRATION-1 — there is no public
        // self-registration, and an authenticated user without a role reaches
        // only their own profile and notifications (decision D1). Reopening the
        // route, or an authenticated route that forgets to authorize, is silent:
        // it renders a 200. Selected by the `PublicRegistrationClosed` token in
        // BOTH critical variants; declared so a rename cannot drop it.
        'tests/Feature/Auth/PublicRegistrationClosedTest.php',

        // SECURITY-F2-DENY-SELF-DELETION-1 — a user cannot delete their own
        // account (decision D2). The removed DELETE /profile hard-deleted the
        // user row, nulling clinical attribution and cascading audit trails —
        // silently, with a redirect. Selected by the `AccountSelfDeletionDenied`
        // token in BOTH critical variants; declared so a rename cannot drop it.
        'tests/Feature/Auth/AccountSelfDeletionDeniedTest.php',

        // SECURITY-F7-SATUSEHAT-RESET-GUARD-SELECTION-1 — the SATUSEHAT
        // synthetic-pilot reset force-deletes visits, records, invoices and
        // patients. It is scoped to the synthetic branch and aborts on real
        // data, and these two suites prove it — but no critical-gate token
        // selected them, so a scoping regression could merge with every
        // required gate green and hard-delete real clinical rows in production.
        // Selected by the `Satusehat4aSyntheticRehearsal` and
        // `Satusehat4aRemediationLifecycle` tokens in BOTH critical variants;
        // declared so a rename cannot drop them.
        'tests/Feature/Satusehat/Satusehat4aSyntheticRehearsalTest.php',
        'tests/Feature/Satusehat/Satusehat4aRemediationLifecycleTest.php',

        // RME-PREVISIT-CONSENT-GATE-1 PR-A (owner approval 68jo) — the alternate
        // clinical-visit writers refuse production before any write: the
        // SATUSEHAT synthetic rehearsal (web, console, service; a read-only
        // rehearsal persists nothing) and the smoke-test seeder / stress seed.
        // Selected by the `Satusehat4aSyntheticRehearsal` and `FoundationGovernance`
        // tokens in BOTH critical variants; declared so a rename cannot drop them.
        'tests/Feature/Satusehat/Satusehat4aSyntheticRehearsalProductionRefusalTest.php',
        'tests/Feature/Foundation/FoundationGovernanceSyntheticVisitWriterRefusalTest.php',

        // SECURITY-F3-CSV-CELL-GUARD-1 — one rule for every CSV cell, and a scan
        // that fails when a file starts writing CSV without it. A formula in a
        // patient or product name becomes live in the spreadsheet a user opens;
        // the export still downloads with a 200. Selected by the
        // `CsvFormulaInjectionGuard` token in BOTH critical variants; declared so
        // a rename cannot drop it.
        'tests/Feature/Security/CsvFormulaInjectionGuardTest.php',

        // SECURITY-F4A1-CLINIC-CALENDAR-CLINICAL-RECORDS-1 (part of SECURITY-F4A) — clinical record dates on the clinic calendar
        // (Asia/Makassar). A UTC "today" names the previous
        // clinic day for eight hours of every day; the screens still render, so
        // the error is silent. Selected by the `RmeClinicCalendarBoundary` token
        // in BOTH critical variants; declared so a rename cannot drop it.
        'tests/Feature/RME/RmeClinicCalendarBoundaryClinicalRecordsTest.php',

        // SECURITY-F4A2-CLINIC-CALENDAR-FINANCIAL-DASHBOARDS-1 (part of SECURITY-F4A) — financial screens on the clinic calendar
        // (Asia/Makassar). A UTC "today" names the previous
        // clinic day for eight hours of every day; the screens still render, so
        // the error is silent. Selected by the `RmeClinicCalendarBoundary` token
        // in BOTH critical variants; declared so a rename cannot drop it.
        'tests/Feature/RME/RmeClinicCalendarBoundaryFinancialDashboardsTest.php',

        // SECURITY-F4A3-CLINIC-CALENDAR-SATUSEHAT-ADOPTION-1 (part of SECURITY-F4A) — the SATUSEHAT diagnosis adoption default period ends on
        // the clinic date (Asia/Makassar). A UTC "today" names the previous
        // clinic day for eight hours of every day; the screens still render, so
        // the error is silent. Selected by the `RmeClinicCalendarBoundary` token
        // in BOTH critical variants; declared so a rename cannot drop it.
        'tests/Feature/RME/RmeClinicCalendarBoundarySatusehatAdoptionTest.php',

        // DMS-RME-REVISION-PROGRAM-1 / R-01 — a `{clinicVisit}` segment that is
        // not a database key answered HTTP 500 with an ERROR line on
        // PostgreSQL (live in production: three such lines). The constraint is
        // global and four routes carried a looser override, so a regression is
        // one route definition away and fails silently on SQLite. Selected by
        // the `ClinicVisitRouteKey` token in BOTH critical variants.
        'tests/Feature/RME/ClinicVisitRouteKeyConstraintTest.php',

        // DMS-RME-REVISION-PROGRAM-1 / R-02 — the post-payment lab-candidate
        // failure warning must never carry query bindings or PostgreSQL DETAIL
        // rows (CG-11). Nothing else exercises that log line, and a reverted
        // redaction produces no error, only a leak. Selected by the existing
        // `RmePayment` token in BOTH critical variants.
        'tests/Feature/RME/RmePaymentLabCandidateFailureLogPrivacyTest.php',
        // DMS-RME-COMPREHENSIVE-CLOSURE-1 (rule 237 §18, OD-7-5) — the lab candidate
        // backfill: an explicit payment window for --apply, counts only. Selected by
        // the existing `RmePayment` token in BOTH critical variants.
        'tests/Feature/RME/RmePaymentLabCandidateBackfillTest.php',

        // DMS-RME-REVISION-PROGRAM-2 / R-03..R-07 — a non-key segment on an
        // invoice, medical record, prescription, consent or odontogram route
        // reached the bigint query and answered HTTP 500 with an ERROR line on
        // PostgreSQL, also for a user holding no permission (binding runs
        // before the permission middleware). Every route carrying the five
        // parameters, the compiled (cached) matcher and the behavioural 404
        // are pinned here. Selected by the `RmeRecordRouteKey` token in BOTH
        // critical variants.
        'tests/Feature/RME/RmeRecordRouteKeyConstraintTest.php',

        // DMS-RME-REVISION-PROGRAM-2 / R-08 — the oversight visit routes'
        // `whereNumber` admitted a number beyond PHP's integer range (500 on
        // `int $visit`) and a leading-zero alias that opened a real clinical
        // record. Selected by the `OversightVisitRouteKey` token in BOTH
        // critical variants.
        'tests/Feature/ClinicOversight/OversightVisitRouteKeyConstraintTest.php',

        // DMS-RME-REVISION-PROGRAM-3 / R-09, R-12, R-13 — a `{diagnosis}`,
        // `{handwriting}` or `{handwritingPage}` segment that is not a key
        // reached the bigint query and answered HTTP 500 with an ERROR line on
        // PostgreSQL, also for a user holding no permission. The global list,
        // the compiled (cached) matcher and the behavioural 404 are pinned
        // here. Selected by the `RmeChildRecordRouteKey` token in BOTH
        // critical variants.
        'tests/Feature/RME/RmeChildRecordRouteKeyConstraintTest.php',

        // DMS-RME-REVISION-PROGRAM-3 / R-10 — the receipt reprint route's
        // `whereNumber` admitted an overflow (500 on `int $receiptSnapshot`)
        // and a leading-zero alias that reprinted a real issued receipt.
        // Selected by the `RmeReceiptSnapshotRouteKey` token in BOTH critical
        // variants.
        'tests/Feature/RmeInvoiceCorrection/RmeReceiptSnapshotRouteKeyConstraintTest.php',

        // DMS-RME-REVISION-PROGRAM-3 / R-11..R-15 — the oversight patient,
        // handwriting image and legacy archive routes' `whereNumber` admitted
        // an overflow (500), a leading-zero alias that opened and AUDITED a
        // real record, and an out-of-int4 page number (22003, 500). Selected
        // by the `OversightRecordRouteKey` token in BOTH critical variants.
        'tests/Feature/ClinicOversight/OversightRecordRouteKeyConstraintTest.php',

        // DMS-RME-REVISION-PROGRAM-3 / R-14, R-15 — every `{record}` and
        // `{page}` legacy archive route, by name, with the right pattern for
        // its identifier type (bigint key vs int4 page number). Selected by
        // the `LegacyArchiveRouteKey` token in BOTH critical variants.
        'tests/Feature/LegacyRme/LegacyArchiveRouteKeyConstraintTest.php',

        // DMS-RME-REVISION-PROGRAM-4 / R-16..R-23 — the 57 `{import}`,
        // settings `{patient}`, `{document}`, `{candidate}`, `{mapping}`,
        // `{issue}`, `{identifier}` and `{doctor}` routes, by name. Unconstrained
        // or under `whereNumber` a non-key segment answered 500 (22P02, 22003,
        // TypeError) for ANY signed-in account, and a leading-zero alias opened,
        // deactivated or DELETED a real record (measured on PostgreSQL 16).
        // Selected by the `RemainingRouteKey` token in BOTH critical variants.
        'tests/Feature/RME/RemainingRouteKeyConstraintTest.php',

        // DMS-RME-REVISION-PROGRAM-5 (rule 223) — clinical workflow integrity:
        // status, room and consent window decided on the LOCKED visit row (a
        // stale copy let a cancelled visit come back billable); RME controls
        // mirror the capability; the front-desk-only tier never authors the
        // clinical record (an Admin Klinik PATCH had charted an odontogram); a
        // new sheet's source visit is IDOR-validated (a nonexistent id was a 500).
        // No existing token matches the file, so the new
        // `RmeClinicalWorkflowIntegrity` token is in BOTH critical variants.
        'tests/Feature/RME/RmeClinicalWorkflowIntegrityTest.php',

        // DMS-RME-REVISION-PROGRAM-6 (rule 224) — clinical evidence integrity: a
        // handwriting page or prescription canvas row and its private object are
        // one unit (validated before any write, compensated on failure, never a
        // reused second-granular key, saves serialised on the parent row); the
        // canvas route binds its record; print never embeds a missing,
        // unreadable or non-PNG object. Selected by the existing
        // `ClinicalEvidence` token (write/lock suites) and `Odontogram` token
        // (authority matrix) in BOTH critical variants; declared so a rename
        // cannot drop them.
        'tests/Feature/RME/RmeClinicalEvidenceWriteIntegrityTest.php',
        'tests/Feature/RME/RmeClinicalEvidenceWriteLockConcurrencyTest.php',
        'tests/Feature/RME/RmeOdontogramAuthorityMatrixTest.php',

        // DMS-RME-REVISION-PROGRAM-7 (rule 225) — a concurrent first write never
        // answers HTTP 500: a racing duplicate doctor assignment and a racing
        // first handwriting draft are inserted in a savepoint and the committed
        // winner is adopted (R5-1, R6-1); visit numbering is serialised per
        // branch by a transaction-scoped advisory lock (R5-2, PostgreSQL-only
        // lock proofs). No existing token matched, so `RmeConcurrentFirstWrite`
        // is in BOTH critical variants. `DoctorPatientScope` was added too: the
        // doctor list scope must not count a soft-deleted visit (list/detail
        // parity), and that suite matched no token before.
        'tests/Feature/RME/RmeConcurrentFirstWriteIntegrityTest.php',
        'tests/Feature/RME/RmeConcurrentFirstWriteLockTest.php',
        // DMS-RME-COMPREHENSIVE-CLOSURE-1 (rule 237 §16, R7-1) — one handwriting
        // RM book per patient after the book's visit is cancelled or a merge
        // puts an earlier visit in front of it.
        'tests/Feature/RME/RmeConcurrentFirstWriteBookConvergenceTest.php',
        'tests/Feature/RME/DoctorPatientScopeTest.php',

        // DMS-RME-REVISION-PROGRAM-8A (rule 226) — P8-N1: a prescription write
        // follows the clinical authoring authority (front-desk-only tier never;
        // working branch only; re-asserted in the service). P8-N3: no Blade
        // template compiles to an open tag glued to the next character (ParseError
        // on PHP 8.3.33, HTTP 500), proven per template and repo-wide. Selected by
        // `RmePrescription`, `ClinicMasterData` and `BladePhpDirectivePairing` in
        // BOTH critical variants; declared so a rename cannot drop them.
        'tests/Feature/RME/RmePrescriptionAuthoringAuthorityTest.php',
        'tests/Feature/RME/RmePrescriptionTest.php',
        'tests/Feature/ClinicMasterData/ClinicRoomTest.php',
        'tests/Feature/ClinicMasterData/ClinicRoomFormTemplateTest.php',
        'tests/Feature/ClinicMasterData/ClinicMasterDataPermissionTest.php',
        'tests/Feature/Ui/BladePhpDirectivePairingTest.php',

        // DMS-RME-REVISION-PROGRAM-8B (rule 227) — D1: clinical documents read
        // under the document scope (front desk and cashier only in their working
        // branch). D2: invoice/payment/consent numbers serialised per sequence
        // and month, soft-deleted numbers never reissued (PostgreSQL cases skip
        // on SQLite). D6: printed prescription identity server-derived. D7:
        // prescription authoring is a clinical-role allowlist plus the write
        // permission, re-asserted in the service. Declared so a rename cannot
        // drop them.
        'tests/Feature/RME/RmeClinicalDocumentReadScopeTest.php',
        'tests/Feature/RME/RmeDocumentNumberSequenceLockTest.php',
        'tests/Feature/RME/RmePrescriptionPrintedIdentityTest.php',
        'tests/Feature/RME/RmePrescriptionAuthoringRoleMatrixTest.php',

        // DMS-RME-REVISION-PROGRAM-8C (rule 228) — the clinical write authority
        // and the cross-branch clinical-document read allowlist (owner decisions
        // 2026-11-07, D3 Group 1 and D3-NEW-4).
        'tests/Feature/RME/RmeClinicalWriteAuthorityTest.php',
        // Rule 228 §16 — the clinical-document branch scope on the record write routes.
        // Same `RmeClinicalWriteAuthority` token.
        'tests/Feature/RME/RmeClinicalWriteAuthorityBranchBeforeStateTest.php',
        // Same program, PR5 (rule 237 §12) — a doctor's identity is resolved once per request on the
        // visit list and the patient queue (CC1-PERF; existing `DoctorPatientScope` token), and the
        // Android governance scanner reads the enforcement flag only through FeatureFlagService
        // (CC1-CG08, CG-08; existing `DoctorDevice` token).
        'tests/Feature/RME/DoctorPatientScopeQueryBudgetTest.php',
        'tests/Feature/DoctorDevice/DoctorDeviceAndroidFlagAuthorityTest.php',
        'tests/Feature/RME/RmeClinicalDocumentReadScopeAllowlistTest.php',
        // 8C PR2 — prescription and consent document integrity (D3 Group 2 "lock
        // after completion", signature "named doctor signs only"). Selected by the
        // existing `RmePrescription` token.
        'tests/Feature/RME/RmePrescriptionIntegrityTest.php',
        // DMS-RME-COMPREHENSIVE-CLOSURE-1 PR4 (rule 237 §15) — handwriting page revision (OD-6-1). Selected by
        // the existing `RmeClinicalWriteAuthority` token in BOTH critical variants.
        'tests/Feature/RME/RmeClinicalWriteAuthorityPageRevisionTest.php',
        // DMS-RME-REVISION-PROGRAM-8D (rule 228 §10.3) — consent signatures carry the signature
        // payload bound at the request and in the service. Selected by the existing
        // `RmeVisitConsent` token in BOTH critical variants; declared so a rename cannot drop it.
        'tests/Feature/RME/RmeVisitConsentSignatureBoundTest.php',
        // DMS-RME-COMPREHENSIVE-CLOSURE-1 (OD-5-9, rule 237 §14) — the consent signature storage copy
        // phase (key for key, SHA-256, never deletes). Selected by the existing `RmeVisitConsent` token.
        'tests/Feature/RME/RmeVisitConsentSignatureStorageMigrationTest.php',
        // Release 2 (rule 237 §14.5a) — temporary read-only fallback to the pre-change disk.
        'tests/Feature/RME/RmeVisitConsentSignatureReadFallbackTest.php',
        // DMS-RME-COMPREHENSIVE-CLOSURE-1 (rule 237) — a refused consent, prescription or RM page never
        // copies a signature or a handwriting canvas into the session store (dontFlash, CG-11, rule 121),
        // and an RM handwriting page has a bounded payload, declared size and inflate cost. Selected by
        // the existing `RmeClinicalWriteAuthority` token in BOTH critical variants.
        'tests/Feature/RME/RmeClinicalWriteAuthorityNoFlashTest.php',
        'tests/Feature/RME/RmeClinicalWriteAuthorityHandwritingBoundTest.php',
        // Same program — every route rendering a clinical or patient-data document answers
        // `private, no-store`. Selected by the existing `RmeClinicalDocumentReadScope` token.
        'tests/Feature/RME/RmeClinicalDocumentReadScopeNoStoreTest.php',
        // DMS-RME-ADJACENT-VISITS-BRANCH-SCOPE-1 (rule 227 §1.8c) — the prescription and odontogram
        // prev/next arrows offer only a visit the viewer may open (front desk and cashier never see
        // another branch's visit). Selected by the existing `RmeClinicalDocumentReadScope` token.
        'tests/Feature/RME/RmeClinicalDocumentReadScopeAdjacentVisitsTest.php',
        // Same program, PR3 — consent integrity: one valid consent per visit, the supervised void
        // (own permission, maker ≠ checker, in progress only), signatures on the clinical evidence
        // disk, authorization before validation, writes re-deciding consent under the visit lock.
        // Selected by the existing `RmeVisitConsent` token in BOTH critical variants.
        'tests/Feature/RME/RmeVisitConsentSupervisedVoidTest.php',
        // DMS memo M1.1–M1.3, PR1 (rule 241 §1) — the treating doctor's PTM countersignature: its own
        // insert-only row (UNIQUE per consent), identity bound to the locked visit and the consent
        // (binds Super Admin), maker ≠ checker, bounded canvas validated before any write, no orphan
        // object, audit ids only, no authoring gate changed. Selected by the existing `RmeVisitConsent`
        // token in BOTH critical variants.
        'tests/Feature/RME/RmeVisitConsentDoctorCountersignTest.php',
        // DMS memo M1.1–M1.3, PR2 (rule 241 §2–§4) — both PTM signatures (patient + treating doctor)
        // gate every clinical WRITE: RME sheet/page/diagnosis/override, performed treatments, the
        // odontogram (visit locked first, then the chart) and "Selesai Pemeriksaan"; reads, payment
        // and prescriptions stay outside; a void reopens the gate; Super Admin bound; Doctor no longer
        // captures the patient signature. Selected by the existing `RmeVisitConsent` and `Odontogram`
        // tokens in BOTH critical variants.
        'tests/Feature/RME/RmeVisitConsentTwoSignatureGateTest.php',
        'tests/Feature/RME/RmeOdontogramTwoSignatureGateTest.php',
        // DMS memo M4.4, PTM PR3 (rule 241 §6) — consent template v2026.2 (clause 8 documentation /
        // clause 9 publication) built INACTIVE: selected only with the risky flag on AND approved
        // wording (draft refused and logged without patient data), both answers explicit, a stale
        // page refused, historical consents byte for byte, clause 9 gating nothing. Selected by the
        // existing `RmeVisitConsent` token in BOTH critical variants.
        'tests/Feature/RME/RmeVisitConsentTemplateVersionSplitTest.php',
        // DMS-RME-COMPREHENSIVE-CLOSURE-1 memo M3.3 PR1 (rule 240 §1, owner decision 2026-11-17) — a final
        // RME sheet (notes, structured diagnoses, the diagnosis override) and a finalized odontogram are
        // locked: policy scope first then final ⇒ deny, the service re-deciding on the row it locked after
        // the visit row (binds Super Admin), the page mirroring it. Selected by the existing
        // `MedicalRecordFinalization` and `Odontogram` tokens in BOTH critical variants; declared so a
        // rename cannot drop them.
        'tests/Feature/RME/MedicalRecordFinalizationLockTest.php',
        'tests/Feature/RME/OdontogramFinalizedLockTest.php',
        // Same rule, §4 (M3.3 PR2) — finalizing seals the handwriting book's pages; a sealed page is never
        // overwritten (service + HTTP, Super Admin too, no object written), appending stays allowed, pages from
        // before the rule follow the derived rule (ties lock). Selected by the existing `MedicalRecordFinalization`
        // token in BOTH critical variants.
        'tests/Feature/RME/MedicalRecordFinalizationPageSealTest.php',
        // Same rule, §5 (M3.3 PR3) — finalize writes version 1 of the sheet or chart: an immutable,
        // hash-chained snapshot (model guard + PostgreSQL trigger), idempotent on re-finalize, a baseline
        // for records finalized before the rule, reads authorized like the record. Selected by the
        // existing `MedicalRecordFinalization` and `Odontogram` tokens in BOTH critical variants.
        'tests/Feature/RME/MedicalRecordFinalizationVersionHistoryTest.php',
        'tests/Feature/RME/OdontogramVersionHistoryTest.php',
        // Same rule, §6 (M3.3 PR4) — the supervised amendment: request (doctor of record or finalizer,
        // final subject, bounded reason, validated proposal, base = latest version, one pending per subject
        // with the partial unique index refused cleanly in a savepoint), cancel (requester only), reject
        // (approver ≠ requester, ≠ doctor of record, ≠ finalizer, binding Super Admin; PostgreSQL CHECK and
        // trigger backstops),
        // branch-scoped queue and detail (404 out of scope), no-store pages, the record page mirroring the
        // server. Selected by the existing `MedicalRecordFinalization`, `Odontogram` and
        // `RmeClinicalWriteAuthority` tokens in BOTH critical variants.
        'tests/Feature/RME/MedicalRecordFinalizationAmendmentTest.php',
        'tests/Feature/RME/OdontogramAmendmentTest.php',
        'tests/Feature/RME/RmeClinicalWriteAuthorityAmendmentAuthorizationTest.php',
        // Same rule, §7 (M3.3 PR5) — approve AND apply in one transaction: the checker rules re-decided on
        // the locked rows (binding Super Admin), a stale base refused, the proposal re-validated under
        // today's rules, the record changed while it stays final and locked, the next version chained
        // and verifiable (snapshot_schema_version hashed), the amendment applied in one update, audit
        // ids-only, notifications after commit, "Diamandemen n×" on the prints and the record pages,
        // the version history read like the record (404 outside its scope, no object key, no-store).
        // Selected by the existing `MedicalRecordFinalization`, `Odontogram` and
        // `RmeClinicalWriteAuthority` tokens in BOTH critical variants.
        'tests/Feature/RME/MedicalRecordFinalizationAmendmentApplyTest.php',
        'tests/Feature/RME/OdontogramAmendmentApplyTest.php',
        'tests/Feature/RME/RmeClinicalWriteAuthorityAmendmentApplyAuthorizationTest.php',
        // Same rule, §8 (M3.3 PR6) — the handwriting amendment page: one correction page per sheet
        // amendment, decoded with the canvas decoder and bounds plus a clean PNG structure (no
        // polyglot), stored privately under a fresh server key with its SHA-256 as one unit with the
        // row (rule 224 compensation), verified on apply and on display, appended on approval as the
        // book's next page sealed at once and stamped with the amendment (visit → sheet → amendment →
        // book), the original pages unchanged, the next version listing it, labelled in the workspace,
        // the print and the version history, the pending image policy-gated (404 out of scope).
        // Selected by the existing `MedicalRecordFinalization` and `RmeClinicalWriteAuthority` tokens in
        // BOTH critical variants.
        'tests/Feature/RME/MedicalRecordFinalizationAmendmentPageTest.php',
        'tests/Feature/RME/RmeClinicalWriteAuthorityAmendmentPageAuthorizationTest.php',
        // Same rule, §9 (M3.3 PR7) — the amendment page in the oversight and cashier displays: labelled on the
        // oversight patient and visit pages and in the cashier summary, the oversight image route serving it only
        // when its SHA-256 verifies (404 tampered, 503 read fault). Selected by the existing `ClinicOversight`
        // token in BOTH critical variants.
        'tests/Feature/ClinicOversight/ClinicOversightAmendmentPageDisplayTest.php',
        // Same rule, §6.11 (owner decision 2026-11-17, "AMENDMENT — APPROVE: No PTM gate, record it") — the
        // supervised amendment stays outside the PTM gate: requested and applied in every PTM state, the amended
        // visit's recorded PTM shown for information only, no consent row created or changed. Selected by the
        // existing `MedicalRecordFinalization` token in BOTH critical variants.
        'tests/Feature/RME/MedicalRecordFinalizationAmendmentPtmStateTest.php',
        // DMS memo M4.4 / M1.x, PTM PR4 (rule 242) — clinical photos behind the risky flag
        // rme.clinical_photos (OFF ⇒ 404 and refused): Doctor/Perawat only (binds Super Admin), the
        // live encounter, an EXECUTED PTM with clinical documentation YA (clause 9 never read), the
        // image validated and re-encoded before any write (EXIF/GPS stripped), row + object one unit
        // under the visit lock, private no-store reads in the clinical scope (never Front Office,
        // Kasir or Admin Klinik), audit ids only. Selected by the existing `ClinicalEvidence` token
        // in BOTH critical variants.
        'tests/Feature/RME/RmeClinicalEvidencePhotoUploadTest.php',
        'tests/Feature/RME/RmeClinicalEvidencePhotoReadScopeTest.php',
        // PTM PR4b (rule 242 §9) — the supervised void: own permission, read scope first (404),
        // maker ≠ checker binding Super Admin, a 10–1000 character reason, once, visit row then
        // photo row locked, object and evidence columns kept, no delete path, audit ids only.
        // Selected by the existing `ClinicalEvidence` token in BOTH critical variants.
        'tests/Feature/RME/RmeClinicalEvidencePhotoVoidTest.php',
        // PTM PR5 (rule 242 §10) — the photos UI on Detail Kunjungan: nothing while the flag is OFF,
        // the upload form only when the server would accept it (else its reason), live photos only
        // through the private image route, the voided list and the void form only for holders (never
        // on the viewer's own upload), the reason never outside the holders' list, the read scope,
        // constant queries. Selected by the existing `ClinicalEvidence` token in BOTH critical variants.
        'tests/Feature/RME/RmeClinicalEvidencePhotoGalleryUiTest.php',

        // SECURITY-F4C-CLINIC-CALENDAR-LAB-ORDERS-1 (owner decision D16) — lab order dates, order and
        // delivery numbering, the due-date floor and "delivered today" on the clinic calendar
        // (Asia/Makassar). A UTC "today" named the previous clinic day for eight hours of every day;
        // the screens still render, so the error is silent. Selected by the `LabClinicCalendarBoundary`
        // token in BOTH critical variants; declared so a rename cannot drop it.
        'tests/Feature/LabWorkflow/LabClinicCalendarBoundaryTest.php',

        // CI-PERF-02 — tests never write a canonical evidence directory, and every fixed test-storage
        // directory is unique per ParaTest worker (isolatedTestStoragePath). Without this, parallel
        // workers would delete each other's release evidence mid-assertion. Selected by the `Cicd`
        // token in BOTH critical variants; declared so a rename cannot drop it.
        'tests/Feature/Cicd/TestEvidenceIsolationContractTest.php',

        // SECURITY-F4B1-CLINIC-CALENDAR-INVENTORY-LEDGER-1 (part of SECURITY-F4B, owner decision D15) — stock movement and document dates, document numbers, the outbound expiry guard and receipt-date validation
        // on the clinic calendar (Asia/Makassar). A UTC "today" named the previous clinic day for eight
        // hours of every day; the screens still render, so the error is silent. Selected by the
        // `InventoryClinicCalendarBoundary` token in BOTH critical variants; declared so a rename cannot drop it.
        'tests/Feature/Inventory/InventoryClinicCalendarBoundaryLedgerTest.php',

        // SECURITY-F4B2-CLINIC-CALENDAR-INVENTORY-EXPIRY-1 (part of SECURITY-F4B, owner decision D15) — expiry status and days text, the expiry alert and the not-expired scope
        // on the clinic calendar (Asia/Makassar). A UTC "today" named the previous clinic day for eight
        // hours of every day; the screens still render, so the error is silent. Selected by the
        // `InventoryClinicCalendarBoundary` token in BOTH critical variants; declared so a rename cannot drop it.
        'tests/Feature/Inventory/InventoryClinicCalendarBoundaryExpiryTest.php',

        // SECURITY-F4B3-CLINIC-CALENDAR-INVENTORY-REPORTS-1 (part of SECURITY-F4B, owner decision D15) — the default report periods and report file names
        // on the clinic calendar (Asia/Makassar). A UTC "today" named the previous clinic day for eight
        // hours of every day; the screens still render, so the error is silent. Selected by the
        // `InventoryClinicCalendarBoundary` token in BOTH critical variants; declared so a rename cannot drop it.
        'tests/Feature/Inventory/InventoryClinicCalendarBoundaryReportsTest.php',

        // SECURITY-F4B4-CLINIC-CALENDAR-INVENTORY-ANALYTICS-1 (part of SECURITY-F4B, owner decision D15) — analytics windows, dead-stock and aging days, and the daily summary date
        // on the clinic calendar (Asia/Makassar). A UTC "today" named the previous clinic day for eight
        // hours of every day; the screens still render, so the error is silent. Selected by the
        // `InventoryClinicCalendarBoundary` token in BOTH critical variants; declared so a rename cannot drop it.
        'tests/Feature/Inventory/InventoryClinicCalendarBoundaryAnalyticsTest.php',

        // CI-PERF-01 — seedAccessControl() restores a per-process snapshot instead of re-running
        // PermissionSeeder + RoleSeeder before ~3,400 critical tests. This suite proves the restored
        // permissions, roles and grants equal both the real seeders and the seeders' constants; if it
        // stopped running, a drift in the snapshot would silently change what every test authorises.
        // Selected by the `Cicd` token in BOTH critical variants; declared so a rename cannot drop it.
        'tests/Feature/Cicd/AccessControlSeedSnapshotTest.php',

        // CI-PERF-03 — every global helper a test file calls resolves from that file alone (its own
        // declaration, a required helpers.php, or tests/Pest.php). A serial run loads every file and
        // hides a borrowed helper; a parallel worker fails it with "Call to undefined function" (two
        // critical tests in every 2- and 4-worker run, 14 suites when run alone). Selected by the
        // `Cicd` token in BOTH critical variants; declared so a rename cannot drop it.
        'tests/Feature/Cicd/ParallelTestHelperResolutionContractTest.php',

        // CI-PERF-04 — controlled parallel testing. Pins that the committed parallel policy is OFF,
        // that pull_request/push/schedule resolve to the exact pre-CI-PERF-04 sequential command
        // (the repository variable is ignored while OFF), that every uncertainty fails toward
        // sequential, that both critical variants carry identical CI-PERF-04 steps, that the Full
        // Suite stays sequential, and that the warning contract reads ParaTest's ANSI-styled summary
        // without hiding a failure. Selected by the `Cicd` token in BOTH critical variants.
        'tests/Feature/Cicd/CriticalGateControlledParallelismContractTest.php',

        // DMS-POST-MIGRATION-DEV-INFRA-ALIGNMENT-1 — production is the Biznet
        // host and the Hostinger host is write-frozen. Pins the single host
        // authority, CG-14, every live runbook and script (no instruction to
        // reach the frozen host, no relaxed host-key checking), every workflow
        // (no remote session, the retired deploy workflow fails closed), the
        // deploy chain's systemctl allowlist, and the workstation identity check
        // exercised offline. Selected by the `Cicd` token in BOTH critical
        // variants; declared so that selection is enforced, not incidental.
        'tests/Feature/Cicd/ProductionHostIdentityGuardTest.php',

        // DMS-POSTMIGRATION-PR-INTEGRATION-1 — the scanner agent's security
        // suite (explicit allowlist, no implicit loopback, Origin required,
        // rebinding Host refused, zero scans on refusal) runs only through
        // `npm run test:js` in the always-on quality gate. Pins the test:js glob,
        // the unconditional step and its pipefail, so none can silently lapse.
        // Selected by the `Cicd` token in BOTH critical variants.
        'tests/Feature/Cicd/ScannerAgentRequiredCiCoverageTest.php',

        // DMS-POST-MIGRATION-DEV-INFRA-ALIGNMENT-1 (deploy chain) — the deploy
        // and rollback refuse, before their first mutation, any host that is not
        // the declared production host (the frozen Hostinger host first), any
        // non-root run and any missing tool (Node is absent on Biznet); runner
        // status is host-bound; the provisioner never starts the queue worker.
        // Selected by the `DeployHarden` token; declared so it stays enforced.
        'tests/Feature/Deploy/DeployHardenProductionHostPreflightTest.php',

        // DMS-DEV-INFRA-REMEDIATION-2: a deploy is proven by six facts (host,
        // time, identifier, target, runner, result), never by a bare exit=0;
        // copied Hostinger evidence is refused; Option A quarantine moves and
        // never deletes; the first deploy is provable only after it; the
        // toolchain must match CI's versions. Selected by the `DeployHarden`
        // token; declared so it stays enforced.
        'tests/Feature/Deploy/DeployHardenRunnerEvidenceContractTest.php',

        // DMS-RME-REVISION-PROGRAM-8D-APPROVED-SHA-GUARD-1 (rule 229): a deploy
        // lands only on the exact commit a merged release approval approves —
        // checked by the runner before it launches anything and by the
        // bootstrap inside the lock before the snapshot; no branch-tip
        // substitution; evidence contract 3; forward-only; rollback stays on
        // the deployed history. Selected by the `DeployHarden` token in BOTH
        // critical variants; declared so it stays enforced.
        'tests/Feature/Deploy/DeployHardenApprovedShaGuardTest.php',

        // DMS-SPN4-READY-PILOT-1 R6-C (G6-R6C), OD-R6-2 v20 §5.8: the write-set
        // snapshot tool — the committed column map (every oid/reg* column of
        // every PostgreSQL 16 catalog classified; only pg_class.relfilenode a
        // number), the exclusion list equal to §5.8, fail-closed on catalog
        // drift, and the forward/inverse proofs (A2 item 5). Selected by the
        // `DeployHarden` token in BOTH critical variants; declared so it stays
        // enforced.
        'tests/Feature/Deploy/DeployHardenR6cSnapshotTest.php',

        // DMS-SPN4-READY-PILOT-1 R6-B4 (rule 245): the deploy's migrate step
        // behind the host switch for the migrator — its preflight before the
        // backup, the migration account's empty environment and identity
        // checks, the database identity and pending-migration checks, and the
        // rollback guard. Selected by the `DeployHarden` token in BOTH critical
        // variants; declared so it stays enforced.
        'tests/Feature/Deploy/DeployHardenR6MigratorSwitchTest.php',

        // DMS-SPN4-READY-PILOT-1 R6-B4 follow-ups F-PB8-1 (design S1, owner
        // decision D-13) and F-PB8-2: the standalone, read-only privilege
        // verification outside a deploy (scripts/r6-privilege-verify.sh) —
        // fail closed to CANNOT VERIFY, the runtime's empty-environment hop,
        // a private configuration path that never touches the live cache, and
        // the switch file's runtime role proven to be the application's actual
        // login before any check. Selected by the `DeployHarden` token in BOTH
        // critical variants; declared so it stays enforced.
        'tests/Feature/Deploy/DeployHardenR6PrivilegeVerifyTest.php',

        // DMS-SPN4-READY-PILOT-1 R6-C (G6-R6C), OD-R6-2 v19 §6.5: lint L, the
        // allowlist over F, T, F-held and T-held, with a negative test for every
        // rejected form and the positive R6-B3 / narrowing-row tests (A3 item 1).
        // Selected by the `DeployHarden` token; declared so it stays enforced.
        'tests/Feature/Deploy/DeployHardenR6cLintLTest.php',

        // DMS-SPN4-READY-PILOT-1 R6-C (G6-R6C), OD-R6-2 v20 §5: the catalog
        // digest pack (D-cat, settings record S, inventory I) — packs equal their
        // bodies, §5.1 qualification lint with a negative per rule, and on a
        // PostgreSQL 16 superuser connection the §5.2 canonical behaviour, drift
        // detection and A10 item 5 hash parity. Selected by the `DeployHarden`
        // token; declared so it stays enforced.
        'tests/Feature/Deploy/DeployHardenR6cDigestPackTest.php',

        // DMS-SPN4-READY-PILOT-1 R6-C (G6-R6C), OD-R6-2 v20 §6.2 / §6.4 / §6.5
        // row 4: pinned D-cat precondition/postcondition bodies and T2 guards.
        // Selected by the `DeployHarden` token; declared so it stays enforced.
        'tests/Feature/Deploy/DeployHardenR6cAssertionBodiesTest.php',

        // R6-C PR-7 (G6-R6C, OD-R6-2 v20 §6.6 path 3, §7.3, §7.4): the host
        // scripts HF, HI, CS, CR and RB — root only, a target guard that never
        // takes production for synthetic, plan-by-default, the reload gate, the
        // pinned psql under a cleared environment, exact link restore, RB's
        // order and BUSY. Selected by the `DeployHarden` token in BOTH critical
        // variants; declared so it stays enforced.
        'tests/Feature/Deploy/DeployHardenR6cHostScriptsTest.php',

        // DMS-SPN4-READY-PILOT-1 R6-C PR-4 (G6-R6C), OD-R6-2 v20 §6.1 and §11.3
        // item 3(a): generator G extracts the R6-B3 grant and revoke lines and
        // writes F and T, including the regenerate-from-current-state inverse.
        // Selected by the `DeployHarden` token; declared so it stays enforced.
        'tests/Feature/Deploy/DeployHardenR6cGeneratorGTest.php',

        // DMS-SPN4-READY-PILOT-1 R6-C (G6-R6C), OD-R6-2 v20 A10: the independent
        // verification pack. Selected by the `DeployHarden` token; declared so it
        // stays enforced.
        'tests/Feature/Deploy/DeployHardenR6cA10PackTest.php',

        // DMS-SPN4-READY-PILOT-1 R6-C PR-8 (G6-R6C), OD-R6-2 v20 B6 and §6.6
        // path 2: the staging bundle writes a sha256 manifest, keeps the held
        // copy outside the window layout, and re-runs lint L on the staged
        // F, T, F-held and T-held copies. Selected by the `DeployHarden`
        // token; declared so it stays enforced.
        'tests/Feature/Deploy/DeployHardenR6cB6BundleTest.php',

        // DMS-BK2-BACKUP-RELIABILITY-WSL2-RECOVERY-1 (rule 230): the BK-2
        // workstation contract the deploy preflight relies on (HDD identity
        // states, result semantics that never claim the off-server copy from
        // an exit code, the custodian-only unlock) and the guard that keeps
        // the backup HDD's identifiers out of this public repository. Selected
        // by the `DeployHarden` token in BOTH critical variants; declared so it
        // stays enforced.
        'tests/Feature/Deploy/DeployHardenBk2OffServerRecoveryTest.php',

        // DMS-RELEASE-GUARD-TRUST-HARDENING-1 (rule 231): approvals count only
        // with the approver's SSH signature verified against the host's trust
        // anchor, bound to the host key and spent by one completed deploy;
        // runner evidence in a root-only directory outside the checkout
        // (contract 4, INTERRUPTED); one release lock for deploy and rollback;
        // rollback target resolution. Selected by the `DeployHarden` token in
        // BOTH critical variants; declared so it stays enforced.
        'tests/Feature/Deploy/DeployHardenReleaseGuardTrustTest.php',
        // DMS-DEPLOY-PRIVSEP-HARDENING-1 (rule 233, OD-1 DEPLOY-PRIVSEP): the
        // deploy and rollback never run application PHP as root and never
        // mutate a runtime tree by path as root; foreign entries are repaired
        // with lchown (never through a hardlink), modes are set by the runtime
        // user, the source tree is claimed top-down, drift is gated. Selected
        // by the `DeployHarden` token in BOTH critical variants; declared so it
        // stays enforced.
        'tests/Feature/Deploy/DeployHardenPrivilegeSeparationTest.php',
        // DMS-DEPLOY-PRIVSEP-PHASE-2 (rule 235): the deploy operator may run only
        // its root-owned entrypoint with allowlisted requests (OD-6); the sudo
        // policy classifier and rendered rule; composer and npm only as the
        // sandboxed build identity (R1); restores only of a dump whose digest
        // matches trusted evidence (R4); nothing but placeholders tracked under
        // the runtime trees (R2). Selected by the `DeployHarden` token in BOTH
        // critical variants; declared so it stays enforced.
        'tests/Feature/Deploy/DeployHardenLeastPrivilegeTest.php',
        // DMS-RELEASE-APPROVAL-DIRECT-1 (approval contract 3): the canonical
        // record and bundle, root's verified submission into the approval store,
        // the deploy guard's no-fallback selection and store integrity, the
        // required-CI gate (every failure DENIED), the contract-3 runner record
        // and verify, the owner's signing helper and the operator interface.
        // Selected by the `DeployHarden` token in BOTH critical variants;
        // declared so it stays enforced.
        'tests/Feature/Deploy/DeployHardenDirectApprovalTest.php',
        'tests/Feature/Deploy/DeployHardenStandingAuthorizationTest.php',
        // DMS-SPN4-READY-PILOT-1 G6 / R6-B6 (owner decisions D-Q6, D-Q7; findings
        // N-5, N-9): a restore never makes the application login role a database
        // owner, and the restore drill runs every database operation through the
        // superuser and never relies on the runtime holding CREATEDB. Selected by
        // the `RestoreDrill` token in BOTH critical variants; declared so a rename
        // cannot drop it.
        'tests/Feature/Foundation/RestoreDrillOwnershipPrivilegeTest.php',
        // DMS-SPN4-READY-PILOT-1 R6-B6 (owner decisions D-Q6-a, D-Q6-b): every
        // restore path stops before it creates or replays anything when a role
        // that owns objects in the dump is missing, and names it; no role is
        // created, no ownership stripped or given to the runtime, and no pre-R6
        // exception flag exists. Selected by the `RestoreDrill` token in BOTH
        // critical variants; declared so a rename cannot drop it.
        'tests/Feature/Foundation/RestoreDrillOwnerRolePreflightTest.php',
        // DMS-SPN4-READY-PILOT-1 R6-B13 (owner decision 2026-11-26 §8): the
        // clinical file backup keeps encrypted, tamper-evident snapshots and the
        // reconciliation finds every missing, mismatched, duplicate or orphaned
        // clinical file against the database; every *_path column is mapped.
        // Selected by the `RestoreDrill` token in BOTH critical variants;
        // declared so a rename cannot drop it.
        'tests/Feature/Foundation/RestoreDrillClinicalAssetBackupTest.php',
        // O-CI-1 (2026-11-26): the critical gate runs a PostgreSQL client of the
        // server's major version, and restore_db never lets a restore failure
        // pass silently (matched, older and newer client paths; one-transaction
        // protection). Selected by the `RestoreDrill` token in BOTH critical
        // variants; declared so a rename cannot drop it.
        'tests/Feature/Foundation/RestoreDrillCiPostgresClientAlignmentTest.php',
        // DMS-SPN4-READY-PILOT-1 R6-B6 finding A-1 (2026-11-25): the restore
        // drill replays only a root-only staged copy whose SHA-256 matches
        // trusted evidence (rule 235), refuses a symlinked, foreign-owned or
        // writable backup, runs the replay in psql restricted mode (no
        // meta-command), and refuses before the data load any CHECK, domain,
        // generated-column or partition expression that would run user code or
        // a non-IMMUTABLE builtin as the superuser, all through one pinned,
        // verified PostgreSQL 16.15+ client. Selected by the
        // `RestoreDrill` token in BOTH critical variants; declared so a rename
        // cannot drop it.
        'tests/Feature/Foundation/RestoreDrillTrustedBackupTest.php',
        // R6-B6 isolated restore drill (finding A-1; owner directive "R6-B6 ISOLATED RESTORE DRILL", 2026-11-25):
        // the sandbox unit's isolation profile, the D6 limits, the strict result parser and the host decision; the
        // signed role manifest (D3) and signed, chained drill evidence (D10); the disposable-VM transport and the
        // orchestrator's refusals (D1); and the retired in-place replay. Selected by the `RestoreDrill` token in BOTH
        // critical variants. RestoreDrillSandboxRuntimeTest (the real sandbox) is not declared here: it skips where no
        // per-user systemd manager exists and runs in the dedicated real-sandbox gate instead (D8).
        'tests/Feature/Foundation/RestoreDrillIsolationProfileTest.php',
        'tests/Feature/Foundation/RestoreDrillManifestEvidenceTest.php',
        'tests/Feature/Foundation/RestoreDrillVmProtocolTest.php',
        // R6-B6 phase 2 (PR-6, PR-5, PR-8): the structured custom-format archive, its strict TOC and data-section
        // validation and the per-table counts, over committed synthetic fixtures (no PostgreSQL binary needed).
        'tests/Feature/Foundation/RestoreDrillArchiveTest.php',
        // R6-B6-REOPEN-1 (rule 250 reopening; Pack 67b §2-§3, §6): the bounded public-schema ownership and
        // default-privilege grammar, the grant-only roles (D-5), the per-entry statement grammar and the same-length
        // DEFAULT ACL canary, over committed synthetic fixtures. Selected by the `RestoreDrill` token in BOTH critical
        // variants; declared so a rename cannot drop it (bash and awk; the pg_restore check needs the PG 16 client).
        'tests/Feature/Foundation/RestoreDrillDefaultAclGrammarTest.php',
        // R6-B6-REOPEN-1 T5: evidence contract 6 (the three TOC facts, the NOT_REACHED/UNAVAILABLE markers by outcome
        // and stage per OD-R6-2 v19 §8.9 part 3 and owner decision #32, contract 6 extending a contract-5 store, the
        // RSM custody line). Synthetic signed records; needs ssh-keygen only. Selected by the `RestoreDrill` token in
        // BOTH critical variants; declared so a rename cannot drop it.
        'tests/Feature/Foundation/RestoreDrillTocEvidenceTest.php',
        // R6-B6-REOPEN-1 T8 (AC-23, SU-2 Option A): the guest's superuser-after-lock log check over synthetic logs, its
        // wiring (server stopped before the check) and the frozen evidence keys; one real PostgreSQL 16 negative control
        // skips where no PG 16 server binary exists. Selected by the `RestoreDrill` token in BOTH critical variants;
        // declared so a rename cannot drop it.
        'tests/Feature/Foundation/RestoreDrillSuperuserLogTest.php',
        // R6-B6 F3 (owner decision RECORD AND PIN): the signed Restore Environment Compatibility Contract, its
        // refusals, revocation, the exact/compatible/pinned classes checked before boot, the canonical environment
        // digest and the read-only production collector. Selected by the `RestoreDrill` token in BOTH critical
        // variants; declared so a rename cannot drop it (needs ssh-keygen only, no PostgreSQL binary).
        'tests/Feature/Foundation/RestoreDrillEnvContractTest.php',
        // Owner-approved (2026-12-01): the five scripts that source the environment file
        // (deploy-vps, rollback-vps, backup-vps, restore-rehearsal, rollout-restore-drill) do
        // it with the shell's own output discarded (a malformed line would be echoed whole,
        // credentials included, into the root-only deploy log), still failing closed with a
        // message that names the file, never its content; r6-migrate.sh's root probe via #721
        // (asserted once #721 is in the base). Every sourcing line under scripts/ is
        // inventoried. Selected by the `DeployHarden` token in BOTH critical variants;
        // declared so it stays enforced.
        'tests/Feature/Deploy/DeployHardenEnvSourceNoEchoTest.php',
        // OD-ENVECHO-2 (owner-approved 2026-12-01): the environment file is checked with the
        // application's own parser (phpdotenv, as the runtime user) before the first artisan run
        // of the deploy, rollback, backup, restore rehearsal and restore drill, so a parse error
        // never quotes a credential into the output; it fails closed with a fixed line. Selected
        // by the `DeployHarden` token in BOTH critical variants; declared so it stays enforced.
        'tests/Feature/Deploy/DeployHardenEnvParseNoEchoTest.php',
        // Memo M2.3 / OQ-2 (ii), 2026-12-02 — cross-branch clinical read proven over HTTP for the
        // rule 228 §5.2 allowlist and refused to the front desk and cashier (8B D1 (a)). Selected by
        // the existing `RmeClinicalDocumentReadScope` token. The Sprint 57 cross-branch Nomor RM
        // lookup suite cited for M2.3 was selected by no token (Full Suite only); the
        // `CrossBranchRmLookup` token now selects it in BOTH critical variants.
        'tests/Feature/RME/RmeClinicalDocumentReadScopeHttpTest.php',
        'tests/Feature/RME/CrossBranchRmLookupTest.php',
        // MEMO-M25-BRANCH-ISOLATION-1 (memo M2.5, OD-M25) — list, search, direct access and every
        // register write follow the working-branch scope; out of scope answers 404. Selected by the
        // `PatientRegisterBranchIsolation` token in BOTH critical variants.
        'tests/Feature/Patient/PatientRegisterBranchIsolationTest.php',
        // RME-PREVISIT-CONSENT-GATE-1 PR-D (68jx §4, OD-PVC-10/12) — the General Consent screens:
        // route permissions, 403 / out-of-branch 404, masked identity only, the exact blocked
        // message, the Register button, nothing sensitive flashed, PTM screens byte-frozen.
        // Selected by the existing `FrontOffice` token in BOTH critical variants.
        'tests/Feature/RME/FrontOfficeRegistrationConsentUiTest.php',
        'tests/Feature/RME/FrontOfficeRegistrationConsentVisitPanelTest.php',
        // RME-PREVISIT-CONSENT-GATE-1 integration — the same screens on the REAL
        // service, policy, gate and database guards (no fakes): capture over HTTP
        // with masked identity, register with it at the same branch (linked); a
        // reused, other-branch or SUSPENDED consent refused; gate off unchanged;
        // the signature image 403 to Kasir. A regression is silent: the UI and the
        // service drift apart while each suite stays green. Selected by the
        // existing `FrontOffice` token in BOTH critical variants.
        'tests/Feature/RME/FrontOfficeRegistrationConsentEndToEndTest.php',
        // R2-2 (OD-R22-DESIGN-1 rev.1, AC-R22-11) — failed_jobs.exception holds only the
        // value-free descriptor, the payload inventory is closed, and worker log records
        // carry no exception message, raw legacy message or stderr text (LOG-A). A
        // regression is silent: a failed job still lands in failed_jobs. Selected by the
        // `QueueFailedJob` token in BOTH critical variants.
        'tests/Feature/Queue/QueueFailedJobExceptionRedactionTest.php',
        'tests/Feature/Queue/QueueFailedJobDiagnosticAllowlistTest.php',
        'tests/Feature/Queue/QueueFailedJobPayloadInventoryTest.php',
        'tests/Feature/Queue/QueueFailedJobWorkerLogRedactionTest.php',
    ],

    /*
     * The Critical Gate warning contract — CICD-CRITICAL-GATE-FILE-GET-CONTENTS-WARN-1.
     *
     * The gate used to conclude `success` while reporting
     * `Tests: 2222 warnings, 9 passed` — 128 of its 129 test files marked WARN.
     * Failures were always enforced, but warnings had no contract at all, so
     * 99.6% of the gate's own output was noise and a genuinely new warning was
     * indistinguishable from the baseline.
     *
     * Root cause of that baseline: the application environment file is OPTIONAL
     * by framework design and is deliberately never committed, so CI supplies
     * configuration through each job's `env:` block instead. The framework
     * still resolves the path and reads it on every application boot, and with
     * nothing there the read failed and PHPUnit recorded a warning on every
     * test that boots the application — which is every test except the one
     * file that never boots it. CI now writes an EMPTY environment file, which
     * makes the by-design "no file-based configuration" state explicit: the
     * read succeeds and yields zero variables, byte-for-byte the configuration
     * CI already resolved.
     *
     * `expected_warning_count` is a DECLARED baseline, not a tolerance to be
     * raised. There is deliberately no warning-text allowlist: an expected
     * condition is represented at its causal boundary, never by matching the
     * text of a warning that is still being emitted.
     */
    'critical_gate_warning_contract' => [
        'enabled' => (bool) env('CI_CRITICAL_GATE_WARNING_CONTRACT_ENABLED', true),

        // Raising this to absorb a new warning is a governance violation.
        'expected_warning_count' => (int) env('CI_CRITICAL_GATE_EXPECTED_WARNINGS', 0),

        'log' => 'storage/ci-evidence/nsf-r011-critical-tests.log',

        'command' => 'ci:assert-critical-gate-warning-contract',

        /*
         * Every job that boots the application under test must provision the
         * environment file first. Matched by STEP NAME so the marker carries no
         * filename literal — the release-evidence safety scan bans that literal
         * in captured governance text.
         */
        'environment_provisioning_step' => 'Provision the CI environment file',

        'environment_provisioning_jobs' => [
            'critical_test_gate',
            'critical_test_gate_self_hosted',
            'selective_module_gate',
            'release_safety_gate',
            'nsf10_release_evidence_gate',
            'full_suite_gate',
            // DEV-AI-CLAUDE-MEMORY-OPTIMIZATION-1 — runs the AI instruction-system contract.
            'quality_gate',
        ],

        /*
         * Shapes that would make the gate lie rather than fix its cause. None
         * of these may appear in the workflow or in the CI shell helpers.
         */
        'forbidden_suppression_markers' => [
            'error_reporting(0)',
            'grep -v warning',
            'grep -v file_get_contents',
            'ignoreSuppressionOfPhpWarnings',
            'restrictWarnings',
        ],
    ],

    /*
     * Steps whose exit status MUST survive a pipe.
     *
     * A shell pipeline reports the status of its LAST command, so
     * `producer | tee evidence` reports tee's success and discards the
     * producer's failure. The runner health check was written that way: it
     * printed `DECISION: NO-GO`, exited 1, and the step still went green —
     * migrations and Pest then ran on a runner that had just failed its own
     * safety check.
     *
     * Every step named here writes evidence through a pipe AND gates something
     * safety-critical, so each must either declare `shell: bash` (which adds
     * `-o pipefail`) or capture PIPESTATUS explicitly. Evidence is never
     * dropped to work around this — it is preserved and the status propagated.
     *
     * CICD-CTRL-3B extends the list to the NSF-9 and NSF-10 producers. That gap
     * is why the defect survived CICD-CTRL-3A: the check below was already
     * correct, but it only ran against the steps named here, and the release
     * gates were not among them. Every one of these producers exits non-zero
     * for exactly one reason — the governance decision is FAIL (GO and WATCH
     * both exit 0) — so a swallowed status turned a release-blocking NO-GO into
     * a green required check.
     */
    'strict_pipeline_steps' => [
        // CICD-CTRL-3A — self-hosted runner and critical regression gate.
        'Runner health check (CICD-CTRL-3)',
        'Assert authoritative PHP runtime (CICD-CTRL-3)',
        'Self-hosted runner smoke evidence (CICD-CTRL-3)',
        'Run critical regression tests',

        // CICD-CTRL-3B — NSF-9 release safety & automated smoke gate.
        'Foundation roadmap check',
        'Feature flags governance',
        'Release safety check',
        'Automated smoke (command-readiness only, no base URL in CI)',

        // CICD-CTRL-3B — NSF-10 release evidence gate.
        'Capture NSF-10 release evidence (ci profile)',
        'Check NSF-10 release evidence (ci profile)',
        'Release safety check (ci profile)',

        /*
         * CICD-FIX-6 — NSF-R011 full suite gate.
         *
         * This is the step the false-green problem is named after: a run once
         * logged `Tests: 1202 failed` and still concluded `success`, because
         * `php artisan test | tee ...` reports tee's status under GitHub's
         * default `bash -e` shell, which carries no `-o pipefail`.
         *
         * CICD-CTRL-3 repaired the step by declaring `shell: bash`, but never
         * added it here — and the scanner only inspects steps named in this
         * list. So the longest and most expensive gate in the pipeline was the
         * one gate its own guard could not see: deleting that `shell: bash`
         * line would silently restore a green full suite over a red one.
         */
        'Run full Pest suite',

        // DEV-AI-CLAUDE-MEMORY-OPTIMIZATION-1 — the AI instruction-system contract in the
        // always-on NSF-R012 quality gate (the only gate an instructions-only change reaches).
        'AI instruction system contract',
        'Rule 256 simple development CI contract',

        // DMS-POSTMIGRATION-PR-INTEGRATION-1 — `npm run test:js | tee` runs the
        // scanner agent's security suite (the only tests that prove an untrusted
        // origin, a missing Origin or a rebinding Host never reaches the KTP
        // scanner). The step was safe only because it happened to declare
        // `shell: bash`; unregistered, deleting that line would have turned every
        // JS test into a non-gating step without any check noticing.
        'JavaScript unit tests',
    ],

    /*
     * Runtime evidence must describe what actually executed.
     *
     * The self-hosted evidence used to name a container engine unconditionally,
     * so a run on a host with no Podman — executing the native runtime — still
     * reported "engine=rootless podman" while its own smoke line read
     * `container_engine=` (empty). Evidence that contradicts itself is worse
     * than no evidence, because it gets quoted in closure reports.
     */
    'runtime_evidence' => [
        // The wrapper resolves and reports the mode; the workflow must ask it
        // rather than assert a mode of its own.
        'required_marker' => '--print-runtime',

        /*
         * Claims that assert one specific engine unconditionally.
         *
         * These ban HARD-CODED engine claims, not legitimate resolved output.
         * The resolver emits `container_engine=podman` for a real container-mode
         * runner and that must keep working; what is forbidden is a literal
         * baked into the workflow, which stays fixed while the runtime changes
         * underneath it.
         *
         * CICD-CTRL-3C adds the third such literal. CICD-CTRL-3A derived the
         * smoke and PHP-assertion steps from the resolver and banned the two
         * markers below, but the NSF-R011 evidence-summary step still asserted
         * an engine and image of its own, and none of the existing markers
         * matched its wording. It shipped a self-hosted artifact claiming a
         * container runtime on a host with no container engine, contradicting
         * the same job's log. The literal is assembled here rather than written
         * out so this registry does not itself become a match for the scan.
         */
        'forbidden_markers' => [
            'engine=rootless podman',
            'container_engine=$(podman --version)',
            'runtime='.'rootless-podman',
        ],
    ],

    /*
     * Production commands that must never appear in the CI workflow. Deployment
     * and rollback belong to the VPS boundary, not to a CI runner.
     */
    'forbidden_ci_production_commands' => [
        'deploy-vps-runner.sh',
        'deploy-vps.sh',
        'rollback-vps.sh',
    ],

    /*
     * DMS-POST-MIGRATION-DEV-INFRA-ALIGNMENT-1 — no GitHub workflow may open a
     * remote session to a server. The retired deploy workflow used to keyscan
     * whatever host answered (trust on first use) and pipe the deploy program
     * over SSH to a secret-named host; once DNS moved to the new production
     * host, a single manual dispatch would have targeted live clinics. Matched
     * against EXECUTABLE workflow lines only (YAML comments are ignored), so a
     * workflow may still explain what it must never do.
     */
    'forbidden_workflow_remote_access_markers' => [
        'ssh-keyscan',
        'StrictHostKeyChecking',
        'UserKnownHostsFile',
        'secrets.VPS_',
        'ssh ',
        'scp ',
        'rsync ',
        "'bash -s'",
    ],

    /*
     * Production database isolation guard (`ci:assert-non-production-database`).
     *
     * The guard is rule-based, not IP-based: a CI database must be local and
     * must carry a CI/test name. That blocks every remote database, including
     * ones nobody thought to denylist.
     */
    'database_guard' => [
        // APP_ENV values a CI run may use.
        'allowed_app_envs' => ['testing'],

        // Hosts a CI database may live on. Anything else is a hard FAIL.
        'allowed_hosts' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('CI_DB_ALLOWED_HOSTS', '127.0.0.1,localhost,::1,postgres'))
        ))),

        // Database names a CI run may use, exact match.
        'allowed_databases' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('CI_DB_ALLOWED_DATABASES', 'testing,daengtisia_ci'))
        ))),

        // Additional accepted name shapes for disposable CI databases.
        'allowed_database_patterns' => [
            '/^daengtisia_ci(_[a-z0-9_]+)?$/',
            '/^testing(_[a-z0-9_]+)?$/',
            '/_(test|testing|ci)$/',
        ],

        /*
         * Known production database names. Explicit denial on top of the
         * allowlist so a misconfigured allowlist still cannot reach production.
         */
        'denied_databases' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('CI_DB_DENIED_DATABASES', 'asia_dental_lab_pilot,asia_dental_lab'))
        ))),

        // Substrings that mark a database name as production-like.
        'denied_database_substrings' => ['pilot', 'prod', 'production', 'live'],
    ],

    /*
     * Paths that must NOT exist on the runner (checked by the health script).
     * The runner is a CI machine; production material has no reason to be there.
     */
    'forbidden_runner_paths' => [
        'production_ssh_key' => '.ssh/daengtisiams_vps_ed25519',
        'production_deploy_key' => '.ssh/daengtisiams_deploy',
    ],

    /*
     * Host tooling the runner must provide. The runner is pre-provisioned so CI
     * jobs never need sudo at run time.
     *
     * PHP, Composer and Poppler are deliberately NOT host requirements — they
     * come from the pinned CI image (see `ci_runtime`), because the host OS
     * cannot supply the authoritative PHP version.
     */
    'required_host_tooling' => [
        'node',
        'npm',
        'psql',
        'git',
    ],

    /*
     * Tooling required in addition to the above, per runtime mode.
     *
     * In native mode the host itself is the authoritative runtime, so PHP,
     * Composer and Poppler become host requirements. In podman mode they are
     * supplied by the pinned image instead and must NOT be demanded of the host.
     */
    'required_host_tooling_by_mode' => [
        'native' => ['php', 'composer', 'pdfinfo', 'pdftoppm'],
        'podman' => ['podman'],
    ],

    // PHP major.minor the CI runtime must provide, matching the GitHub-hosted gate.
    'required_php_version' => env('CI_RUNNER_PHP_VERSION', '8.3'),

    /*
     * Authoritative CI runtime.
     *
     * The contract is SEMANTIC RUNTIME EQUIVALENCE, not a specific container
     * engine: whatever executes a CI command must provide the same PHP
     * major.minor, the same extension set and the same Poppler binaries as the
     * GitHub-hosted gate. The wrapper proves that at run time in either mode and
     * never falls back to a mismatched PHP.
     *
     * native — the host OS ships the authoritative PHP (Ubuntu 24.04 ships 8.3).
     *          Preferred: no image build, no rootless plumbing, no userns
     *          mapping, fewer moving parts to drift.
     * podman — the runtime comes from the pinned image. Required when the host
     *          cannot supply the authoritative PHP; this is why the wrapper was
     *          originally written, on an Ubuntu 26.04 host that shipped only
     *          PHP 8.5. Runs ROOTLESS under the dedicated service user.
     *
     * Docker is forbidden in BOTH modes: the docker group is root-equivalent.
     */
    'ci_runtime' => [
        'mode' => env('CI_RUNTIME_MODE', 'auto'),
        'allowed_modes' => ['native', 'podman'],

        // Container engine used when (and only when) mode resolves to podman.
        'engine' => 'podman',
        'rootless' => true,
        'image' => env('CI_PHP_IMAGE', 'localhost/daengtisia-ci-php:8.3'),
        'containerfile' => '.github/ci-runtime/Containerfile.php83',
        'wrapper_script' => 'scripts/ci/self-hosted-php.sh',

        // The base image must be pinned by digest, never by a floating tag.
        'require_digest_pin' => true,

        // Extension set the image must provide, mirroring the setup-php list
        // used by the GitHub-hosted critical gate.
        'required_extensions' => [
            'dom',
            'curl',
            'libxml',
            'mbstring',
            'zip',
            'pcntl',
            'pdo',
            'pdo_pgsql',
            'bcmath',
            'gd',
            'exif',
        ],

        /*
         * Poppler must exist inside the image: the critical filter covers
         * LegacyRme, whose Poppler suite SKIPS when these are missing. Omitting
         * them would silently make the self-hosted gate weaker than the
         * authoritative one.
         */
        'required_binaries' => ['pdfinfo', 'pdftoppm'],

        /*
         * Group membership that must never be granted to the service user.
         *
         * These are checked unconditionally by the health script — never behind
         * a container-runtime probe, because a missing tool must not be able to
         * suppress a root-equivalence finding.
         *
         * docker / lxd  : both hand out root-equivalent control of the host.
         * sudo / wheel  : direct privilege escalation.
         * root          : membership in the root group.
         * adm / disk / shadow : privileged read of logs, raw devices, and the
         *                 password database respectively.
         */
        'forbidden_service_user_groups' => [
            'docker',
            'sudo',
            'lxd',
            'wheel',
            'root',
            'adm',
            'disk',
            'shadow',
        ],
    ],

    /*
     * CI database parity.
     *
     * The authoritative gate runs `postgres:16` as a service container. The
     * runner host ships PostgreSQL 18, and that version difference produced
     * self-hosted-only test failures (aborted-transaction cascades out of
     * Dq1AuditService) — so the CI database is pinned to the same major version
     * the gate uses, supplied the same way the PHP runtime is: a pinned image
     * under rootless Podman, loopback-only.
     *
     * The host PostgreSQL is deliberately left untouched; a co-tenant project
     * on this machine may depend on it.
     */
    'ci_database' => [
        'engine' => 'podman',
        'rootless' => true,
        'image' => env('CI_DB_IMAGE', 'docker.io/library/postgres:16'),
        // Resolved 2026-08-07; PostgreSQL 16.14, the same major production runs.
        'image_digest' => 'sha256:670391653713782e51974845b217c56fed4dd8729142299c43c919a8d3e15e00',
        'service_unit' => 'ci-pg16.service',
        'host' => env('CI_RUNNER_DB_HOST', '127.0.0.1'),
        'port' => (int) env('CI_RUNNER_DB_PORT', 5433),
        'database' => env('CI_RUNNER_DB_NAME', 'daengtisia_ci'),
        'username' => env('CI_RUNNER_DB_USER', 'daengtisia_ci_user'),

        // Must match the major version of the workflow's service container.
        'required_major_version' => env('CI_RUNNER_DB_MAJOR', '16'),

        // Pinned by digest for the same reason as the PHP runtime.
        'require_digest_pin' => true,
    ],

    /*
     * Resource guards enforced by the health script before a heavy job runs.
     * Below these thresholds the runner reports NO-GO instead of thrashing.
     */
    'resource_guards' => [
        /*
         * Sized for the actual CI host, not for a hypothetical large one.
         *
         * The previous 40GB floor was set against a 231GB laptop disk. On the
         * 58GB Biznet VPS it would report NO-GO permanently — a guard that can
         * never pass is not a guard, it is an outage. 15GB still leaves room for
         * a full vendor/ + node_modules/ + workspace + database on this host,
         * and the bounded-cache policy below keeps it from creeping.
         *
         * RAM: 2GB available is the floor for one sequential heavy job on a
         * 7.8GB host with 4GB of swap behind it.
         */
        'min_free_disk_gb' => (int) env('CI_RUNNER_MIN_FREE_DISK_GB', 15),
        'min_available_ram_mb' => (int) env('CI_RUNNER_MIN_AVAILABLE_RAM_MB', 2048),
    ],

    /*
     * Concurrency posture. Heavy jobs run one at a time on this hardware; the
     * Pest worker count is set from a real benchmark, never from core count.
     */
    'concurrency' => [
        'max_parallel_heavy_jobs' => (int) env('CI_RUNNER_MAX_HEAVY_JOBS', 1),
        'pest_workers' => (int) env('CI_RUNNER_PEST_WORKERS', 2),
        'pest_workers_benchmarked' => [1, 2, 3],
    ],

    // The CICD-CTRL-3 governance rule ids (published into the foundation summary).
    'governance_section' => 'self_hosted_runner_governance',
];
