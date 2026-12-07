<?php

declare(strict_types=1);

namespace App\Support\Queue\Diagnostics;

/**
 * R2-2 (68m4 §2.8/§4, 68ma §2) — the closed job-class inventory J1–J6. Message
 * templates M1/M2 store a job class only when it is a member. The payload
 * inventory test (T27) fails when an `EnterpriseQueueJob` subclass is added that
 * is not listed here, which forces a reviewed update of this list and of the
 * payload inventory.
 */
final class QueueJobInventory
{
    public const CLASSES = [
        'App\\Jobs\\Foundation\\QueueWorkerSmokeJob',
        'App\\Modules\\LegacyRme\\Jobs\\ProcessLegacyRmePdfImport',
        'App\\Modules\\LegacyOdontogram\\Jobs\\ProcessLegacyOdontogramPdfImport',
        'App\\Modules\\Satusehat\\Jobs\\PrepareSatusehatSubmissionBatchJob',
        'App\\Modules\\Satusehat\\Jobs\\SubmitSatusehatItemJob',
        'App\\Modules\\Satusehat\\Jobs\\ReconcileSatusehatItemJob',
    ];

    public static function contains(string $class): bool
    {
        return in_array($class, self::CLASSES, true);
    }
}
