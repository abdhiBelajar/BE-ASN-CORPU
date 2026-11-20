<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\Pengguna;
use App\Models\PenggunaPeran;
use App\Models\Komunitas;
use App\Models\Pembelajaran;
use Illuminate\Support\Facades\Hash;
use Database\Seeders\KomunitasUmumSeeder;

class KatalogEnrollmentRumpunTest extends TestCase
{
    use RefreshDatabase;

    protected Pengguna $adminBkpsdm;
    protected Komunitas $komunitasUmum;
    protected Komunitas $komunitasJF;
    protected Komunitas $komunitasJP;
    protected Komunitas $komunitasJA;
    protected Pengguna $pesertaJPT;
    protected Pengguna $pesertaJP;
    protected Pengguna $pesertaJF;
    protected Pengguna $pesertaJA;

    protected function setUp(): void
    {
        parent::setUp();

        Komunitas::resetUmumIdCache();

        // 1. Admin BKPSDM
        $this->adminBkpsdm = Pengguna::create([
            'nip' => 'root',
            'nama_lengkap' => 'Admin BKPSDM',
            'email' => 'admin@bkpsdm.go.id',
            'kata_sandi_hash' => Hash::make('Ppir00tlm5123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'admin_bkpsdm',
            'status' => 'aktif',
        ]);
        PenggunaPeran::create([
            'pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'peran' => 'admin_bkpsdm'
        ]);

        // 2. Seed Komunitas Umum
        $this->seed(KomunitasUmumSeeder::class);
        $this->komunitasUmum = Komunitas::query()->umum()->first();

        // 3. Komunitas JF, JP, JA
        $this->komunitasJF = Komunitas::create([
            'nama_komunitas' => 'Komunitas IT JF',
            'deskripsi' => 'Komunitas Jabatan Fungsional',
            'rumpun_jabatan' => 'JF',
            'dibuat_oleh_pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'status' => 'aktif',
        ]);

        $this->komunitasJP = Komunitas::create([
            'nama_komunitas' => 'Komunitas Pelaksana JP',
            'deskripsi' => 'Komunitas Jabatan Pelaksana',
            'rumpun_jabatan' => 'JP',
            'dibuat_oleh_pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'status' => 'aktif',
        ]);

        $this->komunitasJA = Komunitas::create([
            'nama_komunitas' => 'Komunitas Administrasi JA',
            'deskripsi' => 'Komunitas Jabatan Administrasi',
            'rumpun_jabatan' => 'JA',
            'dibuat_oleh_pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'status' => 'aktif',
        ]);

        // 4. Peserta dengan berbagai rumpun jabatan
        $this->pesertaJPT = Pengguna::create([
            'nip' => '197501011995011001',
            'nama_lengkap' => 'Kepala Dinas (JPT)',
            'email' => 'jpt@bkpsdm.go.id',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'peserta',
            'rumpun_jabatan' => 'JPT',
            'status' => 'aktif',
        ]);
        PenggunaPeran::create(['pengguna_id' => $this->pesertaJPT->pengguna_id, 'peran' => 'peserta']);

        $this->pesertaJP = Pengguna::create([
            'nip' => '199501012020011002',
            'nama_lengkap' => 'Staf Pelaksana (JP)',
            'email' => 'jp@bkpsdm.go.id',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'peserta',
            'rumpun_jabatan' => 'JP',
            'status' => 'aktif',
        ]);
        PenggunaPeran::create(['pengguna_id' => $this->pesertaJP->pengguna_id, 'peran' => 'peserta']);

        $this->pesertaJF = Pengguna::create([
            'nip' => '199001012015011003',
            'nama_lengkap' => 'Pranata Komputer (JF)',
            'email' => 'jf@bkpsdm.go.id',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'peserta',
            'rumpun_jabatan' => 'JF',
            'status' => 'aktif',
        ]);
        PenggunaPeran::create(['pengguna_id' => $this->pesertaJF->pengguna_id, 'peran' => 'peserta']);

        $this->pesertaJA = Pengguna::create([
            'nip' => '198801012010011004',
            'nama_lengkap' => 'Administrator (JA)',
            'email' => 'ja@bkpsdm.go.id',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'peserta',
            'rumpun_jabatan' => 'JA',
            'status' => 'aktif',
        ]);
        PenggunaPeran::create(['pengguna_id' => $this->pesertaJA->pengguna_id, 'peran' => 'peserta']);
    }

    /**
     * Uji 1: Peserta JPT dapat mendaftar kursus di komunitas JP, JA, JF, dan Umum
     */
    public function test_peserta_jpt_can_enroll_in_any_community_course(): void
    {
        $kursusJP = Pembelajaran::create([
            'komunitas_id' => $this->komunitasJP->komunitas_id,
            'judul_pembelajaran' => 'Tata Kelola Administrasi Pelaksana',
            'capaian_pembelajaran' => 'Kompetensi pelaksana',
            'ringkasan_materi' => 'Ringkasan materi',
            'nilai_kelulusan' => 70,
            'dirancang_oleh_pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'status' => 'dipublikasikan',
            'dipublikasikan_pada' => now(),
        ]);

        $kursusJA = Pembelajaran::create([
            'komunitas_id' => $this->komunitasJA->komunitas_id,
            'judul_pembelajaran' => 'Kepemimpinan Administrator',
            'capaian_pembelajaran' => 'Kompetensi administrasi',
            'ringkasan_materi' => 'Ringkasan materi',
            'nilai_kelulusan' => 70,
            'dirancang_oleh_pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'status' => 'dipublikasikan',
            'dipublikasikan_pada' => now(),
        ]);

        // JPT enroll di kursus JP -> berhasil 200
        $resJP = $this->actingAs($this->pesertaJPT)->postJson("/api/user/katalog/{$kursusJP->pembelajaran_id}/enroll");
        $resJP->assertOk();

        // JPT enroll di kursus JA -> berhasil 200
        $resJA = $this->actingAs($this->pesertaJPT)->postJson("/api/user/katalog/{$kursusJA->pembelajaran_id}/enroll");
        $resJA->assertOk();
    }

    /**
     * Uji 2: Kursus KPK / Anti Korupsi terbuka untuk seluruh ASN tanpa memandang rumpun
     */
    public function test_kursus_kpk_is_open_to_all_asn_across_all_rumpun(): void
    {
        // Kursus KPK dibuat di bawah Komunitas JF
        $kursusKPK = Pembelajaran::create([
            'komunitas_id' => $this->komunitasJF->komunitas_id,
            'judul_pembelajaran' => 'Pendidikan Antikorupsi (KPK)',
            'capaian_pembelajaran' => 'Integritas ASN',
            'ringkasan_materi' => 'Ringkasan materi integritas',
            'nilai_kelulusan' => 75,
            'dirancang_oleh_pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'status' => 'dipublikasikan',
            'dipublikasikan_pada' => now(),
        ]);

        // Peserta JP (bukan anggota komunitas JF) enroll kursus KPK -> Berhasil 200
        $resJP = $this->actingAs($this->pesertaJP)->postJson("/api/user/katalog/{$kursusKPK->pembelajaran_id}/enroll");
        $resJP->assertOk();

        // Peserta JA (bukan anggota komunitas JF) enroll kursus KPK -> Berhasil 200
        $resJA = $this->actingAs($this->pesertaJA)->postJson("/api/user/katalog/{$kursusKPK->pembelajaran_id}/enroll");
        $resJA->assertOk();

        // Peserta JPT enroll kursus KPK -> Berhasil 200
        $resJPT = $this->actingAs($this->pesertaJPT)->postJson("/api/user/katalog/{$kursusKPK->pembelajaran_id}/enroll");
        $resJPT->assertOk();
    }

    /**
     * Uji 3: Anggota yang sudah resmi bergabung di komunitas dapat mendaftar kursus di komunitasnya
     */
    public function test_member_of_community_can_enroll_without_rumpun_block(): void
    {
        $kursusJF = Pembelajaran::create([
            'komunitas_id' => $this->komunitasJF->komunitas_id,
            'judul_pembelajaran' => 'Pemrograman Dasar Web',
            'capaian_pembelajaran' => 'Coding',
            'ringkasan_materi' => 'Ringkasan materi web',
            'nilai_kelulusan' => 70,
            'dirancang_oleh_pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'status' => 'dipublikasikan',
            'dipublikasikan_pada' => now(),
        ]);

        // Peserta JF bergabung ke komunitas JF
        $this->pesertaJF->komunitas()->attach($this->komunitasJF->komunitas_id, ['bergabung_pada' => now()]);

        // Peserta JF mendaftar -> Berhasil 200
        $res = $this->actingAs($this->pesertaJF)->postJson("/api/user/katalog/{$kursusJF->pembelajaran_id}/enroll");
        $res->assertOk();
    }

    /**
     * Uji 4: Peserta JPT dapat melihat can_join = true pada seluruh komunitas dan dapat bergabung
     */
    public function test_jpt_can_join_any_community(): void
    {
        // Cek daftar komunitas
        $resIndex = $this->actingAs($this->pesertaJPT)->getJson('/api/user/komunitas');
        $resIndex->assertOk();
        $data = $resIndex->json('data');

        foreach ($data as $kom) {
            $this->assertTrue($kom['can_join'], "Komunitas {$kom['title']} harus bernilai can_join=true untuk JPT");
        }

        // JPT join ke komunitas JP -> Berhasil 200
        $resJoin = $this->actingAs($this->pesertaJPT)->postJson("/api/user/komunitas/{$this->komunitasJP->komunitas_id}/join");
        $resJoin->assertOk();
    }
}
