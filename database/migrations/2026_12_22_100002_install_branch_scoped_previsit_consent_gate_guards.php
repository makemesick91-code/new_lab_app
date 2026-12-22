<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| ODAS-SUNU-PILOT-SIMPLIFICATION-15 Amendment 03: the visit insert guard reads
| BOTH the global switch and the visit branch's own switch row.
|
| Effective database rule for NEW.branch_id:
| - unknown state on either row: fail closed, DMG01
| - global SUSPENDED or branch SUSPENDED: refuse every insert, DMG01
| - global ACTIVE or branch ACTIVE: require a valid linked consent, DMG02
| - otherwise (global INACTIVE/absent and branch INACTIVE/absent): allow
|
| A branch row never returns to INACTIVE, is never deleted, and never changes
| switch_key or branch_id (DMG06, AM-1). Rollback of a defective branch gate is
| SUSPENDED, never INACTIVE.
|
| down() restores the previous global-only insert guard from 2026_12_06_100004
| and drops the branch-row guard. Consent evidence tables are not touched.
*/
return new class extends Migration
{
    private const LOCK_TIMEOUT = '5s';

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("SET LOCAL lock_timeout = '".self::LOCK_TIMEOUT."'");

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION dms_previsit_consent_insert_guard() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
                gate text;
                branch_gate text;
                consent_ok boolean;
            BEGIN
                EXECUTE format('SELECT state FROM %I.sys_enforcement_switches WHERE key = $1', TG_TABLE_SCHEMA)
                    INTO gate USING 'previsit_consent_gate';

                EXECUTE format(
                    'SELECT state FROM %I.sys_enforcement_switch_branches WHERE switch_key = $1 AND branch_id = $2',
                    TG_TABLE_SCHEMA
                ) INTO branch_gate USING 'previsit_consent_gate', NEW.branch_id;

                IF (gate IS NOT NULL AND gate NOT IN ('INACTIVE', 'ACTIVE', 'SUSPENDED'))
                    OR (branch_gate IS NOT NULL AND branch_gate NOT IN ('INACTIVE', 'ACTIVE', 'SUSPENDED')) THEN
                    RAISE EXCEPTION USING ERRCODE = 'DMG01',
                        MESSAGE = 'previsit consent gate unknown state: every new clinical visit is refused (fail closed)';
                END IF;

                IF gate = 'SUSPENDED' OR branch_gate = 'SUSPENDED' THEN
                    RAISE EXCEPTION USING ERRCODE = 'DMG01',
                        MESSAGE = format('previsit consent gate %s: every new clinical visit is refused (AM-1)', COALESCE(branch_gate, gate));
                END IF;

                IF gate IS DISTINCT FROM 'ACTIVE' AND branch_gate IS DISTINCT FROM 'ACTIVE' THEN
                    RETURN NEW;
                END IF;

                IF NEW.registration_consent_id IS NULL THEN
                    RAISE EXCEPTION USING ERRCODE = 'DMG02',
                        MESSAGE = 'previsit consent gate ACTIVE: a clinical visit requires registration_consent_id';
                END IF;

                EXECUTE format(
                    'SELECT true FROM %I.trx_rme_registration_consents c'
                    ' WHERE c.id = $1 AND c.patient_id = $2 AND c.branch_id = $3 AND c.voided_at IS NULL'
                    ' AND ((c.signed_at AT TIME ZONE ''UTC'') AT TIME ZONE ''Asia/Makassar'')::date = $4'
                    ' FOR SHARE',
                    TG_TABLE_SCHEMA
                ) INTO consent_ok USING NEW.registration_consent_id, NEW.patient_id, NEW.branch_id, NEW.visit_date;

                IF consent_ok IS NULL THEN
                    RAISE EXCEPTION USING ERRCODE = 'DMG02',
                        MESSAGE = format('previsit consent gate ACTIVE: registration consent %s is not an unvoided consent of this patient and branch signed on the visit date', NEW.registration_consent_id);
                END IF;

                RETURN NEW;
            END;
            $$
            SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION dms_enforcement_switch_branch_guard() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
                IF TG_OP <> 'UPDATE' THEN
                    RAISE EXCEPTION USING ERRCODE = 'DMG06',
                        MESSAGE = format('%s: %s refused; a branch switch row is never removed (AM-1)', TG_TABLE_NAME, TG_OP);
                END IF;

                IF NEW.id IS DISTINCT FROM OLD.id
                    OR NEW.switch_key IS DISTINCT FROM OLD.switch_key
                    OR NEW.branch_id IS DISTINCT FROM OLD.branch_id THEN
                    RAISE EXCEPTION USING ERRCODE = 'DMG06',
                        MESSAGE = format('%s row %s: a branch switch key and branch never change', TG_TABLE_NAME, OLD.id);
                END IF;

                IF NEW.state = 'INACTIVE' AND OLD.state <> 'INACTIVE' THEN
                    RAISE EXCEPTION USING ERRCODE = 'DMG06',
                        MESSAGE = format('%s %s branch %s: no return to INACTIVE once %s (AM-1)', TG_TABLE_NAME, OLD.switch_key, OLD.branch_id, OLD.state);
                END IF;

                RETURN NEW;
            END;
            $$
            SQL);

        DB::statement('CREATE OR REPLACE TRIGGER sys_enforcement_switch_branches_guard BEFORE UPDATE OR DELETE ON sys_enforcement_switch_branches FOR EACH ROW EXECUTE FUNCTION dms_enforcement_switch_branch_guard()');
        DB::statement('CREATE OR REPLACE TRIGGER sys_enforcement_switch_branches_guard_trunc BEFORE TRUNCATE ON sys_enforcement_switch_branches FOR EACH STATEMENT EXECUTE FUNCTION dms_enforcement_switch_branch_guard()');
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP TRIGGER IF EXISTS sys_enforcement_switch_branches_guard_trunc ON sys_enforcement_switch_branches');
        DB::statement('DROP TRIGGER IF EXISTS sys_enforcement_switch_branches_guard ON sys_enforcement_switch_branches');
        DB::statement('DROP FUNCTION IF EXISTS dms_enforcement_switch_branch_guard()');

        // Restore the global-only insert guard shipped by 2026_12_06_100004.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION dms_previsit_consent_insert_guard() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
                gate text;
                consent_ok boolean;
            BEGIN
                EXECUTE format('SELECT state FROM %I.sys_enforcement_switches WHERE key = $1', TG_TABLE_SCHEMA)
                    INTO gate USING 'previsit_consent_gate';

                IF gate IS NULL OR gate = 'INACTIVE' THEN
                    RETURN NEW;
                END IF;

                IF gate <> 'ACTIVE' THEN
                    RAISE EXCEPTION USING ERRCODE = 'DMG01',
                        MESSAGE = format('previsit consent gate %s: every new clinical visit is refused (AM-1)', gate);
                END IF;

                IF NEW.registration_consent_id IS NULL THEN
                    RAISE EXCEPTION USING ERRCODE = 'DMG02',
                        MESSAGE = 'previsit consent gate ACTIVE: a clinical visit requires registration_consent_id';
                END IF;

                EXECUTE format(
                    'SELECT true FROM %I.trx_rme_registration_consents c'
                    ' WHERE c.id = $1 AND c.patient_id = $2 AND c.branch_id = $3 AND c.voided_at IS NULL'
                    ' AND ((c.signed_at AT TIME ZONE ''UTC'') AT TIME ZONE ''Asia/Makassar'')::date = $4'
                    ' FOR SHARE',
                    TG_TABLE_SCHEMA
                ) INTO consent_ok USING NEW.registration_consent_id, NEW.patient_id, NEW.branch_id, NEW.visit_date;

                IF consent_ok IS NULL THEN
                    RAISE EXCEPTION USING ERRCODE = 'DMG02',
                        MESSAGE = format('previsit consent gate ACTIVE: registration consent %s is not an unvoided consent of this patient and branch signed on the visit date', NEW.registration_consent_id);
                END IF;

                RETURN NEW;
            END;
            $$
            SQL);
    }
};
