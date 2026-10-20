<?php

namespace App\Http\Controllers\Api\Root;

use App\Http\Controllers\Controller;
use App\Models\BackupDatabase;
use App\Models\LogAktivitas;
use App\Services\DatabaseBackupService;
use App\Services\StorageManagerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

class RootDashboardController extends Controller
{
    /**
     * Ringkasan Dasbor Infrastruktur Admin System (Root)
     */
    public function index(Request $request): JsonResponse
    {
        // 1. Info Database
        $dbInfo = DatabaseBackupService::getDatabaseInfo();

        // 2. Info Storage
        $storageInfo = StorageManagerService::getStorageSummary();

        // 3. Info Backup Terakhir
        $lastBackup = BackupDatabase::where('status', 'sukses')
            ->orderByDesc('dibuat_pada')
            ->first();
        $totalBackupCount = BackupDatabase::where('status', 'sukses')->count();

        // 4. Statistik Log Aktivitas Hari Ini
        $today = now()->toDateString();
        $logsToday = LogAktivitas::whereDate('dibuat_pada', $today)->count();
        $errorsToday = LogAktivitas::whereDate('dibuat_pada', $today)
            ->where(function ($q) {
                $q->where('status', 'gagal')->orWhere('severity', 'danger');
            })
            ->count();
        $warningsToday = LogAktivitas::whereDate('dibuat_pada', $today)
            ->where('severity', 'warning')
            ->count();

        // 5. Recent Critical Logs
        $recentCriticalLogs = LogAktivitas::where('severity', 'danger')
            ->orWhere('status', 'gagal')
            ->orderByDesc('dibuat_pada')
            ->limit(5)
            ->get();

        return response()->json([
            'status' => 'success',
            'data'   => [
                'server' => [
                    'php_version'     => PHP_VERSION,
                    'laravel_version' => app()->version(),
                    'server_os'       => PHP_OS,
                    'timezone'        => config('app.timezone', 'Asia/Makassar'),
                    'server_time'     => now()->toIso8601String(),
                ],
                'database' => $dbInfo,
                'storage'  => $storageInfo,
                'backup'   => [
                    'total_backups'     => $totalBackupCount,
                    'last_backup_time'  => $lastBackup?->dibuat_pada?->toIso8601String(),
                    'last_backup_file'  => $lastBackup?->nama_file,
                    'last_backup_size'  => $lastBackup ? StorageManagerService::formatBytes($lastBackup->ukuran_bytes) : '0 B',
                ],
                'logs' => [
                    'today_count'    => $logsToday,
                    'errors_today'   => $errorsToday,
                    'warnings_today' => $warningsToday,
                    'recent_critical'=> $recentCriticalLogs,
                ],
            ],
        ]);
    }

    /**
     * Pemeriksaan status kesehatan infrastruktur sistem (Health Check)
     */
    public function healthCheck(): JsonResponse
    {
        $checks = [];

        // 1. Cek Koneksi DB
        try {
            $dbStart = microtime(true);
            DB::connection()->getPdo();
            $dbDuration = round((microtime(true) - $dbStart) * 1000, 2);
            $checks['database'] = [
                'status'   => 'ok',
                'latency'  => "{$dbDuration} ms",
                'message'  => 'Basis data MySQL/MariaDB terhubung normal.',
            ];
        } catch (Throwable $e) {
            $checks['database'] = [
                'status'  => 'error',
                'latency' => null,
                'message' => 'Koneksi basis data terputus: ' . $e->getMessage(),
            ];
        }

        // 2. Cek Izin Tulis Storage
        $storagePath = storage_path('app');
        $isWritable = is_writable($storagePath);
        $checks['storage_writable'] = [
            'status'  => $isWritable ? 'ok' : 'error',
            'path'    => $storagePath,
            'message' => $isWritable ? 'Direktori penyimpanan memiliki izin tulis.' : 'Direktori penyimpanan tidak dapat ditulisi (permission denied).',
        ];

        // 3. Cek Direktori Backup
        $backupDir = storage_path('app/backups');
        $backupDirWritable = is_writable($backupDir) || is_writable(dirname($backupDir));
        $checks['backup_storage'] = [
            'status'  => $backupDirWritable ? 'ok' : 'warning',
            'path'    => $backupDir,
            'message' => $backupDirWritable ? 'Direktori cadangan terisolasi dan siap.' : 'Direktori cadangan memerlukan penyesuaian izin akses.',
        ];

        $overallStatus = collect($checks)->every(fn($item) => $item['status'] === 'ok') ? 'healthy' : 'degraded';

        return response()->json([
            'status'         => $overallStatus,
            'timestamp'      => now()->toIso8601String(),
            'checks'         => $checks,
        ]);
    }
}
