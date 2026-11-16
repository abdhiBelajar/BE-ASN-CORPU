<?php

namespace Tests\Unit;

use Tests\TestCase;
use App\Models\Pembelajaran;
use App\Models\PendaftaranPembelajaran;
use App\Models\Sertifikat;
use App\Services\CertificateService;
use Illuminate\Support\Facades\Storage;

class CertificateCompressionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CertificateService::clearAssetCache();
    }

    public function test_ensure_optimized_jpeg_exists()
    {
        $bgJpg = public_path('template_sertifikat_bg.jpg');
        $this->assertFileExists($bgJpg);
        $this->assertLessThanOrEqual(200000, filesize($bgJpg), 'template_sertifikat_bg.jpg harus <= 200 KB');

        $kpk1 = public_path('template_kpk_page1.jpg');
        $this->assertFileExists($kpk1);
        $this->assertLessThanOrEqual(200000, filesize($kpk1), 'template_kpk_page1.jpg harus <= 200 KB');

        $kpk2 = public_path('template_kpk_page2.jpg');
        $this->assertFileExists($kpk2);
        $this->assertLessThanOrEqual(160000, filesize($kpk2), 'template_kpk_page2.jpg harus <= 160 KB');
    }

    public function test_is_draft_outdated_detects_files_over_400kb()
    {
        Storage::fake('local');
        $service = new CertificateService();

        $pembelajaran = new Pembelajaran(['pembelajaran_id' => 10, 'judul_pembelajaran' => 'Kursus Uji', 'kategori' => 'Reguler']);
        $pendaftaran = new PendaftaranPembelajaran(['pendaftaran_id' => 1, 'pembelajaran_id' => 10]);
        $pendaftaran->setRelation('pembelajaran', $pembelajaran);

        $sertifikat = new Sertifikat([
            'sertifikat_id' => 'c-test-1',
            'status_tte' => Sertifikat::STATUS_DRAFT_READY,
            'draft_file_path' => 'certificates/pembelajaran_10/drafts/test_draft.pdf'
        ]);
        $sertifikat->setRelation('pendaftaran', $pendaftaran);

        // Buat file dummy berukuran 450 KB (> 400 KB)
        $dummyPath = Storage::disk('local')->path('certificates/pembelajaran_10/drafts/test_draft.pdf');
        @mkdir(dirname($dummyPath), 0755, true);
        file_put_contents($dummyPath, str_repeat('A', 450000));

        $this->assertTrue($service->isDraftOutdated($sertifikat, $dummyPath), 'Draft > 400 KB harus dideteksi sebagai outdated');

        // Ganti file dummy dengan ukuran 200 KB (<= 400 KB) dengan timestamp terkini
        file_put_contents($dummyPath, str_repeat('B', 200000));
        touch($dummyPath, time() + 100);

        $this->assertFalse($service->isDraftOutdated($sertifikat, $dummyPath), 'Draft <= 400 KB dengan timestamp baru tidak boleh outdated');
    }

    public function test_is_draft_outdated_never_touches_signed_certificates()
    {
        Storage::fake('local');
        $service = new CertificateService();

        $sertifikat = new Sertifikat([
            'sertifikat_id' => 'c-signed-1',
            'status_tte' => Sertifikat::STATUS_SIGNED,
            'signed_file_path' => 'certificates/pembelajaran_10/signed/test_signed.pdf'
        ]);

        $dummyPath = Storage::disk('local')->path('certificates/pembelajaran_10/signed/test_signed.pdf');
        @mkdir(dirname($dummyPath), 0755, true);
        file_put_contents($dummyPath, str_repeat('A', 1500000)); // 1.5 MB

        $this->assertFalse($service->isDraftOutdated($sertifikat, $dummyPath), 'Sertifikat berstatus SIGNED tidak boleh pernah dianggap outdated');
    }

    public function test_render_regular_certificate_pdf_size_under_250kb()
    {
        $service = new CertificateService();

        $pembelajaran = new Pembelajaran([
            'pembelajaran_id' => 10,
            'judul_pembelajaran' => 'Pelatihan Manajemen ASN dan Digitalisasi Pelayanan',
            'kategori' => 'Reguler'
        ]);
        $pembelajaran->setRelation('pembelajaranJp', collect());
        $pembelajaran->setRelation('komunitas', null);
        $pembelajaran->setRelation('kategoriKursus', null);
        $pembelajaran->setRelation('moduls', collect());

        $pendaftaran = new PendaftaranPembelajaran([
            'pendaftaran_id' => 1,
            'pembelajaran_id' => 10,
        ]);
        $pendaftaran->setRelation('pembelajaran', $pembelajaran);
        $pendaftaran->setRelation('pengguna', null);

        $sertifikat = new Sertifikat([
            'sertifikat_id' => 'c-regular-test',
            'verification_code' => 'BKPSDM-TEST-001',
            'nomor_sertifikat' => '800/0001/XI/BKPSDM/2026',
            'nama_lengkap_snapshot' => 'I Gede Putu Dharmawan, S.Kom., M.T.',
            'nip_snapshot' => '198501012010011001',
            'unit_kerja_snapshot' => 'Dinas Komunikasi, Informatika, Persandian, dan Statistik',
            'jp_snapshot' => 12.0,
            'tanggal_terbit' => now(),
            'status_tte' => Sertifikat::STATUS_DRAFT_READY,
        ]);
        $sertifikat->setRelation('pendaftaran', $pendaftaran);

        $pdf = $service->renderPdf($sertifikat);
        $output = $pdf->output();
        $size = strlen($output);

        $this->assertGreaterThan(50000, $size, 'PDF harus memuat gambar latar dan konten yang valid');
        $this->assertLessThan(250000, $size, 'Ukuran PDF sertifikat reguler harus < 250 KB (saat ini: ' . round($size / 1024, 1) . ' KB)');
        $this->assertLessThan(400000, $size, 'Ukuran PDF sertifikat reguler harus memenuhi batas < 400 KB');
    }

    public function test_render_kpk_certificate_two_pages_pdf_size_under_400kb()
    {
        $service = new CertificateService();

        $pembelajaran = new Pembelajaran([
            'pembelajaran_id' => 11,
            'judul_pembelajaran' => 'Pendidikan Antikorupsi dan Integritas ASN',
            'kategori' => 'KPK'
        ]);
        $pembelajaran->setRelation('pembelajaranJp', collect());
        $pembelajaran->setRelation('komunitas', null);
        $pembelajaran->setRelation('kategoriKursus', null);
        $pembelajaran->setRelation('moduls', collect());

        $pendaftaran = new PendaftaranPembelajaran([
            'pendaftaran_id' => 2,
            'pembelajaran_id' => 11,
        ]);
        $pendaftaran->setRelation('pembelajaran', $pembelajaran);
        $pendaftaran->setRelation('pengguna', null);

        $sertifikat = new Sertifikat([
            'sertifikat_id' => 'c-kpk-test',
            'verification_code' => 'BKPSDM-TEST-002',
            'nomor_sertifikat' => '800/0002/XI/BKPSDM/2026',
            'nama_lengkap_snapshot' => 'Ni Wayan Sukartini, S.E., M.Si.',
            'nip_snapshot' => '198805122011012005',
            'unit_kerja_snapshot' => 'Inspektorat Daerah Kabupaten Buleleng',
            'jp_snapshot' => 16.0,
            'tanggal_terbit' => now(),
            'status_tte' => Sertifikat::STATUS_DRAFT_READY,
        ]);
        $sertifikat->setRelation('pendaftaran', $pendaftaran);

        $pdf = $service->renderPdf($sertifikat);
        $output = $pdf->output();
        $size = strlen($output);

        $this->assertGreaterThan(100000, $size, 'PDF KPK 2 halaman harus memuat 2 halaman gambar');
        $this->assertLessThan(360000, $size, 'Ukuran PDF KPK 2 halaman harus < 360 KB (saat ini: ' . round($size / 1024, 1) . ' KB)');
        $this->assertLessThan(400000, $size, 'Ukuran PDF KPK 2 halaman harus memenuhi batas < 400 KB');
    }
}
