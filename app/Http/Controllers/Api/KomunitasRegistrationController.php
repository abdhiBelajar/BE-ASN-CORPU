<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Komunitas;
use App\Models\MasterNamaKomunitas;

class KomunitasRegistrationController extends Controller
{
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
            $thumbnailPath = $request->file('thumbnail')->store('thumbnails/komunitas', 'public');
        }

        $userId = $request->user('sanctum')?->pengguna_id;

        $komunitas = Komunitas::create([
            'nama_komunitas'          => trim($request->nama_komunitas),
            'nama_ketua'              => $request->nama_ketua,
            'nip_ketua'               => $request->nip_ketua,
            'nama_admin'              => $request->nama_admin,
            'nip_admin'               => $request->nip_admin,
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
