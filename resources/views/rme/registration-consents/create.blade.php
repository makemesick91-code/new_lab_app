{{--
    RME-PREVISIT-CONSENT-GATE-1 PR-D — patient-facing capture of the pre-visit
    General Consent ("Persetujuan Umum"). The template text comes from
    RegistrationConsentServiceInterface::captureTemplate(); this page decides
    nothing. The signature canvas starts EMPTY on every open and is never
    refilled (the payload is not flashed): the patient or guardian draws it,
    the operator never does (68jm §3.1). Identity number masked (OD-PVC-10).
--}}
<x-settings-shell title="Persetujuan Umum">
    <div class="space-y-6">
        <x-ui.page-header title="Persetujuan Umum" subtitle="Ditandatangani pasien atau wali sebelum pendaftaran kunjungan.">
            <x-slot:breadcrumb>Rekam Medis Elektronik</x-slot:breadcrumb>
            <x-slot:actions>
                @if ($template['activatable'])
                    <x-ui.button variant="secondary" :href="route('rme.registration-consents.print-unsigned', $patient)" data-testid="registration-consent-print-unsigned">
                        Cetak salinan
                    </x-ui.button>
                @endif
                <x-ui.button variant="secondary" :href="route('rme.visits.create', ['patient_id' => $patient->getKey()])">
                    &larr; Kembali ke Pendaftaran
                </x-ui.button>
            </x-slot:actions>
        </x-ui.page-header>

        {{-- 1 — Identitas pasien (verifikasi terhadap KTP fisik; NIK disamarkan) --}}
        <x-ui.card title="1. Identitas Pasien">
            <dl class="grid grid-cols-1 gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
                <div class="flex gap-2"><dt class="text-ink-soft">Nama</dt><dd class="font-medium text-ink">{{ $identity['name'] }}</dd></div>
                <div class="flex gap-2"><dt class="text-ink-soft">No. RM</dt><dd class="text-ink">{{ $identity['medical_record_number'] }}</dd></div>
                <div class="flex gap-2"><dt class="text-ink-soft">Tanggal lahir</dt><dd class="text-ink">{{ $identity['date_of_birth'] }}</dd></div>
                <div class="flex gap-2"><dt class="text-ink-soft">NIK</dt><dd class="text-ink" data-testid="registration-consent-masked-identity">{{ $identity['masked_identity_number'] }}</dd></div>
                <div class="flex gap-2 sm:col-span-2"><dt class="text-ink-soft">Cabang</dt><dd class="text-ink">{{ $branch ? $branch->code.' — '.$branch->name : 'Cabang kerja belum aktif' }}</dd></div>
            </dl>
            <p class="mt-3 text-xs text-ink-soft">Cocokkan identitas dengan KTP/kartu identitas fisik pasien. Nomor identitas tidak pernah ditampilkan lengkap.</p>
        </x-ui.card>

        @if ($status !== null)
            <div class="flex items-center gap-2 text-sm">
                <span class="text-ink-soft">Status saat ini:</span>
                <x-ui.badge :tone="$status['state_tone']">{{ $status['state_label'] }}</x-ui.badge>
            </div>
        @endif

        @if (! $template['activatable'])
            {{-- Fail closed: no approved wording, no capture (68jm §4.1). --}}
            <x-ui.alert variant="warning" title="Teks persetujuan belum disetujui" data-testid="registration-consent-not-activatable">
                Teks Persetujuan Umum belum disetujui untuk digunakan. Persetujuan umum belum dapat ditandatangani.
            </x-ui.alert>
        @else
            @if ($errors->any())
                <x-ui.alert variant="danger" title="Persetujuan umum belum dapat disimpan.">
                    <ul class="list-disc space-y-1 pl-5 text-sm">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </x-ui.alert>
            @endif

            <form method="POST" action="{{ route('rme.registration-consents.store', $patient) }}" id="registration-consent-form" class="space-y-6">
                @csrf
                {{-- The template exactly as shown; the server refuses any other. --}}
                <input type="hidden" name="template_code" value="{{ $template['code'] }}">
                <input type="hidden" name="template_version" value="{{ $template['version'] }}">

                {{-- 2 — Pemberi persetujuan --}}
                <x-ui.card title="2. Pemberi Persetujuan">
                    <div class="space-y-4">
                        <x-ui.select name="consenter_relationship" label="Yang menandatangani" required id="registration-consenter-relationship">
                            @foreach ($relationships as $value => $label)
                                <option value="{{ $value }}" @selected(old('consenter_relationship', 'self') === $value)>{{ $label }}</option>
                            @endforeach
                        </x-ui.select>

                        <p class="text-xs text-ink-soft" id="registration-consenter-self-note">
                            Data pasien diambil dari data pasien terdaftar; tidak perlu diketik ulang.
                        </p>

                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2" id="registration-consenter-fields">
                            <x-ui.input name="consenter_name" label="Nama pemberi persetujuan" :value="old('consenter_name')" />
                            <x-ui.input name="consenter_age" label="Umur" :value="old('consenter_age')" />
                            <x-ui.select name="consenter_gender" label="Jenis kelamin">
                                <option value="">-</option>
                                <option value="Male" @selected(old('consenter_gender') === 'Male')>Laki-laki</option>
                                <option value="Female" @selected(old('consenter_gender') === 'Female')>Perempuan</option>
                            </x-ui.select>
                            {{-- Never refilled (dontFlash) and never rendered back in full. --}}
                            <x-ui.input name="consenter_identity_number" label="No. KTP/SIM (opsional)" autocomplete="off" />
                            <div class="sm:col-span-2">
                                <x-ui.textarea name="consenter_address" label="Alamat" rows="2">{{ old('consenter_address') }}</x-ui.textarea>
                            </div>
                            <div class="sm:col-span-2" id="registration-guardian-basis">
                                <x-ui.textarea name="guardian_basis" label="Dasar kewenangan wali" rows="2">{{ old('guardian_basis') }}</x-ui.textarea>
                            </div>
                        </div>
                    </div>
                </x-ui.card>

                {{-- 3 — Bagian untuk pasien: baca, konfirmasi, tanda tangan --}}
                <x-ui.card title="3. Untuk Pasien / Wali">
                    <div class="space-y-4" data-patient-facing>
                        <p class="text-xs text-ink-soft">
                            Serahkan perangkat kepada pasien atau wali. Pasien/wali membaca seluruh isi dan menandatangani sendiri.
                        </p>
                        <div class="rounded-lg border border-hairline bg-white p-4">
                            <h3 class="text-center text-base font-semibold text-navy">{{ $template['title'] }}</h3>
                            <p class="mt-1 text-center text-xs text-ink-soft">Versi {{ $template['version'] }}</p>
                            <ol class="mt-3 list-decimal space-y-2 pl-5 text-sm text-ink" data-testid="registration-consent-clauses">
                                @foreach ($template['clauses'] as $clause)
                                    <li>{{ $clause }}</li>
                                @endforeach
                            </ol>
                            @if ($template['declaration'] !== '')
                                <p class="mt-4 text-sm text-ink">{{ $template['declaration'] }}</p>
                            @endif
                        </div>

                        {{-- Never pre-ticked, never refilled. --}}
                        <label class="flex items-start gap-2 text-sm text-ink">
                            <input type="checkbox" name="read_confirmed" value="1" class="mt-0.5 rounded border-hairline text-brand-600 focus:ring-brand-500">
                            <span>Saya telah membaca dan memahami isi Persetujuan Umum ini.</span>
                        </label>
                        @error('read_confirmed')<p class="text-sm text-danger-700">{{ $message }}</p>@enderror

                        <div>
                            @if (! empty($template['location']))
                                <p class="mb-2 text-sm text-ink" data-testid="registration-consent-location">{{ $template['location'] }}</p>
                            @endif
                            <div class="mb-2 flex items-center justify-between">
                                <span class="text-sm font-semibold text-ink">{{ $template['signature_labels']['consenter'] ?? 'Tanda tangan pasien / wali' }}</span>
                                <x-ui.button type="button" variant="secondary" id="clear-registration-signature" class="min-h-[44px]">Bersihkan</x-ui.button>
                            </div>
                            <canvas id="registration-signature-canvas" width="700" height="220"
                                    class="w-full touch-none rounded-lg border border-hairline bg-white"
                                    style="max-width:100%;height:auto;" aria-label="Area tanda tangan pasien atau wali"></canvas>
                            {{-- Always empty on open: no value attribute, no old(). --}}
                            <input type="hidden" name="signature" id="registration-signature-data">
                            @error('signature')<p class="mt-1 text-sm text-danger-700">{{ $message }}</p>@enderror
                        </div>
                    </div>
                </x-ui.card>

                <div class="flex justify-end gap-3">
                    <x-ui.button variant="secondary" :href="route('rme.visits.create', ['patient_id' => $patient->getKey()])">Batal</x-ui.button>
                    <x-ui.button type="submit" variant="primary" id="submit-registration-consent">Simpan Persetujuan Umum</x-ui.button>
                </div>
            </form>

            <script>
            (function () {
                // The same pointer-capture drawing as the PTM capture page (kept
                // there unchanged); here the canvas is cleared on every open and
                // never restored from a previous submission.
                const canvas = document.getElementById('registration-signature-canvas');
                const hidden = document.getElementById('registration-signature-data');
                const clearBtn = document.getElementById('clear-registration-signature');
                if (!canvas || !hidden) return;

                const ctx = canvas.getContext('2d');
                let drawing = false;
                let userDrew = false;
                let activePointerId = null;

                function renderBase() {
                    ctx.fillStyle = '#ffffff';
                    ctx.fillRect(0, 0, canvas.width, canvas.height);
                    hidden.value = '';
                }

                function getPos(e) {
                    const rect = canvas.getBoundingClientRect();
                    return {
                        x: (e.clientX - rect.left) * (canvas.width / rect.width),
                        y: (e.clientY - rect.top) * (canvas.height / rect.height),
                    };
                }

                canvas.addEventListener('pointerdown', function (e) {
                    if (e.pointerType === 'mouse' && e.button !== 0) return;
                    e.preventDefault();
                    drawing = true;
                    activePointerId = e.pointerId;
                    const p = getPos(e);
                    ctx.beginPath();
                    ctx.moveTo(p.x, p.y);
                    try { canvas.setPointerCapture(e.pointerId); } catch (err) { /* ignore */ }
                });

                canvas.addEventListener('pointermove', function (e) {
                    if (!drawing || e.pointerId !== activePointerId) return;
                    e.preventDefault();
                    userDrew = true;
                    const p = getPos(e);
                    ctx.lineWidth = 2;
                    ctx.lineCap = 'round';
                    ctx.strokeStyle = '#111827';
                    ctx.lineTo(p.x, p.y);
                    ctx.stroke();
                });

                function endDraw(e) {
                    if (e.pointerId !== activePointerId) return;
                    drawing = false;
                    activePointerId = null;
                    try { canvas.releasePointerCapture(e.pointerId); } catch (err) { /* ignore */ }
                }

                canvas.addEventListener('pointerup', endDraw);
                canvas.addEventListener('pointercancel', endDraw);

                clearBtn?.addEventListener('click', function () {
                    userDrew = false;
                    renderBase();
                });

                // Cleared on open, and again when the page is restored from the
                // browser's back/forward cache.
                renderBase();
                window.addEventListener('pageshow', function () { userDrew = false; renderBase(); });

                const relationship = document.getElementById('registration-consenter-relationship');
                const fields = document.getElementById('registration-consenter-fields');
                const selfNote = document.getElementById('registration-consenter-self-note');
                const guardianBasis = document.getElementById('registration-guardian-basis');

                function syncRelationship() {
                    const value = relationship ? relationship.value : 'self';
                    if (fields) fields.style.display = value === 'self' ? 'none' : '';
                    if (selfNote) selfNote.style.display = value === 'self' ? '' : 'none';
                    if (guardianBasis) guardianBasis.style.display = value === 'wali' ? '' : 'none';
                }

                relationship?.addEventListener('change', syncRelationship);
                syncRelationship();

                document.getElementById('registration-consent-form')?.addEventListener('submit', function (e) {
                    if (!userDrew) {
                        e.preventDefault();
                        alert('Tanda tangan pasien atau wali wajib diisi.');
                        return;
                    }
                    hidden.value = canvas.toDataURL('image/png');
                });
            })();
            </script>
        @endif
    </div>
</x-settings-shell>
