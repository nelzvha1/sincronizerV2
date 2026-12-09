<?php
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Client\RequestException;
use App\Models\Sekolah;
use App\Models\Ptk;
use App\Models\RombonganBelajar;
use App\Models\PesertaDidik;
use App\Models\Semester;
use App\Models\AnggotaRombel;
use App\Models\KelasEkskul;
use App\Models\Pembelajaran;
use App\Models\Dudi;

function prepare_send($str){
    return rawurlencode(base64_encode(gzcompress(encryptor(serialize($str)))));
}
function prepare_receive($str){
    return unserialize(decryptor(gzuncompress(base64_decode(rawurldecode($str)))));
}
function encryptor($str){
    return $str;
}
function decryptor($str){
    return $str;
}
function jenis_keluar($query, $status, $sekolah_id, $semester_id){
    if($status){
        // FIX: orWhereNull di kode lama tidak dikelompokkan, jadi logika OR-nya
        // bisa bocor ke kondisi lain. Dibungkus closure supaya jelas:
        // (jenis_keluar TIDAK 2-9 ATAU masih null) DAN soft_delete=0 DAN sekolah_id=X
        $query->where(function($q){
            $q->whereNotIn('jenis_keluar_id', ['2', '3', '4', '5', '6', '7', '8', '9']);
            $q->orWhereNull('jenis_keluar_id');
        });
        $query->where('soft_delete', 0);
        $query->where('sekolah_id', $sekolah_id);
    } else {
        $query->whereIn('jenis_keluar_id', ['2', '3', '4', '5', '6', '7', '8', '9']);
        $query->whereBetween('tanggal_keluar', periode_aktif($semester_id));
        $query->where('soft_delete', 0);
        $query->where('sekolah_id', $sekolah_id);
    }
}
function periode_aktif($semester_id){
    $find = Semester::find($semester_id);
    if (!$find) {
        // FIX: Semester::find() bisa null; akses ->tanggal_mulai langsung fatal.
        return [null, null];
    }
    $data = [$find->tanggal_mulai, $find->tanggal_selesai];
    return $data;
}
function getSekolah($sekolah_id, $tahun_ajaran_id){
    return Sekolah::find($sekolah_id);
}
function getPtk($sekolah_id, $tahun_ajaran_id, $data_sync){
    $gagal = null; // FIX: menampung hasil kirimDapodik yang gagal
    Ptk::with([
        'ptk_terdaftar' => function($query) use ($sekolah_id, $tahun_ajaran_id){
            $query->where('sekolah_id', $sekolah_id);
            $query->where('tahun_ajaran_id', $tahun_ajaran_id);
            $query->whereNull('jenis_keluar_id');
            $query->where('soft_delete', 0);
        },
        'tugas_tambahan' => function($query){
            $query->where('soft_delete', 0);
            $query->whereNull('tst_tambahan');
        },
        'rwy_pend_formal' => function($query){
            $query->where('gelar_akademik_id', '<>', 99999);
		    $query->whereNotNull('gelar_akademik_id');
            $query->where('soft_delete', 0);
        },
        'wilayah' => function($query){
            $query->with(['parrentRecursive']);
        }
    ])->where(function($query) use ($sekolah_id, $tahun_ajaran_id){
        $query->where('soft_delete', 0);
        $query->whereHas('ptk_terdaftar', function($query) use ($sekolah_id, $tahun_ajaran_id){
            $query->where('sekolah_id', $sekolah_id);
            $query->where('tahun_ajaran_id', $tahun_ajaran_id);
            $query->whereNull('jenis_keluar_id');
            $query->where('soft_delete', 0);
        });
    })->orderBy('ptk_id')->chunk(500, function($items) use ($data_sync, &$gagal){
        $data_sync['json'] = prepare_send(json_encode($items));
        // FIX: hasil kirimDapodik() di kode lama dibuang begitu saja, jadi
        // chunk yang ditolak e-Rapor tetap dilaporkan "Berhasil!".
        $hasil = kirimDapodik($data_sync, $data_sync['text'], $data_sync['next']);
        if (($hasil['color'] ?? '') === 'error') {
            $gagal = $hasil;
            return false; // hentikan chunk berikutnya, jangan lanjut kirim
        }
    });
    // FIX: kalau ada chunk yang gagal, laporkan gagal itu — jangan klaim berhasil.
    if ($gagal) {
        return $gagal;
    }
    return [
        'icon' => 'tabler-check',
        'color' => 'success',
        'title' => 'Berhasil!',
        'text' => $data_sync['text'].' berhasil dikirim',
        'next' => $data_sync['next'],
    ];
}
function getRombonganBelajar($sekolah_id, $tahun_ajaran_id, $semester_id, $data_sync){
    $gagal = null; // FIX: menampung hasil kirimDapodik yang gagal
    RombonganBelajar::with([
        'jurusan_sp' => function($query){
            $query->where('soft_delete', 0);
            $query->with([
                'jurusan' => function($query){
                    $query->whereNull('expired_date');
                },
            ]);
        },
        'kurikulum' => function($query){
            $query->whereNull('expired_date');
        },
        'wali_kelas',
    ])->where(function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
        $query->whereHas('wali_kelas', function($query) use ($sekolah_id, $tahun_ajaran_id){
            $query->where('soft_delete', 0);
            $query->whereHas('ptk_terdaftar', function($query) use ($sekolah_id, $tahun_ajaran_id){
                $query->where('sekolah_id', $sekolah_id);
                $query->where('tahun_ajaran_id', $tahun_ajaran_id);
                $query->whereNull('jenis_keluar_id');
                $query->where('soft_delete', 0);
            });
        });
        $query->where('semester_id', $semester_id);
		$query->where('sekolah_id', $sekolah_id);
        $query->whereIn('jenis_rombel', [1, 8, 9, 16]);
        $query->where('soft_delete', 0);
    })->orderBy('rombongan_belajar_id')->chunk(500, function($items) use ($data_sync, &$gagal){
        $data_sync['json'] = prepare_send(json_encode($items));
        // FIX: hasil kirimDapodik() di kode lama dibuang begitu saja, jadi
        // chunk yang ditolak e-Rapor tetap dilaporkan "Berhasil!".
        $hasil = kirimDapodik($data_sync, $data_sync['text'], $data_sync['next']);
        if (($hasil['color'] ?? '') === 'error') {
            $gagal = $hasil;
            return false; // hentikan chunk berikutnya, jangan lanjut kirim
        }
    });
    // FIX: kalau ada chunk yang gagal, laporkan gagal itu — jangan klaim berhasil.
    if ($gagal) {
        return $gagal;
    }
    return [
        'icon' => 'tabler-check',
        'color' => 'success',
        'title' => 'Berhasil!',
        'text' => $data_sync['text'].' berhasil dikirim',
        'next' => $data_sync['next'],
    ];
}
function getPd($status, $sekolah_id, $tahun_ajaran_id, $semester_id, $data_sync){
    $gagal = null; // FIX: menampung hasil kirimDapodik yang gagal
    PesertaDidik::with([
        'anggota_rombel' => function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
            $query->where('soft_delete', 0);
            $query->withWhereHas('rombongan_belajar', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
                $query->where('soft_delete', 0);
                $query->where('sekolah_id', $sekolah_id);
                $query->where('semester_id', $semester_id);
                //$query->whereIn('jenis_rombel', [1, 8, 9]);
                $query->where('jenis_rombel', 1);
                $query->whereHas('wali_kelas', function($query) use ($sekolah_id, $tahun_ajaran_id){
                    $query->where('soft_delete', 0);
                    $query->whereHas('ptk_terdaftar', function($query) use ($sekolah_id, $tahun_ajaran_id){
                        $query->where('sekolah_id', $sekolah_id);
                        $query->where('tahun_ajaran_id', $tahun_ajaran_id);
                        $query->whereNull('jenis_keluar_id');
                        $query->where('soft_delete', 0);
                    });
                });
            });
        },
        'wilayah' => function($query){
            $query->with(['parrentRecursive']);
        },
        'registrasi_peserta_didik' => function($query) use ($status, $sekolah_id, $semester_id){
            jenis_keluar($query, $status, $sekolah_id, $semester_id);
        },
        'diterima_dikelas' => function($query) use ($status, $sekolah_id){
            $query->with(['rombongan_belajar' => function($query){
                $query->select('rombongan_belajar_id', 'nama');
                $query->where('soft_delete', 0);
            }]);
            $query->where('jenis_pendaftaran_id', 1);
            $query->where('soft_delete', 0);
            $query->whereHas('rombongan_belajar', function($query) use ($sekolah_id){
                $query->where('soft_delete', 0);
                $query->where('sekolah_id', $sekolah_id);
                $query->where('jenis_rombel', 1);
            });
            $query->orWhere('jenis_pendaftaran_id', 2);
            $query->where('soft_delete', 0);
            $query->whereHas('rombongan_belajar', function($query) use ($sekolah_id){
                $query->where('soft_delete', 0);
                $query->where('sekolah_id', $sekolah_id);
                $query->where('jenis_rombel', 1);
            });
        }
    ])->where(function($query) use ($status, $sekolah_id, $tahun_ajaran_id, $semester_id){
        $query->whereHas('registrasi_peserta_didik', function($query) use ($status, $sekolah_id, $semester_id){
            jenis_keluar($query, $status, $sekolah_id, $semester_id);
        });
        $query->whereHas('anggota_rombel', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
            $query->where('soft_delete', 0);
            $query->whereHas('rombongan_belajar', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
                $query->where('soft_delete', 0);
                $query->where('sekolah_id', $sekolah_id);
                $query->where('semester_id', $semester_id);
                //$query->whereIn('jenis_rombel', [1, 8, 9]);
                $query->where('jenis_rombel', 1);
                $query->whereHas('wali_kelas', function($query) use ($sekolah_id, $tahun_ajaran_id){
                    $query->where('soft_delete', 0);
                    $query->whereHas('ptk_terdaftar', function($query) use ($sekolah_id, $tahun_ajaran_id){
                        $query->where('sekolah_id', $sekolah_id);
                        $query->where('tahun_ajaran_id', $tahun_ajaran_id);
                        $query->whereNull('jenis_keluar_id');
                        $query->where('soft_delete', 0);
                    });
                });
            });
        });
    })->orderBy('peserta_didik_id')->chunk(500, function($items) use ($data_sync, &$gagal){
        $data_sync['json'] = prepare_send(json_encode($items));
        // FIX: hasil kirimDapodik() di kode lama dibuang begitu saja, jadi
        // chunk yang ditolak e-Rapor tetap dilaporkan "Berhasil!".
        $hasil = kirimDapodik($data_sync, $data_sync['text'], $data_sync['next']);
        if (($hasil['color'] ?? '') === 'error') {
            $gagal = $hasil;
            return false; // hentikan chunk berikutnya, jangan lanjut kirim
        }
    });
    // FIX: kalau ada chunk yang gagal, laporkan gagal itu — jangan klaim berhasil.
    if ($gagal) {
        return $gagal;
    }
    return [
        'icon' => 'tabler-check',
        'color' => 'success',
        'title' => 'Berhasil!',
        'text' => $data_sync['text'].' berhasil dikirim',
        'next' => $data_sync['next'],
    ];
}
function getAnggotaPilihan($sekolah_id, $tahun_ajaran_id, $semester_id, $data_sync){
    $gagal = null; // FIX: menampung hasil kirimDapodik yang gagal
    AnggotaRombel::with(['rombongan_belajar', 'pd' => function($query){
        $query->where('soft_delete', 0);
    }])->where(function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
        $query->whereHas('rombongan_belajar', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
            $query->where('semester_id', $semester_id);
            $query->where('sekolah_id', $sekolah_id);
            $query->where('soft_delete', 0);
            $query->where('jenis_rombel', 16);
            $query->whereHas('wali_kelas', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
                $query->where('soft_delete', 0);
                $query->whereHas('ptk_terdaftar', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
                    $query->where('sekolah_id', $sekolah_id);
                    $query->where('tahun_ajaran_id', $tahun_ajaran_id);
                    $query->whereNull('jenis_keluar_id');
                    $query->where('soft_delete', 0);
                });
            });
        });
        $query->whereHas('peserta_didik', function($query){
            $query->where('peserta_didik.soft_delete', 0);
            $query->where('registrasi_peserta_didik.soft_delete', 0);
            $query->whereNull('jenis_keluar_id');
        });
        $query->where('soft_delete', 0);
    })->orderBy('anggota_rombel_id')->chunk(500, function($items) use ($data_sync, &$gagal){
        $data_sync['json'] = prepare_send(json_encode($items));
        // FIX: hasil kirimDapodik() di kode lama dibuang begitu saja, jadi
        // chunk yang ditolak e-Rapor tetap dilaporkan "Berhasil!".
        $hasil = kirimDapodik($data_sync, $data_sync['text'], $data_sync['next']);
        if (($hasil['color'] ?? '') === 'error') {
            $gagal = $hasil;
            return false; // hentikan chunk berikutnya, jangan lanjut kirim
        }
    });
    // FIX: kalau ada chunk yang gagal, laporkan gagal itu — jangan klaim berhasil.
    if ($gagal) {
        return $gagal;
    }
    return [
        'icon' => 'tabler-check',
        'color' => 'success',
        'title' => 'Berhasil!',
        'text' => $data_sync['text'].' berhasil dikirim',
        'next' => $data_sync['next'],
    ];
}
function getEkskul($sekolah_id, $tahun_ajaran_id, $semester_id, $data_sync){
    $gagal = null; // FIX: menampung hasil kirimDapodik yang gagal
    KelasEkskul::with([
        'rombongan_belajar' => function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
            $query->where('soft_delete', 0);
            $query->withWhereHas('wali_kelas', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
                $query->where('soft_delete', 0);
                $query->whereHas('ptk_terdaftar', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
                    $query->where('sekolah_id', $sekolah_id);
                    $query->where('tahun_ajaran_id', $tahun_ajaran_id);
                    $query->whereNull('jenis_keluar_id');
                    $query->where('soft_delete', 0);
                });
            });
            $query->with(['ruang' => function($query){
                $query->where('soft_delete', 0);
                $query->select('id_ruang', 'nm_ruang');
            }]);
        },
    ])->where(function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
        $query->where('soft_delete', 0);
        $query->whereHas('rombongan_belajar', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
            $query->where('soft_delete', 0);
            $query->where('semester_id', $semester_id);
            $query->where('sekolah_id', $sekolah_id);
            $query->where('jenis_rombel', 51);
            $query->whereHas('wali_kelas', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
                $query->where('soft_delete', 0);
                $query->whereHas('ptk_terdaftar', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
                    $query->where('sekolah_id', $sekolah_id);
                    $query->where('tahun_ajaran_id', $tahun_ajaran_id);
                    $query->whereNull('jenis_keluar_id');
                    $query->where('soft_delete', 0);
                });
            });
        });
    })->orderBy('id_kelas_ekskul')->chunk(500, function($items) use ($data_sync, &$gagal){
        $data_sync['json'] = prepare_send(json_encode($items));
        // FIX: hasil kirimDapodik() di kode lama dibuang begitu saja, jadi
        // chunk yang ditolak e-Rapor tetap dilaporkan "Berhasil!".
        $hasil = kirimDapodik($data_sync, $data_sync['text'], $data_sync['next']);
        if (($hasil['color'] ?? '') === 'error') {
            $gagal = $hasil;
            return false; // hentikan chunk berikutnya, jangan lanjut kirim
        }
    });
    // FIX: kalau ada chunk yang gagal, laporkan gagal itu — jangan klaim berhasil.
    if ($gagal) {
        return $gagal;
    }
    return [
        'icon' => 'tabler-check',
        'color' => 'success',
        'title' => 'Berhasil!',
        'text' => $data_sync['text'].' berhasil dikirim',
        'next' => $data_sync['next'],
    ];
}
function getPembelajaran($sekolah_id, $tahun_ajaran_id, $semester_id, $data_sync){
    $gagal = null; // FIX: menampung hasil kirimDapodik yang gagal
    Pembelajaran::withWhereHas('ptk_terdaftar', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
        $query->where('ptk.soft_delete', 0);
        $query->where('ptk_terdaftar.soft_delete', 0);
        $query->whereNull('jenis_keluar_id');
        $query->where('sekolah_id', $sekolah_id);
        $query->where('tahun_ajaran_id', $tahun_ajaran_id);
        $query->with([
            'wilayah' => function($query){
                $query->with(['parrentRecursive']);
            },
            'ptk_terdaftar' => function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
                $query->where('sekolah_id', $sekolah_id);
                $query->where('tahun_ajaran_id', $tahun_ajaran_id);
                $query->whereNull('jenis_keluar_id');
                $query->where('soft_delete', 0);
            },
            'tugas_tambahan' => function($query){
                    $query->where('soft_delete', 0);
                    $query->whereNull('tst_tambahan');
            },
            'rwy_pend_formal' => function($query){
                $query->where('gelar_akademik_id', '<>', 99999);
                $query->whereNotNull('gelar_akademik_id');
                $query->where('soft_delete', 0);
            },
        ]);
    })->withWhereHas('guru', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
        $query->whereNull('jenis_keluar_id');
        $query->where('sekolah_id', $sekolah_id);
        $query->where('tahun_ajaran_id', $tahun_ajaran_id);
        $query->where('soft_delete', 0);
    })->with([
        'rombongan_belajar',
        'mata_pelajaran',
        'sub_mapel' => function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
            $query->where('soft_delete', 0);
            $query->withWhereHas('guru', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
                $query->whereNull('jenis_keluar_id');
                $query->where('sekolah_id', $sekolah_id);
                $query->where('tahun_ajaran_id', $tahun_ajaran_id);
                $query->where('soft_delete', 0);
            });
            $query->with([
                'rombongan_belajar',
                'ptk_terdaftar' => function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
                    $query->where('ptk.soft_delete', 0);
                    $query->where('ptk_terdaftar.soft_delete', 0);
                    $query->whereNull('jenis_keluar_id');
                    $query->where('sekolah_id', $sekolah_id);
                    $query->where('tahun_ajaran_id', $tahun_ajaran_id);
                    $query->with([
                        'wilayah' => function($query){
                            $query->with(['parrentRecursive']);
                        },
                        'ptk_terdaftar' => function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
                            $query->where('sekolah_id', $sekolah_id);
                            $query->where('tahun_ajaran_id', $tahun_ajaran_id);
                            $query->whereNull('jenis_keluar_id');
                            $query->where('soft_delete', 0);
                        },
                        'tugas_tambahan' => function($query){
                            $query->where('soft_delete', 0);
                            $query->whereNull('tst_tambahan');
                        },
                        'rwy_pend_formal' => function($query){
                            $query->where('gelar_akademik_id', '<>', 99999);
                            $query->whereNotNull('gelar_akademik_id');
                            $query->where('soft_delete', 0);
                        },
                    ]);
                },
                'mata_pelajaran' => function($query){
                    $query->whereNull('expired_date');
                },
                'sub_mapel' => function($query){
                    $query->where('soft_delete', 0);
                },
            ]);
        },
    ])->where(function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
        $query->where('soft_delete', 0);
        $query->whereNull('induk_pembelajaran_id');
        $query->whereHas('rombongan_belajar', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
            $query->where('soft_delete', 0);
            $query->where('semester_id', $semester_id);
            $query->where('sekolah_id', $sekolah_id);
            $query->whereIn('jenis_rombel', [1, 8, 9, 16]);
            $query->whereHas('wali_kelas', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
                $query->where('soft_delete', 0);
                $query->whereHas('ptk_terdaftar', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
                    $query->where('sekolah_id', $sekolah_id);
                    $query->where('tahun_ajaran_id', $tahun_ajaran_id);
                    $query->whereNull('jenis_keluar_id');
                    $query->where('soft_delete', 0);
                });
            });
        });
    })->orderBy('pembelajaran_id')->chunk(500, function($items) use ($data_sync, &$gagal){
        $data_sync['json'] = prepare_send(json_encode($items));
        // FIX: hasil kirimDapodik() di kode lama dibuang begitu saja, jadi
        // chunk yang ditolak e-Rapor tetap dilaporkan "Berhasil!".
        $hasil = kirimDapodik($data_sync, $data_sync['text'], $data_sync['next']);
        if (($hasil['color'] ?? '') === 'error') {
            $gagal = $hasil;
            return false; // hentikan chunk berikutnya, jangan lanjut kirim
        }
    });
    // FIX: kalau ada chunk yang gagal, laporkan gagal itu — jangan klaim berhasil.
    if ($gagal) {
        return $gagal;
    }
    return [
        'icon' => 'tabler-check',
        'color' => 'success',
        'title' => 'Berhasil!',
        'text' => $data_sync['text'].' berhasil dikirim',
        'next' => $data_sync['next'],
    ];
}
function getAnggotaEkskul($sekolah_id, $tahun_ajaran_id, $semester_id, $data_sync){
    $gagal = null; // FIX: menampung hasil kirimDapodik yang gagal
    AnggotaRombel::with(['rombongan_belajar', 'pd' => function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
        $query->where('soft_delete', 0);
        $query->whereHas('registrasi_peserta_didik', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
            $query->where('sekolah_id', $sekolah_id);
            $query->where('soft_delete', 0);
            $query->whereNull('jenis_keluar_id');
        });
        $query->with([
            'registrasi_peserta_didik' => function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
                $query->where('sekolah_id', $sekolah_id);
                $query->where('soft_delete', 0);
                $query->whereNull('jenis_keluar_id');
            },
            'wilayah' => function($query){
                $query->with(['parrentRecursive']);
            },
            'diterima_dikelas' => function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
                $query->with(['rombongan_belajar' => function($query){
                    $query->select('rombongan_belajar_id', 'nama');
                    $query->where('soft_delete', 0);
                }]);
                $query->where('jenis_pendaftaran_id', 1);
                $query->where('soft_delete', 0);
                $query->whereHas('rombongan_belajar', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
                    $query->where('soft_delete', 0);
                    $query->where('sekolah_id', $sekolah_id);
                    $query->where('jenis_rombel', 1);
                });
                $query->orWhere('jenis_pendaftaran_id', 2);
                $query->where('soft_delete', 0);
                $query->whereHas('rombongan_belajar', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
                    $query->where('soft_delete', 0);
                    $query->where('sekolah_id', $sekolah_id);
                    $query->where('jenis_rombel', 1);
                });
            }
        ]);
    }])->where(function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
        $query->where('soft_delete', 0);
        $query->whereHas('rombongan_belajar', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
            $query->whereHas('kelas_ekskul', function($query){
                $query->where('soft_delete', 0);    
            });
            $query->where('soft_delete', 0);
            $query->where('semester_id', $semester_id);
            $query->where('sekolah_id', $sekolah_id);
            $query->where('jenis_rombel', 51);
            $query->whereHas('wali_kelas', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
                $query->where('soft_delete', 0);
                $query->whereHas('ptk_terdaftar', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
                    $query->where('sekolah_id', $sekolah_id);
                    $query->where('tahun_ajaran_id', $tahun_ajaran_id);
                    $query->whereNull('jenis_keluar_id');
                    $query->where('soft_delete', 0);
                });
            });
        });
        $query->whereHas('pd', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
            $query->where('soft_delete', 0);
            $query->whereHas('registrasi_peserta_didik', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
                $query->where('sekolah_id', $sekolah_id);
                $query->where('soft_delete', 0);
                $query->whereNull('jenis_keluar_id');
            });
        });
    })->orderBy('anggota_rombel_id')->chunk(500, function($items) use ($data_sync, &$gagal){
        $data_sync['json'] = prepare_send(json_encode($items));
        // FIX: hasil kirimDapodik() di kode lama dibuang begitu saja, jadi
        // chunk yang ditolak e-Rapor tetap dilaporkan "Berhasil!".
        $hasil = kirimDapodik($data_sync, $data_sync['text'], $data_sync['next']);
        if (($hasil['color'] ?? '') === 'error') {
            $gagal = $hasil;
            return false; // hentikan chunk berikutnya, jangan lanjut kirim
        }
    });
    // FIX: kalau ada chunk yang gagal, laporkan gagal itu — jangan klaim berhasil.
    if ($gagal) {
        return $gagal;
    }
    return [
        'icon' => 'tabler-check',
        'color' => 'success',
        'title' => 'Berhasil!',
        'text' => $data_sync['text'].' berhasil dikirim',
        'next' => $data_sync['next'],
    ];
}
function getDudi($sekolah_id, $tahun_ajaran_id, $semester_id, $data_sync){
    $gagal = null; // FIX: menampung hasil kirimDapodik yang gagal
    $data = Dudi::withWhereHas('mou', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
        $query->where('soft_delete', 0);
        $query->where('sekolah_id', $sekolah_id);
        $query->with(['akt_pd' => function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
            $query->where('soft_delete', 0);
            $query->withWhereHas('anggota_akt_pd', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
                $query->where('soft_delete', 0);
                $query->withWhereHas('registrasi_peserta_didik', function($query) use ($sekolah_id, $tahun_ajaran_id, $semester_id){
                    $query->where('sekolah_id', $sekolah_id);
                    $query->where('soft_delete', 0);
                    $query->whereNull('jenis_keluar_id');
                });
            });
            $query->with([
                'bimbing_pd' => function($query){
                    $query->where('soft_delete', 0);
                },
            ]);
        }]);
    })->orderBy('dudi_id')->chunk(500, function($items) use ($data_sync, &$gagal){
        $data_sync['json'] = prepare_send(json_encode($items));
        // FIX: hasil kirimDapodik() di kode lama dibuang begitu saja, jadi
        // chunk yang ditolak e-Rapor tetap dilaporkan "Berhasil!".
        $hasil = kirimDapodik($data_sync, $data_sync['text'], $data_sync['next']);
        if (($hasil['color'] ?? '') === 'error') {
            $gagal = $hasil;
            return false; // hentikan chunk berikutnya, jangan lanjut kirim
        }
    });
    // FIX: kalau ada chunk yang gagal, laporkan gagal itu — jangan klaim berhasil.
    if ($gagal) {
        return $gagal;
    }
    return [
        'icon' => 'tabler-check',
        'color' => 'success',
        'title' => 'Berhasil!',
        'text' => $data_sync['text'].' berhasil dikirim',
        'next' => $data_sync['next'],
    ];
    // FIX: `return $data;` di bawah ini dihapus — tidak pernah tercapai
    // karena sudah return di atas, dan $data di sini cuma hasil chunk() (bool).
}
function kirimDapodik($data_sync, $text, $next, $url_erapor = NULL){
    // FIX: $data selalu diinisialisasi, jadi return di akhir tidak pernah undefined.
    $data = [
        'color' => 'error',
        'icon' => 'tabler-xbox-x',
        'title' => 'Gagal!',
        'text' => 'Gagal mengirim data ke e-Rapor',
        'next' => FALSE,
    ];
    $url_erapor = $url_erapor ?? request()->url_erapor;
    if (!$url_erapor) {
        $data['text'] = 'URL e-Rapor SMK v8 belum diisi';
        return $data;
    }
    try {
        $response = Http::withOptions([
            'verify' => false,
        ])->withHeaders([
            'x-api-key' => $data_sync['sekolah_id'],
            'x-api-npsn' => $data_sync['npsn'],
        ])->retry(3, 100)->post($url_erapor.'/api/sinkronisasi/synchronizer', $data_sync);
        // FIX: $response->json() mengembalikan ARRAY, bukan object.
        // $result->message di kode lama selalu fatal ("Attempt to read property on array")
        // tepat saat e-Rapor menolak data — yaitu saat error itu paling dibutuhkan.
        // Akibatnya chunk() mati di tengah jalan dan siswa di chunk berikutnya tidak terkirim.
        $result = $response->json();
        if($response->successful()){
            $data = [
                'icon' => 'tabler-check',
                'color' => 'success',
                'title' => 'Berhasil!',
                'text' => $text .' berhasil dikirim',
                'result' => $result,
                'next' => $next,
                'notif' => [
                    'icon' => 'tabler-check',
                    'color' => 'success',
                    'title' => 'Berhasil!',
                    'text' => $text .' berhasil dikirim',
                ]
            ];
        } else {
            // REVISI 09/12/2026: jangan cuma tampil "HTTP 500" tanpa isi.
            // Ambil pesan apa pun yang dikirim e-Rapor (message / error / errors),
            // kalau tidak ada, tampilkan status + potongan isi balasan + URL + langkahnya,
            // dan tulis lengkapnya ke laravel.log Synchronizer.
            // Jujur: e-Rapor mode production biasanya cuma membalas "Server Error"
            // tanpa detail SQL-nya. Detail aslinya (misal kerja_wali=15) hanya ada
            // di log e-Rapor di VPS (/var/www/erapor/storage/logs/laravel.log),
            // jadi notif harus menyebut itu, bukan berhenti di angka 500.
            $status = $response->status();
            $rawBody = trim(strip_tags((string) $response->body()));
            $pesanErap = (is_array($result) ? ($result['message'] ?? $result['error'] ?? null) : null);
            if (is_string($pesanErap) && trim($pesanErap) !== '' && strtolower(trim($pesanErap)) !== 'server error') {
                $detail = $pesanErap;
            } elseif ($rawBody !== '' && strtolower($rawBody) !== 'server error') {
                $detail = mb_substr($rawBody, 0, 500);
            } else {
                $detail = 'e-Rapor membalas HTTP '.$status.' tanpa rincian (mode production). Cek log e-Rapor di VPS: /var/www/erapor/storage/logs/laravel.log, cari jam kirim ini.';
            }
            $teksGagal = $text.' gagal dikirim: '.$detail.' (HTTP '.$status.', '.$url_erapor.')';
            Log::error('kirimDapodik gagal', ['text' => $text, 'url_erapor' => $url_erapor, 'status' => $status, 'message' => $pesanErap, 'errors' => (is_array($result) ? ($result['errors'] ?? null) : null), 'body' => mb_substr($rawBody, 0, 2000)]);
            $data = [
                'color' => 'error',
                'icon' => 'tabler-xbox-x',
                'title' => 'Gagal!',
                'text' => $teksGagal,
                'errors' => (is_array($result) ? ($result['errors'] ?? null) : null),
                'detail' => ['status' => $status, 'url_erapor' => $url_erapor, 'message' => $pesanErap, 'body' => mb_substr($rawBody, 0, 500)],
                'next' => FALSE,
                'notif' => [
                    'color' => 'error',
                    'icon' => 'tabler-xbox-x',
                    'title' => 'Gagal!',
                    'text' => $teksGagal,
                ]
            ];
        }
    } catch (\Throwable $e) {
        // FIX: sebelumnya hanya menangkap RequestException, padahal Http client
        // tanpa ->throw() tidak melempar itu; gagal koneksi melempar ConnectionException
        // dan $e->response bisa null sehingga $e->response->status() ikut fatal.
        // REVISI 09/12/2026: jangan cuma tampil $e->getMessage() ("HTTP request
        // returned status code 500:" yang kosong). Ambil isi balasan e-Rapor
        // kalau ada, kalau tidak ada sebutkan itu + URL + langkahnya.
        $status = ($e instanceof RequestException && $e->response) ? $e->response->status() : null;
        $rawBody = '';
        $pesanErap = null;
        if ($e instanceof RequestException && $e->response) {
            $rawBody = trim(strip_tags((string) $e->response->body()));
            $jsonErap = $e->response->json();
            $pesanErap = (is_array($jsonErap) ? ($jsonErap['message'] ?? $jsonErap['error'] ?? null) : null);
        }
        if ($status === 401) {
            $teksGagal = 'Sekolah tidak ditemukan di e-Rapor (HTTP 401, '.$url_erapor.')';
        } elseif ($status) {
            $detail = (is_string($pesanErap) && trim($pesanErap) !== '' && strtolower(trim($pesanErap)) !== 'server error')
                ? $pesanErap
                : (($rawBody !== '' && strtolower($rawBody) !== 'server error') ? mb_substr($rawBody, 0, 500) : 'e-Rapor membalas HTTP '.$status.' tanpa rincian (mode production). Cek log e-Rapor di VPS: /var/www/erapor/storage/logs/laravel.log, cari jam kirim ini.');
            $teksGagal = $text.' gagal dikirim: '.$detail.' (HTTP '.$status.', '.$url_erapor.')';
        } else {
            $teksGagal = $text.' gagal dikirim: tidak bisa terhubung ke e-Rapor ('.$url_erapor.'): '.$e->getMessage();
        }
        Log::error('kirimDapodik gagal (exception)', ['text' => $text, 'url_erapor' => $url_erapor, 'status' => $status, 'exception' => get_class($e), 'message' => $e->getMessage(), 'erapor_message' => $pesanErap, 'body' => mb_substr($rawBody, 0, 2000)]);
        $data = [
            'color' => 'error',
            'icon' => 'tabler-xbox-x',
            'title' => 'Gagal!',
            'text' => $teksGagal,
            'detail' => ['status' => $status, 'url_erapor' => $url_erapor, 'message' => $pesanErap, 'exception' => get_class($e)],
            'next' => FALSE,
            'notif' => [
                'color' => 'error',
                'icon' => 'tabler-xbox-x',
                'title' => 'Gagal!',
                'text' => $teksGagal,
            ]
        ];
    }
    return $data;
}
function cekSekolah($data_sync, $url_erapor){
    $data = [
        'success' => FALSE,
        'sekolah' => NULL,
        'message' => NULL,
    ];
    $url_erapor = $url_erapor ?? request()->url_erapor;
    if (!$url_erapor) {
        $data['message'] = 'URL e-Rapor SMK v8 belum diisi';
        return $data;
    }
    try {
        $response = Http::withOptions([
            'verify' => false,
        ])->withHeaders([
            'x-api-key' => $data_sync['sekolah_id'],
            'x-api-npsn' => $data_sync['npsn'],
        ])->retry(3, 100)->post($url_erapor.'/api/sinkronisasi/synchronizer', $data_sync);
        $result = $response->json();
        if($response->successful()){
            $data = [
                'success' => TRUE,
                'sekolah' => $result,
                'message' => NULL,
            ];
        } else {
            // REVISI 09/12/2026: sertakan status + pesan e-Rapor, jangan null saja.
            $pesanErap = (is_array($result) ? ($result['message'] ?? $result['error'] ?? null) : null);
            $data = [
                'success' => FALSE,
                'sekolah' => NULL,
                'message' => $pesanErap ?? ('e-Rapor membalas HTTP '.$response->status().' ('.$url_erapor.')'),
            ];
        }
    } catch (\Throwable $e) {
        // FIX: sama seperti kirimDapodik — tangkap semua error, dan jangan
        // panggil $e->response->status() kalau response-nya null.
        $status = ($e instanceof RequestException && $e->response) ? $e->response->status() : null;
        $data = [
            'success' => FALSE,
            'sekolah' => NULL,
            'message' => ($status === 401) ? 'Sekolah tidak ditemukan di e-Rapor (HTTP 401, '.$url_erapor.')' : ($status ? 'e-Rapor membalas HTTP '.$status.' ('.$url_erapor.'): '.$e->getMessage() : 'Tidak bisa terhubung ke e-Rapor ('.$url_erapor.'): '.$e->getMessage()),
        ];
    }
    return $data;
}
function registrasi($data_sync){
    $data = [
        'color' => 'error',
        'icon' => 'tabler-xbox-x',
        'title' => 'Gagal!',
        'text' => 'Registrasi Gagal. Silahkan coba beberapa saat lagi!',
    ];
    $url_erapor = $data_sync['url_erapor'] ?? request()->url_erapor;
    if (!$url_erapor) {
        $data['text'] = 'URL e-Rapor SMK v8 belum diisi';
        return $data;
    }
    try {
        $response = Http::withOptions([
            'verify' => false,
        ])->retry(3, 100)->post($url_erapor.'/api/sinkronisasi/register', $data_sync);
        $result = $response->json();
        if($response->successful()){
            $data = $result;
        } else {
            // REVISI 09/12/2026: sertakan status + pesan e-Rapor, jangan cuma "coba lagi".
            $pesanErap = (is_array($result) ? ($result['message'] ?? $result['error'] ?? null) : null);
            $teksGagal = 'Registrasi gagal: '.($pesanErap ?? ('e-Rapor membalas HTTP '.$response->status().' ('.$url_erapor.')'));
            Log::error('registrasi gagal', ['url_erapor' => $url_erapor, 'status' => $response->status(), 'message' => $pesanErap]);
            $data = [
                'color' => 'error',
                'icon' => 'tabler-xbox-x',
                'title' => 'Gagal!',
                'text' => $teksGagal,
                'detail' => ['status' => $response->status(), 'url_erapor' => $url_erapor, 'message' => $pesanErap],
            ];
        }
    } catch (\Throwable $e) {
        // FIX: sama seperti kirimDapodik — tangkap semua error, dan jangan
        // panggil $e->response->status() kalau response-nya null.
        $status = ($e instanceof RequestException && $e->response) ? $e->response->status() : null;
        $data = [
            'color' => 'error',
            'icon' => 'tabler-xbox-x',
            'title' => ($status === 401) ? 'Gagal!' : 'Error!',
            'text' => ($status === 401) ? 'Sekolah tidak ditemukan di e-Rapor (HTTP 401, '.$url_erapor.')' : ($status ? 'Registrasi gagal: e-Rapor membalas HTTP '.$status.' ('.$url_erapor.'): '.$e->getMessage() : 'Registrasi gagal: tidak bisa terhubung ke e-Rapor ('.$url_erapor.'): '.$e->getMessage()),
        ];
    }
    return $data;
}
