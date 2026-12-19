{{--
    Candidate V3 — unsigned General Consent copy (SOP step 5). This page never
    creates a consent record and never presents pending wording as approved.
--}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Persetujuan Umum — salinan belum ditandatangani</title>
    <style>
        @page { size: A4 portrait; margin: 14mm 14mm 12mm 14mm; }
        html, body { margin: 0; padding: 0; background: #fff; }
        body { font-family: DejaVu Sans, Arial, sans-serif; color: #111827; font-size: 12px; }
        h1 { font-size: 16px; text-align: center; margin: 0 0 4px; }
        .banner { border: 2px solid #b45309; color: #b45309; padding: 8px; margin-bottom: 12px; font-weight: bold; text-align: center; }
        ol { padding-left: 18px; }
        .print-actions { text-align: right; margin-bottom: 10px; }
        @media print { .print-actions { display: none; } }
    </style>
</head>
<body>
    <div class="print-actions">
        <button type="button" onclick="window.print()">Cetak</button>
    </div>

    <div class="banner" data-testid="registration-consent-unsigned-banner">
        SALINAN BELUM DITANDATANGANI — BUKAN PERSETUJUAN YANG VALID
    </div>

    <p>Pasien: {{ $document['identity']['name'] }} · No. RM {{ $document['identity']['medical_record_number'] }} · NIK {{ $document['identity']['masked_identity_number'] }}</p>

    @if (! $document['activatable'] || ! $document['wording']['available'])
        <p data-testid="registration-consent-unsigned-not-activatable">
            Teks Persetujuan Umum belum disetujui untuk digunakan. Salinan cetak belum dapat diberikan.
        </p>
    @else
        <h1>{{ $document['wording']['title'] }}</h1>
        @if ($document['wording']['version'])
            <p style="text-align:center;">Versi {{ $document['wording']['version'] }}</p>
        @endif
        @if ($document['wording']['clauses'] !== [])
            <ol data-testid="registration-consent-unsigned-clauses">
                @foreach ($document['wording']['clauses'] as $clause)
                    <li>{{ $clause }}</li>
                @endforeach
            </ol>
        @endif
        @if ($document['wording']['declaration'])
            <p data-testid="registration-consent-unsigned-declaration">{{ $document['wording']['declaration'] }}</p>
        @endif
        @if ($document['wording']['location'])
            <p data-testid="registration-consent-unsigned-location">{{ $document['wording']['location'] }}</p>
        @endif
        @if ($document['wording']['signature_label'])
            <p><strong>{{ $document['wording']['signature_label'] }}</strong></p>
        @endif
        <p>Tanda tangan: ______________________________</p>
    @endif
</body>
</html>
