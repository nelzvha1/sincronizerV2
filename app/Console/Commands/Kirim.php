<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Semester;
use App\Models\User;

class Kirim extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'kirim:dapodik {satuan?}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Kirim Data Dapodik ke e-Rapor SMK v8';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $user = User::with('sekolah')->first();
        if($user){
            if($user->sekolah_id){
                if($user->sekolah && $user->sekolah->url_erapor){
                    $list_data = [
                        'semua_data',
                        'ptk', 
                        'rombongan_belajar', 
                        'peserta_didik_aktif', 
                        'peserta_didik_keluar', 
                        'anggota_rombel_pilihan',
                        'pembelajaran', 
                        'ekstrakurikuler', 
                        'anggota_ekskul',
                        'dudi'
                    ];
                    // FIX: di kode lama, kalau argumen satuan diberikan, $satuan
                    // tidak pernah diisi (blok if-nya kosong) lalu dipakai di bawah.
                    $satuan = $this->argument('satuan');
                    if(!$satuan){
                        $satuan = $this->choice(
                            'Pilih data untuk di kirim ke e-Rapor SMK v8!',
                            $list_data
                        );
                        $this->info($satuan);
                    }
                    $data = collect($list_data);
                    if($satuan != 'semua_data'){
                        if($data->contains($satuan)){
                            $dapodik = $this->kirim_data($satuan, $user);
                            $this->info($dapodik['text'] ?? 'Gagal mengirim data');
                        } else {
                            $this->error('Permintaan '.$satuan.' tidak ditemukan');
                        }
                    } else {
                        $data->forget(0);
                        foreach($data as $d){
                            $dapodik = $this->kirim_data($d, $user);
                            $this->info($dapodik['text'] ?? 'Gagal mengirim data');
                        }
                    }
                } else {
                    $this->error('URL e-Rapor SMK v8 belum di input!');
                }
            } else {
                $this->error('Sekolah tidak ditemukan!');
            }
        } else {
            $this->error('Aplikasi belum diaktifkan!');
        }
    }
    private function kirim_data($aksi, $user){
        $semester = Semester::where('periode_aktif', 1)->first();
        if(!$semester){
            return [
                'color' => 'error',
                'icon' => 'tabler-xbox-x',
                'title' => 'Gagal!',
                'text' => 'Semester aktif tidak ditemukan',
                'next' => FALSE,
            ];
        }
        if(!$aksi){
            return [
                'color' => 'error',
                'icon' => 'tabler-xbox-x',
                'title' => 'Gagal!',
                'text' => 'Aksi tidak dikenal',
                'next' => FALSE,
            ];
        }
        // FIX: di kode lama, get*() dipanggil TANPA argumen $data_sync (wajib),
        // sehingga selalu fatal ArgumentCountError — perintah kirim:dapodik
        // tidak pernah bisa jalan sama sekali. Selain itu $text/$next baru
        // diisi SETELAH get*() dipanggil, dan hasilnya ($items) yang isinya
        // cuma array status "Berhasil!" malah dikirim ulang lewat kirimDapodik
        // sebagai data. Sekarang: susun $data_sync dulu, get*() yang mengirim
        // datanya sendiri per chunk, dan kembalikan statusnya langsung.
        $map = [
            'ptk' => ['Data PTK', 'rombongan_belajar'],
            'rombongan_belajar' => ['Data Rombongan Belajar', 'peserta_didik_aktif'],
            'peserta_didik_aktif' => ['Data Peserta Didik Aktif', 'peserta_didik_keluar'],
            'peserta_didik_keluar' => ['Data Peserta Didik Keluar', 'anggota_rombel_pilihan'],
            'anggota_rombel_pilihan' => ['Data Anggota Rombel Matpel Pilihan', 'pembelajaran'],
            'pembelajaran' => ['Data Pembelajaran', 'ekstrakurikuler'],
            'ekstrakurikuler' => ['Data Ekstrakurikuler', 'anggota_ekskul'],
            'anggota_ekskul' => ['Data Anggota Ekstrakurikuler', 'dudi'],
            'dudi' => ['Data DUDI', FALSE],
        ];
        if(!isset($map[$aksi])){
            return [
                'color' => 'error',
                'icon' => 'tabler-xbox-x',
                'title' => 'Gagal!',
                'text' => 'Permintaan '.$aksi.' tidak ditemukan',
                'next' => FALSE,
            ];
        }
        [$text, $next] = $map[$aksi];
        $data_sync = [
            'sekolah_id' => $user->sekolah_id,
            'npsn' => $user->sekolah->npsn,
            'tahun_ajaran_id' => $semester->tahun_ajaran_id,
            'semester_id' => $semester->semester_id,
            'table' => $aksi,
            'text' => $text,
            'next' => $next,
        ];
        switch($aksi){
            case 'ptk': return getPtk($user->sekolah_id, $semester->tahun_ajaran_id, $data_sync);
            case 'rombongan_belajar': return getRombonganBelajar($user->sekolah_id, $semester->tahun_ajaran_id, $semester->semester_id, $data_sync);
            case 'peserta_didik_aktif': return getPd(1, $user->sekolah_id, $semester->tahun_ajaran_id, $semester->semester_id, $data_sync);
            case 'peserta_didik_keluar': return getPd(0, $user->sekolah_id, $semester->tahun_ajaran_id, $semester->semester_id, $data_sync);
            case 'anggota_rombel_pilihan': return getAnggotaPilihan($user->sekolah_id, $semester->tahun_ajaran_id, $semester->semester_id, $data_sync);
            case 'pembelajaran': return getPembelajaran($user->sekolah_id, $semester->tahun_ajaran_id, $semester->semester_id, $data_sync);
            case 'ekstrakurikuler': return getEkskul($user->sekolah_id, $semester->tahun_ajaran_id, $semester->semester_id, $data_sync);
            case 'anggota_ekskul': return getAnggotaEkskul($user->sekolah_id, $semester->tahun_ajaran_id, $semester->semester_id, $data_sync);
            case 'dudi': return getDudi($user->sekolah_id, $semester->tahun_ajaran_id, $semester->semester_id, $data_sync);
        }
    }
}
