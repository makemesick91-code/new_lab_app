<?php

use App\Support\Database\RuntimePrivilegeClass;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| ODAS-SUNU-PILOT-SIMPLIFICATION-15 Amendment 03: branch-scoped Owner switches
| for the pre-visit General Consent gate.
|
| One row per (switch key, branch). An ABSENT row means INACTIVE (safe default).
| The global sys_enforcement_switches row stays the estate-wide control:
| - global INACTIVE + no branch row: that branch keeps pre-activation behaviour
| - global ACTIVE: every RME branch is enforced (legacy four-branch activation)
| - global SUSPENDED: every branch is stopped
| - branch ACTIVE / SUSPENDED: that branch only
|
| This migration inserts NO row. SPN4 is not activated. MAIN is never given a
| row by this migration. Runtime class: READ_ONLY_RUNTIME (rule 245 #6).
*/
return new #[RuntimePrivilegeClass('sys_enforcement_switch_branches', RuntimePrivilegeClass::READ_ONLY_RUNTIME)] class extends Migration
{
    public function up(): void
    {
        Schema::create('sys_enforcement_switch_branches', function (Blueprint $table) {
            $table->id();
            $table->string('switch_key', 64);
            $table->foreignId('branch_id')->constrained('mst_branches')->restrictOnUpdate()->restrictOnDelete();
            $table->string('state', 16);
            $table->timestamp('changed_at');
            $table->foreignId('changed_by')->nullable()->constrained('users')->restrictOnUpdate()->restrictOnDelete();
            $table->text('reason');
            $table->string('activation_ref', 191)->nullable();
            $table->timestamps();
            $table->unique(['switch_key', 'branch_id']);
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                ALTER TABLE sys_enforcement_switch_branches
                    ADD CONSTRAINT sys_enforcement_switch_branches_state_check CHECK (state IN ('INACTIVE', 'ACTIVE', 'SUSPENDED')),
                    ADD CONSTRAINT sys_enforcement_switch_branches_reason_check CHECK (btrim(reason) <> '')
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_enforcement_switch_branches');
    }
};
