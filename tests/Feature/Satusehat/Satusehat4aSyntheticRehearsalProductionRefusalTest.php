<?php

/*
 * RME-PREVISIT-CONSENT-GATE-1 PR-A (68jm §2.1, 68jn D; owner approval 68jo) — the
 * SATUSEHAT synthetic rehearsal must never persist a synthetic branch, patient,
 * visit, medical record, invoice, run or batch outside local/testing, whoever
 * asks and however it is reached (web, console, direct service call). A
 * read-only rehearsal stays available and persists nothing.
 *
 * Production is simulated by switching the application environment, the same
 * technique StressSeedRmeHistoryCommandTest uses; afterEach restores `testing`.
 * Selected in CI by the `Satusehat4aSyntheticRehearsal` token (both critical
 * variants) and declared in critical_gate_mandatory_suites.
 */

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\RmeOnlineContext\Middleware\EnsureRmeOnlineContext;
use App\Modules\Satusehat\Exceptions\SyntheticRehearsalWriteRefusedException;
use App\Modules\Satusehat\Services\DataQuality\SatusehatRehearsalService;
use App\Modules\Satusehat\Services\DataQuality\SatusehatSyntheticPilotService;
use App\Modules\Satusehat\Services\Pilot\SatusehatMultiBranchRehearsalService;
use App\Modules\Satusehat\Services\Pilot\SatusehatPilotRehearsalService;
use App\Modules\Satusehat\Services\Pilot\SatusehatRolloutWaveService;
use App\Modules\Satusehat\Support\SyntheticRehearsalEnvironmentGuard;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    config()->set('satusehat.candidate.auto_generate', false);
    config()->set('satusehat.enabled', false);
    config()->set('satusehat.send_enabled', false);
    config()->set('satusehat.environment', 'sandbox');
    Http::preventStrayRequests();
    seedAccessControl();
});

afterEach(function () {
    app()['env'] = 'testing';
});

/** Row counts of every table a synthetic seed, reset, run or batch writes. */
function praSyntheticCounts(): array
{
    $tables = [
        'mst_branches', 'mst_clinics', 'mst_clinic_rooms', 'mst_doctors', 'mst_patients',
        'trx_clinic_visits', 'trx_medical_records', 'trx_rme_invoices', 'trx_rme_invoice_items', 'trx_rme_payments',
        'trx_satusehat_candidates', 'trx_satusehat_data_quality_issues', 'trx_satusehat_pilot_rehearsal_runs',
        'trx_satusehat_audit_logs', 'trx_satusehat_submission_batches', 'trx_satusehat_submission_items',
        'mst_satusehat_code_mappings', 'mst_satusehat_branch_pilot_profiles',
    ];

    $counts = [];
    foreach ($tables as $table) {
        $counts[$table] = DB::table($table)->count();
    }

    return $counts;
}

function praRmeBranch(): Branch
{
    return Branch::factory()->create(['is_active' => true, 'is_rme_enabled' => true]);
}

function praAsProduction(): void
{
    app()['env'] = 'production';
}

/**
 * Middleware not under test on a production-simulated POST: the online-context
 * gate (as every SATUSEHAT HTTP test) and CSRF, which Laravel only skips under
 * `testing`; a real browser posts the token. Authentication, `can:satusehat.access`
 * and the route permission still run.
 *
 * @return list<class-string>
 */
function praUntestedMiddleware(): array
{
    return [EnsureRmeOnlineContext::class, ValidateCsrfToken::class];
}

it('allows synthetic writes only in local and testing, and refuses every other environment name', function () {
    $guard = app(SyntheticRehearsalEnvironmentGuard::class);

    foreach (['local', 'testing'] as $env) {
        app()['env'] = $env;
        expect($guard->writesAllowed())->toBeTrue($env);
    }

    foreach (['production', 'pilot', 'staging', 'stress', 'prod', ''] as $env) {
        app()['env'] = $env;
        expect($guard->writesAllowed())->toBeFalse($env === '' ? '(empty)' : $env)
            ->and(fn () => $guard->assertWritesAllowed('probe'))->toThrow(SyntheticRehearsalWriteRefusedException::class);
    }
});

it('refuses a direct synthetic seed and reset in production before any write, for every actor', function () {
    $supervisor = userInRole('Supervisor RME');
    $admin = superAdmin();
    praAsProduction();
    $before = praSyntheticCounts();

    foreach ([$supervisor, $admin, null] as $actor) {
        expect(fn () => app(SatusehatSyntheticPilotService::class)->seed($actor))
            ->toThrow(SyntheticRehearsalWriteRefusedException::class)
            ->and(fn () => app(SatusehatSyntheticPilotService::class)->reset($actor))
            ->toThrow(SyntheticRehearsalWriteRefusedException::class);
    }

    expect(praSyntheticCounts())->toBe($before)
        ->and(DB::table('trx_clinic_visits')->where('visit_number', 'SYN4A-0001')->exists())->toBeFalse()
        ->and(DB::table('mst_branches')->where('code', 'SYN4A')->exists())->toBeFalse();
    Http::assertNothingSent();
});

it('refuses a persisted pilot and multi-branch rehearsal in production through the services, for every actor', function () {
    $branch = praRmeBranch();
    $actor = User::factory()->create();
    $wave = app(SatusehatRolloutWaveService::class)->createWave(['name' => 'PR-A wave'], $actor);
    app(SatusehatRolloutWaveService::class)->enrollBranch($wave, $branch, $actor);
    $supervisor = userInRole('Supervisor RME');
    $admin = superAdmin();

    praAsProduction();
    $before = praSyntheticCounts();

    foreach ([$supervisor, $admin, null] as $who) {
        expect(fn () => app(SatusehatPilotRehearsalService::class)->run($branch, $who, false))
            ->toThrow(SyntheticRehearsalWriteRefusedException::class)
            ->and(fn () => app(SatusehatMultiBranchRehearsalService::class)->run($wave, $who, false))
            ->toThrow(SyntheticRehearsalWriteRefusedException::class)
            ->and(fn () => app(SatusehatRehearsalService::class)->rehearse($who, true, false))
            ->toThrow(SyntheticRehearsalWriteRefusedException::class);
    }

    expect(praSyntheticCounts())->toBe($before);
    Http::assertNothingSent();
});

it('treats an omitted dry_run as a dry run on the web route in production and records nothing', function () {
    $branch = praRmeBranch();
    $admin = superAdmin();
    praAsProduction();
    $before = praSyntheticCounts();

    $this->actingAs($admin)
        ->withoutMiddleware(praUntestedMiddleware())
        ->post(route('satusehat.branches.pilot.rehearse', $branch->id))
        ->assertRedirect()
        ->assertSessionHas('status', fn (string $status) => str_contains($status, '(dry-run)'));

    $this->actingAs($admin)
        ->withoutMiddleware(praUntestedMiddleware())
        ->post(route('satusehat.branches.pilot.rehearse', $branch->id), ['dry_run' => '1'])
        ->assertRedirect();

    expect(praSyntheticCounts())->toBe($before);
    Http::assertNothingSent();
});

it('refuses dry_run=0 on the web route in production with 403 and writes nothing, Super Admin included', function () {
    $branch = praRmeBranch();
    $admin = superAdmin();
    praAsProduction();
    $before = praSyntheticCounts();

    $this->actingAs($admin)
        ->withoutMiddleware(praUntestedMiddleware())
        ->post(route('satusehat.branches.pilot.rehearse', $branch->id), ['dry_run' => '0'])
        ->assertForbidden();

    expect(praSyntheticCounts())->toBe($before);
    Http::assertNothingSent();
});

it('keeps the web route closed to a Supervisor RME holding the rehearsal permission (FIX-08 Super Admin gate)', function () {
    $branch = praRmeBranch();
    $supervisor = userInRole('Supervisor RME');
    expect($supervisor->can('run_satusehat_pilot_rehearsal'))->toBeTrue();
    praAsProduction();
    $before = praSyntheticCounts();

    $this->actingAs($supervisor)
        ->withoutMiddleware(praUntestedMiddleware())
        ->post(route('satusehat.branches.pilot.rehearse', $branch->id), ['dry_run' => '0'])
        ->assertForbidden();

    expect(praSyntheticCounts())->toBe($before);
});

it('renders the production rehearsal button as a dry run and the testing one as persisted', function () {
    $branch = praRmeBranch();
    $admin = superAdmin();

    $this->actingAs($admin)
        ->withoutMiddleware(EnsureRmeOnlineContext::class)
        ->get(route('satusehat.branches.show', $branch->id))
        ->assertOk()
        ->assertSee('name="dry_run" value="0"', false)
        ->assertDontSee('Jalankan Rehearsal (Sintetis, dry-run)');

    praAsProduction();

    $this->actingAs($admin)
        ->withoutMiddleware(EnsureRmeOnlineContext::class)
        ->get(route('satusehat.branches.show', $branch->id))
        ->assertOk()
        ->assertSee('name="dry_run" value="1"', false)
        ->assertSee('Jalankan Rehearsal (Sintetis, dry-run)')
        ->assertDontSee('name="dry_run" value="0"', false);
});

it('refuses every persisting console path in production with a clear message and writes nothing', function () {
    $branch = praRmeBranch();
    $actor = User::factory()->create();
    $wave = app(SatusehatRolloutWaveService::class)->createWave(['name' => 'PR-A CLI wave'], $actor);
    app(SatusehatRolloutWaveService::class)->enrollBranch($wave, $branch, $actor);
    praAsProduction();
    $before = praSyntheticCounts();

    $this->artisan('satusehat:synthetic-pilot', ['action' => 'seed', '--confirm' => true])
        ->expectsOutputToContain('hanya diizinkan di lingkungan local/testing')->assertExitCode(1);
    $this->artisan('satusehat:synthetic-pilot', ['action' => 'reset', '--confirm' => true])
        ->expectsOutputToContain('hanya diizinkan di lingkungan local/testing')->assertExitCode(1);
    $this->artisan('satusehat:pilot-rehearse', ['--branch' => $branch->id, '--confirm' => true])
        ->expectsOutputToContain('hanya diizinkan di lingkungan local/testing')->assertExitCode(1);
    $this->artisan('satusehat:multi-branch-rehearse', ['--wave' => $wave->id, '--confirm' => true])
        ->expectsOutputToContain('hanya diizinkan di lingkungan local/testing')->assertExitCode(1);
    $this->artisan('satusehat:rehearse', ['--synthetic' => true, '--prepare-batch' => true, '--confirm' => true])
        ->expectsOutputToContain('hanya diizinkan di lingkungan local/testing')->assertExitCode(1);

    expect(praSyntheticCounts())->toBe($before);
    Http::assertNothingSent();
});

it('keeps the read-only rehearsal working in production and persists nothing, even over an existing synthetic pack', function () {
    // A pack that already exists (e.g. seeded before this correction): built in
    // testing, then the environment becomes production.
    app(SatusehatSyntheticPilotService::class)->seed(superAdmin());
    $branch = praRmeBranch();
    praAsProduction();
    $before = praSyntheticCounts();

    $result = app(SatusehatRehearsalService::class)->rehearse(null, false, true);
    $stages = collect($result['stages'])->keyBy('stage');

    expect($stages->get('synthetic_data')['status'])->toBe('pass')
        ->and($stages->get('candidate_generation')['status'])->toBe('pass')
        ->and($stages->get('persistence')['status'])->toBe('skipped')
        ->and($result)->toHaveKeys(['final_state', 'internal_pipeline_clean']);

    $pilot = app(SatusehatPilotRehearsalService::class)->run($branch, superAdmin(), true);
    expect($pilot['dry_run'])->toBeTrue()->and($pilot)->not->toHaveKey('run_id');

    $this->artisan('satusehat:rehearse', ['--synthetic' => true])->assertExitCode(0);
    $this->artisan('satusehat:pilot-rehearse', ['--branch' => $branch->id])->assertSuccessful();

    // superAdmin() above added users; nothing else changed.
    expect(praSyntheticCounts())->toBe($before);
    Http::assertNothingSent();
});

it('keeps local and testing synthetic fixtures usable: seed, persisted run and persisted web rehearsal', function () {
    $branch = praRmeBranch();
    $admin = superAdmin();

    $seed = app(SatusehatSyntheticPilotService::class)->seed($admin);
    expect(DB::table('trx_clinic_visits')->where('id', $seed['clinic_visit_id'])->exists())->toBeTrue();

    $run = app(SatusehatPilotRehearsalService::class)->run($branch, $admin, false);
    expect($run)->toHaveKey('run_id');

    $this->actingAs($admin)
        ->withoutMiddleware(praUntestedMiddleware())
        ->post(route('satusehat.branches.pilot.rehearse', $branch->id), ['dry_run' => '0'])
        ->assertRedirect()
        ->assertSessionHas('status', fn (string $status) => str_contains($status, 'tercatat'));

    expect(DB::table('trx_satusehat_pilot_rehearsal_runs')->where('branch_id', $branch->id)->count())->toBe(2);
    Http::assertNothingSent();
});

it('keeps the wave dry run write-free in production on the web route and the console, audit row included (review finding 1)', function () {
    // An existing synthetic pack, so each branch's rehearsal reaches its writes
    // (rolled back) and the wave-level audit row would otherwise be committed.
    app(SatusehatSyntheticPilotService::class)->seed(superAdmin());
    $branch = praRmeBranch();
    $actor = User::factory()->create();
    $wave = app(SatusehatRolloutWaveService::class)->createWave(['name' => 'PR-A dry wave'], $actor);
    app(SatusehatRolloutWaveService::class)->enrollBranch($wave, $branch, $actor);
    $admin = superAdmin();
    praAsProduction();
    $before = praSyntheticCounts();

    $this->actingAs($admin)
        ->withoutMiddleware(praUntestedMiddleware())
        ->post(route('satusehat.waves.rehearse', $wave->id))
        ->assertRedirect();

    $this->artisan('satusehat:multi-branch-rehearse', ['--wave' => $wave->id])
        ->expectsOutputToContain('external_submitted=NO');

    $result = app(SatusehatMultiBranchRehearsalService::class)->run($wave, $admin, true);
    // The branch rehearsal really ran (its writes were rolled back), it did not
    // fail early: no `error` key (final review LOW-2).
    expect($result['dry_run'])->toBeTrue()
        ->and($result['branch_results'])->toHaveCount(1)
        ->and($result['branch_results'][0])->not->toHaveKey('error')
        ->and($result['branch_results'][0]['final_stage'])->not->toBe('MISSING_SYNTHETIC_PACK')
        ->and(praSyntheticCounts())->toBe($before);
    Http::assertNothingSent();
});

it('refuses a console `--env=local` override on a production configuration (final review MEDIUM-1)', function () {
    $branch = praRmeBranch();
    $actor = User::factory()->create();
    $wave = app(SatusehatRolloutWaveService::class)->createWave(['name' => 'PR-A env wave'], $actor);
    app(SatusehatRolloutWaveService::class)->enrollBranch($wave, $branch, $actor);

    // What `php artisan … --env=local` does on the host: the runtime environment
    // says local, the loaded configuration (and database) is production's.
    app()['env'] = 'local';
    config(['app.env' => 'production']);
    $before = praSyntheticCounts();

    expect(app(SyntheticRehearsalEnvironmentGuard::class)->writesAllowed())->toBeFalse()
        ->and(fn () => app(SatusehatSyntheticPilotService::class)->seed(superAdmin()))
        ->toThrow(SyntheticRehearsalWriteRefusedException::class);

    $this->artisan('satusehat:synthetic-pilot', ['action' => 'seed', '--confirm' => true])
        ->expectsOutputToContain('hanya diizinkan di lingkungan local/testing')->assertExitCode(1);
    $this->artisan('satusehat:pilot-rehearse', ['--branch' => $branch->id, '--confirm' => true])
        ->expectsOutputToContain('hanya diizinkan di lingkungan local/testing')->assertExitCode(1);
    $this->artisan('satusehat:multi-branch-rehearse', ['--wave' => $wave->id, '--confirm' => true])
        ->expectsOutputToContain('hanya diizinkan di lingkungan local/testing')->assertExitCode(1);
    $this->artisan('satusehat:rehearse', ['--synthetic' => true, '--prepare-batch' => true, '--confirm' => true])
        ->expectsOutputToContain('hanya diizinkan di lingkungan local/testing')->assertExitCode(1);

    config(['app.env' => 'testing']);
    expect(praSyntheticCounts())->toBe($before);
});
