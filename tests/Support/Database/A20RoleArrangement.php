<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * OD-R6-2 v20 §4.2 item 7 — the A20 arrangement of the PostgreSQL 16
 * role-separation CI job.
 *
 * Active only when R6_A20_REQUIRED=1 (the A20 CI step). Ordinary Feature tests
 * are unchanged. migrate:fresh always runs on pgsql_migrate as the migration
 * login acting as the owner role, never as the runtime; then
 * foundation:db-privilege-apply --apply. Layer 1 keeps the owner identity;
 * REM-1 suites switch the default connection to the runtime afterwards.
 */
final class A20RoleArrangement
{
    public const OWNER_SIDE = 'pgsql_a20_owner';

    public const SUPERUSER_SIDE = 'pgsql_a20_superuser';

    /** @var list<array{0: string, 1: int}> */
    private static array $committedOrphans = [];

    public static function required(): bool
    {
        return getenv('R6_A20_REQUIRED') === '1';
    }

    public static function layer(): string
    {
        $layer = (string) getenv('R6_A20_LAYER');

        if (! self::required()) {
            return $layer === 'runtime' ? 'runtime' : 'owner';
        }

        if ($layer !== 'owner' && $layer !== 'runtime') {
            throw new RuntimeException('A20: R6_A20_LAYER must be owner or runtime when R6_A20_REQUIRED=1.');
        }

        return $layer;
    }

    public static function superuserSideConfigured(): bool
    {
        return self::required()
            && getenv('R6_A20_SOCKET_DIR') !== false
            && getenv('R6_A20_SOCKET_DIR') !== ''
            && getenv('R6_A20_SUPERUSER') !== false
            && getenv('R6_A20_SUPERUSER') !== '';
    }

    public static function configureConnections(): void
    {
        if (! self::required()) {
            return;
        }

        $socket = self::env('R6_A20_SOCKET_DIR');
        $port = self::env('R6_A20_PORT');
        $database = self::env('R6_A20_DATABASE');
        $migrator = self::env('R6_A20_MIGRATOR');
        $owner = self::env('R6_A20_OWNER');
        $runtime = self::env('R6_A20_RUNTIME');
        $runtimePassword = (string) getenv('R6_A20_RUNTIME_PASSWORD');
        $superuser = self::env('R6_A20_SUPERUSER');

        $base = [
            'driver' => 'pgsql',
            'host' => $socket,
            'port' => $port,
            'database' => $database,
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'timezone' => 'UTC',
            'search_path' => 'public',
            'sslmode' => 'disable',
        ];

        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql' => $base + [
                'username' => $migrator,
                'password' => '',
                'server_options' => ['role' => $owner],
            ],
            'database.connections.'.self::OWNER_SIDE => $base + [
                'username' => $migrator,
                'password' => '',
                'server_options' => ['role' => $owner],
            ],
            'database.connections.'.self::SUPERUSER_SIDE => $base + [
                'username' => $superuser,
                'password' => '',
            ],
            'database.connections.pgsql_migrate' => $base + [
                'username' => $migrator,
                'password' => '',
                'server_options' => ['role' => $owner],
            ],
            'database.connections.pgsql_a20_runtime' => $base + [
                'username' => $runtime,
                'password' => $runtimePassword,
            ],
            'runtime_privilege_classes.roles.runtime' => $runtime,
            'runtime_privilege_classes.roles.owner' => $owner,
        ]);

        foreach (['pgsql', self::OWNER_SIDE, self::SUPERUSER_SIDE, 'pgsql_migrate', 'pgsql_a20_runtime'] as $name) {
            DB::purge($name);
        }
    }

    public static function migrateFreshAsOwner(): void
    {
        self::configureConnections();
        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        DB::setDefaultConnection('pgsql');

        $exit = Artisan::call('migrate:fresh', [
            '--database' => 'pgsql_migrate',
            '--force' => true,
        ]);
        if ($exit !== 0) {
            throw new RuntimeException('A20: migrate:fresh as the migration login acting as the owner failed: '.Artisan::output());
        }

        self::ensureStatStatements();
        self::pinGuardSearchPath();

        $apply = Artisan::call('foundation:db-privilege-apply', ['--apply' => true]);
        if ($apply !== 0) {
            throw new RuntimeException('A20: foundation:db-privilege-apply --apply failed: '.Artisan::output());
        }

    }

    public static function activateSuiteIdentity(): void
    {
        if (self::layer() === 'runtime') {
            config(['database.default' => 'pgsql_a20_runtime']);
            DB::purge('pgsql_a20_runtime');
            DB::setDefaultConnection('pgsql_a20_runtime');
        } else {
            config(['database.default' => 'pgsql']);
            DB::purge('pgsql');
            DB::setDefaultConnection('pgsql');
        }

        self::assertExpectedIdentity();
    }

    public static function assertExpectedIdentity(): void
    {
        if (! self::required()) {
            return;
        }

        $row = DB::selectOne('SELECT current_user::text AS current_user, session_user::text AS session_user');
        $current = (string) ($row->current_user ?? '');
        $session = (string) ($row->session_user ?? '');
        $layer = self::layer();

        if ($layer === 'runtime') {
            if ($current !== 'r6t_runtime' || $session !== 'r6t_runtime') {
                throw new RuntimeException("A20: REM-1 suite identity must be r6t_runtime r6t_runtime, got {$current} {$session}.");
            }

            return;
        }

        if ($current !== 'r6t_owner' || $session !== 'r6t_migrator') {
            throw new RuntimeException("A20: layer-1 suite identity must be r6t_owner r6t_migrator, got {$current} {$session}.");
        }
    }

    public static function logIdentities(string $when): void
    {
        if (! self::required()) {
            return;
        }

        self::assertExpectedIdentity();
        $row = DB::selectOne('SELECT current_user::text AS current_user, session_user::text AS session_user');
        fwrite(STDOUT, sprintf(
            "a20_identity when=%s layer=%s current_user=%s session_user=%s\n",
            $when,
            self::layer(),
            $row->current_user ?? '?',
            $row->session_user ?? '?',
        ));

        foreach ([self::OWNER_SIDE, self::SUPERUSER_SIDE] as $side) {
            $sideRow = DB::connection($side)->selectOne('SELECT current_user::text AS current_user, session_user::text AS session_user');
            fwrite(STDOUT, sprintf(
                "a20_side_connection name=%s current_user=%s session_user=%s\n",
                $side,
                $sideRow->current_user ?? '?',
                $sideRow->session_user ?? '?',
            ));
        }
    }

    public static function rememberCommittedOrphan(string $table, int $id): void
    {
        self::$committedOrphans[] = [$table, $id];
    }

    public static function cleanupCommittedFixtures(): void
    {
        if (! self::superuserSideConfigured()) {
            return;
        }

        $side = DB::connection(self::SUPERUSER_SIDE);
        foreach (self::$committedOrphans as [$table, $id]) {
            $side->statement('SET session_replication_role = replica');
            $side->table($table)->where('id', $id)->delete();
            $side->statement('SET session_replication_role = origin');
        }
        self::$committedOrphans = [];
    }

    public static function assertNoLeftoverProbeRoles(): void
    {
        if (! self::superuserSideConfigured()) {
            return;
        }

        $leftover = DB::connection(self::SUPERUSER_SIDE)->select(
            "SELECT rolname FROM pg_catalog.pg_roles WHERE rolname LIKE 'r6a20_probe_%'",
        );
        if ($leftover !== []) {
            $names = implode(',', array_map(fn (object $row): string => (string) $row->rolname, $leftover));
            throw new RuntimeException('A20: a probe role was left behind: '.$names);
        }
    }

    private static function ensureStatStatements(): void
    {
        $side = DB::connection(self::SUPERUSER_SIDE);
        $side->statement('CREATE EXTENSION IF NOT EXISTS pg_stat_statements SCHEMA public');
    }

    private static function pinGuardSearchPath(): void
    {
        $owner = DB::connection('pgsql_migrate');
        $functions = $owner->select(
            "SELECT DISTINCT p.oid::regprocedure AS fn
             FROM pg_trigger t
             JOIN pg_class c ON c.oid = t.tgrelid
             JOIN pg_namespace n ON n.oid = c.relnamespace
             JOIN pg_proc p ON p.oid = t.tgfoid
             WHERE n.nspname = 'public' AND NOT t.tgisinternal",
        );
        foreach ($functions as $function) {
            $owner->statement('ALTER FUNCTION '.$function->fn.' SET search_path = pg_catalog, pg_temp');
        }
    }

    private static function env(string $key): string
    {
        $value = getenv($key);
        if ($value === false || $value === '') {
            throw new RuntimeException("A20: {$key} is required when R6_A20_REQUIRED=1.");
        }

        return $value;
    }
}
