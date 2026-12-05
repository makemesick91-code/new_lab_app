<?php

namespace App\Modules\Satusehat\Support;

use App\Modules\Satusehat\Exceptions\SyntheticRehearsalWriteRefusedException;

/**
 * RME-PREVISIT-CONSENT-GATE-1 PR-A (68jm §2.1, 68jn D; owner approval 68jo).
 *
 * The single authority for whether the SATUSEHAT synthetic rehearsal may
 * PERSIST anything: the synthetic pack (branch, patient, visit, medical record,
 * paid invoice, mappings), its reset, a recorded rehearsal run, or a local
 * submission batch.
 *
 * Fail closed: writes are allowed only in an explicitly listed non-production
 * environment. Production, a pilot, a staging copy or an unknown environment
 * name are all refused, for every role (the check is not an ability, so
 * Gate::before does not lift it for Super Admin). It is asserted inside each
 * service before its first write, so the web route, every console command and a
 * direct service call are bound alike.
 *
 * A read-only rehearsal stays available everywhere: where writes are refused,
 * SatusehatRehearsalService runs its stages inside a transaction that is always
 * rolled back, so it reports the same stages and persists nothing.
 */
final class SyntheticRehearsalEnvironmentGuard
{
    /** @var list<string> */
    public const ALLOWED_ENVIRONMENTS = ['local', 'testing'];

    public const MESSAGE = 'Rehearsal sintetis yang menyimpan data hanya diizinkan di lingkungan local/testing. '
        .'Di lingkungan ini hanya rehearsal dry-run (tanpa penyimpanan) yang tersedia.';

    public function writesAllowed(): bool
    {
        return app()->environment(self::ALLOWED_ENVIRONMENTS);
    }

    /**
     * @throws SyntheticRehearsalWriteRefusedException
     */
    public function assertWritesAllowed(string $operation): void
    {
        if (! $this->writesAllowed()) {
            throw new SyntheticRehearsalWriteRefusedException($operation, self::MESSAGE);
        }
    }
}
