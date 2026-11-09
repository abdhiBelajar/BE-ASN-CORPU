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
            $q->with(['pembelajaranJp', 'moduls', 'kategoriKursus']);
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
                'status_tte' => $cooldownInfo['is_kpk'] ? $s->status_tte : null,
                'is_signed' => $cooldownInfo['is_kpk'] && $s->status_tte === Sertifikat::STATUS_SIGNED,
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
            $cooldownInfo = \App\Services\KpkCertificateCooldown::evaluate($sertifikat->pendaftaran?->pembelajaran, $sertifikat->pendaftaran, $sertifikat);
            $tersediaStr = $cooldownInfo['tersedia_pada_formatted'] ?? ($sertifikat->tersedia_untuk_peserta_pada ? Carbon::parse($sertifikat->tersedia_untuk_peserta_pada)->translatedFormat('d F Y, H:i') : 'segera');
            return response()->json([
                'error' => 'kpk_cooldown',
                'cooldown' => true,
                'is_kpk' => true,
                'status_tte' => $sertifikat->status_tte,
                'selesai_pada' => $cooldownInfo['selesai_pada'],
                'tersedia_pada' => $cooldownInfo['tersedia_pada'],
                'tersedia_pada_formatted' => $tersediaStr,
                'sisa_jam' => $cooldownInfo['sisa_jam'],
                'sisa_detik' => $cooldownInfo['sisa_detik'],
                'message' => "Sertifikat untuk kursus ini saat ini sedang dalam proses penandatanganan elektronik (TTE B-Sign BSrE). Sertifikat dijadwalkan dapat diunduh pada {$tersediaStr} WITA.",
            ], 403);
        }

        return $this->generatePdfResponse($sertifikat);
    }

    public function downloadByCourse(Request $request, $pembelajaranId)
    {
        $user = $request->user();

        $pendaftaran = \App\Models\PendaftaranPembelajaran::with(['pembelajaran.kategoriKursus'])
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
                $q->with('pembelajaranJp');
            }])
            ->first();

        if (!$sertifikat) {
            $certService = app(\App\Services\CertificateService::class);
            $pembelajaran = $pendaftaran->pembelajaran;
            $isKpk = $pembelajaran?->isKpkCourse();
            $jpDet = $pembelajaran?->pembelajaranJp ? $pembelajaran->pembelajaranJp->first() : null;
            $jplVal = $jpDet && $jpDet->jp_final ? (float)$jpDet->jp_final : 0;

            // Gunakan transaksi database untuk mencegah race condition jika user klik ganda
            $sertifikat = DB::transaction(function() use ($pendaftaran, $certService, $user, $jplVal, $isKpk) {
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
                    'tersedia_untuk_peserta_pada' => $isKpk ? now()->addDays(3) : now(),
                    'tautan_berkas' => '-'
                ]);
            });
        }

        // Gatekeeper Cooldown & Akses Peserta (TTE B-Sign)
        if (!$sertifikat->isAccessibleByParticipant()) {
            $cooldownInfo = \App\Services\KpkCertificateCooldown::evaluate($pendaftaran->pembelajaran, $pendaftaran, $sertifikat);
            $tersediaStr = $cooldownInfo['tersedia_pada_formatted'] ?? ($sertifikat->tersedia_untuk_peserta_pada ? Carbon::parse($sertifikat->tersedia_untuk_peserta_pada)->translatedFormat('d F Y, H:i') : 'segera');
            return response()->json([
                'error' => 'kpk_cooldown',
                'cooldown' => true,
                'is_kpk' => true,
                'status_tte' => $sertifikat->status_tte,
                'selesai_pada' => $cooldownInfo['selesai_pada'],
                'tersedia_pada' => $cooldownInfo['tersedia_pada'],
                'tersedia_pada_formatted' => $tersediaStr,
                'sisa_jam' => $cooldownInfo['sisa_jam'],
                'sisa_detik' => $cooldownInfo['sisa_detik'],
                'message' => "Sertifikat untuk kursus ini saat ini sedang dalam proses penandatanganan elektronik (TTE B-Sign BSrE). Sertifikat dijadwalkan dapat diunduh pada {$tersediaStr} WITA.",
            ], 403);
        }

        return $this->generatePdfResponse($sertifikat);
    }

    public function downloadAdmin(Request $request, $id)
    {
        $sertifikat = Sertifikat::with(['pendaftaran.pembelajaran' => function($q) {
            $q->with(['pembelajaranJp', 'kategoriKursus']);
        }, 'pendaftaran.pengguna'])->find($id);

        if (!$sertifikat) {
            return response()->json(['message' => 'Sertifikat tidak ditemukan'], 404);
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
                return response()->file($diskPath, [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'inline; filename="' . $filename . '"',
                ]);
            }

            return response()->download($diskPath, $filename, [
                'Content-Type' => 'application/pdf',
            ]);
        }

        // Fallback on-the-fly rendering jika file di disk belum siap
        $pdf = $certService->renderPdf($sertifikat);
        return $isInline ? $pdf->stream($filename) : $pdf->download($filename);
    }
}
