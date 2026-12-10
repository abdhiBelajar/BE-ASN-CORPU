<?php

namespace App\Services;

use App\Models\Kms\KmsKnowledge;
use App\Models\Komunitas;
use App\Models\Materi;
use App\Models\Modul;
use App\Models\Pembelajaran;
use App\Models\Pengguna;
use App\Models\Sertifikat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class StorageManagerService
{
    /**
     * Kategori direktori yang diawasi di dalam storage/app/public
     */
    protected static array $categories = [
        'sertifikat'     => 'sertifikat',
        'materi'         => 'materi',
        'thumbnails'     => 'thumbnails',
        'komunitas'      => 'komunitas',
        'modul'          => 'modul',
        'kms_thumbnails' => 'kms_thumbnails',
    ];

    /**
     * Dapatkan ringkasan kapasitas penggunaan storage
     */
    public static function getStorageSummary(): array
    {
        $basePublicStorage = storage_path('app/public');
        if (!File::exists($basePublicStorage)) {
            File::makeDirectory($basePublicStorage, 0755, true);
        }

        $categoriesData = [];
        $totalUsedBytes = 0;
        $totalFilesCount = 0;

        foreach (self::$categories as $key => $subDir) {
            $path = $basePublicStorage . DIRECTORY_SEPARATOR . $subDir;
            $catBytes = 0;
            $catFiles = 0;

            if (File::exists($path)) {
                $allFiles = File::allFiles($path);
                $catFiles = count($allFiles);
                foreach ($allFiles as $file) {
                    $catBytes += $file->getSize();
                }
            }

            $totalUsedBytes += $catBytes;
            $totalFilesCount += $catFiles;

            $categoriesData[$key] = [
                'nama'        => ucfirst($key),
                'folder'      => $subDir,
                'files_count' => $catFiles,
                'bytes'       => $catBytes,
                'formatted'   => self::formatBytes($catBytes),
            ];
        }

        // Hitung juga folder backups
        $backupDir = storage_path('app/backups');
        $backupBytes = 0;
        $backupFiles = 0;
        if (File::exists($backupDir)) {
            $bFiles = File::files($backupDir);
            $backupFiles = count($bFiles);
            foreach ($bFiles as $f) {
                $backupBytes += $f->getSize();
            }
        }
        $categoriesData['backup'] = [
            'nama'        => 'Backup DB',
            'folder'      => 'backups',
            'files_count' => $backupFiles,
            'bytes'       => $backupBytes,
            'formatted'   => self::formatBytes($backupBytes),
        ];

        // Hitung juga folder backup sertifikat ber-TTE
        $tteBackupDir = CertificateTteBackupService::getBackupDirectory();
        $tteBackupBytes = 0;
        $tteBackupFiles = 0;
        if (File::exists($tteBackupDir)) {
            $tFiles = File::files($tteBackupDir);
            foreach ($tFiles as $tf) {
                if (strtolower($tf->getExtension()) === 'zip') {
                    $tteBackupFiles++;
                    $tteBackupBytes += $tf->getSize();
                }
            }
        }
        $categoriesData['backup_sertifikat_tte'] = [
            'nama'        => 'Backup Sertifikat TTE',
            'folder'      => CertificateTteBackupService::BACKUP_FOLDER_NAME,
            'files_count' => $tteBackupFiles,
            'bytes'       => $tteBackupBytes,
            'formatted'   => self::formatBytes($tteBackupBytes),
        ];

        // Hitung juga folder private media (SCORM, H5P, video, dokumen)
        $privateDir = storage_path('app/private');
        $privateBytes = 0;
        $privateFiles = 0;
        if (File::exists($privateDir)) {
            $pFiles = File::allFiles($privateDir);
            $privateFiles = count($pFiles);
            foreach ($pFiles as $f) {
                $privateBytes += $f->getSize();
            }
        }
        $categoriesData['private'] = [
            'nama'        => 'Private Media (SCORM/H5P/Materi)',
            'folder'      => 'private',
            'files_count' => $privateFiles,
            'bytes'       => $privateBytes,
            'formatted'   => self::formatBytes($privateBytes),
        ];

        $diskPath = storage_path();
        $freeDiskBytes = disk_free_space($diskPath) ?: 0;
        $totalDiskBytes = disk_total_space($diskPath) ?: 0;

        $totalUsedCombined = $totalUsedBytes + $backupBytes + $tteBackupBytes + $privateBytes;
        $totalFilesCombined = $totalFilesCount + $backupFiles + $tteBackupFiles + $privateFiles;

        return [
            'total_used_bytes' => $totalUsedCombined,
            'total_used_formatted' => self::formatBytes($totalUsedCombined),
            'total_files'      => $totalFilesCombined,
            'free_disk_bytes'  => $freeDiskBytes,
            'free_disk_formatted' => self::formatBytes($freeDiskBytes),
            'total_disk_bytes' => $totalDiskBytes,
            'total_disk_formatted' => self::formatBytes($totalDiskBytes),
            'disk_used_percentage' => $totalDiskBytes > 0 ? round((($totalDiskBytes - $freeDiskBytes) / $totalDiskBytes) * 100, 1) : 0,
            'categories'       => $categoriesData,
        ];
    }

    /**
     * Daftar berkas pada direktori storage dengan fitur filter & pencarian
     */
    public static function listFiles(array $filters = []): array
    {
        $basePublic = storage_path('app/public');
        $category = $filters['category'] ?? 'semua';
        $search = strtolower(trim($filters['search'] ?? ''));
        $extension = strtolower(trim($filters['extension'] ?? ''));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(5, min(100, (int) ($filters['per_page'] ?? 15)));

        $targetDirectories = [];
        if ($category === 'semua' || empty($category)) {
            $targetDirectories = [storage_path('app/public')];
        } elseif ($category === 'backup') {
            $targetDirectories = [storage_path('app/backups')];
        } elseif (isset(self::$categories[$category])) {
            $targetDirectories = [$basePublic . DIRECTORY_SEPARATOR . self::$categories[$category]];
        } else {
            $targetDirectories = [$basePublic];
        }

        $allResults = [];

        foreach ($targetDirectories as $dir) {
            if (!File::exists($dir)) continue;

            $files = File::allFiles($dir);
            foreach ($files as $file) {
                $fileName = $file->getFilename();
                $ext = strtolower($file->getExtension());
                $relPath = str_replace([storage_path('app') . DIRECTORY_SEPARATOR, storage_path('app') . '/'], '', $file->getPathname());
                $relPath = str_replace('\\', '/', $relPath);

                // Filter search
                if (!empty($search) && !str_contains(strtolower($fileName), $search)) {
                    continue;
                }

                // Filter extension
                if (!empty($extension) && $ext !== $extension) {
                    continue;
                }

                $allResults[] = [
                    'name'         => $fileName,
                    'path'         => $relPath,
                    'extension'    => $ext,
                    'size_bytes'   => $file->getSize(),
                    'size_formatted' => self::formatBytes($file->getSize()),
                    'last_modified'=> date('Y-m-d H:i:s', $file->getMTime()),
                    'is_public'    => str_starts_with($relPath, 'public/'),
                ];
            }
        }

        // Urutkan berdasarkan waktu terakhir diubah (terbaru dulu)
        usort($allResults, fn($a, $b) => strcmp($b['last_modified'], $a['last_modified']));

        $totalItems = count($allResults);
        $offset = ($page - 1) * $perPage;
        $items = array_slice($allResults, $offset, $perPage);

        return [
            'current_page' => $page,
            'per_page'     => $perPage,
            'total'        => $totalItems,
            'last_page'    => (int) ceil($totalItems / $perPage),
            'data'         => $items,
        ];
    }

    /**
     * Pindai Berkas Tanpa Relasi (Orphan Files Scanner)
     */
    public static function scanOrphans(): array
    {
        $basePublic = storage_path('app/public');
        if (!File::exists($basePublic)) {
            return ['orphan_count' => 0, 'total_reclaimable_bytes' => 0, 'total_reclaimable_formatted' => '0 B', 'files' => []];
        }

        // 1. Kumpulkan semua referensi file dan direktori paket aktif dari database
        $dbReferencedFiles = [];
        $activePackageDirs = [];

        try {
            // A. Sertifikat
            $sertifikatFiles = Sertifikat::pluck('tautan_berkas')->filter()->all();
            foreach ($sertifikatFiles as $f) {
                if ($f && $f !== '-') {
                    $cleanPath = ltrim(str_replace(['/storage/', 'storage/', 'public/'], '', $f), '/');
                    $dbReferencedFiles[basename($cleanPath)] = true;
                }
            }

            // B. Materi & Modul (termasuk paket H5P & SCORM baik public maupun private)
            $materiFiles = Materi::pluck('tautan_atau_berkas')->filter()->all();
            foreach ($materiFiles as $f) {
                if (empty($f) || filter_var($f, FILTER_VALIDATE_URL)) continue;
                $cleanPath = ltrim(str_replace(['/api/media/', 'api/media/', '/storage/', 'storage/', 'public/', 'private/'], '', $f), '/');
                $dbReferencedFiles[basename($cleanPath)] = true;

                // Deteksi direktori paket terkompresi (H5P / SCORM)
                if (preg_match('#(?:^|/)(h5p/[^/?#]+)#', $cleanPath, $matches)) {
                    $activePackageDirs[] = $matches[1];
                } elseif (preg_match('#(?:^|/)(scorm/[^/?#]+)#', $cleanPath, $matches)) {
                    $activePackageDirs[] = $matches[1];
                }
            }

            // C. Thumbnails Pembelajaran, Modul, Komunitas, dan KMS
            $pembelajaranThumbs = Pembelajaran::pluck('thumbnail')->filter()->all();
            $modulThumbs = Modul::pluck('thumbnail')->filter()->all();
            $komunitasThumbs = Komunitas::pluck('thumbnail')->filter()->all();
            $kmsThumbs = Schema::hasTable('kms_knowledge')
                ? KmsKnowledge::withTrashed()->pluck('thumbnail_path')->filter()->all()
                : [];

            foreach (array_merge($pembelajaranThumbs, $modulThumbs, $komunitasThumbs, $kmsThumbs) as $f) {
                if (empty($f) || filter_var($f, FILTER_VALIDATE_URL)) continue;
                $cleanPath = ltrim(str_replace(['/storage/', 'storage/', 'public/'], '', $f), '/');
                $dbReferencedFiles[basename($cleanPath)] = true;
            }
        } catch (Throwable $e) {
            Log::warning('Gagal query relasi file DB saat scan orphan: ' . $e->getMessage());
        }

        // 2. Bandingkan dengan seluruh file fisik di storage/app/public
        $orphanFiles = [];
        $totalBytes = 0;

        $physicalFiles = File::allFiles($basePublic);
        foreach ($physicalFiles as $file) {
            $baseName = $file->getFilename();

            // Abaikan file sistem tersembunyi
            if ($baseName === '.gitignore' || str_starts_with($baseName, '.')) {
                continue;
            }

            $relPath = str_replace([storage_path('app') . DIRECTORY_SEPARATOR, storage_path('app') . '/'], '', $file->getPathname());
            $relPath = str_replace('\\', '/', $relPath);
            $relPublicPath = ltrim(str_replace('public/', '', $relPath), '/');

            // Cek apakah file adalah aset bagian dari paket H5P atau SCORM yang aktif
            $isInsideActivePackage = false;
            foreach ($activePackageDirs as $pkgDir) {
                if (str_starts_with($relPublicPath, $pkgDir . '/') || $relPublicPath === $pkgDir) {
                    $isInsideActivePackage = true;
                    break;
                }
            }

            if ($isInsideActivePackage) {
                continue;
            }

            if (!isset($dbReferencedFiles[$baseName])) {
                $orphanFiles[] = [
                    'name'          => $baseName,
                    'path'          => $relPath,
                    'extension'     => strtolower($file->getExtension()),
                    'size_bytes'    => $file->getSize(),
                    'size_formatted'=> self::formatBytes($file->getSize()),
                    'last_modified' => date('Y-m-d H:i:s', $file->getMTime()),
                ];
                $totalBytes += $file->getSize();
            }
        }

        // Urutkan berdasarkan waktu terakhir diubah (terbaru dulu)
        usort($orphanFiles, fn($a, $b) => strcmp($b['last_modified'], $a['last_modified']));

        return [
            'orphan_count'               => count($orphanFiles),
            'total_reclaimable_bytes'    => $totalBytes,
            'total_reclaimable_formatted'=> self::formatBytes($totalBytes),
            'files'                      => $orphanFiles,
        ];
    }

    /**
     * Bersihkan berkas tanpa relasi terpilih atau seluruhnya
     */
    public static function cleanOrphans(array $pathsToDelete = [], ?Pengguna $user = null): array
    {
        $scan = self::scanOrphans();
        $availableOrphans = collect($scan['files'])->keyBy('path');

        $deletedCount = 0;
        $deletedBytes = 0;
        $failedPaths = [];

        // Jika array kosong, bersihkan semua yang terdeteksi
        $targetPaths = empty($pathsToDelete) ? $availableOrphans->keys()->all() : $pathsToDelete;

        $realStorage = realpath(storage_path('app/public'));
        $normStorage = $realStorage ? strtolower(str_replace('\\', '/', $realStorage)) : '';

        foreach ($targetPaths as $relPath) {
            $relPath = ltrim(str_replace('\\', '/', $relPath), '/');
            if (str_starts_with($relPath, 'storage/')) {
                $relPath = 'public/' . substr($relPath, 8);
            }
            if (!str_starts_with($relPath, 'public/')) {
                $relPath = 'public/' . $relPath;
            }

            $fullPath = storage_path('app/' . $relPath);
            $realPath = realpath($fullPath);
            $normRealPath = $realPath ? strtolower(str_replace('\\', '/', $realPath)) : '';

            // Cegah directory traversal & pastikan hanya di dalam public storage
            if (
                $realPath && 
                $normStorage !== '' && 
                str_starts_with($normRealPath, $normStorage . '/') && 
                File::exists($realPath)
            ) {
                $size = filesize($realPath);
                $deleted = @unlink($realPath) || File::delete($realPath);
                if ($deleted) {
                    $deletedCount++;
                    $deletedBytes += $size;
                } else {
                    $failedPaths[] = $relPath;
                }
            } else {
                $failedPaths[] = $relPath;
            }
        }

        // Catat ke Log Aktivitas
        LogAktivitasService::log([
            'user'        => $user,
            'module'      => 'E_FILE',
            'action'      => 'DELETE',
            'status'      => 'sukses',
            'severity'    => 'danger',
            'description' => "Pembersihan berkas tanpa relasi (unlinked files): Berhasil menghapus {$deletedCount} berkas (" . self::formatBytes($deletedBytes) . " dihemat).",
        ]);

        return [
            'deleted_count'        => $deletedCount,
            'deleted_bytes'        => $deletedBytes,
            'deleted_formatted'    => self::formatBytes($deletedBytes),
            'failed_count'         => count($failedPaths),
            'failed_paths'         => $failedPaths,
        ];
    }

    /**
     * Hapus berkas tunggal secara aman
     */
    public static function deleteSingleFile(string $relPath, ?Pengguna $user = null): bool
    {
        $relPath = ltrim(str_replace('\\', '/', $relPath), '/');
        if (str_starts_with($relPath, 'storage/')) {
            $relPath = 'public/' . substr($relPath, 8);
        }
        if (!str_starts_with($relPath, 'public/') && !str_starts_with($relPath, 'backups/')) {
            if (file_exists(storage_path('app/public/' . $relPath))) {
                $relPath = 'public/' . $relPath;
            }
        }

        $fullPath = storage_path('app/' . $relPath);
        $realPath = realpath($fullPath);
        $realStoragePublic = realpath(storage_path('app/public'));
        $realStorageBackup = realpath(storage_path('app/backups'));

        $normRealPath = $realPath ? strtolower(str_replace('\\', '/', $realPath)) : '';
        $normPublic = $realStoragePublic ? strtolower(str_replace('\\', '/', $realStoragePublic)) : '';
        $normBackup = $realStorageBackup ? strtolower(str_replace('\\', '/', $realStorageBackup)) : '';

        // Validasi ketat keamanan: berkas harus berada di dalam public atau backups
        $isInsideAllowed = (
            ($normPublic !== '' && str_starts_with($normRealPath, $normPublic . '/')) ||
            ($normBackup !== '' && str_starts_with($normRealPath, $normBackup . '/'))
        );

        if ($isInsideAllowed && File::exists($realPath)) {
            $fileName = basename($realPath);
            $deleted = false;

            if (is_dir($realPath)) {
                $deleted = File::deleteDirectory($realPath);
            } else {
                $deleted = @unlink($realPath) || File::delete($realPath);
            }

            if ($deleted) {
                LogAktivitasService::log([
                    'user'        => $user,
                    'module'      => 'E_FILE',
                    'action'      => 'DELETE',
                    'status'      => 'sukses',
                    'severity'    => 'danger',
                    'description' => "Penghapusan berkas storage tunggal: {$fileName} ({$relPath})",
                ]);
                return true;
            }
        }

        return false;
    }

    /**
     * Format byte ke satuan yang mudah dibaca
     */
    public static function formatBytes(int $bytes, int $precision = 2): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);

        $bytes /= (1 << (10 * $pow));

        return round($bytes, $precision) . ' ' . $units[$pow];
    }
}
