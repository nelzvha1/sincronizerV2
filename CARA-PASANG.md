# Cara Pasang File Hasil Audit

File-file di folder ini adalah hasil audit repo https://github.com/nelzvha1/sincronizerV2.git.
**Jangan di-push ke GitHub dulu** — pasang dan tes dulu di laptop.

## 0. Sebelum apa-apa: BACKUP

Tutup dulu aplikasi Synchronizer-nya (tutup browser `localhost:7008` dan exe-nya kalau masih jalan).

Lalu backup folder aslinya:
```
copy folder C:\synchronizer\dataweb\app  ke  C:\synchronizer\dataweb\app.BAK-2026-12-09
```
Atau minimal backup 4 file yang mau diganti (di bawah). Kalau ada yang salah, tinggal balikin file backup-nya.

## 1. File PHP (wajib — langsung efek setelah restart, tanpa build)

Copy file-file ini ke lokasi yang sama di `C:\synchronizer\dataweb\`, timpa file lamanya:

| File di folder ini | Timpa ke |
|---|---|
| `app/Http/Controllers/DapodikController.php` | `C:\synchronizer\dataweb\app\Http\Controllers\DapodikController.php` |
| `app/Helpers/functions.php` | `C:\synchronizer\dataweb\app\Helpers\functions.php` |
| `app/Console/Commands/Kirim.php` | `C:\synchronizer\dataweb\app\Console\Commands\Kirim.php` |
| `app/Console/Commands/Update.php` | `C:\synchronizer\dataweb\app\Console\Commands\Update.php` |

Catatan:
- Tidak perlu `composer install` / `composer update` — tidak ada dependency baru.
- Tidak perlu migrate database.
- File-file ini line ending-nya LF (bawaan repo), file aslimu CRLF — **tidak masalah**, PHP tidak peduli.
- Kalau nanti mau `git pull` dari repo resmi, file-file ini bisa ketimpa update resmi. Jadi simpan dulu perbaikan ini, dan kalau mau push ke repo kamu (`nelzvha1/sincronizerV2`), commit file-file ini di sana biar aman.

## 2. File Vue (opsional — HARUS di-build dulu)

`resources/js/pages/index.vue` cuma menangani error 500 di frontend. Yang dijalankan aplikasi adalah hasil build di `public/build`, **bukan** file `.vue`-nya langsung.

Jadi kalau mau pasang yang ini:
1. Copy `resources/js/pages/index.vue` ke `C:\synchronizer\dataweb\resources\js\pages\index.vue`
2. Buka CMD di `C:\synchronizer\dataweb`, jalankan:
   ```
   npm run build
   ```
   (butuh Node.js + `node_modules` sudah ter-install; kalau belum, `npm install` dulu — ini bisa lama)
3. Restart Synchronizer.

**Kalau langkah ini ribet / gagal, lewati saja dulu.** Perbaikan PHP di langkah 1 sudah cukup untuk membetulkan kirim datanya. Yang Vue ini cuma soal notif error di layar, bukan soal data terkirim atau tidak.

## 3. Restart + tes

1. Jalankan lagi Synchronizer, buka `http://localhost:7008`
2. **Tes Simpan URL dulu:** ubah URL e-Rapor sedikit lalu Simpan (atau Simpan ulang URL yang sama). Sebelumnya ini selalu error 500 (`Undefined variable $data`). Sekarang harus muncul notif "URL e-Rapor SMK v8 berhasil disimpan", tanpa error.
3. **Tes KIRIM DATA:** klik KIRIM DATA, tunggu sampai selesai semua langkah (PTK → Rombel → Peserta Didik Aktif → ... → DUDI).
   - Kalau ada langkah yang gagal, sekarang notif-nya akan menampilkan **Gagal** + alasannya, dan rantai berhenti — itu yang benar. Jangan lanjut paksa, kirim pesan errornya ke Muse.
   - Kalau semua "Berhasil!", cek di e-Rapor: jumlah siswa harus sama dengan di Dapodik.
4. **Cek log:** buka `C:\synchronizer\dataweb\storage\logs\laravel.log`, cari error di jam tes tadi. Yang dicari:
   - Sudah **tidak ada lagi** `Undefined variable $data`
   - Sudah **tidak ada lagi** `Attempt to read property "message" on array`
   - Kalau masih ada error lain, copy potongan log-nya dan kirim ke Muse.
5. **Tes perintah console (opsional):** di CMD, `cd C:\synchronizer\dataweb` lalu `php artisan kirim:dapodik peserta_didik_aktif` — sebelumnya perintah ini selalu fatal, sekarang harus jalan.

## 4. Kalau masih ada siswa yang tidak masuk

Setelah perbaikan di atas, kalau masih ada yang kurang, penyebabnya hampir pasti **data**, bukan kode:
- Cek di Dapodik: rombel-nya ada wali kelasnya? Wali kelasnya terdaftar aktif di tahun ajaran ini?
- Cek: siswa yang hilang itu ada di rombel `jenis_rombel = 1` dan semester aktif?
- Cek di e-Rapor: pesan error apa yang muncul saat kirim (sekarang sudah tampil jujur, tidak lagi "Berhasil!" palsu).

Kirim ke Muse: nama siswa yang hilang + kelasnya + pesan error/notif yang muncul + potongan `laravel.log` terbaru.
