<?php

namespace Tests\Feature;

use App\Models\AdminKomunitas;
use App\Models\KategoriKursus;
use App\Models\Komunitas;
use App\Models\Pembelajaran;
use App\Models\PendaftaranPembelajaran;
use App\Models\Pengguna;
use App\Models\PenggunaPeran;
use App\Models\Sertifikat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProgressPercentageByActiveAsnTest extends TestCase
{
    use RefreshDatabase;

    protected Pengguna $rootUser;
    protected Pengguna $adminBkpsdm;
    protected Pengguna $adminKomunitas;
    protected Komunitas $komunitasA;
    protected Komunitas $komunitasKosong;
    protected Pembelajaran $course1;
    protected Pembelajaran $course2;

    protected function setUp(): void
    {
        parent::setUp();

        Komunitas::resetUmumIdCache();

        // Akun root sistem — harus dikecualikan dari penyebut ASN aktif maupun pembilang
        $this->rootUser = $this->createUser('root', 'Root System', 'root', 'aktif');

        // 2 akun admin aktif non-root (ikut dihitung sebagai ASN aktif)
        $this->adminBkpsdm = $this->createUser('198001012005011001', 'Admin BKPSDM', 'admin_bkpsdm', 'aktif');
        $this->adminKomunitas = $this->createUser('198501012010011002', 'Admin Komunitas', 'admin_komunitas', 'aktif');

        // 3 akun peserta aktif
        $peserta1 = $this->createUser('199101012020011001', 'ASN Aktif Lulus Multi', 'peserta', 'aktif');
        $peserta2 = $this->createUser('199201012020011002', 'ASN Aktif Sertifikat', 'peserta', 'aktif');
        $peserta3 = $this->createUser('199301012020011003', 'ASN Aktif Sedang Belajar', 'peserta', 'aktif');

        // 1 akun peserta nonaktif yang pernah lulus + punya sertifikat (harus dikecualikan)
        $pesertaNonaktif = $this->createUser('199401012020011004', 'ASN Nonaktif Lulus', 'peserta', 'nonaktif');

        // Total ASN aktif non-root = 5 (adminBkpsdm, adminKomunitas, peserta1, peserta2, peserta3)

        $this->komunitasA = Komunitas::create([
            'nama_komunitas' => 'Komunitas Uji Progres',
            'deskripsi' => 'Komunitas untuk uji formula persentase progres',
            'rumpun_jabatan' => 'JF',
            'dibuat_oleh_pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'status' => 'aktif',
        ]);

        $this->komunitasKosong = Komunitas::create([
            'nama_komunitas' => 'Komunitas Tanpa Lulusan',
            'deskripsi' => 'Komunitas kosong',
            'rumpun_jabatan' => 'JA',
            'dibuat_oleh_pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'status' => 'aktif',
        ]);

        AdminKomunitas::create([
            'pengguna_id' => $this->adminKomunitas->pengguna_id,
            'komunitas_id' => $this->komunitasA->komunitas_id,
        ]);

        $kategori = KategoriKursus::firstOrCreate(
            ['nama_kategori' => 'Manajemen ASN'],
            ['deskripsi' => 'Kategori pengujian']
        );

        $this->course1 = Pembelajaran::create([
            'komunitas_id' => $this->komunitasA->komunitas_id,
            'kategori_id' => $kategori->kategori_id,
            'judul_pembelajaran' => 'Pelatihan 1',
            'kategori' => $kategori->nama_kategori,
            'capaian_pembelajaran' => 'Capaian',
            'ringkasan_materi' => 'Ringkasan',
            'nilai_kelulusan' => 70,
            'dirancang_oleh_pengguna_id' => $this->adminKomunitas->pengguna_id,
            'status' => 'dipublikasikan',
            'dipublikasikan_pada' => now(),
        ]);

        $this->course2 = Pembelajaran::create([
            'komunitas_id' => $this->komunitasA->komunitas_id,
            'kategori_id' => $kategori->kategori_id,
            'judul_pembelajaran' => 'Pelatihan 2',
            'kategori' => $kategori->nama_kategori,
            'capaian_pembelajaran' => 'Capaian',
            'ringkasan_materi' => 'Ringkasan',
            'nilai_kelulusan' => 70,
            'dirancang_oleh_pengguna_id' => $this->adminKomunitas->pengguna_id,
            'status' => 'dipublikasikan',
            'dipublikasikan_pada' => now(),
        ]);

        // peserta1 lulus di course1 DAN selesai di course2 (tetap dihitung 1 ASN unik untuk komunitas, 1 di course1, 1 di course2)
        $p1c1 = PendaftaranPembelajaran::create([
            'pengguna_id' => $peserta1->pengguna_id,
            'pembelajaran_id' => $this->course1->pembelajaran_id,
            'persentase_progres' => 100,
            'status_pendaftaran' => 'lulus',
            'diselesaikan_pada' => now()->subDays(2),
        ]);
        Sertifikat::create([
            'pendaftaran_id' => $p1c1->pendaftaran_id,
            'nomor_sertifikat' => '800/1001/XI/BKPSDM/2026',
            'verification_code' => 'P1C1-' . Str::upper(Str::random(6)),
            'nama_lengkap_snapshot' => $peserta1->nama_lengkap,
            'nip_snapshot' => $peserta1->nip,
            'unit_kerja_snapshot' => 'BKPSDM',
            'jp_snapshot' => 5,
            'tanggal_terbit' => now()->subDays(2),
            'tautan_berkas' => 'certificates/p1c1.pdf',
        ]);

        PendaftaranPembelajaran::create([
            'pengguna_id' => $peserta1->pengguna_id,
            'pembelajaran_id' => $this->course2->pembelajaran_id,
            'persentase_progres' => 100,
            'status_pendaftaran' => 'selesai',
            'diselesaikan_pada' => now()->subDay(),
        ]);

        // peserta2 memiliki sertifikat di course1 (meski status_pendaftaran misal sedang_berjalan/menunggu) -> tetap terhitung lulus/terbit sertifikat
        $p2c1 = PendaftaranPembelajaran::create([
            'pengguna_id' => $peserta2->pengguna_id,
            'pembelajaran_id' => $this->course1->pembelajaran_id,
            'persentase_progres' => 90,
            'status_pendaftaran' => 'sedang_berjalan',
        ]);
        Sertifikat::create([
            'pendaftaran_id' => $p2c1->pendaftaran_id,
            'nomor_sertifikat' => '800/1002/XI/BKPSDM/2026',
            'verification_code' => 'P2C1-' . Str::upper(Str::random(6)),
            'nama_lengkap_snapshot' => $peserta2->nama_lengkap,
            'nip_snapshot' => $peserta2->nip,
            'unit_kerja_snapshot' => 'BKPSDM',
            'jp_snapshot' => 5,
            'tanggal_terbit' => now()->subDay(),
            'tautan_berkas' => 'certificates/p2c1.pdf',
        ]);

        // peserta3 sedang belajar di course1 (progres 80%, belum lulus & belum ada sertifikat) -> tidak dihitung di pembilang
        PendaftaranPembelajaran::create([
            'pengguna_id' => $peserta3->pengguna_id,
            'pembelajaran_id' => $this->course1->pembelajaran_id,
            'persentase_progres' => 80,
            'status_pendaftaran' => 'sedang_berjalan',
        ]);

        // pesertaNonaktif lulus + punya sertifikat di course1 -> harus dikecualikan dari pembilang & penyebut
        $pNon = PendaftaranPembelajaran::create([
            'pengguna_id' => $pesertaNonaktif->pengguna_id,
            'pembelajaran_id' => $this->course1->pembelajaran_id,
            'persentase_progres' => 100,
            'status_pendaftaran' => 'lulus',
            'diselesaikan_pada' => now()->subDay(),
        ]);
        Sertifikat::create([
            'pendaftaran_id' => $pNon->pendaftaran_id,
            'nomor_sertifikat' => '800/1003/XI/BKPSDM/2026',
            'verification_code' => 'PNON-' . Str::upper(Str::random(6)),
            'nama_lengkap_snapshot' => $pesertaNonaktif->nama_lengkap,
            'nip_snapshot' => $pesertaNonaktif->nip,
            'unit_kerja_snapshot' => 'BKPSDM',
            'jp_snapshot' => 5,
            'tanggal_terbit' => now()->subDay(),
            'tautan_berkas' => 'certificates/pnon.pdf',
        ]);
    }

    private function createUser(string $nip, string $nama, string $peran, string $status): Pengguna
    {
        $user = Pengguna::create([
            'nip' => $nip,
            'nama_lengkap' => $nama,
            'email' => $nip . '@test.local',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => $peran,
            'unit_kerja' => 'BKPSDM Buleleng',
            'status' => $status,
        ]);

        PenggunaPeran::create([
            'pengguna_id' => $user->pengguna_id,
            'peran' => $peran,
        ]);

        return $user;
    }

    public function test_progress_percentage_uses_graduated_or_certified_unique_active_asn_over_total_active_non_root_asn(): void
    {
        // Penyebut: 5 ASN aktif non-root (root & pesertaNonaktif dikecualikan)
        $this->assertSame(5, Pengguna::asnAktif()->count());

        // 1. Admin Komunitas - Laporan Progres:
        // Pembilang komunitas = 2 ASN unik (peserta1, peserta2) -> 2 / 5 * 100 = 40.0%
        $resKomLaporan = $this->actingAs($this->adminKomunitas, 'sanctum')
            ->getJson('/api/admin-komunitas/laporan-progress?tab=peserta');
        $resKomLaporan->assertOk();
        $this->assertEquals(40.0, $resKomLaporan->json('data.stats.rata_rata_progres'));

        // 2. Admin Komunitas - Dashboard:
        // stats.rataProgres = 2 / 5 * 100 = 40.0%
        // course1 = 2 / 5 * 100 = 40.0%, course2 = 1 / 5 * 100 = 20.0%
        $resKomDash = $this->actingAs($this->adminKomunitas, 'sanctum')
            ->getJson('/api/admin-komunitas/dashboard');
        $resKomDash->assertOk();
        $this->assertEquals(40.0, $resKomDash->json('data.stats.rataProgres'));

        $kursusTerbaru = collect($resKomDash->json('data.kursus_terbaru'));
        $c1 = $kursusTerbaru->firstWhere('pembelajaran_id', $this->course1->pembelajaran_id);
        $c2 = $kursusTerbaru->firstWhere('pembelajaran_id', $this->course2->pembelajaran_id);
        $this->assertNotNull($c1);
        $this->assertNotNull($c2);
        $this->assertEquals(40.0, $c1['rata_rata_progres']);
        $this->assertEquals(20.0, $c2['rata_rata_progres']);

        // 3. Admin BKPSDM - Monitoring & Laporan (tanpa filter):
        // Pembilang = 2 ASN unik -> 2 / 5 * 100 = 40.0%
        $resBkpsdmAll = $this->actingAs($this->adminBkpsdm, 'sanctum')
            ->getJson('/api/admin-bkpsdm/laporan/peserta');
        $resBkpsdmAll->assertOk();
        $this->assertEquals(40.0, $resBkpsdmAll->json('stats.progres_rata_rata'));

        // 4. Admin BKPSDM - Monitoring & Laporan (filter pembelajaran_id = course2):
        // Pembilang = 1 ASN unik (peserta1) -> 1 / 5 * 100 = 20.0%
        $resBkpsdmCourse2 = $this->actingAs($this->adminBkpsdm, 'sanctum')
            ->getJson('/api/admin-bkpsdm/laporan/peserta?pembelajaran_id=' . $this->course2->pembelajaran_id);
        $resBkpsdmCourse2->assertOk();
        $this->assertEquals(20.0, $resBkpsdmCourse2->json('stats.progres_rata_rata'));

        // 5. Admin BKPSDM - Monitoring & Laporan (komunitas kosong):
        // Pembilang = 0 -> 0.0%
        $resBkpsdmKosong = $this->actingAs($this->adminBkpsdm, 'sanctum')
            ->getJson('/api/admin-bkpsdm/laporan/peserta?komunitas_id=' . $this->komunitasKosong->komunitas_id);
        $resBkpsdmKosong->assertOk();
        $this->assertEquals(0.0, $resBkpsdmKosong->json('stats.progres_rata_rata'));
    }
}
