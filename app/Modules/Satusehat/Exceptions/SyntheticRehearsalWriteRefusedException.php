<?php

namespace App\Modules\Satusehat\Exceptions;

use RuntimeException;

/**
 * Thrown before any write when a SATUSEHAT synthetic rehearsal operation would
 * persist data outside an allowed environment (SyntheticRehearsalEnvironmentGuard).
 * Nothing has been written when it is thrown.
 */
class SyntheticRehearsalWriteRefusedException extends RuntimeException
{
    public function __construct(
        public readonly string $operation,
        string $message,
    ) {
        parent::__construct($message);
    }
}
