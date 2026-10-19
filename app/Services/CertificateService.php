<?php

namespace App\Services;

use App\Models\Sertifikat;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Str;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class CertificateService
{
    /**
     * Romawi bulan untuk penomoran surat dinas
     */
    protected static array $romawiBulan = [
        1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV',
        5 => 'V', 6 => 'VI', 7 => 'VII', 8 => 'VIII',
        9 => 'IX', 10 => 'X', 11 => 'XI', 12 => 'XII'
    ];

    /**
     * Generate nomor sertifikat resmi dinas yang dijamin unik:
     * Format: 800/{NOMOR URUT}/{ANGKA ROMAWI BULAN}/BKPSDM/{TAHUN}
     * Menjamin 1 orang menyelesaikan 2 atau lebih pelatihan akan selalu mendapatkan nomor sertifikat yang berbeda dan berurutan.
     */
    public function generateNomorSertifikat(?Carbon $date = null, int $offset = 0): string
    {
        $date = $date ?: Carbon::now();
        $year = $date->year;
        $month = $date->month;
        $romawi = self::$romawiBulan[$month] ?? 'I';

        // 1. Ambil seluruh nomor sertifikat pada tahun berjalan untuk mencari urutan nomor tertinggi
        $existingNomor = Sertifikat::whereYear('tanggal_terbit', $year)
            ->pluck('nomor_sertifikat');

        $maxNumber = 0;
        foreach ($existingNomor as $nomor) {
            // Cocokkan pola format "800/{nomor_urut}/..."
            if (preg_match('/^800\/(\d+)\//', $nomor, $matches)) {
                $num = (int)$matches[1];
                if ($num > $maxNumber) {
                    $maxNumber = $num;
                }
            }
        }

        // Tentukan nomor awal berikutnya (mengambil angka tertinggi + 1 atau count + 1) + offset opsional jika retry
        $nextSeq = max($maxNumber + 1, $existingNomor->count() + 1) + $offset;

        // 2. Loop verifikasi untuk memastikan nomor sertifikat benar-benar UNIK di database
        do {
            $formattedNumber = str_pad($nextSeq, 4, '0', STR_PAD_LEFT);
            $candidate = "800/{$formattedNumber}/{$romawi}/BKPSDM/{$year}";

            $exists = Sertifikat::where('nomor_sertifikat', $candidate)->exists();
            if ($exists) {
                $nextSeq++;
            }
        } while ($exists);

        return $candidate;
    }

    /**
     * Generate verification code acak dan unik untuk URL QR Code
     */
    public function generateVerificationCode(): string
    {
        do {
            $code = 'BKPSDM-' . strtoupper(Str::random(6)) . '-' . strtoupper(dechex(time()));
        } while (Sertifikat::where('verification_code', $code)->exists());

        return $code;
    }

    /**
     * Generate QR Code SVG Data URI offline (tanpa ketergantungan API pihak ketiga)
     */
    public function getQrCodeDataUri(string $verificationCode): string
    {
        $frontendUrl = rtrim(config('app.frontend_url', env('FRONTEND_URL', 'http://localhost:5173')), '/');
        $verifyUrl = "{$frontendUrl}/validasi-sertifikat/{$verificationCode}";

        $svg = QrCode::format('svg')
            ->size(135)
            ->margin(0)
            ->errorCorrection('H')
            ->generate($verifyUrl);

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /**
     * Ambil logo KPK dalam format base64 untuk disisipkan ke sertifikat
     */
    public function getKpkLogoBase64(): string
    {
        $path = public_path('images/kpk_logo.png');
        if (!file_exists($path)) {
            $path = base_path('../KPK Logo.png');
        }

        if (file_exists($path)) {
            return 'data:image/png;base64,' . base64_encode(file_get_contents($path));
        }

        return '';
    }

    /**
     * Ambil background sertifikat beresolusi tinggi dalam format base64
     */
    public function getBackgroundBase64(): string
    {
        $path = public_path('template_sertifikat_pristine_bg.png');
        if (!file_exists($path)) {
            $path = public_path('template_sertifikat_clean.png');
        }

        if (file_exists($path)) {
            return 'data:image/png;base64,' . base64_encode(file_get_contents($path));
        }

        return '';
    }

    /**
     * Ambil tanda tangan pejabat dalam format base64
     */
    public function getTtdBase64(): string
    {
        $path = public_path('ttd_pejabat.png');
        if (file_exists($path)) {
            return 'data:image/png;base64,' . base64_encode(file_get_contents($path));
        }

        return '';
    }

    /**
     * Render DomPDF instance untuk sertifikat
     */
    public function renderPdf(Sertifikat $sertifikat)
    {
        $sertifikat->loadMissing([
            'pendaftaran.pembelajaran.pembelajaranJp',
            'pendaftaran.pembelajaran.komunitas',
            'pendaftaran.pembelajaran.kategoriKursus',
            'pendaftaran.pengguna'
        ]);

        $pembelajaran = $sertifikat->pendaftaran ? $sertifikat->pendaftaran->pembelajaran : null;
        $pengguna = $sertifikat->pendaftaran ? $sertifikat->pendaftaran->pengguna : null;
        $jpDet = $pembelajaran && $pembelajaran->pembelajaranJp ? $pembelajaran->pembelajaranJp->first() : null;

        // Cek apakah kursus ini milik KPK di Komunitas UMUM
        $isKpk = $pembelajaran ? $pembelajaran->isKpkCourse() : false;
        $kpkLogo = $isKpk ? $this->getKpkLogoBase64() : null;

        // Pastikan verification_code ada
        if (empty($sertifikat->verification_code)) {
            $sertifikat->verification_code = $this->generateVerificationCode();
            $sertifikat->save();
        }

        $durasiJp = $jpDet && $jpDet->jp_final ? (float)$jpDet->jp_final : 0;
        $durasiJpFormatted = (int)$durasiJp == $durasiJp ? (int)$durasiJp : $durasiJp;

        $tglTerbit = Carbon::parse($sertifikat->tanggal_terbit)->locale('id');
        $tanggalTerbitFormatted = $tglTerbit->translatedFormat('d F Y');

        $data = [
            'isKpk' => $isKpk,
            'kpkLogo' => $kpkLogo,
            'backgroundImage' => $this->getBackgroundBase64(),
            'ttdImage' => $this->getTtdBase64(),
            'qrCode' => $this->getQrCodeDataUri($sertifikat->verification_code),
            'verificationCode' => $sertifikat->verification_code,
            'nomorSertifikat' => $sertifikat->nomor_sertifikat,
            'namaPeserta' => $sertifikat->nama_lengkap_snapshot ?: ($pengguna->nama_lengkap ?? 'Peserta'),
            'nip' => $sertifikat->nip_snapshot ?: ($pengguna->nip ?? '-'),
            'unitKerja' => $sertifikat->unit_kerja_snapshot ?: ($pengguna->unit_kerja ?? 'Pemerintah Kabupaten Buleleng'),
            'judulPembelajaran' => $pembelajaran ? $pembelajaran->judul_pembelajaran : 'Pelatihan BKPSDM',
            'durasiJp' => $durasiJpFormatted,
            'tanggalTerbit' => $tanggalTerbitFormatted,
            'pejabatNama' => 'I MADE DWI ADNYANA, S.STP., M.A.P',
            'pejabatNip' => '197612281996011001',
            'pejabatJabatan' => 'Kepala BKPSDM Kabupaten Buleleng',
        ];

        return Pdf::loadView('pdf.sertifikat', $data)
            ->setPaper('a4', 'landscape')
            ->setOption([
                'isRemoteEnabled' => true,
                'isHtml5ParserEnabled' => true,
                'dpi' => 150,
                'defaultFont' => 'Helvetica'
            ]);
    }
}
