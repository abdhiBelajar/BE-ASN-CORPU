<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\PostTest;
use App\Models\SoalPostTest;
use App\Models\RiwayatPostTest;
use App\Models\PendaftaranPembelajaran;
use App\Models\Sertifikat;

class PostTestController extends Controller
{
    public function show(Request $request, $id)
    {
        $user = $request->user();

        // Cari pendaftaran
        $pendaftaran = PendaftaranPembelajaran::where('pengguna_id', $user->pengguna_id)
            ->where('pembelajaran_id', $id)
            ->first();

        if (!$pendaftaran || !$pendaftaran->isDisetujui()) {
            return response()->json(['message' => 'Akses pelatihan belum disetujui oleh Admin Komunitas.'], 403);
        }

        if ($pendaftaran->persentase_progres < 100) {
            return response()->json(['message' => 'Anda harus menyelesaikan semua materi terlebih dahulu'], 400);
        }

        $postTest = PostTest::with('soalPostTest')->where('pembelajaran_id', $id)->first();

        if (!$postTest) {
            return response()->json(['message' => 'Post Test tidak tersedia untuk pelatihan ini'], 404);
        }

        $alreadyPassedPostTest = in_array($pendaftaran->status_pendaftaran, ['lulus', 'selesai'])
            || Sertifikat::where('pendaftaran_id', $pendaftaran->pendaftaran_id)->exists()
            || RiwayatPostTest::where('pendaftaran_id', $pendaftaran->pendaftaran_id)
                ->where('post_test_id', $postTest->post_test_id)
                ->where(function ($q) use ($postTest) {
                    $q->where('apakah_lulus', true)
                      ->orWhere('nilai', '>=', $postTest->nilai_kelulusan ?? 0);
                })
                ->exists();

        if ($alreadyPassedPostTest) {
            if (!in_array($pendaftaran->status_pendaftaran, ['lulus', 'selesai'])) {
                $pendaftaran->status_pendaftaran = 'lulus';
                $pendaftaran->persentase_progres = 100;
                $pendaftaran->save();
            }
            return response()->json(['message' => 'Post Test telah selesai dikerjakan dan Anda sudah lulus pelatihan ini.'], 400);
        }

        // Cek percobaan
        $percobaanKe = RiwayatPostTest::where('pendaftaran_id', $pendaftaran->pendaftaran_id)
            ->where('post_test_id', $postTest->post_test_id)
            ->count();

        if ($postTest->maks_percobaan > 0 && $percobaanKe >= $postTest->maks_percobaan) {
            return response()->json(['message' => 'Anda telah mencapai batas maksimal percobaan Post Test (' . $postTest->maks_percobaan . ' kali)'], 400);
        }

        // Format soal untuk dikirim
        $soal = $postTest->soalPostTest->map(function($s) {
            $pilihan = is_string($s->pilihan_jawaban_json) ? json_decode($s->pilihan_jawaban_json, true) : $s->pilihan_jawaban_json;
            $tipeSoal = $s->tipe_soal ?? 'pilihan_ganda';
            $formatted = [
                'soal_post_test_id' => $s->soal_post_test_id,
                'tipe_soal' => $tipeSoal,
                'teks_soal' => $s->teks_soal,
                'pilihan_jawaban' => $pilihan,
                'arah' => $s->arah ?? null,
                'nomor_urut' => $s->nomor_urut ?? null,
                'baris_mulai' => $s->baris_mulai ?? null,
                'kolom_mulai' => $s->kolom_mulai ?? null,
                'panjang_kata' => mb_strlen($s->kunci_jawaban ?? ''),
                'bobot_nilai' => (float) ($s->bobot_nilai ?? 1),
            ];

            if ($tipeSoal === 'drag_drop') {
                $options = [];
                if (isset($pilihan['all_options']) && is_array($pilihan['all_options'])) {
                    $options = $pilihan['all_options'];
                } elseif (isset($pilihan['blanks']) && is_array($pilihan['blanks'])) {
                    $keys = array_column($pilihan['blanks'], 'kunci');
                    $dist = $pilihan['distractors'] ?? [];
                    $options = array_merge($keys, $dist);
                }
                shuffle($options);

                $blanksCount = isset($pilihan['blanks']) ? count($pilihan['blanks']) : 0;
                $formatted['pilihan_jawaban'] = array_values(array_unique($options));
                $formatted['jumlah_blank'] = $blanksCount;
            } elseif ($tipeSoal === 'pilihan_berbobot') {
                $optionsMap = [];
                if (is_array($pilihan)) {
                    foreach ($pilihan as $k => $v) {
                        $optionsMap[$k] = is_array($v) ? ($v['teks'] ?? '') : (string)$v;
                    }
                }
                $formatted['pilihan_jawaban'] = $optionsMap;
            }

            return $formatted;
        });

        if ($postTest->acak_soal) {
            $hasTts = $postTest->soalPostTest->contains('tipe_soal', 'tts');
            if (!$hasTts) {
                $soal = $soal->shuffle();
            }
        }

        return response()->json([
            'message' => 'Soal Post Test berhasil diambil',
            'data' => [
                'post_test_id' => $postTest->post_test_id,
                'judul_pembelajaran' => $postTest->pembelajaran->judul_pembelajaran,
                'nilai_kelulusan' => $postTest->nilai_kelulusan,
                'durasi_menit' => $postTest->durasi_menit,
                'percobaan_sekarang' => $percobaanKe + 1,
                'maks_percobaan' => $postTest->maks_percobaan,
                'grid_config' => $postTest->grid_config_json ?? null,
                'soal' => $soal->values()
            ]
        ]);
    }

    public function submit(Request $request, $id)
    {
        $request->validate([
            'jawaban' => 'required|array'
        ]);

        $user = $request->user();

        // Cari pendaftaran
        $pendaftaran = PendaftaranPembelajaran::where('pengguna_id', $user->pengguna_id)
            ->where('pembelajaran_id', $id)
            ->first();

        if (!$pendaftaran || !$pendaftaran->isDisetujui()) {
            return response()->json(['message' => 'Akses pelatihan belum disetujui oleh Admin Komunitas.'], 403);
        }

        if ($pendaftaran->persentase_progres < 100) {
            return response()->json(['message' => 'Anda harus menyelesaikan semua materi terlebih dahulu'], 400);
        }

        $postTest = PostTest::with('soalPostTest')->where('pembelajaran_id', $id)->first();

        if (!$postTest) {
            return response()->json(['message' => 'Post Test tidak ditemukan'], 404);
        }

        $alreadyPassedPostTest = in_array($pendaftaran->status_pendaftaran, ['lulus', 'selesai'])
            || Sertifikat::where('pendaftaran_id', $pendaftaran->pendaftaran_id)->exists()
            || RiwayatPostTest::where('pendaftaran_id', $pendaftaran->pendaftaran_id)
                ->where('post_test_id', $postTest->post_test_id)
                ->where(function ($q) use ($postTest) {
                    $q->where('apakah_lulus', true)
                      ->orWhere('nilai', '>=', $postTest->nilai_kelulusan ?? 0);
                })
                ->exists();

        if ($alreadyPassedPostTest) {
            return response()->json(['message' => 'Post Test telah selesai dikerjakan dan Anda sudah lulus pelatihan ini.'], 400);
        }

        return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $pendaftaran, $postTest, $user, $id) {
            // Lock pendaftaran untuk mencegah race condition
            $lockedPendaftaran = PendaftaranPembelajaran::where('pendaftaran_id', $pendaftaran->pendaftaran_id)
                ->lockForUpdate()
                ->first();

            $lockedAlreadyPassed = in_array($lockedPendaftaran->status_pendaftaran, ['lulus', 'selesai'])
                || Sertifikat::where('pendaftaran_id', $lockedPendaftaran->pendaftaran_id)->exists()
                || RiwayatPostTest::where('pendaftaran_id', $lockedPendaftaran->pendaftaran_id)
                    ->where('post_test_id', $postTest->post_test_id)
                    ->where('apakah_lulus', true)
                    ->exists();

            if ($lockedAlreadyPassed) {
                return response()->json(['message' => 'Post Test telah selesai dikerjakan dan Anda sudah lulus pelatihan ini.'], 400);
            }

            // Hitung percobaan dengan lock
            $percobaanCount = RiwayatPostTest::where('pendaftaran_id', $lockedPendaftaran->pendaftaran_id)
                ->where('post_test_id', $postTest->post_test_id)
                ->lockForUpdate()
                ->count();

            if ($postTest->maks_percobaan > 0 && $percobaanCount >= $postTest->maks_percobaan) {
                return response()->json(['message' => 'Anda telah mencapai batas maksimal percobaan Post Test (' . $postTest->maks_percobaan . ' kali)'], 400);
            }

            $percobaanKe = $percobaanCount + 1;

            // Hitung nilai murni server-side
            $jawabanUser = $request->jawaban;
            $soalList = $postTest->soalPostTest->keyBy('soal_post_test_id');

            $totalBobot = 0;
            $skorDidapat = 0;

            foreach ($jawabanUser as $j) {
                $soalId = $j['soal_post_test_id'] ?? null;
                $jawaban = $j['jawaban'] ?? null;

                if ($soalId && isset($soalList[$soalId])) {
                    $s = $soalList[$soalId];
                    $totalBobot += $s->bobot_nilai;
                    $tipeSoal = $s->tipe_soal ?? 'pilihan_ganda';

                    if ($tipeSoal === 'drag_drop') {
                        $pilihan = is_string($s->pilihan_jawaban_json) ? json_decode($s->pilihan_jawaban_json, true) : $s->pilihan_jawaban_json;
                        $blanks = $pilihan['blanks'] ?? [];
                        $totalBlanks = count($blanks);

                        if ($totalBlanks > 0) {
                            $correctCount = 0;
                            $userAnsList = [];
                            if (is_array($jawaban)) {
                                if (array_is_list($jawaban)) {
                                    $userAnsList = $jawaban;
                                } else {
                                    ksort($jawaban);
                                    $userAnsList = array_values($jawaban);
                                }
                            }

                            foreach ($blanks as $idx => $b) {
                                $kunciBlank = strtoupper(trim((string) ($b['kunci'] ?? '')));
                                $userBlank = isset($userAnsList[$idx]) ? strtoupper(trim((string) $userAnsList[$idx])) : '';

                                if ($kunciBlank !== '' && $kunciBlank === $userBlank) {
                                    $correctCount++;
                                }
                            }

                            $skorDidapat += ($correctCount / $totalBlanks) * $s->bobot_nilai;
                        }
                    } elseif ($tipeSoal === 'pilihan_berbobot') {
                        $pilihan = is_string($s->pilihan_jawaban_json) ? json_decode($s->pilihan_jawaban_json, true) : $s->pilihan_jawaban_json;
                        $userChoice = strtoupper(trim((string) $jawaban));
                        
                        $selectedBobot = 0;
                        if (is_array($pilihan) && isset($pilihan[$userChoice])) {
                            $opt = $pilihan[$userChoice];
                            $selectedBobot = is_array($opt) ? (float)($opt['bobot'] ?? 0) : (float)$opt;
                        }

                        $maxBobot = 0;
                        if (is_array($pilihan)) {
                            foreach ($pilihan as $k => $v) {
                                $b = is_array($v) ? (float)($v['bobot'] ?? 0) : (float)$v;
                                if ($b > $maxBobot) $maxBobot = $b;
                            }
                        }

                        $soalBobot = $s->bobot_nilai > 0 ? (float)$s->bobot_nilai : ($maxBobot > 0 ? $maxBobot : 1);
                        if ($maxBobot > 0) {
                            $skorDidapat += ($selectedBobot / $maxBobot) * $soalBobot;
                        }
                    } else {
                        $kunci = strtoupper(trim((string) $s->kunci_jawaban));
                        $jawabanPeserta = is_array($jawaban) ? '' : strtoupper(trim((string) $jawaban));

                        if ($kunci !== '' && $kunci === $jawabanPeserta) {
                            $skorDidapat += $s->bobot_nilai;
                        }
                    }
                }
            }

            $allBobot = $postTest->soalPostTest->sum('bobot_nilai');
            $nilaiAkhir = $allBobot > 0 ? round(($skorDidapat / $allBobot) * 100, 2) : 0;
            $apakahLulus = $nilaiAkhir >= $postTest->nilai_kelulusan;

            // Simpan Riwayat
            $riwayat = RiwayatPostTest::create([
                'post_test_id' => $postTest->post_test_id,
                'pendaftaran_id' => $lockedPendaftaran->pendaftaran_id,
                'percobaan_ke' => $percobaanKe,
                'nilai' => $nilaiAkhir,
                'apakah_lulus' => $apakahLulus,
                'jawaban_peserta_json' => $jawabanUser,
                'snapshot_soal_json' => $postTest->soalPostTest->toArray()
            ]);

            if ($apakahLulus) {
                $lockedPendaftaran->status_pendaftaran = 'lulus';
                $lockedPendaftaran->diselesaikan_pada = now();
                $lockedPendaftaran->save();

                $pembelajaran = $postTest->pembelajaran;
                $jpDet = $pembelajaran ? $pembelajaran->pembelajaranJp->first() : null;
                $jplVal = $jpDet && $jpDet->jp_final ? (float)$jpDet->jp_final : 0;
                $requiresTte = $pembelajaran ? $pembelajaran->requiresTteCooldown() : false;
                $tersediaPada = $requiresTte ? now()->addDays(3) : now();

                $certService = app(\App\Services\CertificateService::class);
                $sertifikatModel = Sertifikat::where('pendaftaran_id', $lockedPendaftaran->pendaftaran_id)->first();

                if (!$sertifikatModel) {
                    $maxAttempts = 5;
                    for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
                        try {
                            $sertifikatModel = Sertifikat::create([
                                'pendaftaran_id' => $lockedPendaftaran->pendaftaran_id,
                                'nomor_sertifikat' => $certService->generateNomorSertifikat(now(), $attempt),
                                'verification_code' => $certService->generateVerificationCode(),
                                'nama_lengkap_snapshot' => $user->nama_lengkap ?? 'Peserta',
                                'nip_snapshot' => $user->nip ?? '-',
                                'unit_kerja_snapshot' => $user->unit_kerja ?? 'Pemerintah Kabupaten Buleleng',
                                'jp_snapshot' => $jplVal,
                                'status_tte' => Sertifikat::STATUS_GENERATING_DRAFT,
                                'tersedia_untuk_peserta_pada' => $tersediaPada,
                                'tanggal_terbit' => now(),
                                'tautan_berkas' => '-'
                            ]);
                            break; // Sukses dibuat
                        } catch (\Illuminate\Database\QueryException $e) {
                            // Cek jika error 1062 (Duplicate entry untuk nomor_sertifikat atau pendaftaran_id)
                            if ($e->errorInfo[1] == 1062) {
                                $sertifikatModel = Sertifikat::where('pendaftaran_id', $lockedPendaftaran->pendaftaran_id)->first();
                                if ($sertifikatModel) {
                                    break;
                                }
                                if ($attempt === $maxAttempts - 1) {
                                    \Illuminate\Support\Facades\Log::error('Gagal generate nomor sertifikat unik setelah ' . $maxAttempts . ' percobaan: ' . $e->getMessage());
                                }
                            } else {
                                \Illuminate\Support\Facades\Log::error('Database error pada pembuatan sertifikat: ' . $e->getMessage());
                                break;
                            }
                        } catch (\Throwable $e) {
                            \Illuminate\Support\Facades\Log::error('Error tidak terduga pada pembuatan sertifikat: ' . $e->getMessage());
                            break;
                        }
                    }
                }

                // Dispatch background queue job untuk pre-generate draft PDF ke private storage
                if ($sertifikatModel) {
                    try {
                        \App\Jobs\GenerateCertificateDraftJob::dispatch($sertifikatModel);
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('GenerateCertificateDraftJob dispatch warning: ' . $e->getMessage());
                    }

                    // Hook sinkronisasi otomatis ke SIMPEG (PRD PST-11)
                    try {
                        app(\App\Services\SimpegApiService::class)->syncSertifikat(
                            $user->nip,
                            $sertifikatModel->nomor_sertifikat,
                            $pembelajaran ? $pembelajaran->judul_pembelajaran : 'Pelatihan',
                            $nilaiAkhir,
                            $jplVal
                        );
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('SIMPEG sync warning: ' . $e->getMessage());
                    }

                    // Kirim In-App & Push Notification bahwa sertifikat telah diterbitkan
                    $judulKursus = $pembelajaran ? $pembelajaran->judul_pembelajaran : 'Pelatihan';
                    \App\Services\NotificationDispatcherService::sendToUser(
                        (string) $user->pengguna_id,
                        'certificate_issued',
                        'Sertifikat Telah Tersedia',
                        "Selamat! Sertifikat kelulusan untuk kursus \"{$judulKursus}\" telah diterbitkan.",
                        [
                            'pembelajaran_id' => $pembelajaran?->pembelajaran_id,
                            'sertifikat_id' => $sertifikatModel->sertifikat_id,
                            'url' => '/certificates',
                            'route' => 'certificates',
                        ],
                        'cert_' . $sertifikatModel->sertifikat_id
                    );
                }
            } else {
                // Status tidak_lulus hanya diset jika memang ada pembatasan percobaan (maks_percobaan > 0)
                if ($postTest->maks_percobaan > 0 && $percobaanKe >= $postTest->maks_percobaan) {
                    $lockedPendaftaran->status_pendaftaran = 'tidak_lulus';
                    $lockedPendaftaran->diselesaikan_pada = now();
                    $lockedPendaftaran->save();
                }
            }

            $pembelajaran = $postTest->pembelajaran;
            $jpDet = $pembelajaran ? $pembelajaran->pembelajaranJp->first() : null;
            $jpl = $jpDet ? $jpDet->jp_final : 0;

            $wajibIds = \App\Models\KuesionerPembelajaran::where('pembelajaran_id', $id)
                ->where('apakah_wajib', true)
                ->pluck('kuesioner_id')
                ->toArray();
            $sudahMengisiKuesioner = false;
            if (count($wajibIds) > 0) {
                $answeredWajibCount = \App\Models\JawabanKuesionerPembelajaran::where('pendaftaran_id', $lockedPendaftaran->pendaftaran_id)
                    ->whereIn('kuesioner_id', $wajibIds)
                    ->whereNotNull('jawaban_terpilih')
                    ->where('jawaban_terpilih', '!=', '')
                    ->count();
                $sudahMengisiKuesioner = $answeredWajibCount >= count($wajibIds);
            } else {
                $sudahMengisiKuesioner = \App\Models\JawabanKuesionerPembelajaran::where('pendaftaran_id', $lockedPendaftaran->pendaftaran_id)->exists();
            }

            $responseData = [
                'nilai' => $nilaiAkhir,
                'apakah_lulus' => $apakahLulus,
                'percobaan_ke' => $percobaanKe,
                'maks_percobaan' => (int) $postTest->maks_percobaan,
                'sisa_percobaan' => $postTest->maks_percobaan > 0 ? max(0, $postTest->maks_percobaan - $percobaanKe) : null,
                'tanpa_batas' => $postTest->maks_percobaan == 0,
                'sudah_mengisi_kuesioner' => $sudahMengisiKuesioner
            ];

            if ($apakahLulus) {
                $sertifikatModel = Sertifikat::where('pendaftaran_id', $lockedPendaftaran->pendaftaran_id)->first();
                $cooldownInfo = \App\Services\KpkCertificateCooldown::evaluate($pembelajaran, $lockedPendaftaran, $sertifikatModel);
                $responseData['sertifikat'] = [
                    'sertifikat_id' => $sertifikatModel->sertifikat_id ?? null,
                    'nomor_sertifikat' => $sertifikatModel->nomor_sertifikat ?? null,
                    'judul_pembelajaran' => $pembelajaran ? $pembelajaran->judul_pembelajaran : '',
                    'nama_peserta' => $user->nama_lengkap,
                    'nip' => $user->nip,
                    'jpl' => $jpl,
                    'is_kpk' => $cooldownInfo['is_kpk'],
                    'is_tte' => $cooldownInfo['is_tte'] ?? false,
                    'is_perbendaharaan_blud' => $cooldownInfo['is_perbendaharaan_blud'] ?? false,
                    'status_tte' => ($cooldownInfo['is_tte'] ?? false) ? ($sertifikatModel->status_tte ?? ($cooldownInfo['status_tte'] ?? null)) : null,
                    'is_signed' => ($cooldownInfo['is_tte'] ?? false) && ($sertifikatModel?->status_tte === Sertifikat::STATUS_SIGNED || ($cooldownInfo['is_signed'] ?? false)),
                    'is_accessible' => $sertifikatModel ? $sertifikatModel->isAccessibleByParticipant() : !($cooldownInfo['cooldown'] ?? false),
                    'cooldown' => $cooldownInfo['cooldown'],
                    'selesai_pada' => $cooldownInfo['selesai_pada'],
                    'tersedia_pada' => $cooldownInfo['tersedia_pada'],
                    'tersedia_pada_iso' => $cooldownInfo['tersedia_pada_iso'] ?? null,
                    'tersedia_pada_formatted' => $cooldownInfo['tersedia_pada_formatted'],
                    'sisa_jam' => $cooldownInfo['sisa_jam'],
                    'sisa_detik' => $cooldownInfo['sisa_detik'],
                    'cooldown_message' => $cooldownInfo['message'],
                    'tanggal' => now()->translatedFormat('d F Y')
                ];
            }

            return response()->json([
                'message' => 'Post Test berhasil disubmit',
                'data' => $responseData
            ]);
        });
    }
}
