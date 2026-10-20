<?php

namespace App\Http\Controllers\Api\Root;

use App\Http\Controllers\Controller;
use App\Models\LogAktivitas;
use App\Services\LogAktivitasService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LogAktivitasController extends Controller
{
    /**
     * Daftar log aktivitas dengan filter multi-kriteria
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->only([
            'search', 'module', 'action', 'status', 'severity',
            'peran', 'kode_ukerja', 'tanggal_mulai', 'tanggal_selesai',
        ]);

        $perPage = max(10, min(100, (int) $request->query('per_page', 25)));

        $logs = LogAktivitas::filter($filters)
            ->orderByDesc('dibuat_pada')
            ->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data'   => $logs,
        ]);
    }

    /**
     * Statistik ringkasan log audit trail
     */
    public function statistik(Request $request): JsonResponse
    {
        $today = now()->toDateString();

        $totalAll = LogAktivitas::count();
        $totalToday = LogAktivitas::whereDate('dibuat_pada', $today)->count();

        // Distribusi Severity
        $severityCounts = LogAktivitas::select('severity', DB::raw('count(*) as total'))
            ->groupBy('severity')
            ->pluck('total', 'severity')
            ->toArray();

        // Top 5 Modul Teraktif
        $topModules = LogAktivitas::select('module', DB::raw('count(*) as total'))
            ->groupBy('module')
            ->orderByDesc('total')
            ->limit(5)
            ->get();

        // Top 5 Aksi
        $topActions = LogAktivitas::select('action', DB::raw('count(*) as total'))
            ->groupBy('action')
            ->orderByDesc('total')
            ->limit(5)
            ->get();

        // Indikasi Kegagalan Autentikasi (Brute-force watch)
        $failedAuthCount = LogAktivitas::where('module', 'AUTENTIKASI')
            ->where('status', 'gagal')
            ->whereDate('dibuat_pada', $today)
            ->count();

        return response()->json([
            'status' => 'success',
            'data'   => [
                'total_all'         => $totalAll,
                'total_today'       => $totalToday,
                'severity'          => [
                    'info'    => $severityCounts['info'] ?? 0,
                    'warning' => $severityCounts['warning'] ?? 0,
                    'danger'  => $severityCounts['danger'] ?? 0,
                ],
                'failed_auth_today' => $failedAuthCount,
                'top_modules'       => $topModules,
                'top_actions'       => $topActions,
            ],
        ]);
    }

    /**
     * Detail log untuk modal inspeksi (JSON Diff)
     */
    public function show($id): JsonResponse
    {
        $log = LogAktivitas::with('pengguna')->find($id);

        if (!$log) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Log aktivitas tidak ditemukan',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data'   => $log,
        ]);
    }

    /**
     * Ekspor Log Aktivitas ke format CSV (dengan UTF-8 BOM untuk Excel)
     */
    public function export(Request $request): StreamedResponse
    {
        $filters = $request->only([
            'search', 'module', 'action', 'status', 'severity',
            'peran', 'kode_ukerja', 'tanggal_mulai', 'tanggal_selesai',
        ]);

        $fileName = 'audit_trail_asn_corpu_' . date('Y_m_d_His') . '.csv';

        // Catat aktivitas ekspor
        LogAktivitasService::log([
            'user'        => $request->user(),
            'module'      => 'AUDIT_TRAIL',
            'action'      => 'EXPORT',
            'status'      => 'sukses',
            'severity'    => 'info',
            'description' => "Root mengekspor berkas log audit trail: {$fileName}",
        ]);

        $headers = [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
            'Pragma'              => 'no-cache',
            'Cache-Control'       => 'must-revalidate, post-check=0, pre-check=0',
            'Expires'             => '0',
        ];

        return response()->stream(function () use ($filters) {
            $handle = fopen('php://output', 'w');
            
            // Tulis UTF-8 BOM agar Excel menampilkan aksen dan teks dengan benar
            fputs($handle, "\xEF\xBB\xBF");

            // Header Kolom
            fputcsv($handle, [
                'ID Log', 'Waktu (WITA)', 'NIP', 'Nama Pengguna', 'Peran',
                'Unit Kerja', 'Modul', 'Aksi', 'Status', 'Tingkat (Severity)',
                'Deskripsi Kejadian', 'IP Address', 'User Agent'
            ]);

            // Streaming data per-chunk 500 baris agar tidak memori leak
            LogAktivitas::filter($filters)
                ->orderByDesc('dibuat_pada')
                ->chunk(500, function ($logs) use ($handle) {
                    foreach ($logs as $log) {
                        fputcsv($handle, [
                            $log->log_id,
                            $log->dibuat_pada?->format('Y-m-d H:i:s'),
                            $log->nip ?: '-',
                            $log->nama_pengguna ?: 'Sistem/Tamu',
                            $log->peran ?: '-',
                            $log->unit_kerja ?: '-',
                            $log->module,
                            $log->action,
                            $log->status,
                            $log->severity,
                            $log->description,
                            $log->ip_address,
                            $log->user_agent,
                        ]);
                    }
                });

            fclose($handle);
        }, 200, $headers);
    }

    /**
     * Pembersihan retensi log lama (Prune)
     */
    public function prune(Request $request): JsonResponse
    {
        $request->validate([
            'days' => 'required|integer|in:30,60,90,180,365',
        ]);

        $days = (int) $request->days;
        $cutoffDate = now()->subDays($days);

        $deletedCount = LogAktivitas::where('dibuat_pada', '<', $cutoffDate)->delete();

        // Catat aktivitas pruning
        LogAktivitasService::log([
            'user'        => $request->user(),
            'module'      => 'AUDIT_TRAIL',
            'action'      => 'PRUNE',
            'status'      => 'sukses',
            'severity'    => 'danger',
            'description' => "Root melakukan pembersihan log audit retensi (> {$days} hari): {$deletedCount} catatan log dihapus.",
        ]);

        return response()->json([
            'status'  => 'success',
            'message' => "Berhasil membersihkan {$deletedCount} catatan log yang berusia lebih dari {$days} hari.",
            'data'    => [
                'deleted_count' => $deletedCount,
                'cutoff_date'   => $cutoffDate->toDateString(),
            ],
        ]);
    }
}
