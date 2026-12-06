<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| RME-PREVISIT-CONSENT-GATE-1 PR-B (68jl §4.2, 68jm OD-PVC-1 P1 and OD-PVC-11):
| the General Consent a visit was registered under.
|
| - Nullable. Every existing visit keeps NULL ("registered before the gate");
|   nothing is backfilled, ever.
| - Foreign key RESTRICT on update and on delete: a consent that authorised a
|   visit can neither be re-keyed nor deleted.
| - Partial UNIQUE where NOT NULL: one consent is consumed by exactly one visit,
|   also under concurrency (policy P1).
| - The link is insert-only: the guard trigger (2026_12_06_100004) refuses any
|   change of it after insert.
|
| trx_clinic_visits stays FULL_DML for the runtime (config/runtime_privilege_classes.php).
| Additive (CG-09); no row is changed. PostgreSQL takes the table lock under a
| short lock_timeout, so a long-running transaction fails the migration instead
| of queueing every request behind it.
*/
return new class extends Migration
{
    private const LOCK_TIMEOUT = '5s';

    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '".self::LOCK_TIMEOUT."'");
        }

        Schema::table('trx_clinic_visits', function (Blueprint $table) {
            $table->foreignId('registration_consent_id')
                ->nullable()
                ->constrained('trx_rme_registration_consents')
                ->restrictOnUpdate()
                ->restrictOnDelete();
        });

        // Not CONCURRENTLY (not allowed inside the migration transaction): the build scans
        // trx_clinic_visits under a SHARE lock (writes wait for it); the column is all NULL
        // here, so the index itself starts empty.
        DB::statement('CREATE UNIQUE INDEX trx_clinic_visits_registration_consent_unique ON trx_clinic_visits (registration_consent_id) WHERE registration_consent_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS trx_clinic_visits_registration_consent_unique');

        Schema::table('trx_clinic_visits', function (Blueprint $table) {
            $table->dropConstrainedForeignId('registration_consent_id');
        });
    }
};
