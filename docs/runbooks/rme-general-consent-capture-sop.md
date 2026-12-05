---
kb_status: unverified
kb_verified_against: fd517f34
kb_updated: 2026-12-06
---

# SOP — Pengambilan Persetujuan Umum (General Consent) sebelum pendaftaran kunjungan

> **DRAFT — reconcile with PR-B/PR-C/PR-D before merge.** Dokumen ini menjelaskan desain yang telah disetujui Owner
> untuk RME-PREVISIT-CONSENT-GATE-1 (rule 252). Fitur ini **belum** diimplementasikan di cabang dasar, belum
> di-deploy, dan **belum aktif**. Nama tombol, label layar, dan pesan di bawah adalah rancangan; PR-D menetapkan teks
> final dan memperbarui SOP ini. Teks Persetujuan Umum (OD-PVC-2) masih **TERBUKA**; SOP ini tidak memuat dan tidak
> boleh dianggap memuat teks klinis.

**Sprint:** RME-PREVISIT-CONSENT-GATE-1 — [sprint record](../sprints/rme-previsit-consent-gate-1.md).
**Aturan:** `.cursor/rules/252-rme-previsit-general-consent-gate.mdc`.
**Berlaku untuk:** Front Office, Admin Klinik, Supervisor RME (cadangan) di cabang RME. **Tidak** untuk Dokter atau
Kasir (OD-PVC-12, rancangan).
**Status klinis:** draf untuk ditinjau Clinic Management dan Clinical Lead sebelum aktivasi.

---

## 0. Prinsip

1. Persetujuan Umum **berbeda** dari Persetujuan Tindakan Medis (PTM). PTM tetap ditandatangani setelah dokter menekan
   "Mulai Pemeriksaan", di ruang tindakan, dengan tanda tangan dokter. SOP ini tidak mengubah alur PTM.
2. Satu kunjungan = satu Persetujuan Umum baru, ditandatangani **hari itu** (WITA), **di cabang ini**. Berlaku juga
   untuk kunjungan KONTROL, kunjungan ulang, dan pasien lama.
3. Persetujuan yang belum dipakai gugur pada akhir hari klinis. Persetujuan yang sudah dipakai tidak bisa dipakai lagi,
   termasuk bila kunjungannya dibatalkan.
4. **Tidak ada jalan pintas.** Tidak ada pengecualian peran (termasuk Super Admin), tidak ada mode darurat di sistem.
5. Nomor identitas (KTP/NIK) **selalu tersamar** di layar dan dokumen ini. Cocokkan identitas dengan kartu fisik,
   bukan dengan layar (CG-11).

## 1. Langkah pengambilan

1. **Cari pasien.** Gunakan pencarian pasien yang ada. Pasien baru dibuat dulu melalui data induk pasien (No. RM
   terbit), **baru** kemudian Persetujuan Umum. Mode "pasien baru" pada form Kunjungan Baru ditolak saat gerbang aktif.
2. **Verifikasi identitas.** Cocokkan nama, tanggal lahir, dan No. RM dengan kartu identitas fisik. Untuk tanda tangan
   pasien sendiri, **jangan** mengetik data pasien ke kolom penanda tangan: sistem menyalinnya.
3. **Periksa cabang.** Pastikan cabang yang tampil adalah cabang tempat pasien berada. Cabang berasal dari sistem dan
   tidak bisa diganti di form.
4. **Pilih penanda tangan.**
   - Pasien sendiri: hanya bila pasien berusia ≥ 18 tahun pada hari ini. Pasien tanpa tanggal lahir harus dilengkapi
     tanggal lahirnya dulu (sistem menolak).
   - Anak di bawah umur atau pasien yang tidak dapat menandatangani: pilih hubungan (wali, orang tua, pasangan, …),
     isi nama penanda tangan dan dasar kewenangan wali; nomor identitas penanda tangan bila tersedia.
5. **Serahkan tablet ke pasien** (mode menghadap pasien). Pasien (atau wali) membaca seluruh teks di layar; berikan
   salinan cetak bila diminta.
6. **Pasien menandatangani sendiri.** Petugas **tidak pernah** menyentuh kanvas. Bila tersentuh tidak sengaja:
   hapus dan ulangi.
7. **Konfirmasi.** Pasien mencentang konfirmasi telah membaca; petugas menekan "Simpan". Layar menampilkan nomor
   persetujuan dan status "Persetujuan umum valid (berlaku hari ini)".
8. **Daftarkan kunjungan.** Tombol pendaftaran aktif hanya dengan persetujuan yang valid; server tetap memeriksa ulang.
   Bila sistem menolak, bacakan pesannya kepada pasien:
   "Pendaftaran kunjungan tidak dapat dilakukan karena pasien belum menandatangani formulir persetujuan yang
   diwajibkan."
   **Jangan pernah** mencoba lagi dengan persetujuan pasien lain, hari lain, atau cabang lain.

## 2. Kesalahan dan koreksi

- Penanda tangan salah, pasien salah, atau data salah: **Supervisor** membatalkan (void) dengan alasan (≥ 10 karakter),
  lalu pasien menandatangani persetujuan baru. Tidak pernah mengedit, tidak pernah memakai ulang.
- Persetujuan sudah terhubung ke kunjungan yang masih `registered`/`waiting`: Supervisor membatalkan persetujuan, lalu
  — sebagai langkah terpisah — membatalkan kunjungan **hanya bila kunjungan belum memiliki catatan apa pun** (resep,
  rekam medis, invoice, dsb.). Sistem memeriksa dan menolak bila ada catatan; kasus itu dieskalasi ke Supervisor RME
  dan Clinical Lead.
- Kunjungan sudah `in_progress` atau lebih lanjut: pembatalan persetujuan **ditolak**; sistem mencatat ketidaksesuaian;
  perawatan berjalan di bawah PTM. Laporkan ke Supervisor RME.

## 3. Penolakan dan keadaan khusus

- **Pasien menolak menandatangani:** tidak ada kunjungan yang didaftarkan. Ikuti skrip penolakan klinik (disusun oleh
  Clinic Management; belum ada).
- **Keadaan darurat:** ikuti SOP darurat klinik (OD-PVC-5, **PENDING**). Sistem tidak menyediakan pendaftaran darurat
  tanpa persetujuan dan tidak boleh digambarkan demikian. Lihat persyaratan SOP darurat di
  [runbook aktivasi](rme-previsit-consent-gate-activation-runbook.md), bagian "Emergency SOP — requirements".
- **Sistem dalam status SUSPENDED:** **semua** pendaftaran kunjungan ditolak, dengan atau tanpa persetujuan. Ini
  disengaja (AM-1). Prosedur klinik selama periode ini membutuhkan keputusan Owner tersendiri.

## 4. Yang tidak boleh

- Petugas menggambar tanda tangan, atau mengarahkan tangan pasien.
- Menyimpan, memotret, atau mengirim gambar tanda tangan di luar sistem.
- Menuliskan nomor identitas lengkap di catatan, chat, atau dokumen lain.
- Memakai pasien sungguhan untuk uji coba (UAT hanya dengan identitas uji khusus, rule 221).

## 5. Batas klaim

Sistem membuktikan akun petugas, cabang, perangkat (bila terdaftar), waktu server, dan keutuhan isi (hash). Sistem
**tidak** membuktikan siapa yang secara fisik menggambar tanda tangan. Pengawasan petugas dan audit sampel berkala
adalah mitigasi, bukan bukti.
