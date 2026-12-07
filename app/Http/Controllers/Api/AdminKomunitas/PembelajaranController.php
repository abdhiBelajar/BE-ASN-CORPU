<?php

namespace App\Http\Controllers\Api\AdminKomunitas;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class PembelajaranController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        
        // Dapatkan semua ID komunitas di mana user adalah admin
        $komunitasIds = $user->komunitasKelolaIds();
                            
        $pembelajaran = \App\Models\Pembelajaran::whereIn('komunitas_id', $komunitasIds)
                            ->with(['komunitas', 'pembelajaranJp', 'modul.materi', 'validasi', 'kategoriKursus'])
                            ->withCount([
                                'pendaftaran as total_peserta_count',
                                'pendaftaranPending as pending_request_count'
                            ])
                            ->withAvg('pendaftaran as avg_persentase_progres', 'persentase_progres')
                            ->get()
                            ->map(function ($c) use ($user) {
                                $totalModul = $c->modul ? $c->modul->count() : 0;
                                $calculatedJp = $c->pembelajaranJp && $c->pembelajaranJp->isNotEmpty()
                                    ? ($c->pembelajaranJp->first()->jp_final ?? $c->pembelajaranJp->first()->jp_dihitung_sistem)
                                    : round($c->modul ? $c->modul->sum('jp_modul') : 0, 1);

                                $totalPeserta = (int) ($c->total_peserta_count ?? 0);
                                $avgProg = $totalPeserta > 0 ? round((float) ($c->avg_persentase_progres ?? 0), 1) : 0;

                                $c->modules_count = $totalModul;
                                $c->modules = $totalModul;
                                $c->jpl = $calculatedJp > 0 ? $calculatedJp : 2;
                                $c->peserta_count = $totalPeserta;
                                $c->total_peserta = $totalPeserta;
                                $c->avg_progres = $avgProg;
                                $c->butuh_persetujuan = (bool) $c->butuh_persetujuan;
                                $c->wajib_kode_akses = (bool) $c->wajib_kode_akses;
                                $c->pending_request_count = (int) ($c->pending_request_count ?? 0);
                                $c->dapat_dikelola = $user->bisaMengelolaPembelajaran($c);
                                return $c;
                            });
                            
        return response()->json([
            'message' => 'Daftar Pembelajaran berhasil diambil',
            'data' => $pembelajaran
        ]);
    }

    public function myKomunitas(Request $request)
    {
        $user = $request->user();
        $komunitas = \App\Models\Komunitas::whereIn('komunitas_id', $user->komunitasKelolaIds())
            ->get()
            ->sortBy(fn ($k) => $k->isUmum() ? 1 : 0)
            ->values()
            ->map(function ($k) {
                $k->is_umum = $k->isUmum();
                return $k;
            });
            
        return response()->json([
            'message' => 'Komunitas berhasil diambil',
            'data' => $komunitas
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'komunitas_id' => 'required|exists:komunitas,komunitas_id',
            'judul_pembelajaran' => 'required|string|max:255',
            'deskripsi' => 'nullable|string',
            'kategori_id' => 'nullable|exists:kategori_kursus,kategori_id',
            'kategori' => 'nullable|string|max:100',
            'capaian_pembelajaran' => 'required|string',
            'nama_narasumber' => 'nullable|string|max:100',
            'nilai_kelulusan' => 'required|numeric|min:0|max:100',
            'memerlukan_tte' => 'nullable|boolean',
            'butuh_persetujuan' => 'nullable|boolean',
            'wajib_kode_akses' => 'nullable|boolean',
            'kode_akses' => 'nullable|string|max:50',
            'tanggal_mulai' => 'nullable|date',
            'tanggal_selesai' => 'nullable|date|after_or_equal:tanggal_mulai',
            'thumbnail' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
        ], [
            'thumbnail.max' => 'Ukuran thumbnail tidak boleh lebih dari 2MB.',
            'thumbnail.image' => 'File thumbnail harus berupa gambar.',
        ]);

        $user = $request->user();

        // Verifikasi bahwa user adalah admin dari komunitas ini
        if (!$user->bisaMengelolaKomunitas($request->komunitas_id)) {
            return response()->json([
                'message' => 'Anda bukan admin untuk komunitas ini.'
            ], 403);
        }

        $thumbnailPath = null;
        if ($request->hasFile('thumbnail')) {
            $thumbnailPath = \App\Services\ImageService::storeAndConvertToWebp(
                $request->file('thumbnail'),
                'thumbnails/pembelajaran'
            );
        }

        $kategoriId = $request->kategori_id;
        $kategoriNama = $request->kategori;

        if ($kategoriId) {
            $katObj = \App\Models\KategoriKursus::find($kategoriId);
            if ($katObj) {
                $kategoriNama = $katObj->nama_kategori;
            }
        } elseif ($kategoriNama) {
            $katObj = \App\Models\KategoriKursus::where('nama_kategori', $kategoriNama)->first();
            if ($katObj) {
                $kategoriId = $katObj->kategori_id;
            }
        }

        $memerlukanTte = null;
        if ($request->has('memerlukan_tte')) {
            $memerlukanTte = $request->boolean('memerlukan_tte');
        } else {
            $parentKomunitas = \App\Models\Komunitas::find($request->komunitas_id);
            if ($parentKomunitas) {
                $memerlukanTte = (bool) $parentKomunitas->memerlukan_tte;
            }
        }

        $pembelajaran = \App\Models\Pembelajaran::create([
            'komunitas_id' => $request->komunitas_id,
            'dirancang_oleh_pengguna_id' => $user->pengguna_id,
            'judul_pembelajaran' => $request->judul_pembelajaran,
            'deskripsi' => $request->deskripsi,
            'kategori_id' => $kategoriId,
            'kategori' => $kategoriNama ?: 'Pengembangan Kompetensi',
            'capaian_pembelajaran' => $request->capaian_pembelajaran,
            'nama_narasumber' => $request->nama_narasumber,
            'nilai_kelulusan' => $request->nilai_kelulusan,
            'memerlukan_tte' => $memerlukanTte,
            'butuh_persetujuan' => $request->boolean('butuh_persetujuan', false),
            'wajib_kode_akses' => $request->boolean('wajib_kode_akses', false) && filled($request->kode_akses),
            'kode_akses' => $request->filled('kode_akses') ? trim($request->kode_akses) : null,
            'ringkasan_materi' => $request->ringkasan_materi ?? '-', // Default value, will be updated during approval
            'status' => 'draft',
            'tanggal_mulai' => $request->tanggal_mulai,
            'tanggal_selesai' => $request->tanggal_selesai,
            'thumbnail' => $thumbnailPath,
        ]);

        return response()->json([
            'message' => 'Draf pembelajaran berhasil dibuat',
            'data' => $pembelajaran
        ], 201);
    }

    public function show(Request $request, string $id)
    {
        $user = $request->user();
        $pembelajaran = \App\Models\Pembelajaran::with(['komunitas', 'pembelajaranJp', 'validasi.pemvalidasi', 'modul.materi', 'kategoriKursus'])->findOrFail($id);

        // Verifikasi bahwa user dapat melihat pembelajaran di komunitas ini
        if (!$user->bisaMengelolaKomunitas($pembelajaran->komunitas_id)) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        $calculatedJp = $pembelajaran->pembelajaranJp && $pembelajaran->pembelajaranJp->isNotEmpty()
            ? ($pembelajaran->pembelajaranJp->first()->jp_final ?? $pembelajaran->pembelajaranJp->first()->jp_dihitung_sistem)
            : round($pembelajaran->modul ? $pembelajaran->modul->sum('jp_modul') : 0, 1);
        $pembelajaran->jpl = $calculatedJp > 0 ? $calculatedJp : 2;
        $pembelajaran->dapat_dikelola = $user->bisaMengelolaPembelajaran($pembelajaran);
        $pembelajaran->butuh_persetujuan = (bool) $pembelajaran->butuh_persetujuan;
        $pembelajaran->wajib_kode_akses = (bool) $pembelajaran->wajib_kode_akses;
        $pembelajaran->pending_request_count = \App\Models\PendaftaranPembelajaran::where('pembelajaran_id', $pembelajaran->pembelajaran_id)->where('status_persetujuan', 'menunggu')->count();

        return response()->json([
            'message' => 'Detail pembelajaran berhasil diambil',
            'data' => $pembelajaran
        ]);
    }

    public function update(Request $request, string $id)
    {
        $user = $request->user();
        $pembelajaran = \App\Models\Pembelajaran::findOrFail($id);

        if (!$user->bisaMengelolaPembelajaran($pembelajaran)) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki wewenang untuk mengedit pelatihan di komunitas ini.'], 403);
        }

        if ($request->filled('komunitas_id') && (int) $request->komunitas_id !== (int) $pembelajaran->komunitas_id) {
            if (!$user->bisaMengelolaKomunitas($request->komunitas_id)) {
                return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki wewenang pada komunitas tujuan.'], 403);
            }
        }

        $request->validate([
            'judul_pembelajaran' => 'sometimes|string|max:255',
            'deskripsi' => 'nullable|string',
            'kategori_id' => 'nullable|exists:kategori_kursus,kategori_id',
            'kategori' => 'nullable|string|max:100',
            'capaian_pembelajaran' => 'sometimes|string',
            'nama_narasumber' => 'nullable|string|max:100',
            'nilai_kelulusan' => 'sometimes|numeric|min:0|max:100',
            'memerlukan_tte' => 'nullable|boolean',
            'butuh_persetujuan' => 'nullable|boolean',
            'wajib_kode_akses' => 'nullable|boolean',
            'kode_akses' => 'nullable|string|max:50',
            'ringkasan_materi' => 'nullable|string',
            'tanggal_mulai' => 'nullable|date',
            'tanggal_selesai' => 'nullable|date|after_or_equal:tanggal_mulai',
            'surat_pernyataan' => 'nullable|file|mimes:pdf|max:5120',
            'thumbnail' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
        ], [
            'thumbnail.max' => 'Ukuran thumbnail tidak boleh lebih dari 2MB.',
            'thumbnail.image' => 'File thumbnail harus berupa gambar.',
        ]);

        $updateData = $request->only([
            'judul_pembelajaran', 'deskripsi', 'kategori_id', 'kategori', 'capaian_pembelajaran',
            'nama_narasumber', 'nilai_kelulusan', 'ringkasan_materi', 'tanggal_mulai', 'tanggal_selesai'
        ]);

        if ($request->has('memerlukan_tte')) {
            $updateData['memerlukan_tte'] = $request->boolean('memerlukan_tte');
        }

        if ($request->has('butuh_persetujuan')) {
            $updateData['butuh_persetujuan'] = $request->boolean('butuh_persetujuan');
        }

        if ($request->has('kode_akses')) {
            $trimmedKode = trim((string) $request->input('kode_akses', ''));
            $updateData['kode_akses'] = $trimmedKode !== '' ? $trimmedKode : null;
        }

        if ($request->has('wajib_kode_akses')) {
            $effectiveKode = array_key_exists('kode_akses', $updateData)
                ? $updateData['kode_akses']
                : $pembelajaran->kode_akses;
            $updateData['wajib_kode_akses'] = $request->boolean('wajib_kode_akses') && !empty($effectiveKode);
        }

        if ($request->has('kategori_id')) {
            $updateData['kategori_id'] = $request->kategori_id;
            if ($request->kategori_id) {
                $katObj = \App\Models\KategoriKursus::find($request->kategori_id);
                if ($katObj) {
                    $updateData['kategori'] = $katObj->nama_kategori;
                }
            }
        } elseif ($request->has('kategori')) {
            $updateData['kategori'] = $request->kategori ?: 'Pengembangan Kompetensi';
            $katObj = \App\Models\KategoriKursus::where('nama_kategori', $updateData['kategori'])->first();
            if ($katObj) {
                $updateData['kategori_id'] = $katObj->kategori_id;
            }
        }

        // Jika kursus sedang dipublikasikan, simpan snapshot versi terpublikasi SEBELUM revisi diterapkan
        if ($pembelajaran->status === 'dipublikasikan') {
            $pembelajaran->capturePublishedSnapshot(false);
        }

        // Jika kursus pernah dipublikasikan atau ditolak, saat diedit otomatis kembali menjadi menunggu_approval
        if ($pembelajaran->status === 'dipublikasikan' || $pembelajaran->status === 'ditolak' || $pembelajaran->dipublikasikan_pada !== null) {
            $updateData['status'] = 'menunggu_approval';

            \App\Models\ValidasiPembelajaran::updateOrCreate(
                ['pembelajaran_id' => $pembelajaran->pembelajaran_id],
                [
                    'divalidasi_oleh_pengguna_id' => $user->pengguna_id,
                    'status_validasi' => 'diajukan',
                    'catatan' => null
                ]
            );
        }

        if ($request->hasFile('surat_pernyataan')) {
            $path = $request->file('surat_pernyataan')->store('surat_pernyataan', 'public');
            $updateData['surat_pernyataan_url'] = '/storage/' . $path;
        }

        if ($request->hasFile('thumbnail')) {
            if ($pembelajaran->thumbnail && \Illuminate\Support\Facades\Storage::disk('public')->exists($pembelajaran->thumbnail)) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($pembelajaran->thumbnail);
            }
            $updateData['thumbnail'] = \App\Services\ImageService::storeAndConvertToWebp(
                $request->file('thumbnail'),
                'thumbnails/pembelajaran'
            );
        }

        $pembelajaran->update($updateData);

        return response()->json([
            'message' => 'Pembelajaran berhasil diperbarui',
            'data' => $pembelajaran
        ]);
    }

    public function destroy(Request $request, string $id)
    {
        $user = $request->user();
        $pembelajaran = \App\Models\Pembelajaran::findOrFail($id);

        if (!$user->bisaMengelolaPembelajaran($pembelajaran)) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki wewenang untuk mengedit pelatihan di komunitas ini.'], 403);
        }

        if ($request->filled('komunitas_id') && (int) $request->komunitas_id !== (int) $pembelajaran->komunitas_id) {
            if (!$user->bisaMengelolaKomunitas($request->komunitas_id)) {
                return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki wewenang pada komunitas tujuan.'], 403);
            }
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($pembelajaran) {
            // Hapus file thumbnail jika ada
            if ($pembelajaran->thumbnail && \Illuminate\Support\Facades\Storage::disk('public')->exists($pembelajaran->thumbnail)) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($pembelajaran->thumbnail);
            }

            // Hapus file surat pernyataan jika ada
            if ($pembelajaran->surat_pernyataan_url) {
                $filePath = str_replace('/storage/', '', $pembelajaran->surat_pernyataan_url);
                \Illuminate\Support\Facades\Storage::disk('public')->delete($filePath);
            }

            // Hapus file materi jika ada (PDF, SCORM, H5P, Video lokal)
            $modulIds = \App\Models\Modul::where('pembelajaran_id', $pembelajaran->pembelajaran_id)->pluck('modul_id');
            $materis = \App\Models\Materi::whereIn('modul_id', $modulIds)->get();
            $materiController = new \App\Http\Controllers\Api\AdminKomunitas\MateriController();
            foreach ($materis as $materi) {
                $materiController->deletePhysicalMateriFile($materi->tautan_atau_berkas, $materi->tipe_materi);
            }

            $pembelajaran->delete();
        });

        return response()->json([
            'message' => 'Pembelajaran berhasil dihapus'
        ]);
    }

    public function hapusSuratPernyataan(Request $request, string $id)
    {
        $user = $request->user();
        $pembelajaran = \App\Models\Pembelajaran::findOrFail($id);

        if (!$user->bisaMengelolaPembelajaran($pembelajaran)) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki wewenang untuk mengedit pelatihan di komunitas ini.'], 403);
        }

        if ($request->filled('komunitas_id') && (int) $request->komunitas_id !== (int) $pembelajaran->komunitas_id) {
            if (!$user->bisaMengelolaKomunitas($request->komunitas_id)) {
                return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki wewenang pada komunitas tujuan.'], 403);
            }
        }

        if ($pembelajaran->surat_pernyataan_url) {
            $filePath = str_replace('/storage/', '', $pembelajaran->surat_pernyataan_url);
            \Illuminate\Support\Facades\Storage::disk('public')->delete($filePath);
            $pembelajaran->update(['surat_pernyataan_url' => null]);
        }

        return response()->json([
            'message' => 'Surat pernyataan keabsahan berhasil dihapus.',
            'data' => $pembelajaran
        ]);
    }

    public function ajukanApproval(Request $request, string $id)
    {
        $user = $request->user();
        $pembelajaran = \App\Models\Pembelajaran::findOrFail($id);

        if (!$user->bisaMengelolaPembelajaran($pembelajaran)) {
            return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki wewenang untuk mengedit pelatihan di komunitas ini.'], 403);
        }

        if ($request->filled('komunitas_id') && (int) $request->komunitas_id !== (int) $pembelajaran->komunitas_id) {
            if (!$user->bisaMengelolaKomunitas($request->komunitas_id)) {
                return response()->json(['message' => 'Akses ditolak: Anda tidak memiliki wewenang pada komunitas tujuan.'], 403);
            }
        }

        if ($pembelajaran->status !== 'draft' && $pembelajaran->status !== 'menunggu_approval' && $pembelajaran->status !== 'ditolak') {
            return response()->json(['message' => 'Pembelajaran ini tidak dapat diajukan (status saat ini: '.$pembelajaran->status.').'], 400);
        }

        $request->validate([
            'ringkasan_materi' => 'nullable|string',
            'surat_pernyataan' => 'nullable|file|mimes:pdf|max:5120',
        ]);

        // Cek validasi 3 unsur wajib (Overview, Substansi, Evaluasi dengan soal)
        $moduls = \App\Models\Modul::where('pembelajaran_id', $id)->get();
        if ($moduls->isEmpty()) {
            return response()->json(['message' => 'Pembelajaran harus memiliki minimal 1 modul sebelum diajukan.'], 400);
        }

        foreach ($moduls as $modul) {
            $hasMateri = \App\Models\Materi::where('modul_id', $modul->modul_id)->exists();
            $kuis = \App\Models\Kuis::where('modul_id', $modul->modul_id)->first();
            
            if (!$hasMateri) {
                return response()->json([
                    'message' => "Modul '{$modul->judul_modul}' belum memiliki materi. Silakan unggah minimal 1 materi sebelum mengajukan."
                ], 400);
            }
            if (!$kuis) {
                return response()->json([
                    'message' => "Modul '{$modul->judul_modul}' belum memiliki kuis evaluasi. Silakan buat kuis untuk modul ini sebelum mengajukan."
                ], 400);
            }
            $hasSoalKuis = \App\Models\SoalKuis::where('kuis_id', $kuis->kuis_id)->exists();
            if (!$hasSoalKuis) {
                return response()->json([
                    'message' => "Kuis pada modul '{$modul->judul_modul}' belum memiliki butir soal evaluasi."
                ], 400);
            }
        }

        // Cek apakah pembelajaran sudah memiliki Post-Test dan soal evaluasi
        $postTest = \App\Models\PostTest::where('pembelajaran_id', $id)->first();
        if (!$postTest) {
            return response()->json([
                'message' => 'Pembelajaran harus memiliki Post-Test sebelum diajukan.'
            ], 400);
        }

        $hasSoalPostTest = \App\Models\SoalPostTest::where('post_test_id', $postTest->post_test_id)->exists();
        if (!$hasSoalPostTest) {
            return response()->json([
                'message' => 'Post-Test pembelajaran belum memiliki soal evaluasi.'
            ], 400);
        }

        return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $pembelajaran, $user) {
            $updateData = [
                'ringkasan_materi' => $request->ringkasan_materi ?: ($pembelajaran->ringkasan_materi ?: 'Ringkasan materi pembelajaran'),
                'status' => 'menunggu_approval'
            ];

            if (empty($pembelajaran->kategori)) {
                $updateData['kategori'] = 'Pengembangan Kompetensi';
            }

            if ($request->hasFile('surat_pernyataan')) {
                $path = $request->file('surat_pernyataan')->store('surat_pernyataan', 'public');
                $updateData['surat_pernyataan_url'] = '/storage/' . $path;
            }

            $pembelajaran->update($updateData);

            // Hitung dan sinkronisasi PembelajaranJp
            $totalDurasi = \App\Models\Modul::where('pembelajaran_id', $pembelajaran->pembelajaran_id)->sum('durasi_total_menit');
            $totalJp = \App\Models\Modul::where('pembelajaran_id', $pembelajaran->pembelajaran_id)->sum('jp_modul');

            \App\Models\PembelajaranJp::updateOrCreate(
                ['pembelajaran_id' => $pembelajaran->pembelajaran_id],
                [
                    'jenis_pelatihan'    => 'formal',
                    'durasi_menit'       => $totalDurasi,
                    'jp_dihitung_sistem' => $totalJp,
                ]
            );

            // Tambah/Update ke tabel ValidasiPembelajaran
            \App\Models\ValidasiPembelajaran::updateOrCreate(
                ['pembelajaran_id' => $pembelajaran->pembelajaran_id],
                [
                    'divalidasi_oleh_pengguna_id' => $user->pengguna_id,
                    'status_validasi' => 'diajukan',
                    'catatan' => null
                ]
            );

            // Kirim notifikasi ke Admin BKPSDM bahwa ada pengajuan modul/kursus baru
            $adminBkpsdmIds = \App\Models\Pengguna::where('peran', 'admin_bkpsdm')
                ->orWhereHas('daftarPeran', function ($q) {
                    $q->where('peran', 'admin_bkpsdm');
                })
                ->pluck('pengguna_id')
                ->all();

            $judulKursus = $pembelajaran->judul_pembelajaran ?? 'Pelatihan';
            \App\Services\NotificationDispatcherService::sendToUsers(
                $adminBkpsdmIds,
                'module_submitted',
                'Pengajuan Modul Baru',
                "Admin Komunitas mengajukan kursus \"{$judulKursus}\" untuk divalidasi.",
                [
                    'pembelajaran_id' => $pembelajaran->pembelajaran_id,
                    'module_id' => (string) $pembelajaran->pembelajaran_id,
                    'url' => '/admin/course-validation',
                    'route' => 'course-validation',
                ],
                'submit_' . $pembelajaran->pembelajaran_id
            );

            return response()->json([
                'message' => 'Pembelajaran berhasil diajukan untuk approval',
                'data' => $pembelajaran->fresh(['komunitas', 'pembelajaranJp', 'validasi', 'modul.materi'])
            ]);
        });
    }

    public function getUlasan(Request $request, string $id)
    {
        $user = $request->user();
        $pembelajaran = \App\Models\Pembelajaran::findOrFail($id);

        if (!$user->bisaMengelolaKomunitas($pembelajaran->komunitas_id)) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        $perPage = max(1, min(50, (int) $request->input('per_page', 5)));
        $requestedPage = max(1, (int) $request->input('page', 1));
        $rawRating = $request->input('rating');
        $ratingFilter = (is_numeric($rawRating) && (int) $rawRating >= 1 && (int) $rawRating <= 5)
            ? (int) $rawRating
            : null;

        $pendaftaranIds = \App\Models\PendaftaranPembelajaran::where('pembelajaran_id', $id)
            ->pluck('pendaftaran_id');

        $ratingCounts = \App\Models\UlasanPembelajaran::whereIn('pendaftaran_id', $pendaftaranIds)
            ->selectRaw('skor_rating, COUNT(*) as total')
            ->groupBy('skor_rating')
            ->pluck('total', 'skor_rating');

        $distribusi = [
            5 => (int) ($ratingCounts[5] ?? $ratingCounts['5'] ?? 0),
            4 => (int) ($ratingCounts[4] ?? $ratingCounts['4'] ?? 0),
            3 => (int) ($ratingCounts[3] ?? $ratingCounts['3'] ?? 0),
            2 => (int) ($ratingCounts[2] ?? $ratingCounts['2'] ?? 0),
            1 => (int) ($ratingCounts[1] ?? $ratingCounts['1'] ?? 0),
        ];
        $total = array_sum($distribusi);
        $weightedSum = ($distribusi[5] * 5)
            + ($distribusi[4] * 4)
            + ($distribusi[3] * 3)
            + ($distribusi[2] * 2)
            + ($distribusi[1] * 1);
        $avg = $total > 0 ? round($weightedSum / $total, 1) : 0;

        $query = \App\Models\UlasanPembelajaran::whereIn('pendaftaran_id', $pendaftaranIds);
        if ($ratingFilter !== null) {
            $query->where('skor_rating', $ratingFilter);
        }

        $filteredTotal = (clone $query)->count();
        $lastPage = max(1, (int) ceil($filteredTotal / $perPage));
        $currentPage = min($requestedPage, $lastPage);

        $ulasanList = $query
            ->with(['pendaftaran.pengguna:pengguna_id,nama_lengkap,nip,unit_kerja,rumpun_jabatan'])
            ->orderByDesc('dikirim_pada')
            ->orderByDesc('ulasan_id')
            ->forPage($currentPage, $perPage)
            ->get();

        $from = $filteredTotal > 0 ? (($currentPage - 1) * $perPage) + 1 : 0;
        $to = $filteredTotal > 0 ? min($filteredTotal, $currentPage * $perPage) : 0;

        $formatted = $ulasanList->map(function ($u) {
            return [
                'ulasan_id' => $u->ulasan_id,
                'skor_rating' => (int) $u->skor_rating,
                'teks_ulasan' => $u->teks_ulasan,
                'dikirim_pada' => $u->dikirim_pada,
                'peserta' => [
                    'pengguna_id' => $u->pendaftaran?->pengguna?->pengguna_id,
                    'nama_lengkap' => $u->pendaftaran?->pengguna?->nama_lengkap ?? 'Peserta',
                    'nip' => $u->pendaftaran?->pengguna?->nip ?? '-',
                    'unit_kerja' => $u->pendaftaran?->pengguna?->unit_kerja ?? '-',
                    'rumpun_jabatan' => $u->pendaftaran?->pengguna?->rumpun_jabatan ?? '-',
                ]
            ];
        })->values();

        return response()->json([
            'message' => 'Ulasan pembelajaran berhasil diambil',
            'data' => [
                'statistik' => [
                    'total_ulasan' => $total,
                    'rata_rata' => $avg,
                    'distribusi' => $distribusi,
                ],
                'ulasan' => $formatted,
                'meta' => [
                    'current_page' => $currentPage,
                    'last_page' => $lastPage,
                    'per_page' => $perPage,
                    'total' => $filteredTotal,
                    'from' => $from,
                    'to' => $to,
                ],
            ]
        ]);
    }

    /**
     * Dapatkan daftar permintaan akses peserta untuk pembelajaran ini
     */
    public function getRequestAkses(Request $request, string $id)
    {
        $user = $request->user();
        $pembelajaran = \App\Models\Pembelajaran::findOrFail($id);

        if (!$user->bisaMengelolaKomunitas($pembelajaran->komunitas_id)) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        $query = \App\Models\PendaftaranPembelajaran::where('pembelajaran_id', $id)
            ->with([
                'pengguna:pengguna_id,nama_lengkap,nip,unit_kerja,jabatan,rumpun_jabatan',
                'disetujuiOleh:pengguna_id,nama_lengkap,nip'
            ]);

        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('status_persetujuan', $request->status);
        }

        if ($request->filled('search')) {
            $s = $request->search;
            $query->whereHas('pengguna', function($q) use ($s) {
                $q->where('nama_lengkap', 'like', "%{$s}%")
                  ->orWhere('nip', 'like', "%{$s}%");
            });
        }

        $requests = $query->latest('terdaftar_pada')->get();

        $allForCounts = \App\Models\PendaftaranPembelajaran::where('pembelajaran_id', $id)->get();
        $counts = [
            'total' => $allForCounts->count(),
            'menunggu' => $allForCounts->where('status_persetujuan', 'menunggu')->count(),
            'disetujui' => $allForCounts->where('status_persetujuan', 'disetujui')->count(),
            'ditolak' => $allForCounts->where('status_persetujuan', 'ditolak')->count(),
        ];

        return response()->json([
            'message' => 'Daftar permintaan akses berhasil diambil',
            'counts' => $counts,
            'data' => $requests
        ]);
    }

    /**
     * Setujui permintaan akses peserta
     */
    public function approveRequestAkses(Request $request, string $id, string $pendaftaran_id)
    {
        $user = $request->user();
        $pembelajaran = \App\Models\Pembelajaran::findOrFail($id);

        if (!$user->bisaMengelolaPembelajaran($pembelajaran)) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        $pendaftaran = \App\Models\PendaftaranPembelajaran::where('pembelajaran_id', $id)
            ->with('pengguna')
            ->findOrFail($pendaftaran_id);

        $pendaftaran->update([
            'status_persetujuan' => 'disetujui',
            'catatan_persetujuan' => $request->input('catatan'),
            'disetujui_oleh_pengguna_id' => $user->pengguna_id,
            'disetujui_pada' => now(),
        ]);

        \App\Services\LogAktivitasService::log([
            'module' => 'PEMBELAJARAN',
            'action' => 'SETUJUI_AKSES',
            'description' => "Admin menyetujui permintaan akses peserta {$pendaftaran->pengguna?->nama_lengkap} (NIP: {$pendaftaran->pengguna?->nip}) pada kursus '{$pembelajaran->judul_pembelajaran}'",
            'subject_type' => 'pendaftaran_pembelajaran',
            'subject_id' => $pendaftaran->pendaftaran_id,
        ]);

        if ($pendaftaran->pengguna_id) {
            \App\Services\NotificationDispatcherService::sendToUser(
                (string) $pendaftaran->pengguna_id,
                'access_approved',
                'Permintaan Akses Kursus Disetujui',
                "Permintaan akses Anda pada kursus \"{$pembelajaran->judul_pembelajaran}\" telah disetujui oleh Admin Komunitas.",
                [
                    'pembelajaran_id' => $pembelajaran->pembelajaran_id,
                    'url' => '/course-detail',
                    'route' => 'course-detail',
                ],
                'access_approve_' . $pendaftaran->pendaftaran_id
            );
        }

        return response()->json([
            'message' => 'Permintaan akses berhasil disetujui. Peserta sekarang dapat mengakses pembelajaran.',
            'data' => $pendaftaran
        ]);
    }

    /**
     * Tolak permintaan akses peserta
     */
    public function rejectRequestAkses(Request $request, string $id, string $pendaftaran_id)
    {
        $user = $request->user();
        $pembelajaran = \App\Models\Pembelajaran::findOrFail($id);

        if (!$user->bisaMengelolaPembelajaran($pembelajaran)) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        $pendaftaran = \App\Models\PendaftaranPembelajaran::where('pembelajaran_id', $id)
            ->with('pengguna')
            ->findOrFail($pendaftaran_id);

        $request->validate([
            'catatan' => 'nullable|string|max:500'
        ]);

        $pendaftaran->update([
            'status_persetujuan' => 'ditolak',
            'catatan_persetujuan' => $request->input('catatan', 'Permintaan akses belum disetujui oleh Admin Komunitas.'),
            'disetujui_oleh_pengguna_id' => $user->pengguna_id,
            'disetujui_pada' => now(),
        ]);

        \App\Services\LogAktivitasService::log([
            'module' => 'PEMBELAJARAN',
            'action' => 'TOLAK_AKSES',
            'description' => "Admin menolak permintaan akses peserta {$pendaftaran->pengguna?->nama_lengkap} (NIP: {$pendaftaran->pengguna?->nip}) pada kursus '{$pembelajaran->judul_pembelajaran}'",
            'subject_type' => 'pendaftaran_pembelajaran',
            'subject_id' => $pendaftaran->pendaftaran_id,
        ]);

        if ($pendaftaran->pengguna_id) {
            $alasanTolak = trim((string) $pendaftaran->catatan_persetujuan);
            \App\Services\NotificationDispatcherService::sendToUser(
                (string) $pendaftaran->pengguna_id,
                'access_rejected',
                'Permintaan Akses Kursus Ditolak',
                "Permintaan akses Anda pada kursus \"{$pembelajaran->judul_pembelajaran}\" ditolak." . ($alasanTolak !== '' ? " Alasan: {$alasanTolak}" : ''),
                [
                    'pembelajaran_id' => $pembelajaran->pembelajaran_id,
                    'reason' => $alasanTolak,
                    'url' => '/course-detail',
                    'route' => 'course-detail',
                ],
                'access_reject_' . $pendaftaran->pendaftaran_id
            );
        }

        return response()->json([
            'message' => 'Permintaan akses peserta telah ditolak.',
            'data' => $pendaftaran
        ]);
    }

    /**
     * Setujui seluruh permintaan akses pending sekaligus
     */
    public function approveAllRequestAkses(Request $request, string $id)
    {
        $user = $request->user();
        $pembelajaran = \App\Models\Pembelajaran::findOrFail($id);

        if (!$user->bisaMengelolaPembelajaran($pembelajaran)) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        $affected = \App\Models\PendaftaranPembelajaran::where('pembelajaran_id', $id)
            ->where('status_persetujuan', 'menunggu')
            ->update([
                'status_persetujuan' => 'disetujui',
                'disetujui_oleh_pengguna_id' => $user->pengguna_id,
                'disetujui_pada' => now(),
            ]);

        \App\Services\LogAktivitasService::log([
            'module' => 'PEMBELAJARAN',
            'action' => 'SETUJUI_SEMUA_AKSES',
            'description' => "Admin menyetujui sekaligus {$affected} permintaan akses pada kursus '{$pembelajaran->judul_pembelajaran}'",
            'subject_type' => 'pembelajaran',
            'subject_id' => $pembelajaran->pembelajaran_id,
        ]);

        return response()->json([
            'message' => "Berhasil menyetujui {$affected} permintaan akses peserta.",
            'affected_count' => $affected
        ]);
    }
}