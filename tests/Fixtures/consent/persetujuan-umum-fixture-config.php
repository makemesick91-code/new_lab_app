<?php

/*
| [FIXTURE — BUKAN REDAKSI RESMI] Config-shaped fixture for the wording
| comparison script test. TEST FIXTURE ONLY — not clinical wording, never
| loaded by the application.
*/

$p = '[FIXTURE — BUKAN REDAKSI RESMI]';

return [
    'draft_marker' => '[DRAF — menunggu persetujuan redaksi]',
    'registration_templates' => [
        'PERSETUJUAN_UMUM' => [
            'code' => 'PERSETUJUAN_UMUM',
            'version' => 'fixture-1',
            'title' => $p.' Judul uji',
            'wording_status' => 'pending',
            'clauses' => [
                1 => $p." Klausul uji satu,\nbaris kedua klausul uji satu.",
                2 => $p.' Klausul uji dua.',
            ],
            'declaration' => $p.' Pernyataan uji.',
            'signature_labels' => ['consenter' => $p.' Label penanda tangan uji'],
            'location' => $p.' Lokasi uji',
        ],
    ],
];
