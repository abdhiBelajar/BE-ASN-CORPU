<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use App\Models\Komunitas;
use App\Models\MasterNamaKomunitas;
use App\Models\Pengguna;
use App\Models\PegawaiSimpeg;
use App\Services\SimpegApiService;

class KomunitasRegistrationController extends Controller
{
    /**
     * Memvalidasi apakah pegawai dengan NIP terdaftar di database kepegawaian
     * dan memastikan nama yang diinput sesuai dengan data resmi.
     */
    protected function validateAndResolvePegawai(string $nip, string $namaInput, string $roleLabel, string $fieldNip, string $fieldNama): array
    {
        $pegawai = null;

        // 1. Cek di tabel pengguna
        $user = Pengguna::where('nip', $nip)->first();
        if ($user) {
            $pegawai = [
                'nip' => $user->nip,
                'nama_lengkap' => $user->nama_lengkap,
                'jabatan' => $user->jabatan,
                'rumpun_jabatan' => $user->rumpun_jabatan,
                'unit_kerja' => $user->unit_kerja,
            ];
        }

        // 2. Cek di tabel pegawai_simpegs jika belum ditemukan
        if (!$pegawai) {
            $simpeg = PegawaiSimpeg::where('nip', $nip)->first();
            if ($simpeg) {
                $pegawai = [
                    'nip' => $simpeg->nip,
                    'nama_lengkap' => $simpeg->nama_lengkap,
                    'jabatan' => $simpeg->jabatan,
                    'rumpun_jabatan' => $simpeg->rumpun_jabatan,
                    'unit_kerja' => $simpeg->unit_kerja,
                ];
            }
        }

        // 3. Cek via SimpegApiService jika belum ditemukan
        if (!$pegawai) {
            try {
                $service = app(SimpegApiService::class);
                $apiData = $service->getPegawaiByNip($nip);
                if ($apiData) {
                    $pegawai = [
                        'nip' => $nip,
                        'nama_lengkap' => $apiData['nama_lengkap'],
                        'jabatan' => $apiData['jabatan'] ?? null,
                        'rumpun_jabatan' => $apiData['rumpun_jabatan'] ?? 'JF',
                        'unit_kerja' => $apiData['unit_kerja'] ?? null,
                    ];
                }
            } catch (\Throwable $e) {}
        }

        // Jika data pengurus tidak ditemukan sama sekali di database
        if (!$pegawai || empty($pegawai['nama_lengkap'])) {
            throw ValidationException::withMessages([
                $fieldNip => ["Data {$roleLabel} dengan NIP {$nip} tidak terdaftar di database pegawai."],
            ]);
        }

        // Periksa kesesuaian nama (normalisasi spasi, gelar, dan case-insensitive)
        $cleanInput = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $namaInput));
        $cleanDb = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $pegawai['nama_lengkap']));

        $isMatch = ($cleanInput === $cleanDb)
            || (strlen($cleanInput) >= 4 && str_contains($cleanDb, $cleanInput))
            || (strlen($cleanDb) >= 4 && str_contains($cleanInput, $cleanDb));

        if (!$isMatch) {
            throw ValidationException::withMessages([
                $fieldNama => ["Nama {$roleLabel} ('{$namaInput}') tidak sesuai dengan data di database pegawai ('{$pegawai['nama_lengkap']}')."],
            ]);
        }

        return $pegawai;
    }

    /**
     * Mengambil daftar nama komunitas master yang tersedia (belum diajukan / tidak sedang aktif).
     * Jika ada pengajuan berstatus 'ditolak' atau dihapus, namanya otomatis tersedia kembali di sini.
     */
    public function getAvailableNames()
    {
        // Ambil nama-nama komunitas yang sedang berstatus 'menunggu_persetujuan' atau 'aktif'
        $takenNames = Komunitas::whereIn('status', ['menunggu_persetujuan', 'aktif'])
            ->whereNull('deleted_at')
            ->pluck('nama_komunitas')
            ->map(fn($n) => trim($n))
            ->toArray();

        // Ambil master nama komunitas yang aktif dan belum terpakai
        $available = MasterNamaKomunitas::where('is_active', true)
            ->whereNotIn('nama_komunitas', $takenNames)
            ->orderBy('nama_komunitas', 'asc')
            ->get(['id', 'nama_komunitas', 'rumpun_jabatan']);

        return response()->json([
            'success' => true,
            'total_available' => $available->count(),
            'data' => $available
        ]);
    }

    /**
     * Mengambil daftar komunitas yang diajukan (tabel ajukan komunitas di Landing Page).
     */
    public function getSubmissions(Request $request)
    {
        $query = Komunitas::query()
            ->select([
                'komunitas_id',
                'nama_komunitas',
                'nama_ketua',
                'nip_ketua',
                'nama_admin',
                'nip_admin',
                'rumpun_jabatan',
                'jumlah_anggota',
                'deskripsi',
                'thumbnail',
                'status',
                'dibuat_pada',
                'disetujui_pada'
            ])
            ->whereIn('status', ['menunggu_persetujuan', 'aktif', 'ditolak'])
            ->orderByDesc('dibuat_pada');

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('nama_komunitas', 'like', "%{$search}%")
                  ->orWhere('nama_ketua', 'like', "%{$search}%")
                  ->orWhere('nama_admin', 'like', "%{$search}%")
                  ->orWhere('nip_ketua', 'like', "%{$search}%")
                  ->orWhere('nip_admin', 'like', "%{$search}%");
            });
        }

        if ($request->filled('rumpun') && $request->rumpun !== 'all') {
            $query->where('rumpun_jabatan', $request->rumpun);
        }

        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('status', $request->status);
        }

        $perPage = (int) $request->input('per_page', 10);
        $data = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $data
        ]);
    }

    /**
     * Mendaftarkan komunitas baru dari Form Register Komunitas (Landing Page)
     */
    public function register(Request $request)
    {
        $request->validate([
            'nama_komunitas' => 'required|string|max:100',
            'nama_ketua'     => 'required|string|max:100',
            'nip_ketua'      => 'required|string|regex:/^[0-9]{18}$/',
            'nama_admin'     => 'required|string|max:100',
            'nip_admin'      => 'required|string|regex:/^[0-9]{18}$/',
            'rumpun_jabatan' => 'required|in:JPT,JA,JF,JP,Pelaksana,UMUM',
            'jumlah_anggota' => 'required|integer|min:1',
            'deskripsi'      => 'nullable|string|max:500',
            'thumbnail'      => 'required|image|mimes:jpeg,png,jpg,webp|max:2048',
        ], [
            'nama_komunitas.required' => 'Nama komunitas wajib dipilih.',
            'nama_ketua.required'     => 'Nama ketua komunitas wajib diisi.',
            'nip_ketua.required'      => 'NIP ketua komunitas wajib diisi.',
            'nip_ketua.regex'         => 'NIP ketua harus berjumlah 18 digit angka.',
            'nama_admin.required'     => 'Nama admin komunitas wajib diisi.',
            'nip_admin.required'      => 'NIP admin komunitas wajib diisi.',
            'nip_admin.regex'         => 'NIP admin harus berjumlah 18 digit angka.',
            'rumpun_jabatan.required' => 'Rumpun jabatan komunitas wajib dipilih.',
            'jumlah_anggota.required' => 'Jumlah anggota wajib diisi.',
            'jumlah_anggota.min'      => 'Jumlah anggota minimal 1 orang.',
            'thumbnail.required'      => 'Foto thumbnail wajib diunggah.',
            'thumbnail.image'         => 'File thumbnail harus berupa gambar.',
            'thumbnail.max'           => 'Ukuran file thumbnail maksimal 2MB.',
        ]);

        // Validasi ketat pengurus: Ketua dan Admin wajib terdaftar di database dan namanya sesuai
        $validKetua = $this->validateAndResolvePegawai(
            $request->nip_ketua,
            $request->nama_ketua,
            'Ketua Komunitas',
            'nip_ketua',
            'nama_ketua'
        );

        $validAdmin = $this->validateAndResolvePegawai(
            $request->nip_admin,
            $request->nama_admin,
            'Admin Komunitas',
            'nip_admin',
            'nama_admin'
        );

        // Pencegahan duplikasi: Cek apakah nama ini sedang menunggu ACC atau sudah aktif
        $conflict = Komunitas::where('nama_komunitas', trim($request->nama_komunitas))
            ->whereIn('status', ['menunggu_persetujuan', 'aktif'])
            ->whereNull('deleted_at')
            ->first();

        if ($conflict) {
            $statusLabel = $conflict->status === 'menunggu_persetujuan' 
                ? 'sedang dalam proses verifikasi (menunggu persetujuan Admin BKPSDM)' 
                : 'sudah resmi aktif';
            return response()->json([
                'message' => "Komunitas dengan nama '{$request->nama_komunitas}' {$statusLabel}. Silakan pilih nama komunitas lain."
            ], 422);
        }

        $rumpunJabatan = $request->rumpun_jabatan === 'Pelaksana' ? 'JP' : $request->rumpun_jabatan;

        $thumbnailPath = null;
        if ($request->hasFile('thumbnail')) {
            $thumbnailPath = \App\Services\ImageService::storeAndConvertToWebp(
                $request->file('thumbnail'),
                'thumbnails/komunitas'
            );
        }

        $userId = $request->user('sanctum')?->pengguna_id;

        $komunitas = Komunitas::create([
            'nama_komunitas'          => trim($request->nama_komunitas),
            'nama_ketua'              => $validKetua['nama_lengkap'],
            'nip_ketua'               => $validKetua['nip'],
            'nama_admin'              => $validAdmin['nama_lengkap'],
            'nip_admin'               => $validAdmin['nip'],
            'rumpun_jabatan'          => $rumpunJabatan,
            'jumlah_anggota'          => (int) $request->jumlah_anggota,
            'deskripsi'               => $request->deskripsi,
            'thumbnail'               => $thumbnailPath,
            'dibuat_oleh_pengguna_id' => $userId,
            'status'                  => 'menunggu_persetujuan',
        ]);

        if (class_exists(\App\Services\LogAktivitasService::class)) {
            \App\Services\LogAktivitasService::log([
                'module'       => 'MANAJEMEN_KOMUNITAS',
                'action'       => 'REGISTER',
                'severity'     => 'info',
                'description'  => "Pendaftaran komunitas baru diajukan: {$komunitas->nama_komunitas} oleh NIP Admin {$komunitas->nip_admin}",
                'subject_type' => Komunitas::class,
                'subject_id'   => $komunitas->komunitas_id,
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Pendaftaran komunitas berhasil diajukan dan sedang menunggu verifikasi serta persetujuan dari Admin BKPSDM.',
            'data'    => $komunitas
        ], 201);
    }
}
