-- r6c-a10-pack/1 — OD-R6-2 v20 A10 (G6-R6C), sha256 cbb6b14a155b3ca72ada3d99bc36a319759b29dc83afc79cee488872b26c19d0.
-- GENERATED from a10.body.sql by scripts/r6c/lib/R6cA10Pack.php; never edit by hand
-- (php scripts/r6c/a10-pack.php --check).
-- Run (§5.1, B1 read-only form, pack on stdin):
--   sudo -u <PostgreSQL OS account> env PGOPTIONS='-c default_transaction_read_only=on' \
--     <pg16 bin>/psql -X -v ON_ERROR_STOP=1 --single-transaction -d <application database> -f - < a10.pack.sql
-- Role names are transaction-local settings, never stored in this pack:
--   PGOPTIONS also carries -c r6c.runtime_role=<runtime role> -c r6c.owner_role=<owner role>
-- Output: canonical lines (UTF-8, LF, sorted COLLATE "C"); the digest value is the sha256 of the output.
\set QUIET on
SET LOCAL search_path = pg_catalog, pg_temp;
SET LOCAL standard_conforming_strings = on;
DO $r6c_context$
BEGIN
  IF pg_catalog.current_setting('transaction_read_only') OPERATOR(pg_catalog.<>) 'on' THEN
    RAISE EXCEPTION 'r6c a10 pack: the transaction is not read-only';
  END IF;
  IF NOT COALESCE((SELECT r.rolsuper FROM pg_catalog.pg_roles AS r WHERE r.rolname OPERATOR(pg_catalog.=) SESSION_USER), false) THEN
    RAISE EXCEPTION 'r6c a10 pack: the session user is not a superuser';
  END IF;
END
$r6c_context$;
DO $r6c_bind$
BEGIN
  PERFORM pg_catalog.set_config('r6c.bootstrap_role', SESSION_USER::pg_catalog.text, true);
  IF COALESCE(pg_catalog.current_setting('r6c.runtime_role', true), '') OPERATOR(pg_catalog.=) ''
     OR COALESCE(pg_catalog.current_setting('r6c.owner_role', true), '') OPERATOR(pg_catalog.=) '' THEN
    RAISE EXCEPTION 'r6c a10 pack: r6c.runtime_role and r6c.owner_role must be set';
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_roles AS r WHERE r.rolname OPERATOR(pg_catalog.=) pg_catalog.current_setting('r6c.runtime_role')) THEN
    RAISE EXCEPTION 'r6c a10 pack: the runtime role does not exist';
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_roles AS r WHERE r.rolname OPERATOR(pg_catalog.=) pg_catalog.current_setting('r6c.owner_role')) THEN
    RAISE EXCEPTION 'r6c a10 pack: the owner role does not exist';
  END IF;
END
$r6c_bind$;
SET LOCAL TimeZone = 'UTC';
SET LOCAL DateStyle = 'ISO, YMD';
SET LOCAL IntervalStyle = 'postgres';
SET LOCAL extra_float_digits = '1';
SET LOCAL bytea_output = 'hex';
SET LOCAL quote_all_identifiers = 'off';
SET LOCAL client_encoding = 'UTF8';
\pset format unaligned
\pset tuples_only on
\pset pager off
SELECT d.line FROM (
-- r6c-a10-body/1 — OD-R6-2 v20 A10 (G6-R6C), sha256 cbb6b14a155b3ca72ada3d99bc36a319759b29dc83afc79cee488872b26c19d0.
-- One read-only SELECT whose single column `line` is canonical text (§5.2). D-cat is the committed
-- PR-2 digest body, hashed by the same method as scripts/r6c/lib/R6cDigestPack.php (A10 item 5).
-- Runtime classes come from the existing RuntimePrivilegeClass registry. Role names are read from
-- transaction-local settings r6c.runtime_role and r6c.owner_role, never stored in this file.
WITH
  bind AS (
    SELECT pg_catalog.current_setting('r6c.runtime_role') AS runtime,
           pg_catalog.current_setting('r6c.owner_role') AS owner,
           CASE WHEN COALESCE(pg_catalog.current_setting('r6c.bootstrap_role', true), '') OPERATOR(pg_catalog.=) '' THEN SESSION_USER::pg_catalog.text ELSE pg_catalog.current_setting('r6c.bootstrap_role', true) END AS bootstrap
  ),
  classes AS (
    SELECT * FROM (VALUES
    ('cache', 'FULL_DML', ''),
    ('cache_locks', 'FULL_DML', ''),
    ('failed_jobs', 'FULL_DML', ''),
    ('inv_inventory_activity_logs', 'FULL_DML', ''),
    ('inv_inventory_batches', 'FULL_DML', ''),
    ('inv_inventory_locations', 'FULL_DML', ''),
    ('inv_location_product_minimums', 'FULL_DML', ''),
    ('inv_product_categories', 'FULL_DML', ''),
    ('inv_product_units', 'FULL_DML', ''),
    ('inv_products', 'FULL_DML', ''),
    ('inv_suppliers', 'FULL_DML', ''),
    ('job_batches', 'FULL_DML', ''),
    ('jobs', 'FULL_DML', ''),
    ('migrations', 'READ_ONLY_RUNTIME', ''),
    ('model_has_permissions', 'FULL_DML', ''),
    ('model_has_roles', 'FULL_DML', ''),
    ('mst_branches', 'FULL_DML', ''),
    ('mst_clinic_rooms', 'FULL_DML', ''),
    ('mst_clinical_diagnoses', 'FULL_DML', ''),
    ('mst_clinics', 'FULL_DML', ''),
    ('mst_diagnosis_rollout_settings', 'FULL_DML', ''),
    ('mst_doctor_branch_locks', 'FULL_DML', ''),
    ('mst_doctor_branches', 'FULL_DML', ''),
    ('mst_doctor_device_authorizations', 'FULL_DML', ''),
    ('mst_doctor_devices', 'FULL_DML', ''),
    ('mst_doctors', 'FULL_DML', ''),
    ('mst_external_labs', 'FULL_DML', ''),
    ('mst_lab_service_workload_profiles', 'FULL_DML', ''),
    ('mst_lab_services', 'FULL_DML', ''),
    ('mst_lab_technician_availability_overrides', 'FULL_DML', ''),
    ('mst_lab_technician_capabilities', 'FULL_DML', ''),
    ('mst_lab_technician_capacity_profiles', 'FULL_DML', ''),
    ('mst_patient_documents', 'FULL_DML', ''),
    ('mst_patient_rm_aliases', 'FULL_DML', ''),
    ('mst_patient_rm_sequences', 'FULL_DML', ''),
    ('mst_patients', 'FULL_DML', ''),
    ('mst_payment_methods', 'FULL_DML', ''),
    ('mst_rme_billing_dispute_reviewers', 'FULL_DML', ''),
    ('mst_satusehat_branch_pilot_profiles', 'FULL_DML', ''),
    ('mst_satusehat_code_mappings', 'FULL_DML', ''),
    ('mst_satusehat_entity_identifiers', 'FULL_DML', ''),
    ('mst_satusehat_rollout_waves', 'FULL_DML', ''),
    ('mst_tariffs', 'FULL_DML', ''),
    ('mst_technicians', 'FULL_DML', ''),
    ('mst_treatment_categories', 'FULL_DML', ''),
    ('mst_treatments', 'FULL_DML', ''),
    ('mst_wa_reminder_templates', 'FULL_DML', ''),
    ('notifications', 'FULL_DML', ''),
    ('ops_legacy_import_daily_quotas', 'FULL_DML', ''),
    ('ops_rme_legacy_migration_quotas', 'FULL_DML', ''),
    ('ops_rme_legacy_migration_waves', 'FULL_DML', ''),
    ('ops_rme_legacy_wave_branches', 'FULL_DML', ''),
    ('ops_rme_legacy_wave_operators', 'FULL_DML', ''),
    ('password_reset_tokens', 'FULL_DML', ''),
    ('permissions', 'FULL_DML', ''),
    ('role_has_permissions', 'FULL_DML', ''),
    ('roles', 'FULL_DML', ''),
    ('rpt_inventory_branch_summaries', 'FULL_DML', ''),
    ('rpt_inventory_daily_summaries', 'FULL_DML', ''),
    ('rpt_inventory_product_summaries', 'FULL_DML', ''),
    ('rpt_procurement_daily_summaries', 'FULL_DML', ''),
    ('sessions', 'FULL_DML', ''),
    ('stg_legacy_batch_publish_items', 'FULL_DML', ''),
    ('stg_legacy_batch_publish_runs', 'FULL_DML', ''),
    ('stg_legacy_batch_review_decisions', 'FULL_DML', ''),
    ('stg_legacy_batch_review_sessions', 'FULL_DML', ''),
    ('stg_legacy_mass_upload_batches', 'FULL_DML', ''),
    ('stg_legacy_mass_upload_items', 'FULL_DML', ''),
    ('stg_legacy_patient_import_batches', 'FULL_DML', ''),
    ('stg_legacy_patient_imports', 'FULL_DML', ''),
    ('stg_legacy_review_triage', 'FULL_DML', ''),
    ('stg_odontogram_legacy_import_pages', 'FULL_DML', ''),
    ('stg_odontogram_legacy_imports', 'FULL_DML', ''),
    ('stg_rme_legacy_import_pages', 'FULL_DML', ''),
    ('stg_rme_legacy_imports', 'FULL_DML', ''),
    ('sys_attachments', 'FULL_DML', ''),
    ('sys_audit_logs', 'APPEND_ONLY', ''),
    ('sys_enforcement_switch_branches', 'READ_ONLY_RUNTIME', ''),
    ('sys_enforcement_switches', 'READ_ONLY_RUNTIME', ''),
    ('sys_idempotency_keys', 'FULL_DML', ''),
    ('sys_obs_request_events', 'FULL_DML', ''),
    ('sys_obs_slow_queries', 'FULL_DML', ''),
    ('sys_outbox_events', 'FULL_DML', ''),
    ('trx_branch_change_requests', 'FULL_DML', ''),
    ('trx_clinic_visits', 'FULL_DML', ''),
    ('trx_daily_branch_contexts', 'FULL_DML', ''),
    ('trx_diagnosis_requirement_overrides', 'FULL_DML', ''),
    ('trx_doctor_branch_covers', 'FULL_DML', ''),
    ('trx_doctor_branch_lock_requests', 'FULL_DML', ''),
    ('trx_doctor_break_glass_grants', 'FULL_DML', ''),
    ('trx_doctor_device_challenges', 'FULL_DML', ''),
    ('trx_doctor_device_enrollments', 'FULL_DML', ''),
    ('trx_doctor_device_login_challenges', 'FULL_DML', ''),
    ('trx_doctor_device_login_tickets', 'FULL_DML', ''),
    ('trx_doctor_device_webauthn_challenges', 'FULL_DML', ''),
    ('trx_doctor_device_webauthn_credentials', 'FULL_DML', ''),
    ('trx_doctor_session_leases', 'FULL_DML', ''),
    ('trx_goods_receipt_items', 'FULL_DML', ''),
    ('trx_goods_receipts', 'FULL_DML', ''),
    ('trx_inventory_batch_action_logs', 'FULL_DML', ''),
    ('trx_inventory_batch_backfill_logs', 'FULL_DML', ''),
    ('trx_inventory_batch_disposal_requests', 'FULL_DML', ''),
    ('trx_inventory_movements', 'APPEND_ONLY_WITH_COLUMNS', 'inventory_batch_id,updated_at'),
    ('trx_invoice_items', 'FULL_DML', ''),
    ('trx_invoices', 'FULL_DML', ''),
    ('trx_lab_case_candidates', 'FULL_DML', ''),
    ('trx_lab_deliveries', 'FULL_DML', ''),
    ('trx_lab_delivery_tasks', 'FULL_DML', ''),
    ('trx_lab_external_dispatches', 'FULL_DML', ''),
    ('trx_lab_model_analyses', 'FULL_DML', ''),
    ('trx_lab_order_assignments', 'FULL_DML', ''),
    ('trx_lab_order_items', 'FULL_DML', ''),
    ('trx_lab_order_status_logs', 'APPEND_ONLY', ''),
    ('trx_lab_orders', 'FULL_DML', ''),
    ('trx_lab_pickup_tasks', 'FULL_DML', ''),
    ('trx_lab_production_steps', 'FULL_DML', ''),
    ('trx_lab_qc_checklists', 'FULL_DML', ''),
    ('trx_lab_quality_controls', 'FULL_DML', ''),
    ('trx_lab_remake_requests', 'FULL_DML', ''),
    ('trx_lab_work_logs', 'FULL_DML', ''),
    ('trx_lab_workflow_evidence', 'FULL_DML', ''),
    ('trx_medical_record_diagnoses', 'FULL_DML', ''),
    ('trx_medical_record_handwriting_pages', 'FULL_DML', ''),
    ('trx_medical_record_handwritings', 'FULL_DML', ''),
    ('trx_medical_records', 'FULL_DML', ''),
    ('trx_odontogram_legacy_record_pages', 'FULL_DML', ''),
    ('trx_odontogram_legacy_records', 'FULL_DML', ''),
    ('trx_odontograms', 'FULL_DML', ''),
    ('trx_patient_merge_cases', 'FULL_DML', ''),
    ('trx_patient_merge_field_resolutions', 'FULL_DML', ''),
    ('trx_patient_rm_paper_card_registrations', 'APPEND_ONLY', ''),
    ('trx_payments', 'FULL_DML', ''),
    ('trx_purchase_order_items', 'FULL_DML', ''),
    ('trx_purchase_orders', 'FULL_DML', ''),
    ('trx_purchase_request_items', 'FULL_DML', ''),
    ('trx_purchase_requests', 'FULL_DML', ''),
    ('trx_rme_amendments', 'APPEND_ONLY_WITH_COLUMNS', 'status,cancelled_at,decided_by,decided_at,decision_reason,applied_version_id,applied_version,updated_at'),
    ('trx_rme_billing_dispute_events', 'APPEND_ONLY', ''),
    ('trx_rme_billing_disputes', 'FULL_DML', ''),
    ('trx_rme_clinical_photos', 'FULL_DML', ''),
    ('trx_rme_invoice_correction_events', 'APPEND_ONLY', ''),
    ('trx_rme_invoice_correction_lines', 'FULL_DML', ''),
    ('trx_rme_invoice_corrections', 'FULL_DML', ''),
    ('trx_rme_invoice_document_versions', 'APPEND_ONLY', ''),
    ('trx_rme_invoice_items', 'FULL_DML', ''),
    ('trx_rme_invoices', 'FULL_DML', ''),
    ('trx_rme_legacy_record_pages', 'FULL_DML', ''),
    ('trx_rme_legacy_records', 'FULL_DML', ''),
    ('trx_rme_overpayment_obligation_events', 'APPEND_ONLY', ''),
    ('trx_rme_overpayment_obligations', 'FULL_DML', ''),
    ('trx_rme_owner_approval_references', 'FULL_DML', ''),
    ('trx_rme_patient_doctor_assignments', 'FULL_DML', ''),
    ('trx_rme_payment_submissions', 'FULL_DML', ''),
    ('trx_rme_payments', 'APPEND_ONLY_WITH_COLUMNS', 'patient_id,updated_at'),
    ('trx_rme_performed_treatments', 'FULL_DML', ''),
    ('trx_rme_prescription_whatsapp_deliveries', 'FULL_DML', ''),
    ('trx_rme_prescriptions', 'FULL_DML', ''),
    ('trx_rme_receipt_snapshots', 'APPEND_ONLY', ''),
    ('trx_rme_receivable_follow_ups', 'FULL_DML', ''),
    ('trx_rme_record_versions', 'APPEND_ONLY', ''),
    ('trx_rme_refund_patient_references', 'FULL_DML', ''),
    ('trx_rme_refund_request_events', 'APPEND_ONLY', ''),
    ('trx_rme_refund_requests', 'FULL_DML', ''),
    ('trx_rme_refund_settlement_events', 'APPEND_ONLY', ''),
    ('trx_rme_refund_settlements', 'FULL_DML', ''),
    ('trx_rme_registration_consents', 'APPEND_ONLY_WITH_COLUMNS', 'voided_at,voided_by,void_reason,patient_id,updated_at'),
    ('trx_rme_treatment_declarations', 'FULL_DML', ''),
    ('trx_rme_visit_consent_doctor_signatures', 'FULL_DML', ''),
    ('trx_rme_visit_consents', 'FULL_DML', ''),
    ('trx_satusehat_audit_logs', 'FULL_DML', ''),
    ('trx_satusehat_branch_score_snapshots', 'FULL_DML', ''),
    ('trx_satusehat_branch_transitions', 'FULL_DML', ''),
    ('trx_satusehat_candidates', 'FULL_DML', ''),
    ('trx_satusehat_change_requests', 'FULL_DML', ''),
    ('trx_satusehat_data_quality_issues', 'FULL_DML', ''),
    ('trx_satusehat_incident_drill_runs', 'FULL_DML', ''),
    ('trx_satusehat_pilot_rehearsal_runs', 'FULL_DML', ''),
    ('trx_satusehat_submission_batches', 'FULL_DML', ''),
    ('trx_satusehat_submission_items', 'FULL_DML', ''),
    ('trx_satusehat_uat_runs', 'FULL_DML', ''),
    ('trx_satusehat_uat_scenarios', 'FULL_DML', ''),
    ('trx_satusehat_uat_signoffs', 'FULL_DML', ''),
    ('trx_satusehat_wave_branch_memberships', 'FULL_DML', ''),
    ('trx_stock_opname_items', 'FULL_DML', ''),
    ('trx_stock_opnames', 'FULL_DML', ''),
    ('trx_stock_transfer_items', 'FULL_DML', ''),
    ('trx_stock_transfers', 'FULL_DML', ''),
    ('trx_user_online_contexts', 'FULL_DML', ''),
    ('users', 'FULL_DML', '')
    ) AS v(tbl, cls, cols)
  ),
  upd_cols AS (
    SELECT * FROM (VALUES
    ('trx_inventory_movements', 'inventory_batch_id'),
    ('trx_inventory_movements', 'updated_at'),
    ('trx_rme_amendments', 'status'),
    ('trx_rme_amendments', 'cancelled_at'),
    ('trx_rme_amendments', 'decided_by'),
    ('trx_rme_amendments', 'decided_at'),
    ('trx_rme_amendments', 'decision_reason'),
    ('trx_rme_amendments', 'applied_version_id'),
    ('trx_rme_amendments', 'applied_version'),
    ('trx_rme_amendments', 'updated_at'),
    ('trx_rme_payments', 'patient_id'),
    ('trx_rme_payments', 'updated_at'),
    ('trx_rme_registration_consents', 'voided_at'),
    ('trx_rme_registration_consents', 'voided_by'),
    ('trx_rme_registration_consents', 'void_reason'),
    ('trx_rme_registration_consents', 'patient_id'),
    ('trx_rme_registration_consents', 'updated_at')
    ) AS v(tbl, col)
  ),
  dcat AS (
SELECT pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(COALESCE(
  pg_catalog.string_agg(d.line OPERATOR(pg_catalog.||) pg_catalog.chr(10), '' ORDER BY d.line COLLATE pg_catalog."C"), ''),
  'UTF8')), 'hex') AS digest FROM (
-- r6c-digest-body/1 d-cat - OD-R6-2 v20 S5.1-S5.5 (G6-R6C). One read-only SELECT whose single column `line`
-- is the canonical form (S5.2). Embedded unchanged by the pinned assertion bodies (S6.2 item 3); wrapped by
-- scripts/r6c/lib/R6cDigestPack.php into d-cat.pack.sql. Every relation, function, operator, type and collation
-- is pg_catalog-qualified (S5.1). No OID is output except a large-object OID (S5.2). No credential column is read.
WITH
  ro AS (
    SELECT a.oid AS oid, a.rolname::pg_catalog.text AS name FROM pg_catalog.pg_authid AS a
    UNION ALL
    SELECT 0::pg_catalog.oid, 'PUBLIC'::pg_catalog.text
  ),
  ns AS (
    SELECT n.oid AS oid, n.nspname::pg_catalog.text AS name, n.nspowner AS owner, n.nspacl AS acl,
           (pg_catalog.starts_with(n.nspname::pg_catalog.text, 'pg_temp_')
              OR pg_catalog.starts_with(n.nspname::pg_catalog.text, 'pg_toast_temp_')) AS is_temp,
           (n.nspname::pg_catalog.text OPERATOR(pg_catalog.=) ANY (ARRAY['pg_catalog', 'information_schema', 'pg_toast']::pg_catalog.text[])) AS is_system,
           (n.nspname::pg_catalog.text OPERATOR(pg_catalog.=) ANY (ARRAY['pg_catalog', 'information_schema']::pg_catalog.text[])) AS is_builtin
    FROM pg_catalog.pg_namespace AS n
  ),
  rel AS (
    SELECT c.oid AS oid, c.relkind AS relkind, c.relowner AS owner, c.relacl AS acl, c.relrowsecurity AS rowsec,
           c.relforcerowsecurity AS forcerowsec, x.is_builtin AS is_builtin,
           (pg_catalog.pg_identify_object('pg_catalog.pg_class'::pg_catalog.regclass, c.oid, 0)).identity AS ident,
           (NOT x.is_system AND NOT x.is_temp) AS is_user
    FROM pg_catalog.pg_class AS c
    JOIN ns AS x ON x.oid OPERATOR(pg_catalog.=) c.relnamespace
    WHERE NOT x.is_temp
  ),
  fn AS (
    SELECT p.oid AS oid, p.proowner AS owner, p.proacl AS acl, p.prosecdef AS secdef, p.proconfig AS config,
           p.prolang AS lang, p.prokind AS kind, x.is_builtin AS is_builtin, (NOT x.is_system AND NOT x.is_temp) AS is_user,
           (pg_catalog.pg_identify_object('pg_catalog.pg_proc'::pg_catalog.regclass, p.oid, 0)).identity AS ident
    FROM pg_catalog.pg_proc AS p
    JOIN ns AS x ON x.oid OPERATOR(pg_catalog.=) p.pronamespace
    WHERE NOT x.is_temp
  ),
  ty AS (
    SELECT t.oid AS oid, t.typowner AS owner, t.typacl AS acl, x.is_builtin AS is_builtin,
           (NOT x.is_system AND NOT x.is_temp) AS is_user,
           (pg_catalog.pg_identify_object('pg_catalog.pg_type'::pg_catalog.regclass, t.oid, 0)).identity AS ident
    FROM pg_catalog.pg_type AS t
    JOIN ns AS x ON x.oid OPERATOR(pg_catalog.=) t.typnamespace
    WHERE NOT x.is_temp
  ),
  col AS (
    SELECT r.is_user AS is_user, r.is_builtin AS is_builtin, a.attrelid AS relid, a.attnum AS attnum, a.attacl AS acl,
           (pg_catalog.pg_identify_object('pg_catalog.pg_class'::pg_catalog.regclass, a.attrelid, a.attnum)).identity AS ident
    FROM pg_catalog.pg_attribute AS a
    JOIN rel AS r ON r.oid OPERATOR(pg_catalog.=) a.attrelid
    WHERE a.attacl IS NOT NULL AND NOT a.attisdropped AND a.attnum OPERATOR(pg_catalog.>) 0
  ),
  initp AS (
    SELECT i.classoid AS classoid, i.objoid AS objoid, i.objsubid AS objsubid, i.privtype AS privtype, i.initprivs AS initprivs
    FROM pg_catalog.pg_init_privs AS i
  ),
  -- Item 23: built-in objects whose ACL is non-NULL and differs from pg_init_privs. The two ACLs are compared as
  -- sorted sets of aclexplode() rows (S5.2), never as arrays, so equal ACLs in a different item order are equal.
  sysobj AS (
    SELECT 'sys-relation'::pg_catalog.text AS kind, r.ident AS ident, r.acl AS acl
    FROM rel AS r
    LEFT JOIN initp AS i ON i.classoid OPERATOR(pg_catalog.=) 'pg_catalog.pg_class'::pg_catalog.regclass
         AND i.objoid OPERATOR(pg_catalog.=) r.oid AND i.objsubid OPERATOR(pg_catalog.=) 0
    WHERE r.is_builtin AND r.acl IS NOT NULL AND (i.initprivs IS NULL OR NOT (COALESCE((SELECT pg_catalog.array_agg(pg_catalog.format('%s|%s|%s|%s', e.grantor, e.grantee, e.privilege_type, e.is_grantable)
                                    ORDER BY pg_catalog.format('%s|%s|%s|%s', e.grantor, e.grantee, e.privilege_type, e.is_grantable) COLLATE pg_catalog."C")
                   FROM pg_catalog.aclexplode(r.acl) AS e), '{}'::pg_catalog.text[])
                OPERATOR(pg_catalog.=) COALESCE((SELECT pg_catalog.array_agg(pg_catalog.format('%s|%s|%s|%s', e.grantor, e.grantee, e.privilege_type, e.is_grantable)
                                    ORDER BY pg_catalog.format('%s|%s|%s|%s', e.grantor, e.grantee, e.privilege_type, e.is_grantable) COLLATE pg_catalog."C")
                   FROM pg_catalog.aclexplode(i.initprivs) AS e), '{}'::pg_catalog.text[])))
    UNION ALL
    SELECT 'sys-column', c.ident, c.acl
    FROM col AS c
    LEFT JOIN initp AS i ON i.classoid OPERATOR(pg_catalog.=) 'pg_catalog.pg_class'::pg_catalog.regclass
         AND i.objoid OPERATOR(pg_catalog.=) c.relid AND i.objsubid OPERATOR(pg_catalog.=) c.attnum
    WHERE c.is_builtin AND (i.initprivs IS NULL OR NOT (COALESCE((SELECT pg_catalog.array_agg(pg_catalog.format('%s|%s|%s|%s', e.grantor, e.grantee, e.privilege_type, e.is_grantable)
                                    ORDER BY pg_catalog.format('%s|%s|%s|%s', e.grantor, e.grantee, e.privilege_type, e.is_grantable) COLLATE pg_catalog."C")
                   FROM pg_catalog.aclexplode(c.acl) AS e), '{}'::pg_catalog.text[])
                OPERATOR(pg_catalog.=) COALESCE((SELECT pg_catalog.array_agg(pg_catalog.format('%s|%s|%s|%s', e.grantor, e.grantee, e.privilege_type, e.is_grantable)
                                    ORDER BY pg_catalog.format('%s|%s|%s|%s', e.grantor, e.grantee, e.privilege_type, e.is_grantable) COLLATE pg_catalog."C")
                   FROM pg_catalog.aclexplode(i.initprivs) AS e), '{}'::pg_catalog.text[])))
    UNION ALL
    SELECT 'sys-function', f.ident, f.acl
    FROM fn AS f
    LEFT JOIN initp AS i ON i.classoid OPERATOR(pg_catalog.=) 'pg_catalog.pg_proc'::pg_catalog.regclass
         AND i.objoid OPERATOR(pg_catalog.=) f.oid AND i.objsubid OPERATOR(pg_catalog.=) 0
    WHERE f.is_builtin AND f.acl IS NOT NULL AND (i.initprivs IS NULL OR NOT (COALESCE((SELECT pg_catalog.array_agg(pg_catalog.format('%s|%s|%s|%s', e.grantor, e.grantee, e.privilege_type, e.is_grantable)
                                    ORDER BY pg_catalog.format('%s|%s|%s|%s', e.grantor, e.grantee, e.privilege_type, e.is_grantable) COLLATE pg_catalog."C")
                   FROM pg_catalog.aclexplode(f.acl) AS e), '{}'::pg_catalog.text[])
                OPERATOR(pg_catalog.=) COALESCE((SELECT pg_catalog.array_agg(pg_catalog.format('%s|%s|%s|%s', e.grantor, e.grantee, e.privilege_type, e.is_grantable)
                                    ORDER BY pg_catalog.format('%s|%s|%s|%s', e.grantor, e.grantee, e.privilege_type, e.is_grantable) COLLATE pg_catalog."C")
                   FROM pg_catalog.aclexplode(i.initprivs) AS e), '{}'::pg_catalog.text[])))
    UNION ALL
    SELECT 'sys-type', t.ident, t.acl
    FROM ty AS t
    LEFT JOIN initp AS i ON i.classoid OPERATOR(pg_catalog.=) 'pg_catalog.pg_type'::pg_catalog.regclass
         AND i.objoid OPERATOR(pg_catalog.=) t.oid AND i.objsubid OPERATOR(pg_catalog.=) 0
    WHERE t.is_builtin AND t.acl IS NOT NULL AND (i.initprivs IS NULL OR NOT (COALESCE((SELECT pg_catalog.array_agg(pg_catalog.format('%s|%s|%s|%s', e.grantor, e.grantee, e.privilege_type, e.is_grantable)
                                    ORDER BY pg_catalog.format('%s|%s|%s|%s', e.grantor, e.grantee, e.privilege_type, e.is_grantable) COLLATE pg_catalog."C")
                   FROM pg_catalog.aclexplode(t.acl) AS e), '{}'::pg_catalog.text[])
                OPERATOR(pg_catalog.=) COALESCE((SELECT pg_catalog.array_agg(pg_catalog.format('%s|%s|%s|%s', e.grantor, e.grantee, e.privilege_type, e.is_grantable)
                                    ORDER BY pg_catalog.format('%s|%s|%s|%s', e.grantor, e.grantee, e.privilege_type, e.is_grantable) COLLATE pg_catalog."C")
                   FROM pg_catalog.aclexplode(i.initprivs) AS e), '{}'::pg_catalog.text[])))
  ),
  -- Every ACL in scope, normalised (S5.2): a NULL ACL is replaced by acldefault(<type>, <owner>) first.
  acls AS (
    SELECT 'database'::pg_catalog.text AS kind, d.datname::pg_catalog.text AS ident,
           COALESCE(d.datacl, pg_catalog.acldefault('d', d.datdba)) AS acl
    FROM pg_catalog.pg_database AS d
    UNION ALL
    SELECT 'tablespace', s.spcname::pg_catalog.text, COALESCE(s.spcacl, pg_catalog.acldefault('t', s.spcowner))
    FROM pg_catalog.pg_tablespace AS s
    UNION ALL
    SELECT 'namespace', x.name, COALESCE(x.acl, pg_catalog.acldefault('n', x.owner))
    FROM ns AS x WHERE NOT x.is_temp AND x.name OPERATOR(pg_catalog.<>) 'pg_toast'
    UNION ALL
    SELECT 'relation', r.ident,
           COALESCE(r.acl, pg_catalog.acldefault(CASE WHEN r.relkind OPERATOR(pg_catalog.=) 'S' THEN 's'::pg_catalog."char" ELSE 'r'::pg_catalog."char" END, r.owner))
    FROM rel AS r
    WHERE r.is_user AND r.relkind OPERATOR(pg_catalog.=) ANY (ARRAY['r', 'p', 'v', 'm', 'S', 'f', 'c']::pg_catalog."char"[])
    UNION ALL
    SELECT 'column', c.ident, c.acl FROM col AS c WHERE c.is_user
    UNION ALL
    SELECT 'function', f.ident, COALESCE(f.acl, pg_catalog.acldefault('f', f.owner)) FROM fn AS f WHERE f.is_user
    UNION ALL
    SELECT 'type', t.ident, COALESCE(t.acl, pg_catalog.acldefault('T', t.owner)) FROM ty AS t WHERE t.is_user
    UNION ALL
    SELECT 'default-acl',
           CASE
             WHEN dr.name IS NULL THEN (1 OPERATOR(pg_catalog./) COALESCE(pg_catalog.length(dr.name), 0))::pg_catalog.text
             WHEN da.defaclnamespace OPERATOR(pg_catalog.=) 0 THEN
               pg_catalog.format('%L|%L|%L', pg_catalog.format('role:%I', dr.name), 'no-namespace', da.defaclobjtype)
             WHEN dn.name IS NULL THEN (1 OPERATOR(pg_catalog./) COALESCE(pg_catalog.length(dn.name), 0))::pg_catalog.text
             ELSE pg_catalog.format('%L|%L|%L', pg_catalog.format('role:%I', dr.name), pg_catalog.format('namespace:%I', dn.name), da.defaclobjtype)
           END,
           da.defaclacl
    FROM pg_catalog.pg_default_acl AS da
    LEFT JOIN ro AS dr ON dr.oid OPERATOR(pg_catalog.=) da.defaclrole
    LEFT JOIN ns AS dn ON dn.oid OPERATOR(pg_catalog.=) da.defaclnamespace
    UNION ALL
    SELECT 'init-privs',
           pg_catalog.format('%L|%L', (pg_catalog.pg_identify_object(i.classoid, i.objoid, i.objsubid)).identity, i.privtype),
           i.initprivs
    FROM initp AS i
    UNION ALL
    SELECT 'large-object', l.oid::pg_catalog.text, COALESCE(l.lomacl, pg_catalog.acldefault('L', l.lomowner))
    FROM pg_catalog.pg_largeobject_metadata AS l
    UNION ALL
    SELECT 'language', g.lanname::pg_catalog.text, COALESCE(g.lanacl, pg_catalog.acldefault('l', g.lanowner))
    FROM pg_catalog.pg_language AS g
    UNION ALL
    SELECT 'fdw', w.fdwname::pg_catalog.text, COALESCE(w.fdwacl, pg_catalog.acldefault('F', w.fdwowner))
    FROM pg_catalog.pg_foreign_data_wrapper AS w
    UNION ALL
    SELECT 'foreign-server', v.srvname::pg_catalog.text, COALESCE(v.srvacl, pg_catalog.acldefault('S', v.srvowner))
    FROM pg_catalog.pg_foreign_server AS v
    UNION ALL
    -- Parameters are owned by the bootstrap superuser (OID 10 on every cluster); the OID is not output.
    SELECT 'parameter', pa.parname, COALESCE(pa.paracl, pg_catalog.acldefault('p', 10::pg_catalog.oid))
    FROM pg_catalog.pg_parameter_acl AS pa
    UNION ALL
    SELECT o.kind, o.ident, o.acl FROM sysobj AS o
  ),
  aclrows AS (
    SELECT x.kind AS kind, x.ident AS ident, e.grantor AS grantor, e.grantee AS grantee,
           e.privilege_type AS privilege, e.is_grantable AS grantable
    FROM acls AS x CROSS JOIN LATERAL pg_catalog.aclexplode(x.acl) AS e
  ),
  -- S5.3: every non-predefined role (the bootstrap superuser included), plus every predefined role that has a
  -- member or is a grantee of an ACL in scope.
  scope AS (
    SELECT a.oid AS oid, a.rolname::pg_catalog.text AS name
    FROM pg_catalog.pg_authid AS a
    WHERE NOT pg_catalog.starts_with(a.rolname::pg_catalog.text, 'pg_')
       OR EXISTS (SELECT 1 FROM pg_catalog.pg_auth_members AS m WHERE m.roleid OPERATOR(pg_catalog.=) a.oid)
       OR EXISTS (SELECT 1 FROM aclrows AS z WHERE z.grantee OPERATOR(pg_catalog.=) a.oid)
  ),
  thisdb AS (
    SELECT d.oid AS oid FROM pg_catalog.pg_database AS d
    WHERE d.datname OPERATOR(pg_catalog.=) pg_catalog.current_database()
  ),
  shd AS (
    SELECT d.dbid AS dbid, d.classid AS classid, d.objid AS objid, d.objsubid AS objsubid, d.deptype AS deptype, s.name AS role
    FROM pg_catalog.pg_shdepend AS d
    JOIN scope AS s ON s.oid OPERATOR(pg_catalog.=) d.refobjid
    WHERE d.refclassid OPERATOR(pg_catalog.=) 'pg_catalog.pg_authid'::pg_catalog.regclass
  )
-- item 1: pg_shdepend of this database and of shared objects, temporary namespaces excluded (L-4)
SELECT pg_catalog.format('shdep|%s|%L|%L|%L|%L', CASE WHEN q.dbid OPERATOR(pg_catalog.=) 0 THEN 'shared' ELSE 'local' END,
                         o.type, o.identity, q.deptype, q.role) AS line
FROM shd AS q
CROSS JOIN LATERAL pg_catalog.pg_identify_object(q.classid, q.objid, q.objsubid) AS o
WHERE (q.dbid OPERATOR(pg_catalog.=) 0 OR q.dbid OPERATOR(pg_catalog.=) (SELECT t.oid FROM thisdb AS t))
  AND NOT COALESCE(o.schema OPERATOR(pg_catalog.=) 'pg_temp' OR pg_catalog.starts_with(o.schema, 'pg_temp_')
                   OR pg_catalog.starts_with(o.schema, 'pg_toast_temp_'), false)
  -- a policy has no schema of its own: it is temporary when its table is (L-4)
  AND NOT EXISTS (SELECT 1 FROM pg_catalog.pg_policy AS pp
                  JOIN pg_catalog.pg_class AS pc ON pc.oid OPERATOR(pg_catalog.=) pp.polrelid
                  JOIN ns AS pn ON pn.oid OPERATOR(pg_catalog.=) pc.relnamespace
                  WHERE q.classid OPERATOR(pg_catalog.=) 'pg_catalog.pg_policy'::pg_catalog.regclass
                    AND pp.oid OPERATOR(pg_catalog.=) q.objid AND pn.is_temp)
UNION ALL
-- S5.5: rows of other databases, as counts per (database, catalog, dependency type, role)
SELECT pg_catalog.format('shdep-other|%L|%L|%L|%L|%s', db.datname, COALESCE(k.relname::pg_catalog.text, '?'), q.deptype, q.role,
                         pg_catalog.count(*))
FROM shd AS q
JOIN pg_catalog.pg_database AS db ON db.oid OPERATOR(pg_catalog.=) q.dbid
LEFT JOIN pg_catalog.pg_class AS k ON k.oid OPERATOR(pg_catalog.=) q.classid
WHERE q.dbid OPERATOR(pg_catalog.<>) 0 AND q.dbid OPERATOR(pg_catalog.<>) (SELECT t.oid FROM thisdb AS t)
GROUP BY db.datname, k.relname, q.deptype, q.role
UNION ALL
-- item 2: databases
SELECT pg_catalog.format('database|%L|%L|%s|%s|%s', d.datname, COALESCE(r.name, '?'), d.datconnlimit, d.datallowconn, d.datistemplate)
FROM pg_catalog.pg_database AS d LEFT JOIN ro AS r ON r.oid OPERATOR(pg_catalog.=) d.datdba
UNION ALL
-- item 3: tablespaces
SELECT pg_catalog.format('tablespace|%L|%L', s.spcname, COALESCE(r.name, '?'))
FROM pg_catalog.pg_tablespace AS s LEFT JOIN ro AS r ON r.oid OPERATOR(pg_catalog.=) s.spcowner
UNION ALL
-- item 4: namespaces (pg_toast and temporary namespaces excluded)
SELECT pg_catalog.format('namespace|%L|%L', x.name, COALESCE(r.name, '?'))
FROM ns AS x LEFT JOIN ro AS r ON r.oid OPERATOR(pg_catalog.=) x.owner
WHERE NOT x.is_temp AND x.name OPERATOR(pg_catalog.<>) 'pg_toast'
UNION ALL
-- item 5: relations in user namespaces (columns with a non-NULL attacl appear through their ACL rows)
SELECT pg_catalog.format('relation|%L|%L|%L|%s|%s', x.relkind, x.ident, COALESCE(r.name, '?'), x.rowsec, x.forcerowsec)
FROM rel AS x LEFT JOIN ro AS r ON r.oid OPERATOR(pg_catalog.=) x.owner
WHERE x.is_user AND x.relkind OPERATOR(pg_catalog.=) ANY (ARRAY['r', 'p', 'v', 'm', 'S', 'f', 'c']::pg_catalog."char"[])
UNION ALL
-- item 6: sequences' OWNED BY / identity link
SELECT pg_catalog.format('sequence-link|%L|%L|%L', x.ident, dp.deptype,
                         (pg_catalog.pg_identify_object(dp.refclassid, dp.refobjid, dp.refobjsubid)).identity)
FROM rel AS x
JOIN pg_catalog.pg_depend AS dp ON dp.classid OPERATOR(pg_catalog.=) 'pg_catalog.pg_class'::pg_catalog.regclass
     AND dp.objid OPERATOR(pg_catalog.=) x.oid AND dp.refclassid OPERATOR(pg_catalog.=) 'pg_catalog.pg_class'::pg_catalog.regclass
     AND dp.deptype OPERATOR(pg_catalog.=) ANY (ARRAY['a', 'i']::pg_catalog."char"[])
WHERE x.is_user AND x.relkind OPERATOR(pg_catalog.=) 'S'
UNION ALL
-- item 7: functions and procedures in user namespaces
SELECT pg_catalog.format('function|%L|%L|%L|%s|%L|%L', f.kind, f.ident, COALESCE(r.name, '?'), f.secdef,
                         (SELECT pg_catalog.array_agg(c ORDER BY c COLLATE pg_catalog."C") FROM pg_catalog.unnest(f.config) AS c),
                         g.lanname)
FROM fn AS f
LEFT JOIN ro AS r ON r.oid OPERATOR(pg_catalog.=) f.owner
LEFT JOIN pg_catalog.pg_language AS g ON g.oid OPERATOR(pg_catalog.=) f.lang
WHERE f.is_user
UNION ALL
-- item 8: types and domains in user namespaces
SELECT pg_catalog.format('type|%L|%L', t.ident, COALESCE(r.name, '?'))
FROM ty AS t LEFT JOIN ro AS r ON r.oid OPERATOR(pg_catalog.=) t.owner
WHERE t.is_user
UNION ALL
-- item 9: pg_default_acl rows, identified by (typed role, typed namespace, object type)
SELECT pg_catalog.format('default-acl|%s', x.ident) FROM acls AS x WHERE x.kind OPERATOR(pg_catalog.=) 'default-acl'
UNION ALL
-- item 10: pg_init_privs rows
SELECT pg_catalog.format('init-privs|%s', x.ident) FROM acls AS x WHERE x.kind OPERATOR(pg_catalog.=) 'init-privs'
UNION ALL
-- item 11: large objects (the OID is their only identity)
SELECT pg_catalog.format('large-object|%s|%L', l.oid, COALESCE(r.name, '?'))
FROM pg_catalog.pg_largeobject_metadata AS l LEFT JOIN ro AS r ON r.oid OPERATOR(pg_catalog.=) l.lomowner
UNION ALL
-- item 12: event triggers
SELECT pg_catalog.format('event-trigger|%L|%L|%L|%L', e.evtname, COALESCE(r.name, '?'), e.evtenabled,
                         (pg_catalog.pg_identify_object('pg_catalog.pg_proc'::pg_catalog.regclass, e.evtfoid, 0)).identity)
FROM pg_catalog.pg_event_trigger AS e LEFT JOIN ro AS r ON r.oid OPERATOR(pg_catalog.=) e.evtowner
UNION ALL
-- item 13: extensions
SELECT pg_catalog.format('extension|%L|%L|%L|%L', e.extname, COALESCE(r.name, '?'), COALESCE(x.name, '?'), e.extversion)
FROM pg_catalog.pg_extension AS e
LEFT JOIN ro AS r ON r.oid OPERATOR(pg_catalog.=) e.extowner
LEFT JOIN ns AS x ON x.oid OPERATOR(pg_catalog.=) e.extnamespace
UNION ALL
-- item 14: languages
SELECT pg_catalog.format('language|%L|%L|%s', g.lanname, COALESCE(r.name, '?'), g.lanpltrusted)
FROM pg_catalog.pg_language AS g LEFT JOIN ro AS r ON r.oid OPERATOR(pg_catalog.=) g.lanowner
UNION ALL
-- item 15: foreign-data wrappers, foreign servers, user mappings (existence only; options are never read)
SELECT pg_catalog.format('fdw|%L|%L', w.fdwname, COALESCE(r.name, '?'))
FROM pg_catalog.pg_foreign_data_wrapper AS w LEFT JOIN ro AS r ON r.oid OPERATOR(pg_catalog.=) w.fdwowner
UNION ALL
SELECT pg_catalog.format('foreign-server|%L|%L|%L', v.srvname, COALESCE(r.name, '?'), COALESCE(w.fdwname::pg_catalog.text, '?'))
FROM pg_catalog.pg_foreign_server AS v
LEFT JOIN ro AS r ON r.oid OPERATOR(pg_catalog.=) v.srvowner
LEFT JOIN pg_catalog.pg_foreign_data_wrapper AS w ON w.oid OPERATOR(pg_catalog.=) v.srvfdw
UNION ALL
SELECT pg_catalog.format('user-mapping|%L|%L', COALESCE(v.srvname::pg_catalog.text, '?'), COALESCE(r.name, '?'))
FROM pg_catalog.pg_user_mapping AS u
LEFT JOIN pg_catalog.pg_foreign_server AS v ON v.oid OPERATOR(pg_catalog.=) u.umserver
LEFT JOIN ro AS r ON r.oid OPERATOR(pg_catalog.=) u.umuser
UNION ALL
-- item 16: pg_parameter_acl
SELECT pg_catalog.format('parameter|%L', pa.parname) FROM pg_catalog.pg_parameter_acl AS pa
UNION ALL
-- item 17: policies (a policy on a table in a temporary namespace is excluded with its table, L-4)
SELECT pg_catalog.format('policy|%L|%L|%L|%s|%L', p.polname, x.ident,
                         p.polcmd, p.polpermissive,
                         (SELECT pg_catalog.array_agg(COALESCE(r.name, '?') ORDER BY COALESCE(r.name, '?') COLLATE pg_catalog."C")
                          FROM pg_catalog.unnest(p.polroles) AS pr(oid) LEFT JOIN ro AS r ON r.oid OPERATOR(pg_catalog.=) pr.oid))
FROM pg_catalog.pg_policy AS p JOIN rel AS x ON x.oid OPERATOR(pg_catalog.=) p.polrelid
UNION ALL
-- item 18: triggers on user tables, by name
SELECT pg_catalog.format('trigger|%L|%L|%L|%L', t.tgname, x.ident, t.tgenabled,
                         (pg_catalog.pg_identify_object('pg_catalog.pg_proc'::pg_catalog.regclass, t.tgfoid, 0)).identity)
FROM pg_catalog.pg_trigger AS t JOIN rel AS x ON x.oid OPERATOR(pg_catalog.=) t.tgrelid
WHERE x.is_user AND NOT t.tgisinternal
UNION ALL
-- item 18: internal (constraint) triggers on user tables. Their generated names embed OIDs (S5.2), so each is
-- identified by its constraint (identity and type), its table, its timing/event bits (tgtype) and its function;
-- tgenabled is recorded, so ALTER TABLE ... DISABLE TRIGGER ALL (referential integrity off) changes the digest.
-- An unresolved required identity raises; a placeholder is never emitted. Partition children reconstruct through
-- the cloned constraint identity, which is stable; a missing constraint is FAIL.
SELECT pg_catalog.format('trigger-internal|%L|%L|%L|%s|%L|%L',
                         CASE
                           WHEN t.tgconstraint OPERATOR(pg_catalog.=) 0
                             OR k.oid IS NULL
                             OR (pg_catalog.pg_identify_object('pg_catalog.pg_constraint'::pg_catalog.regclass, k.oid, 0)).identity IS NULL
                             THEN (1 OPERATOR(pg_catalog./) COALESCE(pg_catalog.length((pg_catalog.pg_identify_object('pg_catalog.pg_constraint'::pg_catalog.regclass, k.oid, 0)).identity), 0))::pg_catalog.text
                           ELSE (pg_catalog.pg_identify_object('pg_catalog.pg_constraint'::pg_catalog.regclass, k.oid, 0)).identity
                         END,
                         CASE
                           WHEN k.contype IS NULL THEN (1 OPERATOR(pg_catalog./) COALESCE(pg_catalog.length(k.contype::pg_catalog.text), 0))::pg_catalog.text
                           ELSE k.contype::pg_catalog.text
                         END,
                         x.ident, t.tgtype,
                         CASE
                           WHEN (pg_catalog.pg_identify_object('pg_catalog.pg_proc'::pg_catalog.regclass, t.tgfoid, 0)).identity IS NULL
                             THEN (1 OPERATOR(pg_catalog./) COALESCE(pg_catalog.length((pg_catalog.pg_identify_object('pg_catalog.pg_proc'::pg_catalog.regclass, t.tgfoid, 0)).identity), 0))::pg_catalog.text
                           ELSE (pg_catalog.pg_identify_object('pg_catalog.pg_proc'::pg_catalog.regclass, t.tgfoid, 0)).identity
                         END,
                         t.tgenabled)
FROM pg_catalog.pg_trigger AS t JOIN rel AS x ON x.oid OPERATOR(pg_catalog.=) t.tgrelid
LEFT JOIN pg_catalog.pg_constraint AS k ON k.oid OPERATOR(pg_catalog.=) t.tgconstraint
WHERE x.is_user AND t.tgisinternal
UNION ALL
-- item 19: rewrite rules on user tables
SELECT pg_catalog.format('rule|%L|%L', w.rulename, x.ident)
FROM pg_catalog.pg_rewrite AS w JOIN rel AS x ON x.oid OPERATOR(pg_catalog.=) w.ev_class
WHERE x.is_user
UNION ALL
-- item 20: pg_auth_members, every row, by names
SELECT pg_catalog.format('membership|%L|%L|%L|%s|%s|%s', COALESCE(rr.name, '?'), COALESCE(rm.name, '?'), COALESCE(rg.name, '?'),
                         m.admin_option, m.inherit_option, m.set_option)
FROM pg_catalog.pg_auth_members AS m
LEFT JOIN ro AS rr ON rr.oid OPERATOR(pg_catalog.=) m.roleid
LEFT JOIN ro AS rm ON rm.oid OPERATOR(pg_catalog.=) m.member
LEFT JOIN ro AS rg ON rg.oid OPERATOR(pg_catalog.=) m.grantor
UNION ALL
-- item 21: role attributes of every role in scope; has_password is the only value derived from rolpassword
SELECT pg_catalog.format('role|%L|%s|%s|%s|%s|%s|%s|%s|%s|%L|%s', s.name, g.rolsuper, g.rolinherit, g.rolcreaterole,
                         g.rolcreatedb, g.rolcanlogin, g.rolreplication, g.rolbypassrls, g.rolconnlimit, g.rolvaliduntil,
                         (a.rolpassword IS NOT NULL))
FROM scope AS s
JOIN pg_catalog.pg_roles AS g ON g.oid OPERATOR(pg_catalog.=) s.oid
JOIN pg_catalog.pg_authid AS a ON a.oid OPERATOR(pg_catalog.=) s.oid
UNION ALL
-- item 22: pg_db_role_setting, typed database and role fields; a legal name `all` cannot select the global branch
SELECT pg_catalog.format('db-role-setting|%L|%L|%L',
                         CASE
                           WHEN t.setdatabase OPERATOR(pg_catalog.=) 0 THEN 'all-databases'
                           WHEN d.datname IS NULL THEN (1 OPERATOR(pg_catalog./) COALESCE(pg_catalog.length(d.datname::pg_catalog.text), 0))::pg_catalog.text
                           ELSE pg_catalog.format('database:%I', d.datname)
                         END,
                         CASE
                           WHEN t.setrole OPERATOR(pg_catalog.=) 0 THEN 'all-roles'
                           WHEN r.name IS NULL THEN (1 OPERATOR(pg_catalog./) COALESCE(pg_catalog.length(r.name), 0))::pg_catalog.text
                           ELSE pg_catalog.format('role:%I', r.name)
                         END,
                         (SELECT pg_catalog.array_agg(c ORDER BY c COLLATE pg_catalog."C") FROM pg_catalog.unnest(t.setconfig) AS c))
FROM pg_catalog.pg_db_role_setting AS t
LEFT JOIN pg_catalog.pg_database AS d ON d.oid OPERATOR(pg_catalog.=) t.setdatabase AND t.setdatabase OPERATOR(pg_catalog.<>) 0
LEFT JOIN ro AS r ON r.oid OPERATOR(pg_catalog.=) t.setrole AND t.setrole OPERATOR(pg_catalog.<>) 0
UNION ALL
-- item 23: built-in objects with a non-default ACL (their entries appear through the ACL rows)
SELECT pg_catalog.format('%s|%L', o.kind, o.ident) FROM sysobj AS o
UNION ALL
-- every ACL in scope, as sorted aclexplode() rows (grantor, grantee, privilege, is_grantable), by names (S5.2)
SELECT pg_catalog.format('acl|%s|%L|%L|%L|%L|%s', z.kind, z.ident, COALESCE(gr.name, '?'), COALESCE(ge.name, '?'), z.privilege, z.grantable)
FROM aclrows AS z
LEFT JOIN ro AS gr ON gr.oid OPERATOR(pg_catalog.=) z.grantor
LEFT JOIN ro AS ge ON ge.oid OPERATOR(pg_catalog.=) z.grantee
) AS d
  )
SELECT line FROM (
  SELECT pg_catalog.format('d-cat-hash|%s', d.digest) AS line FROM dcat AS d
  UNION ALL
  SELECT pg_catalog.format('class-table|%s|%s|%s|%s', c.relname, k.cls, p.priv,
           CASE WHEN pg_catalog.has_table_privilege(b.runtime, c.oid, p.priv) THEN 't' ELSE 'f' END)
  FROM classes AS k
  JOIN pg_catalog.pg_class AS c ON c.relname OPERATOR(pg_catalog.=) k.tbl
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace
  CROSS JOIN bind AS b
  CROSS JOIN (VALUES ('SELECT'), ('INSERT'), ('UPDATE'), ('DELETE'), ('TRUNCATE'), ('REFERENCES'), ('TRIGGER')) AS p(priv)
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND c.relkind OPERATOR(pg_catalog.=) ANY (ARRAY['r', 'p']::pg_catalog."char"[])
  UNION ALL
  SELECT pg_catalog.format('class-column|%s|%s|%s|%s', c.relname, a.attname, p.priv,
           CASE WHEN pg_catalog.has_column_privilege(b.runtime, c.oid, a.attnum, p.priv) THEN 't' ELSE 'f' END)
  FROM classes AS k
  JOIN pg_catalog.pg_class AS c ON c.relname OPERATOR(pg_catalog.=) k.tbl
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace
  JOIN pg_catalog.pg_attribute AS a ON a.attrelid OPERATOR(pg_catalog.=) c.oid
  CROSS JOIN bind AS b
  CROSS JOIN (VALUES ('SELECT'), ('INSERT'), ('UPDATE'), ('REFERENCES')) AS p(priv)
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND c.relkind OPERATOR(pg_catalog.=) ANY (ARRAY['r', 'p']::pg_catalog."char"[])
    AND a.attnum OPERATOR(pg_catalog.>) 0 AND NOT a.attisdropped
  UNION ALL
  SELECT pg_catalog.format('class-sequence|%s|%s|%s', c.relname, p.priv,
           CASE WHEN pg_catalog.has_sequence_privilege(b.runtime, c.oid, p.priv) THEN 't' ELSE 'f' END)
  FROM pg_catalog.pg_class AS c
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace
  CROSS JOIN bind AS b
  CROSS JOIN (VALUES ('USAGE'), ('SELECT'), ('UPDATE')) AS p(priv)
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND c.relkind OPERATOR(pg_catalog.=) 'S'
  UNION ALL
  SELECT pg_catalog.format('class-function|%s|EXECUTE|%s',
           (pg_catalog.pg_identify_object('pg_catalog.pg_proc'::pg_catalog.regclass, p.oid, 0)).identity,
           CASE WHEN pg_catalog.has_function_privilege(b.runtime, p.oid, 'EXECUTE') THEN 't' ELSE 'f' END)
  FROM pg_catalog.pg_proc AS p
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) p.pronamespace
  CROSS JOIN bind AS b
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public'
  UNION ALL
  SELECT pg_catalog.format('drift|table|%s|%s|expected|%s|actual|%s', c.relname, p.priv,
           CASE WHEN e.ok THEN 't' ELSE 'f' END,
           CASE WHEN pg_catalog.has_table_privilege(b.runtime, c.oid, p.priv) THEN 't' ELSE 'f' END)
  FROM classes AS k
  JOIN pg_catalog.pg_class AS c ON c.relname OPERATOR(pg_catalog.=) k.tbl
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace
  CROSS JOIN bind AS b
  CROSS JOIN (VALUES ('SELECT'), ('INSERT'), ('UPDATE'), ('DELETE'), ('TRUNCATE'), ('REFERENCES'), ('TRIGGER')) AS p(priv)
  CROSS JOIN LATERAL (
    SELECT CASE
      WHEN p.priv OPERATOR(pg_catalog.=) 'SELECT' THEN true
      WHEN k.cls OPERATOR(pg_catalog.=) 'FULL_DML' AND p.priv OPERATOR(pg_catalog.=) ANY (ARRAY['INSERT', 'UPDATE', 'DELETE']::pg_catalog.text[]) THEN true
      WHEN k.cls OPERATOR(pg_catalog.=) 'APPEND_ONLY' AND p.priv OPERATOR(pg_catalog.=) 'INSERT' THEN true
      WHEN k.cls OPERATOR(pg_catalog.=) 'APPEND_ONLY_WITH_COLUMNS' AND p.priv OPERATOR(pg_catalog.=) 'INSERT' THEN true
      ELSE false
    END AS ok
  ) AS e
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND c.relkind OPERATOR(pg_catalog.=) ANY (ARRAY['r', 'p']::pg_catalog."char"[])
    AND pg_catalog.has_table_privilege(b.runtime, c.oid, p.priv) OPERATOR(pg_catalog.<>) e.ok
  UNION ALL
  SELECT pg_catalog.format('drift|col|%s|%s|%s|expected|%s|actual|%s', c.relname, a.attname, p.priv,
           CASE WHEN e.ok THEN 't' ELSE 'f' END,
           CASE WHEN pg_catalog.has_column_privilege(b.runtime, c.oid, a.attnum, p.priv) THEN 't' ELSE 'f' END)
  FROM classes AS k
  JOIN pg_catalog.pg_class AS c ON c.relname OPERATOR(pg_catalog.=) k.tbl
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace
  JOIN pg_catalog.pg_attribute AS a ON a.attrelid OPERATOR(pg_catalog.=) c.oid
  CROSS JOIN bind AS b
  CROSS JOIN (VALUES ('SELECT'), ('INSERT'), ('UPDATE'), ('REFERENCES')) AS p(priv)
  CROSS JOIN LATERAL (
    SELECT CASE
      WHEN p.priv OPERATOR(pg_catalog.=) 'SELECT' THEN true
      WHEN p.priv OPERATOR(pg_catalog.=) 'INSERT' AND k.cls OPERATOR(pg_catalog.=) ANY (ARRAY['FULL_DML', 'APPEND_ONLY', 'APPEND_ONLY_WITH_COLUMNS']::pg_catalog.text[]) THEN true
      WHEN p.priv OPERATOR(pg_catalog.=) 'UPDATE' AND k.cls OPERATOR(pg_catalog.=) 'FULL_DML' THEN true
      WHEN p.priv OPERATOR(pg_catalog.=) 'UPDATE' AND k.cls OPERATOR(pg_catalog.=) 'APPEND_ONLY_WITH_COLUMNS'
           AND a.attname OPERATOR(pg_catalog.=) ANY (pg_catalog.string_to_array(k.cols, ',')) THEN true
      ELSE false
    END AS ok
  ) AS e
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND c.relkind OPERATOR(pg_catalog.=) ANY (ARRAY['r', 'p']::pg_catalog."char"[])
    AND a.attnum OPERATOR(pg_catalog.>) 0 AND NOT a.attisdropped
    AND pg_catalog.has_column_privilege(b.runtime, c.oid, a.attnum, p.priv) OPERATOR(pg_catalog.<>) e.ok
  UNION ALL
  SELECT pg_catalog.format('drift|seq|%s|%s|expected|%s|actual|%s', c.relname, p.priv,
           CASE WHEN e.ok THEN 't' ELSE 'f' END,
           CASE WHEN pg_catalog.has_sequence_privilege(b.runtime, c.oid, p.priv) THEN 't' ELSE 'f' END)
  FROM pg_catalog.pg_class AS c
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace
  CROSS JOIN bind AS b
  CROSS JOIN (VALUES ('USAGE'), ('SELECT'), ('UPDATE')) AS p(priv)
  CROSS JOIN LATERAL (
    SELECT (p.priv OPERATOR(pg_catalog.=) ANY (ARRAY['USAGE', 'SELECT']::pg_catalog.text[])) AS ok
  ) AS e
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND c.relkind OPERATOR(pg_catalog.=) 'S'
    AND pg_catalog.has_sequence_privilege(b.runtime, c.oid, p.priv) OPERATOR(pg_catalog.<>) e.ok
  UNION ALL
  SELECT pg_catalog.format('drift|fn|%s|EXECUTE|expected|f|actual|t',
           (pg_catalog.pg_identify_object('pg_catalog.pg_proc'::pg_catalog.regclass, p.oid, 0)).identity)
  FROM pg_catalog.pg_proc AS p
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) p.pronamespace
  CROSS JOIN bind AS b
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND p.prosecdef
    AND pg_catalog.has_function_privilege(b.runtime, p.oid, 'EXECUTE')
  UNION ALL
  SELECT pg_catalog.format('class-expect|%s|%s|%s', k.tbl, k.cls, k.cols) FROM classes AS k
  UNION ALL
  SELECT pg_catalog.format('class-upd-col|%s|%s', u.tbl, u.col) FROM upd_cols AS u
  UNION ALL
  SELECT pg_catalog.format('class-missing|%s', k.tbl)
  FROM classes AS k
  WHERE NOT EXISTS (
    SELECT 1 FROM pg_catalog.pg_class AS c
    JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace
    WHERE n.nspname OPERATOR(pg_catalog.=) 'public' AND c.relname OPERATOR(pg_catalog.=) k.tbl
      AND c.relkind OPERATOR(pg_catalog.=) ANY (ARRAY['r', 'p']::pg_catalog."char"[])
  )
  UNION ALL
  SELECT pg_catalog.format('rule245|runtime-owned|%s', pg_catalog.count(*)::pg_catalog.text)
  FROM pg_catalog.pg_shdepend AS d
  JOIN pg_catalog.pg_roles AS r ON r.oid OPERATOR(pg_catalog.=) d.refobjid
  CROSS JOIN bind AS b
  WHERE r.rolname OPERATOR(pg_catalog.=) b.runtime AND d.deptype OPERATOR(pg_catalog.=) 'o'
  UNION ALL
  SELECT pg_catalog.format('rule245|runtime-member-of-owner|%s',
           CASE WHEN pg_catalog.pg_has_role(b.runtime, b.owner, 'MEMBER') THEN 't' ELSE 'f' END)
  FROM bind AS b
  UNION ALL
  SELECT pg_catalog.format('rule245|append-only-write|%s|%s|%s', c.relname, p.priv,
           CASE WHEN pg_catalog.has_table_privilege(b.runtime, c.oid, p.priv) THEN '1' ELSE '0' END)
  FROM classes AS k
  JOIN pg_catalog.pg_class AS c ON c.relname OPERATOR(pg_catalog.=) k.tbl
  JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) c.relnamespace
  CROSS JOIN bind AS b
  CROSS JOIN (VALUES ('UPDATE'), ('DELETE'), ('TRUNCATE')) AS p(priv)
  WHERE n.nspname OPERATOR(pg_catalog.=) 'public'
    AND k.cls OPERATOR(pg_catalog.=) ANY (ARRAY['APPEND_ONLY', 'APPEND_ONLY_WITH_COLUMNS']::pg_catalog.text[])
  UNION ALL
  SELECT pg_catalog.format('rule245|guard-trigger|%s|%s|%s', g.tgname, COALESCE(c.relname, ''), COALESCE(t.tgenabled::pg_catalog.text, 'missing'))
  FROM (VALUES ('sys_audit_logs_append_only'), ('sys_audit_logs_append_only_trunc'), ('sys_enforcement_switch_branches_guard'), ('sys_enforcement_switch_branches_guard_trunc'), ('sys_enforcement_switches_guard'), ('sys_enforcement_switches_guard_trunc'), ('trx_clinic_visits_previsit_consent_insert_guard'), ('trx_clinic_visits_registration_consent_delete_guard'), ('trx_clinic_visits_registration_consent_link_guard'), ('trx_inventory_movements_ledger_guard'), ('trx_inventory_movements_ledger_guard_trunc'), ('trx_lab_order_status_logs_append_only'), ('trx_lab_order_status_logs_append_only_trunc'), ('trx_prpcr_no_truncate'), ('trx_prpcr_no_update_delete'), ('trx_rme_amendments_guard'), ('trx_rme_amendments_guard_truncate'), ('trx_rme_billing_dispute_events_append_only'), ('trx_rme_billing_dispute_events_append_only_trunc'), ('trx_rme_invoice_correction_events_append_only'), ('trx_rme_invoice_correction_events_append_only_trunc'), ('trx_rme_overpayment_obligation_events_append_only'), ('trx_rme_overpayment_obligation_events_append_only_trunc'), ('trx_rme_record_versions_immutable'), ('trx_rme_record_versions_no_truncate'), ('trx_rme_refund_request_events_append_only'), ('trx_rme_refund_request_events_append_only_trunc'), ('trx_rme_refund_settlement_events_append_only'), ('trx_rme_refund_settlement_events_append_only_trunc'), ('trx_rme_registration_consents_guard'), ('trx_rme_registration_consents_guard_trunc')) AS g(tgname)
  LEFT JOIN pg_catalog.pg_trigger AS t ON t.tgname OPERATOR(pg_catalog.=) g.tgname AND NOT t.tgisinternal
  LEFT JOIN pg_catalog.pg_class AS c ON c.oid OPERATOR(pg_catalog.=) t.tgrelid
  UNION ALL
  SELECT pg_catalog.format('rule245|elevated-role|%s|%s|%s|%s|%s|%s', r.rolname,
           CASE WHEN r.rolsuper THEN 't' ELSE 'f' END,
           CASE WHEN r.rolcreatedb THEN 't' ELSE 'f' END,
           CASE WHEN r.rolcreaterole THEN 't' ELSE 'f' END,
           CASE WHEN r.rolbypassrls THEN 't' ELSE 'f' END,
           CASE WHEN r.rolreplication THEN 't' ELSE 'f' END)
  FROM pg_catalog.pg_roles AS r
  CROSS JOIN bind AS b
  WHERE r.rolname OPERATOR(pg_catalog.<>) b.bootstrap
    AND (r.rolsuper OR r.rolcreatedb OR r.rolcreaterole OR r.rolbypassrls OR r.rolreplication)
  UNION ALL
  SELECT pg_catalog.format('rule245|elevated-count|%s', pg_catalog.count(*)::pg_catalog.text)
  FROM pg_catalog.pg_roles AS r
  CROSS JOIN bind AS b
  WHERE r.rolname OPERATOR(pg_catalog.<>) b.bootstrap
    AND (r.rolsuper OR r.rolcreatedb OR r.rolcreaterole OR r.rolbypassrls OR r.rolreplication)
  UNION ALL
  SELECT pg_catalog.format('rule245|database-owner|%s', pg_catalog.pg_get_userbyid(d.datdba))
  FROM pg_catalog.pg_database AS d
  WHERE d.datname OPERATOR(pg_catalog.=) pg_catalog.current_database()
  UNION ALL
  SELECT 'a21|membership|pg_read_all_stats|' OPERATOR(pg_catalog.||)
           CASE WHEN pg_catalog.pg_has_role(b.runtime, 'pg_read_all_stats', 'MEMBER') THEN 't' ELSE 'f' END
           OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||)
           COALESCE((
             SELECT CASE WHEN m.inherit_option THEN 't' ELSE 'f' END
             FROM pg_catalog.pg_auth_members AS m
             JOIN pg_catalog.pg_roles AS r ON r.oid OPERATOR(pg_catalog.=) m.roleid
             JOIN pg_catalog.pg_roles AS u ON u.oid OPERATOR(pg_catalog.=) m.member
             WHERE r.rolname OPERATOR(pg_catalog.=) 'pg_read_all_stats' AND u.rolname OPERATOR(pg_catalog.=) b.runtime
           ), '')
           OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||)
           COALESCE((
             SELECT CASE WHEN m.admin_option THEN 't' ELSE 'f' END
             FROM pg_catalog.pg_auth_members AS m
             JOIN pg_catalog.pg_roles AS r ON r.oid OPERATOR(pg_catalog.=) m.roleid
             JOIN pg_catalog.pg_roles AS u ON u.oid OPERATOR(pg_catalog.=) m.member
             WHERE r.rolname OPERATOR(pg_catalog.=) 'pg_read_all_stats' AND u.rolname OPERATOR(pg_catalog.=) b.runtime
           ), '')
  FROM bind AS b
  UNION ALL
  SELECT 'a21|membership|pg_read_all_settings|' OPERATOR(pg_catalog.||)
           CASE WHEN pg_catalog.pg_has_role(b.runtime, 'pg_read_all_settings', 'MEMBER') THEN 't' ELSE 'f' END
           OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||)
           COALESCE((
             SELECT CASE WHEN m.inherit_option THEN 't' ELSE 'f' END
             FROM pg_catalog.pg_auth_members AS m
             JOIN pg_catalog.pg_roles AS r ON r.oid OPERATOR(pg_catalog.=) m.roleid
             JOIN pg_catalog.pg_roles AS u ON u.oid OPERATOR(pg_catalog.=) m.member
             WHERE r.rolname OPERATOR(pg_catalog.=) 'pg_read_all_settings' AND u.rolname OPERATOR(pg_catalog.=) b.runtime
           ), '')
           OPERATOR(pg_catalog.||) '|' OPERATOR(pg_catalog.||)
           COALESCE((
             SELECT CASE WHEN m.admin_option THEN 't' ELSE 'f' END
             FROM pg_catalog.pg_auth_members AS m
             JOIN pg_catalog.pg_roles AS r ON r.oid OPERATOR(pg_catalog.=) m.roleid
             JOIN pg_catalog.pg_roles AS u ON u.oid OPERATOR(pg_catalog.=) m.member
             WHERE r.rolname OPERATOR(pg_catalog.=) 'pg_read_all_settings' AND u.rolname OPERATOR(pg_catalog.=) b.runtime
           ), '')
  FROM bind AS b
  UNION ALL
  SELECT pg_catalog.format('a21|guard-search-path|%s|%s', g.proname, COALESCE(pg_catalog.array_to_string(p.proconfig, ','), 'missing'))
  FROM (VALUES ('dms_append_only_guard'), ('dms_enforcement_switch_branch_guard'), ('dms_enforcement_switch_guard'), ('dms_inventory_ledger_guard'), ('dms_previsit_consent_insert_guard'), ('dms_previsit_consent_link_guard'), ('dms_registration_consent_guard'), ('trx_prpcr_refuse_change'), ('trx_rme_amendments_guard'), ('trx_rme_record_versions_immutable')) AS g(proname)
  LEFT JOIN pg_catalog.pg_proc AS p ON p.proname OPERATOR(pg_catalog.=) g.proname
  LEFT JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) p.pronamespace AND n.nspname OPERATOR(pg_catalog.=) 'public'
  UNION ALL
  SELECT pg_catalog.format('a21|other-db-public-connect|%s|%s', d.datname,
           CASE WHEN pg_catalog.has_database_privilege('public', d.oid, 'CONNECT') THEN 't' ELSE 'f' END)
  FROM pg_catalog.pg_database AS d
  WHERE d.datname OPERATOR(pg_catalog.<>) pg_catalog.current_database()
  UNION ALL
  SELECT pg_catalog.format('a21|other-db-public-temp|%s|%s', d.datname,
           CASE WHEN pg_catalog.has_database_privilege('public', d.oid, 'TEMPORARY') THEN 't' ELSE 'f' END)
  FROM pg_catalog.pg_database AS d
  WHERE d.datname OPERATOR(pg_catalog.<>) pg_catalog.current_database()
  UNION ALL
  SELECT pg_catalog.format('a21|pg-stat-statements-schema|%s', COALESCE((
    SELECT n.nspname FROM pg_catalog.pg_extension AS e
    JOIN pg_catalog.pg_namespace AS n ON n.oid OPERATOR(pg_catalog.=) e.extnamespace
    WHERE e.extname OPERATOR(pg_catalog.=) 'pg_stat_statements'
  ), ''))
  UNION ALL
  SELECT pg_catalog.format('a21|pg-stat-statements-member|%s',
           (pg_catalog.pg_identify_object(d.classid, d.objid, d.objsubid)).identity)
  FROM pg_catalog.pg_depend AS d
  JOIN pg_catalog.pg_extension AS e ON e.oid OPERATOR(pg_catalog.=) d.refobjid
  WHERE e.extname OPERATOR(pg_catalog.=) 'pg_stat_statements'
    AND d.refclassid OPERATOR(pg_catalog.=) 'pg_catalog.pg_extension'::pg_catalog.regclass
    AND d.deptype OPERATOR(pg_catalog.=) 'e'
  UNION ALL
  SELECT pg_catalog.format('default-acl-count|%s', pg_catalog.count(*)::pg_catalog.text)
  FROM pg_catalog.pg_default_acl
) AS q
) AS d ORDER BY d.line COLLATE pg_catalog."C";
