{{--
    RME-PREVISIT-CONSENT-GATE-1 PR-D — the General Consent ("Persetujuan Umum")
    panel of "Daftar Kunjungan Baru". Renders only what
    RegistrationConsentPanelPresenter derived from the server-decided status:
    no decision is taken here, and ClinicVisitService decides again on submit.
    Identity only, the identity number masked; no clinical information.

    $panel     array|null  the presenter's view-model for a preselected patient
    $available bool        the viewer may read General Consent status
--}}
@php
    $panel = $panel ?? null;
    $available = $available ?? false;
@endphp

@if ($panel !== null)
    <div class="rounded-lg border border-hairline bg-surface p-4"
         data-registration-consent-panel
         data-patient-id="{{ $panel['patient_id'] }}"
         data-gate-enforced="{{ $panel['gate_enforced'] ? '1' : '0' }}"
         data-can-register="{{ $panel['can_register'] ? '1' : '0' }}">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="text-sm font-semibold text-navy">Persetujuan Umum (sebelum kunjungan)</h3>
            <x-ui.badge :tone="$panel['state_tone']" data-testid="registration-consent-state">{{ $panel['state_label'] }}</x-ui.badge>
        </div>

        <div data-consent-current>
            <dl class="mt-3 grid grid-cols-1 gap-x-6 gap-y-1 text-sm sm:grid-cols-2">
                <div class="flex gap-2"><dt class="text-ink-soft">Pasien</dt><dd class="font-medium text-ink">{{ $panel['identity']['name'] }}</dd></div>
                <div class="flex gap-2"><dt class="text-ink-soft">No. RM</dt><dd class="text-ink">{{ $panel['identity']['medical_record_number'] }}</dd></div>
                <div class="flex gap-2"><dt class="text-ink-soft">Tanggal lahir</dt><dd class="text-ink">{{ $panel['identity']['date_of_birth'] }}</dd></div>
                <div class="flex gap-2"><dt class="text-ink-soft">NIK</dt><dd class="text-ink" data-testid="registration-consent-masked-identity">{{ $panel['identity']['masked_identity_number'] }}</dd></div>
                <div class="flex gap-2 sm:col-span-2"><dt class="text-ink-soft">Dokumen wajib</dt><dd class="text-ink">Persetujuan Umum{{ $panel['template_version'] ? ' (versi '.$panel['template_version'].')' : '' }}</dd></div>
                @if ($panel['consent_number'])
                    <div class="flex gap-2"><dt class="text-ink-soft">Nomor</dt><dd class="text-ink">{{ $panel['consent_number'] }}</dd></div>
                @endif
                @if ($panel['signed_at_wita'])
                    <div class="flex gap-2"><dt class="text-ink-soft">Ditandatangani</dt><dd class="text-ink">{{ $panel['signed_at_wita'] }}</dd></div>
                @endif
                @if ($panel['valid_until_wita'])
                    <div class="flex gap-2"><dt class="text-ink-soft">Berlaku s.d.</dt><dd class="text-ink">{{ $panel['valid_until_wita'] }}</dd></div>
                @endif
            </dl>

            @if (! $panel['branch_resolved'])
                <p class="mt-3 text-xs text-warning-700">Cabang kerja belum aktif, sehingga status persetujuan umum belum dapat diperiksa.</p>
            @endif

            @if ($panel['blocked_message'])
                <x-ui.alert variant="danger" class="mt-3" data-testid="registration-consent-blocked">{{ $panel['blocked_message'] }}</x-ui.alert>
            @elseif ($panel['registration_consent_id'] !== null)
                <p class="mt-3 text-sm font-semibold text-success-700" data-testid="registration-consent-valid">Persetujuan umum valid. Kunjungan dapat didaftarkan.</p>
            @endif

            @if (! $panel['gate_enforced'])
                <p class="mt-2 text-xs text-ink-soft" data-testid="registration-consent-not-enforced">Kewajiban persetujuan umum belum diaktifkan; pendaftaran kunjungan belum diblokir oleh status ini.</p>
            @endif

            <div class="mt-3 flex flex-wrap gap-2">
                @if ($panel['capture_url'] && $panel['registration_consent_id'] === null)
                    <x-ui.button variant="secondary" size="sm" :href="$panel['capture_url']" data-testid="registration-consent-capture-link">Buka &amp; tanda tangani persetujuan umum</x-ui.button>
                @endif
                @if ($panel['show_url'])
                    <x-ui.button variant="ghost" size="sm" :href="$panel['show_url']">Lihat dokumen persetujuan</x-ui.button>
                @endif
            </div>

            @if ($panel['registration_consent_id'] !== null)
                <input type="hidden" name="registration_consent_id" value="{{ $panel['registration_consent_id'] }}" data-registration-consent-id>
            @endif
        </div>

        <div class="mt-3 hidden text-sm text-ink" data-consent-stale>
            Status persetujuan umum di atas untuk pasien lain.
            <a href="#" class="font-semibold text-brand-700 underline" data-consent-check-link>Periksa persetujuan umum pasien terpilih</a>
        </div>

        @if ($panel['gate_enforced'])
            <p class="mt-3 text-xs text-ink-soft" data-testid="registration-consent-two-step">
                Pasien baru: simpan data pasien di Master Data Pasien terlebih dahulu, lalu tanda tangani persetujuan umum, kemudian daftarkan kunjungan.
            </p>
        @endif
    </div>
@elseif ($available)
    <div class="rounded-lg border border-dashed border-hairline p-4 text-sm text-ink-soft" data-registration-consent-panel-empty>
        Persetujuan Umum: pilih pasien terdaftar, lalu
        <a href="#" class="font-semibold text-brand-700 underline" data-consent-check-link>periksa persetujuan umum</a>.
    </div>
@endif

@if ($panel !== null || $available)
<script>
    document.addEventListener('DOMContentLoaded', function () {
        // The panel sits above the patient block: look the elements up once the
        // whole form exists. Display only: the server re-decides on submit.
        const panel = document.querySelector('[data-registration-consent-panel]');
        const patientInput = document.querySelector('[data-patient-select]');
        const modeInput = document.querySelector('[data-patient-mode]');
        const submit = document.querySelector('[data-register-visit-submit]');
        const checkLinks = document.querySelectorAll('[data-consent-check-link]');
        const checkBase = @json(route('rme.visits.create'));

        // The server-rendered state stands until a selection is known: the
        // combobox may fill its hidden input after this first runs.
        const sync = function (initial) {
            const selected = patientInput ? String(patientInput.value || '') : '';
            const existing = !modeInput || modeInput.value !== 'new';

            checkLinks.forEach(function (link) {
                link.href = selected !== '' ? checkBase + '?patient_id=' + encodeURIComponent(selected) : '#';
                link.classList.toggle('pointer-events-none', selected === '');
            });

            if (!panel || (initial === true && selected === '' && existing)) return;

            const matches = existing && selected !== '' && selected === panel.dataset.patientId;
            panel.querySelector('[data-consent-current]')?.classList.toggle('hidden', !matches);
            panel.querySelector('[data-consent-stale]')?.classList.toggle('hidden', matches || !existing || selected === '');

            const consentId = panel.querySelector('[data-registration-consent-id]');
            if (consentId) consentId.disabled = !matches;

            if (submit && panel.dataset.gateEnforced === '1') {
                submit.disabled = !(matches && panel.dataset.canRegister === '1');
            }
        };

        patientInput?.addEventListener('change', function () { sync(false); });
        document.querySelectorAll('[data-mode-radio]').forEach(function (radio) {
            radio.addEventListener('change', function () { setTimeout(function () { sync(false); }, 0); });
        });
        sync(true);
    });
</script>
@endif
