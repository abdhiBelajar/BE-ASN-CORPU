<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\PendaftaranPembelajaran;

class MyCourseController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        $status = $request->input('status', 'all');

        $userAllPendaftarans = PendaftaranPembelajaran::where('pengguna_id', $user->pengguna_id)
            ->where(function($q) {
                $q->whereNull('status_persetujuan')->orWhere('status_persetujuan', 'disetujui');
            })
            ->get();
        foreach ($userAllPendaftarans as $uap) {
            \App\Services\CourseProgressService::syncUserProgress($uap);
        }

        $query = PendaftaranPembelajaran::where('pengguna_id', $user->pengguna_id)
            ->where(function($q) {
                $q->whereNull('status_persetujuan')->orWhere('status_persetujuan', 'disetujui');
            })
            ->with(['pembelajaran' => function($q) {
                $q->withCount('modul')->with('pembelajaranJp');
            }]);

        if ($status !== 'all') {
            // Mapping UI status to backend status:
            // Ketika kursus sudah 100% / lulus / selesai, tetap tampilkan di tab kursus peserta ('berjalan') agar tidak hilang,
            // dan juga tampil di tab 'selesai'.
            if ($status === 'berjalan') {
                $query->whereIn('status_pendaftaran', ['terdaftar', 'sedang_berjalan', 'menunggu_post_test', 'selesai', 'lulus']);
            } elseif ($status === 'selesai') {
                $query->where(function ($q) {
                    $q->whereIn('status_pendaftaran', ['selesai', 'lulus'])
                      ->orWhere('persentase_progres', '>=', 100);
                });
            } elseif ($status === 'menunggu') {
                $query->where('status_pendaftaran', 'menunggu_post_test');
            } else {
                $query->where('status_pendaftaran', $status);
            }
        }

        $sort = $request->input('sort', 'terbaru');
        if ($sort === 'terbaru') {
            $query->latest('terdaftar_pada');
        } else {
            // Need to join to sort by title, for simplicity we sort the collection after
        }

        $pendaftaran = $query->get();

        if ($sort === 'abjad') {
            $pendaftaran = $pendaftaran->sortBy(function($p) {
                return $p->pembelajaran->judul_pembelajaran ?? '';
            })->values();
        }

        $items = $pendaftaran->map(function($item) {
            $jp = $item->pembelajaran->pembelajaranJp->first();
            return [
                'pendaftaran_id' => $item->pendaftaran_id,
                'pembelajaran_id' => $item->pembelajaran_id,
                'image' => $item->pembelajaran->thumbnail_url,
                'thumbnail_url' => $item->pembelajaran->thumbnail_url,
                'category' => $item->pembelajaran->kategori ?? 'Lainnya',
                'title' => $item->pembelajaran->judul_pembelajaran,
                'description' => $item->pembelajaran->deskripsi,
                'jpl' => $jp ? $jp->jp_final : 0,
                'modules' => $item->pembelajaran->modul_count,
                'progress' => $item->persentase_progres,
                'status' => $item->status_pendaftaran,
                'terdaftar_pada' => $item->terdaftar_pada
            ];
        });

        // Grouping for frontend "sedang_berjalan", "selesai" stats
        $allUserPendaftaran = PendaftaranPembelajaran::where('pengguna_id', $user->pengguna_id)
            ->where(function($q) {
                $q->whereNull('status_persetujuan')->orWhere('status_persetujuan', 'disetujui');
            })
            ->get();
        $stats = [
            'total' => $allUserPendaftaran->count(),
            'berjalan' => $allUserPendaftaran->count(),
            'menunggu' => $allUserPendaftaran->where('status_pendaftaran', 'menunggu_post_test')->count(),
            'selesai' => $allUserPendaftaran->filter(function ($p) {
                return in_array($p->status_pendaftaran, ['selesai', 'lulus']) || (float)$p->persentase_progres >= 100;
            })->count(),
        ];

        return response()->json([
            'message' => 'Daftar pelatihanku berhasil diambil',
            'data' => [
                'courses' => $items,
                'stats' => $stats
            ]
        ]);
    }
}
