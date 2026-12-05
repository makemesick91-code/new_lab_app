<?php

/*
| RME-PREVISIT-CONSENT-GATE-1 (68jm §4.1) — SYNTHETIC General Consent template.
|
| TEST FIXTURE ONLY. It exists so the gate's mechanics (signing, hashing,
| registration, void) can be tested before the real wording exists (OD-PVC-2 is
| OPEN). It is NOT approved clinical wording and must never become a clinical
| template: every text line carries the synthetic prefix, and a test asserts
| that no file under config/, app/ or resources/ contains this code or prefix.
| `wording_status` reads `approved` only so the fixture exercises the activation
| path inside tests; it is loaded only through a test's config override.
*/

$prefix = '[SINTETIS — BUKAN TEKS KLINIS]';

return [
    'code' => 'PERSETUJUAN_UMUM_SINTETIS',
    'version' => 'sintetis-1',
    'title' => $prefix.' Persetujuan Umum',
    'wording_status' => 'approved',
    'clauses' => [
        1 => $prefix.' Klausul uji pertama.',
        2 => $prefix.' Klausul uji kedua.',
    ],
    'declaration' => $prefix.' Pernyataan uji.',
    'signature_labels' => [
        'consenter' => $prefix.' Pemberi persetujuan',
    ],
    'location' => $prefix.' Lokasi uji',
    'minimum_signer_age' => 18,
];
