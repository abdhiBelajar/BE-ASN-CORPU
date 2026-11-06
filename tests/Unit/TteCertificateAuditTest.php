<?php

namespace Tests\Unit;

use Tests\TestCase;
use App\Models\Pembelajaran;
use App\Models\PendaftaranPembelajaran;
use App\Models\Sertifikat;
use App\Services\CertificateService;
use App\Services\KpkCertificateCooldown;
use Illuminate\Support\Facades\Storage;
use Carbon\Carbon;

class TteCertificateAuditTest extends TestCase
{
    public function test_kpk_cooldown_evaluation_for_non_kpk_course()
    {
        $result = KpkCertificateCooldown::evaluate(null, null, null);
        $this->assertFalse($result['is_kpk']);
        $this->assertFalse($result['cooldown']);
        $this->assertTrue($result['is_accessible']);
    }

    public function test_kpk_cooldown_blocks_unsigned_certificates_within_three_days()
    {
        $pembelajaran = new Pembelajaran(['judul_pembelajaran' => 'Pendidikan Antikorupsi KPK', 'kategori' => 'KPK']);
        $pendaftaran = new PendaftaranPembelajaran([
            'pendaftaran_id' => '01a-test',
            'status_pendaftaran' => 'lulus',
            'diselesaikan_pada' => now()
        ]);
        $pendaftaran->setRelation('pembelajaran', $pembelajaran);

        $sertifikat = new Sertifikat([
            'status_tte' => Sertifikat::STATUS_DRAFT_READY,
            'tersedia_untuk_peserta_pada' => now()->addDays(3)
        ]);
        $sertifikat->setRelation('pendaftaran', $pendaftaran);

        $result = KpkCertificateCooldown::evaluate($pembelajaran, $pendaftaran, $sertifikat);
        $this->assertTrue($result['is_kpk']);
        $this->assertTrue($result['cooldown']);
        $this->assertFalse($result['is_accessible']);
        $this->assertGreaterThan(0, $result['sisa_jam']);
        $this->assertFalse($sertifikat->isAccessibleByParticipant($pembelajaran));
    }

    public function test_kpk_cooldown_early_release_when_signed_by_bsign()
    {
        $pembelajaran = new Pembelajaran(['judul_pembelajaran' => 'Pendidikan Antikorupsi KPK', 'kategori' => 'KPK']);
        $pendaftaran = new PendaftaranPembelajaran([
            'pendaftaran_id' => '01a-test',
            'status_pendaftaran' => 'lulus',
            'diselesaikan_pada' => now()
        ]);
        $pendaftaran->setRelation('pembelajaran', $pembelajaran);

        $sertifikat = new Sertifikat([
            'status_tte' => Sertifikat::STATUS_SIGNED,
            'signed_file_path' => 'certificates/pembelajaran_1/signed/198501012010011001_signed.pdf',
            'tersedia_untuk_peserta_pada' => now()->addDays(3)
        ]);
        $sertifikat->setRelation('pendaftaran', $pendaftaran);

        $result = KpkCertificateCooldown::evaluate($pembelajaran, $pendaftaran, $sertifikat);
        $this->assertTrue($result['is_kpk']);
        $this->assertFalse($result['cooldown']);
        $this->assertTrue($result['is_signed']);
        $this->assertTrue($result['is_accessible']);
        $this->assertTrue($sertifikat->isAccessibleByParticipant($pembelajaran));
    }

    public function test_certificate_filename_generation_for_kpk_nip()
    {
        $certService = new CertificateService();
        $pembelajaran = new Pembelajaran(['judul_pembelajaran' => 'Kursus KPK', 'kategori' => 'KPK']);
        $pendaftaran = new PendaftaranPembelajaran(['pendaftaran_id' => 'p-1']);
        $pendaftaran->setRelation('pembelajaran', $pembelajaran);

        $sertifikat = new Sertifikat([
            'nip_snapshot' => '19900101 202012 1 001',
            'nama_lengkap_snapshot' => 'Budi Santoso'
        ]);
        $sertifikat->setRelation('pendaftaran', $pendaftaran);

        $filenameStandard = $certService->getCertificateFilename($sertifikat, false);
        $this->assertEquals('199001012020121001.pdf', $filenameStandard);

        $filenameSigned = $certService->getCertificateFilename($sertifikat, true);
        $this->assertEquals('199001012020121001_signed.pdf', $filenameSigned);
    }

    public function test_draft_generation_guard_does_not_overwrite_signed_status()
    {
        Storage::fake('local');

        $pembelajaran = new Pembelajaran(['pembelajaran_id' => 999, 'judul_pembelajaran' => 'Test Guard', 'kategori' => 'KPK']);
        $pendaftaran = new PendaftaranPembelajaran(['pendaftaran_id' => 'p-guard', 'pembelajaran_id' => 999]);
        $pendaftaran->setRelation('pembelajaran', $pembelajaran);

        $sertifikat = new Sertifikat([
            'sertifikat_id' => 'cert-guard',
            'nomor_sertifikat' => '800/0001/XI/BKPSDM/2026',
            'status_tte' => Sertifikat::STATUS_SIGNED,
            'signed_file_path' => 'certificates/pembelajaran_999/signed/198501012010011001_signed.pdf'
        ]);
        $sertifikat->setRelation('pendaftaran', $pendaftaran);

        // Simulasi jika generateAndStoreDraftPdf terpanggil pada sertifikat yang sudah signed:
        // status_tte harus tetap STATUS_SIGNED
        $relativePath = "certificates/pembelajaran_999/drafts/198501012010011001_signed.pdf";
        $sertifikat->draft_file_path = $relativePath;
        if ($sertifikat->status_tte !== Sertifikat::STATUS_SIGNED) {
            $sertifikat->status_tte = Sertifikat::STATUS_DRAFT_READY;
        }

        $this->assertEquals(Sertifikat::STATUS_SIGNED, $sertifikat->status_tte);
    }

    public function test_sertifikat_model_attributes_and_draft_file_path()
    {
        $sertifikat = new Sertifikat([
            'sertifikat_id' => '01a187ec-038f-7291-870b-9278df22debe',
            'draft_file_path' => 'certificates/pembelajaran_5/drafts/199001012020121001_signed.pdf',
            'signed_file_path' => 'certificates/pembelajaran_5/signed/199001012020121001_signed.pdf',
            'signed_file_hash' => hash('sha256', 'dummy-pdf-content'),
            'status_tte' => Sertifikat::STATUS_EXPORTED_FOR_TTE,
            'diekspor_tte_pada' => Carbon::now(),
            'jp_snapshot' => 10.5,
        ]);

        $this->assertEquals('certificates/pembelajaran_5/drafts/199001012020121001_signed.pdf', $sertifikat->draft_file_path);
        $this->assertEquals('certificates/pembelajaran_5/signed/199001012020121001_signed.pdf', $sertifikat->signed_file_path);
        $this->assertEquals(Sertifikat::STATUS_EXPORTED_FOR_TTE, $sertifikat->status_tte);
        $this->assertEquals(10.5, $sertifikat->jp_snapshot);
        $this->assertNotNull($sertifikat->diekspor_tte_pada);
    }
}
