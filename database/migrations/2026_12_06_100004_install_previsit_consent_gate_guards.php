<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| RME-PREVISIT-CONSENT-GATE-1 PR-B: the database layer of the pre-visit General
| Consent gate (68jm §2.4 layer 2, OD-PVC-9, OD-PVC-11, OD-PVC-13; 68jn B and C;
| 68jo AM-1).
|
| PostgreSQL only, like every trigger guard in this schema (rule 248 layer 1,
| 2026_11_23_100001). Each function pins search_path, names tables through the
| trigger's own schema and is not SECURITY DEFINER, so it runs with the rights of
| the writer. No row is changed; no switch row is inserted, so the gate is
| INACTIVE and the visit insert guard allows every insert exactly as before.
|
| 1. dms_previsit_consent_insert_guard, BEFORE INSERT ON trx_clinic_visits, reads
|    the switch row `previsit_consent_gate` of sys_enforcement_switches:
|    - absent or INACTIVE: allow;
|    - SUSPENDED (AM-1, Owner stop state): refuse EVERY insert, consent or not,
|      SQLSTATE DMG01;
|    - ACTIVE: require registration_consent_id naming a consent of the same
|      patient and branch, not voided, signed on the visit's clinical day
|      (Asia/Makassar), else SQLSTATE DMG02. The consent row is share-locked, so
|      a concurrent void waits for this insert and then re-decides.
|    Any other state (impossible under the CHECK) fails closed as DMG01.
| 2. dms_previsit_consent_link_guard on trx_clinic_visits:
|    - BEFORE UPDATE OF registration_consent_id: the link is insert-only,
|      SQLSTATE DMG03;
|    - BEFORE DELETE: a visit that consumed a consent is never hard-deleted, so
|      the consent can never be freed for a second visit (policy P1), SQLSTATE
|      DMG07. A visit without a link deletes as before; soft delete (deleted_at)
|      is an UPDATE and is not affected.
| 3. dms_registration_consent_guard on trx_rme_registration_consents: DELETE and
|    TRUNCATE refused; an UPDATE may change only
|    - the void columns, once, from all-NULL to all-set, never with patient_id;
|    - updated_at;
|    - patient_id, only when the transaction has set dms.patient_merge_case_id
|      (transaction-local) to a merge case that is `merging` with
|      source -> canonical = OLD -> NEW, or `reversal_required` with
|      canonical -> source = OLD -> NEW AND the row listed in that case's
|      moved_records manifest (tables.trx_rme_registration_consents), 68jn B.
|      `merging` exists only inside the merge transaction; `reversal_required`
|      is committed and can last, so the manifest bounds a reversal to exactly
|      the consents the merge moved: a consent signed for the canonical patient
|      after the merge is never re-pointed. In both directions a consumed
|      consent moves only to the patient its visit already belongs to (visits
|      are re-pointed first, in registry order). Patient merge sets the setting
|      in PatientMergeExecutionService and PatientMergeReversalService.
|    Evidence refusals are SQLSTATE DMG04, patient_id refusals DMG05. Every other
|    column, including one added later, is immutable.
| 4. dms_enforcement_switch_guard on sys_enforcement_switches: DELETE, TRUNCATE,
|    a key change and a return to INACTIVE once left are refused, SQLSTATE DMG06
|    (AM-1: deleting the row would read as INACTIVE and re-open consent-less
|    registration).
|
| Limit (rule 245 "Current state"): until R6-D the runtime owns these tables and
| can disable a trigger or set the merge setting itself; the layer guards against
| bugs and stray writers, not against a compromised runtime.
*/
return new class extends Migration
{
    private const LOCK_TIMEOUT = '5s';

    /** @var array<string, array{0: string, 1: string, 2: string}> trigger => [table, timing and events, function] */
    private const TRIGGERS = [
        'trx_clinic_visits_previsit_consent_insert_guard' => ['trx_clinic_visits', 'BEFORE INSERT', 'FOR EACH ROW EXECUTE FUNCTION dms_previsit_consent_insert_guard()'],
        'trx_clinic_visits_registration_consent_link_guard' => ['trx_clinic_visits', 'BEFORE UPDATE OF registration_consent_id', 'FOR EACH ROW EXECUTE FUNCTION dms_previsit_consent_link_guard()'],
        'trx_clinic_visits_registration_consent_delete_guard' => ['trx_clinic_visits', 'BEFORE DELETE', 'FOR EACH ROW EXECUTE FUNCTION dms_previsit_consent_link_guard()'],
        'trx_rme_registration_consents_guard' => ['trx_rme_registration_consents', 'BEFORE UPDATE OR DELETE', 'FOR EACH ROW EXECUTE FUNCTION dms_registration_consent_guard()'],
        'trx_rme_registration_consents_guard_trunc' => ['trx_rme_registration_consents', 'BEFORE TRUNCATE', 'FOR EACH STATEMENT EXECUTE FUNCTION dms_registration_consent_guard()'],
        'sys_enforcement_switches_guard' => ['sys_enforcement_switches', 'BEFORE UPDATE OR DELETE', 'FOR EACH ROW EXECUTE FUNCTION dms_enforcement_switch_guard()'],
        'sys_enforcement_switches_guard_trunc' => ['sys_enforcement_switches', 'BEFORE TRUNCATE', 'FOR EACH STATEMENT EXECUTE FUNCTION dms_enforcement_switch_guard()'],
    ];

    private const FUNCTIONS = [
        'dms_previsit_consent_insert_guard',
        'dms_previsit_consent_link_guard',
        'dms_registration_consent_guard',
        'dms_enforcement_switch_guard',
    ];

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

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION dms_previsit_consent_link_guard() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.registration_consent_id IS NOT NULL THEN
                        RAISE EXCEPTION USING ERRCODE = 'DMG07',
                            MESSAGE = format('%s row %s: a visit that consumed registration consent %s is never deleted (policy P1)', TG_TABLE_NAME, OLD.id, OLD.registration_consent_id);
                    END IF;

                    RETURN OLD;
                END IF;

                IF NEW.registration_consent_id IS DISTINCT FROM OLD.registration_consent_id THEN
                    RAISE EXCEPTION USING ERRCODE = 'DMG03',
                        MESSAGE = format('%s row %s: registration_consent_id is insert-only (OD-PVC-11)', TG_TABLE_NAME, OLD.id);
                END IF;

                RETURN NEW;
            END;
            $$
            SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION dms_registration_consent_guard() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            DECLARE
                merge_setting text;
                merge_status text;
                merge_source bigint;
                merge_canonical bigint;
                merge_moved boolean;
                visit_elsewhere boolean;
            BEGIN
                IF TG_OP <> 'UPDATE' THEN
                    RAISE EXCEPTION USING ERRCODE = 'DMG04',
                        MESSAGE = format('%s is consent evidence: %s refused', TG_TABLE_NAME, TG_OP);
                END IF;

                -- Every column except the five the runtime may update, including any
                -- column added later: a new column is guarded without editing this function.
                IF (to_jsonb(NEW) - 'voided_at' - 'voided_by' - 'void_reason' - 'patient_id' - 'updated_at')
                    IS DISTINCT FROM (to_jsonb(OLD) - 'voided_at' - 'voided_by' - 'void_reason' - 'patient_id' - 'updated_at') THEN
                    RAISE EXCEPTION USING ERRCODE = 'DMG04',
                        MESSAGE = format('%s row %s: consent evidence is immutable', TG_TABLE_NAME, OLD.id);
                END IF;

                IF ROW(NEW.voided_at, NEW.voided_by, NEW.void_reason) IS DISTINCT FROM ROW(OLD.voided_at, OLD.voided_by, OLD.void_reason) THEN
                    IF OLD.voided_at IS NOT NULL OR OLD.voided_by IS NOT NULL OR OLD.void_reason IS NOT NULL THEN
                        RAISE EXCEPTION USING ERRCODE = 'DMG04',
                            MESSAGE = format('%s row %s: a void is recorded once and never changed', TG_TABLE_NAME, OLD.id);
                    END IF;

                    IF NEW.voided_at IS NULL OR NEW.voided_by IS NULL OR NEW.void_reason IS NULL OR btrim(NEW.void_reason) = '' THEN
                        RAISE EXCEPTION USING ERRCODE = 'DMG04',
                            MESSAGE = format('%s row %s: a void sets voided_at, voided_by and void_reason together', TG_TABLE_NAME, OLD.id);
                    END IF;

                    IF NEW.patient_id IS DISTINCT FROM OLD.patient_id THEN
                        RAISE EXCEPTION USING ERRCODE = 'DMG04',
                            MESSAGE = format('%s row %s: a void and a patient change never share one update', TG_TABLE_NAME, OLD.id);
                    END IF;
                END IF;

                IF NEW.patient_id IS DISTINCT FROM OLD.patient_id THEN
                    merge_setting := current_setting('dms.patient_merge_case_id', true);

                    IF merge_setting IS NULL OR merge_setting !~ '^[1-9][0-9]{0,17}$' THEN
                        RAISE EXCEPTION USING ERRCODE = 'DMG05',
                            MESSAGE = format('%s row %s: patient_id changes only inside a patient merge or its reversal (68jn B)', TG_TABLE_NAME, OLD.id);
                    END IF;

                    EXECUTE format(
                        'SELECT status, source_patient_id, canonical_patient_id,'
                        ' EXISTS (SELECT 1 FROM jsonb_array_elements_text(CASE WHEN jsonb_typeof(moved_records::jsonb -> ''tables'' -> %L) = ''array'''
                        ' THEN moved_records::jsonb -> ''tables'' -> %L ELSE ''[]''::jsonb END) AS moved(id) WHERE moved.id = $2)'
                        ' FROM %I.trx_patient_merge_cases WHERE id = $1',
                        TG_TABLE_NAME, TG_TABLE_NAME, TG_TABLE_SCHEMA
                    ) INTO merge_status, merge_source, merge_canonical, merge_moved USING merge_setting::bigint, OLD.id::text;

                    IF NOT COALESCE(
                        (merge_status = 'merging' AND OLD.patient_id = merge_source AND NEW.patient_id = merge_canonical)
                        OR (merge_status = 'reversal_required' AND OLD.patient_id = merge_canonical AND NEW.patient_id = merge_source AND merge_moved),
                        false
                    ) THEN
                        RAISE EXCEPTION USING ERRCODE = 'DMG05',
                            MESSAGE = format('%s row %s: merge case %s does not authorise patient %s -> %s (68jn B)', TG_TABLE_NAME, OLD.id, merge_setting, OLD.patient_id, NEW.patient_id);
                    END IF;

                    -- A consumed consent follows its visit: a merge and a reversal re-point
                    -- visits before consents (registry order), so the visit is already there.
                    EXECUTE format('SELECT EXISTS (SELECT 1 FROM %I.trx_clinic_visits v WHERE v.registration_consent_id = $1 AND v.patient_id IS DISTINCT FROM $2)', TG_TABLE_SCHEMA)
                        INTO visit_elsewhere USING OLD.id, NEW.patient_id;

                    IF visit_elsewhere THEN
                        RAISE EXCEPTION USING ERRCODE = 'DMG05',
                            MESSAGE = format('%s row %s: the visit that consumed this consent does not belong to patient %s (68jn B)', TG_TABLE_NAME, OLD.id, NEW.patient_id);
                    END IF;
                END IF;

                RETURN NEW;
            END;
            $$
            SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION dms_enforcement_switch_guard() RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $$
            BEGIN
                IF TG_OP <> 'UPDATE' THEN
                    RAISE EXCEPTION USING ERRCODE = 'DMG06',
                        MESSAGE = format('%s: %s refused; a switch row is never removed (AM-1)', TG_TABLE_NAME, TG_OP);
                END IF;

                IF NEW.id IS DISTINCT FROM OLD.id OR NEW.key IS DISTINCT FROM OLD.key THEN
                    RAISE EXCEPTION USING ERRCODE = 'DMG06',
                        MESSAGE = format('%s row %s: a switch key never changes', TG_TABLE_NAME, OLD.id);
                END IF;

                IF NEW.state = 'INACTIVE' AND OLD.state <> 'INACTIVE' THEN
                    RAISE EXCEPTION USING ERRCODE = 'DMG06',
                        MESSAGE = format('%s %s: no return to INACTIVE once %s (AM-1)', TG_TABLE_NAME, OLD.key, OLD.state);
                END IF;

                RETURN NEW;
            END;
            $$
            SQL);

        foreach (self::TRIGGERS as $trigger => [$table, $when, $body]) {
            DB::statement("CREATE OR REPLACE TRIGGER {$trigger} {$when} ON {$table} {$body}");
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach (array_reverse(self::TRIGGERS, true) as $trigger => [$table]) {
            DB::statement("DROP TRIGGER IF EXISTS {$trigger} ON {$table}");
        }

        foreach (array_reverse(self::FUNCTIONS) as $function) {
            DB::statement("DROP FUNCTION IF EXISTS {$function}()");
        }
    }
};
