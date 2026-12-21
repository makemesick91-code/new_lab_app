<?php

namespace Tests\Support\RegistrationConsent;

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
 *
 * Integration (I1): it implements the REAL PR-C interface and builds the REAL
 * DTO; the former contract stand-ins are gone, so nothing here can shadow an
 * application class. The service itself is proved end to end, without fakes,
 * in FrontOfficeRegistrationConsentEndToEndTest.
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
        'signature_labels' => ['consenter' => self::SYNTHETIC_PREFIX.' Pemberi persetujuan'],
        'location' => self::SYNTHETIC_PREFIX.' Lokasi uji',
        'wording_status' => 'approved',
        'activatable' => true,
    ];

    public ?RegistrationConsentStatus $status = null;

    /** When set, statusFor() throws it (the service refusing the status). */
    public ?Throwable $statusThrows = null;

    public bool $gateEnforced = false;

    public bool $gateSuspended = false;

    /** @var list<array{patient: int, branch: int, actor: int}> */
    public array $statusCalls = [];

    /** @var list<array{patient: int, operator: int, data: array<string, mixed>}> */
    public array $signCalls = [];

    public ?RmeRegistrationConsent $signResult = null;

    public ?Throwable $signThrows = null;

    /** @var list<array{consent: int, operator: int, reason: string}> */
    public array $voidCalls = [];

    public ?string $png = null;

    /** Evidence code returned by verifyEvidence(); default is a verified document. */
    public string $evidence = 'ok';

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

    /**
     * The real DTO has no defaults (every field is decided by the server); the
     * UI tests name only the fields they care about.
     */
    public static function statusOf(string $state, mixed ...$fields): RegistrationConsentStatus
    {
        return new RegistrationConsentStatus(...array_merge([
            'state' => $state,
            'consentId' => null,
            'consentNumber' => null,
            'signedAtWita' => null,
            'validUntilWita' => null,
            'templateVersion' => null,
            'consenterRelationship' => null,
            'gateEnforced' => false,
            'blockedMessage' => null,
        ], $fields));
    }

    public function isGateEnforced(): bool
    {
        return $this->gateEnforced;
    }

    public function isGateSuspended(): bool
    {
        return $this->gateSuspended;
    }

    public function statusFor(Patient $patient, int $branchId, User $actor): RegistrationConsentStatus
    {
        $this->statusCalls[] = ['patient' => (int) $patient->getKey(), 'branch' => $branchId, 'actor' => (int) $actor->getKey()];

        if ($this->statusThrows !== null) {
            throw $this->statusThrows;
        }

        return $this->status ?? self::statusOf(RegistrationConsentStatus::NONE, gateEnforced: $this->gateEnforced);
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

    public function verifyEvidence(RmeRegistrationConsent $consent): string
    {
        return $this->evidence;
    }
}
