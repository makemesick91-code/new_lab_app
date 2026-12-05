<?php

namespace App\Modules\Consent\Models;

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Patient\Models\Patient;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * RME-PREVISIT-CONSENT-GATE-1 PR-C — a signed PERSETUJUAN UMUM (pre-visit
 * General Consent), 68jl §4.2, 68jm §3.
 *
 * Clinical and legal evidence, written once by RmeRegistrationConsentService and
 * never edited: the database guard (PR-B, dms_registration_consent_guard)
 * refuses DELETE, TRUNCATE and every UPDATE except the one-time void, updated_at
 * and a patient merge's re-pointing of patient_id. There is no update path in the
 * service and no soft delete. A visit consumes at most one consent
 * (trx_clinic_visits.registration_consent_id, partial UNIQUE).
 *
 * Timestamps (signed_at, valid_until, voided_at) are UTC wall-clock values; the
 * clinical day of a signing comes from ClinicalClock (CG-12).
 */
class RmeRegistrationConsent extends Model
{
    protected $table = 'trx_rme_registration_consents';

    /** The void columns are deliberately absent: a void is written only through forceFill() in the service. */
    protected $fillable = [
        'consent_number',
        'branch_id',
        'patient_id',
        'template_code',
        'template_version',
        'content_snapshot',
        'consenter_relationship',
        'consenter_name',
        'consenter_age',
        'consenter_gender',
        'consenter_address',
        'consenter_identity_number',
        'patient_name_snapshot',
        'patient_birth_date_snapshot',
        'patient_age_snapshot',
        'patient_gender_snapshot',
        'patient_identity_number_masked_snapshot',
        'medical_record_number_snapshot',
        'signature_path',
        'signature_sha256',
        'document_sha256',
        'signed_at',
        'signed_by',
        'capture_device_id',
        'valid_until',
    ];

    /**
     * CG-11 / OD-PVC-10 — the signer's identity number, the storage key of the
     * signature and the evidence digests never leave through incidental
     * serialisation (JSON, logs, array dumps). Readers ask the service.
     */
    protected $hidden = [
        'consenter_identity_number',
        'signature_path',
        'signature_sha256',
        'document_sha256',
        'content_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'branch_id' => 'integer',
            'patient_id' => 'integer',
            'signed_by' => 'integer',
            'capture_device_id' => 'integer',
            'voided_by' => 'integer',
            'content_snapshot' => 'array',
            'patient_birth_date_snapshot' => 'date',
            'signed_at' => 'datetime',
            'valid_until' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'patient_id');
    }

    public function signer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by');
    }

    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    /** The visit that consumed this consent (P1: at most one), soft-deleted visits included. */
    public function visit(): HasOne
    {
        return $this->hasOne(ClinicVisit::class, 'registration_consent_id')->withTrashed();
    }
}
