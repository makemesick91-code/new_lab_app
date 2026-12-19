{{--
    Candidate V3.2 — signed historical General Consent print. Wording comes only
    from the stored content_snapshot. Identity numbers stay masked. A valid
    signed clinical copy requires authorization, complete evidence verification,
    structurally valid historical wording, and retrieved signature bytes.
    Any other authorized response is diagnostic: explicit reason, no signature
    image, no clinical print control, no valid signed-copy banner. Browser print
    of a diagnostic page does not make it a valid signed clinical copy. A voided
    verified record is labelled Dibatalkan and is never presented as valid
    active consent.
--}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Persetujuan Umum — {{ $document['consent_number'] }}</title>
    <style>
        @page { size: A4 portrait; margin: 14mm 14mm 12mm 14mm; }
        html, body { margin: 0; padding: 0; background: #fff; }
        body { font-family: DejaVu Sans, Arial, sans-serif; color: #111827; font-size: 12px; }
        h1 { font-size: 16px; text-align: center; margin: 0 0 4px; }
        .banner { border: 2px solid #111827; padding: 8px; margin-bottom: 12px; font-weight: bold; text-align: center; }
        .banner-void { border-color: #b91c1c; color: #b91c1c; }
        .banner-unverified { border-color: #b45309; color: #b45309; }
        .meta { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        .meta th, .meta td { text-align: left; vertical-align: top; padding: 2px 6px 2px 0; }
        .meta th { width: 34%; color: #374151; font-weight: normal; }
        ol { padding-left: 18px; }
        .hash { font-family: DejaVu Sans Mono, monospace; font-size: 10px; word-break: break-all; }
        .print-actions { text-align: right; margin-bottom: 10px; }
        @media print { .print-actions { display: none; } }
    </style>
</head>
<body>
    @if ($clinicalPrintEligible)
        <div class="print-actions">
            <button type="button" onclick="window.print()" data-testid="registration-consent-print-action">Cetak</button>
        </div>
        <div class="banner" data-testid="registration-consent-print-kind">SALINAN TERTANDATANGAN — BUKAN FORMULIR KOSONG</div>
    @else
        <div class="banner banner-unverified" data-testid="registration-consent-print-kind">SALINAN DIAGNOSTIK — BUKAN SALINAN KLINIS YANG VALID</div>
    @endif

    @if ($document['voided'])
        <div class="banner banner-void" data-testid="registration-consent-print-voided">
            DIBATALKAN {{ $document['voided_at_wita'] }} — dokumen ini bukan persetujuan aktif yang valid.
            Alasan: {{ $document['void_reason'] }}
        </div>
    @endif

    @if (! $document['evidence']['verified'])
        <div class="banner banner-unverified" data-testid="registration-consent-print-unverified">
            {{ $document['evidence']['label'] }} — dokumen ini tidak dinyatakan terverifikasi.
        </div>
    @endif

    <h1>{{ $document['wording']['title'] ?: 'PERSETUJUAN UMUM' }}</h1>
    <p style="text-align:center;margin:0 0 12px;">
        Nomor {{ $document['consent_number'] }}
        · {{ $document['template_code'] }}
        · versi {{ $document['wording']['version'] ?: $document['template_version'] }}
    </p>

    <table class="meta">
        <tr><th>Status</th><td data-testid="registration-consent-print-status">{{ $document['status']['state_label'] }}</td></tr>
        <tr><th>Pasien</th><td>{{ $document['patient_name'] }}</td></tr>
        <tr><th>No. RM</th><td>{{ $document['medical_record_number'] }}</td></tr>
        <tr><th>NIK pasien</th><td data-testid="registration-consent-print-patient-identity">{{ $document['patient_masked_identity_number'] }}</td></tr>
        <tr><th>Ditandatangani oleh</th><td>{{ $document['consenter_name'] }} ({{ $document['consenter_relationship_label'] }})</td></tr>
        <tr><th>No. KTP/SIM penanda tangan</th><td data-testid="registration-consent-print-consenter-identity">{{ $document['consenter_masked_identity_number'] }}</td></tr>
        <tr><th>Waktu tanda tangan</th><td data-testid="registration-consent-print-signed-at">{{ $document['signed_at_wita'] ?? '-' }}</td></tr>
        <tr><th>Berlaku s.d.</th><td>{{ $document['valid_until_wita'] ?? '-' }}</td></tr>
        <tr><th>SHA-256 dokumen</th><td class="hash" data-testid="registration-consent-print-document-sha256">{{ $document['document_sha256'] }}</td></tr>
        <tr><th>SHA-256 tanda tangan</th><td class="hash" data-testid="registration-consent-print-signature-sha256">{{ $document['signature_sha256'] }}</td></tr>
        <tr><th>Keutuhan bukti</th><td>{{ $document['evidence']['label'] }}</td></tr>
    </table>

    @if (! $document['wording']['available'])
        <p data-testid="registration-consent-print-wording-unavailable">{{ $document['wording']['unavailable_reason'] }}</p>
    @else
        @if ($document['wording']['clauses'] !== [])
            <ol data-testid="registration-consent-print-clauses">
                @foreach ($document['wording']['clauses'] as $clause)
                    <li>{{ $clause }}</li>
                @endforeach
            </ol>
        @endif
        @if ($document['wording']['declaration'])
            <p data-testid="registration-consent-print-declaration">{{ $document['wording']['declaration'] }}</p>
        @endif
        @if ($document['wording']['location'])
            <p data-testid="registration-consent-print-location">{{ $document['wording']['location'] }}</p>
        @endif
        @if ($document['wording']['signature_label'])
            <p><strong>{{ $document['wording']['signature_label'] }}</strong></p>
        @endif
    @endif

    @if ($clinicalPrintEligible && $canViewSignature && $signatureDataUri)
        <p>Tanda tangan pasien / wali</p>
        <img src="{{ $signatureDataUri }}" alt="Tanda tangan pemberi persetujuan" style="max-height:120px;" data-testid="registration-consent-print-signature">
    @elseif (! $clinicalPrintEligible && $document['evidence']['verified'] && $document['wording']['available'])
        <p data-testid="registration-consent-print-signature-missing">Tanda tangan tidak tersedia. Halaman ini bukan salinan klinis tertandatangan yang valid.</p>
    @endif
</body>
</html>
