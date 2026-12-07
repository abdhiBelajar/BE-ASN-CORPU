<?php

namespace Tests\Feature;

use App\Models\AdminKomunitas;
use App\Models\KategoriKursus;
use App\Models\Komunitas;
use App\Models\Pembelajaran;
use App\Models\PendaftaranPembelajaran;
use App\Models\Pengguna;
use App\Models\PenggunaPeran;
use App\Models\UlasanPembelajaran;
use Database\Seeders\KomunitasUmumSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminKomunitasUlasanPaginationTest extends TestCase
{
    use RefreshDatabase;

    protected Pengguna $adminJF;
    protected Pengguna $adminOther;
    protected Pembelajaran $course;

    protected function setUp(): void
    {
        parent::setUp();

        Komunitas::resetUmumIdCache();
        $this->seed(KomunitasUmumSeeder::class);

        $creator = Pengguna::create([
            'nip' => '198001012005011099',
            'nama_lengkap' => 'Creator Admin',
            'email' => 'creator@bkpsdm.go.id',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'admin_bkpsdm',
            'status' => 'aktif',
        ]);
        PenggunaPeran::create([
            'pengguna_id' => $creator->pengguna_id,
            'peran' => 'admin_bkpsdm',
        ]);

        $komunitasJF = Komunitas::create([
            'nama_komunitas' => 'Komunitas JF Review Test',
            'deskripsi' => 'Komunitas pengujian ulasan',
            'rumpun_jabatan' => 'JF',
            'dibuat_oleh_pengguna_id' => $creator->pengguna_id,
            'status' => 'aktif',
        ]);

        $komunitasOther = Komunitas::create([
            'nama_komunitas' => 'Komunitas Lain',
            'deskripsi' => 'Komunitas lain untuk uji otorisasi',
            'rumpun_jabatan' => 'JPT',
            'dibuat_oleh_pengguna_id' => $creator->pengguna_id,
            'status' => 'aktif',
        ]);

        $this->adminJF = Pengguna::create([
            'nip' => '198501012010011021',
            'nama_lengkap' => 'Admin Komunitas JF',
            'email' => 'admin.jf.ulasan@bkpsdm.go.id',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'admin_komunitas',
            'rumpun_jabatan' => 'JF',
            'status' => 'aktif',
        ]);
        PenggunaPeran::create([
            'pengguna_id' => $this->adminJF->pengguna_id,
            'peran' => 'admin_komunitas',
        ]);
        AdminKomunitas::create([
            'pengguna_id' => $this->adminJF->pengguna_id,
            'komunitas_id' => $komunitasJF->komunitas_id,
        ]);

        $this->adminOther = Pengguna::create([
            'nip' => '198501012010011022',
            'nama_lengkap' => 'Admin Komunitas Lain',
            'email' => 'admin.other.ulasan@bkpsdm.go.id',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'admin_komunitas',
            'rumpun_jabatan' => 'JPT',
            'status' => 'aktif',
        ]);
        PenggunaPeran::create([
            'pengguna_id' => $this->adminOther->pengguna_id,
            'peran' => 'admin_komunitas',
        ]);
        AdminKomunitas::create([
            'pengguna_id' => $this->adminOther->pengguna_id,
            'komunitas_id' => $komunitasOther->komunitas_id,
        ]);

        $kategori = KategoriKursus::firstOrCreate(
            ['nama_kategori' => 'Manajemen ASN'],
            ['deskripsi' => 'Kategori pengujian']
        );

        $this->course = Pembelajaran::create([
            'komunitas_id' => $komunitasJF->komunitas_id,
            'kategori_id' => $kategori->kategori_id,
            'judul_pembelajaran' => 'Pelatihan Evaluasi JF',
            'kategori' => $kategori->nama_kategori,
            'capaian_pembelajaran' => 'Capaian',
            'ringkasan_materi' => 'Ringkasan',
            'nilai_kelulusan' => 70,
            'dirancang_oleh_pengguna_id' => $this->adminJF->pengguna_id,
            'status' => 'dipublikasikan',
            'dipublikasikan_pada' => now(),
        ]);

        $fixedTimestamp = now()->subHour();
        for ($i = 1; $i <= 12; $i++) {
            $peserta = Pengguna::create([
                'nip' => sprintf('199301012020121%03d', $i),
                'nama_lengkap' => "Peserta Review {$i}",
                'email' => "peserta.review{$i}@bkpsdm.go.id",
                'kata_sandi_hash' => Hash::make('Password123!'),
                'kata_sandi_diatur_pada' => now(),
                'peran' => 'peserta',
                'status' => 'aktif',
            ]);

            $pendaftaran = PendaftaranPembelajaran::create([
                'pengguna_id' => $peserta->pengguna_id,
                'pembelajaran_id' => $this->course->pembelajaran_id,
                'persentase_progres' => 100,
                'status_pendaftaran' => 'lulus',
                'diselesaikan_pada' => $fixedTimestamp,
            ]);

            UlasanPembelajaran::create([
                'pendaftaran_id' => $pendaftaran->pendaftaran_id,
                'skor_rating' => $i <= 7 ? 5 : 3,
                'teks_ulasan' => "Feedback peserta ke-{$i}",
                'dikirim_pada' => $fixedTimestamp,
            ]);
        }
    }

    public function test_ulasan_endpoint_paginates_5_per_page_without_overlap_when_timestamps_match(): void
    {
        $url = "/api/admin-komunitas/pembelajaran/{$this->course->pembelajaran_id}/ulasan";

        $res1 = $this->actingAs($this->adminJF)->getJson("{$url}?page=1&per_page=5");
        $res1->assertOk()
            ->assertJsonPath('data.meta.current_page', 1)
            ->assertJsonPath('data.meta.last_page', 3)
            ->assertJsonPath('data.meta.per_page', 5)
            ->assertJsonPath('data.meta.total', 12)
            ->assertJsonPath('data.meta.from', 1)
            ->assertJsonPath('data.meta.to', 5)
            ->assertJsonPath('data.statistik.total_ulasan', 12)
            ->assertJsonPath('data.statistik.distribusi.5', 7)
            ->assertJsonPath('data.statistik.distribusi.3', 5);

        $page1Ids = collect($res1->json('data.ulasan'))->pluck('ulasan_id')->all();
        $this->assertCount(5, $page1Ids);

        $res2 = $this->actingAs($this->adminJF)->getJson("{$url}?page=2&per_page=5");
        $res2->assertOk()
            ->assertJsonPath('data.meta.current_page', 2)
            ->assertJsonPath('data.meta.from', 6)
            ->assertJsonPath('data.meta.to', 10);

        $page2Ids = collect($res2->json('data.ulasan'))->pluck('ulasan_id')->all();
        $this->assertCount(5, $page2Ids);
        $this->assertEmpty(array_intersect($page1Ids, $page2Ids));

        $res3 = $this->actingAs($this->adminJF)->getJson("{$url}?page=3&per_page=5");
        $res3->assertOk()
            ->assertJsonPath('data.meta.current_page', 3)
            ->assertJsonPath('data.meta.from', 11)
            ->assertJsonPath('data.meta.to', 12);

        $page3Ids = collect($res3->json('data.ulasan'))->pluck('ulasan_id')->all();
        $this->assertCount(2, $page3Ids);
        $this->assertEmpty(array_intersect($page2Ids, $page3Ids));
    }

    public function test_ulasan_endpoint_clamps_out_of_range_page_and_filters_by_rating_while_keeping_global_statistik(): void
    {
        $url = "/api/admin-komunitas/pembelajaran/{$this->course->pembelajaran_id}/ulasan";

        $resClamped = $this->actingAs($this->adminJF)->getJson("{$url}?page=99&per_page=5");
        $resClamped->assertOk()
            ->assertJsonPath('data.meta.current_page', 3)
            ->assertJsonPath('data.meta.last_page', 3)
            ->assertJsonPath('data.meta.from', 11)
            ->assertJsonPath('data.meta.to', 12);
        $this->assertCount(2, $resClamped->json('data.ulasan'));

        $resFiltered = $this->actingAs($this->adminJF)->getJson("{$url}?rating=5&page=2&per_page=5");
        $resFiltered->assertOk()
            ->assertJsonPath('data.meta.current_page', 2)
            ->assertJsonPath('data.meta.last_page', 2)
            ->assertJsonPath('data.meta.total', 7)
            ->assertJsonPath('data.meta.from', 6)
            ->assertJsonPath('data.meta.to', 7)
            ->assertJsonPath('data.statistik.total_ulasan', 12)
            ->assertJsonPath('data.statistik.distribusi.3', 5);
        $this->assertCount(2, $resFiltered->json('data.ulasan'));
    }

    public function test_unauthorized_admin_komunitas_receives_403(): void
    {
        $url = "/api/admin-komunitas/pembelajaran/{$this->course->pembelajaran_id}/ulasan";

        $this->actingAs($this->adminOther)
            ->getJson($url)
            ->assertStatus(403);
    }
}
