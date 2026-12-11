<?php

namespace App\Http\Controllers\Api\AdminBkpsdm;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PenggunaController extends Controller
{
    /**
     * Terapkan filter peran yang konsisten dengan Pengguna::getRolesListAttribute()
     * agar tidak memunculkan baris dengan kolom legacy `pengguna.peran` yang usang.
     */
    private function applyRoleFilter($query, array $roles): void
    {
        $query->where(function ($q) use ($roles) {
            $q->whereHas('daftarPeran', function ($subQ) use ($roles) {
                $subQ->whereIn('peran', $roles);
            })->orWhere(function ($legacyQ) use ($roles) {
                $legacyQ->whereDoesntHave('daftarPeran')
                    ->where(function ($fallbackQ) use ($roles) {
                        $fallbackQ->whereIn('peran', $roles);
                        if (in_array('peserta', $roles, true)) {
                            $fallbackQ->orWhereNull('peran')->orWhere('peran', '');
                        }
                    });
            });
        });
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $query = \App\Models\Pengguna::with(['daftarPeran', 'adminKomunitas']);

        $allowedRoles = ['root', 'admin_bkpsdm', 'admin_komunitas', 'peserta'];
        $rawPeran = $request->input('peran');
        $parsedRoles = [];
        if (is_array($rawPeran)) {
            $parsedRoles = $rawPeran;
        } elseif (is_string($rawPeran) && trim($rawPeran) !== '') {
            $parsedRoles = explode(',', $rawPeran);
        }
        $parsedRoles = array_values(array_unique(array_filter(
            array_map(fn ($r) => is_string($r) ? trim($r) : '', $parsedRoles),
            fn ($r) => $r !== ''
        )));

        if (!empty($parsedRoles)) {
            $invalidRoles = array_diff($parsedRoles, $allowedRoles);
            if (!empty($invalidRoles)) {
                return response()->json([
                    'message' => 'Parameter peran tidak valid.',
                    'errors' => [
                        'peran' => ['Peran harus berupa salah satu dari: ' . implode(', ', $allowedRoles)],
                    ],
                ], 422);
            }

            $this->applyRoleFilter($query, $parsedRoles);
        }

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function($q) use ($search) {
                $q->where('nama_lengkap', 'like', '%' . $search . '%')
                  ->orWhere('nip', 'like', '%' . $search . '%')
                  ->orWhere('email', 'like', '%' . $search . '%')
                  ->orWhere('jabatan', 'like', '%' . $search . '%')
                  ->orWhere('rumpun_jabatan', 'like', '%' . $search . '%')
                  ->orWhere('unit_kerja', 'like', '%' . $search . '%');
            });
        }

        if ($request->boolean('belum_aktivasi')) {
            $query->whereNull('kata_sandi_diatur_pada');
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        // Batasi selalu dengan paginasi (default 20 data per page)
        $page = max((int) $request->input('page', 1), 1);
        $perPage = min(max((int) $request->input('per_page', 20), 5), 100);
        $pengguna = $query->latest('dibuat_pada')->paginate($perPage, ['*'], 'page', $page);

        $transformUser = function($u) {
            $data = $u->toArray();
            $data['roles'] = $u->roles_list;
            $peranKomunitasId = $u->relationLoaded('daftarPeran')
                ? $u->daftarPeran->where('peran', 'admin_komunitas')->first()?->komunitas_id
                : null;
            $data['komunitas_id'] = $u->adminKomunitas?->komunitas_id ?? $peranKomunitasId;
            return $data;
        };

        // Ringkasan statistik untuk widget di frontend
        $adminKomunitasStatsQuery = \App\Models\Pengguna::query();
        $this->applyRoleFilter($adminKomunitasStatsQuery, ['admin_komunitas']);

        $stats = [
            'total' => \App\Models\Pengguna::count(),
            'aktif' => \App\Models\Pengguna::where('status', 'aktif')->count(),
            'admin_komunitas' => $adminKomunitasStatsQuery->count(),
            'belum_aktivasi' => \App\Models\Pengguna::whereNull('kata_sandi_diatur_pada')->count(),
        ];

        return response()->json([
            'message' => 'Daftar Pengguna',
            'data' => array_map($transformUser, $pengguna->items()),
            'meta' => [
                'current_page' => $pengguna->currentPage(),
                'last_page' => $pengguna->lastPage(),
                'per_page' => $pengguna->perPage(),
                'total' => $pengguna->total(),
                'from' => $pengguna->firstItem() ?? 0,
                'to' => $pengguna->lastItem() ?? 0,
            ],
            'stats' => $stats
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $request->validate([
            'nip' => 'required|string|unique:pengguna,nip',
            'nama_lengkap' => 'required|string|max:200',
            'email' => 'required|email:rfc|unique:pengguna,email',
            'roles' => 'nullable|array|min:1',
            'roles.*' => 'in:admin_bkpsdm,admin_komunitas,peserta',
            'peran' => 'nullable|in:admin_bkpsdm,admin_komunitas,peserta',
            'jabatan' => 'nullable|string',
            'rumpun_jabatan' => 'nullable|in:JPT,JA,JF,JP,Pelaksana',
            'unit_kerja' => 'nullable|string|max:200',
            'komunitas_id' => 'nullable|exists:komunitas,komunitas_id'
        ]);

        if (in_array('root', (array) $request->roles, true) || $request->peran === 'root') {
            return response()->json([
                'status'  => 'error',
                'message' => 'Akses ditolak: Admin BKPSDM tidak memiliki wewenang untuk membuat akun dengan peran Admin Sistem (Root).',
            ], 403);
        }

        if (strtolower(trim((string) $request->nip)) === 'root') {
            return response()->json([
                'status'  => 'error',
                'message' => 'NIP "root" khusus dialokasikan untuk Admin Sistem dan tidak dapat didaftarkan kembali.',
            ], 422);
        }

        return \Illuminate\Support\Facades\DB::transaction(function() use ($request) {
            $simpeg = \App\Models\PegawaiSimpeg::where('nip', $request->nip)->first();
            $rawNama = $request->nama_lengkap ?: ($simpeg?->nama_lengkap ?? '');
            $namaLengkap = \App\Services\SimpegGetNipService::stripNamaGelar($rawNama) ?? trim((string) $rawNama);
            $jabatan = $request->jabatan ?: ($simpeg?->jabatan ?? null);
            $rumpun = $request->rumpun_jabatan ?: ($simpeg?->rumpun_jabatan ?? 'JP');
            if ($rumpun === 'Pelaksana') {
                $rumpun = 'JP';
            }
            $unitKerja = $request->unit_kerja ?: ($simpeg?->unit_kerja ?? null);

            $roles = $request->roles;
            if (!$roles && $request->peran) {
                $roles = [$request->peran];
            }
            if (!$roles) {
                $roles = ['peserta'];
            }

            $primaryRole = $roles[0] ?? 'peserta';

            $pengguna = new \App\Models\Pengguna([
                'nip' => $request->nip,
                'nama_lengkap' => $namaLengkap,
                'email' => $request->email,
                'peran' => $primaryRole,
                'jabatan' => $jabatan,
                'rumpun_jabatan' => $rumpun,
                'unit_kerja' => $unitKerja,
                'status' => 'aktif'
            ]);
            $pengguna->acakKataSandi()->save();

            // Sinkronkan peran ke tabel pengguna_peran
            foreach ($roles as $role) {
                \App\Models\PenggunaPeran::create([
                    'pengguna_id' => $pengguna->pengguna_id,
                    'peran' => $role,
                    'komunitas_id' => ($role === 'admin_komunitas') ? $request->komunitas_id : null,
                ]);
            }

            if (in_array('admin_komunitas', $roles, true) && $request->has('komunitas_id') && $request->komunitas_id) {
                \App\Models\AdminKomunitas::create([
                    'pengguna_id' => $pengguna->pengguna_id,
                    'komunitas_id' => $request->komunitas_id
                ]);
            }

            $userData = $pengguna->toArray();
            $userData['roles'] = $pengguna->roles_list;
            $userData['komunitas_id'] = $request->komunitas_id;

            \App\Services\LogAktivitasService::log([
                'module'       => 'MANAJEMEN_PENGGUNA',
                'action'       => 'CREATE',
                'severity'     => 'info',
                'description'  => "Admin BKPSDM menambahkan pengguna baru NIP: {$pengguna->nip} ({$pengguna->nama_lengkap})",
                'subject_type' => \App\Models\Pengguna::class,
                'subject_id'   => $pengguna->pengguna_id,
                'new_data'     => $userData,
            ]);

            return response()->json([
                'message' => 'Pengguna berhasil ditambahkan. Minta pengguna memakai "Lupa Kata Sandi" untuk membuat kata sandi.',
                'data' => $userData
            ], 201);
        });
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $pengguna = \App\Models\Pengguna::with('daftarPeran')->findOrFail($id);
        $userData = $pengguna->toArray();
        $userData['roles'] = $pengguna->roles_list;
        $ak = \App\Models\AdminKomunitas::where('pengguna_id', $pengguna->pengguna_id)->first();
        $peranKomunitasId = $pengguna->daftarPeran->where('peran', 'admin_komunitas')->first()?->komunitas_id;
        $userData['komunitas_id'] = $ak?->komunitas_id ?? $peranKomunitasId;

        return response()->json([
            'message' => 'Detail Pengguna',
            'data' => $userData
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $request->validate([
            'nama_lengkap' => 'nullable|string|max:200',
            'unit_kerja' => 'nullable|string|max:200',
            'email' => ['nullable', 'email:rfc', Rule::unique('pengguna', 'email')->ignore($id, 'pengguna_id')],
            'roles' => 'nullable|array|min:1',
            'roles.*' => 'in:admin_bkpsdm,admin_komunitas,peserta',
            'peran' => 'nullable|in:admin_bkpsdm,admin_komunitas,peserta',
            'jabatan' => 'nullable|string|max:150',
            'rumpun_jabatan' => 'nullable|in:JPT,JA,JF,JP,Pelaksana',
            'status' => 'nullable|in:aktif,nonaktif',
            'komunitas_id' => 'nullable|exists:komunitas,komunitas_id'
        ]);

        $pengguna = \App\Models\Pengguna::findOrFail($id);

        if (strtolower((string) $pengguna->nip) === 'root' || $pengguna->peran === 'root') {
            return response()->json([
                'message' => 'Akun Admin Sistem (Root) dilindungi dan tidak dapat diubah oleh Admin BKPSDM.'
            ], 403);
        }

        $requestedRoles = (array) ($request->roles ?? ($request->peran ? [$request->peran] : []));
        if (in_array('root', $requestedRoles, true) || $request->peran === 'root') {
            return response()->json([
                'message' => 'Peran Admin Sistem (Root) dilindungi dan tidak dapat diberikan melalui Manajemen Pengguna.'
            ], 403);
        }
        
        \Illuminate\Support\Facades\DB::transaction(function() use ($request, $pengguna) {
            $roles = $request->roles;
            if (!$roles && $request->has('peran') && $request->peran) {
                $roles = [$request->peran];
            }

            if ($roles) {
                $effectiveKomunitasId = $request->has('komunitas_id')
                    ? $request->komunitas_id
                    : (\App\Models\AdminKomunitas::where('pengguna_id', $pengguna->pengguna_id)->value('komunitas_id')
                        ?? \App\Models\PenggunaPeran::where('pengguna_id', $pengguna->pengguna_id)->where('peran', 'admin_komunitas')->value('komunitas_id'));

                // Perbarui tabel pivot pengguna_peran
                \App\Models\PenggunaPeran::where('pengguna_id', $pengguna->pengguna_id)->delete();
                foreach ($roles as $role) {
                    \App\Models\PenggunaPeran::create([
                        'pengguna_id' => $pengguna->pengguna_id,
                        'peran' => $role,
                        'komunitas_id' => ($role === 'admin_komunitas') ? $effectiveKomunitasId : null,
                    ]);
                }

                $pengguna->peran = $roles[0];

                if (in_array('admin_komunitas', $roles, true)) {
                    if ($request->has('komunitas_id')) {
                        \App\Models\AdminKomunitas::where('pengguna_id', $pengguna->pengguna_id)->delete();
                        if ($request->komunitas_id) {
                            \App\Models\AdminKomunitas::create([
                                'pengguna_id' => $pengguna->pengguna_id,
                                'komunitas_id' => $request->komunitas_id
                            ]);
                        }
                    }
                } else {
                    \App\Models\AdminKomunitas::where('pengguna_id', $pengguna->pengguna_id)->delete();
                }
            } elseif ($request->has('komunitas_id') && $pengguna->adalahAdminKomunitas()) {
                \App\Models\AdminKomunitas::where('pengguna_id', $pengguna->pengguna_id)->delete();
                if ($request->komunitas_id) {
                    \App\Models\AdminKomunitas::create([
                        'pengguna_id' => $pengguna->pengguna_id,
                        'komunitas_id' => $request->komunitas_id
                    ]);
                }
                \App\Models\PenggunaPeran::where('pengguna_id', $pengguna->pengguna_id)
                    ->where('peran', 'admin_komunitas')
                    ->update(['komunitas_id' => $request->komunitas_id]);
            }

            if ($request->filled('nama_lengkap')) {
                $pengguna->nama_lengkap = \App\Services\SimpegGetNipService::stripNamaGelar((string) $request->nama_lengkap)
                    ?? trim((string) $request->nama_lengkap);
            }

            if ($request->exists('unit_kerja')) {
                $pengguna->unit_kerja = $request->filled('unit_kerja') ? trim($request->unit_kerja) : null;
            }

            if ($request->has('email')) {
                $pengguna->email = $request->email;
            }

            if ($request->exists('jabatan')) {
                $pengguna->jabatan = $request->filled('jabatan') ? trim($request->jabatan) : null;
            }

            if ($request->has('rumpun_jabatan')) {
                $rumpun = $request->rumpun_jabatan === 'Pelaksana' ? 'JP' : $request->rumpun_jabatan;
                $pengguna->rumpun_jabatan = $rumpun;
            }
            
            if ($request->has('status')) {
                $statusLama = $pengguna->status;
                $pengguna->status = $request->status;
                if ($request->status === 'nonaktif' && $statusLama !== 'nonaktif') {
                    $pengguna->tokens()->delete();
                }
            }
            
            $dataLama = $pengguna->only(['nama_lengkap', 'unit_kerja', 'email', 'status', 'peran', 'rumpun_jabatan', 'jabatan']);
            $pengguna->save();
        });

        // Pemulihan: jika email diubah atau status diaktifkan kembali secara manual oleh Admin BKPSDM
        if ($request->has('email') || ($request->has('status') && $request->status === 'aktif')) {
            $nipKey = strtolower($pengguna->nip);
            \Illuminate\Support\Facades\Cache::forget('forgot_password_attempts:' . $nipKey);
            \Illuminate\Support\Facades\RateLimiter::clear('forgot_password_cooldown:' . $nipKey);
            \Illuminate\Support\Facades\RateLimiter::clear('email_verify_lockout:' . $nipKey);
            \Illuminate\Support\Facades\RateLimiter::clear('otp_verify_lockout:' . $nipKey);
            \Illuminate\Support\Facades\RateLimiter::clear('login_failed_account:' . $nipKey);

            $blockedSessions = \Illuminate\Support\Facades\Cache::get('nip_blocked_sessions:' . $nipKey, []);
            foreach ($blockedSessions as $devId) {
                \Illuminate\Support\Facades\Cache::forget('forgot_password_session_blocked:' . $devId);
                \Illuminate\Support\Facades\Cache::forget('forgot_password_session_attempts:' . $devId);
                \Illuminate\Support\Facades\RateLimiter::clear('forgot_password_session_cooldown:' . $devId);
                \Illuminate\Support\Facades\RateLimiter::clear('login_blocked_device:' . $devId);
            }
            \Illuminate\Support\Facades\Cache::forget('nip_blocked_sessions:' . $nipKey);
        }

        $freshPengguna = $pengguna->fresh('daftarPeran');
        $userData = $freshPengguna->toArray();
        $userData['roles'] = $freshPengguna->roles_list;
        $ak = \App\Models\AdminKomunitas::where('pengguna_id', $pengguna->pengguna_id)->first();
        $peranKomunitasId = $freshPengguna->daftarPeran->where('peran', 'admin_komunitas')->first()?->komunitas_id;
        $userData['komunitas_id'] = $ak?->komunitas_id ?? $peranKomunitasId;

        \App\Services\LogAktivitasService::log([
            'module'       => 'MANAJEMEN_PENGGUNA',
            'action'       => 'UPDATE',
            'severity'     => 'info',
            'description'  => "Admin BKPSDM memperbarui data pengguna NIP: {$pengguna->nip} ({$pengguna->nama_lengkap})",
            'subject_type' => \App\Models\Pengguna::class,
            'subject_id'   => $pengguna->pengguna_id,
            'old_data'     => $dataLama ?? null,
            'new_data'     => $userData,
        ]);

        return response()->json([
            'message' => 'Data pengguna berhasil diubah',
            'data' => $userData
        ]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, string $id)
    {
        return response()->json([
            'status' => 'error',
            'message' => 'Fitur penghapusan akun dinonaktifkan demi integritas data kepegawaian dan riwayat pelatihan. Untuk membatasi akses pengguna, silakan ubah status akun menjadi nonaktif.',
        ], 403);
    }

    public function resetPassword(string $id)
    {
        $pengguna = \App\Models\Pengguna::findOrFail($id);

        if (strtolower((string) $pengguna->nip) === 'root' || $pengguna->peran === 'root') {
            return response()->json([
                'message' => 'Kata sandi akun Admin Sistem (Root) dilindungi dan tidak dapat di-reset oleh Admin BKPSDM.'
            ], 403);
        }

        $pengguna->acakKataSandi()->save();
        $pengguna->tokens()->delete();

        $nipKey = strtolower($pengguna->nip);
        $blockedSessions = \Illuminate\Support\Facades\Cache::get('nip_blocked_sessions:' . $nipKey, []);
        foreach ($blockedSessions as $devId) {
            \Illuminate\Support\Facades\Cache::forget('forgot_password_session_blocked:' . $devId);
            \Illuminate\Support\Facades\Cache::forget('forgot_password_session_attempts:' . $devId);
            \Illuminate\Support\Facades\RateLimiter::clear('forgot_password_session_cooldown:' . $devId);
            \Illuminate\Support\Facades\RateLimiter::clear('login_blocked_device:' . $devId);
        }
        \Illuminate\Support\Facades\Cache::forget('nip_blocked_sessions:' . $nipKey);
        \Illuminate\Support\Facades\RateLimiter::clear('login_failed_account:' . $nipKey);
        \Illuminate\Support\Facades\RateLimiter::clear('email_verify_lockout:' . $nipKey);
        \Illuminate\Support\Facades\RateLimiter::clear('otp_verify_lockout:' . $nipKey);

        \App\Services\LogAktivitasService::log([
            'module'       => 'MANAJEMEN_PENGGUNA',
            'action'       => 'RESET_PASSWORD',
            'severity'     => 'warning',
            'description'  => "Admin BKPSDM mereset kata sandi akun NIP: {$pengguna->nip} ({$pengguna->nama_lengkap})",
            'subject_type' => \App\Models\Pengguna::class,
            'subject_id'   => $pengguna->pengguna_id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Kata sandi pengguna berhasil direset secara acak. Pengguna harus mengatur kata sandi baru melalui menu Lupa Kata Sandi.',
        ]);
    }
}
