<?php

namespace App\Http\Controllers\Api\Root;

use App\Http\Controllers\Controller;
use App\Services\StorageManagerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class EFileController extends Controller
{
    /**
     * Ringkasan penggunaan kapasitas penyimpanan berkas
     */
    public function summary(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data'   => StorageManagerService::getStorageSummary(),
        ]);
    }

    /**
     * Daftar berkas yang tersimpan di storage
     */
    public function listFiles(Request $request): JsonResponse
    {
        $filters = $request->only(['category', 'search', 'extension', 'page', 'per_page']);

        return response()->json([
            'status' => 'success',
            'data'   => StorageManagerService::listFiles($filters),
        ]);
    }

    /**
     * Unduh atau streaming preview berkas secara aman
     */
    public function downloadFile(Request $request): BinaryFileResponse|JsonResponse
    {
        $path = $request->query('path') ?? $request->input('path');

        if (empty($path)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Parameter path berkas wajib disertakan.',
            ], 400);
        }

        $path = ltrim(str_replace('\\', '/', $path), '/');
        if (str_starts_with($path, 'storage/')) {
            $path = 'public/' . substr($path, 8);
        }
        if (!str_starts_with($path, 'public/') && !str_starts_with($path, 'backups/')) {
            if (file_exists(storage_path('app/public/' . $path))) {
                $path = 'public/' . $path;
            }
        }

        // Cegah path traversal
        $fullPath = storage_path('app/' . $path);
        $realPath = realpath($fullPath);
        $realStorage = realpath(storage_path('app'));

        $normRealPath = $realPath ? strtolower(str_replace('\\', '/', $realPath)) : '';
        $normStorage = $realStorage ? strtolower(str_replace('\\', '/', $realStorage)) : '';

        if (!$realPath || $normStorage === '' || !str_starts_with($normRealPath, $normStorage . '/') || !File::exists($realPath)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Berkas tidak ditemukan atau akses ditolak.',
            ], 404);
        }

        $fileName = basename($realPath);
        $mimeType = File::mimeType($realPath) ?: 'application/octet-stream';

        // Jika request preview (gambar atau PDF), tampilkan inline
        $disposition = $request->query('preview') === 'true' ? 'inline' : 'attachment';

        return response()->file($realPath, [
            'Content-Type'        => $mimeType,
            'Content-Disposition' => "{$disposition}; filename=\"{$fileName}\"",
        ]);
    }

    /**
     * Pindai berkas tanpa relasi (Orphan Files) yang tidak memiliki relasi di basis data
     */
    public function scanOrphans(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data'   => StorageManagerService::scanOrphans(),
        ]);
    }

    /**
     * Bersihkan berkas tanpa relasi (Orphan Files)
     */
    public function cleanOrphans(Request $request): JsonResponse
    {
        $paths = $request->input('paths', []);
        $result = StorageManagerService::cleanOrphans((array) $paths, $request->user());

        return response()->json([
            'status'  => 'success',
            'message' => "Berhasil membersihkan {$result['deleted_count']} berkas tanpa relasi ({$result['deleted_formatted']} dipulihkan).",
            'data'    => $result,
        ]);
    }

    /**
     * Hapus berkas tunggal secara aman
     */
    public function deleteFile(Request $request): JsonResponse
    {
        $path = $request->input('path') ?? $request->query('path');

        if (empty($path)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Path berkas tidak boleh kosong.',
            ], 400);
        }

        $success = StorageManagerService::deleteSingleFile($path, $request->user());

        if (!$success) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Gagal menghapus berkas. Pastikan berkas ada dan berada di direktori yang sah.',
            ], 400);
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'Berkas berhasil dihapus dari penyimpanan.',
        ]);
    }
}
