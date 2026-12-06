<?php

namespace App\Modules\Consent\Services;

use App\Modules\Consent\Interfaces\RmeRegistrationConsentRepositoryInterface;
use App\Support\Clinical\ClinicalClock;

/**
 * RME-PREVISIT-CONSENT-GATE-1 PR-C — the General Consent number
 * `GC-YYYYMM-NNNNNN` (68jl §4.2: its own monthly sequence).
 *
 * The same pattern as RmeVisitConsentNumberGeneratorService: the period comes
 * from the clinical clock (a clinical document signed at the clinic's wall
 * clock), and the month's sequence lock is taken BEFORE the highest number is
 * read (rule 225), so two signings in the same instant never choose the same
 * number. Must run inside the signing transaction.
 */
class RmeRegistrationConsentNumberGeneratorService
{
    public const PREFIX = 'GC';

    public function __construct(
        private readonly RmeRegistrationConsentRepositoryInterface $consents,
        private readonly ClinicalClock $clock,
    ) {}

    public function generate(): string
    {
        $month = $this->clock->today()->format('Ym');

        $this->consents->lockNumberSequence($month);
        $latest = $this->consents->latestConsentNumberForMonth($month);
        $next = 1;

        if ($latest && preg_match('/^'.self::PREFIX.'-'.$month.'-(\d{6})$/', $latest, $matches)) {
            $next = ((int) $matches[1]) + 1;
        }

        return self::PREFIX.'-'.$month.'-'.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }
}
