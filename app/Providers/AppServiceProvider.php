<?php

namespace App\Providers;

use App\Exceptions\ForbiddenProductionCommandException;
use App\Modules\DoctorAccess\Listeners\ClaimDoctorSessionLease;
use App\Modules\Patient\Services\PatientDocumentAccessService;
use App\Modules\Prescription\Gateways\CloudApiWhatsAppGateway;
use App\Modules\Prescription\Gateways\DisabledWhatsAppGateway;
use App\Modules\Prescription\Gateways\FakeWhatsAppGateway;
use App\Modules\Prescription\Gateways\WhatsAppGatewayInterface;
use App\Services\Foundation\FeatureFlagService;
use App\Support\Android\AndroidDoctorEnforcementScope;
use App\Support\Android\AndroidReleaseGovernanceScanner;
use App\Support\Android\ApksignerFingerprintResolver;
use App\Support\Android\KotlinSourceScanner;
use App\Support\Android\Phase4aPilotPreparationScanner;
use App\Support\Android\SignerFingerprintResolver;
use App\Support\Database\MigrationConnection;
use App\Support\Deploy\ForbiddenConsoleCommandGuard;
use App\Support\Deploy\ProductionShellCommandGuard;
use App\Support\DeveloperConsole\SensitiveValueMasker;
use App\Support\Devflow\CanonicalBaseRefResolver;
use App\Support\Devflow\DevflowScanner;
use App\Support\Devflow\GitChangeInspector;
use App\Support\Devflow\SharedFoundationScanner;
use App\Support\Foundation\GovernanceEvaluation;
use App\Support\Logging\QueueWorkerProcess;
use App\Support\Queue\FailedJobExceptionSanitizer;
use App\Support\Queue\SanitizingFailedJobProvider;
use App\Support\Routing\DatabaseRouteKey;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        require_once app_path('Support/helpers.php');

        // DMS-SPN4-READY-PILOT-1 R6-B2b — the migration connection fails closed on
        // its first connect and on every reconnect (see MigrationConnection). It is
        // registered as soon as the database manager exists, so nothing can resolve
        // `pgsql_migrate` without it.
        $this->app->afterResolving('db', function (DatabaseManager $db, $app): void {
            MigrationConnection::register($db, $app['db.factory']);
        });
        if ($this->app->resolved('db')) {
            MigrationConnection::register($this->app['db'], $this->app['db.factory']);
        }

        // R2-2 (OD-R22-DESIGN-1 rev.1, design A) — failed_jobs.exception stores the
        // value-free descriptor only; the payload and every other provider
        // method pass through unchanged (database-uuids stays the driver).
        $this->app->extend('queue.failer', fn ($inner, $app) => new SanitizingFailedJobProvider(
            $inner,
            $app->make(FailedJobExceptionSanitizer::class),
        ));

        // CICD-GOVERNANCE-EVALUATION-MEMO-1 — shared so every governance gate
        // reached during one evaluation sees the same memo. It caches only while
        // an evaluation is open and forgets everything when it closes.
        $this->app->singleton(GovernanceEvaluation::class);

        // DEVFLOW-1 read-only scanners need the repository base path.
        $this->app->bind(DevflowScanner::class, fn () => new DevflowScanner(base_path()));
        $this->app->bind(SharedFoundationScanner::class, fn () => new SharedFoundationScanner(base_path()));

        // FEATURE-DOCTOR-TRUSTED-ANDROID-DEVICE-LOCK-1 Phase 3.5 — same shape:
        // a read-only scanner that reads the repository, so it needs the base
        // path rather than guessing one.
        $this->app->bind(
            AndroidReleaseGovernanceScanner::class,
            fn ($app) => new AndroidReleaseGovernanceScanner($app->make(KotlinSourceScanner::class), base_path()),
        );

        // PHASE4A-DOCTOR-ANDROID-PILOT-PREPARATION-1. Same reason as the
        // scanner above: the base path is a constructor argument rather than a
        // `base_path()` call inside the class, so a test can point it somewhere
        // else without reaching into the container.
        $this->app->bind(
            Phase4aPilotPreparationScanner::class,
            fn ($app) => new Phase4aPilotPreparationScanner(
                $app->make(FeatureFlagService::class),
                $app->make(AndroidDoctorEnforcementScope::class),
                base_path(),
            ),
        );

        // REVISION-DOCTOR-ANDROID-DIRECT-APK-SIGNING-DISTRIBUTION-1 — the
        // release verifier reads the signer certificate through this seam, so
        // a test can drive it without shipping a signed APK into the repo.
        $this->app->bind(SignerFingerprintResolver::class, ApksignerFingerprintResolver::class);

        $this->app->bind(ProductionShellCommandGuard::class, fn ($app) => new ProductionShellCommandGuard(base_path(), $app->make(SensitiveValueMasker::class)));

        // DEVFLOW-FIX-BASE-REF-1 — the canonical base authority. Bound per
        // resolution (not shared) so each command invocation pins its own base
        // and a long-lived container never serves a stale pinned SHA.
        $this->app->bind(CanonicalBaseRefResolver::class, fn () => new CanonicalBaseRefResolver(base_path()));
        $this->app->bind(GitChangeInspector::class, fn ($app) => new GitChangeInspector(
            base_path(),
            $app->make(CanonicalBaseRefResolver::class),
        ));

        $this->bindWhatsAppGateway();
    }

    /**
     * FIX-CLINIC-OPS-BRANCH-CONTEXT-WA-1 (FIX-02) — resolve the WhatsApp
     * Business Platform gateway.
     *
     * Fail closed: the real Cloud API client is bound ONLY when the integration
     * is switched on AND its driver is explicitly cloud_api. Anything else —
     * including a deployment with no credentials at all — gets the disabled
     * gateway, which opens no network connection under any circumstance.
     */
    private function bindWhatsAppGateway(): void
    {
        $this->app->bind(WhatsAppGatewayInterface::class, function ($app) {
            $driver = (string) config('whatsapp.driver', 'disabled');

            if ($driver === 'fake') {
                return $app->make(FakeWhatsAppGateway::class);
            }

            if (! config('whatsapp.enabled', false) || $driver !== 'cloud_api') {
                return new DisabledWhatsAppGateway;
            }

            return new CloudApiWhatsAppGateway(
                $app->make(HttpFactory::class),
                $app->make(SensitiveValueMasker::class),
                (array) config('whatsapp.cloud_api', []),
                (array) config('whatsapp.allowed_hosts', []),
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // DMS-RME-REVISION-PROGRAM-1 / R-01 — global route patterns apply only
        // to routes defined AFTER they are registered, so this runs before the
        // route files load (see DatabaseRouteKey).
        DatabaseRouteKey::register();

        $this->registerDoctorAppLoginRateLimiters();
        $this->registerKtpScanRateLimiter();
        $this->registerPatientDocumentRateLimiter();
        $this->refuseForbiddenConsoleCommands();
        $this->registerDoctorSessionLeaseListener();
        $this->registerMigrationConnectionBackstop();
        $this->markQueueWorkerProcess();
    }

    /**
     * R2-2 LOG-A (68ma §3.1 G1) — a `queue:work` process sets the process-scoped
     * flag that activates the worker log processor in the existing
     * RedactDatabaseErrors tap. A worker process runs nothing else.
     */
    private function markQueueWorkerProcess(): void
    {
        Event::listen(function (CommandStarting $event): void {
            if ($event->command === 'queue:work') {
                QueueWorkerProcess::mark();
            }
        });
    }

    /**
     * DMS-SPN4-READY-PILOT-1 R6-B2b review round 2 (finding 4): after every
     * migration of a `pgsql_migrate` run, the server must still report the owner
     * role and no object in `public` owned by another role (see
     * MigrationConnection::assertAfterMigration). Explicit Event::listen() in
     * boot(), as the doctor session-lease listener below explains.
     */
    private function registerMigrationConnectionBackstop(): void
    {
        Event::listen(MigrationEnded::class, function (MigrationEnded $event): void {
            MigrationConnection::assertAfterMigration($event, $this->app->make('migrator'), $this->app->make('db'));
        });
    }

    /**
     * DOCTOR-ACCESS-SINGLE-SESSION-BRANCH-LOCK-1 — claim the doctor session
     * lease on every production authentication entry.
     *
     * WHY THE REGISTRATION IS EXPLICIT AND MUST STAY THAT WAY. This application
     * never calls withEvents() while building the framework, which is the only
     * thing that registers the framework's event service provider and turns on
     * listener discovery. A listener placed in a conventional directory and
     * left to be discovered would silently never run — and a session-lease
     * claim that silently never runs looks exactly like a capability that is
     * switched off. Event::listen() in boot() is the established pattern here;
     * the console-command guard above uses it too.
     *
     * WHY THE Login EVENT IS THE CLAIM SITE is argued in full on the listener:
     * it is the only hook that also covers the remember-me recaller path, which
     * mints an authenticated session through no controller at all, and it is
     * the hook that setUser() — and therefore the test suite's actingAs() —
     * does NOT fire.
     */
    private function registerDoctorSessionLeaseListener(): void
    {
        Event::listen(Login::class, ClaimDoctorSessionLease::class);
    }

    /**
     * DOCTOR-PWA-GLOBAL-ROLLOUT-READINESS-1 — refuse a forbidden console
     * command at the moment it is typed.
     *
     * `ProductionShellCommandGuard` scans the tracked executable scripts, and
     * it does that well. It cannot see an invocation that was never written to
     * a file — an operator typing into an interactive session. `CommandStarting`
     * is the one place every invocation passes through regardless of how it
     * started, so the runtime half of the control sits here.
     *
     * The guard is resolved per invocation rather than captured, so a config
     * change takes effect without a rebuilt container.
     */
    private function refuseForbiddenConsoleCommands(): void
    {
        Event::listen(function (CommandStarting $event): void {
            $guard = $this->app->make(ForbiddenConsoleCommandGuard::class);

            if ($guard->shouldBlock($event->command, (string) $this->app->environment())) {
                throw new ForbiddenProductionCommandException($guard->reason((string) $event->command));
            }
        });
    }

    /**
     * REVISION-REGISTRATION-KTP-CAMERA-OCR-1 — bounds the KTP temp upload and the
     * OCR parse endpoint per authenticated user AND per route, so a burst of
     * OCR retries cannot exhaust the upload budget (or the reverse). A real
     * capture is one upload + one parse; retakes stay well inside the limit.
     */
    private function registerKtpScanRateLimiter(): void
    {
        RateLimiter::for('ktp-scan', function (Request $request) {
            $actor = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return Limit::perMinute(20)->by('ktp-scan|'.$actor.'|'.($request->route()?->getName() ?? $request->path()));
        });
    }

    /**
     * SECURITY-PATIENT-KTP-ARCHIVE-BRANCH-ISOLATION-1 — per account, per
     * document route. Every request to a stored identity document is audited
     * (granted or denied), so an unthrottled loop of forged ids would turn the
     * audit trail into a write amplifier. A real operator opens a card a handful
     * of times; the limit is far above that.
     */
    private function registerPatientDocumentRateLimiter(): void
    {
        RateLimiter::for(PatientDocumentAccessService::RATE_LIMITER, function (Request $request) {
            $actor = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return Limit::perMinute(PatientDocumentAccessService::REQUESTS_PER_MINUTE)
                ->by('patient-document|'.$actor.'|'.($request->route()?->getName() ?? $request->path()));
        });
    }

    /**
     * REVISION-DOCTOR-AUTO-DEVICE-APPROVAL-APP-ONLY-LOGIN-1 — dedicated buckets
     * for the doctor login surface.
     *
     * WHY NAMED LIMITERS RATHER THAN `throttle:10,1`.
     *
     * Laravel resolves an anonymous throttle signature from the DOMAIN and the
     * IP — not the URI. Every anonymously-throttled route therefore shares ONE
     * counter per caller, and the strictest limit on any of them governs all of
     * them. Adding a strict `throttle:10,1` to doctor login would have silently
     * tightened enrolment, status polling, challenge and proof to the same ten
     * requests a minute, which for a clinic whose tablets sit behind one NAT
     * address is an outage rather than a control.
     *
     * These two buckets are keyed independently, so the new surface is
     * rate limited hard without touching the Phase 3 device channel.
     *
     * `doctor-app-login` is the one endpoint that both accepts a password and
     * can create a row an approver has to look at, so it is what a credential
     * stuffer would grind and what an attacker would use to flood the approval
     * inbox. Ten a minute per address is generous for humans mistyping a
     * password and useless for that.
     */
    private function registerDoctorAppLoginRateLimiters(): void
    {
        RateLimiter::for('doctor-app-login', function (Request $request) {
            return Limit::perMinute(10)->by('doctor-app-login|'.$request->ip());
        });

        // Challenges are cheap and a client legitimately asks for one per
        // attempt, plus retries after a network blip.
        RateLimiter::for('doctor-app-login-challenge', function (Request $request) {
            return Limit::perMinute(30)->by('doctor-app-login-challenge|'.$request->ip());
        });
    }
}
