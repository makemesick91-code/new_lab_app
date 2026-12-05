<?php

/*
|--------------------------------------------------------------------------
| RME-PREVISIT-CONSENT-GATE-1 PR-D — TEST-ONLY stand-ins for the PR-C contract
|--------------------------------------------------------------------------
| PR-D (the UI) is built in parallel with PR-C (the service, 68jx §1–§2). On
| the PR-D branch alone the PR-C classes do not exist, so the PR-D tests load
| these declarations, each guarded by class_exists()/interface_exists() WITH
| autoloading: once PR-C is integrated its real files are autoloaded first and
| nothing here is declared. They live under tests/ only and are never loaded
| by the application (not PSR-4 resolvable: the file name is not a class).
|
| Shapes are exactly the 68jx contract. The model stand-in maps the PR-B
| table so the tests insert real (synthetic) rows.
*/

namespace App\Modules\Consent\Support {
    if (! class_exists(RegistrationConsentStatus::class)) {
        final class RegistrationConsentStatus
        {
            public function __construct(
                public readonly string $state,
                public readonly ?int $consentId = null,
                public readonly ?string $consentNumber = null,
                public readonly ?string $signedAtWita = null,
                public readonly ?string $validUntilWita = null,
                public readonly ?string $templateVersion = null,
                public readonly ?string $consenterRelationship = null,
                public readonly bool $gateEnforced = false,
                public readonly ?string $blockedMessage = null,
            ) {}
        }
    }
}

namespace App\Modules\Consent\Models {
    use Illuminate\Database\Eloquent\Model;

    if (! class_exists(RmeRegistrationConsent::class)) {
        class RmeRegistrationConsent extends Model
        {
            protected $table = 'trx_rme_registration_consents';

            protected $guarded = ['id'];

            protected $hidden = ['consenter_identity_number'];

            protected function casts(): array
            {
                return [
                    'content_snapshot' => 'array',
                    'signed_at' => 'datetime',
                    'valid_until' => 'datetime',
                    'voided_at' => 'datetime',
                ];
            }
        }
    }
}

namespace App\Modules\Consent\Interfaces {
    use App\Models\User;
    use App\Modules\Consent\Models\RmeRegistrationConsent;
    use App\Modules\Consent\Support\RegistrationConsentStatus;
    use App\Modules\Patient\Models\Patient;

    if (! interface_exists(RegistrationConsentServiceInterface::class)) {
        interface RegistrationConsentServiceInterface
        {
            public function captureTemplate(): array;

            public function statusFor(Patient $patient, int $branchId, User $actor): RegistrationConsentStatus;

            public function sign(Patient $patient, User $operator, array $data): RmeRegistrationConsent;

            public function void(RmeRegistrationConsent $consent, User $operator, string $reason): RmeRegistrationConsent;

            public function signaturePng(RmeRegistrationConsent $consent, User $viewer): ?string;
        }
    }
}
