<?php

use App\Console\Commands\AssignOwnerRoleCommand;
use App\Console\Commands\PatientDocumentsAuditCommand;
use App\Console\Commands\PatientDocumentsPruneTempCommand;
use App\Console\Commands\PruneInventoryAnalyticsSummaryCommand;
use App\Console\Commands\RefreshInventoryAnalyticsSummaryCommand;
use App\Exceptions\ForbiddenProductionCommandException;
use App\Http\Middleware\AttachRequestCorrelationContext;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Models\User;
use App\Modules\ClinicVisit\Middleware\EnsureVisitRoomAssigned;
use App\Modules\DoctorAccess\Middleware\EnsureDoctorSessionLease;
use App\Modules\DoctorDevice\Middleware\EnsureDoctorDeviceSession;
use App\Modules\FrontOfficeDevice\Middleware\EnsureFrontOfficeDeviceSession;
use App\Modules\Observability\Middleware\RecordRequestTelemetry;
use App\Modules\Observability\Services\RequestTelemetryRecorder;
use App\Modules\Observability\Support\TelemetryCollector;
use App\Modules\RME\Middleware\RefuseDoctorClinicalPrintBeforeBinding;
use App\Modules\RME\Middleware\RefuseOutOfBranchClinicalWrite;
use App\Modules\RME\Services\DoctorPatientScopeService;
use App\Modules\RmeOnlineContext\Middleware\EnsureRmeOnlineContext;
use App\Modules\RmeOnlineContext\Middleware\TouchOnlineContextLastSeen;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        // FEATURE-DOCTOR-TRUSTED-ANDROID-DEVICE-LOCK-1 Phase 3 — the Android
        // Clinic App's device channel. Registered as an API group on purpose:
        // stateless, no session cookie, no CSRF token, because the caller is
        // hardware proving possession of a key rather than a logged-in human.
        // These routes never authenticate a Doctor; enforcement stays OFF.
        api: __DIR__.'/../routes/device_api.php',
        apiPrefix: 'device-api',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([
        AssignOwnerRoleCommand::class,
        PatientDocumentsAuditCommand::class,
        PatientDocumentsPruneTempCommand::class,
        PruneInventoryAnalyticsSummaryCommand::class,
        RefreshInventoryAnalyticsSummaryCommand::class,
    ])
    ->withMiddleware(function (Middleware $middleware) {
        // LB-1 — trusted proxies are opt-in via LB_TRUSTED_PROXIES; empty
        // (default) leaves Laravel's stock TrustProxies behavior untouched
        // (trusts nothing), which is safe for a single VPS pilot.
        $trustedProxies = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('LB_TRUSTED_PROXIES', ''))
        )));
        if ($trustedProxies !== []) {
            $middleware->trustProxies(at: $trustedProxies);
        }

        // OBS-1 — attach request/correlation id + safe log context as early
        // as possible, and set the response header as late as possible.
        // FEATURE-DEV-CONSOLE-OBSERVABILITY-1 — request telemetry for the
        // Observability Console. GLOBAL, not in the web group, so a 404 for a
        // path that matches no route is still observed. handle() only measures
        // and arms an in-memory collector; every write happens in terminate(),
        // after the response has been sent. Inert when
        // observability_console.enabled is false.
        $middleware->prepend(RecordRequestTelemetry::class);

        $middleware->web(prepend: [
            AttachRequestCorrelationContext::class,
        ]);

        // ORDER INSIDE THIS LIST IS LOAD-BEARING, NOT COSMETIC. Every entry
        // here runs after StartSession, so each one can read the session and
        // the authenticated user — but they run in the order written, and a
        // middleware that tears a session down must run BEFORE any middleware
        // that writes on the way past.
        //
        // The first four entries are the session gates. They are named once,
        // here, because the priority list below also raises them, as one block
        // in this same order, above route-model binding (rule 243 §2.10 (a)).
        $sessionGates = [
            // DOCTOR-ACCESS-SINGLE-SESSION-BRANCH-LOCK-1 — one active session
            // per doctor, and the branch that session was established under.
            // A NO-OP while its flag is off and on any session driver whose
            // liveness cannot be observed: the first line reads that and
            // returns. A session carrying no lease token is ALWAYS passed
            // through, so nothing that authenticates any other way is affected.
            //
            // FIRST, DELIBERATELY. TouchOnlineContextLastSeen below refreshes
            // presence unconditionally, and clinic-room occupancy keys off that
            // row — appended later, the very request that evicts a doctor would
            // first refresh their presence and leave a ghost holding a room.
            // EnsureRmeOnlineContext below redirects a doctor with no live
            // context to the branch selector, so appended after it an evicted
            // doctor would be redirected and this check would never run.
            // Prepending is impossible: group prepends land before
            // StartSession, where there is no session and no user.
            EnsureDoctorSessionLease::class,
            // HARDENING-RME-ACTIVE-USER-PATIENT-SELECTION-1 (rule 200) — a
            // session of an account deactivated since it logged in (or a
            // remember-me cookie restoring one) is torn down here, before the
            // presence touch below could refresh it and before the context
            // gate could redirect it to the branch selector. Second, not first:
            // the lease middleware above keeps its documented first place, and
            // for a deactivated doctor the order between the two is immaterial
            // — this one releases the lease either way.
            EnsureAccountIsActive::class,
            TouchOnlineContextLastSeen::class,
            EnsureRmeOnlineContext::class,
        ];

        $middleware->web(append: [
            ...$sessionGates,
            // REVISION-DOCTOR-AUTO-DEVICE-APPROVAL-APP-ONLY-LOGIN-1 — session
            // to device binding. A NO-OP while enforcement is off: its first
            // line reads one config value and returns, so no protected route
            // requires device proof today. Registered globally rather than on a
            // route group because a revoked tablet has to stop working
            // EVERYWHERE, and an enumerated list of protected routes is a list
            // somebody eventually forgets to extend.
            //
            // CORRECTION, recorded rather than quietly fixed: "stop working
            // EVERYWHERE" describes the ROUTE coverage this global registration
            // buys, and nothing more. Being LAST in this list, it does not stop
            // a doomed request from having already refreshed presence and
            // resolved an online context on its way here. It is left last
            // because a dead lease and a revoked device are independent reasons
            // with independent audit actions, and whichever fires first tears
            // the session down.
            EnsureDoctorDeviceSession::class,

            // REVISION-FRONT-OFFICE-BRANCH-DEVICE-LOCK-1 — the same idea for
            // the four approved front-desk accounts: re-check that the session
            // is still on an approved device that still belongs to the branch
            // that account is pinned to.
            //
            // A NO-OP while the flag is off, and a no-op for every account
            // outside the four-id cohort even when it is on — including the four
            // OTHER Front Office accounts, which is the property this sprint
            // exists to preserve.
            //
            // Global for the doctor gate's reason: a disabled tablet has to stop
            // working everywhere, and an enumerated route list is a list
            // somebody eventually forgets to extend. Placed after the doctor
            // gate because the two are independent reasons with independent
            // audit actions, and no account is ever in both cohorts — a Front
            // Office clerk holds no doctor record.
            EnsureFrontOfficeDeviceSession::class,
        ]);

        // Rule 243 §2.10 (Existence, status-code signals) — every gate that
        // decides on the ACCOUNT alone answers BEFORE route-model binding.
        // After SubstituteBindings, an account the gate refuses got 404 for an
        // id that does not exist but the gate's own answer for one that exists
        // (the context gate: 403 JSON / 302 to the selector; a missing route
        // permission or role: 403), so the answer told which ids exist.
        // Raised above SubstituteBindings in the priority list, in this order:
        // (a) the four session gates ($sessionGates above), then the two device
        // gates, then (M-1) Spatie's permission, role and role-or-permission
        // middleware. Each keeps its order against every other middleware,
        // `auth` included; the only change to any route's resolved order is
        // that SubstituteBindings now runs after them. None reads a route-bound
        // model: they read the account, the session and the route NAME, which
        // exist before binding. `can:` (Authorize) asks a policy about the
        // record, so it stays after binding.
        foreach ([
            ...$sessionGates,
            EnsureDoctorDeviceSession::class,
            EnsureFrontOfficeDeviceSession::class,
            PermissionMiddleware::class,
            RoleMiddleware::class,
            RoleOrPermissionMiddleware::class,
            // Rule 243 §2.10 residual 2 (doctor print) — the clinical print
            // refusal decides on the account alone (a Doctor never prints or
            // downloads the clinical documents of rule 138 / rule 243 §1), so
            // it answers before binding and lookup too, after the gates above:
            // one 403 for an existing and a missing id.
            RefuseDoctorClinicalPrintBeforeBinding::class,
        ] as $accountGate) {
            $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: $accountGate);
        }

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            // Hotfix Sprint 60.8 — RME room-assignment gate before examination.
            'visit.room' => EnsureVisitRoomAssigned::class,
            // Rule 243 §2.10 residual 2 — the doctor print/download refusal, before
            // binding; the parameter names the door (DoctorPrintRefusalService).
            'clinical-print.doctor-deny' => RefuseDoctorClinicalPrintBeforeBinding::class,
            // Rule 228 §16 — the clinical-document branch scope on record writes.
            'clinical-document.branch' => RefuseOutOfBranchClinicalWrite::class,
            // Sprint 66.0 — doctor/admin online context gate (alias for selective use).
            'rme.online-context' => EnsureRmeOnlineContext::class,
            // REVISION-DOCTOR-AUTO-DEVICE-APPROVAL-APP-ONLY-LOGIN-1 — the same
            // binding check, aliased so a future controlled pilot can scope it
            // to specific routes without editing the global stack.
            'doctor.device.session' => EnsureDoctorDeviceSession::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // DOCTOR-PWA-GLOBAL-ROLLOUT-READINESS-1 — a refused console command
        // must not be written to the application log. Half the reason the REPL
        // is forbidden is that it writes ERROR records which pin the monitoring
        // log signal to WATCH for 24 hours; a guard that logged an ERROR on
        // every refusal would cause the exact harm it prevents. The refusal is
        // reported on the console instead.
        $exceptions->dontReport([
            ForbiddenProductionCommandException::class,
        ]);

        // DMS-RME-COMPREHENSIVE-CLOSURE-1 — a refused clinical form must not
        // copy a signature or a handwriting canvas into the session store. The
        // framework flashes every input except passwords on a validation
        // failure, so a consent, prescription or RM page refused for any reason
        // used to leave the patient's signature image (up to 1M characters) or
        // a whole handwriting page in the sessions table (CG-11, rule 121: that
        // evidence lives only on the private disk). No form restores these
        // fields with old(), so nothing a user sees changes.
        //
        // Rule 244 §4.3 (PR-3b) — the paper-card reason note is free text that
        // may carry personal data and is stored only in its restricted table;
        // a refused registration does not copy it into the session either (the
        // Supervisor RME types it again).
        //
        // Rule 244 §5.3 (owner decision 2026-11-17) — the no-phone exception note
        // is restricted the same way, on both registration forms (Master Data at
        // the top level, Kunjungan → Pasien Baru under `new_patient`).
        //
        // DMS-SPN4-READY-PILOT-1 G6 / REM-2a (CG-11) — identity numbers do not
        // reach the session either. The inputs below are the ones the audit
        // traced (form, request, controller, script): `ktp_number` (Master Data
        // create and edit), `new_patient.ktp_number` (Kunjungan → Pasien Baru),
        // `image_base64` (the KTP scan upload, a picture of the card), the two
        // reference fields refused precisely when they look like a NIK
        // (`owner_approval_reference`, `patient_request_reference`), and — R2-6,
        // found after the first pass, which searched for ktp/nik names only —
        // `consenter_identity_number`, the KTP/SIM number of a guardian on the
        // consent form. A new input carrying an identity number must be added
        // here. After a refusal such a field is empty (on edit: the stored
        // value) and is typed again; the scan token and the OCR flags are still
        // flashed, so an uploaded scan stays attached.
        $exceptions->dontFlash([
            'consenter_signature',
            'doctor_signature',
            'prescription_canvas_data',
            'doctor_signature_canvas_data',
            'handwriting_data',
            'paper_card_reason_note',
            'no_phone_reason_note',
            'new_patient.no_phone_reason_note',
            'ktp_number',
            'new_patient.ktp_number',
            'image_base64',
            'owner_approval_reference',
            'patient_request_reference',
            'consenter_identity_number',
            // RME-PREVISIT-CONSENT-GATE-1 (68jm §3 "Logs") — the General Consent
            // signature (a PNG data URI); its signer's identity number is the
            // `consenter_identity_number` above. A refused capture starts again
            // from an empty canvas: a kept drawing is never re-submitted.
            'signature',
            // The same feature (PR-C request, I1): a guardian's basis of authority
            // ("Dasar kewenangan wali") may name a court order or a family
            // document; it is hashed into the immutable snapshot and never kept
            // in the session. A refused capture asks for it again.
            'guardian_basis',
        ]);

        // Rule 243 §2.10 (Existence) — for an account the encounter scope applies
        // to, a record missing from route-model binding ("No query results for
        // model …") and a bare abort(404) render the scope's own 404 text, "Not
        // Found", so the JSON 404 BODY for an id that does not exist cannot be told
        // from one for an id that exists out of scope (the two status-code signals
        // are closed by the priority entries above and by
        // RefusesOutOfEncounterScopeBeforeValidation). The decision is
        // DoctorPatientScopeService::notFoundFor(); every other account, the
        // exempt roles and the flag OFF keep the framework's body. A failure while
        // deciding never turns a 404 into a 500: it renders the neutral 404 and
        // logs a warning naming the failure's class only (no message, no id).
        $encounterScopeNotFound = static function (ModelNotFoundException|NotFoundHttpException $e): Throwable {
            try {
                $viewer = auth()->user();

                return app(DoctorPatientScopeService::class)->notFoundFor($e, $viewer instanceof User ? $viewer : null);
            } catch (Throwable $failure) {
                try {
                    Log::warning('The doctor encounter scope could not decide a 404; the neutral 404 was rendered.', [
                        'type' => $failure::class,
                    ]);
                } catch (Throwable) {
                    // A failing log channel never turns the 404 into a 500.
                }

                return DoctorPatientScopeService::neutralNotFound($e);
            }
        };
        $exceptions->map(ModelNotFoundException::class, $encounterScopeNotFound);
        $exceptions->map(NotFoundHttpException::class, $encounterScopeNotFound);

        // FEATURE-DEV-CONSOLE-OBSERVABILITY-1 — every rendered exception passes
        // through this hook, including the ones never reported (404, 403,
        // validation). It only NOTES the exception for this request's telemetry
        // and returns the response untouched.
        $exceptions->respond(function ($response, Throwable $e) {
            app(TelemetryCollector::class)->noteException($e);

            return $response;
        });

        // A PHP fatal (e.g. "Maximum execution time exceeded") ends the request
        // before terminate() runs, so it is recorded when reported. Returning
        // nothing lets the default logging continue.
        $exceptions->report(function (FatalError $e) {
            app(RequestTelemetryRecorder::class)->recordFatal($e);
        });
    })->create();
