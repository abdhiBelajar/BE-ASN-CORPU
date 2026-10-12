<?php

namespace App\Http\Controllers\Api\AdminBkpsdm;

use App\Http\Controllers\Controller;
use App\Models\LogAktivitas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LogAktivitasController extends Controller
{
    /**
     * Menampilkan daftar riwayat log aktivitas dengan filter
     */
    public function index(Request $request)
    {
        $query = LogAktivitas::query()
            ->filter($request->all())
            ->orderByDesc('dibuat_pada');

        $perPage = min(max((int) $request->input('per_page', 20), 5), 100);
        $logs = $query->paginate($perPage);

        return response()->json([
            'status'  => 'success',
            'message' => 'Daftar riwayat log aktivitas berhasil diambil',
            'data'    => $logs
        ]);
    }

    /**
     * Menampilkan detail satu log (termasuk diff old_data vs new_data)
     */
    public function show($id)
    {
        $log = LogAktivitas::with('pengguna')->findOrFail($id);

        return response()->json([
            'status'  => 'success',
            'message' => 'Detail log aktivitas berhasil diambil',
            'data'    => $log
        ]);
    }

    /**
     * Statistik ringkasan log untuk dashboard Admin BKPSDM
     */
    public function statistik()
    {
        $hariIni = now()->startOfDay();

        $totalLogHariIni = LogAktivitas::where('dibuat_pada', '>=', $hariIni)->count();
        $totalAktivitasGagal = LogAktivitas::where('status', 'gagal')
            ->where('dibuat_pada', '>=', now()->subDays(7))
            ->count();

        // 5 Modul Teraktif (7 hari terakhir)
        $modulTeraktif = LogAktivitas::where('dibuat_pada', '>=', now()->subDays(7))
            ->select('module', DB::raw('count(*) as total'))
            ->groupBy('module')
            ->orderByDesc('total')
            ->limit(5)
            ->get();

        // Aksi teratas
        $aksiTerbanyak = LogAktivitas::where('dibuat_pada', '>=', now()->subDays(7))
            ->select('action', DB::raw('count(*) as total'))
            ->groupBy('action')
            ->orderByDesc('total')
            ->limit(5)
            ->get();

        return response()->json([
            'status' => 'success',
            'data'   => [
                'total_log_hari_ini'   => $totalLogHariIni,
                'aktivitas_gagal_7hari' => $totalAktivitasGagal,
                'modul_teraktif'       => $modulTeraktif,
                'aksi_terbanyak'       => $aksiTerbanyak,
            ]
        ]);
    }

    /**
     * Ekspor data log aktivitas ke format CSV (Streaming aman untuk data besar)
     */
    public function export(Request $request): StreamedResponse
    {
        $filters = $request->all();
        $fileName = 'audit_log_aktivitas_' . now()->format('Ymd_His') . '.csv';

        $headers = [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
            'Pragma'              => 'no-cache',
            'Cache-Control'       => 'must-revalidate, post-check=0, pre-check=0',
            'Expires'             => '0',
        ];

        return response()->stream(function () use ($filters) {
            $handle = fopen('php://output', 'w');
            
            // Tambahkan BOM untuk UTF-8 (agar terbaca rapi di Microsoft Excel)
            fputs($handle, chr(0xEF) . chr(0xBB) . chr(0xBF));

            // Header Kolom CSV
            fputcsv($handle, [
                'ID Log',
                'Waktu Kejadian',
                'NIP',
                'Nama Pengguna',
                'Peran',
                'Unit Kerja',
                'Modul',
                'Aksi',
                'Status',
                'Tingkat (Severity)',
                'Deskripsi Aktivitas',
                'IP Address',
                'Metode',
                'URL'
            ]);

            LogAktivitas::filter($filters)
                ->orderByDesc('dibuat_pada')
                ->chunk(500, function ($logs) use ($handle) {
                    foreach ($logs as $log) {
                        fputcsv($handle, [
                            $log->log_id,
                            $log->dibuat_pada?->format('Y-m-d H:i:s'),
                            $log->nip ?? '-',
                            $log->nama_pengguna ?? '-',
                            $log->peran ?? '-',
                            $log->unit_kerja ?? '-',
                            $log->module,
                            $log->action,
                            strtoupper($log->status),
                            strtoupper($log->severity),
                            $log->description,
                            $log->ip_address ?? '-',
                            $log->method ?? '-',
                            $log->url ?? '-',
                        ]);
                    }
                });

            fclose($handle);
        }, 200, $headers);
    }
}
