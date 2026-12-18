<?php

namespace App\Http\Controllers\Api\AdminKomunitas;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\AdminKomunitas;
use App\Models\Pembelajaran;
use App\Models\PendaftaranPembelajaran;
use App\Models\Sertifikat;
use App\Models\RiwayatPostTest;
use App\Services\LogAktivitasService;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        $komunitasIds = $user->komunitasKelolaIds();
        $pembelajaranList = Pembelajaran::whereIn('komunitas_id', $komunitasIds)->get();
        $pembelajaranIds = $pembelajaranList->pluck('pembelajaran_id');

        $allPendaftaran = PendaftaranPembelajaran::whereIn('pembelajaran_id', $pembelajaranIds)
            ->whereHas('pengguna', fn($q) => $q->aktif())
            ->get();
        $pendaftaranIds = $allPendaftaran->pluck('pendaftaran_id');

        $totalPeserta = $allPendaftaran->unique('pengguna_id')->count();
        $aktif = $pembelajaranList->where('status', 'dipublikasikan')->count();
        $totalAsnAktif = \App\Models\Pengguna::asnAktif()->count();
        $asnLulusKomunitas = PendaftaranPembelajaran::whereIn('pembelajaran_id', $pembelajaranIds)
            ->whereHas('pengguna', fn($q) => $q->asnAktif())
            ->where(function ($q) {
                $q->whereIn('status_pendaftaran', ['lulus', 'selesai'])
                  ->orWhereHas('sertifikat');
            })
            ->distinct('pengguna_id')
            ->count('pengguna_id');
        $rataProgres = \App\Models\Pengguna::hitungPersentaseProgresAsn($asnLulusKomunitas, $totalAsnAktif);
        $sertifikat = Sertifikat::whereIn('pendaftaran_id', $pendaftaranIds)->count();
        $pendingRequestCount = PendaftaranPembelajaran::whereIn('pembelajaran_id', $pembelajaranIds)
            ->where('status_persetujuan', 'menunggu')
            ->count();

        // 5 Kursus terbaru dengan data pendaftar & progres riil
        $kursusTerbaru = Pembelajaran::whereIn('komunitas_id', $komunitasIds)
            ->withCount('modul')
            ->latest('dibuat_pada')
            ->take(5)
            ->get()
            ->map(function ($c) use ($totalAsnAktif) {
                $enrolled = PendaftaranPembelajaran::where('pembelajaran_id', $c->pembelajaran_id)
                    ->whereHas('pengguna', fn($q) => $q->aktif())
                    ->count();
                $asnLulusKursus = PendaftaranPembelajaran::where('pembelajaran_id', $c->pembelajaran_id)
                    ->whereHas('pengguna', fn($q) => $q->asnAktif())
                    ->where(function ($q) {
                        $q->whereIn('status_pendaftaran', ['lulus', 'selesai'])
                          ->orWhereHas('sertifikat');
                    })
                    ->distinct('pengguna_id')
                    ->count('pengguna_id');
                $c->total_peserta = $enrolled;
                $c->rata_rata_progres = \App\Models\Pengguna::hitungPersentaseProgresAsn($asnLulusKursus, $totalAsnAktif);
                $c->modules_count = $c->modul_count ?? 0;
                return $c;
            });

        // Aktivitas terkini dari pendaftaran & riwayat evaluasi
        $aktivitas = PendaftaranPembelajaran::whereIn('pembelajaran_id', $pembelajaranIds)
            ->with(['pengguna:pengguna_id,nama_lengkap', 'pembelajaran:pembelajaran_id,judul_pembelajaran'])
            ->latest('terdaftar_pada')
            ->take(5)
            ->get()
            ->map(function ($p) {
                $timeAgo = $p->terdaftar_pada ? \Carbon\Carbon::parse($p->terdaftar_pada)->diffForHumans() : 'Baru saja';
                $action = 'terdaftar di kursus ' . ($p->pembelajaran->judul_pembelajaran ?? '');
                if ($p->status_pendaftaran === 'lulus' || $p->status_pendaftaran === 'selesai') {
                    $action = 'telah menyelesaikan kursus ' . ($p->pembelajaran->judul_pembelajaran ?? '');
                }

                return [
                    'name' => $p->pengguna->nama_lengkap ?? 'Peserta ASN',
                    'action' => $action,
                    'time' => $timeAgo,
                    'status' => $p->status_pendaftaran
                ];
            });

        // Tren penyelesaian (6 bulan terakhir)
        $sixMonthsAgo = \Carbon\Carbon::now()->subMonths(5)->startOfMonth();
        $trendData = PendaftaranPembelajaran::whereIn('pembelajaran_id', $pembelajaranIds)
            ->whereIn('status_pendaftaran', ['selesai', 'lulus'])
            ->whereNotNull('diselesaikan_pada')
            ->where('diselesaikan_pada', '>=', $sixMonthsAgo)
            ->selectRaw('MONTH(diselesaikan_pada) as month, YEAR(diselesaikan_pada) as year, COUNT(*) as count')
            ->groupBy('year', 'month')
            ->orderBy('year', 'asc')
            ->orderBy('month', 'asc')
            ->get();
            
        $tren_penyelesaian = [];
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        
        for ($i = 5; $i >= 0; $i--) {
            $date = \Carbon\Carbon::now()->subMonths($i);
            $tren_penyelesaian[$date->format('Y-n')] = [
                'month' => $months[$date->month - 1],
                'count' => 0,
                'percent' => 0
            ];
        }
        
        $maxCount = $trendData->max('count') ?: 1;
        
        foreach ($trendData as $data) {
            $key = $data->year . '-' . $data->month;
            if (isset($tren_penyelesaian[$key])) {
                $tren_penyelesaian[$key]['count'] = $data->count;
                $tren_penyelesaian[$key]['percent'] = round(($data->count / $maxCount) * 100);
            }
        }

        return response()->json([
            'message' => 'Data dashboard berhasil diambil',
            'data' => [
                'stats' => [
                    'totalPeserta' => $totalPeserta,
                    'aktif' => $aktif,
                    'rataProgres' => $rataProgres,
                    'sertifikat' => $sertifikat,
                    'pendingRequests' => $pendingRequestCount,
                ],
                'kursus_terbaru' => $kursusTerbaru,
                'aktivitas_terkini' => $aktivitas,
                'tren_penyelesaian' => array_values($tren_penyelesaian)
            ]
        ]);
    }

    /**
     * Dapatkan daftar permintaan akses peserta untuk semua kursus komunitas (dengan pagination maks 10)
     */
    public function getRequestAkses(Request $request)
    {
        $user = $request->user();
        $komunitasIds = $user->komunitasKelolaIds();

        $pembelajaranList = Pembelajaran::whereIn('komunitas_id', $komunitasIds)->get();
        $pembelajaranIds = $pembelajaranList->pluck('pembelajaran_id');

        $query = PendaftaranPembelajaran::whereIn('pembelajaran_id', $pembelajaranIds)
            ->where(function($q) {
                $q->whereNotNull('status_persetujuan')
                  ->orWhereHas('pembelajaran', function($p) {
                      $p->where('butuh_persetujuan', true);
                  });
            })
            ->with([
                'pengguna:pengguna_id,nama_lengkap,nip,unit_kerja,jabatan,rumpun_jabatan',
                'pembelajaran:pembelajaran_id,komunitas_id,judul_pembelajaran,kategori,thumbnail,butuh_persetujuan',
                'disetujuiOleh:pengguna_id,nama_lengkap,nip'
            ]);

        // Filter Status
        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('status_persetujuan', $request->status);
        }

        // Filter Spesifik Pembelajaran
        if ($request->filled('pembelajaran_id') && $request->pembelajaran_id !== 'all') {
            $query->where('pembelajaran_id', $request->pembelajaran_id);
        }

        // Filter Pencarian (nama peserta, NIP, judul pembelajaran)
        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->where(function ($q) use ($s) {
                $q->whereHas('pengguna', function ($qu) use ($s) {
                    $qu->where('nama_lengkap', 'like', "%{$s}%")
                      ->orWhere('nip', 'like', "%{$s}%");
                })->orWhereHas('pembelajaran', function ($qu) use ($s) {
                    $qu->where('judul_pembelajaran', 'like', "%{$s}%");
                });
            });
        }

        // Hitung total ringkasan untuk filter tab
        $baseCountQuery = PendaftaranPembelajaran::whereIn('pembelajaran_id', $pembelajaranIds)
            ->where(function($q) {
                $q->whereNotNull('status_persetujuan')
                  ->orWhereHas('pembelajaran', function($p) {
                      $p->where('butuh_persetujuan', true);
                  });
            });

        if ($request->filled('pembelajaran_id') && $request->pembelajaran_id !== 'all') {
            $baseCountQuery->where('pembelajaran_id', $request->pembelajaran_id);
        }

        $allDataCounts = (clone $baseCountQuery)->get(['status_persetujuan']);
        $counts = [
            'total' => $allDataCounts->count(),
            'menunggu' => $allDataCounts->where('status_persetujuan', 'menunggu')->count(),
            'disetujui' => $allDataCounts->where('status_persetujuan', 'disetujui')->count(),
            'ditolak' => $allDataCounts->where('status_persetujuan', 'ditolak')->count(),
        ];

        // Pagination: Batasan maksimal 10 per halaman sesuai request user
        $perPage = 10;
        $paginated = $query->latest('terdaftar_pada')->paginate($perPage);

        return response()->json([
            'message' => 'Daftar permintaan akses berhasil diambil',
            'counts' => $counts,
            'kursus_options' => $pembelajaranList->where('butuh_persetujuan', true)->values()->map(function($p) {
                return [
                    'pembelajaran_id' => $p->pembelajaran_id,
                    'judul_pembelajaran' => $p->judul_pembelajaran,
                ];
            }),
            'data' => $paginated->items(),
            'pagination' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'from' => $paginated->firstItem() ?? 0,
                'to' => $paginated->lastItem() ?? 0,
            ]
        ]);
    }

    /**
     * Setujui permintaan akses peserta langsung dari dashboard
     */
    public function approveRequestAkses(Request $request, string $pendaftaran_id)
    {
        $user = $request->user();
        $pendaftaran = PendaftaranPembelajaran::with(['pengguna', 'pembelajaran'])->findOrFail($pendaftaran_id);

        if (!$pendaftaran->pembelajaran || !$user->bisaMengelolaPembelajaran($pendaftaran->pembelajaran)) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        $pendaftaran->update([
            'status_persetujuan' => 'disetujui',
            'catatan_persetujuan' => $request->input('catatan'),
            'disetujui_oleh_pengguna_id' => $user->pengguna_id,
            'disetujui_pada' => now(),
        ]);

        LogAktivitasService::log([
            'module' => 'PEMBELAJARAN',
            'action' => 'SETUJUI_AKSES',
            'description' => "Admin menyetujui permintaan akses peserta {$pendaftaran->pengguna?->nama_lengkap} (NIP: {$pendaftaran->pengguna?->nip}) pada kursus '{$pendaftaran->pembelajaran?->judul_pembelajaran}'",
            'subject_type' => 'pendaftaran_pembelajaran',
            'subject_id' => $pendaftaran->pendaftaran_id,
        ]);

        return response()->json([
            'message' => 'Permintaan akses berhasil disetujui.',
            'data' => $pendaftaran
        ]);
    }

    /**
     * Tolak permintaan akses peserta langsung dari dashboard
     */
    public function rejectRequestAkses(Request $request, string $pendaftaran_id)
    {
        $user = $request->user();
        $pendaftaran = PendaftaranPembelajaran::with(['pengguna', 'pembelajaran'])->findOrFail($pendaftaran_id);

        if (!$pendaftaran->pembelajaran || !$user->bisaMengelolaPembelajaran($pendaftaran->pembelajaran)) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        $catatan = trim($request->input('catatan', ''));
        if (empty($catatan)) {
            return response()->json(['message' => 'Harap berikan alasan penolakan untuk peserta.'], 422);
        }

        $pendaftaran->update([
            'status_persetujuan' => 'ditolak',
            'catatan_persetujuan' => $catatan,
            'disetujui_oleh_pengguna_id' => $user->pengguna_id,
            'disetujui_pada' => now(),
        ]);

        LogAktivitasService::log([
            'module' => 'PEMBELAJARAN',
            'action' => 'TOLAK_AKSES',
            'description' => "Admin menolak permintaan akses peserta {$pendaftaran->pengguna?->nama_lengkap} (NIP: {$pendaftaran->pengguna?->nip}) pada kursus '{$pendaftaran->pembelajaran?->judul_pembelajaran}' dengan alasan: {$catatan}",
            'subject_type' => 'pendaftaran_pembelajaran',
            'subject_id' => $pendaftaran->pendaftaran_id,
        ]);

        return response()->json([
            'message' => 'Permintaan akses berhasil ditolak.',
            'data' => $pendaftaran
        ]);
    }

    /**
     * Setujui semua permintaan akses yang sedang menunggu
     */
    public function approveAllRequestAkses(Request $request)
    {
        $user = $request->user();
        $komunitasIds = $user->komunitasKelolaIds();
        $pembelajaranIds = Pembelajaran::whereIn('komunitas_id', $komunitasIds)->pluck('pembelajaran_id');

        $query = PendaftaranPembelajaran::whereIn('pembelajaran_id', $pembelajaranIds)
            ->where('status_persetujuan', 'menunggu');

        if ($request->filled('pembelajaran_id') && $request->pembelajaran_id !== 'all') {
            $query->where('pembelajaran_id', $request->pembelajaran_id);
        }

        $count = $query->count();
        if ($count === 0) {
            return response()->json(['message' => 'Tidak ada permintaan akses yang sedang menunggu.'], 200);
        }

        $query->update([
            'status_persetujuan' => 'disetujui',
            'disetujui_oleh_pengguna_id' => $user->pengguna_id,
            'disetujui_pada' => now(),
        ]);

        LogAktivitasService::log([
            'module' => 'PEMBELAJARAN',
            'action' => 'SETUJUI_SEMUA_AKSES',
            'description' => "Admin menyetujui sekaligus {$count} permintaan akses peserta di komunitas.",
            'subject_type' => 'pendaftaran_pembelajaran',
        ]);

        return response()->json([
            'message' => "Berhasil menyetujui {$count} permintaan akses peserta.",
            'count' => $count
        ]);
    }
}
