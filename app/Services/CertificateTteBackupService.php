<?php

namespace App\Services;

use App\Models\BackupSertifikatTte;
use App\Models\Komunitas;
use App\Models\Pembelajaran;
use App\Models\Pengguna;
use App\Models\Sertifikat;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

class CertificateTteBackupService
{
    public const BACKUP_FOLDER_NAME = 'backups_sertifikat_tte';
    public const LOCK_KEY = 'root_backup_sertifikat_tte_lock';
    public const LOCK_TTL_SECONDS = 300;
    public const ZIP_FLUSH_INTERVAL = 200;
    public const STALE_RUNNING_MINUTES = 15;
    public const MAX_ANOMALY_PREVIEW = 200;

    /**
     * Pastikan direktori terisolasi untuk arsip backup sertifikat TTE tersedia.
     */
    public static function getBackupDirectory(): string
    {
        $dir = config('filesystems.tte_backup_dir') ?: storage_path('app/' . self::BACKUP_FOLDER_NAME);
        if (!File::exists($dir)) {
            File::makeDirectory($dir, 0755, true);
        }

        return $dir;
    }

    /**
     * Resolusi aman path arsip backup (mencegah path traversal lintas Windows/Linux).
     */
    public static function resolveSafeBackupPath(?string $relativePath): ?string
    {
        if (empty($relativePath)) {
            return null;
        }

        $cleanName = basename(str_replace('\\', '/', $relativePath));
        if ($cleanName === '' || $cleanName === '.' || $cleanName === '..' || !str_ends_with(strtolower($cleanName), '.zip')) {
            return null;
        }

        $backupDir = self::getBackupDirectory();
        $realBase = realpath($backupDir);
        if ($realBase === false) {
            return null;
        }

        $candidate = $realBase . DIRECTORY_SEPARATOR . $cleanName;
        $realCandidate = realpath($candidate);
        if ($realCandidate === false || !is_file($realCandidate)) {
            return null;
        }

        $normBase = strtolower(rtrim(str_replace('\\', '/', $realBase), '/')) . '/';
        $normCandidate = strtolower(str_replace('\\', '/', $realCandidate));

        if (!str_starts_with($normCandidate, $normBase)) {
            return null;
        }

        return $realCandidate;
    }

    /**
     * Resolusi aman path fisik berkas PDF sertifikat ber-TTE pada private storage.
     */
    public static function resolveSafeSignedCertificatePath(?string $signedFilePath): ?string
    {
        if (empty($signedFilePath)) {
            return null;
        }

        $normalizedRel = ltrim(str_replace('\\', '/', trim($signedFilePath)), '/');
        if ($normalizedRel === '' || str_contains($normalizedRel, '..')) {
            return null;
        }

        $disk = Storage::disk('local');
        if (!$disk->exists($normalizedRel)) {
            return null;
        }

        $fullPath = $disk->path($normalizedRel);
        $realFile = realpath($fullPath);
        $certRoot = realpath($disk->path('certificates'));

        if ($realFile === false || $certRoot === false || !is_file($realFile) || !is_readable($realFile)) {
            return null;
        }

        $normRoot = strtolower(rtrim(str_replace('\\', '/', $certRoot), '/')) . '/';
        $normFile = strtolower(str_replace('\\', '/', $realFile));

        if (!str_starts_with($normFile, $normRoot)) {
            return null;
        }

        return $realFile;
    }

    /**
     * Evaluasi kondisi fisik dan integritas SHA-256 satu berkas sertifikat ber-TTE.
     *
     * @return array{status: string, real_path: ?string, size_bytes: int, actual_hash: ?string}
     */
    public static function inspectSignedCertificateFile(Sertifikat $sertifikat, bool $verifyHash = true): array
    {
        $realPath = self::resolveSafeSignedCertificatePath($sertifikat->signed_file_path);
        if (!$realPath) {
            return [
                'status' => 'missing',
                'real_path' => null,
                'size_bytes' => 0,
                'actual_hash' => null,
            ];
        }

        $size = (int) @filesize($realPath);
        if ($size <= 0) {
            return [
                'status' => 'missing',
                'real_path' => null,
                'size_bytes' => 0,
                'actual_hash' => null,
            ];
        }

        $actualHash = null;
        if ($verifyHash || !empty($sertifikat->signed_file_hash)) {
            $actualHash = @hash_file('sha256', $realPath) ?: null;
            if (!empty($sertifikat->signed_file_hash) && $actualHash !== null) {
                if (!hash_equals(strtolower((string) $sertifikat->signed_file_hash), strtolower($actualHash))) {
                    return [
                        'status' => 'hash_mismatch',
                        'real_path' => $realPath,
                        'size_bytes' => $size,
                        'actual_hash' => $actualHash,
                    ];
                }
            }
        }

        return [
            'status' => 'valid',
            'real_path' => $realPath,
            'size_bytes' => $size,
            'actual_hash' => $actualHash,
        ];
    }

    /**
     * Tandai otomatis backup berstatus 'berjalan' yang macet > 15 menit saat lock tidak aktif.
     */
    public static function reconcileStaleRunningBackups(): void
    {
        $cutoff = now()->subMinutes(self::STALE_RUNNING_MINUTES);
        $staleQuery = BackupSertifikatTte::where('status', BackupSertifikatTte::STATUS_BERJALAN)
            ->where('dibuat_pada', '<', $cutoff);

        if (!$staleQuery->exists()) {
            return;
        }

        $lock = Cache::lock(self::LOCK_KEY, 5);
        if ($lock->get()) {
            try {
                $staleQuery->update([
                    'status' => BackupSertifikatTte::STATUS_GAGAL,
                    'pesan_error' => 'Proses backup terhenti tak terduga (timeout atau gangguan proses server).',
                ]);
            } finally {
                $lock->release();
            }
        }
    }

    /**
     * Cek apakah proses backup sertifikat TTE sedang berjalan.
     */
    public static function isBackupRunning(): bool
    {
        return BackupSertifikatTte::where('status', BackupSertifikatTte::STATUS_BERJALAN)
            ->where('dibuat_pada', '>=', now()->subMinutes(self::STALE_RUNNING_MINUTES))
            ->exists();
    }

    /**
     * Ringkasan statistik kesiapan berkas sertifikat ber-TTE dan arsip backup.
     */
    public static function getOverviewStats(): array
    {
        self::reconcileStaleRunningBackups();

        $totalSignedRecords = 0;
        $totalPhysicalValid = 0;
        $totalPhysicalMissing = 0;
        $totalHashMismatch = 0;
        $totalSignedBytes = 0;
        $courseCounts = [];
        $communityCounts = [];

        Sertifikat::query()
            ->where('status_tte', Sertifikat::STATUS_SIGNED)
            ->with([
                'pendaftaran:pendaftaran_id,pembelajaran_id,pengguna_id',
                'pendaftaran.pembelajaran' => fn ($q) => $q->withTrashed()->select('pembelajaran_id', 'komunitas_id', 'judul_pembelajaran', 'deleted_at'),
                'pendaftaran.pembelajaran.komunitas' => fn ($q) => $q->withTrashed()->select('komunitas_id', 'nama_komunitas', 'deleted_at'),
            ])
            ->chunkById(200, function ($certs) use (
                &$totalSignedRecords,
                &$totalPhysicalValid,
                &$totalPhysicalMissing,
                &$totalHashMismatch,
                &$totalSignedBytes,
                &$courseCounts,
                &$communityCounts
            ) {
                foreach ($certs as $cert) {
                    $totalSignedRecords++;
                    $inspection = self::inspectSignedCertificateFile($cert, true);

                    if ($inspection['status'] === 'valid') {
                        $totalPhysicalValid++;
                        $totalSignedBytes += $inspection['size_bytes'];
                    } elseif ($inspection['status'] === 'hash_mismatch') {
                        $totalHashMismatch++;
                        $totalSignedBytes += $inspection['size_bytes'];
                    } else {
                        $totalPhysicalMissing++;
                    }

                    $pemb = $cert->pendaftaran?->pembelajaran;
                    if ($pemb) {
                        $pid = (int) $pemb->pembelajaran_id;
                        if (!isset($courseCounts[$pid])) {
                            $title = $pemb->judul_pembelajaran ?: "Pelatihan #{$pid}";
                            if ($pemb->trashed()) {
                                $title .= ' (Diarsipkan)';
                            }
                            $courseCounts[$pid] = [
                                'pembelajaran_id' => $pid,
                                'judul_pembelajaran' => $title,
                                'komunitas_id' => $pemb->komunitas_id ? (int) $pemb->komunitas_id : null,
                                'total_signed' => 0,
                                'is_archived' => (bool) $pemb->trashed(),
                            ];
                        }
                        $courseCounts[$pid]['total_signed']++;

                        $kom = $pemb->komunitas;
                        if ($kom) {
                            $kid = (int) $kom->komunitas_id;
                            if (!isset($communityCounts[$kid])) {
                                $kName = $kom->nama_komunitas ?: "Komunitas #{$kid}";
                                if ($kom->trashed()) {
                                    $kName .= ' (Diarsipkan)';
                                }
                                $communityCounts[$kid] = [
                                    'komunitas_id' => $kid,
                                    'nama_komunitas' => $kName,
                                    'total_signed' => 0,
                                    'is_archived' => (bool) $kom->trashed(),
                                ];
                            }
                            $communityCounts[$kid]['total_signed']++;
                        }
                    }
                }
            }, 'pendaftaran_id');

        usort($courseCounts, fn ($a, $b) => strcmp($a['judul_pembelajaran'], $b['judul_pembelajaran']));
        usort($communityCounts, fn ($a, $b) => strcmp($a['nama_komunitas'], $b['nama_komunitas']));

        $backupDir = self::getBackupDirectory();
        $totalBackupBytes = 0;
        $physicalArchivesCount = 0;
        if (File::exists($backupDir)) {
            foreach (File::files($backupDir) as $file) {
                if (strtolower($file->getExtension()) === 'zip') {
                    $physicalArchivesCount++;
                    $totalBackupBytes += $file->getSize();
                }
            }
        }

        $totalBackupArchives = BackupSertifikatTte::where('status', BackupSertifikatTte::STATUS_SUKSES)->count();
        $lastBackup = BackupSertifikatTte::where('status', BackupSertifikatTte::STATUS_SUKSES)
            ->orderByDesc('dibuat_pada')
            ->first();

        $diskPath = storage_path();
        $freeDiskBytes = (int) (@disk_free_space($diskPath) ?: 0);
        $totalDiskBytes = (int) (@disk_total_space($diskPath) ?: 0);
        $diskUsedPercentage = $totalDiskBytes > 0
            ? round((($totalDiskBytes - $freeDiskBytes) / $totalDiskBytes) * 100, 1)
            : 0;

        return [
            'total_signed_records' => $totalSignedRecords,
            'total_physical_valid' => $totalPhysicalValid,
            'total_physical_missing' => $totalPhysicalMissing,
            'total_hash_mismatch' => $totalHashMismatch,
            'total_signed_bytes' => $totalSignedBytes,
            'total_signed_formatted' => StorageManagerService::formatBytes($totalSignedBytes),
            'total_backup_archives' => $totalBackupArchives,
            'physical_archives_count' => $physicalArchivesCount,
            'total_backup_bytes' => $totalBackupBytes,
            'total_backup_formatted' => StorageManagerService::formatBytes($totalBackupBytes),
            'last_backup_at' => $lastBackup?->dibuat_pada?->toIso8601String(),
            'last_backup_file' => $lastBackup?->nama_file,
            'last_backup_size' => $lastBackup ? StorageManagerService::formatBytes($lastBackup->ukuran_bytes) : '0 B',
            'free_disk_bytes' => $freeDiskBytes,
            'free_disk_formatted' => StorageManagerService::formatBytes($freeDiskBytes),
            'total_disk_bytes' => $totalDiskBytes,
            'total_disk_formatted' => StorageManagerService::formatBytes($totalDiskBytes),
            'disk_used_percentage' => $diskUsedPercentage,
            'is_backup_running' => self::isBackupRunning(),
            'filter_options' => [
                'courses' => array_values($courseCounts),
                'communities' => array_values($communityCounts),
            ],
        ];
    }

    /**
     * Bangun query dasar sertifikat ber-TTE berdasarkan opsi cakupan/filter.
     */
    protected static function buildScopedSignedQuery(array $options): Builder
    {
        $query = Sertifikat::query()
            ->where('status_tte', Sertifikat::STATUS_SIGNED)
            ->with([
                'pendaftaran:pendaftaran_id,pembelajaran_id,pengguna_id,diselesaikan_pada',
                'pendaftaran.pengguna:pengguna_id,nip,nama_lengkap,unit_kerja',
                'pendaftaran.pembelajaran' => fn ($q) => $q->withTrashed()->select('pembelajaran_id', 'komunitas_id', 'judul_pembelajaran', 'deleted_at'),
                'pendaftaran.pembelajaran.komunitas' => fn ($q) => $q->withTrashed()->select('komunitas_id', 'nama_komunitas', 'deleted_at'),
            ]);

        $cakupan = $options['cakupan'] ?? BackupSertifikatTte::CAKUPAN_SEMUA;

        if ($cakupan === BackupSertifikatTte::CAKUPAN_PEMBELAJARAN && !empty($options['pembelajaran_id'])) {
            $pembId = (int) $options['pembelajaran_id'];
            $query->whereHas('pendaftaran', fn ($q) => $q->where('pembelajaran_id', $pembId));
        } elseif ($cakupan === BackupSertifikatTte::CAKUPAN_KOMUNITAS && !empty($options['komunitas_id'])) {
            $komId = (int) $options['komunitas_id'];
            $query->whereHas('pendaftaran.pembelajaran', fn ($q) => $q->withTrashed()->where('komunitas_id', $komId));
        } elseif ($cakupan === BackupSertifikatTte::CAKUPAN_RENTANG_TANGGAL) {
            if (!empty($options['tanggal_mulai'])) {
                $start = Carbon::parse($options['tanggal_mulai'])->startOfDay();
                $query->where(function ($sub) use ($start) {
                    $sub->where('ditandatangani_pada', '>=', $start)
                        ->orWhere(function ($fb) use ($start) {
                            $fb->whereNull('ditandatangani_pada')
                                ->whereDate('tanggal_terbit', '>=', $start->toDateString());
                        });
                });
            }
            if (!empty($options['tanggal_selesai'])) {
                $end = Carbon::parse($options['tanggal_selesai'])->endOfDay();
                $query->where(function ($sub) use ($end) {
                    $sub->where('ditandatangani_pada', '<=', $end)
                        ->orWhere(function ($fb) use ($end) {
                            $fb->whereNull('ditandatangani_pada')
                                ->whereDate('tanggal_terbit', '<=', $end->toDateString());
                        });
                });
            }
        }

        return $query;
    }

    /**
     * Buat arsip backup sertifikat ber-TTE (.zip) secara atomik, aman dari EMFILE, dan terverifikasi SHA-256.
     *
     * @throws RuntimeException dengan HTTP status code pada $e->getCode() (409, 422, 507, atau 500)
     */
    public static function createBackup(?Pengguna $user = null, array $options = [], string $tipe = 'manual'): BackupSertifikatTte
    {
        @ini_set('max_execution_time', '300');
        @ini_set('memory_limit', '512M');

        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException(
                'Ekstensi PHP Zip (ZipArchive) belum aktif di server. Aktifkan ekstensi zip pada php.ini lalu restart server.',
                500
            );
        }

        self::reconcileStaleRunningBackups();

        $lock = Cache::lock(self::LOCK_KEY, self::LOCK_TTL_SECONDS);
        if (!$lock->get()) {
            throw new RuntimeException(
                'Proses backup sertifikat ber-TTE lain sedang berjalan. Tunggu hingga selesai sebelum membuat arsip baru.',
                409
            );
        }

        $backupRecord = null;
        $tempZipPath = null;
        $completedNormally = false;

        try {
            $cakupan = $options['cakupan'] ?? BackupSertifikatTte::CAKUPAN_SEMUA;
            $verifyHash = array_key_exists('verify_hash', $options) ? (bool) $options['verify_hash'] : true;
            $pembelajaranId = !empty($options['pembelajaran_id']) ? (int) $options['pembelajaran_id'] : null;
            $komunitasId = !empty($options['komunitas_id']) ? (int) $options['komunitas_id'] : null;
            $tanggalMulai = !empty($options['tanggal_mulai']) ? Carbon::parse($options['tanggal_mulai'])->toDateString() : null;
            $tanggalSelesai = !empty($options['tanggal_selesai']) ? Carbon::parse($options['tanggal_selesai'])->toDateString() : null;

            // 1. Pre-flight check: hitung jumlah & estimasi ukuran berkas fisik pada cakupan terpilih
            $totalTerdata = 0;
            $estimatedBytes = 0;
            $availablePhysicalCount = 0;

            self::buildScopedSignedQuery($options)
                ->chunkById(200, function ($certs) use (&$totalTerdata, &$estimatedBytes, &$availablePhysicalCount) {
                    foreach ($certs as $cert) {
                        $totalTerdata++;
                        $realPath = self::resolveSafeSignedCertificatePath($cert->signed_file_path);
                        if ($realPath) {
                            $size = (int) @filesize($realPath);
                            if ($size > 0) {
                                $availablePhysicalCount++;
                                $estimatedBytes += $size;
                            }
                        }
                    }
                }, 'pendaftaran_id');

            if ($totalTerdata === 0) {
                throw new RuntimeException(
                    'Tidak ditemukan sertifikat ber-TTE resmi (status signed) untuk cakupan filter yang dipilih.',
                    422
                );
            }

            if ($availablePhysicalCount === 0) {
                throw new RuntimeException(
                    "Terdapat {$totalTerdata} catatan sertifikat ber-TTE di database, tetapi seluruh berkas fisik PDF tidak ditemukan di disk server.",
                    422
                );
            }

            // 2. Guard kapasitas disk sebelum memulai penulisan arsip
            $backupDir = self::getBackupDirectory();
            $minBufferBytes = (int) config('backup.tte_min_free_buffer_bytes', 100 * 1024 * 1024);
            $requiredBytes = (int) ceil($estimatedBytes * 1.25) + $minBufferBytes;
            $freeBytes = @disk_free_space($backupDir);

            if ($freeBytes !== false && $freeBytes < $requiredBytes) {
                throw new RuntimeException(
                    'Sisa ruang disk server tidak mencukupi untuk membuat arsip backup. Dibutuhkan minimal '
                    . StorageManagerService::formatBytes($requiredBytes)
                    . ', tersedia '
                    . StorageManagerService::formatBytes((int) $freeBytes) . '.',
                    507
                );
            }

            // 3. Tentukan label cakupan & nama berkas arsip deterministik
            [$labelCakupan, $scopeSlug] = self::buildScopeLabelAndSlug($cakupan, $pembelajaranId, $komunitasId, $tanggalMulai, $tanggalSelesai);
            $timestamp = now()->format('Y_m_d_His');
            $uniqueSuffix = strtolower(Str::random(4));
            $fileName = "backup_sertifikat_tte_{$scopeSlug}_{$timestamp}_{$uniqueSuffix}.zip";
            $finalZipPath = $backupDir . DIRECTORY_SEPARATOR . $fileName;
            $tempZipPath = $finalZipPath . '.tmp';

            $backupRecord = BackupSertifikatTte::create([
                'nama_file' => $fileName,
                'lokasi_penyimpanan' => self::BACKUP_FOLDER_NAME . '/' . $fileName,
                'ukuran_bytes' => 0,
                'cakupan' => $cakupan,
                'filter_pembelajaran_id' => $pembelajaranId,
                'filter_komunitas_id' => $komunitasId,
                'filter_tanggal_mulai' => $tanggalMulai,
                'filter_tanggal_selesai' => $tanggalSelesai,
                'label_cakupan' => $labelCakupan,
                'total_sertifikat_terdata' => $totalTerdata,
                'total_berkas_dikemas' => 0,
                'total_berkas_hilang' => 0,
                'total_hash_mismatch' => 0,
                'tipe_backup' => $tipe,
                'status' => BackupSertifikatTte::STATUS_BERJALAN,
                'dibuat_oleh_pengguna_id' => $user?->pengguna_id,
            ]);

            // Daftarkan shutdown handler untuk mencegah status 'berjalan' macet bila terjadi fatal error / OOM
            $recordId = $backupRecord->backup_tte_id;
            $shutdownTempPath = $tempZipPath;
            register_shutdown_function(function () use (&$completedNormally, $recordId, $shutdownTempPath) {
                if ($completedNormally) {
                    return;
                }
                $lastError = error_get_last();
                if ($lastError && in_array($lastError['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                    if (is_file($shutdownTempPath)) {
                        @unlink($shutdownTempPath);
                    }
                    try {
                        BackupSertifikatTte::where('backup_tte_id', $recordId)
                            ->where('status', BackupSertifikatTte::STATUS_BERJALAN)
                            ->update([
                                'status' => BackupSertifikatTte::STATUS_GAGAL,
                                'pesan_error' => 'Fatal error PHP saat membuat arsip: ' . ($lastError['message'] ?? 'Unknown fatal error'),
                            ]);
                    } catch (Throwable $ignored) {
                        // Abaikan jika koneksi DB sudah terputus pada shutdown
                    }
                }
            });

            // 4. Inisialisasi arsip sementara & kemas PDF secara bertahap (chunked flush per 200 file)
            $zip = new ZipArchive();
            if ($zip->open($tempZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Gagal menginisialisasi berkas arsip sementara di direktori penyimpanan.', 500);
            }

            $zipOpen = true;
            $packedInBatch = 0;
            $totalPacked = 0;
            $totalMissing = 0;
            $totalMismatch = 0;
            $usedEntryPaths = [];
            $courseSummaryMap = [];
            $manifestEntries = [];
            $anomalies = [];

            try {
                self::buildScopedSignedQuery($options)
                    ->orderBy('pendaftaran_id')
                    ->chunkById(200, function ($certs) use (
                        &$zip,
                        &$zipOpen,
                        $tempZipPath,
                        $verifyHash,
                        &$packedInBatch,
                        &$totalPacked,
                        &$totalMissing,
                        &$totalMismatch,
                        &$usedEntryPaths,
                        &$courseSummaryMap,
                        &$manifestEntries,
                        &$anomalies
                    ) {
                        foreach ($certs as $cert) {
                            $pemb = $cert->pendaftaran?->pembelajaran;
                            $kom = $pemb?->komunitas;
                            $pengguna = $cert->pendaftaran?->pengguna;

                            $pid = (int) ($cert->pendaftaran?->pembelajaran_id ?? 0);
                            $courseTitle = $pemb?->judul_pembelajaran ?: "Pelatihan_{$pid}";
                            $courseSlug = Str::slug($courseTitle, '_');
                            $courseSlug = substr($courseSlug ?: 'pelatihan', 0, 40);
                            $folderName = "pembelajaran_{$pid}_{$courseSlug}";

                            $nipRaw = trim((string) ($cert->nip_snapshot ?: ($pengguna?->nip ?? '')));
                            $nipClean = preg_replace('/[^0-9A-Za-z_-]/', '', $nipRaw);
                            if ($nipClean === '') {
                                $nipClean = 'SERT_' . substr((string) $cert->sertifikat_id, 0, 8);
                            }

                            $namaPeserta = $cert->nama_lengkap_snapshot ?: ($pengguna?->nama_lengkap ?? 'Peserta');
                            $unitKerja = $cert->unit_kerja_snapshot ?: ($pengguna?->unit_kerja ?? '-');
                            $inspection = self::inspectSignedCertificateFile($cert, $verifyHash);

                            if (!isset($courseSummaryMap[$pid])) {
                                $courseSummaryMap[$pid] = [
                                    'pembelajaran_id' => $pid,
                                    'judul_pembelajaran' => $courseTitle . ($pemb && $pemb->trashed() ? ' (Diarsipkan)' : ''),
                                    'nama_komunitas' => $kom?->nama_komunitas ?? '-',
                                    'dikemas' => 0,
                                    'hilang' => 0,
                                    'hash_mismatch' => 0,
                                ];
                            }

                            if ($inspection['status'] === 'missing' || empty($inspection['real_path'])) {
                                $totalMissing++;
                                $courseSummaryMap[$pid]['hilang']++;
                                if (count($anomalies) < self::MAX_ANOMALY_PREVIEW) {
                                    $anomalies[] = [
                                        'sertifikat_id' => $cert->sertifikat_id,
                                        'nomor_sertifikat' => $cert->nomor_sertifikat,
                                        'nip' => $nipRaw ?: '-',
                                        'nama_lengkap' => $namaPeserta,
                                        'judul_pembelajaran' => $courseTitle,
                                        'status' => 'missing',
                                        'keterangan' => 'Berkas fisik PDF tidak ditemukan atau berukuran 0 byte di private storage.',
                                    ];
                                }

                                $manifestEntries[] = [
                                    'sertifikat_id' => $cert->sertifikat_id,
                                    'nomor_sertifikat' => $cert->nomor_sertifikat,
                                    'nip' => $nipRaw ?: '-',
                                    'nama_lengkap' => $namaPeserta,
                                    'unit_kerja' => $unitKerja,
                                    'jp_snapshot' => (float) ($cert->jp_snapshot ?? 0),
                                    'pembelajaran_id' => $pid,
                                    'judul_pembelajaran' => $courseTitle,
                                    'nama_komunitas' => $kom?->nama_komunitas ?? '-',
                                    'tanggal_terbit' => $cert->tanggal_terbit?->format('Y-m-d'),
                                    'ditandatangani_pada' => $cert->ditandatangani_pada?->toIso8601String(),
                                    'zip_entry_path' => null,
                                    'ukuran_bytes' => 0,
                                    'sha256_db' => $cert->signed_file_hash,
                                    'sha256_file' => null,
                                    'status_integritas' => 'missing',
                                ];
                                continue;
                            }

                            if ($inspection['status'] === 'hash_mismatch') {
                                $totalMismatch++;
                                $courseSummaryMap[$pid]['hash_mismatch']++;
                                if (count($anomalies) < self::MAX_ANOMALY_PREVIEW) {
                                    $anomalies[] = [
                                        'sertifikat_id' => $cert->sertifikat_id,
                                        'nomor_sertifikat' => $cert->nomor_sertifikat,
                                        'nip' => $nipRaw ?: '-',
                                        'nama_lengkap' => $namaPeserta,
                                        'judul_pembelajaran' => $courseTitle,
                                        'status' => 'hash_mismatch',
                                        'keterangan' => 'Hash SHA-256 berkas PDF di disk berbeda dari catatan saat impor TTE (tetap disertakan ke arsip untuk audit).',
                                    ];
                                }
                            }

                            $baseFileName = "{$nipClean}_sign.pdf";
                            $entryPath = "{$folderName}/{$baseFileName}";
                            if (isset($usedEntryPaths[$entryPath])) {
                                $usedEntryPaths[$entryPath]++;
                                $seq = $usedEntryPaths[$entryPath];
                                $entryPath = "{$folderName}/{$nipClean}_sign_{$seq}.pdf";
                            } else {
                                $usedEntryPaths[$entryPath] = 1;
                            }

                            if (!$zip->addFile($inspection['real_path'], $entryPath)) {
                                throw new RuntimeException("Gagal menambahkan berkas {$entryPath} ke dalam arsip ZIP.", 500);
                            }
                            $zip->setCompressionName($entryPath, ZipArchive::CM_STORE);

                            $totalPacked++;
                            $packedInBatch++;
                            $courseSummaryMap[$pid]['dikemas']++;

                            $manifestEntries[] = [
                                'sertifikat_id' => $cert->sertifikat_id,
                                'nomor_sertifikat' => $cert->nomor_sertifikat,
                                'nip' => $nipRaw ?: '-',
                                'nama_lengkap' => $namaPeserta,
                                'unit_kerja' => $unitKerja,
                                'jp_snapshot' => (float) ($cert->jp_snapshot ?? 0),
                                'pembelajaran_id' => $pid,
                                'judul_pembelajaran' => $courseTitle,
                                'nama_komunitas' => $kom?->nama_komunitas ?? '-',
                                'tanggal_terbit' => $cert->tanggal_terbit?->format('Y-m-d'),
                                'ditandatangani_pada' => $cert->ditandatangani_pada?->toIso8601String(),
                                'zip_entry_path' => $entryPath,
                                'ukuran_bytes' => $inspection['size_bytes'],
                                'sha256_db' => $cert->signed_file_hash,
                                'sha256_file' => $inspection['actual_hash'],
                                'status_integritas' => $inspection['status'],
                            ];

                            // Flush handle berkas setiap 200 PDF untuk mencegah limit OS EMFILE (512 Windows / 1024 Linux)
                            if ($packedInBatch >= self::ZIP_FLUSH_INTERVAL) {
                                if (!$zip->close()) {
                                    throw new RuntimeException('Gagal menulis batch arsip ZIP ke disk.', 500);
                                }
                                $zipOpen = false;
                                $packedInBatch = 0;

                                $zip = new ZipArchive();
                                if ($zip->open($tempZipPath) !== true) {
                                    throw new RuntimeException('Gagal membuka ulang arsip sementara untuk batch berikutnya.', 500);
                                }
                                $zipOpen = true;
                            }
                        }
                    }, 'pendaftaran_id');

                if ($totalPacked === 0) {
                    throw new RuntimeException('Tidak ada berkas fisik PDF sertifikat ber-TTE yang dapat dikemas.', 422);
                }

                // 5. Tambahkan manifest.json dan daftar_sertifikat_tte.csv ke akar arsip ZIP
                $manifestPayload = [
                    'generated_at' => now()->toIso8601String(),
                    'app' => config('app.name', 'ASN-CORPU BKPSDM'),
                    'backup_file' => $fileName,
                    'cakupan' => $cakupan,
                    'label_cakupan' => $labelCakupan,
                    'created_by' => $user ? [
                        'pengguna_id' => $user->pengguna_id,
                        'nip' => $user->nip,
                        'nama_lengkap' => $user->nama_lengkap,
                    ] : 'Sistem Terjadwal (CLI)',
                    'summary' => [
                        'total_sertifikat_terdata' => $totalTerdata,
                        'total_berkas_dikemas' => $totalPacked,
                        'total_berkas_hilang' => $totalMissing,
                        'total_hash_mismatch' => $totalMismatch,
                    ],
                    'courses' => array_values($courseSummaryMap),
                    'certificates' => $manifestEntries,
                ];

                $zip->addFromString(
                    'manifest.json',
                    json_encode($manifestPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                );
                $zip->addFromString('daftar_sertifikat_tte.csv', self::buildManifestCsv($manifestEntries));

                if (!$zip->close()) {
                    throw new RuntimeException('Gagal menutup dan menyelesaikan penulisan berkas arsip ZIP.', 500);
                }
                $zipOpen = false;
            } finally {
                if ($zipOpen) {
                    @$zip->close();
                }
            }

            // 6. Verifikasi integritas struktur ZIP (CHECKCONS) sebelum rename atomik
            $verifyZip = new ZipArchive();
            $checkCode = $verifyZip->open($tempZipPath, ZipArchive::CHECKCONS);
            if ($checkCode !== true) {
                throw new RuntimeException("Verifikasi struktur ZIP gagal (kode {$checkCode}). Arsip dibatalkan.", 500);
            }
            $verifyZip->close();

            if (!is_file($tempZipPath) || (int) filesize($tempZipPath) <= 0) {
                throw new RuntimeException('Berkas arsip backup kosong atau gagal ditulis ke disk.', 500);
            }

            $sizeBytes = (int) filesize($tempZipPath);
            $archiveSha256 = hash_file('sha256', $tempZipPath);

            if (!@rename($tempZipPath, $finalZipPath)) {
                if (!@copy($tempZipPath, $finalZipPath)) {
                    throw new RuntimeException('Gagal memindahkan arsip sementara ke lokasi akhir penyimpanan.', 500);
                }
                @unlink($tempZipPath);
            }
            $tempZipPath = null;

            $backupRecord->update([
                'status' => BackupSertifikatTte::STATUS_SUKSES,
                'ukuran_bytes' => $sizeBytes,
                'total_berkas_dikemas' => $totalPacked,
                'total_berkas_hilang' => $totalMissing,
                'total_hash_mismatch' => $totalMismatch,
                'checksum_hash' => $archiveSha256,
                'terakhir_diverifikasi_pada' => now(),
                'status_verifikasi_terakhir' => 'valid',
                'ringkasan_json' => [
                    'courses' => array_values($courseSummaryMap),
                    'anomalies' => $anomalies,
                    'anomalies_truncated' => ($totalMissing + $totalMismatch) > count($anomalies),
                ],
            ]);

            LogAktivitasService::log([
                'user' => $user,
                'module' => 'BACKUP_TTE',
                'action' => 'CREATE',
                'status' => 'sukses',
                'severity' => 'warning',
                'description' => "Backup sertifikat ber-TTE berhasil: {$fileName} ({$totalPacked} PDF dikemas, " . StorageManagerService::formatBytes($sizeBytes) . ").",
                'subject_type' => BackupSertifikatTte::class,
                'subject_id' => $backupRecord->backup_tte_id,
            ]);

            $completedNormally = true;

            return $backupRecord->fresh(['dibuatOleh:pengguna_id,nama_lengkap,nip']);
        } catch (Throwable $e) {
            $completedNormally = true;

            if ($tempZipPath && is_file($tempZipPath)) {
                @unlink($tempZipPath);
            }

            if ($backupRecord) {
                $backupRecord->update([
                    'status' => BackupSertifikatTte::STATUS_GAGAL,
                    'pesan_error' => $e->getMessage(),
                ]);

                LogAktivitasService::log([
                    'user' => $user,
                    'module' => 'BACKUP_TTE',
                    'action' => 'CREATE',
                    'status' => 'gagal',
                    'severity' => 'danger',
                    'description' => 'Gagal membuat backup sertifikat ber-TTE: ' . $e->getMessage(),
                    'subject_type' => BackupSertifikatTte::class,
                    'subject_id' => $backupRecord->backup_tte_id,
                ]);
            }

            if ($e instanceof RuntimeException && in_array($e->getCode(), [409, 422, 507], true)) {
                throw $e;
            }

            Log::error('Kegagalan backup sertifikat ber-TTE: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            throw new RuntimeException($e->getMessage(), 500, $e);
        } finally {
            $lock->release();
        }
    }

    /**
     * Verifikasi ulang integritas SHA-256 & struktur ZIP dari arsip cadangan yang tersimpan di disk.
     */
    public static function verifyArchiveIntegrity(BackupSertifikatTte $backup, ?Pengguna $user = null): array
    {
        $realPath = self::resolveSafeBackupPath($backup->lokasi_penyimpanan);
        $now = now();

        if (!$realPath) {
            $backup->update([
                'terakhir_diverifikasi_pada' => $now,
                'status_verifikasi_terakhir' => 'missing',
            ]);

            LogAktivitasService::log([
                'user' => $user,
                'module' => 'BACKUP_TTE',
                'action' => 'VERIFY',
                'status' => 'gagal',
                'severity' => 'danger',
                'description' => "Verifikasi arsip TTE gagal (berkas fisik tidak ditemukan): {$backup->nama_file}",
                'subject_type' => BackupSertifikatTte::class,
                'subject_id' => $backup->backup_tte_id,
            ]);

            return [
                'status' => 'missing',
                'is_valid' => false,
                'message' => 'Berkas fisik arsip ZIP tidak ditemukan di direktori penyimpanan server.',
                'expected_hash' => $backup->checksum_hash,
                'actual_hash' => null,
                'zip_entries_count' => 0,
                'verified_at' => $now->toIso8601String(),
            ];
        }

        $actualHash = hash_file('sha256', $realPath);
        $hashMatches = !empty($backup->checksum_hash)
            && hash_equals(strtolower($backup->checksum_hash), strtolower($actualHash));

        $zipOk = false;
        $entriesCount = 0;
        if (class_exists(ZipArchive::class)) {
            $zip = new ZipArchive();
            if ($zip->open($realPath, ZipArchive::CHECKCONS) === true) {
                $zipOk = true;
                $entriesCount = $zip->numFiles;
                $zip->close();
            }
        }

        $isValid = $hashMatches && $zipOk;
        $status = $isValid ? 'valid' : 'corrupt';

        $backup->update([
            'terakhir_diverifikasi_pada' => $now,
            'status_verifikasi_terakhir' => $status,
        ]);

        LogAktivitasService::log([
            'user' => $user,
            'module' => 'BACKUP_TTE',
            'action' => 'VERIFY',
            'status' => $isValid ? 'sukses' : 'gagal',
            'severity' => $isValid ? 'info' : 'danger',
            'description' => $isValid
                ? "Verifikasi integritas arsip TTE valid: {$backup->nama_file} ({$entriesCount} entri ZIP, SHA-256 cocok)."
                : "Verifikasi integritas arsip TTE gagal (korup atau hash berubah): {$backup->nama_file}.",
            'subject_type' => BackupSertifikatTte::class,
            'subject_id' => $backup->backup_tte_id,
        ]);

        return [
            'status' => $status,
            'is_valid' => $isValid,
            'message' => $isValid
                ? "Arsip valid dan utuh. Hash SHA-256 cocok serta struktur ZIP lolos pemeriksaan ({$entriesCount} entri)."
                : (!$zipOk
                    ? 'Struktur berkas ZIP rusak dan gagal lolos pemeriksaan konsistensi.'
                    : 'Hash SHA-256 berkas di disk tidak cocok dengan catatan integritas awal.'),
            'expected_hash' => $backup->checksum_hash,
            'actual_hash' => $actualHash,
            'zip_entries_count' => $entriesCount,
            'verified_at' => $now->toIso8601String(),
        ];
    }

    /**
     * Daftar berpaginasi sertifikat ber-TTE untuk Tab Audit Berkas di halaman Root.
     */
    public static function listSignedCertificates(array $filters = []): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(5, min(50, (int) ($filters['per_page'] ?? 15)));
        $search = trim((string) ($filters['search'] ?? ''));
        $pembelajaranId = !empty($filters['pembelajaran_id']) ? (int) $filters['pembelajaran_id'] : null;
        $komunitasId = !empty($filters['komunitas_id']) ? (int) $filters['komunitas_id'] : null;
        $physicalStatus = strtolower(trim((string) ($filters['physical_status'] ?? 'all')));

        $query = Sertifikat::query()
            ->where('status_tte', Sertifikat::STATUS_SIGNED)
            ->with([
                'pendaftaran:pendaftaran_id,pembelajaran_id,pengguna_id',
                'pendaftaran.pengguna:pengguna_id,nip,nama_lengkap,unit_kerja',
                'pendaftaran.pembelajaran' => fn ($q) => $q->withTrashed()->select('pembelajaran_id', 'komunitas_id', 'judul_pembelajaran', 'deleted_at'),
                'pendaftaran.pembelajaran.komunitas' => fn ($q) => $q->withTrashed()->select('komunitas_id', 'nama_komunitas', 'deleted_at'),
                'diimportOleh:pengguna_id,nama_lengkap,nip',
            ]);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('nip_snapshot', 'like', "%{$search}%")
                    ->orWhere('nama_lengkap_snapshot', 'like', "%{$search}%")
                    ->orWhere('nomor_sertifikat', 'like', "%{$search}%")
                    ->orWhereHas('pendaftaran.pengguna', function ($uq) use ($search) {
                        $uq->where('nip', 'like', "%{$search}%")
                            ->orWhere('nama_lengkap', 'like', "%{$search}%");
                    });
            });
        }

        if ($pembelajaranId) {
            $query->whereHas('pendaftaran', fn ($q) => $q->where('pembelajaran_id', $pembelajaranId));
        }

        if ($komunitasId) {
            $query->whereHas('pendaftaran.pembelajaran', fn ($q) => $q->withTrashed()->where('komunitas_id', $komunitasId));
        }

        $query->orderByDesc('ditandatangani_pada')->orderByDesc('dibuat_pada');

        // Jika tidak memfilter berdasarkan status fisik disk, paginasi langsung di SQL
        if (!in_array($physicalStatus, ['valid', 'missing', 'hash_mismatch'], true)) {
            $paginator = $query->paginate($perPage, ['*'], 'page', $page);
            $items = $paginator->getCollection()->map(fn (Sertifikat $cert) => self::formatCertificateAuditRow($cert))->values()->all();

            return [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'data' => $items,
            ];
        }

        // Jika memfilter berdasarkan status fisik (valid / missing / hash_mismatch), evaluasi secara chunked
        $matched = [];
        $query->chunk(200, function ($certs) use ($physicalStatus, &$matched) {
            foreach ($certs as $cert) {
                $row = self::formatCertificateAuditRow($cert);
                if ($row['physical_status'] === $physicalStatus) {
                    $matched[] = $row;
                }
            }
        });

        $total = count($matched);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $safePage = min($page, $lastPage);
        $offset = ($safePage - 1) * $perPage;

        return [
            'current_page' => $safePage,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => $lastPage,
            'data' => array_slice($matched, $offset, $perPage),
        ];
    }

    protected static function formatCertificateAuditRow(Sertifikat $cert): array
    {
        $inspection = self::inspectSignedCertificateFile($cert, true);
        $pemb = $cert->pendaftaran?->pembelajaran;
        $kom = $pemb?->komunitas;
        $pengguna = $cert->pendaftaran?->pengguna;

        return [
            'sertifikat_id' => $cert->sertifikat_id,
            'nomor_sertifikat' => $cert->nomor_sertifikat,
            'nip' => $cert->nip_snapshot ?: ($pengguna?->nip ?? '-'),
            'nama_lengkap' => $cert->nama_lengkap_snapshot ?: ($pengguna?->nama_lengkap ?? 'Peserta'),
            'unit_kerja' => $cert->unit_kerja_snapshot ?: ($pengguna?->unit_kerja ?? '-'),
            'pembelajaran_id' => $cert->pendaftaran?->pembelajaran_id,
            'judul_pembelajaran' => $pemb
                ? ($pemb->judul_pembelajaran . ($pemb->trashed() ? ' (Diarsipkan)' : ''))
                : 'Pelatihan Tidak Ditemukan',
            'nama_komunitas' => $kom?->nama_komunitas ?? '-',
            'jp_snapshot' => (float) ($cert->jp_snapshot ?? 0),
            'ditandatangani_pada' => $cert->ditandatangani_pada?->toIso8601String(),
            'diimport_oleh' => $cert->diimportOleh?->nama_lengkap,
            'signed_file_path' => $cert->signed_file_path,
            'signed_file_hash' => $cert->signed_file_hash,
            'physical_status' => $inspection['status'],
            'size_bytes' => $inspection['size_bytes'],
            'size_formatted' => StorageManagerService::formatBytes($inspection['size_bytes']),
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected static function buildScopeLabelAndSlug(
        string $cakupan,
        ?int $pembelajaranId,
        ?int $komunitasId,
        ?string $tanggalMulai,
        ?string $tanggalSelesai
    ): array {
        if ($cakupan === BackupSertifikatTte::CAKUPAN_PEMBELAJARAN && $pembelajaranId) {
            $pemb = Pembelajaran::withTrashed()->find($pembelajaranId);
            $title = $pemb?->judul_pembelajaran ?: "Pelatihan #{$pembelajaranId}";
            return [
                'Pelatihan: ' . Str::limit($title, 180),
                'pelatihan_' . $pembelajaranId,
            ];
        }

        if ($cakupan === BackupSertifikatTte::CAKUPAN_KOMUNITAS && $komunitasId) {
            $kom = Komunitas::withTrashed()->find($komunitasId);
            $name = $kom?->nama_komunitas ?: "Komunitas #{$komunitasId}";
            return [
                'Komunitas: ' . Str::limit($name, 180),
                'komunitas_' . $komunitasId,
            ];
        }

        if ($cakupan === BackupSertifikatTte::CAKUPAN_RENTANG_TANGGAL) {
            $from = $tanggalMulai ?: 'awal';
            $to = $tanggalSelesai ?: 'sekarang';
            return [
                "Rentang TTE: {$from} s/d {$to}",
                'periode_' . str_replace('-', '', $from) . '_' . str_replace('-', '', $to),
            ];
        }

        return ['Seluruh Sertifikat ber-TTE', 'semua'];
    }

    protected static function buildManifestCsv(array $entries): string
    {
        $stream = fopen('php://temp', 'r+');
        // UTF-8 BOM agar Excel membaca teks Indonesia dengan benar
        fwrite($stream, "\xEF\xBB\xBF");

        fputcsv($stream, [
            'ID Sertifikat',
            'Nomor Sertifikat',
            'NIP',
            'Nama Lengkap',
            'Unit Kerja',
            'JP',
            'ID Pelatihan',
            'Judul Pelatihan',
            'Komunitas',
            'Tanggal Terbit',
            'Ditandatangani Pada',
            'Lokasi Dalam ZIP',
            'Ukuran (Bytes)',
            'Status Integritas',
            'SHA-256 (Database)',
            'SHA-256 (Berkas)',
        ]);

        foreach ($entries as $entry) {
            fputcsv($stream, [
                $entry['sertifikat_id'] ?? '',
                $entry['nomor_sertifikat'] ?? '',
                $entry['nip'] ?? '',
                $entry['nama_lengkap'] ?? '',
                $entry['unit_kerja'] ?? '',
                $entry['jp_snapshot'] ?? 0,
                $entry['pembelajaran_id'] ?? '',
                $entry['judul_pembelajaran'] ?? '',
                $entry['nama_komunitas'] ?? '',
                $entry['tanggal_terbit'] ?? '',
                $entry['ditandatangani_pada'] ?? '',
                $entry['zip_entry_path'] ?? '',
                $entry['ukuran_bytes'] ?? 0,
                $entry['status_integritas'] ?? '',
                $entry['sha256_db'] ?? '',
                $entry['sha256_file'] ?? '',
            ]);
        }

        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return $csv ?: '';
    }
}
