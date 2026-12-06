<?php

use App\Support\Database\RuntimePrivilegeClass;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| RME-PREVISIT-CONSENT-GATE-1 PR-B (68jm OD-PVC-13, 68jn C, 68jo AM-1): the
| Owner-controlled database enforcement switches.
|
| One row per switch key. State:
| - INACTIVE   never activated. An ABSENT row means INACTIVE.
| - ACTIVE     the database enforces the gate.
| - SUSPENDED  the Owner stop state (AM-1): for `previsit_consent_gate` every new
|              clinical visit insert is refused, with or without a consent.
|
| This migration inserts NO row: the gate starts INACTIVE. The row is written
| only by the owner-run command (PR-C), over the owner connection, dry run
| first. The guard trigger (2026_12_06_100004) refuses DELETE, TRUNCATE, a key
| change and any return to INACTIVE once a switch has left it (AM-1: "returning
| to INACTIVE is not offered").
|
| Runtime class (rule 245 #6): READ_ONLY_RUNTIME. Before R6-D the runtime still
| owns the table and could write it; the guard is then a bug guard only.
*/
return new #[RuntimePrivilegeClass('sys_enforcement_switches', RuntimePrivilegeClass::READ_ONLY_RUNTIME)] class extends Migration
{
    public function up(): void
    {
        Schema::create('sys_enforcement_switches', function (Blueprint $table) {
            $table->id();
            $table->string('key', 64)->unique();
            $table->string('state', 16);
            $table->timestamp('changed_at');
            $table->foreignId('changed_by')->nullable()->constrained('users')->restrictOnUpdate()->restrictOnDelete();
            $table->text('reason');
            $table->string('activation_ref', 191)->nullable();
            $table->timestamps();
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                ALTER TABLE sys_enforcement_switches
                    ADD CONSTRAINT sys_enforcement_switches_state_check CHECK (state IN ('INACTIVE', 'ACTIVE', 'SUSPENDED')),
                    ADD CONSTRAINT sys_enforcement_switches_reason_check CHECK (btrim(reason) <> '')
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_enforcement_switches');
    }
};
