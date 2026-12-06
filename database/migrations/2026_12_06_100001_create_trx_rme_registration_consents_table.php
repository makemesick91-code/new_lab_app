<?php

use App\Support\Database\RuntimePrivilegeClass;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| RME-PREVISIT-CONSENT-GATE-1 PR-B (68jl §4.2, 68jm §2.4 and §3, 68jn B):
| the patient-bound pre-visit General Consent ("PERSETUJUAN UMUM").
|
| A different legal document from the per-visit treatment consent
| (trx_rme_visit_consents, PTM): it is signed at registration, before a visit
| exists, and under validity policy P1 (OD-PVC-1) one consent is consumed by
| exactly one visit (trx_clinic_visits.registration_consent_id, partial UNIQUE).
|
| A row exists only once it has been signed; its only other state is voided
| (the three void columns, set together, once). Every evidence column is
| immutable: the guard trigger (2026_12_06_100004) refuses DELETE, TRUNCATE and
| any UPDATE except the one-time void, updated_at, and patient_id inside an
| authorised patient merge or its reversal.
|
| Time: signed_at and valid_until are `timestamp without time zone` holding UTC
| wall-clock values, like every Eloquent timestamp of this application
| (config app.timezone = UTC). The clinical day of a signing is
| ((signed_at AT TIME ZONE 'UTC') AT TIME ZONE 'Asia/Makassar')::date (CG-12).
|
| Identity: the patient's identity number is stored masked only
| (patient_identity_number_masked_snapshot, CG-11). consenter_identity_number
| is the signer's number as captured; the domain model hides it and every
| rendering masks it (OD-PVC-10).
|
| Foreign keys RESTRICT on update and on delete: consent evidence never moves
| or vanishes through a parent row (the lesson of 2026_11_27_100001).
|
| Runtime class (rule 245 #6): APPEND_ONLY_WITH_COLUMNS. The runtime keeps
| UPDATE on the void columns (supervised void, row lock), on patient_id (patient
| merge) and on updated_at; the trigger narrows each of them further.
*/
return new #[RuntimePrivilegeClass('trx_rme_registration_consents', RuntimePrivilegeClass::APPEND_ONLY_WITH_COLUMNS, ['voided_at', 'voided_by', 'void_reason', 'patient_id', 'updated_at'])] class extends Migration
{
    public function up(): void
    {
        Schema::create('trx_rme_registration_consents', function (Blueprint $table) {
            $table->id();
            $table->string('consent_number', 40)->unique();
            // The registration branch, from the server authority (CG-05), never the request.
            $table->foreignId('branch_id')->constrained('mst_branches')->restrictOnUpdate()->restrictOnDelete();
            $table->foreignId('patient_id')->constrained('mst_patients')->restrictOnUpdate()->restrictOnDelete();

            // Which form was signed, and exactly what it said at that moment.
            $table->string('template_code', 64);
            $table->string('template_version', 32);
            $table->json('content_snapshot');

            // The person signing (the patient, or a guardian or family member).
            $table->string('consenter_relationship', 32);
            $table->string('consenter_name');
            $table->string('consenter_age')->nullable();
            $table->string('consenter_gender')->nullable();
            $table->text('consenter_address')->nullable();
            $table->string('consenter_identity_number')->nullable();

            // The patient, snapshotted for the document (the identity number masked only).
            $table->string('patient_name_snapshot');
            $table->date('patient_birth_date_snapshot')->nullable();
            $table->string('patient_age_snapshot')->nullable();
            $table->string('patient_gender_snapshot')->nullable();
            $table->string('patient_identity_number_masked_snapshot')->nullable();
            $table->string('medical_record_number_snapshot')->nullable();

            // Evidence. signature_sha256 is the SHA-256 of the exact stored bytes;
            // document_sha256 covers the canonical document (68jm §3, excludes patient_id).
            $table->string('signature_path');
            $table->char('signature_sha256', 64);
            $table->char('document_sha256', 64);
            $table->timestamp('signed_at');
            $table->foreignId('signed_by')->constrained('users')->restrictOnUpdate()->restrictOnDelete();
            // The enrolled front-office device, when the branch device lock bound one.
            $table->foreignId('capture_device_id')->nullable()->constrained('mst_doctor_devices')->restrictOnUpdate()->restrictOnDelete();
            $table->timestamp('valid_until');

            // Supervised void (68jn A): set once, all three together.
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnUpdate()->restrictOnDelete();
            $table->text('void_reason')->nullable();

            $table->timestamps();

            $table->index(['patient_id', 'branch_id', 'voided_at'], 'trx_rme_registration_consents_patient_branch_live_index');
            $table->index(['branch_id', 'signed_at'], 'trx_rme_registration_consents_branch_signed_index');
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                ALTER TABLE trx_rme_registration_consents
                    ADD CONSTRAINT trx_rme_registration_consents_signature_sha256_check CHECK (signature_sha256 ~ '^[0-9a-f]{64}$'),
                    ADD CONSTRAINT trx_rme_registration_consents_document_sha256_check CHECK (document_sha256 ~ '^[0-9a-f]{64}$'),
                    ADD CONSTRAINT trx_rme_registration_consents_valid_until_check CHECK (valid_until >= signed_at),
                    ADD CONSTRAINT trx_rme_registration_consents_void_check CHECK (
                        (voided_at IS NULL AND voided_by IS NULL AND void_reason IS NULL)
                        OR (voided_at IS NOT NULL AND voided_by IS NOT NULL AND void_reason IS NOT NULL AND btrim(void_reason) <> '')
                    )
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('trx_rme_registration_consents');
    }
};
