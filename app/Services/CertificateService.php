<?php

namespace App\Services;

use App\Models\Sertifikat;
use App\Models\PendaftaranPembelajaran;
use App\Models\Pengguna;
use App\Models\Pembelajaran;
use App\Models\SertifikatImportLog;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class CertificateService
{
    public const MAX_IMPORT_FILES = 60;
    /**
     * Romawi bulan untuk penomoran surat dinas
     */
    protected static array $romawiBulan = [
        1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV',
        5 => 'V', 6 => 'VI', 7 => 'VII', 8 => 'VIII',
        9 => 'IX', 10 => 'X', 11 => 'XI', 12 => 'XII'
    ];

    /**
     * Static in-memory cache untuk aset gambar base64
     */
    protected static ?string $cachedBg = null;
    protected static ?string $cachedTtd = null;
    protected static ?string $cachedKpkLogo = null;
    protected static ?string $cachedKpkPage1Bg = null;
    protected static ?string $cachedKpkPage2Bg = null;
    protected static ?string $cachedTtePage1Bg = null;
    protected static ?string $cachedTtePage2Bg = null;

    /**
     * Bersihkan static in-memory cache untuk aset gambar
     */
    public static function clearAssetCache(): void
    {
        self::$cachedBg = null;
        self::$cachedTtd = null;
        self::$cachedKpkLogo = null;
        self::$cachedKpkPage1Bg = null;
        self::$cachedKpkPage2Bg = null;
        self::$cachedTtePage1Bg = null;
        self::$cachedTtePage2Bg = null;
    }

    /**
     * Memastikan berkas JPEG teroptimasi tersedia dengan dimensi target yang diminta.
     * Jika belum ada atau dimensinya belum sesuai dan berkas PNG sumber ada, lakukan konversi/kompresi otomatis dengan GD.
     */
    public static function ensureOptimizedJpeg(string $pngPath, string $jpgPath, int $targetW = 2100, int $targetH = 1485, int $quality = 80): string
    {
        if (file_exists($jpgPath) && filesize($jpgPath) > 0) {
            $imgInfo = @getimagesize($jpgPath);
            if ($imgInfo && (int) $imgInfo[0] === $targetW && (int) $imgInfo[1] === $targetH) {
                return $jpgPath;
            }
            if (!file_exists($pngPath) || !extension_loaded('gd')) {
                return $jpgPath;
            }
        }

        if (file_exists($pngPath) && extension_loaded('gd')) {
            try {
                $img = @imagecreatefrompng($pngPath);
                if ($img) {
                    $origW = imagesx($img);
                    $origH = imagesy($img);
                    $targetImg = imagecreatetruecolor($targetW, $targetH);
                    $white = imagecolorallocate($targetImg, 255, 255, 255);
                    imagefilledrectangle($targetImg, 0, 0, $targetW, $targetH, $white);
                    imagecopyresampled($targetImg, $img, 0, 0, 0, 0, $targetW, $targetH, $origW, $origH);
                    imagejpeg($targetImg, $jpgPath, $quality);
                    imagedestroy($img);
                    imagedestroy($targetImg);
                    if (file_exists($jpgPath) && filesize($jpgPath) > 0) {
                        return $jpgPath;
                    }
                }
            } catch (\Throwable $e) {
                // Abaikan jika gagal dan gunakan fallback
            }
        }

        return file_exists($jpgPath) ? $jpgPath : $pngPath;
    }

    /**
     * Generate nomor sertifikat resmi dinas yang dijamin unik dan bebas race condition:
     * Format: 800/{NOMOR URUT}/{ANGKA ROMAWI BULAN}/BKPSDM/{TAHUN}
     * Menjamin 1 orang menyelesaikan 2 atau lebih pelatihan akan selalu mendapatkan nomor sertifikat yang berbeda dan berurutan.
     * Menggunakan MySQL named advisory lock untuk mencegah duplikasi nomor pada eksekusi serentak.
     */
    public function generateNomorSertifikat(?Carbon $date = null, int $offset = 0): string
    {
        $date = $date ?: Carbon::now();
        $year = $date->year;
        $month = $date->month;
        $romawi = self::$romawiBulan[$month] ?? 'I';

        // 1. Dapatkan mutex lock database untuk memastikan nomor di-generate secara serial
        $lockAcquired = false;
        try {
            $lockRes = DB::select("SELECT GET_LOCK('cert_number_seq_lock', 5) as acquired");
            $lockAcquired = !empty($lockRes[0]->acquired);
        } catch (\Throwable $e) {
            // Abaikan jika database tidak mendukung GET_LOCK
        }

        try {
            // 2. Ambil seluruh nomor sertifikat pada tahun berjalan untuk mencari urutan nomor tertinggi
            $existingNomor = Sertifikat::whereYear('tanggal_terbit', $year)
                ->pluck('nomor_sertifikat');

            $maxNumber = 0;
            foreach ($existingNomor as $nomor) {
                // Mendukung pola 800/{nomor_urut}/... maupun 800/{nomor_urut}.{sub}/...
                if (preg_match('/^800\/(\d+(?:\.\d+)?)\//', (string)$nomor, $matches)) {
                    $num = (int) floor((float)$matches[1]);
                    if ($num > $maxNumber) {
                        $maxNumber = $num;
                    }
                }
            }

            // Tentukan nomor awal berikutnya
            $nextSeq = max($maxNumber + 1, $existingNomor->count() + 1) + $offset;

            // 3. Loop verifikasi untuk memastikan nomor sertifikat benar-benar UNIK di database
            do {
                $formattedNumber = str_pad($nextSeq, 4, '0', STR_PAD_LEFT);
                $candidate = "800/{$formattedNumber}/{$romawi}/BKPSDM/{$year}";

                $exists = Sertifikat::where('nomor_sertifikat', $candidate)->exists();
                if ($exists) {
                    $nextSeq++;
                }
            } while ($exists);

            return $candidate;
        } finally {
            if ($lockAcquired) {
                try {
                    DB::select("SELECT RELEASE_LOCK('cert_number_seq_lock')");
                } catch (\Throwable $e) {
                    // ignore
                }
            }
        }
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
        if (self::$cachedKpkLogo !== null) {
            return self::$cachedKpkLogo;
        }

        $path = public_path('images/kpk_logo.png');
        if (!file_exists($path)) {
            $path = base_path('../KPK Logo.png');
        }

        if (file_exists($path)) {
            self::$cachedKpkLogo = 'data:image/png;base64,' . base64_encode(file_get_contents($path));
            return self::$cachedKpkLogo;
        }

        self::$cachedKpkLogo = '';
        return '';
    }

    /**
     * Ambil background sertifikat halaman 1 khusus KPK dalam format base64
     */
    public function getKpkPage1BgBase64(): string
    {
        if (self::$cachedKpkPage1Bg !== null) {
            return self::$cachedKpkPage1Bg;
        }

        // Prioritaskan file JPEG yang sudah dikompresi efisien (target PDF <= 150 KB)
        $jpgPath = public_path('template_kpk_page1.jpg');
        $pngPath = public_path('template_kpk_page1.png');
        $path = self::ensureOptimizedJpeg($pngPath, $jpgPath, 1400, 990, 64);

        if (file_exists($path)) {
            $mime = str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg';
            self::$cachedKpkPage1Bg = "data:{$mime};base64," . base64_encode(file_get_contents($path));
            return self::$cachedKpkPage1Bg;
        }

        return $this->getBackgroundBase64();
    }

    /**
     * Ambil background sertifikat halaman 2 (Lampiran JP) khusus KPK dalam format base64
     */
    public function getKpkPage2BgBase64(): string
    {
        if (self::$cachedKpkPage2Bg !== null) {
            return self::$cachedKpkPage2Bg;
        }

        // Prioritaskan file JPEG yang sudah dikompresi efisien (target PDF <= 150 KB)
        $jpgPath = public_path('template_kpk_page2.jpg');
        $pngPath = public_path('template_kpk_page2.png');
        $path = self::ensureOptimizedJpeg($pngPath, $jpgPath, 1400, 990, 64);

        if (file_exists($path)) {
            $mime = str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg';
            self::$cachedKpkPage2Bg = "data:{$mime};base64," . base64_encode(file_get_contents($path));
            return self::$cachedKpkPage2Bg;
        }

        return $this->getBackgroundBase64();
    }

    /**
     * Ambil background sertifikat halaman 1 untuk kursus TTE Non-KPK (Perbendaharaan & BLUD UMUM)
     * Format TTE Resmi BSrE tanpa Logo KPK dalam format base64
     */
    public function getTtePage1BgBase64(): string
    {
        if (self::$cachedTtePage1Bg !== null) {
            return self::$cachedTtePage1Bg;
        }

        $jpgPath = public_path('template_tte_page1.jpg');
        $pngPath = public_path('template_tte_page1.png');
        $path = self::ensureOptimizedJpeg($pngPath, $jpgPath, 1400, 990, 64);

        if (file_exists($path)) {
            $mime = str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg';
            self::$cachedTtePage1Bg = "data:{$mime};base64," . base64_encode(file_get_contents($path));
            return self::$cachedTtePage1Bg;
        }

        return $this->getKpkPage1BgBase64();
    }

    /**
     * Ambil background sertifikat halaman 2 (Lampiran JP) untuk kursus TTE Non-KPK
     * Format Lampiran JP resmi BSrE tanpa Logo KPK dalam format base64
     */
    public function getTtePage2BgBase64(): string
    {
        if (self::$cachedTtePage2Bg !== null) {
            return self::$cachedTtePage2Bg;
        }

        $jpgPath = public_path('template_tte_page2.jpg');
        $pngPath = public_path('template_tte_page2.png');
        $path = self::ensureOptimizedJpeg($pngPath, $jpgPath, 1400, 990, 64);

        if (file_exists($path)) {
            $mime = str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg';
            self::$cachedTtePage2Bg = "data:{$mime};base64," . base64_encode(file_get_contents($path));
            return self::$cachedTtePage2Bg;
        }

        return $this->getKpkPage2BgBase64();
    }

    /**
     * Ambil background sertifikat beresolusi tinggi dalam format base64
     */
    public function getBackgroundBase64(): string
    {
        if (self::$cachedBg !== null) {
            return self::$cachedBg;
        }

        // Prioritaskan file JPEG yang sudah dikompresi efisien
        $jpgPath = public_path('template_sertifikat_bg.jpg');
        $pngPath = public_path('template_sertifikat_pristine_bg.png');
        if (!file_exists($pngPath)) {
            $pngPath = public_path('template_sertifikat_clean.png');
        }
        $path = self::ensureOptimizedJpeg($pngPath, $jpgPath, 2100, 1485, 80);

        if (file_exists($path)) {
            $mime = str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg';
            self::$cachedBg = "data:{$mime};base64," . base64_encode(file_get_contents($path));
            return self::$cachedBg;
        }

        self::$cachedBg = '';
        return '';
    }

    /**
     * Ambil tanda tangan pejabat dalam format base64
     */
    public function getTtdBase64(): string
    {
        if (self::$cachedTtd !== null) {
            return self::$cachedTtd;
        }

        $path = public_path('ttd_pejabat.png');
        if (file_exists($path)) {
            self::$cachedTtd = 'data:image/png;base64,' . base64_encode(file_get_contents($path));
            return self::$cachedTtd;
        }

        self::$cachedTtd = '';
        return '';
    }

    /**
     * Menentukan nama berkas sertifikat yang diunduh.
     * Khusus untuk kategori kursus ber-TTE (KPK, Perbendaharaan & BLUD UMUM),
     * berkas dinamai dengan NIP peserta: {NIP}.pdf (atau {NIP}_sign.pdf).
     * Untuk kursus reguler, nama berkas menggunakan: Sertifikat_{Nama_Peserta}.pdf.
     */
    public function getCertificateFilename(Sertifikat $sertifikat, bool $useSignedSuffix = false): string
    {
        $pembelajaran = $sertifikat->pendaftaran?->pembelajaran;
        $requiresTte = $pembelajaran ? $pembelajaran->requiresTteCooldown() : false;

        if ($requiresTte) {
            $nip = trim((string)($sertifikat->nip_snapshot ?: ($sertifikat->pendaftaran?->pengguna?->nip ?? '')));
            $digitsOnly = preg_replace('/[^0-9]/', '', $nip);
            $cleanNip = strlen($digitsOnly) >= 8 ? $digitsOnly : preg_replace('/[^0-9A-Za-z_-]/', '', $nip);

            if (!empty($cleanNip) && $cleanNip !== '-') {
                $suffix = $useSignedSuffix ? '_sign' : '';
                return "{$cleanNip}{$suffix}.pdf";
            }

            $userId = $sertifikat->pendaftaran?->pengguna_id ?? $sertifikat->sertifikat_id;
            return "PESERTA_ID_{$userId}.pdf";
        }

        $cleanName = str_replace(' ', '_', $sertifikat->nama_lengkap_snapshot ?? 'Peserta');
        $cleanName = preg_replace('/[^A-Za-z0-9_-]/', '', $cleanName);
        return 'Sertifikat_' . ($cleanName ?: 'Peserta') . '.pdf';
    }

    /**
     * Render DomPDF instance untuk sertifikat
     * - Khusus Kursus ber-TTE (KPK, Komunitas Perbendaharaan & BLUD UMUM):
     *   Menggunakan template 2 halaman (Halaman 1: Muka Sertifikat Ber-TTE BSrE, Halaman 2: Tabel Lampiran JP)
     * - Kursus Reguler: Menggunakan template 1 halaman standar
     */
    public function renderPdf(Sertifikat $sertifikat)
    {
        $sertifikat->loadMissing([
            'pendaftaran.pembelajaran.pembelajaranJp',
            'pendaftaran.pembelajaran.komunitas',
            'pendaftaran.pembelajaran.kategoriKursus',
            'pendaftaran.pembelajaran.moduls',
            'pendaftaran.pengguna'
        ]);

        $pembelajaran = $sertifikat->pendaftaran ? $sertifikat->pendaftaran->pembelajaran : null;
        $pengguna = $sertifikat->pendaftaran ? $sertifikat->pendaftaran->pengguna : null;
        $jpDet = $pembelajaran && $pembelajaran->pembelajaranJp ? $pembelajaran->pembelajaranJp->first() : null;

        // Cek tipe kursus
        $isKpk = $pembelajaran ? $pembelajaran->isKpkCourse() : false;
        $has2Pages = $pembelajaran ? $pembelajaran->hasJpAttachment() : false;

        // Pastikan verification_code ada
        if (empty($sertifikat->verification_code)) {
            $sertifikat->verification_code = $this->generateVerificationCode();
            $sertifikat->save();
        }

        // Ambil JP: utamakan snapshot pada sertifikat
        $durasiJp = $sertifikat->jp_snapshot > 0 ? (float)$sertifikat->jp_snapshot : ($jpDet && $jpDet->jp_final ? (float)$jpDet->jp_final : 0);
        $durasiJpFormatted = (int)$durasiJp == $durasiJp ? (int)$durasiJp : number_format($durasiJp, 1, ',', '');

        $tglTerbit = Carbon::parse($sertifikat->tanggal_terbit)->locale('id');

        // ================= TEMPLATE BER-TTE DENGAN LAMPIRAN JP (2 HALAMAN) =================
        if ($has2Pages) {
            if ($pembelajaran) {
                $moduls = $pembelajaran->relationLoaded('moduls')
                    ? $pembelajaran->moduls->sortBy([
                        ['urutan', 'asc'],
                        ['modul_id', 'asc'],
                    ])->values()
                    : $pembelajaran->moduls()->orderBy('urutan', 'asc')->orderBy('modul_id', 'asc')->get();
            } else {
                $moduls = collect();
            }

            // Cek ketersediaan modul berbobot JP positif
            $hasPositiveJp = $moduls->contains(fn($m) => (float)($m->jp_modul ?? 0) > 0);

            $modulList = [];
            $totalJpModul = 0.0;
            $rowNo = 1;

            foreach ($moduls as $index => $modul) {
                $jp = (float)($modul->jp_modul ?? 0);

                // 1. Modul 1 / Pendahuluan yang jumlah JP nya 0 dihilangkan dari tabel lampiran sertifikat
                if ($hasPositiveJp && $jp <= 0) {
                    continue;
                }

                $totalJpModul += $jp;
                $jpFormatted = ((int)$jp == $jp) ? (int)$jp : number_format($jp, 1, ',', '');

                // 2. Format judul materi: hilangkan penomoran modul jika ada
                $cleanJudul = self::formatJudulModulKpk($modul->judul_modul);

                $modulList[] = [
                    'no' => $rowNo++,
                    'urutan' => $modul->urutan ?: ($index + 1),
                    'judul' => $cleanJudul,
                    'judul_asli' => $modul->judul_modul,
                    'jp' => $jp > 0 ? "{$jpFormatted} JP" : '-',
                    'jp_raw' => $jp,
                ];
            }

            // Fallback durasi JP jika snapshot belum ada namun modul memiliki JP
            if ($durasiJp <= 0 && $totalJpModul > 0) {
                $durasiJp = $totalJpModul;
                $durasiJpFormatted = ((int)$durasiJp == $durasiJp) ? (int)$durasiJp : number_format($durasiJp, 1, ',', '');
            }

            $totalJpFinal = $sertifikat->jp_snapshot > 0 ? (float)$sertifikat->jp_snapshot : ($totalJpModul > 0 ? $totalJpModul : $durasiJp);
            $totalJpFormatted = ((int)$totalJpFinal == $totalJpFinal) ? (int)$totalJpFinal : number_format($totalJpFinal, 1, ',', '');
            $totalJpString = $totalJpFinal > 0 ? "{$totalJpFormatted} JP" : '-';

            // Background Halaman 1 & 2: Jika kursus KPK gunakan template dengan logo KPK,
            // Jika kursus Perbendaharaan / BLUD UMUM gunakan template TTE resmi TANPA logo KPK.
            $page1Bg = $isKpk ? $this->getKpkPage1BgBase64() : $this->getTtePage1BgBase64();
            $page2Bg = $isKpk ? $this->getKpkPage2BgBase64() : $this->getTtePage2BgBase64();

            $data = [
                'isKpk' => $isKpk,
                'page1Bg' => $page1Bg,
                'page2Bg' => $page2Bg,
                'qrCode' => $this->getQrCodeDataUri($sertifikat->verification_code),
                'verificationCode' => $sertifikat->verification_code,
                'nomorSertifikat' => $sertifikat->nomor_sertifikat,
                'namaPeserta' => $sertifikat->nama_lengkap_snapshot ?: ($pengguna->nama_lengkap ?? 'Peserta'),
                'nip' => $sertifikat->nip_snapshot ?: ($pengguna->nip ?? '-'),
                'unitKerja' => $sertifikat->unit_kerja_snapshot ?: ($pengguna->unit_kerja ?? 'Pemerintah Kabupaten Buleleng'),
                'judulPembelajaran' => $pembelajaran ? $pembelajaran->judul_pembelajaran : ($isKpk ? 'Pelatihan Anti Korupsi' : 'Pelatihan BKPSDM'),
                'durasiJp' => $durasiJpFormatted,
                'tanggalTerbit' => $tglTerbit->translatedFormat('l, d F Y'),
                'modulList' => $modulList,
                'totalJp' => $totalJpString,
            ];

            return Pdf::loadView('pdf.sertifikat_kpk', $data)
                ->setPaper('a4', 'landscape')
                ->setOptions([
                    'isRemoteEnabled' => true,
                    'isHtml5ParserEnabled' => true,
                    'dpi' => 150,
                    'defaultFont' => 'Helvetica'
                ]);
        }

        // ================= TEMPLATE REGULER (1 HALAMAN) =================
        $kpkLogo = null;
        $tanggalTerbitFormatted = $tglTerbit->translatedFormat('d F Y');

        $data = [
            'isKpk' => false,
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
            ->setOptions([
                'isRemoteEnabled' => true,
                'isHtml5ParserEnabled' => true,
                'dpi' => 150,
                'defaultFont' => 'Helvetica'
            ]);
    }

    /**
     * Merender PDF sertifikat draft dan menyimpannya ke private storage
     * Path: storage/app/private/certificates/pembelajaran_{id}/drafts/{nip}_sign.pdf
     */
    public function generateAndStoreDraftPdf(Sertifikat $sertifikat): string
    {
        $sertifikat->loadMissing([
            'pendaftaran.pembelajaran.pembelajaranJp',
            'pendaftaran.pembelajaran.kategoriKursus',
            'pendaftaran.pembelajaran.moduls',
            'pendaftaran.pengguna'
        ]);

        $pdf = $this->renderPdf($sertifikat);
        $pembelajaranId = $sertifikat->pendaftaran?->pembelajaran_id ?? 0;

        // Nama berkas standar draft: [NIP]_sign.pdf atau [NIP].pdf
        $filename = $this->getCertificateFilename($sertifikat, true);
        $relativePath = "certificates/pembelajaran_{$pembelajaranId}/drafts/{$filename}";

        $pdfOutput = $pdf->output();
        unset($pdf);
        Storage::disk('local')->put($relativePath, $pdfOutput);
        unset($pdfOutput);

        $sertifikat->draft_file_path = $relativePath;
        if ($sertifikat->status_tte !== Sertifikat::STATUS_SIGNED) {
            $sertifikat->status_tte = Sertifikat::STATUS_DRAFT_READY;
            $sertifikat->tautan_berkas = $relativePath;
        }
        $sertifikat->save();

        return $relativePath;
    }

    /**
     * Memformat judul materi modul khusus sertifikat KPK:
     * - Menghilangkan penomoran modul (misal: "Modul 1: ...", "Modul 5: ...", "1. ...")
     * - Menjamin teks diawali dengan format rapi: "Modul {Judul Materi}"
     *   Contoh: "Modul 5: Tangan yang Menolak" -> "Modul Tangan yang Menolak"
     *           "Tangan yang Menolak"          -> "Modul Tangan yang Menolak"
     */
    public static function formatJudulModulKpk(?string $judul): string
    {
        $clean = trim((string)$judul);
        if ($clean === '') {
            return 'Modul';
        }

        // Hapus prefiks variasi penomoran modul seperti:
        // "Modul 1: ...", "Modul 1. ...", "Modul 1 - ...", "Modul 1 ...", "Modul: ...", "Modul - ..."
        $clean = preg_replace('/^modul\s*(?:\d+)?\s*[:.\-–—)]?\s*/i', '', $clean);

        // Hapus sisa penomoran di depan jika masih ada, seperti: "1. ...", "1: ...", "1 - ..."
        $clean = preg_replace('/^\d+\s*[:.\-–—)]\s*/', '', $clean);

        $clean = trim($clean);

        if ($clean === '') {
            return 'Modul';
        }

        return 'Modul ' . $clean;
    }

    /**
     * Mendapatkan path absolut berkas fisik sertifikat di private disk.
     * Mengutamakan berkas ber-TTE resmi (signed), fallback ke berkas draft.
     */
    public function getCertificateStoragePath(Sertifikat $sertifikat, bool $preferSigned = true): ?string
    {
        if ($preferSigned && !empty($sertifikat->signed_file_path) && Storage::disk('local')->exists($sertifikat->signed_file_path)) {
            return Storage::disk('local')->path($sertifikat->signed_file_path);
        }

        if (!empty($sertifikat->draft_file_path) && Storage::disk('local')->exists($sertifikat->draft_file_path)) {
            return Storage::disk('local')->path($sertifikat->draft_file_path);
        }

        return null;
    }

    /**
     * Memeriksa apakah berkas draft di storage private perlu diregenerasi:
     * 1. Berkas fisik tidak ada atau berukuran 0
     * 2. Berkas draft masih berukuran template lama (> 150 KB untuk Ber-TTE 2 halaman, > 400 KB untuk reguler)
     * 3. Berkas draft dibuat sebelum pembaruan template blade sertifikat atau aset gambar (filemtime > filemtime draft)
     */
    public function isDraftOutdated(Sertifikat $sertifikat, ?string $diskPath = null): bool
    {
        if ($sertifikat->status_tte === Sertifikat::STATUS_SIGNED) {
            return false; // Sertifikat ber-TTE resmi tidak boleh di-overwrite/diregenerasi
        }

        $diskPath = $diskPath ?: $this->getCertificateStoragePath($sertifikat, false);
        if (!$diskPath || !file_exists($diskPath) || filesize($diskPath) === 0) {
            return true;
        }

        $pembelajaran = $sertifikat->pendaftaran?->pembelajaran;
        $isKpk = $pembelajaran ? $pembelajaran->isKpkCourse() : false;
        $has2Pages = $pembelajaran ? $pembelajaran->hasJpAttachment() : false;

        // Target kompresi sertifikat: <= 150 KB (153.600 bytes) untuk Ber-TTE 2 halaman, <= 400 KB untuk reguler
        $maxDraftBytes = $has2Pages ? 153600 : 400000;
        if (filesize($diskPath) > $maxDraftBytes) {
            return true;
        }

        $templateView = $has2Pages ? 'pdf/sertifikat_kpk.blade.php' : 'pdf/sertifikat.blade.php';
        $templatePath = resource_path("views/{$templateView}");

        if (file_exists($templatePath) && filemtime($templatePath) > filemtime($diskPath)) {
            return true;
        }

        $bgPaths = $has2Pages
            ? ($isKpk
                ? [public_path('template_kpk_page1.jpg'), public_path('template_kpk_page2.jpg')]
                : [public_path('template_tte_page1.jpg'), public_path('template_tte_page2.jpg')])
            : [public_path('template_sertifikat_bg.jpg')];

        foreach ($bgPaths as $bgJpgPath) {
            if (file_exists($bgJpgPath) && filemtime($bgJpgPath) > filemtime($diskPath)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Menghapus file draft dari disk setelah file ber-TTE (signed) berhasil diimpor
     */
    public function cleanupDraft(Sertifikat $sertifikat): void
    {
        if (!empty($sertifikat->draft_file_path) && Storage::disk('local')->exists($sertifikat->draft_file_path)) {
            Storage::disk('local')->delete($sertifikat->draft_file_path);
        }

        $sertifikat->update(['draft_file_path' => null]);
    }

    /**
     * Memproses impor massal berkas PDF ber-TTE (dari B-Sign / arsip ZIP / multi-select PDF)
     *
     * @param int $pembelajaranId
     * @param UploadedFile|UploadedFile[]|array $inputFiles
     * @param string|null $adminId (UUID pengguna)
     * @return array Summary report data
     */
    public function importSignedZipOrFiles(int $pembelajaranId, $inputFiles, ?string $adminId = null): array
    {
        @ini_set('max_execution_time', 300);
        @ini_set('memory_limit', '512M');

        $startTime = now();
        $pembelajaran = Pembelajaran::findOrFail($pembelajaranId);

        // Pre-load seluruh pendaftaran & sertifikat pada pelatihan target ke dalam memory HashMap
        $pendaftarans = PendaftaranPembelajaran::with(['pengguna', 'sertifikat'])
            ->where('pembelajaran_id', $pembelajaranId)
            ->get();

        $nipMap = [];
        foreach ($pendaftarans as $p) {
            $nip = trim((string)($p->pengguna?->nip ?? $p->sertifikat?->nip_snapshot ?? ''));
            if (!empty($nip) && $nip !== '-') {
                $digitsOnly = preg_replace('/[^0-9]/', '', $nip);
                if (!empty($digitsOnly)) {
                    $nipMap[$digitsOnly] = $p;
                }
                $cleanNip = preg_replace('/[^0-9A-Za-z_-]/', '', $nip);
                if (!empty($cleanNip)) {
                    $nipMap[$cleanNip] = $p;
                }
            }
        }

        $tempExtractDir = null;
        $fileList = [];
        $originalArchiveName = 'multi_upload_pdf';

        try {
            if ($inputFiles instanceof UploadedFile) {
                $ext = strtolower($inputFiles->getClientOriginalExtension());
                $originalArchiveName = $inputFiles->getClientOriginalName();

                if ($ext === 'zip') {
                    if (!class_exists(\ZipArchive::class)) {
                        throw new \RuntimeException('Ekstensi PHP Zip (ZipArchive) belum aktif di server. Silakan aktifkan ekstensi zip pada php.ini dan restart server.');
                    }

                    $tempExtractDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tte_import_' . uniqid();
                    if (!mkdir($tempExtractDir, 0755, true) && !is_dir($tempExtractDir)) {
                        throw new \RuntimeException('Gagal membuat direktori temporer ekstraksi ZIP.');
                    }

                    $zip = new \ZipArchive();
                    if ($zip->open($inputFiles->getRealPath()) !== true) {
                        throw new \RuntimeException('Berkas ZIP rusak atau tidak dapat dibuka.');
                    }

                    for ($i = 0; $i < $zip->numFiles; $i++) {
                        $stat = $zip->statIndex($i);
                        $entryName = $stat['name'];

                        // Filter OS Artifacts & folder
                        if (str_ends_with($entryName, '/') ||
                            str_contains($entryName, '__MACOSX') ||
                            str_contains($entryName, '.DS_Store') ||
                            str_contains($entryName, 'Thumbs.db') ||
                            str_starts_with(basename($entryName), '._') ||
                            str_starts_with(basename($entryName), '.')) {
                            continue;
                        }

                        // Proteksi struktur folder arsip multi-kursus:
                        // Jika entri berkas berada di dalam subfolder pembelajaran_X atau kursus_X,
                        // lewati berkas yang target kursusnya tidak cocok dengan kursus yang sedang diimpor
                        if (preg_match('/(?:pembelajaran|kursus)_(\d+)/i', $entryName, $folderMatch)) {
                            $folderCourseId = (int)$folderMatch[1];
                            if ($folderCourseId > 0 && $folderCourseId !== $pembelajaranId) {
                                continue;
                            }
                        }

                        // Cegah Zip Slip & sanitasi karakter tersembunyi
                        $baseName = basename($entryName);
                        $baseName = trim(str_replace(["\r", "\n", '"', "'", "\xEF\xBB\xBF"], '', $baseName));
                        if (empty($baseName)) {
                            continue;
                        }

                        // Berikan prefiks unik pada targetPath temporer agar berkas dengan nama sama tidak saling menimpa
                        if (count($fileList) >= self::MAX_IMPORT_FILES) {
                            $zip->close();
                            throw ValidationException::withMessages([
                                'file_zip' => ['Arsip ZIP melebihi batas maksimal ' . self::MAX_IMPORT_FILES . ' file sertifikat per unggahan.'],
                            ]);
                        }

                        $targetPath = $tempExtractDir . DIRECTORY_SEPARATOR . uniqid('pdf_', true) . '_' . $baseName;
                        $entryContent = $zip->getFromIndex($i);
                        if ($entryContent === false) {
                            continue;
                        }
                        file_put_contents($targetPath, $entryContent);

                        $fileList[] = [
                            'filename' => $baseName,
                            'path' => $targetPath
                        ];
                    }
                    $zip->close();
                } elseif ($ext === 'pdf') {
                    $cleanPdfName = trim(str_replace(["\r", "\n", '"', "'", "\xEF\xBB\xBF"], '', $inputFiles->getClientOriginalName()));
                    $fileList[] = [
                        'filename' => $cleanPdfName,
                        'path' => $inputFiles->getRealPath()
                    ];
                }
            } elseif (is_array($inputFiles)) {
                $originalArchiveName = count($inputFiles) . '_berkas_pdf';
                foreach ($inputFiles as $file) {
                    if ($file instanceof UploadedFile) {
                        $cleanMultiName = trim(str_replace(["\r", "\n", '"', "'", "\xEF\xBB\xBF"], '', $file->getClientOriginalName()));
                        $fileList[] = [
                            'filename' => $cleanMultiName,
                            'path' => $file->getRealPath()
                        ];
                    }
                }
            }

            $totalProcessed = count($fileList);
            if ($totalProcessed > self::MAX_IMPORT_FILES) {
                throw ValidationException::withMessages([
                    'files' => ['Maksimal ' . self::MAX_IMPORT_FILES . ' file sertifikat per proses impor (terdeteksi ' . $totalProcessed . ' berkas).'],
                ]);
            }
            $berhasilBaru = 0;
            $berhasilDiperbarui = 0;
            $successes = [];
            $failures = [];
            $processedNips = [];

            // Pre-calculate durasi JP kursus untuk snapshot
            $jpDet = $pembelajaran->pembelajaranJp ? $pembelajaran->pembelajaranJp->first() : null;
            $jpVal = $jpDet && $jpDet->jp_final ? (float)$jpDet->jp_final : 0;

            foreach ($fileList as $item) {
                $rawFilename = $item['filename'];
                $filePath = $item['path'];

                // Sanitasi nama berkas: hilangkan spasi, \r, \n, tanda petik, dan UTF-8 BOM
                $filename = trim(str_replace(["\r", "\n", '"', "'", "\xEF\xBB\xBF"], '', basename($rawFilename)));

                // Regex Parsing NIP: [NIP]_sign.pdf atau [NIP].pdf (kompatibel mundur dengan _signed & duplikat unduhan)
                $nip = null;
                if (preg_match('/^(?<nip>\d{8,21})(?:_(?:sign|signed))*\s*(?:\(\d+\)|_\d+)?\.pdf$/i', $filename, $matches)) {
                    $nip = $matches['nip'];
                } elseif (preg_match('/(?<!\d)(?<nip>\d{8,21})(?!\d)/', $filename, $matches) && preg_match('/\.pdf$/i', $filename)) {
                    $nip = $matches['nip'];
                }

                if (!$nip) {
                    $failures[] = [
                        'filename' => $rawFilename,
                        'extracted_nip' => null,
                        'error_code' => 'INVALID_FILENAME_FORMAT',
                        'reason' => 'Format nama berkas tidak sesuai standar [NIP]_sign.pdf atau [NIP].pdf.'
                    ];
                    continue;
                }

                // Cek duplikasi file dalam 1 sesi upload
                if (isset($processedNips[$nip])) {
                    $failures[] = [
                        'filename' => $filename,
                        'extracted_nip' => $nip,
                        'error_code' => 'DUPLICATE_NIP_IN_ARCHIVE',
                        'reason' => "Terdapat duplikasi berkas untuk NIP {$nip} di dalam pengunggahan."
                    ];
                    continue;
                }

                // Validasi Integritas File PDF
                $fileSize = file_exists($filePath) ? filesize($filePath) : 0;
                if ($fileSize <= 1024) {
                    $failures[] = [
                        'filename' => $filename,
                        'extracted_nip' => $nip,
                        'error_code' => 'CORRUPTED_OR_INVALID_PDF',
                        'reason' => 'Berkas PDF kosong atau berukuran terlalu kecil (< 1 KB).'
                    ];
                    continue;
                }

                $handle = @fopen($filePath, 'rb');
                if (!$handle) {
                    $failures[] = [
                        'filename' => $filename,
                        'extracted_nip' => $nip,
                        'error_code' => 'UNREADABLE_FILE',
                        'reason' => 'Berkas tidak dapat dibaca dari sistem penyimpanan.'
                    ];
                    continue;
                }

                $header = fread($handle, 1024);
                $seekOffset = min(4096, $fileSize);
                fseek($handle, -$seekOffset, SEEK_END);
                $tail = fread($handle, $seekOffset);
                fclose($handle);

                $hasPdfHeader = str_contains($header, '%PDF-');
                $hasEof = str_contains($tail, '%%EOF');
                if (!$hasEof && $fileSize < 10 * 1024 * 1024) {
                    $fullContent = @file_get_contents($filePath);
                    $hasEof = $fullContent !== false && str_contains($fullContent, '%%EOF');
                }

                if (!$hasPdfHeader || !$hasEof) {
                    $failures[] = [
                        'filename' => $filename,
                        'extracted_nip' => $nip,
                        'error_code' => 'CORRUPTED_OR_INVALID_PDF',
                        'reason' => 'Struktur berkas rusak atau bukan dokumen PDF yang valid.'
                    ];
                    continue;
                }

                // Database Matching NIP
                if (!isset($nipMap[$nip])) {
                    $userExists = Pengguna::where('nip', $nip)->exists();
                    $failures[] = [
                        'filename' => $filename,
                        'extracted_nip' => $nip,
                        'error_code' => $userExists ? 'NOT_ENROLLED_IN_COURSE' : 'NIP_NOT_FOUND',
                        'reason' => $userExists
                            ? "Pegawai dengan NIP {$nip} tidak terdaftar pada pelatihan ini."
                            : "Pegawai dengan NIP {$nip} tidak ditemukan di database pengguna LMS."
                    ];
                    continue;
                }

                $pendaftaran = $nipMap[$nip];

                // Cek status kelulusan peserta
                if (!in_array($pendaftaran->status_pendaftaran, ['lulus', 'selesai'])) {
                    $failures[] = [
                        'filename' => $filename,
                        'extracted_nip' => $nip,
                        'error_code' => 'PARTICIPANT_NOT_PASSED',
                        'reason' => "Peserta NIP {$nip} ({$pendaftaran->pengguna?->nama_lengkap}) belum dinyatakan lulus pada pelatihan ini."
                    ];
                    continue;
                }

                try {
                    $fileContents = file_get_contents($filePath);
                    if ($fileContents === false) {
                        throw new \RuntimeException("Gagal membaca isi berkas PDF: {$filename}");
                    }

                    // Proteksi Dokumen Tertukar Lintas Kursus:
                    // Jika peserta terdaftar di pelatihan lain dan memiliki sertifikat di sana,
                    // periksa apakah berkas PDF yang diunggah mencantumkan nomor sertifikat kursus lain tersebut.
                    $otherCerts = Sertifikat::whereHas('pendaftaran', function($q) use ($pendaftaran, $pembelajaranId) {
                        $q->where('pengguna_id', $pendaftaran->pengguna_id)
                          ->where('pembelajaran_id', '!=', $pembelajaranId);
                    })->with('pendaftaran.pembelajaran')->get();

                    $belongsToOtherCourse = false;
                    $otherCourseTitle = '';
                    foreach ($otherCerts as $oc) {
                        if (!empty($oc->nomor_sertifikat)) {
                            $utf16Nomor = mb_convert_encoding($oc->nomor_sertifikat, 'UTF-16BE', 'UTF-8');
                            if (str_contains($fileContents, $oc->nomor_sertifikat) || str_contains($fileContents, $utf16Nomor)) {
                                $belongsToOtherCourse = true;
                                $otherCourseTitle = $oc->pendaftaran?->pembelajaran?->judul_pembelajaran ?? 'Kursus Lain';
                                break;
                            }
                        }
                    }

                    if ($belongsToOtherCourse) {
                        $failures[] = [
                            'filename' => $filename,
                            'extracted_nip' => $nip,
                            'error_code' => 'CROSS_COURSE_FILE_MISMATCH',
                            'reason' => "Berkas PDF terdeteksi memuat nomor sertifikat milik pelatihan '{$otherCourseTitle}', bukan pelatihan ini ('{$pembelajaran->judul_pembelajaran}'). Berkas ditolak otomatis untuk mencegah data sertifikat tertukar."
                        ];
                        continue;
                    }

                    // Simpan File Signed ke Private Storage & Update Database
                    $destFilename = "{$nip}_sign.pdf";
                    $destRelativePath = "certificates/pembelajaran_{$pembelajaranId}/signed/{$destFilename}";
                    $fileHash = hash('sha256', $fileContents);

                    Storage::disk('local')->put($destRelativePath, $fileContents);

                    $sertifikat = $pendaftaran->sertifikat;
                    $isNew = false;

                    if (!$sertifikat) {
                        $isNew = true;
                        $user = $pendaftaran->pengguna;
                        $sertifikat = Sertifikat::create([
                            'pendaftaran_id' => $pendaftaran->pendaftaran_id,
                            'nomor_sertifikat' => $this->generateNomorSertifikat(now()),
                            'verification_code' => $this->generateVerificationCode(),
                            'nama_lengkap_snapshot' => $user->nama_lengkap ?? 'Peserta',
                            'nip_snapshot' => $user->nip ?? $nip,
                            'unit_kerja_snapshot' => $user->unit_kerja ?? 'Pemerintah Kabupaten Buleleng',
                            'jp_snapshot' => $jpVal,
                            'tanggal_terbit' => $pendaftaran->diselesaikan_pada ?? now(),
                            'tautan_berkas' => $destRelativePath,
                            'status_tte' => Sertifikat::STATUS_SIGNED,
                            'signed_file_path' => $destRelativePath,
                            'signed_file_hash' => $fileHash,
                            'ditandatangani_pada' => now(),
                            'diimport_oleh' => $adminId,
                            'tersedia_untuk_peserta_pada' => now(), // Early release bypass cooldown
                        ]);
                    } else {
                        $isNew = ($sertifikat->status_tte !== Sertifikat::STATUS_SIGNED);
                        
                        // Auto-cleanup draft fisik lama jika ada
                        if (!empty($sertifikat->draft_file_path)) {
                            $this->cleanupDraft($sertifikat);
                        }

                        $updateData = [
                            'status_tte' => Sertifikat::STATUS_SIGNED,
                            'signed_file_path' => $destRelativePath,
                            'signed_file_hash' => $fileHash,
                            'ditandatangani_pada' => now(),
                            'diimport_oleh' => $adminId,
                            'tautan_berkas' => $destRelativePath,
                            'tersedia_untuk_peserta_pada' => now(), // Early release bypass cooldown
                        ];

                        if (!$sertifikat->jp_snapshot || (float)$sertifikat->jp_snapshot <= 0) {
                            $updateData['jp_snapshot'] = $jpVal;
                        }

                        $sertifikat->update($updateData);
                    }

                    $processedNips[$nip] = true;
                    if ($isNew) {
                        $berhasilBaru++;
                    } else {
                        $berhasilDiperbarui++;
                    }

                    $successes[] = [
                        'filename' => $filename,
                        'nip' => $nip,
                        'nama_lengkap' => $pendaftaran->pengguna?->nama_lengkap ?? 'Peserta',
                        'status' => $isNew ? 'baru' : 'diperbarui',
                    ];
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error("Gagal mengimpor berkas TTE untuk NIP {$nip}: " . $e->getMessage(), [
                        'exception' => $e
                    ]);
                    $failures[] = [
                        'filename' => $filename,
                        'extracted_nip' => $nip,
                        'error_code' => 'PROCESSING_ERROR',
                        'reason' => 'Terjadi kesalahan sistem saat memproses berkas: ' . $e->getMessage()
                    ];
                }
            }

            $totalBerhasil = $berhasilBaru + $berhasilDiperbarui;
            $totalGagal = count($failures);

            $summary = [
                'pembelajaran_id' => $pembelajaranId,
                'judul_pembelajaran' => $pembelajaran->judul_pembelajaran,
                'total_diproses' => $totalProcessed,
                'berhasil_baru' => $berhasilBaru,
                'berhasil_diperbarui' => $berhasilDiperbarui,
                'total_berhasil' => $totalBerhasil,
                'total_gagal' => $totalGagal,
            ];

            // Simpan Riwayat Audit ke Tabel sertifikat_import_logs
            $log = SertifikatImportLog::create([
                'pembelajaran_id' => $pembelajaranId,
                'diunggah_oleh' => $adminId,
                'nama_file_asli' => $originalArchiveName,
                'status_proses' => $totalGagal === 0 ? 'completed' : ($totalBerhasil > 0 ? 'completed' : 'failed'),
                'total_file_ditemukan' => $totalProcessed,
                'total_berhasil' => $totalBerhasil,
                'total_gagal' => $totalGagal,
                'detail_hasil_json' => [
                    'summary' => $summary,
                    'successes' => $successes,
                    'failures' => $failures,
                ],
                'dibuat_pada' => $startTime,
                'selesai_pada' => now(),
            ]);

            return [
                'status' => $totalGagal === 0 ? 'success' : ($totalBerhasil > 0 ? 'completed_with_warnings' : 'failed'),
                'import_id' => $log->import_id,
                'message' => "Proses impor selesai: {$totalBerhasil} berkas berhasil diproses, {$totalGagal} gagal.",
                'total_files' => $totalProcessed,
                'success_count' => $totalBerhasil,
                'failed_count' => $totalGagal,
                'summary' => $summary,
                'successes' => $successes,
                'failures' => $failures,
            ];

        } finally {
            if ($tempExtractDir && is_dir($tempExtractDir)) {
                $files = glob($tempExtractDir . DIRECTORY_SEPARATOR . '*');
                if ($files) {
                    foreach ($files as $f) {
                        if (is_file($f)) {
                            @unlink($f);
                        }
                    }
                }
                @rmdir($tempExtractDir);
            }
        }
    }
}
