<?php

/*
| Branch-scoped pre-visit General Consent activation (Sunu pilot).
|
| This file is intentionally separate from config/rme_consent.php so the
| General Consent wording registry hash stays unchanged.
|
| Default allowlist is SPN4 only. MAIN is never accepted by the owner
| service. Tests override this list with synthetic branch codes. Other RME
| branches keep current operations until their own Owner activation.
| This config does not activate any branch.
*/
return [
    'branch_activation_allowlist' => ['SPN4'],
];
