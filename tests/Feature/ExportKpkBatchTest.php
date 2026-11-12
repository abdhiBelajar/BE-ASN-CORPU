<?php

namespace Tests\Feature;

use App\Models\KategoriKursus;
use App\Models\Komunitas;
use App\Models\Pembelajaran;
use App\Models\PendaftaranPembelajaran;
use App\Models\Pengguna;
use App\Models\PenggunaPeran;
use App\Models\Sertifikat;
use Database\Seeders\KomunitasUmumSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ExportKpkBatchTest extends TestCase
{
    use RefreshDatabase;

    protected Pengguna $adminBkpsdm;
    protected Pembelajaran $kpkCourse;

    protected function setUp(): void
    {
        parent::setUp();

        Komunitas::resetUmumIdCache();

        $this->adminBkpsdm = Pengguna::create([
            'nip' => '198001012005011009',
            'nama_lengkap' => 'Admin BKPSDM Uji',
            'email' => 'admin.uji@bkpsdm.go.id',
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

        $kategoriKpk = KategoriKursus::firstOrCreate(
            ['nama_kategori' => 'Pendidikan Antikorupsi (KPK)'],
            ['deskripsi' => 'Kategori KPK untuk pengujian']
        );

        $this->kpkCourse = Pembelajaran::create([
            'komunitas_id' => $komunitasUmum->komunitas_id,
            'kategori_id' => $kategoriKpk->kategori_id,
            'judul_pembelajaran' => 'Pelatihan KPK Batch Test',
            'kategori' => $kategoriKpk->nama_kategori,
            'capaian_pembelajaran' => 'Capaian',
            'ringkasan_materi' => 'Ringkasan',
            'nilai_kelulusan' => 70,
            'dirancang_oleh_pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'status' => 'dipublikasikan',
            'dipublikasikan_pada' => now(),
        ]);
    }

    public function test_export_kpk_zip_defaults_to_20_per_batch_and_slices_deterministically_without_overlap(): void
    {
        Storage::fake('local');

        $templatePath = resource_path('views/pdf/sertifikat_kpk.blade.php');
        $futureTime = file_exists($templatePath) ? filemtime($templatePath) + 120 : time() + 120;

        // Buat 25 peserta lulus (1-25) dengan timestamp identik untuk menguji tie-breaker deterministik
        $fixedCompletedAt = now()->subDay();
        for ($i = 1; $i <= 25; $i++) {
            $nip = sprintf('199001012020121%03d', $i);
            $peserta = Pengguna::create([
                'nip' => $nip,
                'nama_lengkap' => "Peserta {$i}",
                'email' => "peserta{$i}@bkpsdm.go.id",
                'kata_sandi_hash' => Hash::make('Password123!'),
                'kata_sandi_diatur_pada' => now(),
                'peran' => 'peserta',
                'status' => 'aktif',
            ]);

            $pendaftaran = PendaftaranPembelajaran::create([
                'pengguna_id' => $peserta->pengguna_id,
                'pembelajaran_id' => $this->kpkCourse->pembelajaran_id,
                'persentase_progres' => 100,
                'status_pendaftaran' => 'lulus',
                'diselesaikan_pada' => $fixedCompletedAt,
            ]);

            $relativePath = "certificates/pembelajaran_{$this->kpkCourse->pembelajaran_id}/drafts/{$nip}_sign.pdf";
            Storage::disk('local')->put($relativePath, "%PDF-1.4\nDummy PDF {$i}\n%%EOF");
            @touch(Storage::disk('local')->path($relativePath), $futureTime);

            Sertifikat::create([
                'pendaftaran_id' => $pendaftaran->pendaftaran_id,
                'nomor_sertifikat' => sprintf('800/%04d/XI/BKPSDM/2026', $i),
                'verification_code' => 'BKPSDM-' . Str::upper(Str::random(8)),
                'nama_lengkap_snapshot' => $peserta->nama_lengkap,
                'nip_snapshot' => $nip,
                'unit_kerja_snapshot' => 'BKPSDM',
                'jp_snapshot' => 5,
                'status_tte' => Sertifikat::STATUS_DRAFT_READY,
                'draft_file_path' => $relativePath,
                'tersedia_untuk_peserta_pada' => now()->addDays(3),
                'tanggal_terbit' => $fixedCompletedAt,
                'tautan_berkas' => $relativePath,
            ]);
        }

        // Batch 1 (default tanpa batch_size harus 20 berkas)
        $res1 = $this->actingAs($this->adminBkpsdm)->get(
            "/api/admin-bkpsdm/laporan/sertifikat/export-kpk-zip?pembelajaran_id={$this->kpkCourse->pembelajaran_id}&scope=pending_tte&batch_number=1"
        );
        $res1->assertOk();
        $this->assertSame('20', (string) $res1->headers->get('X-Total-Exported'));
        $this->assertSame('1', (string) $res1->headers->get('X-Batch-Number'));
        $this->assertSame('2', (string) $res1->headers->get('X-Total-Batches'));
        $this->assertSame('25', (string) $res1->headers->get('X-Total-Records'));

        // Batch 2 harus 5 berkas (21..25) dan tidak tumpang tindih dengan Batch 1
        $res2 = $this->actingAs($this->adminBkpsdm)->get(
            "/api/admin-bkpsdm/laporan/sertifikat/export-kpk-zip?pembelajaran_id={$this->kpkCourse->pembelajaran_id}&scope=pending_tte&batch_number=2"
        );
        $res2->assertOk();
        $this->assertSame('5', (string) $res2->headers->get('X-Total-Exported'));
        $this->assertSame('2', (string) $res2->headers->get('X-Batch-Number'));
        $this->assertSame('2', (string) $res2->headers->get('X-Total-Batches'));
        $this->assertSame('25', (string) $res2->headers->get('X-Total-Records'));

        // Pastikan seluruh 25 sertifikat kini berstatus exported_for_tte
        $this->assertSame(
            25,
            Sertifikat::where('status_tte', Sertifikat::STATUS_EXPORTED_FOR_TTE)->count()
        );
    }

    public function test_list_kpk_courses_matches_pending_tte_count_excluding_signed(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $peserta = Pengguna::create([
                'nip' => sprintf('199101012020121%03d', $i),
                'nama_lengkap' => "Peserta Status {$i}",
                'email' => "status{$i}@bkpsdm.go.id",
                'kata_sandi_hash' => Hash::make('Password123!'),
                'kata_sandi_diatur_pada' => now(),
                'peran' => 'peserta',
                'status' => 'aktif',
            ]);

            $pendaftaran = PendaftaranPembelajaran::create([
                'pengguna_id' => $peserta->pengguna_id,
                'pembelajaran_id' => $this->kpkCourse->pembelajaran_id,
                'persentase_progres' => 100,
                'status_pendaftaran' => 'lulus',
                'diselesaikan_pada' => now(),
            ]);

            Sertifikat::create([
                'pendaftaran_id' => $pendaftaran->pendaftaran_id,
                'nomor_sertifikat' => sprintf('800/%04d/XI/BKPSDM/2026', 100 + $i),
                'verification_code' => 'BKPSDM-' . Str::upper(Str::random(8)),
                'nama_lengkap_snapshot' => $peserta->nama_lengkap,
                'nip_snapshot' => $peserta->nip,
                'unit_kerja_snapshot' => 'BKPSDM',
                'jp_snapshot' => 5,
                'status_tte' => $i === 1 ? Sertifikat::STATUS_SIGNED : Sertifikat::STATUS_DRAFT_READY,
                'tanggal_terbit' => now(),
                'tautan_berkas' => '-',
            ]);
        }

        $res = $this->actingAs($this->adminBkpsdm)->getJson('/api/admin-bkpsdm/laporan/sertifikat/kpk-courses');
        $res->assertOk();
        $course = collect($res->json('data'))->firstWhere('pembelajaran_id', $this->kpkCourse->pembelajaran_id);

        $this->assertNotNull($course);
        $this->assertSame(3, $course['total_lulus']);
        $this->assertSame(1, $course['total_signed_tte']);
        $this->assertSame(2, $course['total_pending_tte']);
    }
}

