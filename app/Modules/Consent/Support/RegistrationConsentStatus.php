<?php

namespace App\Modules\Consent\Support;

/**
 * RME-PREVISIT-CONSENT-GATE-1 PR-C (68jx §2) — the server-decided status of a
 * patient's General Consent for today at one branch.
 *
 * Carries no identity number and no signature reference: it is safe to render
 * to every account that may see the status (CG-11, OD-PVC-10).
 */
final class RegistrationConsentStatus
{
    /** No General Consent of this patient at this branch. */
    public const NONE = 'NONE';

    /** Signed today at this branch, not voided, not used, still valid: registration may use it. */
    public const VALID_UNUSED = 'VALID_UNUSED';

    /** The latest consent was consumed by a visit; a new registration needs a new consent (P1). */
    public const USED = 'USED';

    /** The latest consent was voided (supervised). */
    public const VOIDED = 'VOIDED';

    /** The latest consent was never used and its clinical day is over. */
    public const LAPSED = 'LAPSED';

    public const STATES = [self::NONE, self::VALID_UNUSED, self::USED, self::VOIDED, self::LAPSED];

    /** 68jx §2 — the exact refusal text of a registration blocked for want of a consent. */
    public const BLOCKED_MESSAGE = 'Pendaftaran kunjungan tidak dapat dilakukan karena pasien belum menandatangani formulir persetujuan yang diwajibkan.';

    /**
     * 68jo AM-1 — while the Owner switch is SUSPENDED every registration is
     * refused, consent or not; the consent message above would then be untrue.
     */
    public const SUSPENDED_MESSAGE = 'Pendaftaran kunjungan sedang dihentikan sementara oleh pemilik sistem. Tidak ada kunjungan yang dapat didaftarkan saat ini.';

    public function __construct(
        public readonly string $state,
        public readonly ?int $consentId,
        public readonly ?string $consentNumber,
        public readonly ?string $signedAtWita,
        public readonly ?string $validUntilWita,
        public readonly ?string $templateVersion,
        public readonly ?string $consenterRelationship,
        public readonly bool $gateEnforced,
        public readonly ?string $blockedMessage,
    ) {}

    public function isUsable(): bool
    {
        return $this->state === self::VALID_UNUSED;
    }
}
