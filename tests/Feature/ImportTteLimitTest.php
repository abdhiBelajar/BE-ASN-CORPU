<?php

namespace Tests\Feature;

use App\Models\KategoriKursus;
use App\Models\Komunitas;
use App\Models\Pembelajaran;
use App\Models\PendaftaranPembelajaran;
use App\Models\Pengguna;
use App\Models\PenggunaPeran;
use App\Models\Sertifikat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportTteLimitTest extends TestCase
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
            'email' => 'admin.import@bkpsdm.go.id',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'admin_bkpsdm',
            'status' => 'aktif',
        ]);
        PenggunaPeran::create([
            'pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'peran' => 'admin_bkpsdm',
        ]);

        $komunitasUmum = Komunitas::create([
            'nama_komunitas' => 'Komunitas Uji BKPSDM',
            'status' => 'aktif',
        ]);

        $kategoriKpk = KategoriKursus::firstOrCreate(
            ['nama_kategori' => 'Pendidikan Antikorupsi (KPK)'],
            ['deskripsi' => 'Kategori KPK untuk pengujian impor']
        );

        $this->kpkCourse = Pembelajaran::create([
            'komunitas_id' => $komunitasUmum->komunitas_id,
            'kategori_id' => $kategoriKpk->kategori_id,
            'judul_pembelajaran' => 'Pelatihan KPK Import 60 Uji',
            'kategori' => $kategoriKpk->nama_kategori,
            'capaian_pembelajaran' => 'Capaian',
            'ringkasan_materi' => 'Ringkasan',
            'nilai_kelulusan' => 70,
            'dirancang_oleh_pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'status' => 'dipublikasikan',
            'dipublikasikan_pada' => now(),
        ]);
    }

    protected function makeDummyPdfContent(int $index): string
    {
        $padding = str_repeat(" % Sertifikat Peserta {$index}\n", 45);
        return "%PDF-1.4\n{$padding}\n%%EOF";
    }

    protected function makeZipUpload(int $fileCount): UploadedFile
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'import_tte_') . '.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);

        for ($i = 1; $i <= $fileCount; $i++) {
            $nip = sprintf('199001012020121%03d', $i);
            $zip->addFromString("{$nip}_sign.pdf", $this->makeDummyPdfContent($i));
        }

        $zip->close();

        return new UploadedFile($zipPath, "sertifikat_{$fileCount}.zip", 'application/zip', null, true);
    }

    public function test_import_zip_with_60_certificates_reads_and_delivers_all_to_participants(): void
    {
        Storage::fake('local');

        for ($i = 1; $i <= 60; $i++) {
            $nip = sprintf('199001012020121%03d', $i);
            $peserta = Pengguna::create([
                'nip' => $nip,
                'nama_lengkap' => "Peserta Uji {$i}",
                'email' => "peserta.import{$i}@bkpsdm.go.id",
                'kata_sandi_hash' => Hash::make('Password123!'),
                'kata_sandi_diatur_pada' => now(),
                'peran' => 'peserta',
                'status' => 'aktif',
            ]);

            PendaftaranPembelajaran::create([
                'pengguna_id' => $peserta->pengguna_id,
                'pembelajaran_id' => $this->kpkCourse->pembelajaran_id,
                'persentase_progres' => 100,
                'status_pendaftaran' => 'lulus',
                'diselesaikan_pada' => now()->subDay(),
            ]);
        }

        $zipUpload = $this->makeZipUpload(60);

        $response = $this->actingAs($this->adminBkpsdm)->postJson('/api/admin-bkpsdm/laporan/sertifikat/import-tte', [
            'pembelajaran_id' => $this->kpkCourse->pembelajaran_id,
            'file_zip' => $zipUpload,
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('total_files', 60)
            ->assertJsonPath('success_count', 60)
            ->assertJsonPath('failed_count', 0);

        $this->assertEquals(
            60,
            Sertifikat::where('status_tte', Sertifikat::STATUS_SIGNED)->count()
        );
    }

    public function test_import_zip_with_more_than_60_certificates_is_rejected(): void
    {
        Storage::fake('local');

        $zipUpload = $this->makeZipUpload(61);

        $response = $this->actingAs($this->adminBkpsdm)->postJson('/api/admin-bkpsdm/laporan/sertifikat/import-tte', [
            'pembelajaran_id' => $this->kpkCourse->pembelajaran_id,
            'file_zip' => $zipUpload,
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['file_zip']);
    }
}
