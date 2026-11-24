<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Sertifikat;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class SertifikatController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        $sertifikat = Sertifikat::whereHas('pendaftaran', function($q) use ($user) {
            $q->where('pengguna_id', $user->pengguna_id);
        })
        ->with(['pendaftaran.pembelajaran' => function($q) {
            $q->with(['pembelajaranJp', 'moduls', 'kategoriKursus', 'komunitas']);
        }])
        ->orderBy('tanggal_terbit', 'desc')
        ->get()
        ->map(function($s) {
            $pemb = $s->pendaftaran ? $s->pendaftaran->pembelajaran : null;
            $jpSer = $pemb && $pemb->pembelajaranJp ? $pemb->pembelajaranJp->first() : null;
            $thumb = $pemb ? $pemb->thumbnail_url : null;
            if (!$thumb) {
                $thumb = 'https://images.unsplash.com/photo-1516321318423-f06f85e504b3?q=80&w=2070&auto=format&fit=crop';
            }
            $cooldownInfo = \App\Services\KpkCertificateCooldown::evaluate($pemb, $s->pendaftaran, $s);
            $isAccessible = $s->isAccessibleByParticipant();

            return [
                'sertifikat_id' => $s->sertifikat_id,
                'pembelajaran_id' => $s->pendaftaran->pembelajaran_id ?? null,
                'nomor_sertifikat' => $s->nomor_sertifikat,
                'tanggal_terbit' => $s->tanggal_terbit,
                'judul_pelatihan' => $pemb->judul_pembelajaran ?? '-',
                'jpl' => $s->jp_snapshot > 0 ? (float) $s->jp_snapshot : ($jpSer ? (float) $jpSer->jp_final : 0),
                'kategori' => $pemb->kategoriKursus?->nama_kategori ?? ($pemb->kategori ?? 'Lainnya'),
                'tautan_berkas' => $s->tautan_berkas,
                'image' => $thumb,
                'thumbnail_url' => $thumb,
                'is_kpk' => $cooldownInfo['is_kpk'],
                'is_tte' => $cooldownInfo['is_tte'] ?? false,
                'is_perbendaharaan_blud' => $cooldownInfo['is_perbendaharaan_blud'] ?? false,
                'status_tte' => ($cooldownInfo['is_tte'] ?? false) ? $s->status_tte : null,
                'is_signed' => ($cooldownInfo['is_tte'] ?? false) && $s->status_tte === Sertifikat::STATUS_SIGNED,
                'is_accessible' => $isAccessible,
                'cooldown' => !$isAccessible && $cooldownInfo['cooldown'],
                'selesai_pada' => $cooldownInfo['selesai_pada'],
                'tersedia_pada' => $cooldownInfo['tersedia_pada'],
                'tersedia_pada_iso' => $cooldownInfo['tersedia_pada_iso'] ?? null,
                'tersedia_pada_formatted' => $cooldownInfo['tersedia_pada_formatted'],
                'sisa_jam' => $isAccessible ? 0 : $cooldownInfo['sisa_jam'],
                'sisa_detik' => $isAccessible ? 0 : $cooldownInfo['sisa_detik'],
                'cooldown_message' => $isAccessible ? null : ($cooldownInfo['message'] ?? 'Sertifikat masih dalam proses penandatanganan elektronik (TTE B-Sign BSrE).'),
            ];
        });

        return response()->json([
            'message' => 'Daftar sertifikat berhasil diambil',
            'data' => $sertifikat
        ]);
    }

    private function checkKuesionerFilled($pendaftaranId, $pembelajaranId): bool
    {
        $wajibCount = \App\Models\KuesionerPembelajaran::where('pembelajaran_id', $pembelajaranId)
            ->where('apakah_wajib', true)
            ->count();

        if ($wajibCount === 0) {
            return true;
        }

        $answeredCount = \App\Models\JawabanKuesionerPembelajaran::where('pendaftaran_id', $pendaftaranId)
            ->whereHas('kuesioner', function ($q) use ($pembelajaranId) {
                $q->where('pembelajaran_id', $pembelajaranId)->where('apakah_wajib', true);
            })
            ->count();

        return $answeredCount >= $wajibCount;
    }

    public function download(Request $request, $id)
    {
        $user = $request->user();

        $sertifikat = Sertifikat::where('sertifikat_id', $id)
            ->whereHas('pendaftaran', function($q) use ($user) {
                $q->where('pengguna_id', $user->pengguna_id);
            })
            ->with(['pendaftaran.pembelajaran' => function($q) {
                $q->with('pembelajaranJp');
            }])
            ->first();

        if (!$sertifikat) {
            return response()->json(['message' => 'Sertifikat tidak ditemukan atau Anda tidak memiliki akses'], 404);
        }

        $pembelajaranId = $sertifikat->pendaftaran->pembelajaran_id ?? null;
        if ($pembelajaranId && !$this->checkKuesionerFilled($sertifikat->pendaftaran_id, $pembelajaranId)) {
            return response()->json([
                'error' => 'kuesioner_belum_diisi',
                'message' => 'Anda wajib mengisi kuesioner evaluasi kursus terlebih dahulu sebelum mengunduh sertifikat.'
            ], 403);
        }

        // Gatekeeper Cooldown & Akses Peserta (TTE B-Sign)
        if (!$sertifikat->isAccessibleByParticipant()) {
            $pemb = $sertifikat->pendaftaran?->pembelajaran;
            $cooldownInfo = \App\Services\KpkCertificateCooldown::evaluate($pemb, $sertifikat->pendaftaran, $sertifikat);
            $tersediaStr = $cooldownInfo['tersedia_pada_formatted'] ?? ($sertifikat->tersedia_untuk_peserta_pada ? Carbon::parse($sertifikat->tersedia_untuk_peserta_pada)->translatedFormat('d F Y, H:i') : 'segera');
            $msg = $cooldownInfo['message'] ?? "Sertifikat untuk kursus ini saat ini sedang dalam proses penandatanganan elektronik (TTE B-Sign BSrE). Sertifikat dijadwalkan dapat diunduh pada {$tersediaStr} WITA.";
            return response()->json([
                'error' => 'tte_cooldown',
                'cooldown' => true,
                'is_kpk' => $cooldownInfo['is_kpk'],
                'is_tte' => $cooldownInfo['is_tte'] ?? false,
                'is_perbendaharaan_blud' => $cooldownInfo['is_perbendaharaan_blud'] ?? false,
                'status_tte' => $sertifikat->status_tte,
                'selesai_pada' => $cooldownInfo['selesai_pada'],
                'tersedia_pada' => $cooldownInfo['tersedia_pada'],
                'tersedia_pada_formatted' => $tersediaStr,
                'sisa_jam' => $cooldownInfo['sisa_jam'],
                'sisa_detik' => $cooldownInfo['sisa_detik'],
                'message' => $msg,
            ], 403);
        }

        return $this->generatePdfResponse($sertifikat);
    }

    public function downloadByCourse(Request $request, $pembelajaranId)
    {
        $user = $request->user();

        $pendaftaran = \App\Models\PendaftaranPembelajaran::with(['pembelajaran.kategoriKursus', 'pembelajaran.komunitas'])
            ->where('pengguna_id', $user->pengguna_id)
            ->where('pembelajaran_id', $pembelajaranId)
            ->where('status_pendaftaran', 'lulus')
            ->first();

        if (!$pendaftaran) {
            return response()->json(['message' => 'Sertifikat tidak ditemukan atau Anda belum dinyatakan lulus pada pelatihan ini'], 404);
        }

        if (!$this->checkKuesionerFilled($pendaftaran->pendaftaran_id, $pembelajaranId)) {
            return response()->json([
                'error' => 'kuesioner_belum_diisi',
                'message' => 'Anda wajib mengisi kuesioner evaluasi kursus terlebih dahulu sebelum mengunduh sertifikat.'
            ], 403);
        }

        // Cari atau buat sertifikat milik user untuk pembelajaran ini
        $sertifikat = Sertifikat::where('pendaftaran_id', $pendaftaran->pendaftaran_id)
            ->with(['pendaftaran.pembelajaran' => function($q) {
                $q->with(['pembelajaranJp', 'komunitas']);
            }])
            ->first();

        if (!$sertifikat) {
            $certService = app(\App\Services\CertificateService::class);
            $pembelajaran = $pendaftaran->pembelajaran;
            $requiresTte = $pembelajaran ? $pembelajaran->requiresTteCooldown() : false;
            $jpDet = $pembelajaran?->pembelajaranJp ? $pembelajaran->pembelajaranJp->first() : null;
            $jplVal = $jpDet && $jpDet->jp_final ? (float)$jpDet->jp_final : 0;

            // Gunakan transaksi database untuk mencegah race condition jika user klik ganda
            $sertifikat = DB::transaction(function() use ($pendaftaran, $certService, $user, $jplVal, $requiresTte) {
                $existing = Sertifikat::where('pendaftaran_id', $pendaftaran->pendaftaran_id)->lockForUpdate()->first();
                if ($existing) {
                    return $existing;
                }

                $nomor = $certService->generateNomorSertifikat(now());
                $verificationCode = $certService->generateVerificationCode();

                return Sertifikat::create([
                    'pendaftaran_id' => $pendaftaran->pendaftaran_id,
                    'nomor_sertifikat' => $nomor,
                    'verification_code' => $verificationCode,
                    'nama_lengkap_snapshot' => $user->nama_lengkap ?? 'Peserta',
                    'nip_snapshot' => $user->nip ?? '-',
                    'unit_kerja_snapshot' => $user->unit_kerja ?? 'Pemerintah Kabupaten Buleleng',
                    'jp_snapshot' => $jplVal,
                    'tanggal_terbit' => now(),
                    'status_tte' => Sertifikat::STATUS_DRAFT_READY,
                    'tersedia_untuk_peserta_pada' => $requiresTte ? now()->addDays(3) : now(),
                    'tautan_berkas' => '-'
                ]);
            });
        }

        // Gatekeeper Cooldown & Akses Peserta (TTE B-Sign)
        if (!$sertifikat->isAccessibleByParticipant()) {
            $cooldownInfo = \App\Services\KpkCertificateCooldown::evaluate($pendaftaran->pembelajaran, $pendaftaran, $sertifikat);
            $tersediaStr = $cooldownInfo['tersedia_pada_formatted'] ?? ($sertifikat->tersedia_untuk_peserta_pada ? Carbon::parse($sertifikat->tersedia_untuk_peserta_pada)->translatedFormat('d F Y, H:i') : 'segera');
            $msg = $cooldownInfo['message'] ?? "Sertifikat untuk kursus ini saat ini sedang dalam proses penandatanganan elektronik (TTE B-Sign BSrE). Sertifikat dijadwalkan dapat diunduh pada {$tersediaStr} WITA.";
            return response()->json([
                'error' => 'tte_cooldown',
                'cooldown' => true,
                'is_kpk' => $cooldownInfo['is_kpk'],
                'is_tte' => $cooldownInfo['is_tte'] ?? false,
                'is_perbendaharaan_blud' => $cooldownInfo['is_perbendaharaan_blud'] ?? false,
                'status_tte' => $sertifikat->status_tte,
                'selesai_pada' => $cooldownInfo['selesai_pada'],
                'tersedia_pada' => $cooldownInfo['tersedia_pada'],
                'tersedia_pada_formatted' => $tersediaStr,
                'sisa_jam' => $cooldownInfo['sisa_jam'],
                'sisa_detik' => $cooldownInfo['sisa_detik'],
                'message' => $msg,
            ], 403);
        }

        return $this->generatePdfResponse($sertifikat);
    }

    public function downloadAdmin(Request $request, $id)
    {
        $query = Sertifikat::with(['pendaftaran.pembelajaran' => function($q) {
            $q->with(['pembelajaranJp', 'kategoriKursus']);
        }, 'pendaftaran.pengguna']);

        // 1. Prioritaskan pencarian presisi berdasarkan UUID sertifikat_id
        $sertifikat = (clone $query)->where('sertifikat_id', $id)->first();

        // 2. Fallback: jika $id numerik (dikirim pendaftaran_id) atau ada pendaftaran_id di request
        if (!$sertifikat && (is_numeric($id) || $request->filled('pendaftaran_id'))) {
            $pendaftaranId = is_numeric($id) ? (int)$id : (int)$request->input('pendaftaran_id');
            $sertifikat = (clone $query)->where('pendaftaran_id', $pendaftaranId)->first();
        }

        // 3. Fallback jika ada parameter pendaftaran_id eksplisit
        if (!$sertifikat && $request->filled('pendaftaran_id')) {
            $sertifikat = (clone $query)->where('pendaftaran_id', $request->input('pendaftaran_id'))->first();
        }

        if (!$sertifikat) {
            return response()->json(['message' => 'Sertifikat tidak ditemukan'], 404);
        }

        // 4. Verifikasi Isolasi Kursus (Anti-Cross-Course Leak):
        // Jika request menyertakan pembelajaran_id (kursus target pada baris tabel monitoring),
        // pastikan sertifikat yang dimuat benar-benar milik pelatihan tersebut!
        if ($request->filled('pembelajaran_id')) {
            $expectedPembelajaranId = (int)$request->input('pembelajaran_id');
            $currentPembelajaranId = (int)($sertifikat->pendaftaran?->pembelajaran_id ?? 0);

            if ($expectedPembelajaranId > 0 && $currentPembelajaranId !== $expectedPembelajaranId) {
                // Terjadi mismatch sertifikat ID yang diminta dengan kursus pada baris tabel!
                // Cari sertifikat yang sah milik peserta ini untuk kursus target ($expectedPembelajaranId)
                $userId = $sertifikat->pendaftaran?->pengguna_id;
                if ($userId) {
                    $correctCert = (clone $query)->whereHas('pendaftaran', function($pq) use ($userId, $expectedPembelajaranId) {
                        $pq->where('pengguna_id', $userId)
                           ->where('pembelajaran_id', $expectedPembelajaranId);
                    })->first();

                    if ($correctCert) {
                        $sertifikat = $correctCert;
                    }
                }
            }
        }

        // 5. Verifikasi Integritas Storage Path Berkas TTE:
        // Pastikan signed_file_path fisik tidak mengarah ke folder kursus lain akibat salah impor
        $currentPembelajaranId = (int)($sertifikat->pendaftaran?->pembelajaran_id ?? 0);
        if ($sertifikat->status_tte === Sertifikat::STATUS_SIGNED && !empty($sertifikat->signed_file_path)) {
            if (preg_match('/certificates\/pembelajaran_(\d+)\//', $sertifikat->signed_file_path, $m)) {
                $filePathCourseId = (int)$m[1];
                if ($filePathCourseId !== $currentPembelajaranId) {
                    \Illuminate\Support\Facades\Log::warning("Pencegahan kontaminasi lintas kursus: Sertifikat {$sertifikat->sertifikat_id} memiliki signed_file_path kursus {$filePathCourseId}, seharusnya {$currentPembelajaranId}.");

                    $certService = app(\App\Services\CertificateService::class);
                    $expectedFilename = $certService->getCertificateFilename($sertifikat, true);
                    $expectedPath = "certificates/pembelajaran_{$currentPembelajaranId}/signed/{$expectedFilename}";

                    if (\Illuminate\Support\Facades\Storage::disk('local')->exists($expectedPath)) {
                        $sertifikat->signed_file_path = $expectedPath;
                        $sertifikat->tautan_berkas = $expectedPath;
                        $sertifikat->save();
                    } else {
                        // Jangan sajikan berkas dari kursus lain; bersihkan path dan render dokumen asli kursus ini
                        $sertifikat->signed_file_path = null;
                        $sertifikat->status_tte = Sertifikat::STATUS_DRAFT_READY;
                    }
                }
            }
        }

        $useSignedSuffix = $request->boolean('signed')
            || in_array($request->input('format'), ['sign', 'nip_sign', 'signed', 'nip_signed'], true);
        $isInline = $request->boolean('preview') || $request->boolean('stream') || $request->input('disposition') === 'inline';
        return $this->generatePdfResponse($sertifikat, $useSignedSuffix, $isInline);
    }

    private function generatePdfResponse($sertifikat, bool $useSignedSuffix = false, bool $isInline = false)
    {
        $certService = app(\App\Services\CertificateService::class);
        $filename = $certService->getCertificateFilename($sertifikat, $useSignedSuffix);

        $headers = [
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ];

        // Jika file sudah pre-generated di private disk (draft atau signed TTE), unduh langsung dari disk
        $diskPath = $certService->getCertificateStoragePath($sertifikat);
        if ($diskPath && file_exists($diskPath)) {
            // Jika file draft belum terkompresi atau template sertifikat telah diperbarui, regenerate otomatis
            if ($sertifikat->status_tte !== \App\Models\Sertifikat::STATUS_SIGNED && $certService->isDraftOutdated($sertifikat, $diskPath)) {
                try {
                    $certService->generateAndStoreDraftPdf($sertifikat);
                    $diskPath = $certService->getCertificateStoragePath($sertifikat);
                } catch (\Throwable $e) {
                    // Gunakan file yang ada jika terjadi kendala render
                }
            }

            if ($isInline) {
                return response()->file($diskPath, array_merge($headers, [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'inline; filename="' . $filename . '"',
                ]));
            }

            return response()->download($diskPath, $filename, array_merge($headers, [
                'Content-Type' => 'application/pdf',
            ]));
        }

        // Fallback on-the-fly rendering jika file di disk belum siap
        $pdf = $certService->renderPdf($sertifikat);
        if ($isInline) {
            return response($pdf->output(), 200, array_merge($headers, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="' . $filename . '"',
            ]));
        }

        return $pdf->download($filename);
    }
}
