{{--
    RME-PREVISIT-CONSENT-GATE-1 PR-D — a signed General Consent. Everything shown
    comes from RegistrationConsentPanelPresenter::forConsentShow() (the record's
    snapshots, identity numbers masked, times in WITA) and the server-decided
    status. The signature image is served only by the policy-checked route, for
    the capture roles; Kasir and Doctor read the status alone (OD-PVC-12).
--}}
<x-settings-shell title="Persetujuan Umum">
    <div class="space-y-6">
        <x-ui.page-header title="Persetujuan Umum" :subtitle="$document['consent_number']">
            <x-slot:breadcrumb>Rekam Medis Elektronik</x-slot:breadcrumb>
        </x-ui.page-header>

        <x-ui.card title="Status">
            <div class="flex flex-wrap items-center gap-3">
                <x-ui.badge :tone="$document['status']['state_tone']" data-testid="registration-consent-state">{{ $document['status']['state_label'] }}</x-ui.badge>
                @if ($document['status']['registration_consent_id'] !== null)
                    <span class="text-sm font-semibold text-success-700" data-testid="registration-consent-valid">Persetujuan umum valid{{ $document['status']['valid_until_wita'] ? ' s.d. '.$document['status']['valid_until_wita'] : '' }}.</span>
                @endif
            </div>
            @if ($document['register_visit_url'])
                <div class="mt-4">
                    <x-ui.button variant="primary" :href="$document['register_visit_url']" data-testid="registration-consent-register-visit">Lanjut daftarkan kunjungan</x-ui.button>
                </div>
            @endif
            @if ($document['voided'])
                <p class="mt-3 text-sm text-danger-700">Dibatalkan {{ $document['voided_at_wita'] }}. Alasan: {{ $document['void_reason'] }}</p>
            @endif
        </x-ui.card>

        <x-ui.card title="Dokumen">
            <dl class="grid grid-cols-1 gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
                <div class="flex gap-2"><dt class="text-ink-soft">Nomor</dt><dd class="font-medium text-ink">{{ $document['consent_number'] }}</dd></div>
                <div class="flex gap-2"><dt class="text-ink-soft">Form</dt><dd class="text-ink">{{ $document['template_code'] }} (versi {{ $document['template_version'] }})</dd></div>
                <div class="flex gap-2"><dt class="text-ink-soft">Pasien</dt><dd class="text-ink">{{ $document['patient_name'] }}</dd></div>
                <div class="flex gap-2"><dt class="text-ink-soft">No. RM</dt><dd class="text-ink">{{ $document['medical_record_number'] }}</dd></div>
                <div class="flex gap-2"><dt class="text-ink-soft">NIK pasien</dt><dd class="text-ink" data-testid="registration-consent-patient-identity">{{ $document['patient_masked_identity_number'] }}</dd></div>
                <div class="flex gap-2"><dt class="text-ink-soft">Ditandatangani oleh</dt><dd class="text-ink">{{ $document['consenter_name'] }} ({{ $document['consenter_relationship_label'] }})</dd></div>
                <div class="flex gap-2"><dt class="text-ink-soft">No. KTP/SIM penanda tangan</dt><dd class="text-ink" data-testid="registration-consent-consenter-identity">{{ $document['consenter_masked_identity_number'] }}</dd></div>
                <div class="flex gap-2"><dt class="text-ink-soft">Waktu tanda tangan</dt><dd class="text-ink">{{ $document['signed_at_wita'] ?? '-' }}</dd></div>
                <div class="flex gap-2"><dt class="text-ink-soft">Berlaku s.d.</dt><dd class="text-ink">{{ $document['valid_until_wita'] ?? '-' }}</dd></div>
            </dl>

            @if ($canViewSignature)
                <div class="mt-4">
                    <p class="text-sm text-ink-soft">Tanda tangan pasien / wali</p>
                    <img src="{{ route('rme.registration-consents.signature', $consent) }}" alt="Tanda tangan pemberi persetujuan"
                         class="mt-1 max-h-40 rounded-lg border border-hairline bg-white" data-testid="registration-consent-signature">
                </div>
            @endif
        </x-ui.card>

        @if ($canVoid)
            <x-ui.card title="Batalkan Persetujuan Umum">
                <form method="POST" action="{{ route('rme.registration-consents.void', $consent) }}" class="space-y-3">
                    @csrf
                    <x-ui.textarea name="void_reason" label="Alasan pembatalan (minimal 10 karakter)" rows="2" required>{{ old('void_reason') }}</x-ui.textarea>
                    <x-ui.button type="submit" variant="danger">Batalkan Persetujuan Umum</x-ui.button>
                </form>
            </x-ui.card>
        @endif
    </div>
</x-settings-shell>
