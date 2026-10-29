<?php

namespace App\Http\Controllers\Api\AdminKomunitas;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Pembelajaran;
use App\Models\KuesionerPembelajaran;
use App\Models\JawabanKuesionerPembelajaran;
use Illuminate\Support\Facades\DB;

class KuesionerController extends Controller
{
    private function isPembelajaranAdmin($user, $pembelajaran_id, bool $forWrite = true)
    {
        $pembelajaran = Pembelajaran::find($pembelajaran_id);
        if (!$pembelajaran) return false;

        return $forWrite
            ? $user->bisaMengelolaPembelajaran($pembelajaran)
            : $user->bisaMengelolaKomunitas($pembelajaran->komunitas_id);
    }

    public function index(Request $request, $pembelajaran_id)
    {
        $pembelajaran = Pembelajaran::findOrFail($pembelajaran_id);

        if (!$this->isPembelajaranAdmin($request->user(), $pembelajaran_id, false)) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        $kuesioner = KuesionerPembelajaran::where('pembelajaran_id', $pembelajaran_id)
            ->orderBy('urutan', 'asc')
            ->get();

        $totalResponden = JawabanKuesionerPembelajaran::whereHas('kuesioner', function($q) use ($pembelajaran_id) {
            $q->where('pembelajaran_id', $pembelajaran_id);
        })->distinct('pendaftaran_id')->count('pendaftaran_id');

        return response()->json([
            'message' => 'Daftar kuesioner berhasil diambil',
            'data' => $kuesioner,
            'total_responden' => $totalResponden,
        ]);
    }

    public function storeOrUpdate(Request $request, $pembelajaran_id)
    {
        $pembelajaran = Pembelajaran::findOrFail($pembelajaran_id);

        if (!$this->isPembelajaranAdmin($request->user(), $pembelajaran_id, true)) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        $request->validate([
            'soal' => 'required|array|min:1',
            'soal.*.pertanyaan' => 'required|string|max:1000',
            'soal.*.tipe_skala' => 'required|string|in:kepuasan,pemahaman,kustom',
            'soal.*.opsi_jawaban' => 'required|array|min:2',
            'soal.*.opsi_jawaban.*' => 'required|string|max:255',
            'soal.*.apakah_wajib' => 'nullable|boolean',
        ], [
            'soal.required' => 'Minimal harus ada 1 pertanyaan kuesioner evaluasi.',
            'soal.*.pertanyaan.required' => 'Setiap butir pertanyaan kuesioner wajib diisi teks pertanyaannya.',
            'soal.*.opsi_jawaban.min' => 'Setiap butir kuesioner minimal memiliki 2 opsi pilihan ganda.',
        ]);

        DB::beginTransaction();
        try {
            $existingList = KuesionerPembelajaran::where('pembelajaran_id', $pembelajaran_id)
                ->orderBy('urutan', 'asc')
                ->get()
                ->values();
            $existingIds = $existingList->pluck('kuesioner_id')->toArray();
            $keptIds = [];

            foreach ($request->soal as $index => $item) {
                $kuesionerId = $item['kuesioner_id'] ?? null;
                $data = [
                    'pembelajaran_id' => $pembelajaran_id,
                    'pertanyaan' => trim($item['pertanyaan']),
                    'tipe_skala' => $item['tipe_skala'] ?? 'kepuasan',
                    'opsi_jawaban' => $item['opsi_jawaban'],
                    'urutan' => $index + 1,
                    'apakah_wajib' => isset($item['apakah_wajib']) ? (bool)$item['apakah_wajib'] : true,
                ];

                if ($kuesionerId && in_array($kuesionerId, $existingIds)) {
                    $kuesioner = KuesionerPembelajaran::find($kuesionerId);
                    $kuesioner->update($data);
                    $keptIds[] = $kuesionerId;
                } elseif (!$kuesionerId && isset($existingList[$index]) && !in_array($existingList[$index]->kuesioner_id, $keptIds)) {
                    // Pertahankan kuesioner_id pada urutan yang sama agar jawaban peserta sebelumnya tidak terhapus
                    $existingItem = $existingList[$index];
                    $existingItem->update($data);
                    $keptIds[] = $existingItem->kuesioner_id;
                } else {
                    $newKuesioner = KuesionerPembelajaran::create($data);
                    $keptIds[] = $newKuesioner->kuesioner_id;
                }
            }

            $toDelete = array_diff($existingIds, $keptIds);
            if (!empty($toDelete)) {
                KuesionerPembelajaran::whereIn('kuesioner_id', $toDelete)->delete();
            }

            DB::commit();

            $updatedList = KuesionerPembelajaran::where('pembelajaran_id', $pembelajaran_id)
                ->orderBy('urutan', 'asc')
                ->get();

            return response()->json([
                'message' => 'Kuesioner evaluasi kursus berhasil disimpan',
                'data' => $updatedList
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal menyimpan kuesioner evaluasi: ' . $e->getMessage()
            ], 500);
        }
    }
}

