<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Sertifikat;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;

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
            return [
                'sertifikat_id' => $s->sertifikat_id,
                'pembelajaran_id' => $s->pendaftaran->pembelajaran_id ?? null,
                'nomor_sertifikat' => $s->nomor_sertifikat,
                'tanggal_terbit' => $s->tanggal_terbit,
                'judul_pelatihan' => $pemb->judul_pembelajaran ?? '-',
                'jpl' => $jpSer ? $jpSer->jp_final : 0,
                'kategori' => $pemb->kategori ?? 'Lainnya',
                'tautan_berkas' => $s->tautan_berkas,
                'image' => $thumb,
                'thumbnail_url' => $thumb,
                'is_kpk' => $cooldownInfo['is_kpk'],
                'cooldown' => $cooldownInfo['cooldown'],
                'selesai_pada' => $cooldownInfo['selesai_pada'],
                'tersedia_pada' => $cooldownInfo['tersedia_pada'],
                'tersedia_pada_iso' => $cooldownInfo['tersedia_pada_iso'] ?? null,
                'tersedia_pada_formatted' => $cooldownInfo['tersedia_pada_formatted'],
                'sisa_jam' => $cooldownInfo['sisa_jam'],
                'sisa_detik' => $cooldownInfo['sisa_detik'],
                'cooldown_message' => $cooldownInfo['message'],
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

        $pembelajaran = $sertifikat->pendaftaran->pembelajaran ?? null;
        $cooldownInfo = \App\Services\KpkCertificateCooldown::evaluate($pembelajaran, $sertifikat->pendaftaran, $sertifikat);
        if ($cooldownInfo['cooldown']) {
            return response()->json([
                'error' => 'kpk_cooldown',
                'cooldown' => true,
                'is_kpk' => true,
                'selesai_pada' => $cooldownInfo['selesai_pada'],
                'tersedia_pada' => $cooldownInfo['tersedia_pada'],
                'tersedia_pada_formatted' => $cooldownInfo['tersedia_pada_formatted'],
                'sisa_jam' => $cooldownInfo['sisa_jam'],
                'sisa_detik' => $cooldownInfo['sisa_detik'],
                'message' => $cooldownInfo['message'],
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

        $existingCert = Sertifikat::where('pendaftaran_id', $pendaftaran->pendaftaran_id)->first();
        $cooldownInfo = \App\Services\KpkCertificateCooldown::evaluate($pendaftaran->pembelajaran, $pendaftaran, $existingCert);
        if ($cooldownInfo['cooldown']) {
            return response()->json([
                'error' => 'kpk_cooldown',
                'cooldown' => true,
                'is_kpk' => true,
                'selesai_pada' => $cooldownInfo['selesai_pada'],
                'tersedia_pada' => $cooldownInfo['tersedia_pada'],
                'tersedia_pada_formatted' => $cooldownInfo['tersedia_pada_formatted'],
                'sisa_jam' => $cooldownInfo['sisa_jam'],
                'sisa_detik' => $cooldownInfo['sisa_detik'],
                'message' => $cooldownInfo['message'],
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
            $sertifikat = Sertifikat::firstOrCreate([
                'pendaftaran_id' => $pendaftaran->pendaftaran_id
            ], [
                'nomor_sertifikat' => $certService->generateNomorSertifikat(now()),
                'verification_code' => $certService->generateVerificationCode(),
                'nama_lengkap_snapshot' => $user->nama_lengkap ?? 'Peserta',
                'nip_snapshot' => $user->nip ?? '-',
                'unit_kerja_snapshot' => $user->unit_kerja ?? 'Pemerintah Kabupaten Buleleng',
                'tanggal_terbit' => now(),
                'tautan_berkas' => '-'
            ]);
        }

        return $this->generatePdfResponse($sertifikat);
    }

    public function downloadAdmin(Request $request, $id)
    {
        $sertifikat = Sertifikat::with(['pendaftaran.pembelajaran' => function($q) {
            $q->with('pembelajaranJp');
        }])->find($id);

        if (!$sertifikat) {
            return response()->json(['message' => 'Sertifikat tidak ditemukan'], 404);
        }

        return $this->generatePdfResponse($sertifikat);
    }

    private function generatePdfResponse($sertifikat)
    {
        $certService = app(\App\Services\CertificateService::class);
        $pdf = $certService->renderPdf($sertifikat);

        $cleanName = str_replace(' ', '_', $sertifikat->nama_lengkap_snapshot ?? 'Peserta');
        return $pdf->download('Sertifikat_' . $cleanName . '.pdf');
    }
}
