<?php

namespace App\Http\Controllers\Api\AdminKomunitas;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class MonitoringController extends Controller
{
    private function isPembelajaranAdmin($user, $pembelajaran_id) {
        $pembelajaran = \App\Models\Pembelajaran::find($pembelajaran_id);
        if (!$pembelajaran) return false;

        return $user->bisaMengelolaKomunitas($pembelajaran->komunitas_id);
    }

    public function index(Request $request, $pembelajaran_id)
    {
        if (!$this->isPembelajaranAdmin($request->user(), $pembelajaran_id)) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        $peserta = \App\Models\PendaftaranPembelajaran::where('pembelajaran_id', $pembelajaran_id)
                        ->whereHas('pengguna', fn($q) => $q->aktif())
                        ->with(['pengguna' => function($q) {
                            $q->select('pengguna_id', 'nama_lengkap', 'nip', 'rumpun_jabatan', 'unit_kerja', 'jabatan');
                        }])
                        ->get();

        return response()->json([
            'message' => 'Daftar peserta berhasil diambil',
            'data' => $peserta
        ]);
    }

    public function laporanProgress(Request $request)
    {
        $user = $request->user();
        $komunitasIds = $user->komunitasKelolaIds();

        $pembelajaranList = \App\Models\Pembelajaran::whereIn('komunitas_id', $komunitasIds)
            ->select('pembelajaran_id', 'judul_pembelajaran', 'kategori', 'status')
            ->orderBy('judul_pembelajaran')
            ->get();
        $pembelajaranIds = $pembelajaranList->pluck('pembelajaran_id');

        $activeTab = $request->input('tab', 'peserta');
        $perPage = $request->input('per_page') === 'all' ? 'all' : max(1, min((int) $request->input('per_page', 10), 100));
        $page = max(1, (int) $request->input('page', 1));

        // 1. STATISTIK TAB PESERTA (dihitung secara agregat efisien di DB, hanya pengguna aktif)
        $pendaftaranBaseQuery = \App\Models\PendaftaranPembelajaran::whereIn('pembelajaran_id', $pembelajaranIds)
            ->whereHas('pengguna', fn($q) => $q->aktif());
        $totalPeserta = (clone $pendaftaranBaseQuery)->distinct('pengguna_id')->count('pengguna_id');
        $totalAsnAktif = \App\Models\Pengguna::asnAktif()->count();
        $asnLulusAtauSertifikat = \App\Models\PendaftaranPembelajaran::whereIn('pembelajaran_id', $pembelajaranIds)
            ->whereHas('pengguna', fn($q) => $q->asnAktif())
            ->where(function ($q) {
                $q->whereIn('status_pendaftaran', ['lulus', 'selesai'])
                  ->orWhereHas('sertifikat');
            })
            ->distinct('pengguna_id')
            ->count('pengguna_id');
        $rataRataProgres = \App\Models\Pengguna::hitungPersentaseProgresAsn($asnLulusAtauSertifikat, $totalAsnAktif);
        $lulusPostTest = (clone $pendaftaranBaseQuery)->whereIn('status_pendaftaran', ['lulus', 'selesai'])->count();
        $sertifikatTerbit = \App\Models\Sertifikat::whereHas('pendaftaran', fn($q) => $q->whereIn('pembelajaran_id', $pembelajaranIds)->whereHas('pengguna', fn($qu) => $qu->aktif()))->count();
        $totalUlasanCount = \App\Models\UlasanPembelajaran::whereHas('pendaftaran', fn($q) => $q->whereIn('pembelajaran_id', $pembelajaranIds)->whereHas('pengguna', fn($qu) => $qu->aktif()))->count();

        $statsPeserta = [
            'total_peserta'     => $totalPeserta,
            'rata_rata_progres' => $rataRataProgres,
            'lulus_post_test'   => $lulusPostTest,
            'sertifikat_terbit' => $sertifikatTerbit,
            'total_ulasan'      => $totalUlasanCount,
        ];

        // 2. JIKA TAB ULASAN YANG AKTIF
        if ($activeTab === 'ulasan') {
            $ulasanBaseQuery = \App\Models\UlasanPembelajaran::whereHas('pendaftaran', function($q) use ($pembelajaranIds) {
                $q->whereIn('pembelajaran_id', $pembelajaranIds)
                  ->whereHas('pengguna', fn($qu) => $qu->aktif());
            })->with([
                'pendaftaran.pengguna:pengguna_id,nama_lengkap,nip,rumpun_jabatan,unit_kerja',
                'pendaftaran.pembelajaran:pembelajaran_id,judul_pembelajaran,kategori'
            ]);

            // Filter Pelatihan
            if ($request->filled('pembelajaran_id') && $request->pembelajaran_id !== 'all') {
                $ulasanBaseQuery->whereHas('pendaftaran', fn($q) => $q->where('pembelajaran_id', $request->pembelajaran_id));
            }

            // Filter Rating
            if ($request->filled('rating') && $request->rating !== 'all') {
                $ulasanBaseQuery->where('skor_rating', (int) $request->rating);
            }

            // Filter Search
            if ($request->filled('search')) {
                $s = trim($request->search);
                $ulasanBaseQuery->where(function($q) use ($s) {
                    $q->where('teks_ulasan', 'like', "%{$s}%")
                      ->orWhereHas('pendaftaran.pengguna', function($qu) use ($s) {
                          $qu->where('nama_lengkap', 'like', "%{$s}%")
                             ->orWhere('nip', 'like', "%{$s}%");
                      })
                      ->orWhereHas('pendaftaran.pembelajaran', function($qp) use ($s) {
                          $qp->where('judul_pembelajaran', 'like', "%{$s}%");
                      });
                });
            }

            // Statistik Khusus Tab Ulasan
            $totalUlasanTab = (clone $ulasanBaseQuery)->count();
            $avgRating = $totalUlasanTab > 0 ? round((float) (clone $ulasanBaseQuery)->avg('skor_rating'), 1) : 0;
            $puasCount = (clone $ulasanBaseQuery)->where('skor_rating', '>=', 4)->count();
            $persenPuas = $totalUlasanTab > 0 ? round(($puasCount / $totalUlasanTab) * 100) : 0;
            $pelatihanTerulas = (clone $ulasanBaseQuery)
                ->join('pendaftaran_pembelajaran', 'ulasan_pembelajaran.pendaftaran_id', '=', 'pendaftaran_pembelajaran.pendaftaran_id')
                ->distinct('pendaftaran_pembelajaran.pembelajaran_id')
                ->count('pendaftaran_pembelajaran.pembelajaran_id');

            $distribusiRaw = (clone $ulasanBaseQuery)
                ->selectRaw('skor_rating, COUNT(*) as total')
                ->groupBy('skor_rating')
                ->pluck('total', 'skor_rating');

            $statsUlasan = [
                'total_ulasan'      => $totalUlasanTab,
                'rata_rata_rating'  => $avgRating,
                'persen_puas'       => $persenPuas,
                'pelatihan_terulas' => $pelatihanTerulas,
                'distribusi'        => [
                    5 => (int) ($distribusiRaw[5] ?? 0),
                    4 => (int) ($distribusiRaw[4] ?? 0),
                    3 => (int) ($distribusiRaw[3] ?? 0),
                    2 => (int) ($distribusiRaw[2] ?? 0),
                    1 => (int) ($distribusiRaw[1] ?? 0),
                ]
            ];

            // Ekspor CSV: Ambil semua data tanpa dipaginasi
            if ($perPage === 'all' || $request->boolean('export')) {
                $allUlasan = $ulasanBaseQuery->orderByDesc('dikirim_pada')->get()->map(fn($u) => $this->formatUlasanRow($u));
                return response()->json([
                    'message' => 'Data ulasan berhasil diambil untuk ekspor',
                    'data' => [
                        'tab' => 'ulasan',
                        'stats' => $statsUlasan,
                        'stats_peserta' => $statsPeserta,
                        'ulasan' => $allUlasan,
                        'pembelajaran_list' => $pembelajaranList
                    ]
                ]);
            }

            // Pagination Server-Side
            $paginator = $ulasanBaseQuery->orderByDesc('dikirim_pada')->paginate($perPage, ['*'], 'page', $page);
            $ulasanData = collect($paginator->items())->map(fn($u) => $this->formatUlasanRow($u));

            return response()->json([
                'message' => 'Laporan ulasan berhasil diambil',
                'data' => [
                    'tab' => 'ulasan',
                    'stats' => $statsUlasan,
                    'stats_peserta' => $statsPeserta,
                    'ulasan' => $ulasanData,
                    'pembelajaran_list' => $pembelajaranList,
                    'pagination' => [
                        'current_page' => $paginator->currentPage(),
                        'last_page'    => $paginator->lastPage(),
                        'per_page'     => $paginator->perPage(),
                        'total'        => $paginator->total(),
                        'from'         => $paginator->firstItem() ?: 0,
                        'to'           => $paginator->lastItem() ?: 0,
                    ]
                ]
            ]);
        }

        // 3. TAB PESERTA (Default)
        $pesertaQuery = \App\Models\PendaftaranPembelajaran::whereIn('pembelajaran_id', $pembelajaranIds)
            ->whereHas('pengguna', fn($q) => $q->aktif())
            ->with([
                'pengguna:pengguna_id,nama_lengkap,nip,rumpun_jabatan,unit_kerja,jabatan',
                'pembelajaran:pembelajaran_id,judul_pembelajaran,kategori',
                'ulasan'
            ]);

        if ($request->filled('pembelajaran_id') && $request->pembelajaran_id !== 'all') {
            $pesertaQuery->where('pembelajaran_id', $request->pembelajaran_id);
        }

        if ($request->filled('status') && $request->status !== 'all') {
            $pesertaQuery->where('status_pendaftaran', $request->status);
        }

        if ($request->filled('search')) {
            $s = trim($request->search);
            $pesertaQuery->whereHas('pengguna', function($q) use ($s) {
                $q->aktif()->where(function ($sub) use ($s) {
                    $sub->where('nama_lengkap', 'like', "%{$s}%")
                        ->orWhere('nip', 'like', "%{$s}%");
                });
            });
        }

        // Ekspor CSV: Ambil semua data tanpa dipaginasi
        if ($perPage === 'all' || $request->boolean('export')) {
            $allPendaftaran = $pesertaQuery->latest('terdaftar_pada')->get();
            $pageIds = $allPendaftaran->pluck('pendaftaran_id');
            $latestPostTests = \App\Models\RiwayatPostTest::whereIn('pendaftaran_id', $pageIds)
                ->orderByDesc('dikirim_pada')
                ->get()
                ->unique('pendaftaran_id')
                ->keyBy('pendaftaran_id');

            $allPeserta = $allPendaftaran->map(fn($p) => $this->formatPesertaRow($p, $latestPostTests->get($p->pendaftaran_id)));

            return response()->json([
                'message' => 'Data peserta berhasil diambil untuk ekspor',
                'data' => [
                    'tab' => 'peserta',
                    'stats' => $statsPeserta,
                    'peserta' => $allPeserta,
                    'pembelajaran_list' => $pembelajaranList
                ]
            ]);
        }

        // Pagination Server-Side
        $paginator = $pesertaQuery->latest('terdaftar_pada')->paginate($perPage, ['*'], 'page', $page);
        $pageIds = collect($paginator->items())->pluck('pendaftaran_id');

        // Mengambil post test terbaru hanya untuk baris di halaman aktif (Bebas N+1 Query)
        $latestPostTests = \App\Models\RiwayatPostTest::whereIn('pendaftaran_id', $pageIds)
            ->orderByDesc('dikirim_pada')
            ->get()
            ->unique('pendaftaran_id')
            ->keyBy('pendaftaran_id');

        $pesertaData = collect($paginator->items())->map(fn($p) => $this->formatPesertaRow($p, $latestPostTests->get($p->pendaftaran_id)));

        return response()->json([
            'message' => 'Laporan progress peserta berhasil diambil',
            'data' => [
                'tab' => 'peserta',
                'stats' => $statsPeserta,
                'peserta' => $pesertaData,
                'pembelajaran_list' => $pembelajaranList,
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page'    => $paginator->lastPage(),
                    'per_page'     => $paginator->perPage(),
                    'total'        => $paginator->total(),
                    'from'         => $paginator->firstItem() ?: 0,
                    'to'           => $paginator->lastItem() ?: 0,
                ]
            ]
        ]);
    }

    /**
     * Helper pemformat baris peserta
     */
    protected function formatPesertaRow($p, $latestPostTest = null): array
    {
        return [
            'pendaftaran_id'     => $p->pendaftaran_id,
            'pengguna_id'        => $p->pengguna_id,
            'nama'               => $p->pengguna->nama_lengkap ?? 'Peserta',
            'nip'                => $p->pengguna->nip ?? '-',
            'rumpun_jabatan'     => $p->pengguna->rumpun_jabatan ?? '-',
            'unit_kerja'         => $p->pengguna->unit_kerja ?? 'Pemerintah Kabupaten Buleleng',
            'judul_pembelajaran' => $p->pembelajaran->judul_pembelajaran ?? '-',
            'progres'            => round($p->persentase_progres, 1),
            'nilai_post_test'    => $latestPostTest ? $latestPostTest->nilai : null,
            'status'             => $p->status_pendaftaran,
            'terdaftar_pada'     => $p->terdaftar_pada,
            'ulasan'             => $p->ulasan ? [
                'ulasan_id'    => $p->ulasan->ulasan_id,
                'skor_rating'  => (int) $p->ulasan->skor_rating,
                'teks_ulasan'  => $p->ulasan->teks_ulasan,
                'dikirim_pada' => $p->ulasan->dikirim_pada,
            ] : null,
        ];
    }

    /**
     * Helper pemformat baris ulasan
     */
    protected function formatUlasanRow($u): array
    {
        return [
            'ulasan_id'          => $u->ulasan_id,
            'pendaftaran_id'     => $u->pendaftaran_id,
            'nama'               => $u->pendaftaran?->pengguna?->nama_lengkap ?? 'Peserta',
            'nip'                => $u->pendaftaran?->pengguna?->nip ?? '-',
            'rumpun_jabatan'     => $u->pendaftaran?->pengguna?->rumpun_jabatan ?? '-',
            'unit_kerja'         => $u->pendaftaran?->pengguna?->unit_kerja ?? 'Pemerintah Kabupaten Buleleng',
            'judul_pembelajaran' => $u->pendaftaran?->pembelajaran?->judul_pembelajaran ?? '-',
            'skor_rating'        => (int) $u->skor_rating,
            'teks_ulasan'        => $u->teks_ulasan,
            'dikirim_pada'       => $u->dikirim_pada,
        ];
    }
}

