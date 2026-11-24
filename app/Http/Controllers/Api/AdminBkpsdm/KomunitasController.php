<?php

namespace App\Http\Controllers\Api\AdminBkpsdm;

use App\Http\Controllers\Controller;
use App\Models\Komunitas;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class KomunitasController extends Controller
{
    /**
     * Filter query helper untuk konsistensi get data & ekspor
     */
    protected function getFilteredQuery(Request $request)
    {
        $query = Komunitas::query();

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('nama_komunitas', 'like', "%{$search}%")
                  ->orWhere('deskripsi', 'like', "%{$search}%")
                  ->orWhere('nama_ketua', 'like', "%{$search}%")
                  ->orWhere('nip_ketua', 'like', "%{$search}%")
                  ->orWhere('nama_admin', 'like', "%{$search}%")
                  ->orWhere('nip_admin', 'like', "%{$search}%");
            });
        }

        if ($request->filled('rumpun_jabatan') && $request->rumpun_jabatan !== 'all') {
            $query->where('rumpun_jabatan', $request->rumpun_jabatan);
        }

        if ($request->filled('status') && $request->status !== 'all') {
            $status = $request->status;
            if ($status === 'nonaktif') {
                $query->whereIn('status', ['nonaktif', 'ditolak']);
            } else {
                $query->where('status', $status);
            }
        }

        return $query;
    }

    /**
     * Helper ringkasan statistik total untuk cards & badge tab
     */
    protected function getCommunityStats()
    {
        return [
            'total' => Komunitas::count(),
            'menunggu_persetujuan' => Komunitas::where('status', 'menunggu_persetujuan')->count(),
            'aktif' => Komunitas::where('status', 'aktif')->count(),
            'nonaktif' => Komunitas::whereIn('status', ['nonaktif', 'ditolak'])->count(),
        ];
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $query = $this->getFilteredQuery($request);
        $stats = $this->getCommunityStats();

        // Paginasi: load 10 data per halaman secara default
        if ($request->has('page') || $request->has('per_page')) {
            $perPage = min(max((int) $request->input('per_page', 10), 1), 100);
            $page = max((int) $request->input('page', 1), 1);
            $komunitas = $query->latest('komunitas_id')->paginate($perPage, ['*'], 'page', $page);

            return response()->json([
                'message' => 'Daftar Komunitas',
                'data' => $komunitas->items(),
                'meta' => [
                    'current_page' => $komunitas->currentPage(),
                    'last_page' => $komunitas->lastPage(),
                    'per_page' => $komunitas->perPage(),
                    'total' => $komunitas->total(),
                    'from' => $komunitas->firstItem() ?? 0,
                    'to' => $komunitas->lastItem() ?? 0,
                ],
                'stats' => $stats
            ]);
        }

        // Backward compatibility jika dipanggil tanpa parameter pagination (misal dropdown)
        return response()->json([
            'message' => 'Daftar Komunitas',
            'data' => $query->latest('komunitas_id')->get(),
            'stats' => $stats
        ]);
    }

    /**
     * Ekspor data komunitas ke PDF (Landscape A4 Kop Resmi BKPSDM)
     */
    public function exportPdf(Request $request)
    {
        $komunitas = $this->getFilteredQuery($request)->latest('komunitas_id')->get();
        $stats = $this->getCommunityStats();

        $activeStatus = $request->input('status', 'all');
        $statusLabels = [
            'all' => 'Semua Status',
            'menunggu_persetujuan' => 'Menunggu ACC',
            'aktif' => 'Aktif',
            'nonaktif' => 'Nonaktif / Ditolak',
        ];
        $filterStatusLabel = $statusLabels[$activeStatus] ?? ucfirst($activeStatus);

        $data = [
            'komunitas' => $komunitas,
            'total' => $komunitas->count(),
            'filterStatus' => $filterStatusLabel,
            'searchTerm' => $request->input('search', ''),
            'tanggalCetak' => Carbon::now()->locale('id')->isoFormat('D MMMM Y, HH:mm') . ' WITA',
            'stats' => $stats
        ];

        $pdf = Pdf::loadView('pdf.laporan_komunitas', $data)
            ->setPaper('a4', 'landscape')
            ->setOption([
                'isRemoteEnabled' => true,
                'isHtml5ParserEnabled' => true,
                'dpi' => 150,
                'defaultFont' => 'Helvetica'
            ]);

        $filename = 'Laporan_Komunitas_BKPSDM_' . date('Ymd_His') . '.pdf';
        return $pdf->download($filename);
    }

    /**
     * Ekspor data komunitas ke EXCEL / CSV Spreadsheet (UTF-8 BOM, Sanitized)
     */
    public function exportExcel(Request $request)
    {
        $komunitas = $this->getFilteredQuery($request)->latest('komunitas_id')->get();
        $filename = 'Laporan_Komunitas_BKPSDM_' . date('Ymd_His') . '.csv';

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0'
        ];

        // Defense against Formula Injection (CSV injection)
        $sanitize = function ($value) {
            if ($value === null) return '';
            $str = (string) $value;
            if (preg_match('/^([=+\-@\t\r])/', $str)) {
                return "'" . $str;
            }
            return $str;
        };

        $callback = function () use ($komunitas, $sanitize) {
            $file = fopen('php://output', 'w');
            // Tulis UTF-8 BOM agar Excel dapat membuka teks & simbol secara presisi
            fputs($file, "\xEF\xBB\xBF");

            // Header kolom sesuai persis tabel di UI
            fputcsv($file, [
                'NO',
                'ID KOMUNITAS',
                'NAMA KOMUNITAS',
                'DESKRIPSI',
                'KETUA KOMUNITAS',
                'NIP KETUA',
                'ADMIN KOMUNITAS',
                'NIP ADMIN',
                'RUMPUN JABATAN',
                'JUMLAH ANGGOTA',
                'STATUS',
                'CATATAN / ALASAN PENOLAKAN',
                'TANGGAL DIBUAT'
            ]);

            $no = 1;
            foreach ($komunitas as $item) {
                $statusLabel = match ($item->status) {
                    'aktif' => 'Aktif',
                    'menunggu_persetujuan' => 'Menunggu ACC',
                    'ditolak' => 'Ditolak',
                    'nonaktif' => 'Nonaktif',
                    default => ucfirst($item->status ?? '-')
                };

                $rumpunLabel = $item->rumpun_jabatan === 'UMUM' 
                    ? 'UMUM (Semua Rumpun)' 
                    : ($item->rumpun_jabatan ?? '-');

                $tanggalDibuat = $item->dibuat_pada 
                    ? Carbon::parse($item->dibuat_pada)->translatedFormat('d/m/Y H:i') 
                    : '-';

                fputcsv($file, [
                    $no++,
                    '#' . $item->komunitas_id,
                    $sanitize($item->nama_komunitas),
                    $sanitize($item->deskripsi ?? '-'),
                    $sanitize($item->nama_ketua ?? '-'),
                    $item->nip_ketua ? "'" . $item->nip_ketua : '-',
                    $sanitize($item->nama_admin ?? '-'),
                    $item->nip_admin ? "'" . $item->nip_admin : '-',
                    $rumpunLabel,
                    $item->jumlah_anggota ?? 0,
                    $statusLabel,
                    $sanitize($item->alasan_penolakan ?? '-'),
                    $tanggalDibuat
                ]);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Sinkronkan penunjukan nip_admin komunitas ke tabel pengguna_peran dan admin_komunitas.
     */
    protected function syncAdminKomunitas(\App\Models\Komunitas $komunitas, ?string $oldNipAdmin = null): void
    {
        $oldNip = $oldNipAdmin ? trim($oldNipAdmin) : null;
        $newNip = $komunitas->nip_admin ? trim($komunitas->nip_admin) : null;

        if ($oldNip && $oldNip !== $newNip) {
            $oldUser = \App\Models\Pengguna::where('nip', $oldNip)->first();
            if ($oldUser) {
                \App\Models\AdminKomunitas::where('pengguna_id', $oldUser->pengguna_id)
                    ->where('komunitas_id', $komunitas->komunitas_id)
                    ->delete();

                $remainingKomunitasId = \App\Models\AdminKomunitas::where('pengguna_id', $oldUser->pengguna_id)
                    ->value('komunitas_id');

                if ($remainingKomunitasId) {
                    \App\Models\PenggunaPeran::where('pengguna_id', $oldUser->pengguna_id)
                        ->where('peran', 'admin_komunitas')
                        ->update(['komunitas_id' => $remainingKomunitasId]);
                } else {
                    \App\Models\PenggunaPeran::where('pengguna_id', $oldUser->pengguna_id)
                        ->where('peran', 'admin_komunitas')
                        ->where('komunitas_id', $komunitas->komunitas_id)
                        ->delete();
                }
            }
        }

        if ($newNip && $komunitas->status === 'aktif') {
            $adminUser = \App\Models\Pengguna::where('nip', $newNip)->first();
            if ($adminUser) {
                \App\Models\PenggunaPeran::updateOrCreate(
                    [
                        'pengguna_id' => $adminUser->pengguna_id,
                        'peran' => 'admin_komunitas',
                    ],
                    [
                        'komunitas_id' => $komunitas->komunitas_id,
                    ]
                );

                \App\Models\AdminKomunitas::where('pengguna_id', $adminUser->pengguna_id)->delete();
                \App\Models\AdminKomunitas::create([
                    'pengguna_id' => $adminUser->pengguna_id,
                    'komunitas_id' => $komunitas->komunitas_id,
                ]);
            }
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $request->validate([
            'nama_komunitas' => 'required|string|max:255|unique:komunitas',
            'deskripsi' => 'nullable|string',
            'rumpun_jabatan' => 'required|in:JPT,JA,JF,JP,Pelaksana,UMUM',
            'nama_ketua' => 'nullable|string|max:100',
            'nip_ketua' => 'nullable|string|max:20',
            'nama_admin' => 'nullable|string|max:100',
            'nip_admin' => 'nullable|string|max:20',
            'jumlah_anggota' => 'nullable|integer|min:0',
            'status' => 'nullable|in:menunggu_persetujuan,aktif,nonaktif,ditolak',
            'memerlukan_tte' => 'nullable|boolean',
            'thumbnail' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
        ], [
            'thumbnail.max' => 'Ukuran thumbnail tidak boleh lebih dari 2MB.',
            'thumbnail.image' => 'File thumbnail harus berupa gambar.',
        ]);

        $rumpunJabatan = $request->rumpun_jabatan === 'Pelaksana' ? 'JP' : $request->rumpun_jabatan;

        $thumbnailPath = null;
        if ($request->hasFile('thumbnail')) {
            $thumbnailPath = \App\Services\ImageService::storeAndConvertToWebp(
                $request->file('thumbnail'),
                'thumbnails/komunitas'
            );
        }

        $komunitas = \App\Models\Komunitas::create([
            'nama_komunitas' => $request->nama_komunitas,
            'nama_ketua' => $request->nama_ketua,
            'nip_ketua' => $request->nip_ketua,
            'nama_admin' => $request->nama_admin,
            'nip_admin' => $request->nip_admin,
            'jumlah_anggota' => (int) ($request->jumlah_anggota ?? 0),
            'deskripsi' => $request->deskripsi,
            'rumpun_jabatan' => $rumpunJabatan,
            'thumbnail' => $thumbnailPath,
            'dibuat_oleh_pengguna_id' => $request->user()->pengguna_id,
            'memerlukan_tte' => $request->boolean('memerlukan_tte', false),
            'status' => $request->input('status', 'aktif')
        ]);

        $this->syncAdminKomunitas($komunitas);

        return response()->json([
            'message' => 'Komunitas berhasil dibuat',
            'data' => $komunitas
        ], 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $komunitas = \App\Models\Komunitas::findOrFail($id);
        return response()->json([
            'message' => 'Detail Komunitas',
            'data' => $komunitas
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $komunitas = \App\Models\Komunitas::findOrFail($id);

        $request->validate([
            'nama_komunitas' => 'nullable|string|max:255|unique:komunitas,nama_komunitas,' . $id . ',komunitas_id',
            'deskripsi' => 'nullable|string',
            'rumpun_jabatan' => 'nullable|in:JPT,JA,JF,JP,Pelaksana,UMUM',
            'nama_ketua' => 'nullable|string|max:100',
            'nip_ketua' => 'nullable|string|max:20',
            'nama_admin' => 'nullable|string|max:100',
            'nip_admin' => 'nullable|string|max:20',
            'jumlah_anggota' => 'nullable|integer|min:0',
            'status' => 'nullable|in:menunggu_persetujuan,aktif,nonaktif,ditolak',
            'memerlukan_tte' => 'nullable|boolean',
            'thumbnail' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
        ], [
            'thumbnail.max' => 'Ukuran thumbnail tidak boleh lebih dari 2MB.',
            'thumbnail.image' => 'File thumbnail harus berupa gambar.',
        ]);

        $data = $request->only([
            'nama_komunitas', 'deskripsi', 'rumpun_jabatan', 'status',
            'nama_ketua', 'nip_ketua', 'nama_admin', 'nip_admin', 'jumlah_anggota'
        ]);

        if ($request->has('memerlukan_tte')) {
            $data['memerlukan_tte'] = $request->boolean('memerlukan_tte');
        }

        if (isset($data['rumpun_jabatan']) && $data['rumpun_jabatan'] === 'Pelaksana') {
            $data['rumpun_jabatan'] = 'JP';
        }

        if ($komunitas->nama_komunitas === 'Komunitas Umum') {
            if (isset($data['rumpun_jabatan']) && $data['rumpun_jabatan'] !== 'UMUM') {
                return response()->json([
                    'message' => 'Rumpun jabatan Komunitas Umum utama tidak dapat diubah.'
                ], 422);
            }
            if (isset($data['status']) && $data['status'] === 'nonaktif') {
                return response()->json([
                    'message' => 'Komunitas Umum utama tidak dapat dinonaktifkan.'
                ], 422);
            }
        }

        if ($request->hasFile('thumbnail')) {
            if ($komunitas->thumbnail && \Illuminate\Support\Facades\Storage::disk('public')->exists($komunitas->thumbnail)) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($komunitas->thumbnail);
            }
            $data['thumbnail'] = \App\Services\ImageService::storeAndConvertToWebp(
                $request->file('thumbnail'),
                'thumbnails/komunitas'
            );
        }

        $oldNipAdmin = $komunitas->nip_admin;
        $komunitas->update($data);
        $this->syncAdminKomunitas($komunitas->fresh(), $oldNipAdmin);

        return response()->json([
            'message' => 'Komunitas berhasil diupdate',
            'data' => $komunitas
        ]);
    }

    /**
     * Setujui (ACC) komunitas yang didaftarkan.
     */
    public function approve(Request $request, string $id)
    {
        $komunitas = \App\Models\Komunitas::findOrFail($id);

        \Illuminate\Support\Facades\DB::transaction(function () use ($komunitas, $request) {
            $komunitas->update([
                'status' => 'aktif',
                'alasan_penolakan' => null,
                'disetujui_pada' => now(),
                'disetujui_oleh_pengguna_id' => $request->user()->pengguna_id
            ]);

            $this->syncAdminKomunitas($komunitas->fresh());
        });

        if (class_exists(\App\Services\LogAktivitasService::class)) {
            \App\Services\LogAktivitasService::log([
                'module'       => 'MANAJEMEN_KOMUNITAS',
                'action'       => 'APPROVE',
                'severity'     => 'info',
                'description'  => "Admin BKPSDM menyetujui (ACC) komunitas: {$komunitas->nama_komunitas}",
                'subject_type' => \App\Models\Komunitas::class,
                'subject_id'   => $komunitas->komunitas_id,
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Komunitas berhasil disetujui (ACC) dan langsung aktif di halaman User.',
            'data' => $komunitas->fresh()
        ]);
    }

    /**
     * Tolak komunitas yang didaftarkan.
     */
    public function reject(Request $request, string $id)
    {
        $komunitas = \App\Models\Komunitas::findOrFail($id);

        $request->validate([
            'alasan_penolakan' => 'nullable|string|max:500'
        ]);

        $komunitas->update([
            'status' => 'ditolak',
            'alasan_penolakan' => $request->alasan_penolakan
        ]);

        if (class_exists(\App\Services\LogAktivitasService::class)) {
            \App\Services\LogAktivitasService::log([
                'module'       => 'MANAJEMEN_KOMUNITAS',
                'action'       => 'REJECT',
                'severity'     => 'warning',
                'description'  => "Admin BKPSDM menolak komunitas: {$komunitas->nama_komunitas}. Alasan: {$request->alasan_penolakan}",
                'subject_type' => \App\Models\Komunitas::class,
                'subject_id'   => $komunitas->komunitas_id,
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Komunitas berhasil ditolak.',
            'data' => $komunitas->fresh()
        ]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        $komunitas = \App\Models\Komunitas::findOrFail($id);
        
        if ($komunitas->nama_komunitas === 'Komunitas Umum') {
            return response()->json([
                'message' => 'Komunitas Umum utama tidak dapat dihapus.'
            ], 422);
        }

        if ($komunitas->thumbnail && \Illuminate\Support\Facades\Storage::disk('public')->exists($komunitas->thumbnail)) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($komunitas->thumbnail);
        }

        $komunitas->delete();

        return response()->json([
            'message' => 'Komunitas berhasil dihapus'
        ]);
    }
}
