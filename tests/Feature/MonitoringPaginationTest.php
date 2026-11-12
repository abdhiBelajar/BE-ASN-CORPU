<?php

namespace Tests\Feature;

use App\Models\KategoriKursus;
use App\Models\Komunitas;
use App\Models\Pembelajaran;
use App\Models\PendaftaranPembelajaran;
use App\Models\Pengguna;
use App\Models\PenggunaPeran;
use App\Models\Sertifikat;
use App\Models\UlasanPembelajaran;
use App\Models\ValidasiSertifikat;
use Database\Seeders\KomunitasUmumSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class MonitoringPaginationTest extends TestCase
{
    use RefreshDatabase;

    protected Pengguna $adminBkpsdm;
    protected Pembelajaran $courseA;
    protected Pembelajaran $courseB;

    protected function setUp(): void
    {
        parent::setUp();

        Komunitas::resetUmumIdCache();

        $this->adminBkpsdm = Pengguna::create([
            'nip' => '198001012005011011',
            'nama_lengkap' => 'Admin BKPSDM Pagination Test',
            'email' => 'admin.pagination@bkpsdm.go.id',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'admin_bkpsdm',
            'status' => 'aktif',
        ]);
        PenggunaPeran::create([
            'pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'peran' => 'admin_bkpsdm',
        ]);

        $this->seed(KomunitasUmumSeeder::class);
        $komunitasUmum = Komunitas::query()->umum()->first();

        $kategori = KategoriKursus::firstOrCreate(
            ['nama_kategori' => 'Manajemen ASN'],
            ['deskripsi' => 'Kategori pengujian']
        );

        $this->courseA = Pembelajaran::create([
            'komunitas_id' => $komunitasUmum->komunitas_id,
            'kategori_id' => $kategori->kategori_id,
            'judul_pembelajaran' => 'Pelatihan A',
            'kategori' => $kategori->nama_kategori,
            'capaian_pembelajaran' => 'Capaian',
            'ringkasan_materi' => 'Ringkasan',
            'nilai_kelulusan' => 70,
            'dirancang_oleh_pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'status' => 'dipublikasikan',
            'dipublikasikan_pada' => now(),
        ]);

        $this->courseB = Pembelajaran::create([
            'komunitas_id' => $komunitasUmum->komunitas_id,
            'kategori_id' => $kategori->kategori_id,
            'judul_pembelajaran' => 'Pelatihan B',
            'kategori' => $kategori->nama_kategori,
            'capaian_pembelajaran' => 'Capaian',
            'ringkasan_materi' => 'Ringkasan',
            'nilai_kelulusan' => 70,
            'dirancang_oleh_pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'status' => 'dipublikasikan',
            'dipublikasikan_pada' => now(),
        ]);
    }

    public function test_ulasan_endpoint_paginates_15_per_page_with_accurate_aggregate_stats(): void
    {
        $fixedTimestamp = now()->subHour();

        for ($i = 1; $i <= 20; $i++) {
            $nip = sprintf('199101012020121%03d', $i);
            $peserta = Pengguna::create([
                'nip' => $nip,
                'nama_lengkap' => "Peserta Ulasan {$i}",
                'email' => "ulasan{$i}@bkpsdm.go.id",
                'kata_sandi_hash' => Hash::make('Password123!'),
                'kata_sandi_diatur_pada' => now(),
                'peran' => 'peserta',
                'status' => 'aktif',
            ]);

            $course = $i <= 10 ? $this->courseA : $this->courseB;
            $pendaftaran = PendaftaranPembelajaran::create([
                'pengguna_id' => $peserta->pengguna_id,
                'pembelajaran_id' => $course->pembelajaran_id,
                'persentase_progres' => 100,
                'status_pendaftaran' => 'lulus',
                'diselesaikan_pada' => $fixedTimestamp,
            ]);

            UlasanPembelajaran::create([
                'pendaftaran_id' => $pendaftaran->pendaftaran_id,
                'skor_rating' => $i <= 15 ? 5 : 3,
                'teks_ulasan' => "Ulasan ke-{$i}",
                'dikirim_pada' => $fixedTimestamp,
            ]);
        }

        $res1 = $this->actingAs($this->adminBkpsdm)->getJson('/api/admin-bkpsdm/laporan/ulasan?page=1');
        $res1->assertOk()
            ->assertJsonPath('data.meta.current_page', 1)
            ->assertJsonPath('data.meta.last_page', 2)
            ->assertJsonPath('data.meta.per_page', 15)
            ->assertJsonPath('data.meta.total', 20)
            ->assertJsonPath('data.meta.from', 1)
            ->assertJsonPath('data.meta.to', 15)
            ->assertJsonPath('data.stats.total_ulasan', 20)
            ->assertJsonPath('data.stats.pelatihan_terulas', 2)
            ->assertJsonPath('data.stats.persen_puas', 75);

        $page1Ids = collect($res1->json('data.ulasan'))->pluck('ulasan_id')->all();
        $this->assertCount(15, $page1Ids);

        $res2 = $this->actingAs($this->adminBkpsdm)->getJson('/api/admin-bkpsdm/laporan/ulasan?page=2');
        $res2->assertOk()
            ->assertJsonPath('data.meta.current_page', 2)
            ->assertJsonPath('data.meta.last_page', 2)
            ->assertJsonPath('data.meta.per_page', 15)
            ->assertJsonPath('data.meta.total', 20)
            ->assertJsonPath('data.meta.from', 16)
            ->assertJsonPath('data.meta.to', 20);

        $page2Ids = collect($res2->json('data.ulasan'))->pluck('ulasan_id')->all();
        $this->assertCount(5, $page2Ids);
        $this->assertEmpty(array_intersect($page1Ids, $page2Ids));
    }

    public function test_riwayat_validasi_endpoint_paginates_15_per_page_without_overlap(): void
    {
        $fixedScannedAt = now()->subMinutes(30);
        $peserta = Pengguna::create([
            'nip' => '199201012020121001',
            'nama_lengkap' => 'Peserta QR Test',
            'email' => 'qr.test@bkpsdm.go.id',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'peserta',
            'status' => 'aktif',
        ]);

        $pendaftaran = PendaftaranPembelajaran::create([
            'pengguna_id' => $peserta->pengguna_id,
            'pembelajaran_id' => $this->courseA->pembelajaran_id,
            'persentase_progres' => 100,
            'status_pendaftaran' => 'lulus',
            'diselesaikan_pada' => now()->subDay(),
        ]);

        $sertifikat = Sertifikat::create([
            'pendaftaran_id' => $pendaftaran->pendaftaran_id,
            'nomor_sertifikat' => '800/9999/XI/BKPSDM/2026',
            'verification_code' => 'BKPSDM-' . Str::upper(Str::random(8)),
            'nama_lengkap_snapshot' => $peserta->nama_lengkap,
            'nip_snapshot' => $peserta->nip,
            'unit_kerja_snapshot' => 'BKPSDM',
            'jp_snapshot' => 5,
            'status_tte' => Sertifikat::STATUS_SIGNED,
            'tanggal_terbit' => now()->subDay(),
            'tautan_berkas' => 'certificates/dummy.pdf',
        ]);

        for ($i = 1; $i <= 20; $i++) {
            ValidasiSertifikat::create([
                'sertifikat_id' => $sertifikat->sertifikat_id,
                'nomor_sertifikat' => $sertifikat->nomor_sertifikat,
                'ip_address' => "192.168.1.{$i}",
                'user_agent' => 'TestAgent/1.0',
                'perangkat' => 'Desktop',
                'status_validasi' => 'valid',
                'scanned_at' => $fixedScannedAt,
            ]);
        }

        $res1 = $this->actingAs($this->adminBkpsdm)->getJson('/api/admin-bkpsdm/riwayat-validasi-sertifikat?page=1');
        $res1->assertOk()
            ->assertJsonPath('data.current_page', 1)
            ->assertJsonPath('data.last_page', 2)
            ->assertJsonPath('data.per_page', 15)
            ->assertJsonPath('data.total', 20)
            ->assertJsonPath('data.from', 1)
            ->assertJsonPath('data.to', 15);

        $page1Ids = collect($res1->json('data.data'))->pluck('id')->all();
        $this->assertCount(15, $page1Ids);

        $res2 = $this->actingAs($this->adminBkpsdm)->getJson('/api/admin-bkpsdm/riwayat-validasi-sertifikat?page=2');
        $res2->assertOk()
            ->assertJsonPath('data.current_page', 2)
            ->assertJsonPath('data.last_page', 2)
            ->assertJsonPath('data.per_page', 15)
            ->assertJsonPath('data.total', 20)
            ->assertJsonPath('data.from', 16)
            ->assertJsonPath('data.to', 20);

        $page2Ids = collect($res2->json('data.data'))->pluck('id')->all();
        $this->assertCount(5, $page2Ids);
        $this->assertEmpty(array_intersect($page1Ids, $page2Ids));
    }
}

