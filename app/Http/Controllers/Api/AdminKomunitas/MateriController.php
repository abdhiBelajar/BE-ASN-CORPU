<?php

namespace App\Http\Controllers\Api\AdminKomunitas;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class MateriController extends Controller
{
    private function isPembelajaranAdmin($user, $pembelajaran_id, bool $forWrite = true) {
        $pembelajaran = \App\Models\Pembelajaran::find($pembelajaran_id);
        if (!$pembelajaran) return false;

        return $forWrite
            ? $user->bisaMengelolaPembelajaran($pembelajaran)
            : $user->bisaMengelolaKomunitas($pembelajaran->komunitas_id);
    }

    private function rekalkulasiDurasiModul($modul_id) {
        $modul = \App\Models\Modul::find($modul_id);
        if (!$modul) return;

        $totalMenit = \App\Models\Materi::where('modul_id', $modul_id)->sum('durasi_menit');
        // Pertahankan nilai jp_modul jika sudah diisi manual (> 0), jika 0 baru gunakan estimasi default
        $jp = ($modul->jp_modul && (float)$modul->jp_modul > 0)
            ? (float)$modul->jp_modul
            : round(min(3, $totalMenit / 135), 2);

        $modul->update([
            'durasi_total_menit' => $totalMenit,
            'jp_modul' => $jp
        ]);

        // Sinkronisasi PembelajaranJp jika rekornya ada
        $pembelajaranId = $modul->pembelajaran_id;
        $totalDurasiPembelajaran = \App\Models\Modul::where('pembelajaran_id', $pembelajaranId)->sum('durasi_total_menit');
        $totalJpPembelajaran = \App\Models\Modul::where('pembelajaran_id', $pembelajaranId)->sum('jp_modul');

        \App\Models\PembelajaranJp::updateOrCreate(
            ['pembelajaran_id' => $pembelajaranId],
            [
                'durasi_menit' => $totalDurasiPembelajaran,
                'jp_dihitung_sistem' => $totalJpPembelajaran,
            ]
        );
    }

    public function index(Request $request, $modul_id)
    {
        $modul = \App\Models\Modul::findOrFail($modul_id);
        
        if (!$this->isPembelajaranAdmin($request->user(), $modul->pembelajaran_id, false)) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        $materi = \App\Models\Materi::where('modul_id', $modul_id)
                    ->orderBy('urutan', 'asc')
                    ->get();

        return response()->json([
            'message' => 'Daftar Materi berhasil diambil',
            'data' => $materi
        ]);
    }

    public function store(Request $request, $modul_id)
    {
        $modul = \App\Models\Modul::findOrFail($modul_id);
        
        if (!$modul || !$this->isPembelajaranAdmin($request->user(), $modul->pembelajaran_id)) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        $pembelajaran = \App\Models\Pembelajaran::find($modul->pembelajaran_id);
        if ($pembelajaran && ($pembelajaran->status === 'dipublikasikan' || $pembelajaran->dipublikasikan_pada !== null)) {
            if ($pembelajaran->status === 'dipublikasikan') {
                $pembelajaran->capturePublishedSnapshot(false);
            }
            $pembelajaran->update(['status' => 'menunggu_approval']);
            \App\Models\ValidasiPembelajaran::updateOrCreate(
                ['pembelajaran_id' => $pembelajaran->pembelajaran_id],
                [
                    'divalidasi_oleh_pengguna_id' => $request->user()->pengguna_id,
                    'status_validasi' => 'diajukan',
                    'catatan' => 'Materi baru ditambahkan oleh Admin Komunitas. Menunggu validasi ulang Admin BKPSDM.'
                ]
            );
        }

        $request->validate([
            'judul_materi' => 'required|string|max:255',
            'deskripsi' => 'nullable|string',
            'tipe_materi' => 'required|in:pdf,video_embed,h5p,scorm,tautan_web',
            'tautan_atau_berkas_embed' => 'nullable|string|max:1000',
            'file_pdf' => 'required_if:tipe_materi,pdf|nullable|file|mimes:pdf|max:10240',
            'file_scorm' => 'nullable|file|mimes:zip|max:102400',
            'file_h5p' => [
                'nullable',
                'file',
                'max:204800',
                function ($attribute, $value, $fail) {
                    $ext = strtolower($value->getClientOriginalExtension());
                    if (!in_array($ext, ['h5p', 'zip'])) {
                        $fail('Berkas harus memiliki format/ekstensi .h5p');
                    }
                }
            ],
            'file_video' => 'nullable|file|mimes:mp4,mov,ogg,qt,webm|max:512000',
            'durasi_menit' => 'nullable|integer|min:1',
            'gunakan_tombol_selesai' => 'nullable',
            'waktu_muncul_tombol_menit' => 'nullable|integer|min:1',
            'apakah_wajib' => 'nullable',
            'urutan' => [
                'nullable', 'integer', 'min:1',
                \Illuminate\Validation\Rule::unique('materi')->where('modul_id', $modul_id)
            ],
        ], [
            'file_video.mimes' => 'Format berkas video harus berformat MP4.',
            'file_video.max' => 'Ukuran berkas video maksimal adalah 500MB.',
            'file_pdf.mimes' => 'Format berkas dokumen harus berupa PDF.',
            'file_pdf.max' => 'Ukuran berkas PDF maksimal adalah 10MB.',
            'file_scorm.max' => 'Ukuran berkas SCORM maksimal adalah 100MB.',
            'file_h5p.max' => 'Ukuran berkas H5P maksimal adalah 200MB.',
        ]);

        $url = '';
        if ($request->tipe_materi === 'pdf') {
            if (!$request->hasFile('file_pdf')) {
                return response()->json(['message' => 'File PDF wajib diunggah.'], 422);
            }
            $path = $request->file('file_pdf')->store('materi_pdf', 'public');
            if (!$path) {
                return response()->json([
                    'message' => 'Gagal menyimpan berkas PDF ke disk server. Periksa hak akses storage atau batas kapasitas server.'
                ], 500);
            }
            $url = '/storage/' . $path;
        } elseif ($request->tipe_materi === 'scorm') {
            if ($request->hasFile('file_scorm')) {
                try {
                    $scormResult = (new \App\Services\ScormService())->extractAndGetEntryUrl($request->file('file_scorm'));
                    $url = $scormResult['url'];
                } catch (\Throwable $e) {
                    return response()->json(['message' => 'Gagal memproses paket SCORM: ' . $e->getMessage()], 422);
                }
            } elseif ($request->filled('tautan_atau_berkas_embed')) {
                $raw = trim($request->tautan_atau_berkas_embed ?: '');
                if (preg_match('/<iframe\b[^>]*\bsrc=["\']([^"\']+)["\']/i', $raw, $matches)) {
                    $raw = $matches[1];
                }
                $url = $raw;
            } else {
                return response()->json(['message' => 'Silakan unggah berkas ZIP paket SCORM atau masukkan tautan eksternal SCORM.'], 422);
            }
        } elseif ($request->tipe_materi === 'h5p') {
            if ($request->hasFile('file_h5p')) {
                try {
                    $h5pResult = (new \App\Services\H5pService())->extractAndGetEntryUrl($request->file('file_h5p'));
                    $url = $h5pResult['url'];
                } catch (\Throwable $e) {
                    return response()->json(['message' => 'Gagal memproses berkas H5P: ' . $e->getMessage()], 422);
                }
            } elseif ($request->filled('tautan_atau_berkas_embed')) {
                $raw = trim($request->tautan_atau_berkas_embed ?: '');
                if (preg_match('/<iframe\b[^>]*\bsrc=["\']([^"\']+)["\']/i', $raw, $matches)) {
                    $raw = $matches[1];
                }
                $url = $raw;
            } else {
                return response()->json(['message' => 'Silakan unggah berkas H5P (.h5p) atau masukkan tautan embed H5P.'], 422);
            }
        } elseif ($request->tipe_materi === 'video_embed') {
            if ($request->hasFile('file_video')) {
                $path = $request->file('file_video')->store('materi_video', 'public');
                if (!$path) {
                    return response()->json([
                        'message' => 'Gagal menyimpan berkas video ke disk server. Periksa hak akses storage atau batas kapasitas server.'
                    ], 500);
                }
                $url = '/storage/' . $path;
            } elseif ($request->filled('tautan_atau_berkas_embed')) {
                $raw = trim($request->tautan_atau_berkas_embed ?: '');
                if (preg_match('/<iframe\b[^>]*\bsrc=["\']([^"\']+)["\']/i', $raw, $matches)) {
                    $raw = $matches[1];
                }
                $url = $raw;
            } else {
                return response()->json(['message' => 'Silakan unggah berkas video MP4 atau masukkan tautan video YouTube.'], 422);
            }
        } elseif ($request->tipe_materi === 'tautan_web') {
            $raw = trim($request->tautan_atau_berkas_embed ?: '');
            if (empty($raw)) {
                return response()->json(['message' => 'Silakan masukkan tautan web materi / artikel.'], 422);
            }
            if (!preg_match('/^https?:\/\//i', $raw)) {
                $raw = 'https://' . $raw;
            }
            $url = $raw;
        } else {
            $raw = trim($request->tautan_atau_berkas_embed ?: '');
            // Jika user memasukkan iframe tag lengkap, ekstrak URL src-nya
            if (preg_match('/<iframe\b[^>]*\bsrc=["\']([^"\']+)["\']/i', $raw, $matches)) {
                $raw = $matches[1];
            }
            $url = $raw;
        }

        $maxUrutan = \App\Models\Materi::where('modul_id', $modul_id)->max('urutan') ?? 0;
        $urutan = $request->urutan ?? ($maxUrutan + 1);
        $durasiMenit = max(1, (int) ($request->durasi_menit ?? 15));
        $gunakanTombolSelesai = $request->has('gunakan_tombol_selesai')
            ? filter_var($request->gunakan_tombol_selesai, FILTER_VALIDATE_BOOLEAN)
            : true;
        $waktuMunculTombolMenit = max(1, (int) ($request->input('waktu_muncul_tombol_menit') ?: $durasiMenit));

        $createPayload = [
            'modul_id' => $modul_id,
            'judul_materi' => $request->judul_materi,
            'deskripsi' => $request->deskripsi,
            'tipe_materi' => $request->tipe_materi,
            'tautan_atau_berkas' => $url,
            'durasi_menit' => $durasiMenit,
            'apakah_wajib' => $request->has('apakah_wajib') ? filter_var($request->apakah_wajib, FILTER_VALIDATE_BOOLEAN) : true,
            'urutan' => $urutan,
        ];

        if (\Illuminate\Support\Facades\Schema::hasColumn('materi', 'gunakan_tombol_selesai')) {
            $createPayload['gunakan_tombol_selesai'] = $gunakanTombolSelesai;
            $createPayload['waktu_muncul_tombol_menit'] = $waktuMunculTombolMenit;
        }

        $materi = \App\Models\Materi::create($createPayload);

        $this->rekalkulasiDurasiModul($modul_id);
        \App\Services\CourseProgressService::syncCourseParticipants($modul->pembelajaran_id);

        return response()->json([
            'message' => 'Materi berhasil ditambahkan',
            'data' => $materi,
            'status_pembelajaran' => $pembelajaran ? $pembelajaran->status : null
        ], 201);
    }

    public function show(Request $request, $id)
    {
        $materi = \App\Models\Materi::findOrFail($id);
        $modul = \App\Models\Modul::find($materi->modul_id);

        if (!$modul || !$this->isPembelajaranAdmin($request->user(), $modul->pembelajaran_id)) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        return response()->json([
            'message' => 'Detail Materi berhasil diambil',
            'data' => $materi
        ]);
    }

    public function update(Request $request, $id)
    {
        $materi = \App\Models\Materi::findOrFail($id);
        $modul = \App\Models\Modul::find($materi->modul_id);

        if (!$modul || !$this->isPembelajaranAdmin($request->user(), $modul->pembelajaran_id)) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        $pembelajaran = \App\Models\Pembelajaran::find($modul->pembelajaran_id);
        if ($pembelajaran && ($pembelajaran->status === 'dipublikasikan' || $pembelajaran->dipublikasikan_pada !== null)) {
            if ($pembelajaran->status === 'dipublikasikan') {
                $pembelajaran->capturePublishedSnapshot(false);
            }
            $pembelajaran->update(['status' => 'menunggu_approval']);
            \App\Models\ValidasiPembelajaran::updateOrCreate(
                ['pembelajaran_id' => $pembelajaran->pembelajaran_id],
                [
                    'divalidasi_oleh_pengguna_id' => $request->user()->pengguna_id,
                    'status_validasi' => 'diajukan',
                    'catatan' => 'Materi pada kursus diperbarui oleh Admin Komunitas. Menunggu validasi ulang Admin BKPSDM.'
                ]
            );
        }

        $request->validate([
            'judul_materi' => 'sometimes|string|max:255',
            'deskripsi' => 'nullable|string',
            'tipe_materi' => 'sometimes|in:pdf,video_embed,h5p,scorm,tautan_web',
            'durasi_menit' => 'sometimes|integer|min:1',
            'gunakan_tombol_selesai' => 'nullable|in:0,1,true,false',
            'waktu_muncul_tombol_menit' => 'nullable|integer|min:1',
            'apakah_wajib' => 'nullable|in:0,1,true,false',
            'urutan' => [
                'sometimes', 'integer', 'min:1',
                \Illuminate\Validation\Rule::unique('materi')->where('modul_id', $modul->modul_id)->ignore($id, 'materi_id')
            ],
            'tautan_atau_berkas_embed' => 'nullable|string|max:1000',
            'file_pdf' => 'nullable|file|mimes:pdf|max:10240',
            'file_scorm' => 'nullable|file|mimes:zip|max:102400',
            'file_h5p' => [
                'nullable',
                'file',
                'max:204800',
                function ($attribute, $value, $fail) {
                    $ext = strtolower($value->getClientOriginalExtension());
                    if (!in_array($ext, ['h5p', 'zip'])) {
                        $fail('Berkas harus memiliki format/ekstensi .h5p');
                    }
                }
            ],
            'file_video' => 'nullable|file|mimes:mp4,mov,ogg,qt,webm|max:512000',
        ], [
            'file_video.mimes' => 'Format berkas video harus berformat MP4.',
            'file_video.max' => 'Ukuran berkas video maksimal adalah 500MB.',
            'file_pdf.mimes' => 'Format berkas dokumen harus berupa PDF.',
            'file_pdf.max' => 'Ukuran berkas PDF maksimal adalah 10MB.',
            'file_scorm.max' => 'Ukuran berkas SCORM maksimal adalah 100MB.',
            'file_h5p.max' => 'Ukuran berkas H5P maksimal adalah 200MB.',
        ]);

        $newTipe = $request->input('tipe_materi', $materi->tipe_materi);
        $updateData = $request->only(['judul_materi', 'deskripsi', 'durasi_menit', 'urutan', 'tipe_materi']);
        if (isset($updateData['durasi_menit'])) {
            $updateData['durasi_menit'] = max(1, (int) $updateData['durasi_menit']);
        }
        if (\Illuminate\Support\Facades\Schema::hasColumn('materi', 'gunakan_tombol_selesai')) {
            if ($request->has('gunakan_tombol_selesai')) {
                $updateData['gunakan_tombol_selesai'] = filter_var($request->gunakan_tombol_selesai, FILTER_VALIDATE_BOOLEAN);
            }
            if ($request->filled('waktu_muncul_tombol_menit')) {
                $updateData['waktu_muncul_tombol_menit'] = max(1, (int) $request->waktu_muncul_tombol_menit);
            } elseif (isset($updateData['durasi_menit'])) {
                $updateData['waktu_muncul_tombol_menit'] = $updateData['durasi_menit'];
            }
        }
        if ($request->has('apakah_wajib')) {
            $updateData['apakah_wajib'] = filter_var($request->apakah_wajib, FILTER_VALIDATE_BOOLEAN);
        }

        $scormService = new \App\Services\ScormService();
        $h5pService = new \App\Services\H5pService();

        if ($request->hasFile('file_pdf')) {
            if ($materi->tipe_materi === 'pdf' && $materi->tautan_atau_berkas) {
                $oldPath = str_replace('/storage/', '', $materi->tautan_atau_berkas);
                \Illuminate\Support\Facades\Storage::disk('public')->delete($oldPath);
            }
            if ($materi->tipe_materi === 'scorm') {
                $scormService->deleteScormByUrl($materi->tautan_atau_berkas);
            }
            if ($materi->tipe_materi === 'h5p') {
                $h5pService->deleteH5pByUrl($materi->tautan_atau_berkas);
            }
            if ($materi->tipe_materi === 'video_embed' && $materi->tautan_atau_berkas && str_contains($materi->tautan_atau_berkas, '/storage/materi_video/')) {
                $oldPath = str_replace('/storage/', '', $materi->tautan_atau_berkas);
                \Illuminate\Support\Facades\Storage::disk('public')->delete($oldPath);
            }
            $path = $request->file('file_pdf')->store('materi_pdf', 'public');
            if (!$path) {
                return response()->json([
                    'message' => 'Gagal memperbarui berkas PDF ke server. Operasi dibatalkan.'
                ], 500);
            }
            $updateData['tautan_atau_berkas'] = '/storage/' . $path;
            $updateData['tipe_materi'] = 'pdf';
        } elseif ($request->hasFile('file_scorm')) {
            if ($materi->tipe_materi === 'pdf' && $materi->tautan_atau_berkas) {
                $oldPath = str_replace('/storage/', '', $materi->tautan_atau_berkas);
                \Illuminate\Support\Facades\Storage::disk('public')->delete($oldPath);
            }
            if ($materi->tipe_materi === 'scorm') {
                $scormService->deleteScormByUrl($materi->tautan_atau_berkas);
            }
            if ($materi->tipe_materi === 'h5p') {
                $h5pService->deleteH5pByUrl($materi->tautan_atau_berkas);
            }
            if ($materi->tipe_materi === 'video_embed' && $materi->tautan_atau_berkas && str_contains($materi->tautan_atau_berkas, '/storage/materi_video/')) {
                $oldPath = str_replace('/storage/', '', $materi->tautan_atau_berkas);
                \Illuminate\Support\Facades\Storage::disk('public')->delete($oldPath);
            }
            try {
                $scormResult = $scormService->extractAndGetEntryUrl($request->file('file_scorm'));
                $updateData['tautan_atau_berkas'] = $scormResult['url'];
                $updateData['tipe_materi'] = 'scorm';
            } catch (\Throwable $e) {
                return response()->json(['message' => 'Gagal memproses paket SCORM: ' . $e->getMessage()], 422);
            }
        } elseif ($request->hasFile('file_h5p')) {
            if ($materi->tipe_materi === 'pdf' && $materi->tautan_atau_berkas) {
                $oldPath = str_replace('/storage/', '', $materi->tautan_atau_berkas);
                \Illuminate\Support\Facades\Storage::disk('public')->delete($oldPath);
            }
            if ($materi->tipe_materi === 'scorm') {
                $scormService->deleteScormByUrl($materi->tautan_atau_berkas);
            }
            if ($materi->tipe_materi === 'h5p') {
                $h5pService->deleteH5pByUrl($materi->tautan_atau_berkas);
            }
            if ($materi->tipe_materi === 'video_embed' && $materi->tautan_atau_berkas && str_contains($materi->tautan_atau_berkas, '/storage/materi_video/')) {
                $oldPath = str_replace('/storage/', '', $materi->tautan_atau_berkas);
                \Illuminate\Support\Facades\Storage::disk('public')->delete($oldPath);
            }
            try {
                $h5pResult = $h5pService->extractAndGetEntryUrl($request->file('file_h5p'));
                $updateData['tautan_atau_berkas'] = $h5pResult['url'];
                $updateData['tipe_materi'] = 'h5p';
            } catch (\Throwable $e) {
                return response()->json(['message' => 'Gagal memproses berkas H5P: ' . $e->getMessage()], 422);
            }
        } elseif ($request->hasFile('file_video')) {
            if ($materi->tipe_materi === 'pdf' && $materi->tautan_atau_berkas) {
                $oldPath = str_replace('/storage/', '', $materi->tautan_atau_berkas);
                \Illuminate\Support\Facades\Storage::disk('public')->delete($oldPath);
            }
            if ($materi->tipe_materi === 'scorm') {
                $scormService->deleteScormByUrl($materi->tautan_atau_berkas);
            }
            if ($materi->tipe_materi === 'h5p') {
                $h5pService->deleteH5pByUrl($materi->tautan_atau_berkas);
            }
            if ($materi->tipe_materi === 'video_embed' && $materi->tautan_atau_berkas && str_contains($materi->tautan_atau_berkas, '/storage/materi_video/')) {
                $oldPath = str_replace('/storage/', '', $materi->tautan_atau_berkas);
                \Illuminate\Support\Facades\Storage::disk('public')->delete($oldPath);
            }
            $path = $request->file('file_video')->store('materi_video', 'public');
            if (!$path) {
                return response()->json([
                    'message' => 'Gagal memperbarui berkas video ke server. Operasi dibatalkan.'
                ], 500);
            }
            $updateData['tautan_atau_berkas'] = '/storage/' . $path;
            $updateData['tipe_materi'] = 'video_embed';
        } elseif ($request->has('tautan_atau_berkas_embed') && in_array($newTipe, ['video_embed', 'h5p', 'scorm', 'tautan_web'])) {
            $raw = trim($request->tautan_atau_berkas_embed ?: '');
            if ($newTipe === 'tautan_web') {
                if (!empty($raw) && !preg_match('/^https?:\/\//i', $raw)) {
                    $raw = 'https://' . $raw;
                }
            } else {
                if (preg_match('/<iframe\b[^>]*\bsrc=["\']([^"\']+)["\']/i', $raw, $matches)) {
                    $raw = $matches[1];
                }
            }
            if ($materi->tipe_materi === 'pdf' && $materi->tautan_atau_berkas) {
                $oldPath = str_replace('/storage/', '', $materi->tautan_atau_berkas);
                \Illuminate\Support\Facades\Storage::disk('public')->delete($oldPath);
            }
            if ($materi->tipe_materi === 'scorm' && $materi->tautan_atau_berkas !== $raw) {
                $scormService->deleteScormByUrl($materi->tautan_atau_berkas);
            }
            if ($materi->tipe_materi === 'h5p' && $materi->tautan_atau_berkas !== $raw) {
                $h5pService->deleteH5pByUrl($materi->tautan_atau_berkas);
            }
            if ($materi->tipe_materi === 'video_embed' && $materi->tautan_atau_berkas && str_contains($materi->tautan_atau_berkas, '/storage/materi_video/')) {
                $oldPath = str_replace('/storage/', '', $materi->tautan_atau_berkas);
                \Illuminate\Support\Facades\Storage::disk('public')->delete($oldPath);
            }
            $updateData['tautan_atau_berkas'] = $raw;
            $updateData['tipe_materi'] = $newTipe;
        }

        $materi->update($updateData);

        $this->rekalkulasiDurasiModul($modul->modul_id);
        \App\Services\CourseProgressService::syncCourseParticipants($modul->pembelajaran_id);

        return response()->json([
            'message' => 'Materi berhasil diperbarui',
            'data' => $materi,
            'status_pembelajaran' => $pembelajaran ? $pembelajaran->status : null
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $materi = \App\Models\Materi::findOrFail($id);
        $modul = \App\Models\Modul::find($materi->modul_id);

        if (!$modul || !$this->isPembelajaranAdmin($request->user(), $modul->pembelajaran_id)) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        $pembelajaran = \App\Models\Pembelajaran::find($modul->pembelajaran_id);
        if ($pembelajaran && ($pembelajaran->status === 'dipublikasikan' || $pembelajaran->dipublikasikan_pada !== null)) {
            if ($pembelajaran->status === 'dipublikasikan') {
                $pembelajaran->capturePublishedSnapshot(false);
            }
            $pembelajaran->update(['status' => 'menunggu_approval']);
            \App\Models\ValidasiPembelajaran::updateOrCreate(
                ['pembelajaran_id' => $pembelajaran->pembelajaran_id],
                [
                    'divalidasi_oleh_pengguna_id' => $request->user()->pengguna_id,
                    'status_validasi' => 'diajukan',
                    'catatan' => 'Materi pada kursus dihapus oleh Admin Komunitas. Menunggu validasi ulang Admin BKPSDM.'
                ]
            );
        }

        // Hapus berkas fisik jika bertipe PDF
        if ($materi->tipe_materi === 'pdf' && $materi->tautan_atau_berkas) {
            $filePath = str_replace('/storage/', '', $materi->tautan_atau_berkas);
            \Illuminate\Support\Facades\Storage::disk('public')->delete($filePath);
        }

        // Hapus folder SCORM jika bertipe SCORM lokal
        if ($materi->tipe_materi === 'scorm' && $materi->tautan_atau_berkas) {
            (new \App\Services\ScormService())->deleteScormByUrl($materi->tautan_atau_berkas);
        }

        // Hapus folder H5P jika bertipe H5P lokal
        if ($materi->tipe_materi === 'h5p' && $materi->tautan_atau_berkas) {
            (new \App\Services\H5pService())->deleteH5pByUrl($materi->tautan_atau_berkas);
        }

        // Hapus berkas fisik jika bertipe Video lokal
        if ($materi->tipe_materi === 'video_embed' && $materi->tautan_atau_berkas && str_contains($materi->tautan_atau_berkas, '/storage/materi_video/')) {
            $filePath = str_replace('/storage/', '', $materi->tautan_atau_berkas);
            \Illuminate\Support\Facades\Storage::disk('public')->delete($filePath);
        }

        $pembelajaranId = $modul->pembelajaran_id;
        $materi->delete();
        
        $this->rekalkulasiDurasiModul($modul->modul_id);
        \App\Services\CourseProgressService::syncCourseParticipants($pembelajaranId);

        return response()->json([
            'message' => 'Materi berhasil dihapus',
            'status_pembelajaran' => $pembelajaran ? $pembelajaran->status : null
        ]);
    }

}
