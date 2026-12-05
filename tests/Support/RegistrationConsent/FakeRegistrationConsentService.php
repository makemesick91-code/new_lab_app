<?php

namespace Tests\Support\RegistrationConsent;

require_once __DIR__.'/contract-stand-ins.php';

use App\Models\User;
use App\Modules\Consent\Interfaces\RegistrationConsentServiceInterface;
use App\Modules\Consent\Models\RmeRegistrationConsent;
use App\Modules\Consent\Support\RegistrationConsentStatus;
use App\Modules\Patient\Models\Patient;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * RME-PREVISIT-CONSENT-GATE-1 PR-D — a TEST-ONLY implementation of the PR-C
 * service contract (68jx §2), so the UI layer (routes, middleware, FormRequests,
 * controller, views) is tested on its own. It decides nothing real: each test
 * sets what the "server" answers and reads back what the UI handed over. The
 * template is synthetic, never clinical wording.
 */
final class FakeRegistrationConsentService implements RegistrationConsentServiceInterface
{
    public const SYNTHETIC_PREFIX = '[SINTETIS — BUKAN TEKS KLINIS]';

    /** @var array<string, mixed> */
    public array $template = [
        'code' => 'PERSETUJUAN_UMUM_SINTETIS',
        'version' => 'T-1',
        'title' => 'PERSETUJUAN UMUM (SINTETIS)',
        'clauses' => [
            self::SYNTHETIC_PREFIX.' Klausul uji satu.',
            self::SYNTHETIC_PREFIX.' Klausul uji dua.',
        ],
        'declaration' => self::SYNTHETIC_PREFIX.' Pernyataan uji.',
        'wording_status' => 'approved',
        'activatable' => true,
    ];

    public ?RegistrationConsentStatus $status = null;

    /** @var list<array{patient: int, branch: int, actor: int}> */
    public array $statusCalls = [];

    /** @var list<array{patient: int, operator: int, data: array<string, mixed>}> */
    public array $signCalls = [];

    public ?RmeRegistrationConsent $signResult = null;

    public ?Throwable $signThrows = null;

    /** @var list<array{consent: int, operator: int, reason: string}> */
    public array $voidCalls = [];

    public ?string $png = null;

    /** Bind this fake and the fake policy for the current test application. */
    public static function install(): self
    {
        $fake = new self;
        app()->instance(RegistrationConsentServiceInterface::class, $fake);
        Gate::policy(RmeRegistrationConsent::class, FakeRegistrationConsentPolicy::class);

        return $fake;
    }

    public function captureTemplate(): array
    {
        return $this->template;
    }

    public function statusFor(Patient $patient, int $branchId, User $actor): RegistrationConsentStatus
    {
        $this->statusCalls[] = ['patient' => (int) $patient->getKey(), 'branch' => $branchId, 'actor' => (int) $actor->getKey()];

        return $this->status ?? new RegistrationConsentStatus(state: 'NONE');
    }

    public function sign(Patient $patient, User $operator, array $data): RmeRegistrationConsent
    {
        $this->signCalls[] = ['patient' => (int) $patient->getKey(), 'operator' => (int) $operator->getKey(), 'data' => $data];

        if ($this->signThrows !== null) {
            throw $this->signThrows;
        }

        return $this->signResult ?? throw new \LogicException('FakeRegistrationConsentService::$signResult not set.');
    }

    public function void(RmeRegistrationConsent $consent, User $operator, string $reason): RmeRegistrationConsent
    {
        $this->voidCalls[] = ['consent' => (int) $consent->getKey(), 'operator' => (int) $operator->getKey(), 'reason' => $reason];

        return $consent;
    }

    public function signaturePng(RmeRegistrationConsent $consent, User $viewer): ?string
    {
        return $this->png;
    }
}
