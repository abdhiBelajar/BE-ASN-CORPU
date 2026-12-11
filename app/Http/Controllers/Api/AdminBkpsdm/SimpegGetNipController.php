<?php

namespace App\Http\Controllers\Api\AdminBkpsdm;

use App\Http\Controllers\Controller;
use App\Models\Pengguna;
use App\Services\SimpegGetNipService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SimpegGetNipController extends Controller
{
    public function __construct(private readonly SimpegGetNipService $simpegGetNip)
    {
    }

    public function show(Request $request, string $nip): JsonResponse
    {
        $cleanNip = trim($nip);

        if (strlen($cleanNip) !== 18 || !ctype_digit($cleanNip)) {
            return response()->json([
                'success' => false,
                'message' => 'NIP harus terdiri dari 18 digit angka untuk sinkronisasi SIMPEG.',
            ], 422);
        }

        $includeName = $request->boolean('include_name');

        if ($includeName && Pengguna::withTrashed()->where('nip', $cleanNip)->exists()) {
            return response()->json([
                'success' => false,
                'code' => 'ALREADY_REGISTERED',
                'message' => 'NIP ini sudah terdaftar sebagai pengguna. Gunakan menu Edit Pengguna untuk memperbarui data.',
            ], 409);
        }

        $result = $this->simpegGetNip->getByNip($cleanNip, $includeName);

        if (!($result['success'] ?? false)) {
            return response()->json([
                'success' => false,
                'code' => $result['code'] ?? 'SIMPEG_ERROR',
                'message' => $result['message'] ?? 'Gagal mengambil data dari SIMPEG.',
            ], (int) ($result['http_status'] ?? 502));
        }

        return response()->json([
            'success' => true,
            'message' => 'Data pegawai berhasil diambil dari SIMPEG.',
            'source' => $result['source'] ?? 'simpeg',
            'data' => $result['data'],
        ]);
    }
}
