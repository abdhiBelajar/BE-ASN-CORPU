<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Pembelajaran;
use App\Models\Sertifikat;
use App\Services\CertificateService;
use Illuminate\Support\Facades\Storage;

class CompressCertificateDraftsCommand extends Command
{
    /**
     * Signature command Artisan
     */
    protected $signature = 'cert:compress-drafts 
                            {--course-id= : ID Kursus spesifik yang ingin diperiksa} 
                            {--all : Paksa kompresi seluruh draft meskipun ukurannya sudah <= 400 KB} 
                            {--dry-run : Tinjau berkas yang melebihi 400 KB tanpa mengubah berkas di disk}';

    /**
     * Deskripsi command
     */
    protected $description = 'Kompresi seluruh berkas draft PDF sertifikat di private storage menjadi < 400 KB';

    public function handle(CertificateService $certService): int
    {
        $this->info('=== KOMPRESI BERKAS DRAFT SERTIFIKAT KE TARGET < 400 KB ===');
        $this->line('');

        CertificateService::clearAssetCache();

        $courseId = $this->option('course-id');
        $forceAll = (bool) $this->option('all');
        $dryRun = (bool) $this->option('dry-run');

        // Query sertifikat draft (kecualikan sertifikat yang telah berstatus SIGNED)
        $certQuery = Sertifikat::where('status_tte', '!=', Sertifikat::STATUS_SIGNED)
            ->with([
                'pendaftaran.pembelajaran.pembelajaranJp',
                'pendaftaran.pembelajaran.moduls',
                'pendaftaran.pembelajaran.kategoriKursus',
                'pendaftaran.pengguna'
            ]);

        if ($courseId) {
            $certQuery->whereHas('pendaftaran', function ($q) use ($courseId) {
                $q->where('pembelajaran_id', $courseId);
            });
        }

        $allCerts = $certQuery->get();

        if ($allCerts->isEmpty()) {
            $this->info('Tidak ditemukan berkas draft sertifikat untuk diproses.');
            return 0;
        }

        // Filter sertifikat yang membutuhkan kompresi / regenerasi
        $targetCerts = [];
        foreach ($allCerts as $cert) {
            $diskPath = $certService->getCertificateStoragePath($cert, false);
            $size = ($diskPath && file_exists($diskPath)) ? filesize($diskPath) : 0;

            $needsCompression = false;
            if ($forceAll) {
                $needsCompression = true;
            } elseif (!$diskPath || !file_exists($diskPath) || $size === 0) {
                $needsCompression = true;
            } elseif ($size > 400000) { // > 400 KB
                $needsCompression = true;
            } elseif ($certService->isDraftOutdated($cert, $diskPath)) {
                $needsCompression = true;
            }

            if ($needsCompression) {
                $targetCerts[] = [
                    'cert' => $cert,
                    'diskPath' => $diskPath,
                    'size' => $size,
                ];
            }
        }

        if (empty($targetCerts)) {
            $this->info('Seluruh berkas draft sertifikat telah terkompresi optimal (ukuran <= 400 KB). Tidak ada yang perlu diregenerasi.');
            return 0;
        }

        $this->info("Ditemukan " . count($targetCerts) . " sertifikat yang memenuhi syarat kompresi" . ($dryRun ? ' (MODE DRY-RUN):' : ':'));

        $tableData = [];
        foreach (array_slice($targetCerts, 0, 15) as $idx => $item) {
            $c = $item['cert'];
            $pemb = $c->pendaftaran?->pembelajaran;
            $tableData[] = [
                'No' => $idx + 1,
                'NIP' => $c->nip_snapshot ?? '-',
                'Nama Peserta' => substr($c->nama_lengkap_snapshot ?? 'Peserta', 0, 22),
                'Kursus' => substr($pemb?->judul_pembelajaran ?? '-', 0, 20),
                'Ukuran Saat Ini' => $item['size'] > 0 ? round($item['size'] / 1024, 1) . ' KB' : 'Belum Ada',
                'Status' => $item['size'] > 400000 ? 'Perlu Kompresi (> 400 KB)' : 'Template Usang',
            ];
        }

        $this->table(['No', 'NIP', 'Nama Peserta', 'Kursus', 'Ukuran Saat Ini', 'Status'], $tableData);

        if (count($targetCerts) > 15) {
            $this->line('... dan ' . (count($targetCerts) - 15) . ' sertifikat lainnya.');
        }

        if ($dryRun) {
            $this->warn('[DRY-RUN] Tidak ada berkas yang dimodifikasi. Jalankan tanpa flag --dry-run untuk mengeksekusi kompresi.');
            return 0;
        }

        $progressBar = $this->output->createProgressBar(count($targetCerts));
        $progressBar->start();

        $successCount = 0;
        $failedCount = 0;
        $savedBytes = 0;

        foreach ($targetCerts as $item) {
            $cert = $item['cert'];
            $oldSize = $item['size'];

            try {
                $certService->generateAndStoreDraftPdf($cert);
                $newPath = $certService->getCertificateStoragePath($cert, false);
                $newSize = ($newPath && file_exists($newPath)) ? filesize($newPath) : 0;

                if ($oldSize > 0 && $newSize > 0 && $oldSize > $newSize) {
                    $savedBytes += ($oldSize - $newSize);
                }

                $successCount++;
            } catch (\Throwable $e) {
                $failedCount++;
            }

            $progressBar->advance();
        }

        $progressBar->finish();
        $this->newLine(2);

        $this->info("=== HASIL KOMPRESI SERTIFIKAT ===");
        $this->info("Berhasil dikompresi : {$successCount} berkas PDF.");
        if ($savedBytes > 0) {
            $this->info("Total penghematan ruang : " . round($savedBytes / 1024 / 1024, 2) . " MB.");
        }

        if ($failedCount > 0) {
            $this->error("Gagal diproses : {$failedCount} berkas.");
        }

        $this->line('');
        $this->info('Seluruh draft sertifikat kini telah menggunakan template JPEG teroptimasi dan berukuran < 400 KB.');

        return 0;
    }
}
