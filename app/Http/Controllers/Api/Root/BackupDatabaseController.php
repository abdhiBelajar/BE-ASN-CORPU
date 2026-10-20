<?php

namespace App\Http\Controllers\Api\Root;

use App\Http\Controllers\Controller;
use App\Models\BackupDatabase;
use App\Services\DatabaseBackupService;
use App\Services\LogAktivitasService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class BackupDatabaseController extends Controller
{
    /**
     * Daftar berkas cadangan basis data
     */
    public function index(Request $request): JsonResponse
    {
        $backups = BackupDatabase::with('dibuatOleh:pengguna_id,nama_lengkap,nip')
            ->orderByDesc('dibuat_pada')
            ->paginate(15);

        // Tambahkan atribut cek keberadaan fisik file di server
        $backups->getCollection()->transform(function ($item) {
            $fullPath = storage_path('app/' . $item->lokasi_penyimpanan);
            $item->file_exists = File::exists($fullPath);
            return $item;
        });

        $dbInfo = DatabaseBackupService::getDatabaseInfo();

        return response()->json([
            'status'  => 'success',
            'data'    => $backups,
            'db_info' => $dbInfo,
        ]);
    }

    /**
     * Dapatkan info kesehatan basis data
     */
    public function dbInfo(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data'   => DatabaseBackupService::getDatabaseInfo(),
        ]);
    }

    /**
     * Memicu pembuatan cadangan baru secara manual
     */
    public function generate(Request $request): JsonResponse
    {
        try {
            $user = $request->user();
            $backup = DatabaseBackupService::createBackup($user, 'manual');

            return response()->json([
                'status'  => 'success',
                'message' => "Berkas cadangan {$backup->nama_file} berhasil dibuat.",
                'data'    => $backup,
            ], 201);
        } catch (Throwable $e) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Gagal membuat cadangan database: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Unduh berkas cadangan database
     */
    public function download($id, Request $request): BinaryFileResponse|JsonResponse
    {
        $backup = BackupDatabase::find($id);

        if (!$backup) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Data riwayat backup tidak ditemukan.',
            ], 404);
        }

        $filePath = storage_path('app/' . $backup->lokasi_penyimpanan);

        if (!File::exists($filePath)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Berkas fisik cadangan tidak ditemukan di server penyimpanan.',
            ], 404);
        }

        // Catat aktivitas unduhan berkas penting ke Audit Trail
        LogAktivitasService::log([
            'user'        => $request->user(),
            'module'      => 'BACKUP',
            'action'      => 'DOWNLOAD',
            'status'      => 'sukses',
            'severity'    => 'warning',
            'description' => "Root mengunduh berkas cadangan basis data: {$backup->nama_file} (" . round($backup->ukuran_bytes / 1024 / 1024, 2) . " MB)",
            'subject_type'=> BackupDatabase::class,
            'subject_id'  => $backup->backup_id,
        ]);

        return response()->download($filePath, $backup->nama_file, [
            'Content-Type' => 'application/gzip',
        ]);
    }

    /**
     * Hapus berkas cadangan database
     */
    public function destroy($id, Request $request): JsonResponse
    {
        $backup = BackupDatabase::find($id);

        if (!$backup) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Data riwayat backup tidak ditemukan.',
            ], 404);
        }

        $filePath = storage_path('app/' . $backup->lokasi_penyimpanan);
        $fileName = $backup->nama_file;

        if (File::exists($filePath)) {
            @unlink($filePath);
        }

        $backup->delete();

        LogAktivitasService::log([
            'user'        => $request->user(),
            'module'      => 'BACKUP',
            'action'      => 'DELETE',
            'status'      => 'sukses',
            'severity'    => 'danger',
            'description' => "Root menghapus berkas cadangan basis data: {$fileName}",
        ]);

        return response()->json([
            'status'  => 'success',
            'message' => "Berkas cadangan {$fileName} berhasil dihapus dari sistem.",
        ]);
    }
}
