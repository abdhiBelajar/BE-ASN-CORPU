<?php

namespace Tests\Feature;

use App\Models\Komunitas;
use App\Models\Pembelajaran;
use App\Models\PendaftaranPembelajaran;
use App\Models\Pengguna;
use App\Models\PostTest;
use App\Models\RiwayatPostTest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ExportPesertaTest extends TestCase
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

    public function test_admin_bkpsdm_export_peserta_csv_includes_nilai_akhir_only_for_completed_participants(): void
    {
        $admin = $this->createUser('199001012020011001', 'Admin BKPSDM', 'admin_bkpsdm');
        $pesertaLulusMulti = $this->createUser('199101012020011002', 'Peserta Lulus Multi', 'peserta');
        $pesertaSelesai = $this->createUser('199201012020011003', 'Peserta Selesai', 'peserta');
        $pesertaMenunggu = $this->createUser('199301012020011004', 'Peserta Menunggu', 'peserta');
        $pesertaLulusTanpaPostTest = $this->createUser('199401012020011005', 'Peserta Tanpa Post Test', 'peserta');
        $pesertaBelumDaftar = $this->createUser('199501012020011006', 'Peserta Belum Daftar', 'peserta');

        $komunitas = Komunitas::create([
            'nama_komunitas' => 'Komunitas Pengadaan',
            'rumpun_jabatan' => 'JF',
            'status' => 'aktif',
        ]);

        $courseWithPostTest = Pembelajaran::create([
            'komunitas_id' => $komunitas->komunitas_id,
            'dirancang_oleh_pengguna_id' => $admin->pengguna_id,
            'judul_pembelajaran' => 'Pelatihan Dengan Post Test',
            'deskripsi' => 'Deskripsi 1',
            'kategori' => 'Teknis',
            'capaian_pembelajaran' => 'Capaian 1',
            'nilai_kelulusan' => 70,
            'ringkasan_materi' => '-',
            'status' => 'dipublikasikan',
        ]);

        $postTest = PostTest::create([
            'pembelajaran_id' => $courseWithPostTest->pembelajaran_id,
            'nilai_kelulusan' => 70,
            'maks_percobaan' => 3,
        ]);

        $courseWithoutPostTest = Pembelajaran::create([
            'komunitas_id' => $komunitas->komunitas_id,
            'dirancang_oleh_pengguna_id' => $admin->pengguna_id,
            'judul_pembelajaran' => 'Pelatihan Tanpa Post Test',
            'deskripsi' => 'Deskripsi 2',
            'kategori' => 'Manajerial',
            'capaian_pembelajaran' => 'Capaian 2',
            'nilai_kelulusan' => 70,
            'ringkasan_materi' => '-',
            'status' => 'dipublikasikan',
        ]);

        // 1. Peserta lulus dengan 2 percobaan (percobaan 1 gagal 60, percobaan 2 lulus 92.50)
        $p1 = PendaftaranPembelajaran::create([
            'pengguna_id' => $pesertaLulusMulti->pengguna_id,
            'pembelajaran_id' => $courseWithPostTest->pembelajaran_id,
            'status_pendaftaran' => 'lulus',
            'persentase_progres' => 100,
            'diselesaikan_pada' => now(),
        ]);

        RiwayatPostTest::create([
            'post_test_id' => $postTest->post_test_id,
            'pendaftaran_id' => $p1->pendaftaran_id,
            'percobaan_ke' => 1,
            'nilai' => 60.00,
            'apakah_lulus' => false,
            'jawaban_peserta_json' => [],
            'snapshot_soal_json' => [],
            'dikirim_pada' => now()->subHours(2),
        ]);

        RiwayatPostTest::create([
            'post_test_id' => $postTest->post_test_id,
            'pendaftaran_id' => $p1->pendaftaran_id,
            'percobaan_ke' => 2,
            'nilai' => 92.50,
            'apakah_lulus' => true,
            'jawaban_peserta_json' => [],
            'snapshot_soal_json' => [],
            'dikirim_pada' => now()->subHour(),
        ]);

        // 2. Peserta status selesai dengan nilai 85.00
        $p2 = PendaftaranPembelajaran::create([
            'pengguna_id' => $pesertaSelesai->pengguna_id,
            'pembelajaran_id' => $courseWithPostTest->pembelajaran_id,
            'status_pendaftaran' => 'selesai',
            'persentase_progres' => 100,
            'diselesaikan_pada' => now(),
        ]);

        RiwayatPostTest::create([
            'post_test_id' => $postTest->post_test_id,
            'pendaftaran_id' => $p2->pendaftaran_id,
            'percobaan_ke' => 1,
            'nilai' => 85.00,
            'apakah_lulus' => true,
            'jawaban_peserta_json' => [],
            'snapshot_soal_json' => [],
            'dikirim_pada' => now()->subMinutes(30),
        ]);

        // 3. Peserta belum selesai (menunggu_post_test) meski punya riwayat gagal nilai 50.00
        $p3 = PendaftaranPembelajaran::create([
            'pengguna_id' => $pesertaMenunggu->pengguna_id,
            'pembelajaran_id' => $courseWithPostTest->pembelajaran_id,
            'status_pendaftaran' => 'menunggu_post_test',
            'persentase_progres' => 100,
        ]);

        RiwayatPostTest::create([
            'post_test_id' => $postTest->post_test_id,
            'pendaftaran_id' => $p3->pendaftaran_id,
            'percobaan_ke' => 1,
            'nilai' => 50.00,
            'apakah_lulus' => false,
            'jawaban_peserta_json' => [],
            'snapshot_soal_json' => [],
            'dikirim_pada' => now()->subMinutes(15),
        ]);

        // 4. Peserta lulus pada kursus tanpa post-test
        PendaftaranPembelajaran::create([
            'pengguna_id' => $pesertaLulusTanpaPostTest->pengguna_id,
            'pembelajaran_id' => $courseWithoutPostTest->pembelajaran_id,
            'status_pendaftaran' => 'lulus',
            'persentase_progres' => 100,
            'diselesaikan_pada' => now(),
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->get('/api/admin-bkpsdm/laporan/peserta/export');

        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('content-type'));

        $rawCsv = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $rawCsv);

        $csvWithoutBom = substr($rawCsv, 3);
        $lines = array_values(array_filter(preg_split('/\r\n|\r|\n/', trim($csvWithoutBom))));
        $rows = array_map(fn($line) => str_getcsv($line), $lines);

        $headers = $rows[0];
        $statusIdx = array_search('Status', $headers, true);
        $nilaiIdx = array_search('Nilai Akhir', $headers, true);
        $tglSelesaiIdx = array_search('Tanggal Selesai', $headers, true);
        $nipIdx = array_search('NIP', $headers, true);

        $this->assertNotFalse($statusIdx);
        $this->assertNotFalse($nilaiIdx);
        $this->assertNotFalse($tglSelesaiIdx);
        $this->assertSame($statusIdx + 1, $nilaiIdx);
        $this->assertSame($nilaiIdx + 1, $tglSelesaiIdx);

        $byNip = [];
        foreach (array_slice($rows, 1) as $row) {
            $byNip[$row[$nipIdx]] = $row;
        }

        $this->assertSame('92.5', $byNip[$pesertaLulusMulti->nip][$nilaiIdx]);
        $this->assertSame('85', $byNip[$pesertaSelesai->nip][$nilaiIdx]);
        $this->assertSame("'-", $byNip[$pesertaMenunggu->nip][$nilaiIdx]);
        $this->assertSame("'-", $byNip[$pesertaLulusTanpaPostTest->nip][$nilaiIdx]);
        $this->assertSame("'-", $byNip[$pesertaBelumDaftar->nip][$nilaiIdx]);
    }
}
