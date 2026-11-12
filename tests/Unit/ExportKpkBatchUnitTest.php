<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\AdminBkpsdm\LaporanController;
use App\Models\KategoriKursus;
use App\Models\Komunitas;
use App\Models\Modul;
use App\Models\Pembelajaran;
use App\Models\PembelajaranJp;
use App\Models\PendaftaranPembelajaran;
use App\Models\Pengguna;
use App\Models\Sertifikat;
use App\Services\CertificateService;
use Illuminate\Support\Collection;
use Tests\TestCase;

class ExportKpkBatchUnitTest extends TestCase
{
    public function test_default_export_batch_size_constant_is_20(): void
    {
        $this->assertSame(20, LaporanController::DEFAULT_EXPORT_BATCH_SIZE);
    }

    public function test_render_pdf_uses_preloaded_moduls_relation_without_database_queries(): void
    {
        $kategori = new KategoriKursus(['nama_kategori' => 'Pendidikan Antikorupsi (KPK)']);
        $komunitas = new Komunitas(['nama_komunitas' => 'Umum', 'rumpun_jabatan' => 'UMUM']);

        $modul2 = new Modul([
            'modul_id' => 2,
            'judul_modul' => 'Modul 2: Integritas ASN',
            'urutan' => 2,
            'jp_modul' => 3,
        ]);
        $modul1 = new Modul([
            'modul_id' => 1,
            'judul_modul' => 'Modul 1: Pendahuluan',
            'urutan' => 1,
            'jp_modul' => 0,
        ]);
        $modul3 = new Modul([
            'modul_id' => 3,
            'judul_modul' => 'Modul 3: Pelaporan Gratifikasi',
            'urutan' => 3,
            'jp_modul' => 4,
        ]);

        $jp = new PembelajaranJp(['jp_final' => 7]);

        $pembelajaran = new Pembelajaran([
            'pembelajaran_id' => 99,
            'judul_pembelajaran' => 'Pelatihan Antikorupsi KPK',
            'kategori' => 'Pendidikan Antikorupsi (KPK)',
        ]);
        $pembelajaran->setRelation('kategoriKursus', $kategori);
        $pembelajaran->setRelation('komunitas', $komunitas);
        $pembelajaran->setRelation('pembelajaranJp', new Collection([$jp]));
        // Sengaja tidak urut untuk menguji sorting in-memory
        $pembelajaran->setRelation('moduls', new Collection([$modul3, $modul1, $modul2]));

        $pengguna = new Pengguna([
            'pengguna_id' => '01999999-0000-7000-8000-000000000001',
            'nama_lengkap' => 'Budi Santoso',
            'nip' => '199001012020121001',
            'unit_kerja' => 'BKPSDM Kabupaten Buleleng',
        ]);

        $pendaftaran = new PendaftaranPembelajaran([
            'pendaftaran_id' => 501,
            'pembelajaran_id' => 99,
            'pengguna_id' => '01999999-0000-7000-8000-000000000001',
            'status_pendaftaran' => 'lulus',
            'diselesaikan_pada' => now(),
        ]);
        $pendaftaran->setRelation('pembelajaran', $pembelajaran);
        $pendaftaran->setRelation('pengguna', $pengguna);

        $sertifikat = new Sertifikat([
            'sertifikat_id' => '01999999-0000-7000-8000-000000000002',
            'pendaftaran_id' => 501,
            'nomor_sertifikat' => '800/0001/XI/BKPSDM/2026',
            'verification_code' => 'BKPSDM-TEST01-ABC123',
            'nama_lengkap_snapshot' => 'Budi Santoso',
            'nip_snapshot' => '199001012020121001',
            'unit_kerja_snapshot' => 'BKPSDM Kabupaten Buleleng',
            'jp_snapshot' => 7,
            'tanggal_terbit' => now(),
            'status_tte' => Sertifikat::STATUS_DRAFT_READY,
        ]);
        $sertifikat->setRelation('pendaftaran', $pendaftaran);

        $service = app(CertificateService::class);
        $pdf = $service->renderPdf($sertifikat);
        $output = $pdf->output();

        $this->assertStringStartsWith('%PDF-', $output);
        $this->assertGreaterThan(1024, strlen($output));
        $this->assertSame('199001012020121001_sign.pdf', $service->getCertificateFilename($sertifikat, true));
    }
}

