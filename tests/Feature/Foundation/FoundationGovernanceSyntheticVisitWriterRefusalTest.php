<?php

/*
 * RME-PREVISIT-CONSENT-GATE-1 PR-A (68jm §2.2–2.3, 68jn D; owner approval 68jo) —
 * the two developer data writers that create clinical visits outside
 * ClinicVisitService refuse every environment they are not meant for, BEFORE
 * they write anything:
 *  - RmeSmokeTestSeeder (in_progress + cashier_pending visits, a medical record,
 *    an odontogram and four accounts with a shared, published password):
 *    local/testing only;
 *  - stress:seed-rme-history (raw visit inserts): local/stress/testing only
 *    (unchanged; regression coverage added).
 * The seeder is never run against a production database to prove this: the
 * environment is switched inside the test process, as StressSeedRmeHistoryCommandTest does.
 * Selected in CI by the `FoundationGovernance` token (both critical variants).
 */

use Database\Seeders\RmeSmokeTestSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    seedAccessControl();
});

afterEach(function () {
    app()['env'] = 'testing';
});

/** Row counts of every table the smoke seeder or the stress seed writes. */
function fgSyntheticWriterCounts(): array
{
    $tables = [
        'users', 'mst_branches', 'mst_clinics', 'mst_clinic_rooms', 'mst_doctors', 'mst_patients',
        'trx_clinic_visits', 'trx_medical_records', 'trx_odontograms', 'trx_rme_invoices', 'trx_rme_payments',
        'model_has_roles',
    ];

    $counts = [];
    foreach ($tables as $table) {
        $counts[$table] = DB::table($table)->count();
    }

    return $counts;
}

it('refuses the smoke-test seeder outside local and testing before any write', function () {
    foreach (['production', 'pilot', 'staging', 'stress', 'unknown-env'] as $env) {
        $before = fgSyntheticWriterCounts();
        app()['env'] = $env;

        expect(fn () => app(RmeSmokeTestSeeder::class)->run())
            ->toThrow(RuntimeException::class, 'hanya boleh dijalankan di lingkungan local/testing');

        app()['env'] = 'testing';
        expect(fgSyntheticWriterCounts())->toBe($before, $env)
            ->and(DB::table('trx_clinic_visits')->whereIn('visit_number', [
                RmeSmokeTestSeeder::VISIT_NUMBER, RmeSmokeTestSeeder::VISIT_NUMBER_CASHIER,
            ])->exists())->toBeFalse($env)
            ->and(DB::table('users')->where('email', RmeSmokeTestSeeder::DOCTOR_USER_EMAIL)->exists())->toBeFalse($env);
    }
});

it('refuses the smoke-test seeder through db:seed in production', function () {
    $before = fgSyntheticWriterCounts();
    app()['env'] = 'production';

    // The seeder throws; artisan reports it as a failure (the test kernel rethrows it).
    expect(fn () => $this->artisan('db:seed', ['--class' => RmeSmokeTestSeeder::class, '--force' => true])->run())
        ->toThrow(RuntimeException::class, 'hanya boleh dijalankan di lingkungan local/testing');

    app()['env'] = 'testing';
    expect(fgSyntheticWriterCounts())->toBe($before);
});

it('no longer claims the smoke-test seeder is safe on a VPS or pilot database', function () {
    $source = (string) file_get_contents(base_path('database/seeders/RmeSmokeTestSeeder.php'));

    expect($source)->not->toContain('Safe to run on local and VPS/pilot')
        ->and($source)->toContain('LOCAL and TESTING databases only')
        ->and($source)->not->toContain('Carbon::today()');
});

it('keeps the smoke-test seeder usable in testing', function () {
    app(RmeSmokeTestSeeder::class)->run();

    expect(DB::table('trx_clinic_visits')->where('visit_number', RmeSmokeTestSeeder::VISIT_NUMBER)->exists())->toBeTrue();
});

it('keeps stress:seed-rme-history refused outside local, stress and testing before any write', function () {
    foreach (['production', 'pilot', 'staging', 'unknown-env'] as $env) {
        $before = fgSyntheticWriterCounts();
        app()['env'] = $env;

        $this->artisan('stress:seed-rme-history', ['--target' => 3, '--chunk-size' => 2])
            ->expectsOutputToContain('only runs in local, stress, or testing')
            ->assertExitCode(1);

        $this->artisan('stress:seed-rme-history', ['--target' => 3, '--dry-run' => true])
            ->expectsOutputToContain('only runs in local, stress, or testing')
            ->assertExitCode(1);

        app()['env'] = 'testing';
        expect(fgSyntheticWriterCounts())->toBe($before, $env);
    }
});

it('refuses a console `--env` override on a production configuration for both writers (final review MEDIUM-1)', function () {
    $before = fgSyntheticWriterCounts();

    // `--env=local` / `--env=stress` on the host: runtime environment allowed,
    // loaded configuration (and database) production.
    config(['app.env' => 'production']);

    app()['env'] = 'local';
    expect(fn () => app(RmeSmokeTestSeeder::class)->run())
        ->toThrow(RuntimeException::class, 'hanya boleh dijalankan di lingkungan local/testing');

    foreach (['local', 'stress'] as $env) {
        app()['env'] = $env;
        $this->artisan('stress:seed-rme-history', ['--target' => 3, '--chunk-size' => 2])
            ->expectsOutputToContain('only runs in local, stress, or testing')
            ->assertExitCode(1);
    }

    app()['env'] = 'testing';
    config(['app.env' => 'testing']);
    expect(fgSyntheticWriterCounts())->toBe($before);
});
