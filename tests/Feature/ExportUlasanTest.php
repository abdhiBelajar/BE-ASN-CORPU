<?php

namespace Tests\Feature;

use App\Models\Komunitas;
use App\Models\Pembelajaran;
use App\Models\PendaftaranPembelajaran;
use App\Models\Pengguna;
use App\Models\UlasanPembelajaran;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ExportUlasanTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $nip, string $nama, string $peran = 'peserta'): Pengguna
    {
        return Pengguna::create([
            'nip' => $nip,
            'nama_lengkap' => $nama,
            'email' => $nip . '@test.local',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'peran' => $peran,
            'unit_kerja' => 'BKPSDM Buleleng',
            'status' => 'aktif',
        ]);
    }

    public function test_admin_bkpsdm_can_export_ulasan_csv_with_filters_and_formula_sanitization(): void
    {
        $admin = $this->createUser('199001012020011001', 'Admin BKPSDM', 'admin_bkpsdm');
        $peserta1 = $this->createUser('199101012020011002', 'Gede Sutha Aryana', 'peserta');
        $peserta2 = $this->createUser('199201012020011003', 'Made Dewi Lestari', 'peserta');

        $kom1 = Komunitas::create([
            'nama_komunitas' => 'Komunitas JF Kesehatan',
            'rumpun_jabatan' => 'JF',
            'status' => 'aktif',
        ]);

        $kom2 = Komunitas::create([
            'nama_komunitas' => 'Komunitas Pengadaan',
            'rumpun_jabatan' => 'JF',
            'status' => 'aktif',
        ]);

        $course1 = Pembelajaran::create([
            'komunitas_id' => $kom1->komunitas_id,
            'dirancang_oleh_pengguna_id' => $admin->pengguna_id,
            'judul_pembelajaran' => 'Pelatihan Kesehatan Dasar',
            'deskripsi' => 'Deskripsi 1',
            'kategori' => 'Teknis',
            'capaian_pembelajaran' => 'Capaian 1',
            'nilai_kelulusan' => 70,
            'ringkasan_materi' => '-',
            'status' => 'dipublikasikan',
        ]);

        $course2 = Pembelajaran::create([
            'komunitas_id' => $kom2->komunitas_id,
            'dirancang_oleh_pengguna_id' => $admin->pengguna_id,
            'judul_pembelajaran' => 'Pelatihan Pengadaan Barang',
            'deskripsi' => 'Deskripsi 2',
            'kategori' => 'Manajerial',
            'capaian_pembelajaran' => 'Capaian 2',
            'nilai_kelulusan' => 70,
            'ringkasan_materi' => '-',
            'status' => 'dipublikasikan',
        ]);

        $p1 = PendaftaranPembelajaran::create([
            'pengguna_id' => $peserta1->pengguna_id,
            'pembelajaran_id' => $course1->pembelajaran_id,
            'status_pendaftaran' => 'lulus',
            'persentase_progres' => 100,
        ]);

        $p2 = PendaftaranPembelajaran::create([
            'pengguna_id' => $peserta2->pengguna_id,
            'pembelajaran_id' => $course2->pembelajaran_id,
            'status_pendaftaran' => 'lulus',
            'persentase_progres' => 100,
        ]);

        UlasanPembelajaran::create([
            'pendaftaran_id' => $p1->pendaftaran_id,
            'skor_rating' => 5,
            'teks_ulasan' => '=SUM(A1:A2) mantapp',
            'dikirim_pada' => now(),
        ]);

        UlasanPembelajaran::create([
            'pendaftaran_id' => $p2->pendaftaran_id,
            'skor_rating' => 3,
            'teks_ulasan' => 'Cukup baik',
            'dikirim_pada' => now()->subDay(),
        ]);

        // Export all
        $resAll = $this->actingAs($admin, 'sanctum')
            ->get('/api/admin-bkpsdm/laporan/ulasan/export');

        $resAll->assertOk();
        $this->assertStringContainsString('text/csv', (string) $resAll->headers->get('content-type'));
        $contentAll = $resAll->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $contentAll);
        $this->assertStringContainsString('Gede Sutha Aryana', $contentAll);
        $this->assertStringContainsString('Made Dewi Lestari', $contentAll);
        $this->assertStringContainsString("'=SUM(A1:A2) mantapp", $contentAll);

        // Export filtered by komunitas_id & skor_rating
        $resFiltered = $this->actingAs($admin, 'sanctum')
            ->get('/api/admin-bkpsdm/laporan/ulasan/export?komunitas_id=' . $kom1->komunitas_id . '&skor_rating=5');

        $resFiltered->assertOk();
        $contentFiltered = $resFiltered->streamedContent();
        $this->assertStringContainsString('Gede Sutha Aryana', $contentFiltered);
        $this->assertStringNotContainsString('Made Dewi Lestari', $contentFiltered);
    }
}
