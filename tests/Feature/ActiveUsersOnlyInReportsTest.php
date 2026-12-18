<?php

namespace Tests\Feature;

use App\Models\AdminKomunitas;
use App\Models\HelpTiket;
use App\Models\KategoriKursus;
use App\Models\Komunitas;
use App\Models\Pembelajaran;
use App\Models\PendaftaranPembelajaran;
use App\Models\Pengguna;
use App\Models\PenggunaPeran;
use App\Models\Sertifikat;
use App\Models\UlasanPembelajaran;
use App\Models\ValidasiSertifikat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ActiveUsersOnlyInReportsTest extends TestCase
{
    use RefreshDatabase;

    protected Pengguna $adminBkpsdm;
    protected Pengguna $adminKomunitas;
    protected Komunitas $komunitas;
    protected Pembelajaran $regularCourse;
    protected Pembelajaran $kpkCourse;
    protected Pembelajaran $inactiveOnlyCourse;

    protected Pengguna $activeEnrolled;
    protected Pengguna $inactiveEnrolled;
    protected Pengguna $activeUnenrolled;
    protected Pengguna $inactiveUnenrolled;

    protected function setUp(): void
    {
        parent::setUp();

        Komunitas::resetUmumIdCache();

        $this->adminBkpsdm = $this->createUser('198001012005011001', 'Admin BKPSDM', 'admin_bkpsdm', 'aktif');
        $this->adminKomunitas = $this->createUser('198501012010011002', 'Admin Komunitas', 'admin_komunitas', 'aktif');

        $this->komunitas = Komunitas::create([
            'nama_komunitas' => 'Komunitas Uji Aktif',
            'deskripsi' => 'Komunitas pengujian user aktif/nonaktif',
            'rumpun_jabatan' => 'JF',
            'dibuat_oleh_pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'status' => 'aktif',
        ]);

        AdminKomunitas::create([
            'pengguna_id' => $this->adminKomunitas->pengguna_id,
            'komunitas_id' => $this->komunitas->komunitas_id,
        ]);

        $kategoriBiasa = KategoriKursus::firstOrCreate(
            ['nama_kategori' => 'Manajemen ASN'],
            ['deskripsi' => 'Kategori pengujian']
        );

        $kategoriKpk = KategoriKursus::firstOrCreate(
            ['nama_kategori' => 'Pendidikan Antikorupsi (KPK)'],
            ['deskripsi' => 'Kategori KPK pengujian']
        );

        $this->regularCourse = Pembelajaran::create([
            'komunitas_id' => $this->komunitas->komunitas_id,
            'kategori_id' => $kategoriBiasa->kategori_id,
            'judul_pembelajaran' => 'Pelatihan Reguler Aktif',
            'kategori' => $kategoriBiasa->nama_kategori,
            'capaian_pembelajaran' => 'Capaian',
            'ringkasan_materi' => 'Ringkasan',
            'nilai_kelulusan' => 70,
            'dirancang_oleh_pengguna_id' => $this->adminKomunitas->pengguna_id,
            'status' => 'dipublikasikan',
            'dipublikasikan_pada' => now(),
        ]);

        $this->inactiveOnlyCourse = Pembelajaran::create([
            'komunitas_id' => $this->komunitas->komunitas_id,
            'kategori_id' => $kategoriBiasa->kategori_id,
            'judul_pembelajaran' => 'Pelatihan Khusus Nonaktif',
            'kategori' => $kategoriBiasa->nama_kategori,
            'capaian_pembelajaran' => 'Capaian',
            'ringkasan_materi' => 'Ringkasan',
            'nilai_kelulusan' => 70,
            'dirancang_oleh_pengguna_id' => $this->adminKomunitas->pengguna_id,
            'status' => 'dipublikasikan',
            'dipublikasikan_pada' => now(),
        ]);

        $this->kpkCourse = Pembelajaran::create([
            'komunitas_id' => $this->komunitas->komunitas_id,
            'kategori_id' => $kategoriKpk->kategori_id,
            'judul_pembelajaran' => 'Pelatihan KPK Uji',
            'kategori' => $kategoriKpk->nama_kategori,
            'capaian_pembelajaran' => 'Capaian',
            'ringkasan_materi' => 'Ringkasan',
            'nilai_kelulusan' => 70,
            'dirancang_oleh_pengguna_id' => $this->adminKomunitas->pengguna_id,
            'status' => 'dipublikasikan',
            'dipublikasikan_pada' => now(),
        ]);

        $this->activeEnrolled = $this->createUser('199101012020011001', 'Peserta Aktif Terdaftar', 'peserta', 'aktif');
        $this->inactiveEnrolled = $this->createUser('199201012020011002', 'Peserta Nonaktif Terdaftar', 'peserta', 'nonaktif');
        $this->activeUnenrolled = $this->createUser('199301012020011003', 'Peserta Aktif Belum Daftar', 'peserta', 'aktif');
        $this->inactiveUnenrolled = $this->createUser('199401012020011004', 'Peserta Nonaktif Belum Daftar', 'peserta', 'nonaktif');

        // Pendaftaran peserta aktif pada regularCourse & kpkCourse
        $pActiveReg = PendaftaranPembelajaran::create([
            'pengguna_id' => $this->activeEnrolled->pengguna_id,
            'pembelajaran_id' => $this->regularCourse->pembelajaran_id,
            'persentase_progres' => 100,
            'status_pendaftaran' => 'lulus',
            'diselesaikan_pada' => now()->subHours(3),
        ]);

        UlasanPembelajaran::create([
            'pendaftaran_id' => $pActiveReg->pendaftaran_id,
            'skor_rating' => 5,
            'teks_ulasan' => 'Ulasan dari peserta aktif',
            'dikirim_pada' => now()->subHours(2),
        ]);

        $certActive = Sertifikat::create([
            'pendaftaran_id' => $pActiveReg->pendaftaran_id,
            'nomor_sertifikat' => '800/0001/XI/BKPSDM/2026',
            'verification_code' => 'AKTIF-' . Str::upper(Str::random(6)),
            'nama_lengkap_snapshot' => $this->activeEnrolled->nama_lengkap,
            'nip_snapshot' => $this->activeEnrolled->nip,
            'unit_kerja_snapshot' => 'BKPSDM Buleleng',
            'jp_snapshot' => 5,
            'status_tte' => Sertifikat::STATUS_SIGNED,
            'tanggal_terbit' => now()->subHours(2),
            'tautan_berkas' => 'certificates/active.pdf',
        ]);

        ValidasiSertifikat::create([
            'sertifikat_id' => $certActive->sertifikat_id,
            'nomor_sertifikat' => $certActive->nomor_sertifikat,
            'ip_address' => '10.0.0.1',
            'user_agent' => 'TestAgent',
            'perangkat' => 'Desktop',
            'status_validasi' => 'valid',
            'scanned_at' => now(),
        ]);

        // Pendaftaran peserta nonaktif pada regularCourse & inactiveOnlyCourse
        $pInactiveReg = PendaftaranPembelajaran::create([
            'pengguna_id' => $this->inactiveEnrolled->pengguna_id,
            'pembelajaran_id' => $this->regularCourse->pembelajaran_id,
            'persentase_progres' => 100,
            'status_pendaftaran' => 'lulus',
            'diselesaikan_pada' => now()->subHours(3),
        ]);

        $pInactiveOnly = PendaftaranPembelajaran::create([
            'pengguna_id' => $this->inactiveEnrolled->pengguna_id,
            'pembelajaran_id' => $this->inactiveOnlyCourse->pembelajaran_id,
            'persentase_progres' => 100,
            'status_pendaftaran' => 'lulus',
            'diselesaikan_pada' => now()->subHours(3),
        ]);

        UlasanPembelajaran::create([
            'pendaftaran_id' => $pInactiveOnly->pendaftaran_id,
            'skor_rating' => 1,
            'teks_ulasan' => 'Ulasan dari peserta nonaktif',
            'dikirim_pada' => now()->subHour(),
        ]);

        $certInactive = Sertifikat::create([
            'pendaftaran_id' => $pInactiveReg->pendaftaran_id,
            'nomor_sertifikat' => '800/0002/XI/BKPSDM/2026',
            'verification_code' => 'NONAKTIF-' . Str::upper(Str::random(6)),
            'nama_lengkap_snapshot' => $this->inactiveEnrolled->nama_lengkap,
            'nip_snapshot' => $this->inactiveEnrolled->nip,
            'unit_kerja_snapshot' => 'BKPSDM Buleleng',
            'jp_snapshot' => 5,
            'status_tte' => Sertifikat::STATUS_SIGNED,
            'tanggal_terbit' => now()->subHours(2),
            'tautan_berkas' => 'certificates/inactive.pdf',
        ]);

        ValidasiSertifikat::create([
            'sertifikat_id' => $certInactive->sertifikat_id,
            'nomor_sertifikat' => $certInactive->nomor_sertifikat,
            'ip_address' => '10.0.0.2',
            'user_agent' => 'TestAgent',
            'perangkat' => 'Mobile',
            'status_validasi' => 'valid',
            'scanned_at' => now(),
        ]);

        // Pendaftaran KPK course untuk kedua peserta
        PendaftaranPembelajaran::create([
            'pengguna_id' => $this->activeEnrolled->pengguna_id,
            'pembelajaran_id' => $this->kpkCourse->pembelajaran_id,
            'persentase_progres' => 100,
            'status_pendaftaran' => 'lulus',
            'diselesaikan_pada' => now()->subDay(),
        ]);

        PendaftaranPembelajaran::create([
            'pengguna_id' => $this->inactiveEnrolled->pengguna_id,
            'pembelajaran_id' => $this->kpkCourse->pembelajaran_id,
            'persentase_progres' => 100,
            'status_pendaftaran' => 'lulus',
            'diselesaikan_pada' => now()->subDay(),
        ]);

        // Tiket aduan teknis dari peserta aktif & nonaktif
        HelpTiket::create([
            'pengguna_id' => $this->activeEnrolled->pengguna_id,
            'subjek' => 'Tiket Aktif',
            'deskripsi' => 'Keluhan dari user aktif',
            'status' => 'terbuka',
        ]);

        HelpTiket::create([
            'pengguna_id' => $this->inactiveEnrolled->pengguna_id,
            'subjek' => 'Tiket Nonaktif',
            'deskripsi' => 'Keluhan dari user nonaktif',
            'status' => 'terbuka',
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

    public function test_admin_komunitas_laporan_progress_and_course_peserta_only_return_active_users(): void
    {
        // 1. Tab peserta (paginated)
        $resPeserta = $this->actingAs($this->adminKomunitas, 'sanctum')
            ->getJson('/api/admin-komunitas/laporan-progress?tab=peserta&page=1&per_page=10');

        $resPeserta->assertOk()
            ->assertJsonPath('data.stats.total_peserta', 1)
            ->assertJsonPath('data.stats.lulus_post_test', 2)
            ->assertJsonPath('data.stats.sertifikat_terbit', 1)
            ->assertJsonPath('data.stats.total_ulasan', 1)
            ->assertJsonPath('data.pagination.total', 2);

        $nips = collect($resPeserta->json('data.peserta'))->pluck('nip')->all();
        $this->assertContains($this->activeEnrolled->nip, $nips);
        $this->assertNotContains($this->inactiveEnrolled->nip, $nips);

        // 2. Search spesifik NIP nonaktif harus kosong
        $resSearchInactive = $this->actingAs($this->adminKomunitas, 'sanctum')
            ->getJson('/api/admin-komunitas/laporan-progress?tab=peserta&search=' . $this->inactiveEnrolled->nip);
        $resSearchInactive->assertOk()
            ->assertJsonCount(0, 'data.peserta');

        // 3. Export tab peserta
        $resPesertaExport = $this->actingAs($this->adminKomunitas, 'sanctum')
            ->getJson('/api/admin-komunitas/laporan-progress?tab=peserta&per_page=all&export=true');
        $resPesertaExport->assertOk();
        $exportNips = collect($resPesertaExport->json('data.peserta'))->pluck('nip')->all();
        $this->assertNotContains($this->inactiveEnrolled->nip, $exportNips);

        // 4. Tab ulasan (paginated + join pelatihan_terulas)
        $resUlasan = $this->actingAs($this->adminKomunitas, 'sanctum')
            ->getJson('/api/admin-komunitas/laporan-progress?tab=ulasan&page=1&per_page=10');

        $resUlasan->assertOk()
            ->assertJsonPath('data.stats.total_ulasan', 1)
            ->assertJsonPath('data.stats.pelatihan_terulas', 1)
            ->assertJsonPath('data.stats.persen_puas', 100)
            ->assertJsonPath('data.pagination.total', 1);

        $ulasanNips = collect($resUlasan->json('data.ulasan'))->pluck('nip')->all();
        $this->assertSame([$this->activeEnrolled->nip], $ulasanNips);

        // 5. Export tab ulasan
        $resUlasanExport = $this->actingAs($this->adminKomunitas, 'sanctum')
            ->getJson('/api/admin-komunitas/laporan-progress?tab=ulasan&per_page=all&export=true');
        $resUlasanExport->assertOk();
        $this->assertCount(1, $resUlasanExport->json('data.ulasan'));

        // 6. Monitoring per-pembelajaran
        $resCoursePeserta = $this->actingAs($this->adminKomunitas, 'sanctum')
            ->getJson("/api/admin-komunitas/pembelajaran/{$this->regularCourse->pembelajaran_id}/peserta");
        $resCoursePeserta->assertOk();
        $courseUserIds = collect($resCoursePeserta->json('data'))->pluck('pengguna_id')->all();
        $this->assertSame([$this->activeEnrolled->pengguna_id], $courseUserIds);
    }

    public function test_admin_bkpsdm_monitoring_reports_only_return_active_users(): void
    {
        // 1. Laporan peserta (termasuk peserta aktif belum daftar, mengecualikan nonaktif terdaftar & nonaktif belum daftar)
        $resPeserta = $this->actingAs($this->adminBkpsdm, 'sanctum')
            ->getJson('/api/admin-bkpsdm/laporan/peserta?page=1&per_page=20');

        $resPeserta->assertOk()
            ->assertJsonPath('stats.total_peserta', 3) // 2 pendaftaran aktif + 1 peserta aktif belum daftar
            ->assertJsonPath('stats.sertifikat_terbit', 1);

        $pesertaNips = collect($resPeserta->json('data'))->pluck('nip')->all();
        $this->assertContains($this->activeEnrolled->nip, $pesertaNips);
        $this->assertContains($this->activeUnenrolled->nip, $pesertaNips);
        $this->assertNotContains($this->inactiveEnrolled->nip, $pesertaNips);
        $this->assertNotContains($this->inactiveUnenrolled->nip, $pesertaNips);

        // 2. Search NIP nonaktif tidak boleh mengembalikan data
        $resSearchInactive = $this->actingAs($this->adminBkpsdm, 'sanctum')
            ->getJson('/api/admin-bkpsdm/laporan/peserta?search=' . $this->inactiveEnrolled->nip);
        $resSearchInactive->assertOk()->assertJsonCount(0, 'data');

        // 3. Export CSV peserta
        $resExportPeserta = $this->actingAs($this->adminBkpsdm, 'sanctum')
            ->get('/api/admin-bkpsdm/laporan/peserta/export');
        $resExportPeserta->assertOk();
        $csvPeserta = $resExportPeserta->streamedContent();
        $this->assertStringContainsString($this->activeEnrolled->nip, $csvPeserta);
        $this->assertStringContainsString($this->activeUnenrolled->nip, $csvPeserta);
        $this->assertStringNotContainsString($this->inactiveEnrolled->nip, $csvPeserta);
        $this->assertStringNotContainsString($this->inactiveUnenrolled->nip, $csvPeserta);

        // 4. Laporan ulasan & export ulasan
        $resUlasan = $this->actingAs($this->adminBkpsdm, 'sanctum')
            ->getJson('/api/admin-bkpsdm/laporan/ulasan?page=1&per_page=15');
        $resUlasan->assertOk()
            ->assertJsonPath('data.stats.total_ulasan', 1)
            ->assertJsonPath('data.stats.pelatihan_terulas', 1)
            ->assertJsonPath('data.stats.persen_puas', 100)
            ->assertJsonPath('data.meta.total', 1);

        $ulasanNips = collect($resUlasan->json('data.ulasan'))->pluck('peserta.nip')->all();
        $this->assertSame([$this->activeEnrolled->nip], $ulasanNips);

        $resExportUlasan = $this->actingAs($this->adminBkpsdm, 'sanctum')
            ->get('/api/admin-bkpsdm/laporan/ulasan/export');
        $resExportUlasan->assertOk();
        $csvUlasan = $resExportUlasan->streamedContent();
        $this->assertStringContainsString($this->activeEnrolled->nip, $csvUlasan);
        $this->assertStringNotContainsString($this->inactiveEnrolled->nip, $csvUlasan);

        // 5. Riwayat validasi QR
        $resValidasi = $this->actingAs($this->adminBkpsdm, 'sanctum')
            ->getJson('/api/admin-bkpsdm/riwayat-validasi-sertifikat?page=1&per_page=15');
        $resValidasi->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('stats.total_validasi', 1)
            ->assertJsonPath('stats.sertifikat_unik', 1)
            ->assertJsonPath('stats.validasi_hari_ini', 1);

        $validasiNips = collect($resValidasi->json('data.data'))->pluck('sertifikat.nip_snapshot')->all();
        $this->assertSame([$this->activeEnrolled->nip], $validasiNips);

        // 6. Laporan aduan teknis
        $resTeknis = $this->actingAs($this->adminBkpsdm, 'sanctum')
            ->getJson('/api/admin-bkpsdm/laporan/teknis?page=1&per_page=10');
        $resTeknis->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('stats.total_aduan', 1)
            ->assertJsonPath('stats.terbuka', 1)
            ->assertJsonPath('stats.dari_peserta', 1);

        $teknisSubjeks = collect($resTeknis->json('data.data'))->pluck('subjek')->all();
        $this->assertSame(['Tiket Aktif'], $teknisSubjeks);

        // 7. Endpoint sertifikat KPK / TTE (courses, import participants, export zip)
        $resKpkCourses = $this->actingAs($this->adminBkpsdm, 'sanctum')
            ->getJson('/api/admin-bkpsdm/laporan/sertifikat/kpk-courses');
        $resKpkCourses->assertOk();
        $kpkRow = collect($resKpkCourses->json('data'))->firstWhere('pembelajaran_id', $this->kpkCourse->pembelajaran_id);
        $this->assertNotNull($kpkRow);
        $this->assertSame(1, $kpkRow['total_lulus']);
        $this->assertSame(1, $kpkRow['total_pending_tte']);

        $resImportCourses = $this->actingAs($this->adminBkpsdm, 'sanctum')
            ->getJson('/api/admin-bkpsdm/laporan/sertifikat/courses-for-import');
        $resImportCourses->assertOk();
        $importCourseRow = collect($resImportCourses->json('data'))->firstWhere('pembelajaran_id', $this->kpkCourse->pembelajaran_id);
        $this->assertSame(1, $importCourseRow['total_lulus']);

        $resParticipantsImport = $this->actingAs($this->adminBkpsdm, 'sanctum')
            ->getJson("/api/admin-bkpsdm/laporan/sertifikat/courses/{$this->kpkCourse->pembelajaran_id}/participants");
        $resParticipantsImport->assertOk()
            ->assertJsonPath('data.total_peserta_lulus', 1);
        $importNips = collect($resParticipantsImport->json('data.participants'))->pluck('nip')->all();
        $this->assertSame([$this->activeEnrolled->nip], $importNips);

        Storage::fake('local');
        $resExportZip = $this->actingAs($this->adminBkpsdm, 'sanctum')
            ->get("/api/admin-bkpsdm/laporan/sertifikat/export-kpk-zip?pembelajaran_id={$this->kpkCourse->pembelajaran_id}&scope=pending_tte");
        $resExportZip->assertOk();
        $this->assertSame('1', (string) $resExportZip->headers->get('X-Total-Records'));
        $this->assertSame('1', (string) $resExportZip->headers->get('X-Total-Exported'));
    }
}
