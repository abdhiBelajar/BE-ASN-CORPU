<?php

namespace App\Http\Controllers\Api\AdminBkpsdm;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LaporanController extends Controller
{
    /**
     * Helper method to get formatted and filtered peserta data
     */
    protected function getPesertaData(Request $request)
    {
        $hasCourseFilter = $request->filled('pembelajaran_id') || $request->filled('komunitas_id') || $request->filled('status_sertifikat');

        $pendaftaranQuery = \App\Models\PendaftaranPembelajaran::with([
            'pengguna.komunitas',
            'pembelajaran.komunitas',
            'pembelajaran.kategoriKursus',
            'sertifikat',
            'ulasan'
        ]);

        if ($request->filled('search')) {
            $search = $request->search;
            $pendaftaranQuery->whereHas('pengguna', function ($q) use ($search) {
                $q->where('nama_lengkap', 'like', "%{$search}%")
                  ->orWhere('nip', 'like', "%{$search}%");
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

        $items = $pendaftarans->map(function ($p) {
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
                'is_kpk' => (bool) ($p->pembelajaran ? $p->pembelajaran->isKpkCourse() : false),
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
            $unregisteredQuery = \App\Models\Pengguna::with(['komunitas'])->where('peran', 'peserta')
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

        // Calculate overall stats for cards
        $stats = [
            'total_peserta' => $total,
            'progres_rata_rata' => $total > 0 ? round($items->avg('progres')) : 0,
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
                    $sanitize($row['tanggal_selesai']),
                    $sanitize($row['sertifikat'] ? $row['sertifikat']['nomor_sertifikat'] : '-'),
                ]);
            }
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function ulasan(Request $request)
    {
        $query = \App\Models\UlasanPembelajaran::with([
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

        $allUlasan = $query->latest('dikirim_pada')->get();

        $totalUlasan = $allUlasan->count();
        $avgRating = $totalUlasan > 0 ? round($allUlasan->avg('skor_rating'), 1) : 0;
        $puasCount = $allUlasan->where('skor_rating', '>=', 4)->count();
        $persenPuas = $totalUlasan > 0 ? round(($puasCount / $totalUlasan) * 100) : 0;

        $items = $allUlasan->map(function ($u) {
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
        });

        return response()->json([
            'message' => 'Data ulasan berhasil diambil',
            'data' => [
                'stats' => [
                    'total_ulasan' => $totalUlasan,
                    'rata_rata_rating' => $avgRating,
                    'persen_puas' => $persenPuas,
                    'distribusi' => [
                        5 => $allUlasan->where('skor_rating', 5)->count(),
                        4 => $allUlasan->where('skor_rating', 4)->count(),
                        3 => $allUlasan->where('skor_rating', 3)->count(),
                        2 => $allUlasan->where('skor_rating', 2)->count(),
                        1 => $allUlasan->where('skor_rating', 1)->count(),
                    ]
                ],
                'ulasan' => $items
            ]
        ]);
    }

    /**
     * Mendapatkan daftar kursus yang masuk dalam kategori KPK beserta statistik peserta lulus
     */
    public function listKpkCourses()
    {
        $courses = \App\Models\Pembelajaran::with(['kategoriKursus', 'komunitas'])
            ->get()
            ->filter(fn($c) => $c->isKpkCourse())
            ->values()
            ->map(function ($c) {
                $totalLulus = \App\Models\PendaftaranPembelajaran::where('pembelajaran_id', $c->pembelajaran_id)
                    ->whereIn('status_pendaftaran', ['lulus', 'selesai'])
                    ->count();

                $totalSertifikat = \App\Models\Sertifikat::whereHas('pendaftaran', function ($q) use ($c) {
                    $q->where('pembelajaran_id', $c->pembelajaran_id);
                })->count();

                // Sertifikat yang sudah ber-TTE resmi B-Sign (signed)
                $totalSignedTte = \App\Models\Sertifikat::whereHas('pendaftaran', function ($q) use ($c) {
                    $q->where('pembelajaran_id', $c->pembelajaran_id);
                })->where('status_tte', \App\Models\Sertifikat::STATUS_SIGNED)->count();

                // Peserta lulus yang belum memiliki sertifikat TTE resmi (antrean ekspor TTE B-Sign)
                $totalPendingTte = max(0, $totalLulus - $totalSignedTte);

                return [
                    'pembelajaran_id' => $c->pembelajaran_id,
                    'judul_pembelajaran' => $c->judul_pembelajaran,
                    'nama_komunitas' => $c->komunitas?->nama_komunitas ?? '-',
                    'kategori' => $c->kategori,
                    'total_lulus' => $totalLulus,
                    'total_sertifikat' => $totalSertifikat,
                    'total_signed_tte' => $totalSignedTte,
                    'total_pending_tte' => $totalPendingTte,
                ];
            });

        return response()->json([
            'message' => 'Daftar kursus kategori KPK berhasil diambil',
            'data' => $courses
        ]);
    }

    /**
     * Bulk export sertifikat peserta kursus KPK ke dalam arsip ZIP
     * di mana setiap berkas PDF di dalam ZIP dinamai dengan NIP peserta: {NIP}.pdf (atau {NIP}_sign.pdf).
     * Menerapkan Rule Anti-Repetisi: Default hanya mengekspor sertifikat yang belum ber-TTE resmi (status_tte != signed).
     */
    public function exportKpkCertificatesZip(Request $request)
    {
        @ini_set('max_execution_time', 300);
        @ini_set('memory_limit', '512M');

        $pembelajaranId = $request->input('pembelajaran_id');
        $useSignedSuffix = $request->boolean('signed')
            || in_array($request->input('format'), ['sign', 'nip_sign', 'signed', 'nip_signed'], true);
        $scope = $request->input('scope', 'pending_tte'); // 'pending_tte' (hanya belum TTE) atau 'all' (semua peserta lulus)

        $query = \App\Models\PendaftaranPembelajaran::with([
            'pengguna',
            'pembelajaran.kategoriKursus',
            'pembelajaran.pembelajaranJp',
            'pembelajaran.komunitas',
            'sertifikat'
        ])->whereIn('status_pendaftaran', ['lulus', 'selesai']);

        if ($pembelajaranId && $pembelajaranId !== 'all') {
            $query->where('pembelajaran_id', $pembelajaranId);
        }

        // Rule Anti-Repetisi: Jika scope !== 'all', kecualikan sertifikat yang telah berstatus signed TTE
        if ($scope !== 'all') {
            $query->where(function ($q) {
                $q->whereDoesntHave('sertifikat')
                  ->orWhereHas('sertifikat', function ($sq) {
                      $sq->where('status_tte', '!=', \App\Models\Sertifikat::STATUS_SIGNED);
                  });
            });
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->whereHas('pengguna', function ($q) use ($search) {
                $q->where('nama_lengkap', 'like', "%{$search}%")
                  ->orWhere('nip', 'like', "%{$search}%");
            });
        }

        $pendaftarans = $query->latest('diselesaikan_pada')->get()->filter(function ($p) {
            return $p->pembelajaran && $p->pembelajaran->isKpkCourse();
        })->values();

        $totalRecords = $pendaftarans->count();

        if ($totalRecords === 0) {
            $message = $scope !== 'all'
                ? 'Seluruh sertifikat peserta pada kursus KPK yang dipilih telah memiliki tanda tangan elektronik (TTE) resmi B-Sign. Tidak ada berkas baru yang perlu diekspor untuk pengajuan TTE.'
                : 'Tidak ditemukan peserta lulus dengan sertifikat pada kursus KPK yang dipilih.';

            return response()->json([
                'message' => $message,
                'total_exported' => 0,
                'scope' => $scope,
            ], 422);
        }

        // Rule Pembagian Batch Ekspor: per 10 sertifikat agar ekspor ringan di server & praktis untuk antrean B-Sign
        $batchSize = max(1, min(100, (int)$request->input('batch_size', 10)));
        $totalBatches = (int)ceil($totalRecords / $batchSize);
        $batchParam = $request->input('batch_number', 1);

        $isAll = ($batchParam === 'all');
        $batchNumber = 1;

        if (!$isAll) {
            $batchNumber = max(1, min($totalBatches, (int)$batchParam));
            $offset = ($batchNumber - 1) * $batchSize;
            $pendaftarans = $pendaftarans->slice($offset, $batchSize)->values();
        }

        $certService = app(\App\Services\CertificateService::class);
        $courseSlug = $pembelajaranId && $pembelajaranId !== 'all' ? 'Kursus_' . $pembelajaranId : 'Semua_Kursus';
        
        if ($isAll || $totalBatches <= 1) {
            $zipFileName = 'Sertifikat_KPK_' . $courseSlug . '_' . date('Ymd_His') . '.zip';
        } else {
            $zipFileName = 'Sertifikat_KPK_' . $courseSlug . '_Batch_' . $batchNumber . '_dari_' . $totalBatches . '_' . date('Ymd_His') . '.zip';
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
        $isMultiCourseExport = (!$pembelajaranId || $pembelajaranId === 'all');

        foreach ($pendaftarans as $pendaftaran) {
            $sertifikat = $pendaftaran->sertifikat;
            if (!$sertifikat) {
                $user = $pendaftaran->pengguna;
                $pemb = $pendaftaran->pembelajaran;
                $jpDet = $pemb?->pembelajaranJp ? $pemb->pembelajaranJp->first() : null;
                $jpVal = $jpDet && $jpDet->jp_final ? (float)$jpDet->jp_final : 0;

                $sertifikat = DB::transaction(function() use ($pendaftaran, $certService, $user, $jpVal) {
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
                        'tanggal_terbit' => $pendaftaran->diselesaikan_pada ?? now(),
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

            // Utamakan membaca langsung berkas draft/signed yang sudah siap di disk private
            $diskPath = $certService->getCertificateStoragePath($sertifikat);

            // Proteksi kompresi & template update: Jika berkas draft belum siap atau outdated, regenerate otomatis
            if ($sertifikat->status_tte !== \App\Models\Sertifikat::STATUS_SIGNED) {
                if (!$diskPath || !file_exists($diskPath) || $certService->isDraftOutdated($sertifikat, $diskPath)) {
                    try {
                        $certService->generateAndStoreDraftPdf($sertifikat);
                        $diskPath = $certService->getCertificateStoragePath($sertifikat);
                    } catch (\Throwable $e) {
                        // Fallback render on-the-fly di bawah
                    }
                }
            }

            if ($diskPath && file_exists($diskPath)) {
                $zip->addFile($diskPath, $entryZipPath);
            } else {
                // Fallback render & simpan ke private disk sekaligus
                try {
                    $certService->generateAndStoreDraftPdf($sertifikat);
                    $newDiskPath = $certService->getCertificateStoragePath($sertifikat);
                    if ($newDiskPath && file_exists($newDiskPath)) {
                        $zip->addFile($newDiskPath, $entryZipPath);
                    } else {
                        $pdfDom = $certService->renderPdf($sertifikat);
                        $zip->addFromString($entryZipPath, $pdfDom->output());
                    }
                } catch (\Throwable $e) {
                    $pdfDom = $certService->renderPdf($sertifikat);
                    $zip->addFromString($entryZipPath, $pdfDom->output());
                }
            }

            // Update status state machine: exported_for_tte (jika belum berstatus signed)
            if ($sertifikat->status_tte !== \App\Models\Sertifikat::STATUS_SIGNED) {
                $sertifikat->update([
                    'diekspor_tte_pada' => now(),
                    'status_tte' => \App\Models\Sertifikat::STATUS_EXPORTED_FOR_TTE
                ]);
            } else {
                $sertifikat->update(['diekspor_tte_pada' => now()]);
            }

            $zip->setCompressionName($entryZipPath, \ZipArchive::CM_STORE);
            $totalExported++;
        }

        $zip->close();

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
     * Mendapatkan daftar kursus untuk seleksi target impor sertifikat TTE (Khusus Pelatihan KPK)
     */
    public function listCoursesForImport()
    {
        $courses = \App\Models\Pembelajaran::with(['kategoriKursus', 'komunitas'])
            ->get()
            ->filter(fn($c) => $c->isKpkCourse())
            ->values()
            ->map(function ($c) {
                return [
                    'pembelajaran_id' => $c->pembelajaran_id,
                    'judul_pembelajaran' => $c->judul_pembelajaran,
                    'nama_komunitas' => $c->komunitas?->nama_komunitas ?? '-',
                    'is_kpk' => true,
                    'total_lulus' => \App\Models\PendaftaranPembelajaran::where('pembelajaran_id', $c->pembelajaran_id)
                        ->whereIn('status_pendaftaran', ['lulus', 'selesai'])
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
        $request->validate([
            'pembelajaran_id' => 'required|exists:pembelajaran,pembelajaran_id',
            'file_zip' => 'nullable|file|mimes:zip|max:102400',
            'files' => 'nullable|array',
            'files.*' => 'file|mimes:pdf|max:10240',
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
}
