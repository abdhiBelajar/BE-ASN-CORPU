<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Pengguna;
use App\Models\PegawaiSimpeg;
use App\Services\SimpegApiService;

class PegawaiLookupController extends Controller
{
    /**
     * Mencari data pegawai berdasarkan NIP atau Nama untuk auto-fill form
     */
    public function lookup(Request $request)
    {
        $nip = trim($request->input('nip', ''));
        $nama = trim($request->input('nama', ''));

        if (empty($nip) && empty($nama)) {
            return response()->json([
                'success' => false,
                'message' => 'Parameter NIP atau Nama wajib diisi.',
                'data' => []
            ], 400);
        }

        // Validasi panjang minimum parameter untuk mencegah scraping direktori pegawai
        if (!empty($nama) && mb_strlen($nama) < 3) {
            return response()->json([
                'success' => false,
                'message' => 'Pencarian nama memerlukan minimal 3 karakter untuk menjaga kinerja sistem.',
                'data' => []
            ], 422);
        }

        if (!empty($nip) && strlen($nip) < 4) {
            return response()->json([
                'success' => false,
                'message' => 'Pencarian NIP memerlukan minimal 4 karakter numerik.',
                'data' => []
            ], 422);
        }

        // 1. Pencarian spesifik berdasarkan NIP
        if (!empty($nip)) {
            // Cek di tabel pengguna
            $user = Pengguna::where('nip', $nip)->first();
            if ($user) {
                return response()->json([
                    'success' => true,
                    'found' => true,
                    'data' => [
                        'nip' => $user->nip,
                        'nama_lengkap' => $user->nama_lengkap,
                        'jabatan' => $user->jabatan,
                        'rumpun_jabatan' => $user->rumpun_jabatan,
                        'unit_kerja' => $user->unit_kerja,
                        'source' => 'pengguna'
                    ]
                ]);
            }

            // Cek di tabel pegawai_simpegs
            $simpeg = PegawaiSimpeg::where('nip', $nip)->first();
            if ($simpeg) {
                return response()->json([
                    'success' => true,
                    'found' => true,
                    'data' => [
                        'nip' => $simpeg->nip,
                        'nama_lengkap' => $simpeg->nama_lengkap,
                        'jabatan' => $simpeg->jabatan,
                        'rumpun_jabatan' => $simpeg->rumpun_jabatan,
                        'unit_kerja' => $simpeg->unit_kerja,
                        'source' => 'simpeg'
                    ]
                ]);
            }

            // Cek via SimpegApiService (mock / external API)
            try {
                $service = app(SimpegApiService::class);
                $apiPegawai = $service->getPegawaiByNip($nip);
                if ($apiPegawai) {
                    return response()->json([
                        'success' => true,
                        'found' => true,
                        'data' => [
                            'nip' => $nip,
                            'nama_lengkap' => $apiPegawai['nama_lengkap'],
                            'jabatan' => $apiPegawai['jabatan'] ?? null,
                            'rumpun_jabatan' => $apiPegawai['rumpun_jabatan'] ?? 'JF',
                            'unit_kerja' => $apiPegawai['unit_kerja'] ?? null,
                            'source' => 'api_simpeg'
                        ]
                    ]);
                }
            } catch (\Throwable $e) {}

            return response()->json([
                'success' => true,
                'found' => false,
                'message' => 'Data pegawai dengan NIP tersebut tidak ditemukan.',
                'data' => null
            ]);
        }

        // 2. Pencarian autocomplete berdasarkan Nama (dengan sanitasi LIKE wildcard)
        if (!empty($nama)) {
            $escapedNama = addcslashes($nama, '%_\\');
            $results = collect();

            // A. Ambil dari pengguna
            $users = Pengguna::where('nama_lengkap', 'like', "%{$escapedNama}%")
                ->limit(10)
                ->get(['nip', 'nama_lengkap', 'jabatan', 'rumpun_jabatan', 'unit_kerja']);

            foreach ($users as $u) {
                $results->push([
                    'nip' => $u->nip,
                    'nama_lengkap' => $u->nama_lengkap,
                    'jabatan' => $u->jabatan,
                    'rumpun_jabatan' => $u->rumpun_jabatan,
                    'unit_kerja' => $u->unit_kerja,
                ]);
            }

            // B. Ambil dari simpeg
            if ($results->count() < 10) {
                $simpegs = PegawaiSimpeg::where('nama_lengkap', 'like', "%{$escapedNama}%")
                    ->whereNotIn('nip', $results->pluck('nip'))
                    ->limit(10 - $results->count())
                    ->get(['nip', 'nama_lengkap', 'jabatan', 'rumpun_jabatan', 'unit_kerja']);

                foreach ($simpegs as $s) {
                    $results->push([
                        'nip' => $s->nip,
                        'nama_lengkap' => $s->nama_lengkap,
                        'jabatan' => $s->jabatan,
                        'rumpun_jabatan' => $s->rumpun_jabatan,
                        'unit_kerja' => $s->unit_kerja,
                    ]);
                }
            }

            // C. Fallback ke mock data SimpegApiService jika hasil masih kurang
            if ($results->count() < 10) {
                $mockList = [
                    '198001012005011001' => ['nama_lengkap' => 'Budi Santoso, S.Kom', 'jabatan' => 'Pranata Komputer Ahli Muda', 'rumpun_jabatan' => 'JF', 'unit_kerja' => 'Diskominfosandi'],
                    '199001012015011002' => ['nama_lengkap' => 'Andi Wijaya, S.E.', 'jabatan' => 'Analis Kepegawaian Ahli Pertama', 'rumpun_jabatan' => 'JA', 'unit_kerja' => 'BKPSDM'],
                    '197501011995011003' => ['nama_lengkap' => 'Dr. Ni Made Ayu', 'jabatan' => 'Kepala Dinas', 'rumpun_jabatan' => 'JPT', 'unit_kerja' => 'Dinas Kesehatan'],
                    '199501012020011004' => ['nama_lengkap' => 'Putu Eka', 'jabatan' => 'Pengadministrasi Umum', 'rumpun_jabatan' => 'JP', 'unit_kerja' => 'Sekretariat Daerah'],
                    '199805122022031001' => ['nama_lengkap' => 'Kadek Dwi Permana, S.Pd', 'jabatan' => 'Guru Ahli Pertama', 'rumpun_jabatan' => 'JF', 'unit_kerja' => 'Disdikpora'],
                    '199208152019032002' => ['nama_lengkap' => 'Luh Made Sukmawati, S.Tr.Keb', 'jabatan' => 'Bidan Terampil', 'rumpun_jabatan' => 'JF', 'unit_kerja' => 'Puskesmas Buleleng I'],
                ];

                $existingNips = $results->pluck('nip')->toArray();
                foreach ($mockList as $mNip => $mVal) {
                    if (stripos($mVal['nama_lengkap'], $nama) !== false && !in_array($mNip, $existingNips)) {
                        $results->push([
                            'nip' => $mNip,
                            'nama_lengkap' => $mVal['nama_lengkap'],
                            'jabatan' => $mVal['jabatan'],
                            'rumpun_jabatan' => $mVal['rumpun_jabatan'],
                            'unit_kerja' => $mVal['unit_kerja'],
                        ]);
                        if ($results->count() >= 10) break;
                    }
                }
            }

            return response()->json([
                'success' => true,
                'found' => $results->isNotEmpty(),
                'total' => $results->count(),
                'data' => $results->values()
            ]);
        }
    }
}
