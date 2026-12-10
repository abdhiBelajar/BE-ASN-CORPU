<?php

namespace Tests\Feature;

use App\Models\BackupSertifikatTte;
use App\Models\Komunitas;
use App\Models\Pembelajaran;
use App\Models\PendaftaranPembelajaran;
use App\Models\Pengguna;
use App\Models\PenggunaPeran;
use App\Models\Sertifikat;
use App\Services\CertificateTteBackupService;
use Database\Seeders\AdminSystemSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

class RootBackupSertifikatTteTest extends TestCase
{
    use RefreshDatabase;

    protected Pengguna $rootUser;
    protected Pengguna $adminBkpsdm;
    protected Pengguna $peserta;
    protected Komunitas $komunitasA;
    protected Komunitas $komunitasB;
    protected Pembelajaran $courseActive;
    protected Pembelajaran $courseArchived;
    protected string $tempBackupDir;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Komunitas::resetUmumIdCache();
        Storage::fake('local');

        $this->tempBackupDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tte_backup_test_' . Str::random(8);
        File::makeDirectory($this->tempBackupDir, 0755, true);
        config(['filesystems.tte_backup_dir' => $this->tempBackupDir]);
        config(['backup.tte_min_free_buffer_bytes' => 1024]);

        $this->seed(AdminSystemSeeder::class);
        $this->rootUser = Pengguna::where('nip', 'root')->firstOrFail();

        $this->adminBkpsdm = Pengguna::create([
            'nip' => '198001012005011009',
            'nama_lengkap' => 'Admin BKPSDM Uji',
            'email' => 'admin.bkpsdm.tte@bkpsdm.go.id',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'admin_bkpsdm',
            'status' => 'aktif',
        ]);
        PenggunaPeran::create([
            'pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'peran' => 'admin_bkpsdm',
        ]);

        $this->peserta = Pengguna::create([
            'nip' => '199101012018011001',
            'nama_lengkap' => 'Peserta Uji Pertama',
            'email' => 'peserta1.tte@bkpsdm.go.id',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'peserta',
            'status' => 'aktif',
            'unit_kerja' => 'BKPSDM Kabupaten Buleleng',
        ]);
        PenggunaPeran::create([
            'pengguna_id' => $this->peserta->pengguna_id,
            'peran' => 'peserta',
        ]);

        $this->komunitasA = Komunitas::create([
            'dibuat_oleh_pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'nama_komunitas' => 'Komunitas Integritas',
            'deskripsi' => 'Komunitas uji backup TTE',
            'rumpun_jabatan' => 'JF',
            'status' => 'aktif',
            'memerlukan_tte' => true,
        ]);

        $this->komunitasB = Komunitas::create([
            'dibuat_oleh_pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'nama_komunitas' => 'Komunitas Perbendaharaan',
            'deskripsi' => 'Komunitas kedua uji backup TTE',
            'rumpun_jabatan' => Komunitas::RUMPUN_UMUM,
            'status' => 'aktif',
            'memerlukan_tte' => true,
        ]);

        $this->courseActive = Pembelajaran::create([
            'komunitas_id' => $this->komunitasA->komunitas_id,
            'dirancang_oleh_pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'judul_pembelajaran' => 'Pelatihan Antikorupsi: Batch 1 / 2026',
            'deskripsi' => 'Kursus uji aktif',
            'kategori' => 'KPK',
            'capaian_pembelajaran' => 'Memahami integritas ASN',
            'nilai_kelulusan' => 70,
            'ringkasan_materi' => 'Ringkasan',
            'status' => 'dipublikasikan',
            'memerlukan_tte' => true,
        ]);

        $this->courseArchived = Pembelajaran::create([
            'komunitas_id' => $this->komunitasB->komunitas_id,
            'dirancang_oleh_pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'judul_pembelajaran' => 'Pelatihan Perbendaharaan Arsip',
            'deskripsi' => 'Kursus yang akan di-soft-delete',
            'kategori' => 'Teknis',
            'capaian_pembelajaran' => 'Memahami tata kelola',
            'nilai_kelulusan' => 70,
            'ringkasan_materi' => 'Ringkasan',
            'status' => 'dipublikasikan',
            'memerlukan_tte' => true,
        ]);
    }

    protected function tearDown(): void
    {
        if (File::exists($this->tempBackupDir)) {
            File::deleteDirectory($this->tempBackupDir);
        }
        parent::tearDown();
    }

    protected function createSignedCertificate(
        Pengguna $user,
        Pembelajaran $course,
        string $nomor,
        string $mode = 'valid',
        ?string $signedAt = null
    ): Sertifikat {
        $pendaftaran = PendaftaranPembelajaran::create([
            'pengguna_id' => $user->pengguna_id,
            'pembelajaran_id' => $course->pembelajaran_id,
            'status_pendaftaran' => 'lulus',
            'persentase_progres' => 100,
            'diselesaikan_pada' => now()->subDays(2),
        ]);

        $relPath = "certificates/pembelajaran_{$course->pembelajaran_id}/signed/{$user->nip}_sign.pdf";
        $pdfBytes = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n" . str_repeat("A", 1500) . "\n%%EOF";
        $hash = hash('sha256', $pdfBytes);

        if ($mode === 'valid') {
            Storage::disk('local')->put($relPath, $pdfBytes);
        } elseif ($mode === 'hash_mismatch') {
            Storage::disk('local')->put($relPath, $pdfBytes . "\n%tampered");
        }
        // mode === 'missing' sengaja tidak menulis berkas ke disk

        return Sertifikat::create([
            'pendaftaran_id' => $pendaftaran->pendaftaran_id,
            'nomor_sertifikat' => $nomor,
            'verification_code' => 'BKPSDM-' . strtoupper(Str::random(8)),
            'nama_lengkap_snapshot' => $user->nama_lengkap,
            'nip_snapshot' => $user->nip,
            'unit_kerja_snapshot' => $user->unit_kerja ?? 'BKPSDM',
            'jp_snapshot' => 4,
            'tanggal_terbit' => now()->subDays(2)->toDateString(),
            'tautan_berkas' => $relPath,
            'status_tte' => Sertifikat::STATUS_SIGNED,
            'signed_file_path' => $relPath,
            'signed_file_hash' => $hash,
            'ditandatangani_pada' => $signedAt ?: now()->subDay(),
            'diimport_oleh' => $this->adminBkpsdm->pengguna_id,
            'tersedia_untuk_peserta_pada' => now()->subDay(),
        ]);
    }

    protected function createParticipant(string $nip, string $name): Pengguna
    {
        return Pengguna::create([
            'nip' => $nip,
            'nama_lengkap' => $name,
            'email' => "{$nip}@bkpsdm.go.id",
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'peserta',
            'status' => 'aktif',
            'unit_kerja' => 'Unit Uji',
        ]);
    }

    public function test_rbac_only_root_can_access_tte_backup_endpoints(): void
    {
        $this->getJson('/api/root/backup-sertifikat-tte')->assertStatus(401);

        $pesertaToken = $this->peserta->createToken('p')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer ' . $pesertaToken)
            ->getJson('/api/root/backup-sertifikat-tte')
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();

        $adminToken = $this->adminBkpsdm->createToken('a')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson('/api/root/backup-sertifikat-tte/generate', ['cakupan' => 'semua'])
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();

        $rootToken = $this->rootUser->createToken('r')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->getJson('/api/root/backup-sertifikat-tte')
            ->assertStatus(200)
            ->assertJsonPath('status', 'success');
    }

    public function test_generate_full_backup_handles_valid_missing_mismatch_and_soft_deleted_course(): void
    {
        $p2 = $this->createParticipant('199202022019011002', 'Peserta Kedua Hilang');
        $p3 = $this->createParticipant('199303032020011003', 'Peserta Ketiga Mismatch');
        $p4 = $this->createParticipant('199404042021011004', 'Peserta Keempat Arsip');

        $this->createSignedCertificate($this->peserta, $this->courseActive, '800/0001/XII/BKPSDM/2026', 'valid');
        $this->createSignedCertificate($p2, $this->courseActive, '800/0002/XII/BKPSDM/2026', 'missing');
        $this->createSignedCertificate($p3, $this->courseActive, '800/0003/XII/BKPSDM/2026', 'hash_mismatch');
        $this->createSignedCertificate($p4, $this->courseArchived, '800/0004/XII/BKPSDM/2026', 'valid');

        // Soft-delete courseArchived: sertifikat ber-TTE harus tetap ikut ter-backup
        $this->courseArchived->delete();

        $rootToken = $this->rootUser->createToken('root')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->postJson('/api/root/backup-sertifikat-tte/generate', [
                'cakupan' => 'semua',
                'verify_hash' => true,
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.total_sertifikat_terdata', 4)
            ->assertJsonPath('data.total_berkas_dikemas', 3)
            ->assertJsonPath('data.total_berkas_hilang', 1)
            ->assertJsonPath('data.total_hash_mismatch', 1)
            ->assertJsonPath('data.status', 'sukses');

        $backupId = $response->json('data.backup_tte_id');
        $backup = BackupSertifikatTte::findOrFail($backupId);
        $zipPath = CertificateTteBackupService::resolveSafeBackupPath($backup->lokasi_penyimpanan);
        $this->assertNotNull($zipPath);
        $this->assertFileExists($zipPath);

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipPath) === true);
        $manifestRaw = $zip->getFromName('manifest.json');
        $csvRaw = $zip->getFromName('daftar_sertifikat_tte.csv');
        $this->assertNotFalse($manifestRaw);
        $this->assertNotFalse($csvRaw);

        $manifest = json_decode($manifestRaw, true);
        $this->assertEquals(4, $manifest['summary']['total_sertifikat_terdata']);
        $this->assertEquals(3, $manifest['summary']['total_berkas_dikemas']);
        $this->assertEquals(1, $manifest['summary']['total_berkas_hilang']);
        $this->assertEquals(1, $manifest['summary']['total_hash_mismatch']);
        $zip->close();
    }

    public function test_scoped_backup_and_empty_scope_returns_422(): void
    {
        $this->createSignedCertificate($this->peserta, $this->courseActive, '800/0010/XII/BKPSDM/2026', 'valid', '2026-12-05 10:00:00');
        $rootToken = $this->rootUser->createToken('root')->plainTextToken;

        // Rentang tanggal kosong harus mengembalikan 422
        $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->postJson('/api/root/backup-sertifikat-tte/generate', [
                'cakupan' => 'rentang_tanggal',
                'tanggal_mulai' => '2025-01-01',
                'tanggal_selesai' => '2025-01-31',
            ])
            ->assertStatus(422);

        // Cakupan per pelatihan yang cocok mengembalikan 201
        $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->postJson('/api/root/backup-sertifikat-tte/generate', [
                'cakupan' => 'pembelajaran',
                'pembelajaran_id' => $this->courseActive->pembelajaran_id,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.total_berkas_dikemas', 1)
            ->assertJsonPath('data.cakupan', 'pembelajaran');
    }

    public function test_verify_integrity_detects_valid_corrupt_and_missing_archives(): void
    {
        $this->createSignedCertificate($this->peserta, $this->courseActive, '800/0020/XII/BKPSDM/2026', 'valid');
        $rootToken = $this->rootUser->createToken('root')->plainTextToken;

        $createRes = $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->postJson('/api/root/backup-sertifikat-tte/generate', ['cakupan' => 'semua'])
            ->assertStatus(201);

        $backupId = $createRes->json('data.backup_tte_id');
        $backup = BackupSertifikatTte::findOrFail($backupId);
        $zipPath = CertificateTteBackupService::resolveSafeBackupPath($backup->lokasi_penyimpanan);

        // 1. Valid
        $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->postJson("/api/root/backup-sertifikat-tte/{$backupId}/verify")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'valid')
            ->assertJsonPath('data.is_valid', true);

        // 2. Corrupt (simulasi file berubah byte)
        file_put_contents($zipPath, file_get_contents($zipPath) . 'CORRUPTED_BYTES');
        $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->postJson("/api/root/backup-sertifikat-tte/{$backupId}/verify")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'corrupt')
            ->assertJsonPath('data.is_valid', false);

        // 3. Missing (simulasi file terhapus di disk)
        @unlink($zipPath);
        $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->postJson("/api/root/backup-sertifikat-tte/{$backupId}/verify")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'missing')
            ->assertJsonPath('data.is_valid', false);
    }

    public function test_one_time_download_ticket_streams_once_and_rejects_reuse(): void
    {
        $this->createSignedCertificate($this->peserta, $this->courseActive, '800/0030/XII/BKPSDM/2026', 'valid');
        $rootToken = $this->rootUser->createToken('root')->plainTextToken;

        $createRes = $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->postJson('/api/root/backup-sertifikat-tte/generate', ['cakupan' => 'semua'])
            ->assertStatus(201);

        $backupId = $createRes->json('data.backup_tte_id');

        $ticketRes = $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->postJson("/api/root/backup-sertifikat-tte/{$backupId}/download-ticket")
            ->assertStatus(200);

        $downloadUrl = $ticketRes->json('data.download_url');
        $this->assertNotEmpty($downloadUrl);

        $parsed = parse_url($downloadUrl);
        $streamPath = $parsed['path'] . '?' . $parsed['query'];

        // Unduhan pertama sukses
        $firstDownload = $this->get($streamPath);
        $firstDownload->assertStatus(200);
        $this->assertStringContainsString('application/zip', (string) $firstDownload->headers->get('Content-Type'));

        // Pemakaian ulang tiket yang sama wajib ditolak (403)
        $this->getJson($streamPath)->assertStatus(403);
    }

    public function test_delete_backup_archive_preserves_active_participant_certificates(): void
    {
        $cert = $this->createSignedCertificate($this->peserta, $this->courseActive, '800/0040/XII/BKPSDM/2026', 'valid');
        $rootToken = $this->rootUser->createToken('root')->plainTextToken;

        $createRes = $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->postJson('/api/root/backup-sertifikat-tte/generate', ['cakupan' => 'semua'])
            ->assertStatus(201);

        $backupId = $createRes->json('data.backup_tte_id');
        $backup = BackupSertifikatTte::findOrFail($backupId);
        $zipPath = CertificateTteBackupService::resolveSafeBackupPath($backup->lokasi_penyimpanan);
        $this->assertFileExists($zipPath);

        $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->deleteJson("/api/root/backup-sertifikat-tte/{$backupId}")
            ->assertStatus(200);

        $this->assertFileDoesNotExist($zipPath);
        $this->assertNull(BackupSertifikatTte::find($backupId));

        // Sertifikat aktif peserta di DB dan disk private wajib tetap 100% utuh
        $this->assertNotNull(Sertifikat::find($cert->sertifikat_id));
        $this->assertTrue(Storage::disk('local')->exists($cert->signed_file_path));
    }

    public function test_audit_certificates_filter_single_download_lock_and_artisan_command(): void
    {
        $p2 = $this->createParticipant('199505052022011005', 'Peserta Hilang Audit');
        $certValid = $this->createSignedCertificate($this->peserta, $this->courseActive, '800/0050/XII/BKPSDM/2026', 'valid');
        $this->createSignedCertificate($p2, $this->courseActive, '800/0051/XII/BKPSDM/2026', 'missing');

        $rootToken = $this->rootUser->createToken('root')->plainTextToken;

        // Filter status fisik missing
        $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->getJson('/api/root/backup-sertifikat-tte/certificates?physical_status=missing')
            ->assertStatus(200)
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.nip', '199505052022011005');

        // Unduh satuan PDF oleh Root
        $singleRes = $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->get("/api/root/backup-sertifikat-tte/certificates/{$certValid->sertifikat_id}/download");
        $singleRes->assertStatus(200);
        $this->assertStringContainsString('application/pdf', (string) $singleRes->headers->get('Content-Type'));

        // Uji concurrency lock (409)
        $lock = Cache::lock(CertificateTteBackupService::LOCK_KEY, 60);
        $this->assertTrue($lock->get());
        try {
            $this->withHeader('Authorization', 'Bearer ' . $rootToken)
                ->postJson('/api/root/backup-sertifikat-tte/generate', ['cakupan' => 'semua'])
                ->assertStatus(409);
        } finally {
            $lock->release();
        }

        // Uji Artisan CLI command
        $this->artisan('cert:backup-tte')
            ->assertSuccessful();

        $cliBackup = BackupSertifikatTte::where('tipe_backup', 'otomatis')->first();
        $this->assertNotNull($cliBackup);
        $this->assertEquals(1, $cliBackup->total_berkas_dikemas);
        $this->assertEquals(1, $cliBackup->total_berkas_hilang);
    }
}
