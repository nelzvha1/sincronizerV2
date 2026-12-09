# Laporan Audit — e-Rapor SMK Synchronizer v2.0.0

**Repo:** https://github.com/nelzvha1/sincronizerV2.git (public, 935 file, di-push 09/12/2026 ~10:08 WIB)
**Tanggal audit:** 09/12/2026, setelah user bilang "Ya, lanjut audit repo-nya"
**Cara audit:** clone bersih, baca semua file PHP sebagai teks. Kode TIDAK dijalankan, tidak ada `php` / `composer` / `npm` / `artisan` yang dieksekusi, tidak ada yang di-push ke repo.
**Yang diaudit:** semua file PHP di `app/` dan `routes/` (180 file, tapi intinya 3 file: `app/Http/Controllers/DapodikController.php`, `app/Helpers/functions.php`, `app/Console/Commands/Kirim.php`), plus `resources/js/pages/index.vue` buat alur kirimnya.

> Ringkasan satu kalimat: **bug `$data` yang kemarin itu beneran ada, tapi itu BUKAN satu-satunya penyebab siswa tidak masuk semua.** Ada 2 bug lain yang lebih langsung bikin siswa hilang sebagian, dan semuanya sudah diperbaiki di folder ini.

---

## Yang sudah dicek dan BERSIH (biar tenang)

- Semua relasi Eloquent yang dipakai di `functions.php` (`wali_kelas`, `ptk_terdaftar`, `anggota_rombel`, `registrasi_peserta_didik`, `diterima_dikelas`, `mou`, `akt_pd`, dll) **ada** di model-modelnya. Jadi tidak ada error "undefined relationship".
- Tidak ada lagi pola `$result->...` atau `return $data` tanpa inisialisasi di luar yang dilaporkan di bawah.
- `.env` **tidak ada** di repo (cuma `.env.example`, aman).
- Route API-nya wajar: `sekolah`, `kirim-data`, `register`, `reset`, `login`.

---

## KRITIS — ini yang bikin siswa tidak masuk semua

### B1. `kirim_data()` crash saat Simpan URL — `Undefined variable $data` (SUDAH DIKETAHUI)
- **File:** `app/Http/Controllers/DapodikController.php:492` (dulu), `425-444`
- **Bukti:** `laravel.log` 09/12/2026 jam 09:28, 09:30, 09:37, tiga kali error yang sama.
- **Penyebab:** saat `aksi == 'url'`, kode yang mengisi `$data` dikomentari semua (`/* ... */`), lalu fungsi tetap `return response()->json($data)` → crash 500.
- **Koreksi dari audit ini:** dari `index.vue` ketahuan kalau tombol **KIRIM DATA** itu jalurnya mulai dari `ptk`, bukan dari `url`. Langkah `url` itu cuma tombol **Simpan URL**. Jadi bug ini bikin **Simpan URL selalu error 500** (URL-nya sendiri sudah kesimpan di database sebelum crash, jadi URL tetap tersimpan), tapi bukan yang menghentikan rantai `ptk → pd_aktif`. Yang menghentikan siswa itu B2 + B3 di bawah.
- **Perbaikan:** `$data` diinisialisasi di awal fungsi, respons sukses `url` dibalikin lagi dengan `next = 'ptk'`.

### B2. `kirimDapodik()` crash TEPAT saat e-Rapor menolak data — `$result->message`
- **File:** `app/Helpers/functions.php` (dulu baris 546-547)
- **Penyebab:** `$result = $response->json()` itu mengembalikan **array**, bukan object. Tapi kode error-nya pakai `$result->message` dan `$result->errors`. Di PHP 8 itu langsung fatal: `Attempt to read property "message" on array`.
- **Kenapa ini parah:** error ini cuma muncul kalau e-Rapor mengembalikan HTTP bukan 2xx — alias tepat saat ada data yang ditolak. Jadi saat kirim sedang bermasalah, bukannya mengembalikan pesan error yang jelas, aplikasinya malah crash. Dan karena crash ini terjadi di dalam `chunk(500)`, chunk-chunk siswa berikutnya (chunk 2, 3, dst) **tidak pernah dikirim**. Kalau sekolahmu siswanya > 500 orang, atau ada satu chunk yang ditolak, sisanya hilang diam-diam.
- **Ini kemungkinan besar penyebab langsung "siswa tidak masuk semua".**
- **Perbaikan:** pakai `$result['message']` / `$result['errors']` (array), dengan fallback pesan yang jelas.

### B3. Semua fungsi `get*()` selalu bilang "Berhasil!" walaupun kirimnya GAGAL
- **File:** `app/Helpers/functions.php` — `getPtk`, `getRombonganBelajar`, `getPd`, `getAnggotaPilihan`, `getEkskul`, `getPembelajaran`, `getAnggotaEkskul`, `getDudi` (8 fungsi)
- **Penyebab:** di dalam `chunk(500, ...)`, hasilnya `kirimDapodik()` **dibuang begitu saja** (`kirimDapodik(...);` tanpa ditangkap), lalu fungsi selalu `return` array sukses. Frontend lalu lanjut ke langkah berikutnya dan menampilkan "Berhasil!".
- **Kenapa ini parah:** ini yang bikin keterangannya "siswa masuk semua" padahal di e-Rapor kurang. Angka jumlah di halaman utama itu hitungan dari Dapodik lokal, bukan konfirmasi dari e-Rapor, dan status "Berhasil!" itu tidak pernah dicek ke hasil kirim yang sebenarnya.
- **Perbaikan:** hasil `kirimDapodik()` sekarang ditangkap; kalau ada chunk yang error, chunk berikutnya dihentikan (`return false`) dan fungsi mengembalikan error itu ke frontend, jadi rantai berhenti dengan pesan gagal yang jelas, bukan "Berhasil!" palsu.

### B4. Perintah `php artisan kirim:dapodik` TIDAK PERNAH BISA JALAN
- **File:** `app/Console/Commands/Kirim.php`
- **Penyebab (4 lapis):**
  1. Semua `get*()` dipanggil **tanpa argumen `$data_sync`** (padahal wajib) → selalu fatal `ArgumentCountError`.
  2. `$text` / `$next` baru diisi **setelah** `get*()` dipanggil.
  3. Hasil `get*()` (yang isinya cuma array status "Berhasil!") malah dikirim ulang lewat `kirimDapodik()` sebagai data — jadi yang terkirim ke e-Rapor itu bukan data PTK/siswa, tapi array status.
  4. `$satuan` tidak pernah diisi kalau argumen diberikan di command line (blok `if`-nya kosong), lalu dipakai di bawah → undefined variable. Dan `handle()` membaca `$dapodik['notif']['text']`, padahal hasil `get*()` tidak punya key `notif`.
- **Perbaikan:** `kirim_data()` ditulis ulang — susun `$data_sync` dulu, panggil `get*()` dengan argumen lengkap, kembalikan statusnya langsung tanpa kirim ulang. `$satuan` diperbaiki, `$dapodik['text']` dipakai sebagai ganti `notif`.

---

## TINGGI

### B5. `kirimDapodik()` / `cekSekolah()` / `registrasi()` — catch-nya salah sasaran
- **File:** `app/Helpers/functions.php` (3 fungsi)
- **Penyebab:** `catch (RequestException $e)` saja. Tapi Http client tanpa `->throw()` tidak pernah melempar `RequestException` untuk HTTP error; gagal koneksi (e-Rapor mati, URL salah) melempar `ConnectionException` yang **tidak ditangkap** → 500 tanpa pesan. Selain itu `$e->response->status()` dipanggil tanpa cek null — kalau response-nya null, ikut fatal. Dan kalau exception lolos, `$data` tidak terdefinisi saat `return $data`.
- **Perbaikan:** tangkap `\Throwable`, cek `$e->response` dulu sebelum baca status, `$data` diinisialisasi di awal, guard URL kosong.

### B6. `sekolah()` crash kalau sekolah tidak ketemu di Dapodik
- **File:** `app/Http/Controllers/DapodikController.php` (~387-405)
- **Penyebab:** `$sekolah` cuma diisi di dalam `if ($dapodik)`, tapi di bawahnya tetap dipakai `$sekolah` dan `$dapodik->npsn` tanpa cek. Kalau `sekolah_id` tidak ada di Dapodik → fatal. Polanya sama persis dengan bug `$data`.
- **Perbaikan:** kalau `$dapodik` null, kembalikan JSON error 404 yang jelas.

### B7. Perintah update (`app:update`) pull dari repo yang salah + hapus file lokal
- **File:** `app/Console/Commands/Update.php`
- **Penyebab:** `git pull https://github.com/masadi/synchronizer.git` — repo itu bukan remote aplikasi ini (dan kemungkinan tidak ada). Setelah itu `git clean -df` **menghapus semua file lokal yang belum di-commit**, termasuk perbaikan lokal. Urutannya juga aneh: `stash` tapi tidak pernah `stash pop`.
- **Perbaikan:** pull dari `origin main`, hapus `git clean -df`, tambahkan `git stash pop`.

### B8. Frontend tidak menangani HTTP 500 — rantai kirim berhenti diam-diam
- **File:** `resources/js/pages/index.vue` (`kirimData()` dan `storeUrl()`)
- **Penyebab:** `$api` cuma punya `onResponse`, tidak ada `onResponseError`. Handler global di `resources/js/utils/api.js` cuma menangani 401 (logout). Kalau server mengembalikan 500 di tengah rantai, `onResponse` tidak jalan, langkah berikutnya tidak dipanggil, tidak ada notif, tombol tetap loading.
- **Perbaikan:** ditambahkan `onResponseError` di kedua tempat, menampilkan notif error + mereset tombol.
- **Catatan:** file `.vue` ini **harus di-build ulang** (`npm run build`) baru efeknya terasa, karena yang dijalankan aplikasi adalah hasil build di `public/build`. Lihat `CARA-PASANG.md`.

---

## SEDANG

### B9. `periode_aktif()` crash kalau tidak ada semester aktif
- **File:** `app/Helpers/functions.php:41-45` dan `app/Http/Controllers/DapodikController.php:371-374`
- **Penyebab:** `Semester::find(...)` / `->first()` bisa `null`, lalu langsung diakses `->tanggal_mulai`. Dipakai saat kirim `pd_keluar` (`jenis_keluar` status 0).
- **Perbaikan:** kembalikan `[null, null]` kalau tidak ketemu, jangan akses property null.

### B10. `getDudi()` ada `return` yang tidak pernah tercapai
- **File:** `app/Helpers/functions.php` (akhir `getDudi`)
- **Penyebab:** `return $data;` setelah `return [...]` — tidak pernah jalan, dan `$data` di situ cuma hasil `chunk()` (bool). Dihapus.

### B11. `jenis_keluar()` — `orWhereNull` tidak dikelompokkan
- **File:** `app/Helpers/functions.php:26-40`
- **Penyebab:** `orWhereNull('jenis_keluar_id')` ditulis di tengah rantai `where` tanpa closure, jadi logika OR-nya rapuh dan gampang bocor kalau ada kondisi lain ditambahkan. Hasil akhirnya saat ini masih sama dengan yang dimaksud (cabang OR-nya tetap terfilter `sekolah_id` + `soft_delete`), tapi ini jebakan.
- **Perbaikan:** dibungkus closure: `(jenis_keluar TIDAK 2-9 ATAU null) DAN soft_delete=0 DAN sekolah_id=X`. Pola yang sama di `index()` (hitung Peserta Didik Aktif) **tidak** diubah, supaya angka yang tampil tidak berubah.

### B12. `index()` — `cek_sekolah` bisa crash kalau data sekolah lokal kosong
- **File:** `app/Http/Controllers/DapodikController.php` (~331)
- **Penyebab:** `$user->sekolah->npsn` diakses padahal yang dicek cuma `$user->erapor`. Kalau `$user->sekolah` null tapi erapor ada → fatal.
- **Perbaikan:** tambahkan `$user->sekolah &&` di kondisinya.

### B13. Pesan error kirim yang menyesatkan
- **File:** `app/Helpers/functions.php` (`kirimDapodik`, cabang gagal)
- **Penyebab:** notif error-nya tertulis `'text' => 'Data Dapodik berhasil dikirim'` — padahal itu cabang GAGAL.
- **Perbaikan:** diganti `'Data Dapodik gagal dikirim'`.

---

## Bukan bug kode, tapi bisa bikin siswa tidak masuk (cek di Dapodik)

- **D1. Wali kelas wajib aktif.** `getPd()` dan `getRombonganBelajar()` mensyaratkan rombel punya wali kelas yang `ptk_terdaftar`-nya aktif di tahun ajaran itu. Satu rombel yang wali kelasnya kosong / PTK-nya tidak terdaftar tahun ini → **seluruh siswa rombel itu tidak terkirim**, diam-diam. Cek di Dapodik: semua rombel ada wali kelasnya dan wali kelasnya terdaftar aktif.
- **D2. `getPd()` cuma kirim `jenis_rombel = 1`.** Siswa di rombel jenis 8/9 tidak ikut di `pd_aktif` (baris yang `whereIn([1,8,9])` dikomentari). Ini kayaknya disengaja, tapi dicatat.
- **D3. Chunk 500.** Siswa dikirim per 500 orang. Sebelum perbaikan B2+B3, satu chunk yang gagal menghentikan semua chunk sesudahnya.
- **D4. Angka di halaman utama itu hitungan Dapodik lokal**, bukan konfirmasi e-Rapor. Jadi "jumlah siswa" yang tampil tidak membuktikan mereka sudah masuk e-Rapor.

---

## Dicatat, TIDAK di-patch (di luar jalur sinkron)

- **`AuthController.php`**: kode 2FA di `SocialLogin()` tidak pernah jalan karena ada `return` di atasnya (dead code); ada email hardcode `achmadi551@guru.smp.belajar.id` yang diberi ability PTK; `User::create` pakai password `12345678` dan field `provider`/`provider_id` dikomentari. Tidak berpengaruh ke kirim data, tapi sebaiknya dibersihkan terpisah — jangan diutak-atik bareng perbaikan sinkron ini.
- **`.env.example` berisi `APP_DEBUG=true`.** Kalau `.env` asli di laptop juga `true`, halaman error 500 menampilkan stack trace lengkap ke browser. Sebaiknya ubah jadi `APP_DEBUG=false` di `.env` laptop (bukan di repo).

---

## File yang diperbaiki (di folder ini)

| File | Yang diperbaiki |
|---|---|
| `app/Http/Controllers/DapodikController.php` | B1 (init `$data` + respons `url` + `next='ptk'`), B6, B9, B12 |
| `app/Helpers/functions.php` | B2, B3 (8 fungsi `get*`), B5, B9, B10, B11, B13 |
| `app/Console/Commands/Kirim.php` | B4 (tulis ulang `kirim_data()` + `$satuan` + `notif`) |
| `app/Console/Commands/Update.php` | B7 (pull `origin main`, hapus `git clean -df`) |
| `resources/js/pages/index.vue` | B8 (`onResponseError`) — **butuh `npm run build`, lihat CARA-PASANG.md** |

Cara pasangnya ada di `CARA-PASANG.md` di folder yang sama.
