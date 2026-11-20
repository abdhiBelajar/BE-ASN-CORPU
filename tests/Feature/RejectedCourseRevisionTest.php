<?php

namespace Tests\Feature;

use App\Models\AdminKomunitas;
use App\Models\Komunitas;
use App\Models\Materi;
use App\Models\Modul;
use App\Models\Pembelajaran;
use App\Models\PembelajaranJp;
use App\Models\PendaftaranPembelajaran;
use App\Models\Pengguna;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RejectedCourseRevisionTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $nip, string $peran): Pengguna
    {
        return Pengguna::create([
            'nip' => $nip,
            'nama_lengkap' => 'User ' . $peran,
            'email' => $nip . '@test.local',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'peran' => $peran,
            'rumpun_jabatan' => 'JF',
            'status' => 'aktif',
        ]);
    }

    public function test_rejected_revision_keeps_previous_published_version_accessible_for_peserta_and_stays_ditolak_for_admin_komunitas(): void
    {
        $adminBkpsdm = $this->createUser('199001012020011001', 'admin_bkpsdm');
        $adminKomunitas = $this->createUser('199001012020011002', 'admin_komunitas');
        $peserta = $this->createUser('199001012020011003', 'peserta');

        $komunitas = Komunitas::create([
            'nama_komunitas' => 'Komunitas JF Kesehatan',
            'rumpun_jabatan' => 'JF',
            'status' => 'aktif',
        ]);

        AdminKomunitas::create([
            'pengguna_id' => $adminKomunitas->pengguna_id,
            'komunitas_id' => $komunitas->komunitas_id,
        ]);

        DB::table('komunitas_pengguna')->insert([
            'komunitas_id' => $komunitas->komunitas_id,
            'pengguna_id' => $peserta->pengguna_id,
        ]);

        // 1. Create initial course & approve it
        $course = Pembelajaran::create([
            'komunitas_id' => $komunitas->komunitas_id,
            'dirancang_oleh_pengguna_id' => $adminKomunitas->pengguna_id,
            'judul_pembelajaran' => 'Pelatihan Integritas ASN v1',
            'deskripsi' => 'Deskripsi resmi versi 1',
            'kategori' => 'Kepemimpinan',
            'capaian_pembelajaran' => 'Capaian v1',
            'nilai_kelulusan' => 70,
            'ringkasan_materi' => '-',
            'status' => 'menunggu_approval',
        ]);

        $modul1 = Modul::create([
            'pembelajaran_id' => $course->pembelajaran_id,
            'judul_modul' => 'Modul 1 Resmi',
            'gambaran_umum' => 'Gambaran modul 1 resmi',
            'urutan' => 1,
            'durasi_total_menit' => 45,
            'jp_modul' => 6,
        ]);

        $materi1 = Materi::create([
            'modul_id' => $modul1->modul_id,
            'judul_materi' => 'Materi 1 Resmi',
            'tipe_materi' => 'pdf',
            'tautan_atau_berkas' => '/storage/materi/v1.pdf',
            'durasi_menit' => 15,
            'urutan' => 1,
        ]);

        PembelajaranJp::create([
            'pembelajaran_id' => $course->pembelajaran_id,
            'jenis_pelatihan' => 'formal',
            'durasi_menit' => 270,
            'jp_dihitung_sistem' => 6,
            'jp_final' => null,
            'diverifikasi_oleh_bkpsdm' => false,
        ]);

        $this->actingAs($adminBkpsdm, 'sanctum')
            ->postJson("/api/admin-bkpsdm/approval/{$course->pembelajaran_id}", [
                'status_validasi' => 'disetujui',
                'jp_final' => 6,
            ])
            ->assertOk();

        // Peserta enrolls in published course
        $this->actingAs($peserta, 'sanctum')
            ->postJson("/api/user/katalog/{$course->pembelajaran_id}/enroll")
            ->assertOk();

        // 2. Admin Komunitas edits course title & adds a new module (creates revision)
        $this->actingAs($adminKomunitas, 'sanctum')
            ->postJson("/api/admin-komunitas/pembelajaran/{$course->pembelajaran_id}", [
                'judul_pembelajaran' => 'tertolakk',
                'deskripsi' => 'qwdqdw',
            ])
            ->assertOk();

        Modul::create([
            'pembelajaran_id' => $course->pembelajaran_id,
            'judul_modul' => 'Modul Revisi Ditolak',
            'gambaran_umum' => 'Gambaran modul revisi ditolak',
            'urutan' => 2,
            'durasi_total_menit' => 45,
            'jp_modul' => 2,
        ]);

        // 3. Admin BKPSDM rejects the revision
        $this->actingAs($adminBkpsdm, 'sanctum')
            ->postJson("/api/admin-bkpsdm/approval/{$course->pembelajaran_id}", [
                'status_validasi' => 'ditolak',
                'catatan' => 'Judul revisi tidak sesuai standar.',
            ])
            ->assertOk();

        // 4A. Peserta Katalog: NOT locked, displays previous published title & description
        $katalogRes = $this->actingAs($peserta, 'sanctum')
            ->getJson('/api/user/katalog');

        $katalogRes->assertOk()
            ->assertJsonPath('data.data.0.title', 'Pelatihan Integritas ASN v1')
            ->assertJsonPath('data.data.0.description', 'Deskripsi resmi versi 1')
            ->assertJsonPath('data.data.0.modules', 1)
            ->assertJsonPath('data.data.0.is_locked_review', false);

        // 4B. Peserta My Courses: displays previous published title
        $myCourseRes = $this->actingAs($peserta, 'sanctum')
            ->getJson('/api/user/my-courses');

        $myCourseRes->assertOk()
            ->assertJsonPath('data.courses.0.title', 'Pelatihan Integritas ASN v1')
            ->assertJsonPath('data.courses.0.modules', 1);

        // 4C. Peserta Course Detail: NOT locked, shows only previous published module, and can mark materi as read
        $detailRes = $this->actingAs($peserta, 'sanctum')
            ->getJson("/api/user/courses/{$course->pembelajaran_id}");

        $detailRes->assertOk()
            ->assertJsonPath('data.judul', 'Pelatihan Integritas ASN v1')
            ->assertJsonPath('data.is_locked_review', false)
            ->assertJsonCount(1, 'data.modul')
            ->assertJsonPath('data.modul.0.judul', 'Modul 1 Resmi');

        $this->actingAs($peserta, 'sanctum')
            ->postJson("/api/user/courses/{$course->pembelajaran_id}/materi/{$materi1->materi_id}/read")
            ->assertOk();

        // 4D. Admin Komunitas: course STILL has status 'ditolak' with rejected revision title so it stays in modal/tab Ditolak
        $adminKomRes = $this->actingAs($adminKomunitas, 'sanctum')
            ->getJson('/api/admin-komunitas/pembelajaran');

        $adminKomRes->assertOk()
            ->assertJsonPath('data.0.status', 'ditolak')
            ->assertJsonPath('data.0.judul_pembelajaran', 'tertolakk');

        // 5. Never-published rejected course must NOT appear in Peserta Katalog
        $unpublishedRejected = Pembelajaran::create([
            'komunitas_id' => $komunitas->komunitas_id,
            'dirancang_oleh_pengguna_id' => $adminKomunitas->pengguna_id,
            'judul_pembelajaran' => 'Kursus Baru Ditolak',
            'deskripsi' => 'Belum pernah terbit',
            'kategori' => 'Kepemimpinan',
            'capaian_pembelajaran' => 'Capaian',
            'nilai_kelulusan' => 70,
            'ringkasan_materi' => '-',
            'status' => 'ditolak',
            'dipublikasikan_pada' => null,
        ]);

        $katalogRes2 = $this->actingAs($peserta, 'sanctum')
            ->getJson('/api/user/katalog');

        $katalogRes2->assertOk()
            ->assertJsonCount(1, 'data.data');
        $this->assertNotEquals($unpublishedRejected->pembelajaran_id, $katalogRes2->json('data.data.0.id'));
    }
}
