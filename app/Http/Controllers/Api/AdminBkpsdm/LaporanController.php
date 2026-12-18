<?php

namespace App\Http\Controllers\Api\AdminBkpsdm;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LaporanController extends Controller
{
    public const DEFAULT_EXPORT_BATCH_SIZE = 20;

    /**
     * Helper method to get formatted and filtered peserta data
     */
    protected function getPesertaData(Request $request)
    {
        $hasCourseFilter = $request->filled('pembelajaran_id') || $request->filled('komunitas_id') || $request->filled('status_sertifikat');

        $pendaftaranQuery = \App\Models\PendaftaranPembelajaran::whereHas('pengguna', fn($q) => $q->aktif())
            ->with([
                'pengguna.komunitas',
                'pembelajaran.komunitas',
                'pembelajaran.kategoriKursus',
                'sertifikat',
                'ulasan'
            ]);

        if ($request->filled('search')) {
            $search = $request->search;
            $pendaftaranQuery->whereHas('pengguna', function ($q) use ($search) {
                $q->aktif()->where(function ($sub) use ($search) {
                    $sub->where('nama_lengkap', 'like', "%{$search}%")
                        ->orWhere('nip', 'like', "%{$search}%");
                });
            });
        }

        if ($request->filled('komunitas_id')) {
            $pendaftaranQuery->whereHas('pembelajaran', function ($q) use ($request) {
                $q->where('komunitas_id', $request->komunitas_id);
            });
        }

        if ($request->filled('pembelajaran_id')) {
            $pendaftaranQuery->where('pembelajaran_id', $request->pembelajaran_id);
        }

        if ($request->filled('status_sertifikat')) {
            $val = strtolower($request->status_sertifikat);
            if (in_array($val, ['1', 'ada', 'true', 'punya', 'terbit'])) {
                $pendaftaranQuery->whereHas('sertifikat');
            } elseif (in_array($val, ['0', 'tidak', 'false', 'belum'])) {
                $pendaftaranQuery->doesntHave('sertifikat');
            }
        }

        if ($request->filled('tanggal_mulai')) {
            $pendaftaranQuery->whereDate('terdaftar_pada', '>=', $request->tanggal_mulai);
        }

        if ($request->filled('tanggal_selesai')) {
            $pendaftaranQuery->whereDate('terdaftar_pada', '<=', $request->tanggal_selesai);
        }

        $pendaftarans = $pendaftaranQuery->latest('pendaftaran_id')->get();

        $completedPendaftaranIds = $pendaftarans
            ->filter(fn($p) => in_array($p->status_pendaftaran, ['lulus', 'selesai'], true))
            ->pluck('pendaftaran_id')
            ->filter()
            ->values();

        $finalScoresByPendaftaran = $completedPendaftaranIds->isEmpty()
            ? collect()
            : \App\Models\RiwayatPostTest::whereIn('pendaftaran_id', $completedPendaftaranIds)
                ->select('riwayat_post_test_id', 'pendaftaran_id', 'nilai', 'apakah_lulus', 'percobaan_ke', 'dikirim_pada')
                ->orderByDesc('apakah_lulus')
                ->orderByDesc('percobaan_ke')
                ->orderByDesc('dikirim_pada')
                ->orderByDesc('riwayat_post_test_id')
                ->get()
                ->unique('pendaftaran_id')
                ->mapWithKeys(fn($r) => [$r->pendaftaran_id => (float) $r->nilai]);

        $items = $pendaftarans->map(function ($p) use ($finalScoresByPendaftaran) {
            return [
                'pendaftaran_id' => $p->pendaftaran_id,
                'pengguna_id' => $p->pengguna_id,
                'pembelajaran_id' => $p->pembelajaran_id,
                'nama_lengkap' => $p->pengguna?->nama_lengkap ?? '-',
                'nip' => $p->pengguna?->nip ?? '-',
                'jabatan' => $p->pengguna?->jabatan ?? '-',
                'instansi' => $p->pengguna?->instansi ?? '-',
                'unit_kerja' => $p->pengguna?->unit_kerja ?? '-',
                'rumpun_jabatan' => $p->pengguna?->rumpun_jabatan ?? '-',
                'judul_pembelajaran' => $p->pembelajaran?->judul_pembelajaran ?? '-',
                'nama_komunitas' => ($p->pembelajaran?->komunitas?->nama_komunitas && $p->pembelajaran->komunitas->nama_komunitas !== 'BKPSDM')
                    ? $p->pembelajaran->komunitas->nama_komunitas
                    : (($p->pengguna?->komunitas?->first()?->nama_komunitas && $p->pengguna->komunitas->first()->nama_komunitas !== 'BKPSDM')
                        ? $p->pengguna->komunitas->first()->nama_komunitas
                        : '-'),
                'jenis_pelatihan' => $p->pembelajaran?->kategori ?? 'Pengembangan Kompetensi',
                'progres' => (float) ($p->persentase_progres ?? 0),
                'status_pendaftaran' => $p->status_pendaftaran,
                'nilai_akhir' => $finalScoresByPendaftaran->get($p->pendaftaran_id),
                'is_kpk' => (bool) ($p->pembelajaran ? $p->pembelajaran->isKpkCourse() : false),
                'is_tte' => (bool) ($p->pembelajaran ? $p->pembelajaran->requiresTteCooldown() : false),
                'is_perbendaharaan_blud' => (bool) ($p->pembelajaran ? $p->pembelajaran->isPerbendaharaanOrBludUmumCourse() : false),
                'tanggal_daftar' => $p->terdaftar_pada,
                'tanggal_selesai' => $p->diselesaikan_pada,
                'has_sertifikat' => !is_null($p->sertifikat),
                'sertifikat' => $p->sertifikat ? [
                    'sertifikat_id' => $p->sertifikat->sertifikat_id,
                    'pembelajaran_id' => $p->pembelajaran_id,
                    'pendaftaran_id' => $p->pendaftaran_id,
                    'nomor_sertifikat' => $p->sertifikat->nomor_sertifikat,
                    'status_tte' => $p->sertifikat->status_tte ?? 'draft_ready',
                    'signed_file_path' => $p->sertifikat->signed_file_path,
                    'file_sertifikat_path' => $p->sertifikat->file_sertifikat_path,
                    'diterbitkan_pada' => $p->sertifikat->diterbitkan_pada,
                    'download_url' => url('/api/admin-bkpsdm/sertifikat/' . $p->sertifikat->sertifikat_id . '/download?pembelajaran_id=' . $p->pembelajaran_id),
                ] : null,
                'ulasan' => $p->ulasan ? [
                    'ulasan_id' => $p->ulasan->ulasan_id,
                    'skor_rating' => (int) $p->ulasan->skor_rating,
                    'teks_ulasan' => $p->ulasan->teks_ulasan,
                    'dikirim_pada' => $p->ulasan->dikirim_pada,
                ] : null,
                'pengguna' => $p->pengguna,
                'pembelajaran' => $p->pembelajaran,
            ];
        });

        // If no course/community filter is specified, also append participants with no enrollments
        if (!$hasCourseFilter) {
            $registeredUserIds = $pendaftarans->pluck('pengguna_id')->unique()->toArray();
            $unregisteredQuery = \App\Models\Pengguna::with(['komunitas'])->aktif()->where('peran', 'peserta')
                ->whereNotIn('pengguna_id', $registeredUserIds);

            if ($request->filled('search')) {
                $search = $request->search;
                $unregisteredQuery->where(function ($q) use ($search) {
                    $q->where('nama_lengkap', 'like', "%{$search}%")
                      ->orWhere('nip', 'like', "%{$search}%");
                });
            }

            $unregistered = $unregisteredQuery->latest('pengguna_id')->get();
            foreach ($unregistered as $u) {
                $komunitasUser = $u->komunitas?->first();
                $namaKomunitas = ($komunitasUser?->nama_komunitas && $komunitasUser->nama_komunitas !== 'BKPSDM')
                    ? $komunitasUser->nama_komunitas
                    : '-';

                $items->push([
                    'pendaftaran_id' => null,
                    'pengguna_id' => $u->pengguna_id,
                    'nama_lengkap' => $u->nama_lengkap,
                    'nip' => $u->nip ?? '-',
                    'jabatan' => $u->jabatan ?? '-',
                    'instansi' => $u->instansi ?? '-',
                    'unit_kerja' => $u->unit_kerja ?? '-',
                    'rumpun_jabatan' => $u->rumpun_jabatan ?? '-',
                    'judul_pembelajaran' => 'Belum terdaftar',
                    'nama_komunitas' => $namaKomunitas,
                    'jenis_pelatihan' => '-',
                    'progres' => 0,
                    'status_pendaftaran' => 'Belum Mulai',
                    'nilai_akhir' => null,
                    'is_kpk' => false,
                    'tanggal_daftar' => null,
                    'tanggal_selesai' => null,
                    'has_sertifikat' => false,
                    'sertifikat' => null,
                    'pengguna' => $u,
                    'pembelajaran' => null,
                ]);
            }
        }

        return $items;
    }

    public function peserta(Request $request)
    {
        $items = $this->getPesertaData($request);
        $total = $items->count();

        $totalAsnAktif = \App\Models\Pengguna::asnAktif()->count();
        $lulusUserIds = $items
            ->filter(fn($item) => in_array($item['status_pendaftaran'] ?? null, ['lulus', 'selesai'], true) || !empty($item['has_sertifikat']))
            ->pluck('pengguna_id')
            ->filter()
            ->unique()
            ->values();

        $asnLulusAtauSertifikat = $lulusUserIds->isEmpty()
            ? 0
            : \App\Models\Pengguna::asnAktif()->whereIn('pengguna_id', $lulusUserIds)->count();

        $progresRataRata = \App\Models\Pengguna::hitungPersentaseProgresAsn($asnLulusAtauSertifikat, $totalAsnAktif);

        // Calculate overall stats for cards
        $stats = [
            'total_peserta' => $total,
            'progres_rata_rata' => $progresRataRata,
            'sertifikat_terbit' => $items->where('has_sertifikat', true)->count(),
            'tingkat_kelulusan' => $total > 0 ? round(($items->where('status_pendaftaran', 'lulus')->count() / $total) * 100) : 0,
        ];

        if ($request->input('per_page') === 'all') {
            return response()->json([
                'message' => 'Laporan Data Peserta',
                'data' => $items,
                'stats' => $stats
            ]);
        }

        $perPage = (int) $request->input('per_page', 20);
        $page = max(1, (int) $request->input('page', 1));
        $lastPage = max(1, (int) ceil($total / $perPage));
        $slice = $items->slice(($page - 1) * $perPage, $perPage)->values();

        return response()->json([
            'message' => 'Laporan Data Peserta',
            'data' => $slice,
            'meta' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
                'from' => $total > 0 ? (($page - 1) * $perPage) + 1 : 0,
                'to' => min($total, $page * $perPage),
            ],
            'stats' => $stats
        ]);
    }

    public function exportPeserta(Request $request)
    {
        $items = $this->getPesertaData($request);

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="laporan_peserta.csv"',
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

        $callback = function () use ($items, $sanitize) {
            $file = fopen('php://output', 'w');
            // Write UTF-8 BOM so Excel opens strings/characters cleanly
            fputs($file, "\xEF\xBB\xBF");

            fputcsv($file, [
                'NIP',
                'Nama Lengkap',
                'Jabatan',
                'Rumpun',
                'Unit Kerja',
                'Pembelajaran',
                'Komunitas',
                'Jenis Pelatihan',
                'Progres (%)',
                'Status',
                'Nilai Akhir',
                'Tanggal Selesai',
                'Nomor Sertifikat'
            ]);

            foreach ($items as $row) {
                fputcsv($file, [
                    $sanitize($row['nip']),
                    $sanitize($row['nama_lengkap']),
                    $sanitize($row['jabatan']),
                    $sanitize($row['rumpun_jabatan']),
                    $sanitize($row['unit_kerja']),
                    $sanitize($row['judul_pembelajaran']),
                    $sanitize($row['nama_komunitas']),
                    $sanitize($row['jenis_pelatihan']),
                    $sanitize($row['progres']),
                    $sanitize($row['status_pendaftaran']),
                    $sanitize($row['nilai_akhir'] !== null ? $row['nilai_akhir'] : '-'),
                    $sanitize($row['tanggal_selesai']),
                    $sanitize($row['sertifikat'] ? $row['sertifikat']['nomor_sertifikat'] : '-'),
                ]);
            }
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    protected function buildUlasanQuery(Request $request)
    {
        $query = \App\Models\UlasanPembelajaran::whereHas('pendaftaran.pengguna', fn($q) => $q->aktif())
            ->with([
                'pendaftaran.pengguna',
                'pendaftaran.pembelajaran.komunitas'
            ]);

        if ($request->filled('komunitas_id')) {
            $query->whereHas('pendaftaran.pembelajaran', function ($q) use ($request) {
                $q->where('komunitas_id', $request->komunitas_id);
            });
        }

        if ($request->filled('pembelajaran_id')) {
            $query->whereHas('pendaftaran', function ($q) use ($request) {
                $q->where('pembelajaran_id', $request->pembelajaran_id);
            });
        }

        if ($request->filled('skor_rating')) {
            $query->where('skor_rating', $request->skor_rating);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('teks_ulasan', 'like', "%{$search}%")
                  ->orWhereHas('pendaftaran.pengguna', function ($qu) use ($search) {
                      $qu->where('nama_lengkap', 'like', "%{$search}%")
                         ->orWhere('nip', 'like', "%{$search}%");
                  })
                  ->orWhereHas('pendaftaran.pembelajaran', function ($qp) use ($search) {
                      $qp->where('judul_pembelajaran', 'like', "%{$search}%");
                  });
            });
        }

        return $query;
    }

    public function ulasan(Request $request)
    {
        $query = $this->buildUlasanQuery($request);

        $totalUlasan = (clone $query)->count();
        $avgRating = $totalUlasan > 0 ? round((float) (clone $query)->avg('skor_rating'), 1) : 0;
        $puasCount = (clone $query)->where('skor_rating', '>=', 4)->count();
        $persenPuas = $totalUlasan > 0 ? round(($puasCount / $totalUlasan) * 100) : 0;

        $distribusiRaw = (clone $query)
            ->selectRaw('skor_rating, COUNT(*) as total')
            ->groupBy('skor_rating')
            ->pluck('total', 'skor_rating');

        $pelatihanTerulas = (clone $query)
            ->join('pendaftaran_pembelajaran', 'ulasan_pembelajaran.pendaftaran_id', '=', 'pendaftaran_pembelajaran.pendaftaran_id')
            ->distinct('pendaftaran_pembelajaran.pembelajaran_id')
            ->count('pendaftaran_pembelajaran.pembelajaran_id');

        $perPage = max(1, min((int) $request->integer('per_page', 15), 100));
        $paginator = $query->orderByDesc('dikirim_pada')->orderByDesc('ulasan_id')->paginate($perPage);

        $items = $paginator->getCollection()->map(function ($u) {
            return [
                'ulasan_id' => $u->ulasan_id,
                'skor_rating' => (int) $u->skor_rating,
                'teks_ulasan' => $u->teks_ulasan,
                'dikirim_pada' => $u->dikirim_pada,
                'peserta' => [
                    'pengguna_id' => $u->pendaftaran?->pengguna?->pengguna_id,
                    'nama_lengkap' => $u->pendaftaran?->pengguna?->nama_lengkap ?? '-',
                    'nip' => $u->pendaftaran?->pengguna?->nip ?? '-',
                    'unit_kerja' => $u->pendaftaran?->pengguna?->unit_kerja ?? '-',
                    'instansi' => $u->pendaftaran?->pengguna?->instansi ?? '-',
                ],
                'pembelajaran' => [
                    'pembelajaran_id' => $u->pendaftaran?->pembelajaran?->pembelajaran_id,
                    'judul_pembelajaran' => $u->pendaftaran?->pembelajaran?->judul_pembelajaran ?? '-',
                    'kategori' => $u->pendaftaran?->pembelajaran?->kategori ?? '-',
                    'nama_komunitas' => $u->pendaftaran?->pembelajaran?->komunitas?->nama_komunitas ?? '-',
                ]
            ];
        })->values();

        return response()->json([
            'message' => 'Data ulasan berhasil diambil',
            'data' => [
                'stats' => [
                    'total_ulasan' => $totalUlasan,
                    'rata_rata_rating' => $avgRating,
                    'persen_puas' => $persenPuas,
                    'pelatihan_terulas' => $pelatihanTerulas,
                    'distribusi' => [
                        5 => (int) ($distribusiRaw[5] ?? 0),
                        4 => (int) ($distribusiRaw[4] ?? 0),
                        3 => (int) ($distribusiRaw[3] ?? 0),
                        2 => (int) ($distribusiRaw[2] ?? 0),
                        1 => (int) ($distribusiRaw[1] ?? 0),
                    ]
                ],
                'ulasan' => $items,
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'from' => $paginator->firstItem() ?? 0,
                    'to' => $paginator->lastItem() ?? 0,
                ],
            ]
        ]);
    }

    public function exportUlasan(Request $request)
    {
        $ulasanItems = $this->buildUlasanQuery($request)
            ->orderByDesc('dikirim_pada')
            ->orderByDesc('ulasan_id')
            ->get();

        $filename = 'laporan_ulasan_' . date('Ymd') . '.csv';
        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Access-Control-Expose-Headers' => 'Content-Disposition',
        ];

        $sanitize = function ($value) {
            if ($value === null) return '';
            $str = (string) $value;
            if (preg_match('/^([=+\-@\t\r])/', $str)) {
                return "'" . $str;
            }
            return $str;
        };

        $callback = function () use ($ulasanItems, $sanitize) {
            $file = fopen('php://output', 'w');
            fputs($file, "\xEF\xBB\xBF");

            fputcsv($file, [
                'No',
                'NIP',
                'Nama Peserta',
                'Unit Kerja',
                'Instansi',
                'Judul Pelatihan',
                'Kategori',
                'Komunitas',
                'Skor Rating',
                'Ulasan / Feedback',
                'Tanggal Ulasan',
            ]);

            foreach ($ulasanItems as $idx => $u) {
                $namaKomunitas = $u->pendaftaran?->pembelajaran?->komunitas?->nama_komunitas ?? '-';
                if (in_array($namaKomunitas, ['BKPSDM', 'Komunitas BKPSDM'], true)) {
                    $namaKomunitas = '-';
                }

                $tanggalUlasan = $u->dikirim_pada
                    ? \Carbon\Carbon::parse($u->dikirim_pada)->format('Y-m-d H:i:s')
                    : '-';

                fputcsv($file, [
                    $idx + 1,
                    $sanitize($u->pendaftaran?->pengguna?->nip ?? '-'),
                    $sanitize($u->pendaftaran?->pengguna?->nama_lengkap ?? '-'),
                    $sanitize($u->pendaftaran?->pengguna?->unit_kerja ?? '-'),
                    $sanitize($u->pendaftaran?->pengguna?->instansi ?? '-'),
                    $sanitize($u->pendaftaran?->pembelajaran?->judul_pembelajaran ?? '-'),
                    $sanitize($u->pendaftaran?->pembelajaran?->kategori ?? '-'),
                    $sanitize($namaKomunitas),
                    (int) $u->skor_rating,
                    $sanitize($u->teks_ulasan ?? '-'),
                    $sanitize($tanggalUlasan),
                ]);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Mendapatkan daftar kursus yang masuk dalam kategori ber-TTE (KPK, Perbendaharaan & BLUD UMUM) beserta statistik peserta lulus
     */
    public function listKpkCourses(Request $request)
    {
        $coursesQuery = \App\Models\Pembelajaran::with(['kategoriKursus', 'komunitas']);

        if ($request->filled('komunitas_id') && $request->komunitas_id !== 'all') {
            $coursesQuery->where('komunitas_id', $request->komunitas_id);
        }

        $courses = $coursesQuery
            ->get()
            ->filter(fn($c) => $c->requiresTteCooldown())
            ->values()
            ->map(function ($c) {
                $baseGraduatedQuery = \App\Models\PendaftaranPembelajaran::where('pembelajaran_id', $c->pembelajaran_id)
                    ->whereIn('status_pendaftaran', ['lulus', 'selesai'])
                    ->whereHas('pengguna', fn($q) => $q->aktif());

                $totalLulus = (clone $baseGraduatedQuery)->count();

                $totalSertifikat = \App\Models\Sertifikat::whereHas('pendaftaran', function ($q) use ($c) {
                    $q->where('pembelajaran_id', $c->pembelajaran_id)
                      ->whereHas('pengguna', fn($qu) => $qu->aktif());
                })->count();

                // Hitung dari basis peserta lulus agar konsisten dengan filter antrean pada exportKpkCertificatesZip
                $totalSignedTte = (clone $baseGraduatedQuery)
                    ->whereHas('sertifikat', function ($q) {
                        $q->where('status_tte', \App\Models\Sertifikat::STATUS_SIGNED);
                    })
                    ->count();

                $totalPendingTte = max(0, $totalLulus - $totalSignedTte);

                $isKpk = (bool) $c->isKpkCourse();
                $isPerbBlud = (bool) $c->isPerbendaharaanOrBludUmumCourse();

                return [
                    'pembelajaran_id' => $c->pembelajaran_id,
                    'komunitas_id' => $c->komunitas_id,
                    'judul_pembelajaran' => $c->judul_pembelajaran,
                    'nama_komunitas' => $c->komunitas?->nama_komunitas ?? '-',
                    'kategori' => $c->kategori,
                    'is_kpk' => $isKpk,
                    'is_tte' => true,
                    'is_perbendaharaan_blud' => $isPerbBlud,
                    'tte_type' => $isKpk ? 'kpk' : ($isPerbBlud ? 'perbendaharaan_blud' : 'other_tte'),
                    'total_lulus' => $totalLulus,
                    'total_sertifikat' => $totalSertifikat,
                    'total_signed_tte' => $totalSignedTte,
                    'total_pending_tte' => $totalPendingTte,
                ];
            });

        return response()->json([
            'message' => 'Daftar kursus kategori ber-TTE (KPK, Perbendaharaan, BLUD) berhasil diambil',
            'data' => $courses
        ]);
    }

    /**
     * Bulk export sertifikat peserta kursus ber-TTE (KPK, Perbendaharaan, BLUD) ke dalam arsip ZIP
     * di mana setiap berkas PDF di dalam ZIP dinamai dengan NIP peserta: {NIP}.pdf (atau {NIP}_sign.pdf).
     * Menerapkan Rule Anti-Repetisi: Default hanya mengekspor sertifikat yang belum ber-TTE resmi (status_tte != signed).
     */
    public function exportKpkCertificatesZip(Request $request)
    {
        @ini_set('max_execution_time', 300);
        @ini_set('memory_limit', '512M');

        $pembelajaranId = $request->input('pembelajaran_id');
        $komunitasId = $request->input('komunitas_id');
        $useSignedSuffix = $request->boolean('signed')
            || in_array($request->input('format'), ['sign', 'nip_sign', 'signed', 'nip_signed'], true);
        $scope = $request->input('scope', 'pending_tte'); // 'pending_tte' (hanya belum TTE) atau 'all' (semua peserta lulus)

        $query = \App\Models\PendaftaranPembelajaran::whereHas('pengguna', fn($q) => $q->aktif())
            ->with([
                'pengguna',
                'pembelajaran.kategoriKursus',
                'pembelajaran.pembelajaranJp',
                'pembelajaran.komunitas',
                'pembelajaran.moduls',
                'sertifikat'
            ])->whereIn('status_pendaftaran', ['lulus', 'selesai']);

        if ($pembelajaranId && $pembelajaranId !== 'all') {
            $query->where('pembelajaran_id', $pembelajaranId);
        }

        if ($komunitasId && $komunitasId !== 'all') {
            $query->whereHas('pembelajaran', function ($q) use ($komunitasId) {
                $q->where('komunitas_id', $komunitasId);
            });
        }

        // Rule Anti-Repetisi: kecualikan peserta yang sudah memiliki sertifikat ber-TTE resmi (termasuk status_tte NULL)
        if ($scope !== 'all') {
            $query->whereDoesntHave('sertifikat', function ($sq) {
                $sq->where('status_tte', \App\Models\Sertifikat::STATUS_SIGNED);
            });
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->whereHas('pengguna', function ($q) use ($search) {
                $q->aktif()->where(function ($sub) use ($search) {
                    $sub->where('nama_lengkap', 'like', "%{$search}%")
                        ->orWhere('nip', 'like', "%{$search}%");
                });
            });
        }

        // Urutan kronologis deterministik dengan tie-breaker PK agar slice antar batch tidak bergeser bila ada lulusan baru
        $pendaftarans = $query
            ->orderByRaw('diselesaikan_pada IS NULL ASC')
            ->orderBy('diselesaikan_pada', 'asc')
            ->orderBy('pendaftaran_id', 'asc')
            ->get()
            ->filter(function ($p) {
                return $p->pembelajaran && $p->pembelajaran->requiresTteCooldown();
            })
            ->values();

        $totalRecords = $pendaftarans->count();

        if ($totalRecords === 0) {
            $message = $scope !== 'all'
                ? 'Seluruh sertifikat peserta pada kursus ber-TTE yang dipilih telah memiliki tanda tangan elektronik (TTE) resmi B-Sign. Tidak ada berkas baru yang perlu diekspor untuk pengajuan TTE.'
                : 'Tidak ditemukan peserta lulus dengan sertifikat pada kursus ber-TTE yang dipilih.';

            return response()->json([
                'message' => $message,
                'total_exported' => 0,
                'scope' => $scope,
            ], 422);
        }

        $batchSize = max(1, min(100, (int)$request->input('batch_size', self::DEFAULT_EXPORT_BATCH_SIZE)));
        $totalBatches = (int)ceil($totalRecords / $batchSize);
        $batchParam = $request->input('batch_number', 1);

        $isAll = strtolower(trim((string)$batchParam)) === 'all';
        $batchNumber = 1;

        if (!$isAll) {
            $batchNumber = max(1, min($totalBatches, (int)$batchParam));
            $offset = ($batchNumber - 1) * $batchSize;
            $pendaftarans = $pendaftarans->slice($offset, $batchSize)->values();
        }

        $certService = app(\App\Services\CertificateService::class);
        $courseSlug = $pembelajaranId && $pembelajaranId !== 'all' 
            ? 'Kursus_' . $pembelajaranId 
            : ($komunitasId && $komunitasId !== 'all' ? 'Komunitas_' . $komunitasId : 'Semua_Kursus');

        // Tentukan prefix nama ZIP berdasarkan tipe kursus/komunitas target
        $typePrefix = 'Sertifikat_TTE_';
        if ($pembelajaranId && $pembelajaranId !== 'all') {
            $targetCourse = \App\Models\Pembelajaran::with('komunitas')->find($pembelajaranId);
            if ($targetCourse) {
                if ($targetCourse->isKpkCourse()) {
                    $typePrefix = 'Sertifikat_KPK_';
                } elseif (str_contains(strtoupper($targetCourse->komunitas?->nama_komunitas ?? ''), 'PERBENDAHARAAN')) {
                    $typePrefix = 'Sertifikat_Perbendaharaan_';
                } elseif (str_contains(strtoupper($targetCourse->komunitas?->nama_komunitas ?? ''), 'BLUD') || str_contains(strtoupper($targetCourse->komunitas?->nama_komunitas ?? ''), 'BADAN LAYANAN UMUM DAERAH')) {
                    $typePrefix = 'Sertifikat_BLUD_';
                }
            }
        } elseif ($komunitasId && $komunitasId !== 'all') {
            $targetKom = \App\Models\Komunitas::find($komunitasId);
            if ($targetKom) {
                if (str_contains(strtoupper($targetKom->nama_komunitas), 'PERBENDAHARAAN')) {
                    $typePrefix = 'Sertifikat_Perbendaharaan_';
                } elseif (str_contains(strtoupper($targetKom->nama_komunitas), 'BLUD') || str_contains(strtoupper($targetKom->nama_komunitas), 'BADAN LAYANAN UMUM DAERAH')) {
                    $typePrefix = 'Sertifikat_BLUD_';
                }
            }
        }
        
        if ($isAll || $totalBatches <= 1) {
            $zipFileName = $typePrefix . $courseSlug . '_' . date('Ymd_His') . '.zip';
        } else {
            $zipFileName = $typePrefix . $courseSlug . '_Batch_' . $batchNumber . '_dari_' . $totalBatches . '_' . date('Ymd_His') . '.zip';
        }
        $zipPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $zipFileName;

        if (!class_exists(\ZipArchive::class)) {
            return response()->json([
                'message' => 'Ekstensi PHP Zip (ZipArchive) belum aktif di server. Silakan aktifkan ekstensi zip pada php.ini dan restart server.',
            ], 500);
        }

        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return response()->json(['message' => 'Gagal menginisialisasi berkas ZIP pada server.'], 500);
        }

        $usedFilenames = [];
        $totalExported = 0;
        $renderedCount = 0;
        $exportedPendingIds = [];
        $exportedAllIds = [];
        $zipClosed = false;
        $isMultiCourseExport = (!$pembelajaranId || $pembelajaranId === 'all');

        try {
            foreach ($pendaftarans as $pendaftaran) {
                $sertifikat = $pendaftaran->sertifikat;
                if (!$sertifikat) {
                    $user = $pendaftaran->pengguna;
                    $pemb = $pendaftaran->pembelajaran;
                    $jpDet = $pemb?->pembelajaranJp ? $pemb->pembelajaranJp->first() : null;
                    $jpVal = $jpDet && $jpDet->jp_final ? (float)$jpDet->jp_final : 0;
                    $tanggalTerbit = $pendaftaran->diselesaikan_pada
                        ? \Carbon\Carbon::parse($pendaftaran->diselesaikan_pada)
                        : now();

                    $sertifikat = DB::transaction(function() use ($pendaftaran, $certService, $user, $jpVal, $tanggalTerbit) {
                        $existing = \App\Models\Sertifikat::where('pendaftaran_id', $pendaftaran->pendaftaran_id)->lockForUpdate()->first();
                        if ($existing) {
                            return $existing;
                        }

                        $nomor = $certService->generateNomorSertifikat(now());
                        $verificationCode = $certService->generateVerificationCode();

                        return \App\Models\Sertifikat::create([
                            'pendaftaran_id' => $pendaftaran->pendaftaran_id,
                            'nomor_sertifikat' => $nomor,
                            'verification_code' => $verificationCode,
                            'nama_lengkap_snapshot' => $user->nama_lengkap ?? 'Peserta',
                            'nip_snapshot' => $user->nip ?? '-',
                            'unit_kerja_snapshot' => $user->unit_kerja ?? 'Pemerintah Kabupaten Buleleng',
                            'jp_snapshot' => $jpVal,
                            'status_tte' => \App\Models\Sertifikat::STATUS_DRAFT_READY,
                            'tersedia_untuk_peserta_pada' => $tanggalTerbit->copy()->addDays(\App\Services\KpkCertificateCooldown::COOLDOWN_DAYS),
                            'tanggal_terbit' => $tanggalTerbit,
                            'tautan_berkas' => '-'
                        ]);
                    });
                    $sertifikat->setRelation('pendaftaran', $pendaftaran);
                }

                $filename = $certService->getCertificateFilename($sertifikat, $useSignedSuffix);
                $targetCourseId = $pendaftaran->pembelajaran_id;
                $courseFolderPrefix = $isMultiCourseExport ? "pembelajaran_{$targetCourseId}/" : "";
                $uniqueFileKey = $courseFolderPrefix . $filename;

                if (isset($usedFilenames[$uniqueFileKey])) {
                    $usedFilenames[$uniqueFileKey]++;
                    $ext = pathinfo($filename, PATHINFO_EXTENSION);
                    $base = pathinfo($filename, PATHINFO_FILENAME);
                    $filename = "{$base}_{$usedFilenames[$uniqueFileKey]}.{$ext}";
                } else {
                    $usedFilenames[$uniqueFileKey] = 1;
                }

                $entryZipPath = $courseFolderPrefix . $filename;

                $diskPath = $certService->getCertificateStoragePath($sertifikat);
                $didRender = false;

                if ($sertifikat->status_tte !== \App\Models\Sertifikat::STATUS_SIGNED) {
                    if (!$diskPath || !file_exists($diskPath) || $certService->isDraftOutdated($sertifikat, $diskPath)) {
                        $didRender = true;
                        try {
                            $certService->generateAndStoreDraftPdf($sertifikat);
                            $diskPath = $certService->getCertificateStoragePath($sertifikat);
                        } catch (\Throwable $e) {
                            // Fallback render on-the-fly di bawah
                        }
                    }
                }

                $addedToZip = false;
                if ($diskPath && file_exists($diskPath)) {
                    $addedToZip = $zip->addFile($diskPath, $entryZipPath);
                } else {
                    $didRender = true;
                    try {
                        $certService->generateAndStoreDraftPdf($sertifikat);
                        $newDiskPath = $certService->getCertificateStoragePath($sertifikat);
                        if ($newDiskPath && file_exists($newDiskPath)) {
                            $addedToZip = $zip->addFile($newDiskPath, $entryZipPath);
                        } else {
                            $pdfDom = $certService->renderPdf($sertifikat);
                            $addedToZip = $zip->addFromString($entryZipPath, $pdfDom->output());
                            unset($pdfDom);
                        }
                    } catch (\Throwable $e) {
                        $pdfDom = $certService->renderPdf($sertifikat);
                        $addedToZip = $zip->addFromString($entryZipPath, $pdfDom->output());
                        unset($pdfDom);
                    }
                }

                if (!$addedToZip) {
                    throw new \RuntimeException("Gagal menambahkan berkas {$entryZipPath} ke arsip ZIP.");
                }

                $zip->setCompressionName($entryZipPath, \ZipArchive::CM_STORE);
                $totalExported++;
                $exportedAllIds[] = $sertifikat->sertifikat_id;
                if ($sertifikat->status_tte !== \App\Models\Sertifikat::STATUS_SIGNED) {
                    $exportedPendingIds[] = $sertifikat->sertifikat_id;
                }

                if ($didRender) {
                    $renderedCount++;
                    if ($renderedCount % 5 === 0) {
                        gc_collect_cycles();
                    }
                }
            }

            $closed = $zip->close();
            $zipClosed = true;

            if (!$closed || !file_exists($zipPath) || filesize($zipPath) === 0) {
                throw new \RuntimeException('Gagal menyimpan berkas arsip ZIP pada server.');
            }
        } catch (\Throwable $e) {
            if (!$zipClosed) {
                try {
                    @$zip->close();
                } catch (\Throwable $ignored) {
                    // ignore
                }
            }
            if (file_exists($zipPath)) {
                @unlink($zipPath);
            }
            throw $e;
        }

        // Mutasi status TTE dijalankan secara massal hanya setelah ZIP dipastikan utuh
        $now = now();
        if (!empty($exportedPendingIds)) {
            \App\Models\Sertifikat::whereIn('sertifikat_id', $exportedPendingIds)->update([
                'diekspor_tte_pada' => $now,
                'status_tte' => \App\Models\Sertifikat::STATUS_EXPORTED_FOR_TTE,
            ]);
        }
        $exportedSignedIds = array_values(array_diff($exportedAllIds, $exportedPendingIds));
        if (!empty($exportedSignedIds)) {
            \App\Models\Sertifikat::whereIn('sertifikat_id', $exportedSignedIds)->update([
                'diekspor_tte_pada' => $now,
            ]);
        }

        return response()->download($zipPath, $zipFileName, [
            'Content-Type' => 'application/zip',
            'X-Total-Exported' => $totalExported,
            'X-Batch-Number' => $isAll ? 'all' : $batchNumber,
            'X-Total-Batches' => $totalBatches,
            'X-Total-Records' => $totalRecords,
            'Access-Control-Expose-Headers' => 'Content-Disposition, X-Total-Exported, X-Batch-Number, X-Total-Batches, X-Total-Records',
        ])->deleteFileAfterSend(true);
    }

    /**
     * Mendapatkan daftar kursus untuk seleksi target impor sertifikat TTE (Pelatihan KPK, Perbendaharaan & BLUD UMUM)
     */
    public function listCoursesForImport()
    {
        $courses = \App\Models\Pembelajaran::with(['kategoriKursus', 'komunitas'])
            ->get()
            ->filter(fn($c) => $c->requiresTteCooldown())
            ->values()
            ->map(function ($c) {
                return [
                    'pembelajaran_id' => $c->pembelajaran_id,
                    'judul_pembelajaran' => $c->judul_pembelajaran,
                    'nama_komunitas' => $c->komunitas?->nama_komunitas ?? '-',
                    'is_kpk' => (bool) $c->isKpkCourse(),
                    'is_tte' => true,
                    'is_perbendaharaan_blud' => (bool) $c->isPerbendaharaanOrBludUmumCourse(),
                    'tte_type' => $c->isKpkCourse() ? 'kpk' : 'perbendaharaan_blud',
                    'total_lulus' => \App\Models\PendaftaranPembelajaran::where('pembelajaran_id', $c->pembelajaran_id)
                        ->whereIn('status_pendaftaran', ['lulus', 'selesai'])
                        ->whereHas('pengguna', fn($q) => $q->aktif())
                        ->count(),
                ];
            });

        return response()->json([
            'message' => 'Daftar kursus untuk impor TTE berhasil diambil',
            'data' => $courses
        ]);
    }

    /**
     * Mendapatkan daftar NIP dan nama peserta pada kursus tertentu untuk pencocokan berkas di form impor
     */
    public function getCourseParticipantsForImport($pembelajaranId)
    {
        $pembelajaran = \App\Models\Pembelajaran::findOrFail($pembelajaranId);

        $pendaftarans = \App\Models\PendaftaranPembelajaran::with(['pengguna', 'sertifikat'])
            ->where('pembelajaran_id', $pembelajaranId)
            ->whereIn('status_pendaftaran', ['lulus', 'selesai'])
            ->whereHas('pengguna', fn($q) => $q->aktif())
            ->get();

        $participants = $pendaftarans->map(function ($p) {
            $nip = trim((string)($p->pengguna?->nip ?? $p->sertifikat?->nip_snapshot ?? ''));
            $cleanNip = preg_replace('/[^0-9A-Za-z_-]/', '', $nip);

            return [
                'pendaftaran_id' => $p->pendaftaran_id,
                'pengguna_id' => $p->pengguna?->pengguna_id,
                'nip' => $nip,
                'clean_nip' => $cleanNip,
                'nama_lengkap' => $p->pengguna?->nama_lengkap ?? $p->sertifikat?->nama_lengkap_snapshot ?? 'Peserta',
                'status_pendaftaran' => $p->status_pendaftaran,
                'status_tte' => $p->sertifikat?->status_tte ?? 'draft_ready',
                'sertifikat_id' => $p->sertifikat?->sertifikat_id,
                'nomor_sertifikat' => $p->sertifikat?->nomor_sertifikat,
            ];
        })->filter(fn($p) => !empty($p['clean_nip']) && $p['clean_nip'] !== '-')->values();

        return response()->json([
            'message' => 'Daftar peserta untuk pencocokan NIP berhasil diambil',
            'data' => [
                'pembelajaran_id' => $pembelajaran->pembelajaran_id,
                'judul_pembelajaran' => $pembelajaran->judul_pembelajaran,
                'total_peserta_lulus' => $participants->count(),
                'participants' => $participants,
            ]
        ]);
    }

    /**
     * Endpoint penerimaan berkas ZIP atau Multi-PDF hasil TTE B-Sign eksternal
     */
    public function importTte(Request $request)
    {
        $maxFiles = \App\Services\CertificateService::MAX_IMPORT_FILES;
        $request->validate([
            'pembelajaran_id' => 'required|exists:pembelajaran,pembelajaran_id',
            'file_zip' => 'nullable|file|mimes:zip|max:102400',
            'files' => "nullable|array|max:{$maxFiles}",
            'files.*' => 'file|mimes:pdf|max:10240',
        ], [
            'files.max' => "Maksimal {$maxFiles} file sertifikat PDF dalam satu kali proses impor.",
        ]);

        if (!$request->hasFile('file_zip') && !$request->hasFile('files')) {
            return response()->json([
                'message' => 'Silakan pilih berkas arsip .ZIP atau kumpulan berkas .PDF ber-TTE untuk diunggah.'
            ], 422);
        }

        $pembelajaranId = (int)$request->input('pembelajaran_id');
        $adminId = $request->user()?->pengguna_id;
        $input = $request->hasFile('file_zip') ? $request->file('file_zip') : $request->file('files');

        $certService = app(\App\Services\CertificateService::class);
        $result = $certService->importSignedZipOrFiles($pembelajaranId, $input, $adminId);

        return response()->json($result);
    }

    /**
     * Laporan Aduan Teknis dari Peserta dan Admin Komunitas
     */
    public function laporanTeknis(Request $request)
    {
        $query = \App\Models\HelpTiket::whereHas('pengguna', fn($q) => $q->aktif())
            ->with([
                'pengguna' => function ($q) {
                    $q->with(['adminKomunitas.komunitas', 'daftarPeran']);
                },
                'penangan'
            ]);

        // Filter status tiket
        if ($request->filled('status')) {
            $status = strtolower($request->status);
            if (in_array($status, ['terbuka', 'diproses', 'selesai'])) {
                $query->where('status', $status);
            }
        }

        // Filter tipe pelapor (peserta / admin_komunitas)
        if ($request->filled('role')) {
            $role = strtolower($request->role);
            if ($role === 'admin_komunitas') {
                $query->whereHas('pengguna', function ($qu) {
                    $qu->where('peran', 'admin_komunitas')
                       ->orWhereHas('adminKomunitas')
                       ->orWhereHas('daftarPeran', function ($qp) {
                           $qp->where('peran', 'admin_komunitas');
                       });
                });
            } elseif ($role === 'peserta') {
                $query->whereHas('pengguna', function ($qu) {
                    $qu->where(function ($sub) {
                        $sub->where('peran', 'peserta')
                            ->orWhereNull('peran');
                    })->whereDoesntHave('adminKomunitas')
                      ->whereDoesntHave('daftarPeran', function ($qp) {
                          $qp->where('peran', 'admin_komunitas');
                      });
                });
            }
        }

        // Pencarian kata kunci
        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('subjek', 'like', "%{$search}%")
                  ->orWhere('deskripsi', 'like', "%{$search}%")
                  ->orWhereHas('pengguna', function ($qu) use ($search) {
                      $qu->where('nama_lengkap', 'like', "%{$search}%")
                         ->orWhere('nip', 'like', "%{$search}%");
                  });
            });
        }

        // Filter tanggal
        if ($request->filled('tanggal_mulai')) {
            $query->whereDate('dibuat_pada', '>=', $request->tanggal_mulai);
        }
        if ($request->filled('tanggal_selesai')) {
            $query->whereDate('dibuat_pada', '<=', $request->tanggal_selesai);
        }

        // Hitung statistik keseluruhan
        $totalAduan = (clone $query)->count();
        $totalTerbuka = (clone $query)->where('status', 'terbuka')->count();
        $totalDiproses = (clone $query)->where('status', 'diproses')->count();
        $totalSelesai = (clone $query)->where('status', 'selesai')->count();

        // Hitung berdasarkan asal pelapor
        $dariAdminKomunitas = (clone $query)->whereHas('pengguna', function ($qu) {
            $qu->where('peran', 'admin_komunitas')
               ->orWhereHas('adminKomunitas')
               ->orWhereHas('daftarPeran', function ($qp) {
                   $qp->where('peran', 'admin_komunitas');
               });
        })->count();
        $dariPeserta = max(0, $totalAduan - $dariAdminKomunitas);

        $perPage = max(1, min((int) $request->integer('per_page', 10), 100));
        $paginator = $query->orderByDesc('dibuat_pada')->paginate($perPage);

        $items = $paginator->getCollection()->map(function ($tiket) {
            $pengguna = $tiket->pengguna;
            
            // Evaluasi role pelapor
            $isAdminKomunitas = false;
            $namaKomunitas = null;
            if ($pengguna) {
                if ($pengguna->adminKomunitas) {
                    $isAdminKomunitas = true;
                    $namaKomunitas = $pengguna->adminKomunitas->komunitas?->nama_komunitas;
                } elseif ($pengguna->peran === 'admin_komunitas') {
                    $isAdminKomunitas = true;
                } elseif ($pengguna->relationLoaded('daftarPeran') && $pengguna->daftarPeran->contains('peran', 'admin_komunitas')) {
                    $isAdminKomunitas = true;
                }
            }

            return [
                'help_tiket_id' => $tiket->help_tiket_id,
                'subjek' => $tiket->subjek,
                'deskripsi' => $tiket->deskripsi,
                'status' => $tiket->status,
                'dibuat_pada' => $tiket->dibuat_pada ? \Carbon\Carbon::parse($tiket->dibuat_pada)->toIso8601String() : null,
                'diselesaikan_pada' => $tiket->diselesaikan_pada ? \Carbon\Carbon::parse($tiket->diselesaikan_pada)->toIso8601String() : null,
                'pelapor' => [
                    'pengguna_id' => $pengguna?->pengguna_id,
                    'nama_lengkap' => $pengguna?->nama_lengkap ?? 'Pengguna Tidak Diketahui',
                    'nip' => $pengguna?->nip ?? '-',
                    'email' => $pengguna?->email ?? '-',
                    'unit_kerja' => $pengguna?->unit_kerja ?? $pengguna?->instansi ?? '-',
                    'tipe_pelapor' => $isAdminKomunitas ? 'admin_komunitas' : 'peserta',
                    'tipe_pelapor_label' => $isAdminKomunitas ? 'Admin Komunitas' : 'Peserta',
                    'nama_komunitas' => $namaKomunitas ?: '-',
                ],
                'penangan' => $tiket->penangan ? [
                    'pengguna_id' => $tiket->penangan->pengguna_id,
                    'nama_lengkap' => $tiket->penangan->nama_lengkap,
                    'nip' => $tiket->penangan->nip,
                ] : null,
            ];
        });

        return response()->json([
            'message' => 'Daftar Laporan Aduan Teknis',
            'data' => [
                'data' => $items,
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
            'stats' => [
                'total_aduan' => $totalAduan,
                'terbuka' => $totalTerbuka,
                'diproses' => $totalDiproses,
                'selesai' => $totalSelesai,
                'dari_peserta' => $dariPeserta,
                'dari_admin_komunitas' => $dariAdminKomunitas,
            ]
        ]);
    }

    /**
     * Update status tindak lanjut aduan teknis oleh Admin BKPSDM
     */
    public function updateStatusTeknis(Request $request, string $id)
    {
        $request->validate([
            'status' => 'required|in:terbuka,diproses,selesai'
        ]);

        $tiket = \App\Models\HelpTiket::findOrFail($id);
        $status = strtolower($request->status);

        $tiket->update([
            'status' => $status,
            'ditangani_oleh_pengguna_id' => $request->user()?->pengguna_id,
            'diselesaikan_pada' => $status === 'selesai' ? now() : null,
        ]);

        $tiket->load(['pengguna' => fn($q) => $q->withTrashed(), 'penangan']);

        return response()->json([
            'message' => 'Status aduan teknis berhasil diperbarui',
            'data' => $tiket
        ]);
    }
}
