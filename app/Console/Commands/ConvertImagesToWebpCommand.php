<?php

namespace App\Console\Commands;

use App\Models\Komunitas;
use App\Models\Modul;
use App\Models\Pembelajaran;
use App\Services\ImageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ConvertImagesToWebpCommand extends Command
{
    /**
     * Signature command Artisan
     */
    protected $signature = 'images:convert-webp
                            {--folder=thumbnails : Subdirektori di storage/app/public (default: thumbnails, atau "all" untuk seluruh storage)}
                            {--quality=82 : Nilai kualitas kompresi WebP (1-100, default: 82)}
                            {--max-width=1600 : Lebar resolusi maksimum gambar piksel}
                            {--max-height=1600 : Tinggi resolusi maksimum gambar piksel}
                            {--keep-original : Jangan hapus berkas asli setelah konversi sukses}
                            {--force : Paksa kompresi ulang berkas yang sudah berekstensi .webp}
                            {--dry-run : Simulasi tanpa mengubah berkas di disk atau data di database}';

    /**
     * Alias command agar ramah pemanggilan
     */
    protected $aliases = [
        'image:convert-webp',
        'storage:convert-webp',
    ];

    /**
     * Deskripsi command
     */
    protected $description = 'Konversi berkas gambar lama di storage public ke format .webp terkompresi dan perbarui referensi database';

    public function handle(): int
    {
        $this->info('=== OPTIMASI & KONVERSI GAMBAR STORAGE KE WEBP ===');
        $this->line('');

        $folderOption = trim($this->option('folder'));
        $quality = (int) $this->option('quality');
        $maxWidth = (int) $this->option('max-width');
        $maxHeight = (int) $this->option('max-height');
        $keepOriginal = (bool) $this->option('keep-original');
        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->warn('[PERINGATAN] Berjalan dalam mode DRY-RUN. Tidak ada berkas atau data database yang diubah.');
        }

        $basePublic = storage_path('app/public');
        if (!File::isDirectory($basePublic)) {
            $this->error("Direktori storage public tidak ditemukan: {$basePublic}");
            return 1;
        }

        $targetPaths = [];
        if ($folderOption === 'all') {
            $targetPaths[] = $basePublic;
        } else {
            $subPath = $basePublic . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $folderOption);
            if (!File::isDirectory($subPath)) {
                $this->error("Subdirektori target tidak ditemukan: {$subPath}");
                return 1;
            }
            $targetPaths[] = $subPath;
        }

        $allCandidateFiles = [];
        foreach ($targetPaths as $targetPath) {
            $files = File::allFiles($targetPath);
            foreach ($files as $file) {
                $ext = strtolower($file->getExtension());
                if (ImageService::isSupportedImageExtension($ext)) {
                    $allCandidateFiles[] = $file;
                }
            }
        }

        if (empty($allCandidateFiles)) {
            $this->info('Tidak ditemukan berkas gambar yang sesuai kriteria pada direktori target.');
            return 0;
        }

        $this->info('Ditemukan ' . count($allCandidateFiles) . ' berkas gambar yang dipindai.');

        $tableRows = [];
        $totalOriginalBytes = 0;
        $totalConvertedBytes = 0;
        $totalDbUpdates = 0;
        $processedCount = 0;
        $skippedCount = 0;
        $failedCount = 0;

        foreach ($allCandidateFiles as $file) {
            $fullPath = $file->getPathname();
            $ext = strtolower($file->getExtension());
            $origSize = $file->getSize();
            $relPath = ltrim(str_replace([storage_path('app/public') . DIRECTORY_SEPARATOR, storage_path('app/public') . '/'], '', $fullPath), '/\\');
            $relPath = str_replace('\\', '/', $relPath);

            if ($ext === 'webp' && !$force) {
                $skippedCount++;
                continue;
            }

            $pathInfo = pathinfo($relPath);
            $dirPrefix = (!empty($pathInfo['dirname']) && $pathInfo['dirname'] !== '.') ? $pathInfo['dirname'] . '/' : '';
            $newRelPath = $dirPrefix . $pathInfo['filename'] . '.webp';
            $fullTargetPath = Storage::disk('public')->path($newRelPath);

            $totalOriginalBytes += $origSize;

            if ($dryRun) {
                $estNewSize = (int) ($origSize * 0.35); // Estimasi rata-rata WebP ~65% hemat
                $totalConvertedBytes += $estNewSize;
                $dbMatches = $this->countDatabaseMatches($relPath);
                $totalDbUpdates += $dbMatches;
                $processedCount++;

                $tableRows[] = [
                    'Nama Berkas' => $pathInfo['basename'],
                    'Format Asli' => strtoupper($ext),
                    'Ukuran Awal' => ImageService::formatBytes($origSize),
                    'Est. WebP'   => ImageService::formatBytes($estNewSize),
                    'Penghematan' => '~65%',
                    'Relasi DB'   => $dbMatches . ' baris',
                    'Status'      => 'SIMULASI',
                ];
                continue;
            }

            try {
                $conversionResult = ImageService::convertExistingFileToWebp(
                    $relPath,
                    'public',
                    $quality,
                    $maxWidth,
                    $maxHeight,
                    !$keepOriginal,
                    $force
                );

                if (!$conversionResult || $conversionResult['status'] === 'already_webp') {
                    $skippedCount++;
                    continue;
                }

                $newSize = $conversionResult['new_size'];
                $totalConvertedBytes += $newSize;
                $savedPct = $conversionResult['saved_percent'] . '%';

                $dbUpdates = $this->updateDatabaseReferences($relPath, $newRelPath);
                $totalDbUpdates += $dbUpdates;
                $processedCount++;

                $tableRows[] = [
                    'Nama Berkas' => $pathInfo['basename'],
                    'Format Asli' => strtoupper($ext),
                    'Ukuran Awal' => ImageService::formatBytes($origSize),
                    'Ukuran WebP' => ImageService::formatBytes($newSize),
                    'Penghematan' => $savedPct,
                    'Relasi DB'   => $dbUpdates . ' diperbarui',
                    'Status'      => 'SUKSES',
                ];
            } catch (Throwable $e) {
                $failedCount++;
                $this->error("Gagal memproses {$relPath}: {$e->getMessage()}");

                $tableRows[] = [
                    'Nama Berkas' => $pathInfo['basename'],
                    'Format Asli' => strtoupper($ext),
                    'Ukuran Awal' => ImageService::formatBytes($origSize),
                    'Ukuran WebP' => '-',
                    'Penghematan' => '0%',
                    'Relasi DB'   => '0',
                    'Status'      => 'GAGAL',
                ];
            }
        }

        if (!empty($tableRows)) {
            $this->table(
                ['Nama Berkas', 'Format Asli', 'Ukuran Awal', 'Ukuran WebP', 'Penghematan', 'Relasi DB', 'Status'],
                array_slice($tableRows, 0, 30)
            );

            if (count($tableRows) > 30) {
                $this->line('... dan ' . (count($tableRows) - 30) . ' berkas lainnya.');
            }
        }

        $totalSavedBytes = max(0, $totalOriginalBytes - $totalConvertedBytes);
        $totalSavedPct = $totalOriginalBytes > 0 ? round(($totalSavedBytes / $totalOriginalBytes) * 100, 2) : 0;

        $this->line('');
        $this->info('=== RINGKASAN HASIL KONVERSI ===');
        $this->line('Total Berkas Berhasil Dikonversi : ' . $processedCount);
        $this->line('Total Berkas Dilewati           : ' . $skippedCount);
        $this->line('Total Berkas Gagal              : ' . $failedCount);
        $this->line('Ukuran Storage Sebelum          : ' . ImageService::formatBytes($totalOriginalBytes));
        $this->line('Ukuran Storage Setelah          : ' . ImageService::formatBytes($totalConvertedBytes));
        $this->line('Total Penghematan Ruang Disk    : ' . ImageService::formatBytes($totalSavedBytes) . " ({$totalSavedPct}%)");
        $this->line('Total Referensi Database Diubah : ' . $totalDbUpdates . ' kolom');

        return 0;
    }

    /**
     * Hitung referensi path gambar pada tabel database untuk pratinjau dry-run.
     */
    protected function countDatabaseMatches(string $relPath): int
    {
        $variants = $this->generatePathVariants($relPath);
        $matches = 0;

        try {
            $matches += Komunitas::whereIn('thumbnail', $variants)->count();
            $matches += Modul::whereIn('thumbnail', $variants)->count();
            $matches += Pembelajaran::whereIn('thumbnail', $variants)->count();
        } catch (Throwable) {
            // Abaikan jika database tidak terkoneksi saat simulasi
        }

        return $matches;
    }

    /**
     * Perbarui referensi thumbnail lama ke path .webp baru pada seluruh model terkait.
     */
    protected function updateDatabaseReferences(string $oldRelPath, string $newRelPath): int
    {
        $oldVariants = $this->generatePathVariants($oldRelPath);
        $totalUpdated = 0;

        try {
            DB::transaction(function () use ($oldVariants, $newRelPath, &$totalUpdated) {
                $totalUpdated += Komunitas::whereIn('thumbnail', $oldVariants)->update(['thumbnail' => $newRelPath]);
                $totalUpdated += Modul::whereIn('thumbnail', $oldVariants)->update(['thumbnail' => $newRelPath]);
                $totalUpdated += Pembelajaran::whereIn('thumbnail', $oldVariants)->update(['thumbnail' => $newRelPath]);
            });
        } catch (Throwable $e) {
            $this->warn("Koneksi DB gagal memperbarui referensi {$oldRelPath}: {$e->getMessage()}");
        }

        return $totalUpdated;
    }

    /**
     * Hasilkan variasi format path yang mungkin tersimpan di database.
     */
    protected function generatePathVariants(string $relPath): array
    {
        $clean = ltrim(str_replace(['/storage/', 'storage/'], '', $relPath), '/');

        return [
            $clean,
            '/' . $clean,
            'storage/' . $clean,
            '/storage/' . $clean,
        ];
    }
}
