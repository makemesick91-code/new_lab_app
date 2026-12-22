<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Tests\Support\Database\A20RoleArrangement;

/**
 * RefreshDatabase for Feature tests. When R6_A20_REQUIRED=1, migrate:fresh
 * runs as the migration login acting as the owner, then the privilege apply;
 * otherwise this is Laravel's RefreshDatabase unchanged.
 */
trait A20RefreshDatabase
{
    use RefreshDatabase {
        migrateDatabases as laravelMigrateDatabases;
        beforeRefreshingDatabase as laravelBeforeRefreshingDatabase;
        afterRefreshingDatabase as laravelAfterRefreshingDatabase;
    }

    protected function beforeRefreshingDatabase(): void
    {
        $this->laravelBeforeRefreshingDatabase();
        A20RoleArrangement::configureConnections();
        // Identity must be active before RefreshDatabase opens the test
        // transaction: SET LOCAL ROLE is a no-op outside a transaction, and
        // purging the connection after beginDatabaseTransaction drops it.
        if (A20RoleArrangement::required() && RefreshDatabaseState::$migrated) {
            A20RoleArrangement::activateSuiteIdentity();
        }
    }

    protected function migrateDatabases(): void
    {
        if (! A20RoleArrangement::required()) {
            $this->laravelMigrateDatabases();

            return;
        }

        A20RoleArrangement::migrateFreshAsOwner();
        A20RoleArrangement::activateSuiteIdentity();
        A20RoleArrangement::logIdentities('after-migrate');
    }

    protected function afterRefreshingDatabase(): void
    {
        $this->laravelAfterRefreshingDatabase();
    }
}
