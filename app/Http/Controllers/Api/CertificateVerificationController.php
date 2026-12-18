<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Sertifikat;
use App\Models\ValidasiSertifikat;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class CertificateVerificationController extends Controller
{
    protected const MAX_FAILED_ATTEMPTS = 5;
    protected const COOLDOWN_SECONDS = 600;
    protected const ATTEMPTS_DECAY_SECONDS = 3600;

    /**
     * Mengambil atau membuat ID sesi unik per perangkat berbasis cookie, header, atau sesi
     */
    protected function getDeviceSessionId(Request $request): array
    {
        $rawDeviceId = $request->cookie('device_session_id')
            ?: $request->cookie('cert_session_id')
            ?: $request->header('X-Device-Session')
            ?: ($request->hasSession() ? $request->session()->getId() : '');

        $cleanDeviceId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $rawDeviceId);

        if (strlen($cleanDeviceId) < 12 || strlen($cleanDeviceId) > 64) {
            $cleanDeviceId = 'cert_dev_' . Str::random(32);
        }

        $deviceCookie = cookie('device_session_id', $cleanDeviceId, 60 * 24 * 365, '/', null, false, false, false, 'Lax');

        return [$cleanDeviceId, $deviceCookie];
    }

    /**
     * Verifikasi keaslian sertifikat secara publik saat QR Code di-scan atau dicari via ID
     */
    public function verify(Request $request, $code)
    {
        [$cleanDeviceId, $deviceCookie] = $this->getDeviceSessionId($request);
        $cooldownKey = 'cert_verify_cooldown:' . $cleanDeviceId;

        if (RateLimiter::tooManyAttempts($cooldownKey, 1)) {
            $seconds = RateLimiter::availableIn($cooldownKey);
            $minutes = ceil($seconds / 60);

            return response()->json([
                'is_valid'           => false,
                'status'             => 'terkunci',
                'message'            => "Terlalu banyak percobaan pencarian sertifikat yang tidak terdaftar. Akses pada sesi ini dibatasi sementara selama {$minutes} menit ({$seconds} detik) demi keamanan. Silakan coba kembali nanti.",
                'locked'             => true,
                'remaining_attempts' => 0,
                'retry_after'        => $seconds,
                'data'               => null,
            ], 429)
            ->header('Retry-After', (string) $seconds)
            ->header('X-Device-Session', $cleanDeviceId)
            ->withCookie($deviceCookie);
        }

        $cleanCode = trim(urldecode($code));

        $sertifikat = Sertifikat::where('verification_code', $cleanCode)
            ->orWhere('nomor_sertifikat', $cleanCode)
            ->with(['pendaftaran.pembelajaran.pembelajaranJp', 'pendaftaran.pembelajaran.komunitas', 'pendaftaran.pembelajaran.kategoriKursus', 'pendaftaran.pengguna'])
            ->first();

        if (!$sertifikat) {
            $attemptsKey = 'cert_verify_attempts:' . $cleanDeviceId;
            $attempts = (int) Cache::get($attemptsKey, 0) + 1;
            Cache::put($attemptsKey, $attempts, self::ATTEMPTS_DECAY_SECONDS);

            if ($attempts >= self::MAX_FAILED_ATTEMPTS) {
                RateLimiter::hit($cooldownKey, self::COOLDOWN_SECONDS);
                Cache::forget($attemptsKey);
                $minutes = ceil(self::COOLDOWN_SECONDS / 60);

                return response()->json([
                    'is_valid'           => false,
                    'status'             => 'terkunci',
                    'message'            => "Terlalu banyak percobaan memasukkan nomor sertifikat yang tidak terdaftar (5 kali). Sesi Anda dibatasi sementara selama {$minutes} menit demi keamanan. Silakan coba kembali nanti.",
                    'locked'             => true,
                    'remaining_attempts' => 0,
                    'retry_after'        => self::COOLDOWN_SECONDS,
                    'data'               => null,
                ], 429)
                ->header('Retry-After', (string) self::COOLDOWN_SECONDS)
                ->header('X-Device-Session', $cleanDeviceId)
                ->withCookie($deviceCookie);
            }

            $remaining = self::MAX_FAILED_ATTEMPTS - $attempts;

            return response()->json([
                'is_valid'           => false,
                'status'             => 'tidak_valid',
                'message'            => "Sertifikat tidak terdaftar atau tidak sah dalam pangkalan data BKPSDM Kabupaten Buleleng. Sisa percobaan: {$remaining} kali sebelum sesi ini dibatasi sementara.",
                'locked'             => false,
                'remaining_attempts' => $remaining,
                'data'               => null,
            ], 404)
            ->header('X-Device-Session', $cleanDeviceId)
            ->withCookie($deviceCookie);
        }

        // Reset riwayat kegagalan saat berhasil menemukan sertifikat
        Cache::forget('cert_verify_attempts:' . $cleanDeviceId);
        RateLimiter::clear($cooldownKey);

        // Deteksi jenis perangkat dari User-Agent
        $userAgent = $request->userAgent() ?? '';
        $deviceType = 'Desktop';
        if (preg_match('/(android|iphone|ipad|mobile|tablet)/i', $userAgent)) {
            $deviceType = preg_match('/(tablet|ipad)/i', $userAgent) ? 'Tablet' : 'Mobile';
        }

        // Catat ke tabel validasi_sertifikat setiap kali di-scan
        ValidasiSertifikat::create([
            'sertifikat_id' => $sertifikat->sertifikat_id,
            'nomor_sertifikat' => $sertifikat->nomor_sertifikat,
            'ip_address' => $request->ip(),
            'user_agent' => substr($userAgent, 0, 500),
            'perangkat' => $deviceType,
            'status_validasi' => 'valid',
            'scanned_at' => now(),
        ]);

        $totalScans = ValidasiSertifikat::where('sertifikat_id', $sertifikat->sertifikat_id)->count();

        $pembelajaran = $sertifikat->pendaftaran ? $sertifikat->pendaftaran->pembelajaran : null;
        $pengguna = $sertifikat->pendaftaran ? $sertifikat->pendaftaran->pengguna : null;
        $jpDet = $pembelajaran && $pembelajaran->pembelajaranJp ? $pembelajaran->pembelajaranJp->first() : null;

        $durasiJp = ($sertifikat->jp_snapshot && (float)$sertifikat->jp_snapshot > 0)
            ? (float)$sertifikat->jp_snapshot
            : ($jpDet && $jpDet->jp_final ? (float)$jpDet->jp_final : 0);
        $durasiJpFormatted = (int)$durasiJp == $durasiJp ? (int)$durasiJp : $durasiJp;

        $tglTerbit = Carbon::parse($sertifikat->tanggal_terbit)->locale('id');
        $isKpk = $pembelajaran ? $pembelajaran->isKpkCourse() : false;

        return response()->json([
            'is_valid' => true,
            'status' => 'valid',
            'message' => 'Sertifikat Resmi & Sah Terdaftar di BKPSDM Kabupaten Buleleng',
            'data' => [
                'sertifikat_id' => $sertifikat->sertifikat_id,
                'nomor_sertifikat' => $sertifikat->nomor_sertifikat,
                'verification_code' => $sertifikat->verification_code,
                'nama_lengkap' => $sertifikat->nama_lengkap_snapshot ?: ($pengguna->nama_lengkap ?? '-'),
                'nip' => $sertifikat->nip_snapshot ?: ($pengguna->nip ?? '-'),
                'unit_kerja' => $sertifikat->unit_kerja_snapshot ?: ($pengguna->unit_kerja ?? 'Pemerintah Kabupaten Buleleng'),
                'judul_pelatihan' => $pembelajaran ? $pembelajaran->judul_pembelajaran : '-',
                'durasi_jp' => $durasiJpFormatted,
                'kategori' => $pembelajaran ? ($pembelajaran->kategoriKursus ? $pembelajaran->kategoriKursus->nama_kategori : $pembelajaran->kategori) : '-',
                'is_kpk' => $isKpk,
                'is_tte' => $pembelajaran ? $pembelajaran->requiresTteCooldown() : false,
                'is_perbendaharaan_blud' => $pembelajaran ? $pembelajaran->isPerbendaharaanOrBludUmumCourse() : false,
                'tanggal_terbit' => $tglTerbit->translatedFormat('d F Y'),
                'pejabat_nama' => 'I MADE DWI ADNYANA, S.STP., M.A.P',
                'pejabat_nip' => '197612281996011001',
                'pejabat_jabatan' => 'Kepala BKPSDM Kabupaten Buleleng',
                'total_verifikasi' => $totalScans,
                'waktu_verifikasi_ini' => now()->locale('id')->translatedFormat('d F Y H:i:s') . ' WITA'
            ]
        ])
        ->header('X-Device-Session', $cleanDeviceId)
        ->withCookie($deviceCookie);
    }

    /**
     * Riwayat Pemindaian & Validasi Sertifikat untuk Monitoring Admin BKPSDM
     */
    public function riwayatValidasi(Request $request)
    {
        $baseQuery = ValidasiSertifikat::whereHas('sertifikat.pendaftaran.pengguna', fn($q) => $q->aktif());

        $query = (clone $baseQuery)
            ->with(['sertifikat.pendaftaran.pembelajaran', 'sertifikat.pendaftaran.pengguna'])
            ->orderBy('scanned_at', 'desc')
            ->orderBy('id', 'desc');

        if ($request->has('search') && !empty($request->search)) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('nomor_sertifikat', 'like', "%{$search}%")
                  ->orWhere('ip_address', 'like', "%{$search}%")
                  ->orWhereHas('sertifikat', function($sq) use ($search) {
                      $sq->where('nama_lengkap_snapshot', 'like', "%{$search}%")
                        ->orWhere('nip_snapshot', 'like', "%{$search}%");
                  });
            });
        }

        $perPage = max(1, min((int) $request->integer('per_page', 15), 100));
        $logs = $query->paginate($perPage);

        $totalValidasi = (clone $baseQuery)->count();
        $totalSertifikatDivalidasi = (clone $baseQuery)->distinct('sertifikat_id')->count('sertifikat_id');
        $validasiHariIni = (clone $baseQuery)->whereDate('scanned_at', today())->count();

        return response()->json([
            'message' => 'Riwayat validasi sertifikat berhasil diambil',
            'data' => $logs,
            'stats' => [
                'total_validasi' => $totalValidasi,
                'sertifikat_unik' => $totalSertifikatDivalidasi,
                'validasi_hari_ini' => $validasiHariIni,
            ]
        ]);
    }
}
