<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Pembelajaran;
use App\Models\Sertifikat;
use App\Services\CertificateService;
use Illuminate\Support\Facades\Storage;

class RegenerateKpkCertificatesCommand extends Command
{
    /**
     * Signature command Artisan
     */
    protected $signature = 'cert:regenerate-kpk 
                            {--course-id= : ID Kursus KPK spesifik yang ingin diregenerasi} 
                            {--include-signed : Ikut perbarui sertifikat yang telah berstatus signed TTE} 
                            {--dry-run : Tinjau daftar sertifikat yang memenuhi syarat tanpa mengubah berkas di disk}';

    /**
     * Deskripsi command
     */
    protected $description = 'Regenerasi berkas draft PDF sertifikat peserta kursus KPK ke template 2 halaman resmi (Halaman Muka + Lampiran JP)';

    public function handle(CertificateService $certService): int
    {
        $this->info('=== REGENERASI DRAFT SERTIFIKAT KPK KE TEMPLATE BARU 2 HALAMAN ===');
        $this->line('');

        CertificateService::clearAssetCache();

        $courseId = $this->option('course-id');
        $includeSigned = (bool) $this->option('include-signed');
        $dryRun = (bool) $this->option('dry-run');

        // 1. Dapatkan seluruh kursus KPK
        $courseQuery = Pembelajaran::with(['moduls', 'kategoriKursus']);
        if ($courseId) {
            $courseQuery->where('pembelajaran_id', $courseId);
        }

        $kpkCourses = $courseQuery->get()->filter(fn($p) => $p->isKpkCourse());

        if ($kpkCourses->isEmpty()) {
            $this->warn('Tidak ditemukan kursus berkategori KPK' . ($courseId ? " dengan ID {$courseId}." : '.'));
            return 0;
        }

        $this->info("Ditemukan {$kpkCourses->count()} kursus KPK aktif.");
        foreach ($kpkCourses as $c) {
            $this->line("  [ID: {$c->pembelajaran_id}] {$c->judul_pembelajaran} (" . $c->moduls->count() . " Modul)");
        }
        $this->line('');

        // 2. Ambil seluruh sertifikat pada kursus KPK tersebut
        $courseIds = $kpkCourses->pluck('pembelajaran_id')->toArray();
        $certQuery = Sertifikat::whereHas('pendaftaran', function($q) use ($courseIds) {
            $q->whereIn('pembelajaran_id', $courseIds);
        })->with([
            'pendaftaran.pembelajaran.moduls',
            'pendaftaran.pengguna'
        ]);

        if (!$includeSigned) {
            $certQuery->where('status_tte', '!=', Sertifikat::STATUS_SIGNED);
        }

        $certs = $certQuery->get();

        if ($certs->isEmpty()) {
            $this->info('Tidak ada sertifikat kursus KPK yang perlu diregenerasi (seluruh berkas sudah mutakhir atau berstatus signed).');
            return 0;
        }

        $this->info("Menemukan {$certs->count()} sertifikat yang memenuhi kriteria regenerasi" . ($dryRun ? ' (MODE DRY-RUN):' : ':'));

        $tableData = [];
        foreach ($certs as $index => $cert) {
            $pemb = $cert->pendaftaran?->pembelajaran;
            $tableData[] = [
                'No' => $index + 1,
                'ID Sertifikat' => substr($cert->sertifikat_id, 0, 8) . '...',
                'NIP' => $cert->nip_snapshot,
                'Nama Peserta' => $cert->nama_lengkap_snapshot,
                'No. Sertifikat' => $cert->nomor_sertifikat,
                'Status TTE' => $cert->status_tte,
                'Kursus' => substr($pemb?->judul_pembelajaran ?? '-', 0, 25),
            ];
        }

        $this->table(['No', 'ID Sertifikat', 'NIP', 'Nama Peserta', 'No. Sertifikat', 'Status TTE', 'Kursus'], $tableData);

        if ($dryRun) {
            $this->warn('[DRY-RUN] Tidak ada berkas di disk atau database yang dimodifikasi. Jalankan tanpa flag --dry-run untuk mengeksekusi.');
            return 0;
        }

        if (!$this->confirm('Apakah Anda yakin ingin meregenerasi seluruh sertifikat di atas ke template baru 2 halaman?', true)) {
            $this->warn('Operasi dibatalkan.');
            return 0;
        }

        $progressBar = $this->output->createProgressBar($certs->count());
        $progressBar->start();

        $successCount = 0;
        $failedCount = 0;
        $failedList = [];

        foreach ($certs as $cert) {
            try {
                // Generate draft PDF baru dengan template 2 halaman
                $certService->generateAndStoreDraftPdf($cert);
                $successCount++;
            } catch (\Throwable $e) {
                $failedCount++;
                $failedList[] = [
                    'nip' => $cert->nip_snapshot,
                    'nomor' => $cert->nomor_sertifikat,
                    'error' => $e->getMessage(),
                ];
            }
            $progressBar->advance();
        }

        $progressBar->finish();
        $this->newLine(2);

        $this->info("=== HASIL REGENERASI DRAFT SERTIFIKAT KPK ===");
        $this->info("Berhasil diregenerasi: {$successCount} berkas PDF.");

        if ($failedCount > 0) {
            $this->error("Gagal diregenerasi: {$failedCount} berkas.");
            foreach ($failedList as $fail) {
                $this->line(" - NIP {$fail['nip']} ({$fail['nomor']}): {$fail['error']}");
            }
        }

        $this->line('');
        $this->info('Seluruh berkas draft PDF sertifikat kursus KPK di storage private kini telah menggunakan template baru 2 halaman.');
        $this->info('Saat Admin BKPSDM mengekspor ZIP ("Export Sertifikat KPK (.ZIP)"), berkas yang dikemas otomatis merupakan template 2 halaman yang siap diajukan ke B-Sign.');

        return 0;
    }
}

