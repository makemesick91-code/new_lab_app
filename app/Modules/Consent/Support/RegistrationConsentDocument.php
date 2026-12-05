<?php

namespace App\Modules\Consent\Support;

use App\Modules\Consent\Models\RmeRegistrationConsent;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * RME-PREVISIT-CONSENT-GATE-1 PR-C (68jm §3) — the canonical document of a
 * General Consent and its SHA-256 (`document_sha256`).
 *
 * Canonical JSON: object keys sorted (recursively), UTF-8 unescaped, no
 * whitespace; integers as integers, every other scalar as a string or null;
 * instants as UTC ISO-8601 to the second (`2026-12-06T16:30:00Z`).
 *
 * Covered: the consent number, the template code/version and its full snapshot,
 * every consenter field, the patient SNAPSHOTS (name, date of birth, age,
 * gender, masked identity number, medical record number), the branch, the
 * signer account, the enrolled capture device, signed_at, valid_until and the
 * signature's own SHA-256. Every one of them is an immutable column under the
 * database guard (DMG04).
 *
 * EXCLUDES patient_id (68jm §3, 68jn B): an authorised patient merge re-points
 * it, and verification must keep passing afterwards. The void columns are not
 * part of the signed document either.
 *
 * The same function computes the digest at signing and recomputes it at
 * registration, at "Mulai Pemeriksaan" and in the read-only check, always from
 * the model's cast attributes, so a database round trip cannot change it.
 */
final class RegistrationConsentDocument
{
    public static function sha256(RmeRegistrationConsent $consent): string
    {
        return hash('sha256', self::canonicalJson($consent));
    }

    public static function canonicalJson(RmeRegistrationConsent $consent): string
    {
        $payload = [
            'consent_number' => self::string($consent->consent_number),
            'branch_id' => self::int($consent->branch_id),
            'template_code' => self::string($consent->template_code),
            'template_version' => self::string($consent->template_version),
            'content_snapshot' => self::canonical(is_array($consent->content_snapshot) ? $consent->content_snapshot : []),
            'consenter_relationship' => self::string($consent->consenter_relationship),
            'consenter_name' => self::string($consent->consenter_name),
            'consenter_age' => self::string($consent->consenter_age),
            'consenter_gender' => self::string($consent->consenter_gender),
            'consenter_address' => self::string($consent->consenter_address),
            'consenter_identity_number' => self::string($consent->consenter_identity_number),
            'patient_name_snapshot' => self::string($consent->patient_name_snapshot),
            'patient_birth_date_snapshot' => $consent->patient_birth_date_snapshot instanceof DateTimeInterface
                ? $consent->patient_birth_date_snapshot->format('Y-m-d')
                : null,
            'patient_age_snapshot' => self::string($consent->patient_age_snapshot),
            'patient_gender_snapshot' => self::string($consent->patient_gender_snapshot),
            'patient_identity_number_masked_snapshot' => self::string($consent->patient_identity_number_masked_snapshot),
            'medical_record_number_snapshot' => self::string($consent->medical_record_number_snapshot),
            'signature_sha256' => self::string($consent->signature_sha256),
            'signed_at' => self::instant($consent->signed_at),
            'valid_until' => self::instant($consent->valid_until),
            'signed_by' => self::int($consent->signed_by),
            'capture_device_id' => self::int($consent->capture_device_id),
        ];

        return json_encode(self::canonical($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function canonical(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::canonical($item);
            } elseif ($item !== null && ! is_int($item) && ! is_bool($item)) {
                $value[$key] = (string) $item;
            }
        }

        return $value;
    }

    private static function string(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    private static function int(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    private static function instant(mixed $value): ?string
    {
        if (! $value instanceof DateTimeInterface) {
            return null;
        }

        return CarbonImmutable::instance($value)->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z');
    }
}
