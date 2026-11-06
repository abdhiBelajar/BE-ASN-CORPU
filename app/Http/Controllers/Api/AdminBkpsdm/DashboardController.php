<?php

namespace App\Http\Controllers\Api\AdminBkpsdm;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function index()
    {
        $totalPeserta = \App\Models\Pengguna::where('peran', 'peserta')->count();
        $userAktif = \App\Models\Pengguna::where('peran', 'peserta')->where('status', 'aktif')->count();
        $totalKomunitas = \App\Models\Komunitas::count();
        $komunitasAktif = \App\Models\Komunitas::where('status', 'aktif')->count();
        $totalSertifikat = \App\Models\Sertifikat::count(); // Asumsikan semua tersinkron adalah terverifikasi
        $kursusMenungguApproval = \App\Models\Pembelajaran::where('status', 'menunggu_approval')->count();

        $persentaseKeaktifan = $totalKomunitas > 0 
            ? round(($komunitasAktif / $totalKomunitas) * 100, 1) 
            : 0;

        // Trend sertifikat per bulan (6 bulan terakhir) - 1 query gabungan terindeks
        $sixMonthsAgo = \Carbon\Carbon::now()->subMonths(5)->startOfMonth();
        $monthlyCounts = \App\Models\Sertifikat::where('tanggal_terbit', '>=', $sixMonthsAgo->toDateString())
            ->selectRaw('DATE_FORMAT(tanggal_terbit, "%Y-%m") as ym, count(*) as total')
            ->groupBy('ym')
            ->pluck('total', 'ym')
            ->all();

        $trendSertifikat = [];
        for ($i = 5; $i >= 0; $i--) {
            $month = \Carbon\Carbon::now()->subMonths($i);
            $ym = $month->format('Y-m');
            $trendSertifikat[] = [
                'bulan' => $month->format('M'),
                'jumlah' => (int) ($monthlyCounts[$ym] ?? 0)
            ];
        }

        // Recent submitted/published courses (exclude drafts)
        $recentCourses = \App\Models\Pembelajaran::whereIn('status', ['menunggu_approval', 'dipublikasikan', 'ditolak'])
            ->with(['komunitas', 'perancang'])
            ->orderBy('dibuat_pada', 'desc')
            ->take(5)
            ->get();

        return response()->json([
            'message' => 'Dashboard Admin BKPSDM',
            'data' => [
                'statistik' => [
                    'total_peserta' => $totalPeserta,
                    'user_aktif' => $userAktif,
                    'total_komunitas' => $totalKomunitas,
                    'komunitas_aktif' => $komunitasAktif,
                    'sertifikat_terverifikasi' => $totalSertifikat,
                    'persentase_keaktifan_komunitas' => $persentaseKeaktifan,
                    'kursus_menunggu_approval' => $kursusMenungguApproval,
                ],
                'trend_sertifikat' => $trendSertifikat,
                'recent_courses' => $recentCourses
            ]
        ]);
    }
}
