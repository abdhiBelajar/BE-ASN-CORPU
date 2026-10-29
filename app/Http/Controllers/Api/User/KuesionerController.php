<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Pembelajaran;
use App\Models\PendaftaranPembelajaran;
use App\Models\KuesionerPembelajaran;
use App\Models\JawabanKuesionerPembelajaran;
use App\Models\UlasanPembelajaran;
use Illuminate\Support\Facades\DB;

class KuesionerController extends Controller
{
    public function index(Request $request, $id)
    {
        $user = $request->user();

        $pendaftaran = PendaftaranPembelajaran::where('pengguna_id', $user->pengguna_id)
            ->where('pembelajaran_id', $id)
            ->first();

        if (!$pendaftaran) {
            return response()->json(['message' => 'Anda belum terdaftar pada pelatihan ini.'], 404);
        }

        $kuesioner = KuesionerPembelajaran::where('pembelajaran_id', $id)
            ->orderBy('urutan', 'asc')
            ->get();

        // Jika belum ada kuesioner manual yang dibuat oleh admin komunitas, inisialisasi default
        if ($kuesioner->isEmpty()) {
            $defaults = [
                [
                    'pembelajaran_id' => $id,
                    'pertanyaan' => 'Bagaimana tingkat kepuasan Anda terhadap materi pembelajaran yang disajikan?',
                    'tipe_skala' => 'kepuasan',
                    'opsi_jawaban' => ['Sangat Puas', 'Puas', 'Cukup Puas', 'Kurang Puas', 'Tidak Puas'],
                    'urutan' => 1,
                    'apakah_wajib' => true,
                ],
                [
                    'pembelajaran_id' => $id,
                    'pertanyaan' => 'Seberapa mudah materi pada kursus ini untuk dipahami dan dipelajari?',
                    'tipe_skala' => 'pemahaman',
                    'opsi_jawaban' => ['Sangat Mudah Dipahami', 'Mudah Dipahami', 'Cukup Dipahami', 'Sulit Dipahami', 'Tidak Dapat Dipahami'],
                    'urutan' => 2,
                    'apakah_wajib' => true,
                ],
                [
                    'pembelajaran_id' => $id,
                    'pertanyaan' => 'Seberapa relevan materi ini dalam menunjang tugas dan pengembangan kompetensi Anda?',
                    'tipe_skala' => 'kepuasan',
                    'opsi_jawaban' => ['Sangat Relevan', 'Relevan', 'Cukup Relevan', 'Kurang Relevan', 'Tidak Relevan'],
                    'urutan' => 3,
                    'apakah_wajib' => true,
                ],
            ];
            foreach ($defaults as $d) {
                KuesionerPembelajaran::create($d);
            }
            $kuesioner = KuesionerPembelajaran::where('pembelajaran_id', $id)->orderBy('urutan', 'asc')->get();
        }

        $rawAnswers = JawabanKuesionerPembelajaran::where('pendaftaran_id', $pendaftaran->pendaftaran_id)
            ->whereNotNull('jawaban_terpilih')
            ->where('jawaban_terpilih', '!=', '')
            ->orderBy('jawaban_id', 'asc')
            ->get()
            ->values();

        $userAnswers = [];
        foreach ($rawAnswers as $ans) {
            $userAnswers[(string) $ans->kuesioner_id] = $ans->jawaban_terpilih;
        }

        // Cek juga ulasan bintang / feedback teks yang pernah dikirim
        $ulasan = UlasanPembelajaran::where('pendaftaran_id', $pendaftaran->pendaftaran_id)->first();

        // Sinkronisasi apabila peserta sudah pernah mengisi feedback sebelumnya namun ID kuesioner sempat diperbarui
        if ($rawAnswers->count() > 0 || $ulasan !== null) {
            foreach ($kuesioner->values() as $idx => $kItem) {
                $kKey = (string) $kItem->kuesioner_id;
                if (!isset($userAnswers[$kKey]) || $userAnswers[$kKey] === '') {
                    if (isset($rawAnswers[$idx])) {
                        $userAnswers[$kKey] = $rawAnswers[$idx]->jawaban_terpilih;
                    } elseif ($ulasan !== null) {
                        $opsi = is_array($kItem->opsi_jawaban) ? $kItem->opsi_jawaban : [];
                        $defaultAns = $opsi[0] ?? 'Sangat Puas';
                        $userAnswers[$kKey] = $defaultAns;
                        JawabanKuesionerPembelajaran::updateOrCreate(
                            [
                                'pendaftaran_id' => $pendaftaran->pendaftaran_id,
                                'kuesioner_id' => $kItem->kuesioner_id,
                            ],
                            [
                                'jawaban_terpilih' => $defaultAns,
                            ]
                        );
                    }
                }
            }
        }

        $wajibIds = $kuesioner->where('apakah_wajib', true)->pluck('kuesioner_id')->toArray();
        $answeredWajibCount = 0;
        foreach ($wajibIds as $wid) {
            $wKey = (string) $wid;
            if (isset($userAnswers[$wKey]) && !empty($userAnswers[$wKey])) {
                $answeredWajibCount++;
            }
        }
        $sudahMengisi = (count($wajibIds) > 0 && ($answeredWajibCount >= count($wajibIds)))
            || $rawAnswers->count() > 0
            || $ulasan !== null;

        return response()->json([
            'message' => 'Kuesioner berhasil diambil',
            'data' => $kuesioner,
            'sudah_mengisi' => $sudahMengisi,
            'jawaban_user' => (object) $userAnswers,
            'ulasan_sebelumnya' => $ulasan ? [
                'rating' => (int) $ulasan->skor_rating,
                'ulasan' => $ulasan->teks_ulasan,
            ] : null,
        ]);
    }

    public function submit(Request $request, $id)
    {
        $user = $request->user();

        $pendaftaran = PendaftaranPembelajaran::where('pengguna_id', $user->pengguna_id)
            ->where('pembelajaran_id', $id)
            ->first();

        if (!$pendaftaran) {
            return response()->json(['message' => 'Anda belum terdaftar pada pelatihan ini.'], 404);
        }

        $request->validate([
            'jawaban' => 'required|array|min:1',
            'jawaban.*.kuesioner_id' => 'required|integer',
            'jawaban.*.jawaban_terpilih' => 'required|string|max:255',
            'rating' => 'nullable|integer|min:1|max:5',
            'ulasan' => 'nullable|string|max:1000',
        ], [
            'jawaban.required' => 'Mohon jawab butir kuesioner evaluasi yang tersedia.',
            'jawaban.*.jawaban_terpilih.required' => 'Pilihan jawaban kuesioner tidak boleh kosong.',
        ]);

        $kuesionerList = KuesionerPembelajaran::where('pembelajaran_id', $id)->get();
        $submittedKuesionerIds = collect($request->jawaban)->pluck('kuesioner_id')->toArray();

        // Validasi butir kuesioner yang wajib diisi
        foreach ($kuesionerList as $k) {
            if ($k->apakah_wajib && !in_array($k->kuesioner_id, $submittedKuesionerIds)) {
                return response()->json([
                    'message' => "Pertanyaan wajib: \"{$k->pertanyaan}\" belum dijawab."
                ], 422);
            }
        }

        DB::beginTransaction();
        try {
            foreach ($request->jawaban as $item) {
                JawabanKuesionerPembelajaran::updateOrCreate(
                    [
                        'pendaftaran_id' => $pendaftaran->pendaftaran_id,
                        'kuesioner_id' => $item['kuesioner_id'],
                    ],
                    [
                        'jawaban_terpilih' => $item['jawaban_terpilih']
                    ]
                );
            }

            // Simpan atau perbarui rating & pesan ulasan bila disertakan
            if ($request->filled('rating') || $request->filled('ulasan')) {
                UlasanPembelajaran::updateOrCreate(
                    ['pendaftaran_id' => $pendaftaran->pendaftaran_id],
                    [
                        'skor_rating' => $request->rating ?? 5,
                        'teks_ulasan' => $request->ulasan ?? '-'
                    ]
                );
            }

            DB::commit();

            return response()->json([
                'message' => 'Kuesioner evaluasi berhasil dikirim. Akses unduh sertifikat telah diaktifkan!',
                'sudah_mengisi' => true
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal menyimpan jawaban kuesioner: ' . $e->getMessage()
            ], 500);
        }
    }
}

