<?php

namespace App\Modules\Consent\Exceptions;

use App\Modules\ClinicVisit\Models\ClinicVisit;
use App\Modules\Consent\Support\RegistrationConsentStatus;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

/**
 * RME-PREVISIT-CONSENT-GATE-1 PR-C — the database guard's refusals (PR-B,
 * SQLSTATE DMG01–DMG07) and the one-consent-one-visit UNIQUE violation, turned
 * into an Indonesian ValidationException on `registration_consent_id`. DMG07
 * (a hard delete of a visit that consumed a consent, PR-B review L-1) was added
 * to PR-B after PR-C branched; the integration maps it with the model's own
 * message, so no guard refusal reaches a caller as raw database text.
 *
 * The application refuses first; reaching one of these means the database
 * caught what the service did not (a race, or a bypass writer — a stop
 * condition of 68jn C). The message never carries the database text, an id or
 * a patient detail.
 */
final class RegistrationConsentDatabaseRefusal
{
    public const FIELD = 'registration_consent_id';

    public const UNIQUE_INDEX = 'trx_clinic_visits_registration_consent_unique';

    public const MESSAGE_USED = 'Persetujuan Umum ini sudah dipakai untuk kunjungan lain. Setiap kunjungan memerlukan Persetujuan Umum baru.';

    public const MESSAGE_LINK_IMMUTABLE = 'Persetujuan Umum sebuah kunjungan tidak dapat diganti.';

    public const MESSAGE_EVIDENCE_IMMUTABLE = 'Persetujuan Umum yang sudah ditandatangani tidak dapat diubah atau dihapus.';

    public const MESSAGE_PATIENT_IMMUTABLE = 'Pasien pada Persetujuan Umum hanya dapat berubah melalui penggabungan pasien yang sah.';

    public const MESSAGE_SWITCH = 'Status penegakan Persetujuan Umum tidak dapat diubah dengan cara ini.';

    /** @var array<string, string> SQLSTATE => message */
    private const MESSAGES = [
        'DMG01' => RegistrationConsentStatus::SUSPENDED_MESSAGE,
        'DMG02' => RegistrationConsentStatus::BLOCKED_MESSAGE,
        'DMG03' => self::MESSAGE_LINK_IMMUTABLE,
        'DMG04' => self::MESSAGE_EVIDENCE_IMMUTABLE,
        'DMG05' => self::MESSAGE_PATIENT_IMMUTABLE,
        'DMG06' => self::MESSAGE_SWITCH,
        'DMG07' => ClinicVisit::MESSAGE_LINKED_HARD_DELETE,
    ];

    private function __construct() {}

    public static function sqlState(QueryException $exception): string
    {
        return (string) ($exception->errorInfo[0] ?? $exception->getCode());
    }

    /** The mapped refusal, or null when the exception is not one of the gate's. */
    public static function from(QueryException $exception): ?ValidationException
    {
        $state = self::sqlState($exception);

        if (isset(self::MESSAGES[$state])) {
            return ValidationException::withMessages([self::FIELD => self::MESSAGES[$state]]);
        }

        if ($state === '23505' && str_contains($exception->getMessage(), self::UNIQUE_INDEX)) {
            return ValidationException::withMessages([self::FIELD => self::MESSAGE_USED]);
        }

        return null;
    }
}
