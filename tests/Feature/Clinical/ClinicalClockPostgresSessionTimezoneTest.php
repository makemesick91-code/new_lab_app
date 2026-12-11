<?php

use App\Support\Clinical\ClinicalClock;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| FIX-PG-SESSION-TIMEZONE-1 — the database session speaks the app's zone
|--------------------------------------------------------------------------
|
| The application writes naive UTC wall-clock strings ('Y-m-d H:i:s', app
| timezone UTC). PostgreSQL interprets a naive string bound to a
| `timestamptz` column in the SESSION time zone. Before this fix the app
| never set that zone, so a server or role whose default was Asia/Makassar
| stored 02:08 UTC as 02:08+08 — eight hours early (pack 68gx, A18).
|
| Every PostgreSQL connection now issues `SET TIME ZONE 'UTC'` on connect,
| which is a per-session setting: no ALTER DATABASE, no historical row
| rewritten. Clinical dates stay ClinicalClock's job (Asia/Makassar).
|
| The PostgreSQL cases emulate a non-UTC server default with libpq's PGTZ
| (identical to the `timezone` startup parameter) and skip on other
| drivers. Time is frozen; nothing depends on the wall clock.
*/

function pgTzWithServerDefault(string $zone, callable $body): mixed
{
    // A separate connection cloned from the real `pgsql` config, so the
    // RefreshDatabase transaction on the default connection is untouched.
    $probe = 'pgsql_tz_probe';
    config()->set("database.connections.{$probe}", config('database.connections.pgsql'));

    $previous = getenv('PGTZ');
    putenv('PGTZ='.$zone);

    try {
        DB::purge($probe);

        return $body(DB::connection($probe));
    } finally {
        $previous === false ? putenv('PGTZ') : putenv('PGTZ='.$previous);
        DB::purge($probe);
        config()->set("database.connections.{$probe}", null);
    }
}

afterEach(fn () => Carbon::setTestNow());

it('pins every PostgreSQL connection to the application time zone', function () {
    expect(config('app.timezone'))->toBe('UTC');

    $pgsql = collect(config('database.connections'))
        ->filter(fn (array $c) => ($c['driver'] ?? null) === 'pgsql');

    expect($pgsql)->not->toBeEmpty()->toHaveKeys(['pgsql', 'pgsql_migrate', 'pgsql_read']);

    foreach ($pgsql as $name => $connection) {
        expect($connection['timezone'] ?? null)
            ->toBe(config('app.timezone'), "connection [{$name}] must set the session time zone");
    }
});

it('never sets the session time zone to the clinical zone', function () {
    // The clinical calendar is converted in PHP by ClinicalClock; putting
    // Asia/Makassar on the session would re-create the defect in reverse.
    foreach (config('database.connections') as $connection) {
        if (($connection['driver'] ?? null) === 'pgsql') {
            expect($connection['timezone'] ?? null)->not->toBe(app(ClinicalClock::class)->timezone());
        }
    }
});

it('overrides a non-UTC server default on connect', function () {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('PostgreSQL-only: session time zone semantics.');
    }

    $zone = pgTzWithServerDefault('Asia/Makassar', fn ($db) => $db->selectOne('show timezone')->TimeZone);

    expect($zone)->toBe('UTC');
});

it('stores and reads a timestamptz instant exactly across the WITA midnight boundary', function () {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('PostgreSQL-only: timestamptz interpretation.');
    }

    // 2026-12-04 16:30 UTC == 2026-12-05 00:30 WITA: the UTC date and the
    // clinical date differ, which is exactly the window the defect hit.
    Carbon::setTestNow(Carbon::parse('2026-12-04 16:30:00', 'UTC'));

    [$utcEpoch, $utcDate, $readBack] = pgTzWithServerDefault('Asia/Makassar', function ($db) {
        $db->statement('create temporary table tz_probe (id int primary key, decided_at timestamptz not null)');
        $db->table('tz_probe')->insert(['id' => 1, 'decided_at' => now()]);

        $row = $db->selectOne(
            "select extract(epoch from decided_at)::bigint as epoch, (decided_at at time zone 'UTC')::date as utc_date, decided_at from tz_probe where id = 1"
        );

        return [(int) $row->epoch, $row->utc_date, Carbon::parse($row->decided_at)];
    });

    expect($utcEpoch)->toBe(now()->getTimestamp())
        ->and($utcDate)->toBe('2026-12-04')
        ->and($readBack->getTimestamp())->toBe(now()->getTimestamp())
        ->and(app(ClinicalClock::class)->toClinicalDateString($readBack))->toBe('2026-12-05');
});

it('keeps an app-bound UTC window aligned with the stored instant', function () {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('PostgreSQL-only: timestamptz comparison.');
    }

    Carbon::setTestNow(Carbon::parse('2026-12-04 16:30:00', 'UTC'));

    $count = pgTzWithServerDefault('Asia/Makassar', function ($db) {
        $db->statement('create temporary table tz_probe (id int primary key, settled_at timestamptz not null)');
        // An absolute instant carrying its own offset is stored correctly
        // whatever the session zone: 18:00 WITA on 5 December, late in the
        // clinical day, which an 8-hour-shifted window would miss.
        $db->statement("insert into tz_probe (id, settled_at) values (1, '2026-12-05 10:00:00+00')");

        // Clinical day 2026-12-05 WITA expressed as a UTC half-open range,
        // exactly as the oversight repositories bind it.
        return $db->table('tz_probe')
            ->where('settled_at', '>=', '2026-12-04 16:00:00')
            ->where('settled_at', '<', '2026-12-05 16:00:00')
            ->count();
    });

    expect($count)->toBe(1);
});
