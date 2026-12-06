<?php

namespace App\Modules\ClinicVisit\Models;

use App\Models\User;
use App\Modules\Branch\Models\Branch;
use App\Modules\Clinic\Models\Clinic;
use App\Modules\ClinicRoom\Models\ClinicRoom;
use App\Modules\Consent\Models\RmeRegistrationConsent;
use App\Modules\Consent\Models\RmeVisitConsent;
use App\Modules\Doctor\Models\Doctor;
use App\Modules\MedicalRecord\Models\MedicalRecord;
use App\Modules\Odontogram\Models\Odontogram;
use App\Modules\Patient\Models\Patient;
use App\Modules\Prescription\Models\RmePrescription;
use App\Modules\RME\Models\PatientDoctorAssignment;
use App\Modules\RmeInvoice\Models\RmeInvoice;
use App\Modules\Treatment\Models\Treatment;
use Database\Factories\ClinicVisitFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;

class ClinicVisit extends Model
{
    use HasFactory, SoftDeletes;

    public const STATUS_REGISTERED = 'registered';

    public const STATUS_WAITING = 'waiting';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_CASHIER_PENDING = 'cashier_pending';

    public const STATUSES = [
        self::STATUS_REGISTERED,
        self::STATUS_WAITING,
        self::STATUS_IN_PROGRESS,
        self::STATUS_CASHIER_PENDING,
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
    ];

    /**
     * Sprint 62.1 — Doctor → Cashier completion gate.
     * `in_progress` may only advance to `cashier_pending` ("Selesai Pemeriksaan"),
     * never directly to `completed`. `completed` ("Selesai Visit") is reachable
     * ONLY from `cashier_pending`, and in practice only via RmePaymentService once
     * the invoice is settled — the doctor can never mark a visit fully completed.
     */
    public const VALID_TRANSITIONS = [
        self::STATUS_REGISTERED => [self::STATUS_WAITING, self::STATUS_CANCELLED],
        self::STATUS_WAITING => [self::STATUS_IN_PROGRESS, self::STATUS_CANCELLED],
        self::STATUS_IN_PROGRESS => [self::STATUS_CASHIER_PENDING, self::STATUS_CANCELLED],
        self::STATUS_CASHIER_PENDING => [self::STATUS_COMPLETED],
        self::STATUS_COMPLETED => [],
        self::STATUS_CANCELLED => [],
    ];

    public const VISIT_TYPE_NEW = 'new';

    public const VISIT_TYPE_CONTROL = 'control';

    public const VISIT_TYPE_CONTINUED_TREATMENT = 'continued_treatment';

    public const VISIT_TYPE_EMERGENCY = 'emergency';

    public const VISIT_TYPES = [
        self::VISIT_TYPE_NEW,
        self::VISIT_TYPE_CONTROL,
        self::VISIT_TYPE_CONTINUED_TREATMENT,
        self::VISIT_TYPE_EMERGENCY,
    ];

    public const FOLLOW_UP_VISIT_TYPES = [
        self::VISIT_TYPE_CONTROL,
        self::VISIT_TYPE_CONTINUED_TREATMENT,
    ];

    /**
     * Hotfix Sprint 60.8 — statuses in the "before doctor examination" window.
     * A visit in one of these statuses must have an assigned treatment room
     * before the doctor may open/continue examination input (RM / odontogram).
     * cashier_pending and the terminal statuses are past examination and are
     * intentionally exempt so post-exam editing (Sprint 59) is never blocked.
     */
    public const PRE_EXAM_STATUSES = [
        self::STATUS_REGISTERED,
        self::STATUS_WAITING,
        self::STATUS_IN_PROGRESS,
    ];

    protected $table = 'trx_clinic_visits';

    protected $fillable = [
        'visit_number', 'branch_id', 'clinic_id', 'patient_id', 'doctor_id',
        'clinic_room_id', 'visit_date', 'queue_number', 'status',
        'visit_type', 'follow_up_of_visit_id',
        'chief_complaint', 'initial_treatment_id', 'initial_service_note',
        'consent_signed_by_patient', 'consent_signed_by_doctor',
        'consent_verified_at', 'consent_verified_by',
        'check_in_at', 'started_at', 'completed_at', 'cancelled_at', 'created_by',
        // RME-PREVISIT-CONSENT-GATE-1 PR-C — the General Consent the visit was
        // registered under. Written only by ClinicVisitService::create(), after
        // the consent was validated under its row lock; insert-only (the
        // database link guard refuses any later change, OD-PVC-11).
        'registration_consent_id',
    ];

    /**
     * RME-PREVISIT-CONSENT-GATE-1 PR-C (68jm OD-PVC-1 P1, PR-B risk B1) — the
     * refusal of a HARD delete of a visit that consumed a General Consent.
     *
     * The link's foreign key points from the visit to the consent, so the
     * database would let the visit row vanish, and with it the partial UNIQUE
     * entry that makes the consent single-use: the consent would become usable
     * a second time. A soft delete keeps the row (and the UNIQUE entry) and is
     * unaffected. Both hard-delete paths of Eloquent are covered: an instance
     * forceDelete() and a query forceDelete()/delete() without the soft-delete
     * scope. A raw DB::table() delete is outside Eloquent; the database layer is
     * the place for that (reported as an integration request for PR-B).
     */
    public const MESSAGE_LINKED_HARD_DELETE = 'Kunjungan yang terdaftar dengan Persetujuan Umum tidak dapat dihapus permanen.';

    public function newEloquentBuilder($query): Builder
    {
        return new class($query) extends Builder
        {
            public function forceDelete()
            {
                // forceDelete() deletes through the base query WITHOUT the global
                // scopes, so it is checked on exactly that query.
                if ((clone $this->query)->whereNotNull($this->model->qualifyColumn('registration_consent_id'))->exists()) {
                    throw new LogicException(ClinicVisit::MESSAGE_LINKED_HARD_DELETE);
                }

                return parent::forceDelete();
            }

            public function delete()
            {
                // With the soft-delete scope present, delete() is an UPDATE of
                // deleted_at; only a scope-less delete() removes rows.
                if (! isset($this->onDelete)
                    && $this->toBase()->whereNotNull($this->model->qualifyColumn('registration_consent_id'))->exists()) {
                    throw new LogicException(ClinicVisit::MESSAGE_LINKED_HARD_DELETE);
                }

                return parent::delete();
            }
        };
    }

    protected function casts(): array
    {
        return [
            'branch_id' => 'integer',
            'clinic_id' => 'integer',
            'patient_id' => 'integer',
            'doctor_id' => 'integer',
            'clinic_room_id' => 'integer',
            'queue_number' => 'integer',
            'created_by' => 'integer',
            'visit_date' => 'date',
            'check_in_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'initial_treatment_id' => 'integer',
            'follow_up_of_visit_id' => 'integer',
            'consent_signed_by_patient' => 'boolean',
            'consent_signed_by_doctor' => 'boolean',
            'consent_verified_at' => 'datetime',
            'consent_verified_by' => 'integer',
            'registration_consent_id' => 'integer',
        ];
    }

    public function consentVerifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'consent_verified_by');
    }

    /** RME-PREVISIT-CONSENT-GATE-1 PR-C — the General Consent this visit consumed (null before the gate). */
    public function registrationConsent(): BelongsTo
    {
        return $this->belongsTo(RmeRegistrationConsent::class, 'registration_consent_id');
    }

    /**
     * FIX-RME-CONSENT-WORKFLOW-PRINT-UX-2 / FIX-01 — signed consent documents
     * for this visit, newest last. A visit normally has zero or one live
     * consent; more than one row only appears when a mistaken consent was
     * voided and re-signed, because signed consent is never edited in place.
     */
    public function consents(): HasMany
    {
        return $this->hasMany(RmeVisitConsent::class, 'clinic_visit_id');
    }

    /**
     * Is there a signed, non-voided PERSETUJUAN TINDAKAN MEDIS for this visit?
     *
     * This — and ONLY this — is what the payment gate depends on. It is
     * deliberately NOT the same question as hasVerifiedConsent() below.
     */
    public function hasSignedConsentDocument(): bool
    {
        if ($this->relationLoaded('consents')) {
            return $this->consents->contains(fn (RmeVisitConsent $consent) => $consent->voided_at === null);
        }

        return $this->consents()->whereNull('voided_at')->exists();
    }

    /**
     * Does this visit have consent evidence of ANY kind?
     *
     * A display predicate, not an authorisation one. Visits settled before this
     * sprint carry only the old cashier attestation — two booleans confirming
     * that a PAPER form had been signed — and that remains a truthful historical
     * record, so a completed visit from last month must not suddenly render as
     * "no consent". New visits carry a real signed document.
     *
     * Nothing may use this to authorise a payment: the attestation booleans are
     * no longer written from any request, but they are still weaker evidence
     * than a signature, so the gate uses hasSignedConsentDocument() instead.
     */
    public function hasVerifiedConsent(): bool
    {
        if ($this->hasSignedConsentDocument()) {
            return true;
        }

        return $this->consent_signed_by_patient === true
            && $this->consent_signed_by_doctor === true;
    }

    public function hasAssignedRoom(): bool
    {
        return $this->clinic_room_id !== null;
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_CANCELLED], true);
    }

    /**
     * Hotfix Sprint 60.8 — the room-assignment gate. An active pre-examination
     * visit (registered/waiting/in_progress) must have a treatment room before
     * the doctor can start/open examination. Returns true when examination must
     * be blocked because no room has been assigned yet.
     */
    public function requiresRoomBeforeExam(): bool
    {
        return ! $this->hasAssignedRoom()
            && in_array($this->status, self::PRE_EXAM_STATUSES, true);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    public function clinicRoom(): BelongsTo
    {
        return $this->belongsTo(ClinicRoom::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function initialTreatment(): BelongsTo
    {
        return $this->belongsTo(Treatment::class, 'initial_treatment_id');
    }

    public function followUpOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'follow_up_of_visit_id');
    }

    public function parentVisit(): BelongsTo
    {
        return $this->followUpOf();
    }

    public function followUpVisits(): HasMany
    {
        return $this->hasMany(self::class, 'follow_up_of_visit_id');
    }

    public function controlVisits(): HasMany
    {
        return $this->followUpVisits()->where('visit_type', self::VISIT_TYPE_CONTROL);
    }

    public function isControlVisit(): bool
    {
        return $this->visit_type === self::VISIT_TYPE_CONTROL;
    }

    public function isNewVisit(): bool
    {
        return ($this->visit_type ?? self::VISIT_TYPE_NEW) === self::VISIT_TYPE_NEW;
    }

    public function isFollowUpVisit(): bool
    {
        return in_array($this->visit_type, self::FOLLOW_UP_VISIT_TYPES, true);
    }

    public function visitTypeLabel(): string
    {
        return match ($this->visit_type ?? self::VISIT_TYPE_NEW) {
            self::VISIT_TYPE_CONTROL => 'Kontrol',
            self::VISIT_TYPE_CONTINUED_TREATMENT => 'Lanjutan Tindakan',
            self::VISIT_TYPE_EMERGENCY => 'Emergency',
            default => 'Baru',
        };
    }

    public function medicalRecord(): HasOne
    {
        return $this->hasOne(MedicalRecord::class);
    }

    public function odontogram(): HasOne
    {
        return $this->hasOne(Odontogram::class);
    }

    public function rmePrescription(): HasOne
    {
        return $this->hasOne(RmePrescription::class, 'clinic_visit_id');
    }

    /** Sprint 66.2 — auto assignment row created from this visit (if any). */
    public function patientDoctorAssignment(): HasOne
    {
        return $this->hasOne(PatientDoctorAssignment::class, 'source_visit_id');
    }

    public function rmeInvoice(): HasOne
    {
        return $this->hasOne(RmeInvoice::class, 'clinic_visit_id')
            ->whereIn('status', [RmeInvoice::STATUS_DRAFT, RmeInvoice::STATUS_UNPAID, RmeInvoice::STATUS_PARTIAL]);
    }

    protected static function newFactory(): ClinicVisitFactory
    {
        return ClinicVisitFactory::new();
    }
}
