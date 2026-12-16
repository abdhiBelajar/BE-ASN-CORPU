<?php

namespace App\Http\Controllers\Api\Root;

use App\Http\Controllers\Controller;
use App\Models\ApiClient;
use App\Services\LogAktivitasService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ApiClientController extends Controller
{
    /**
     * Daftar scope API resmi dari config/api_scopes.php.
     */
    public function scopes(): JsonResponse
    {
        $configured = config('api_scopes', []);
        $flat = [];
        $grouped = [];

        foreach ($configured as $key => $meta) {
            $item = [
                'key' => $key,
                'group' => (string) ($meta['group'] ?? 'Umum'),
                'label' => (string) ($meta['label'] ?? $key),
                'description' => (string) ($meta['description'] ?? ''),
            ];
            $flat[] = $item;
            $grouped[$item['group']][] = $item;
        }

        return response()->json([
            'status' => 'success',
            'data' => $flat,
            'grouped' => $grouped,
        ]);
    }

    /**
     * Daftar client API terdaftar beserta ringkasan status.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = max(5, min(50, (int) $request->query('per_page', 15)));
        $search = trim((string) $request->query('search', ''));
        $status = trim((string) $request->query('status', ''));

        $query = ApiClient::with('dibuatOleh:pengguna_id,nama_lengkap,nip')
            ->orderByDesc('dibuat_pada');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('nama_aplikasi', 'like', "%{$search}%")
                    ->orWhere('kode_aplikasi', 'like', "%{$search}%")
                    ->orWhere('instansi_pemilik', 'like', "%{$search}%")
                    ->orWhere('pic_nama', 'like', "%{$search}%")
                    ->orWhere('token_prefix', 'like', "%{$search}%");
            });
        }

        if (in_array($status, [ApiClient::STATUS_AKTIF, ApiClient::STATUS_NONAKTIF], true)) {
            $query->where('status', $status);
        }

        $clients = $query->paginate($perPage);

        $counts = ApiClient::query()
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as aktif", [ApiClient::STATUS_AKTIF])
            ->selectRaw("SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as nonaktif", [ApiClient::STATUS_NONAKTIF])
            ->first();

        return response()->json([
            'status' => 'success',
            'data' => $clients,
            'summary' => [
                'total' => (int) ($counts->total ?? 0),
                'aktif' => (int) ($counts->aktif ?? 0),
                'nonaktif' => (int) ($counts->nonaktif ?? 0),
            ],
        ]);
    }

    /**
     * Daftarkan aplikasi client baru dan terbitkan 1 Bearer token (ditampilkan sekali).
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateClientPayload($request);
        $tokenPair = ApiClient::generateTokenPair();

        $client = ApiClient::create([
            'nama_aplikasi' => $validated['nama_aplikasi'],
            'kode_aplikasi' => $validated['kode_aplikasi'],
            'instansi_pemilik' => $validated['instansi_pemilik'] ?? null,
            'pic_nama' => $validated['pic_nama'] ?? null,
            'pic_kontak' => $validated['pic_kontak'] ?? null,
            'deskripsi' => $validated['deskripsi'] ?? null,
            'token_hash' => $tokenPair['hash'],
            'token_prefix' => $tokenPair['prefix'],
            'scopes' => array_values($validated['scopes']),
            'status' => $validated['status'] ?? ApiClient::STATUS_AKTIF,
            'dibuat_oleh_pengguna_id' => $request->user()?->pengguna_id,
        ]);

        $client->load('dibuatOleh:pengguna_id,nama_lengkap,nip');

        LogAktivitasService::log([
            'user' => $request->user(),
            'module' => 'API_CLIENT',
            'action' => 'CREATE',
            'status' => 'sukses',
            'severity' => 'info',
            'description' => "Root mendaftarkan API client {$client->nama_aplikasi} ({$client->kode_aplikasi}) dengan prefix {$client->token_prefix}.",
            'subject_type' => ApiClient::class,
            'subject_id' => $client->client_id,
            'new_data' => $client->toArray(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Aplikasi client dan API token berhasil dibuat. Simpan token sekarang karena hanya ditampilkan sekali.',
            'data' => $client,
            'plain_token' => $tokenPair['plain'],
        ], 201);
    }

    /**
     * Detail aplikasi client beserta metadata pembuat.
     */
    public function show(int $id): JsonResponse
    {
        $client = ApiClient::with('dibuatOleh:pengguna_id,nama_lengkap,nip')
            ->where('client_id', $id)
            ->first();

        if (!$client) {
            return response()->json([
                'status' => 'error',
                'message' => 'Data aplikasi client tidak ditemukan.',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $client,
        ]);
    }

    /**
     * Perbarui metadata dan daftar scope client tanpa mengubah token.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $client = ApiClient::where('client_id', $id)->first();

        if (!$client) {
            return response()->json([
                'status' => 'error',
                'message' => 'Data aplikasi client tidak ditemukan.',
            ], 404);
        }

        $validated = $this->validateClientPayload($request, $client->client_id);
        $oldData = $client->toArray();

        $client->fill([
            'nama_aplikasi' => $validated['nama_aplikasi'],
            'kode_aplikasi' => $validated['kode_aplikasi'],
            'instansi_pemilik' => $validated['instansi_pemilik'] ?? null,
            'pic_nama' => $validated['pic_nama'] ?? null,
            'pic_kontak' => $validated['pic_kontak'] ?? null,
            'deskripsi' => $validated['deskripsi'] ?? null,
            'scopes' => array_values($validated['scopes']),
        ]);

        if (array_key_exists('status', $validated)) {
            $client->status = $validated['status'];
        }

        $client->save();
        $client->load('dibuatOleh:pengguna_id,nama_lengkap,nip');

        LogAktivitasService::log([
            'user' => $request->user(),
            'module' => 'API_CLIENT',
            'action' => 'UPDATE',
            'status' => 'sukses',
            'severity' => 'info',
            'description' => "Root memperbarui konfigurasi API client {$client->nama_aplikasi} ({$client->kode_aplikasi}).",
            'subject_type' => ApiClient::class,
            'subject_id' => $client->client_id,
            'old_data' => $oldData,
            'new_data' => $client->toArray(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Data aplikasi client berhasil diperbarui.',
            'data' => $client,
        ]);
    }

    /**
     * Ubah status client aktif <-> nonaktif secara cepat.
     */
    public function toggleStatus(Request $request, int $id): JsonResponse
    {
        $client = ApiClient::where('client_id', $id)->first();

        if (!$client) {
            return response()->json([
                'status' => 'error',
                'message' => 'Data aplikasi client tidak ditemukan.',
            ], 404);
        }

        $oldStatus = $client->status;
        $client->status = $client->isActive()
            ? ApiClient::STATUS_NONAKTIF
            : ApiClient::STATUS_AKTIF;
        $client->save();
        $client->load('dibuatOleh:pengguna_id,nama_lengkap,nip');

        $labelStatus = $client->isActive() ? 'diaktifkan' : 'dinonaktifkan';

        LogAktivitasService::log([
            'user' => $request->user(),
            'module' => 'API_CLIENT',
            'action' => 'TOGGLE_STATUS',
            'status' => 'sukses',
            'severity' => 'warning',
            'description' => "Root mengubah status API client {$client->nama_aplikasi} ({$client->kode_aplikasi}) dari {$oldStatus} menjadi {$client->status}.",
            'subject_type' => ApiClient::class,
            'subject_id' => $client->client_id,
            'old_data' => ['status' => $oldStatus],
            'new_data' => ['status' => $client->status],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => "Akses client {$client->nama_aplikasi} berhasil {$labelStatus}.",
            'data' => $client,
        ]);
    }

    /**
     * Terbitkan ulang token client dan nonaktifkan token lama seketika.
     */
    public function regenerateToken(Request $request, int $id): JsonResponse
    {
        $client = ApiClient::where('client_id', $id)->first();

        if (!$client) {
            return response()->json([
                'status' => 'error',
                'message' => 'Data aplikasi client tidak ditemukan.',
            ], 404);
        }

        $oldPrefix = $client->token_prefix;
        $tokenPair = ApiClient::generateTokenPair();

        $client->token_hash = $tokenPair['hash'];
        $client->token_prefix = $tokenPair['prefix'];
        $client->save();
        $client->load('dibuatOleh:pengguna_id,nama_lengkap,nip');

        LogAktivitasService::log([
            'user' => $request->user(),
            'module' => 'API_CLIENT',
            'action' => 'REGENERATE_TOKEN',
            'status' => 'sukses',
            'severity' => 'warning',
            'description' => "Root menerbitkan ulang token API client {$client->nama_aplikasi} ({$client->kode_aplikasi}). Prefix lama {$oldPrefix} diganti menjadi {$client->token_prefix}.",
            'subject_type' => ApiClient::class,
            'subject_id' => $client->client_id,
            'old_data' => ['token_prefix' => $oldPrefix],
            'new_data' => ['token_prefix' => $client->token_prefix],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Token API baru berhasil diterbitkan. Token sebelumnya sudah tidak berlaku.',
            'data' => $client,
            'plain_token' => $tokenPair['plain'],
        ]);
    }

    /**
     * Soft-delete aplikasi client dari daftar aktif.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $client = ApiClient::where('client_id', $id)->first();

        if (!$client) {
            return response()->json([
                'status' => 'error',
                'message' => 'Data aplikasi client tidak ditemukan.',
            ], 404);
        }

        $snapshot = $client->toArray();
        $namaAplikasi = $client->nama_aplikasi;
        $kodeAplikasi = $client->kode_aplikasi;

        $client->delete();

        LogAktivitasService::log([
            'user' => $request->user(),
            'module' => 'API_CLIENT',
            'action' => 'DELETE',
            'status' => 'sukses',
            'severity' => 'danger',
            'description' => "Root menghapus API client {$namaAplikasi} ({$kodeAplikasi}).",
            'subject_type' => ApiClient::class,
            'subject_id' => $id,
            'old_data' => $snapshot,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => "Aplikasi client {$namaAplikasi} berhasil dihapus.",
        ]);
    }

    /**
     * Validasi payload create/update dengan normalisasi kode_aplikasi ke lowercase.
     *
     * @return array<string, mixed>
     */
    private function validateClientPayload(Request $request, ?int $ignoreClientId = null): array
    {
        $input = $request->all();
        if (isset($input['kode_aplikasi']) && is_string($input['kode_aplikasi'])) {
            $input['kode_aplikasi'] = strtolower(trim($input['kode_aplikasi']));
        }
        if (isset($input['nama_aplikasi']) && is_string($input['nama_aplikasi'])) {
            $input['nama_aplikasi'] = trim($input['nama_aplikasi']);
        }

        $uniqueKodeRule = Rule::unique('tb_api_clients', 'kode_aplikasi');
        if ($ignoreClientId !== null) {
            $uniqueKodeRule->ignore($ignoreClientId, 'client_id');
        }

        $availableScopes = ApiClient::availableScopes();

        return Validator::make(
            $input,
            [
                'nama_aplikasi' => ['required', 'string', 'max:150'],
                'kode_aplikasi' => ['required', 'string', 'max:60', 'alpha_dash:ascii', $uniqueKodeRule],
                'instansi_pemilik' => ['nullable', 'string', 'max:150'],
                'pic_nama' => ['nullable', 'string', 'max:120'],
                'pic_kontak' => ['nullable', 'string', 'max:100'],
                'deskripsi' => ['nullable', 'string', 'max:1000'],
                'scopes' => ['required', 'array', 'min:1'],
                'scopes.*' => ['required', 'string', 'distinct', Rule::in($availableScopes)],
                'status' => ['sometimes', Rule::in([ApiClient::STATUS_AKTIF, ApiClient::STATUS_NONAKTIF])],
            ],
            [
                'nama_aplikasi.required' => 'Nama aplikasi wajib diisi.',
                'kode_aplikasi.required' => 'Kode aplikasi wajib diisi.',
                'kode_aplikasi.alpha_dash' => 'Kode aplikasi hanya boleh berisi huruf, angka, tanda hubung (-), atau garis bawah (_).',
                'kode_aplikasi.unique' => 'Kode aplikasi sudah terdaftar. Gunakan kode lain yang unik.',
                'scopes.required' => 'Pilih minimal satu scope akses API.',
                'scopes.min' => 'Pilih minimal satu scope akses API.',
                'scopes.*.in' => 'Terdapat scope yang tidak terdaftar di sistem.',
            ]
        )->validate();
    }
}
