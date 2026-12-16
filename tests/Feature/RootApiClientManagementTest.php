<?php

namespace Tests\Feature;

use App\Models\ApiClient;
use App\Models\Komunitas;
use App\Models\Pembelajaran;
use App\Models\PembelajaranJp;
use App\Models\PendaftaranPembelajaran;
use App\Models\Pengguna;
use App\Models\PenggunaPeran;
use App\Models\Sertifikat;
use Database\Seeders\AdminSystemSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RootApiClientManagementTest extends TestCase
{
    use RefreshDatabase;

    protected Pengguna $rootUser;
    protected Pengguna $adminBkpsdm;
    protected Pengguna $peserta;
    protected Komunitas $komunitas;
    protected Pembelajaran $publishedCourse;
    protected Pembelajaran $draftCourse;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Komunitas::resetUmumIdCache();

        $this->seed(AdminSystemSeeder::class);
        $this->rootUser = Pengguna::where('nip', 'root')->firstOrFail();

        $this->adminBkpsdm = Pengguna::create([
            'nip' => '198001012005011009',
            'nama_lengkap' => 'Admin BKPSDM Uji',
            'email' => 'admin.bkpsdm.api@bkpsdm.go.id',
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
            'nama_lengkap' => 'Peserta Uji API',
            'email' => 'peserta.api@bkpsdm.go.id',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'peserta',
            'status' => 'aktif',
        ]);
        PenggunaPeran::create([
            'pengguna_id' => $this->peserta->pengguna_id,
            'peran' => 'peserta',
        ]);

        $this->komunitas = Komunitas::create([
            'dibuat_oleh_pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'nama_komunitas' => 'Komunitas Pengembang ASN',
            'deskripsi' => 'Komunitas uji endpoint integrasi',
            'rumpun_jabatan' => 'JF',
            'status' => 'aktif',
        ]);

        $this->publishedCourse = Pembelajaran::create([
            'komunitas_id' => $this->komunitas->komunitas_id,
            'dirancang_oleh_pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'judul_pembelajaran' => 'Arsitektur Layanan Publik Digital',
            'deskripsi' => 'Pelatihan terpublikasi untuk uji API integrasi',
            'kategori' => 'Teknis',
            'capaian_pembelajaran' => 'Mampu merancang integrasi layanan',
            'nilai_kelulusan' => 75,
            'ringkasan_materi' => 'Ringkasan',
            'status' => 'dipublikasikan',
            'dipublikasikan_pada' => now()->subDay(),
        ]);

        PembelajaranJp::create([
            'pembelajaran_id' => $this->publishedCourse->pembelajaran_id,
            'jenis_pelatihan' => 'formal',
            'durasi_menit' => 270,
            'jp_dihitung_sistem' => 6,
            'jp_final' => 6,
        ]);

        $this->draftCourse = Pembelajaran::create([
            'komunitas_id' => $this->komunitas->komunitas_id,
            'dirancang_oleh_pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'judul_pembelajaran' => 'Pelatihan Internal Draft Rahasia',
            'deskripsi' => 'Belum dipublikasikan',
            'kategori' => 'Teknis',
            'capaian_pembelajaran' => 'Draft',
            'nilai_kelulusan' => 70,
            'ringkasan_materi' => 'Draft',
            'status' => 'draft',
            'dipublikasikan_pada' => null,
        ]);
    }

    public function test_role_protection_blocks_unauthenticated_and_non_root_users(): void
    {
        $this->getJson('/api/root/api-clients')->assertStatus(401);
        $this->getJson('/api/root/api-clients/scopes')->assertStatus(401);

        $pesertaToken = $this->peserta->createToken('peserta_token')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer ' . $pesertaToken)
            ->getJson('/api/root/api-clients')
            ->assertStatus(403);

        $adminToken = $this->adminBkpsdm->createToken('admin_token')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->getJson('/api/root/api-clients')
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson('/api/root/api-clients', [
                'nama_aplikasi' => 'SIMPEG',
                'kode_aplikasi' => 'simpeg',
                'scopes' => ['integration:ping'],
            ])
            ->assertStatus(403);
    }

    public function test_root_can_list_available_scopes_and_crud_api_clients_safely(): void
    {
        $rootToken = $this->rootUser->createToken('root_token')->plainTextToken;

        $scopesResponse = $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->getJson('/api/root/api-clients/scopes');

        $scopesResponse->assertStatus(200)
            ->assertJsonPath('status', 'success');

        $returnedKeys = collect($scopesResponse->json('data'))->pluck('key')->all();
        $this->assertEquals(array_keys(config('api_scopes')), $returnedKeys);

        $createResponse = $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->postJson('/api/root/api-clients', [
                'nama_aplikasi' => 'Portal Layanan Kepegawaian',
                'kode_aplikasi' => 'PORTAL-KEPEGAWAIAN',
                'instansi_pemilik' => 'BKPSDM Kab. Buleleng',
                'pic_nama' => 'Putu Pratama',
                'pic_kontak' => '081234567890',
                'deskripsi' => 'Sinkronisasi data kursus dan JP',
                'scopes' => ['integration:ping', 'kursus:read'],
            ]);

        $createResponse->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.kode_aplikasi', 'portal-kepegawaian')
            ->assertJsonPath('data.status', 'aktif')
            ->assertJsonMissingPath('data.token_hash');

        $plainToken = $createResponse->json('plain_token');
        $this->assertIsString($plainToken);
        $this->assertStringStartsWith('corpu_app_', $plainToken);

        $clientId = $createResponse->json('data.client_id');
        $storedClient = ApiClient::findOrFail($clientId);
        $this->assertSame(hash('sha256', $plainToken), $storedClient->token_hash);
        $this->assertNotSame($plainToken, $storedClient->token_hash);
        $this->assertSame(substr($plainToken, 0, 16), $storedClient->token_prefix);

        // Validasi 422: scopes kosong, scope tidak dikenal, kode_aplikasi duplikat
        $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->postJson('/api/root/api-clients', [
                'nama_aplikasi' => 'Invalid Empty Scope',
                'kode_aplikasi' => 'invalid-empty',
                'scopes' => [],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['scopes']);

        $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->postJson('/api/root/api-clients', [
                'nama_aplikasi' => 'Invalid Unknown Scope',
                'kode_aplikasi' => 'invalid-unknown',
                'scopes' => ['superadmin:all'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['scopes.0']);

        $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->postJson('/api/root/api-clients', [
                'nama_aplikasi' => 'Duplikat Kode',
                'kode_aplikasi' => 'portal-kepegawaian',
                'scopes' => ['integration:ping'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['kode_aplikasi']);

        // Index + search + summary
        $indexResponse = $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->getJson('/api/root/api-clients?search=Kepegawaian&status=aktif');

        $indexResponse->assertStatus(200)
            ->assertJsonPath('summary.total', 1)
            ->assertJsonPath('summary.aktif', 1)
            ->assertJsonPath('summary.nonaktif', 0)
            ->assertJsonCount(1, 'data.data')
            ->assertJsonMissingPath('data.data.0.token_hash');

        // Show detail
        $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->getJson("/api/root/api-clients/{$clientId}")
            ->assertStatus(200)
            ->assertJsonPath('data.dibuat_oleh.nip', 'root')
            ->assertJsonMissingPath('data.token_hash');

        // Update metadata & scopes tanpa mengubah token
        $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->putJson("/api/root/api-clients/{$clientId}", [
                'nama_aplikasi' => 'Portal Kepegawaian Terpadu',
                'kode_aplikasi' => 'portal-kepegawaian',
                'instansi_pemilik' => 'Diskominfosanti',
                'scopes' => ['integration:ping', 'kursus:read', 'jp:read'],
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.nama_aplikasi', 'Portal Kepegawaian Terpadu')
            ->assertJsonPath('data.scopes', ['integration:ping', 'kursus:read', 'jp:read']);

        $storedClient->refresh();
        $this->assertSame(hash('sha256', $plainToken), $storedClient->token_hash);

        // Toggle status aktif -> nonaktif -> aktif
        $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->patchJson("/api/root/api-clients/{$clientId}/toggle-status")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'nonaktif');

        // Delete (soft delete) & token tertolak
        $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->deleteJson("/api/root/api-clients/{$clientId}")
            ->assertStatus(200);

        $this->assertSoftDeleted('tb_api_clients', ['client_id' => $clientId]);

        $this->withHeader('Authorization', 'Bearer ' . $plainToken)
            ->getJson('/api/integration/ping')
            ->assertStatus(401);
    }

    public function test_token_rotation_invalidates_old_token_immediately(): void
    {
        $rootToken = $this->rootUser->createToken('root_token')->plainTextToken;

        $createResponse = $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->postJson('/api/root/api-clients', [
                'nama_aplikasi' => 'Aplikasi E-Kinerja',
                'kode_aplikasi' => 'e-kinerja',
                'scopes' => ['integration:ping'],
            ]);

        $createResponse->assertStatus(201);
        $clientId = $createResponse->json('data.client_id');
        $oldToken = $createResponse->json('plain_token');

        $this->withHeader('Authorization', 'Bearer ' . $oldToken)
            ->getJson('/api/integration/ping')
            ->assertStatus(200);

        $regenResponse = $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->postJson("/api/root/api-clients/{$clientId}/regenerate-token");

        $regenResponse->assertStatus(200);
        $newToken = $regenResponse->json('plain_token');
        $this->assertNotSame($oldToken, $newToken);
        $this->assertStringStartsWith('corpu_app_', $newToken);

        $this->withHeader('Authorization', 'Bearer ' . $oldToken)
            ->getJson('/api/integration/ping')
            ->assertStatus(401);

        $this->withHeader('Authorization', 'Bearer ' . $newToken)
            ->getJson('/api/integration/ping')
            ->assertStatus(200)
            ->assertJsonPath('data.kode_aplikasi', 'e-kinerja');
    }

    public function test_integration_endpoints_enforce_token_status_and_scopes(): void
    {
        $rootToken = $this->rootUser->createToken('root_token')->plainTextToken;

        // 1. Tanpa Bearer token -> 401
        $this->getJson('/api/integration/ping')->assertStatus(401);

        // 2. Token ngawur -> 401
        $this->withHeader('Authorization', 'Bearer corpu_app_token_tidak_terdaftar')
            ->getJson('/api/integration/ping')
            ->assertStatus(401);

        // 3. Client hanya dengan scope integration:ping
        $pingOnlyResp = $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->postJson('/api/root/api-clients', [
                'nama_aplikasi' => 'Monitor Kesehatan',
                'kode_aplikasi' => 'health-monitor',
                'scopes' => ['integration:ping'],
            ]);
        $pingOnlyResp->assertStatus(201);
        $pingClientId = $pingOnlyResp->json('data.client_id');
        $pingToken = $pingOnlyResp->json('plain_token');

        $this->withHeader('Authorization', 'Bearer ' . $pingToken)
            ->getJson('/api/integration/ping')
            ->assertStatus(200)
            ->assertJsonPath('data.kode_aplikasi', 'health-monitor')
            ->assertJsonPath('data.scopes', ['integration:ping']);

        $this->assertNotNull(ApiClient::findOrFail($pingClientId)->terakhir_digunakan_pada);

        $this->withHeader('Authorization', 'Bearer ' . $pingToken)
            ->getJson('/api/integration/kursus')
            ->assertStatus(403)
            ->assertJsonPath('required_scopes', ['kursus:read']);

        // 4. Client dinonaktifkan -> 403
        $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->patchJson("/api/root/api-clients/{$pingClientId}/toggle-status")
            ->assertStatus(200);

        $this->withHeader('Authorization', 'Bearer ' . $pingToken)
            ->getJson('/api/integration/ping')
            ->assertStatus(403);

        // 5. Client dengan scope kursus:read -> 200 & hanya mengembalikan kursus terpublikasi
        $kursusResp = $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->postJson('/api/root/api-clients', [
                'nama_aplikasi' => 'Portal Katalog OPD',
                'kode_aplikasi' => 'portal-katalog',
                'scopes' => ['kursus:read'],
            ]);
        $kursusResp->assertStatus(201);
        $kursusToken = $kursusResp->json('plain_token');

        $listKursus = $this->withHeader('Authorization', 'Bearer ' . $kursusToken)
            ->getJson('/api/integration/kursus');

        $listKursus->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.pembelajaran_id', $this->publishedCourse->pembelajaran_id)
            ->assertJsonPath('data.data.0.judul', 'Arsitektur Layanan Publik Digital')
            ->assertJsonPath('data.data.0.total_jp', 6)
            ->assertJsonPath('data.data.0.komunitas', 'Komunitas Pengembang ASN');
    }

    public function test_kepegawaian_and_sertifikat_integration_endpoints_work_with_scope_and_pdf_preview(): void
    {
        Storage::fake('local');

        $pendaftaran = PendaftaranPembelajaran::create([
            'pengguna_id' => $this->peserta->pengguna_id,
            'pembelajaran_id' => $this->publishedCourse->pembelajaran_id,
            'status_pendaftaran' => 'lulus',
            'status_persetujuan' => 'disetujui',
            'persentase_progres' => 100,
            'diselesaikan_pada' => now()->subDay(),
        ]);

        $pdfRelPath = "certificates/pembelajaran_{$this->publishedCourse->pembelajaran_id}/signed/{$this->peserta->nip}_sign.pdf";
        Storage::disk('local')->put($pdfRelPath, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF");

        $sertifikat = Sertifikat::create([
            'pendaftaran_id' => $pendaftaran->pendaftaran_id,
            'nomor_sertifikat' => '800/001/XII/BKPSDM/2026',
            'verification_code' => 'VER-TEST-001',
            'nama_lengkap_snapshot' => $this->peserta->nama_lengkap,
            'nip_snapshot' => $this->peserta->nip,
            'unit_kerja_snapshot' => 'BKPSDM Kabupaten Buleleng',
            'jp_snapshot' => 6,
            'tanggal_terbit' => now()->toDateString(),
            'status_tte' => Sertifikat::STATUS_SIGNED,
            'signed_file_path' => $pdfRelPath,
            'ditandatangani_pada' => now()->subHours(2),
            'tautan_berkas' => $pdfRelPath,
        ]);

        $rootToken = $this->rootUser->createToken('root_token')->plainTextToken;

        // 1. Client khusus pegawai:read + jp:read
        $kepegawaianResp = $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->postJson('/api/root/api-clients', [
                'nama_aplikasi' => 'SIMPEG Buleleng',
                'kode_aplikasi' => 'simpeg-buleleng',
                'scopes' => ['pegawai:read', 'jp:read'],
            ]);
        $kepegawaianResp->assertStatus(201);
        $kepegawaianToken = $kepegawaianResp->json('plain_token');

        // Akses endpoint sertifikat harus ditolak 403 karena tidak punya scope sertifikat:read
        $this->withHeader('Authorization', 'Bearer ' . $kepegawaianToken)
            ->getJson('/api/integration/sertifikat')
            ->assertStatus(403)
            ->assertJsonPath('required_scopes', ['sertifikat:read']);

        // Pegawai list (mengecualikan root & tidak membocorkan kata_sandi_hash)
        $pegawaiList = $this->withHeader('Authorization', 'Bearer ' . $kepegawaianToken)
            ->getJson('/api/integration/pegawai?nip=' . $this->peserta->nip);
        $pegawaiList->assertStatus(200)
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.nip', $this->peserta->nip)
            ->assertJsonMissingPath('data.data.0.kata_sandi_hash');

        $this->withHeader('Authorization', 'Bearer ' . $kepegawaianToken)
            ->getJson('/api/integration/pegawai/root')
            ->assertStatus(404);

        $this->withHeader('Authorization', 'Bearer ' . $kepegawaianToken)
            ->getJson('/api/integration/pegawai/' . $this->peserta->nip)
            ->assertStatus(200)
            ->assertJsonPath('data.nama_lengkap', $this->peserta->nama_lengkap);

        // Rekap JP list & detail per NIP
        $jpList = $this->withHeader('Authorization', 'Bearer ' . $kepegawaianToken)
            ->getJson('/api/integration/jp?nip=' . $this->peserta->nip);
        $jpList->assertStatus(200)
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.jumlah_pelatihan_selesai', 1)
            ->assertJsonPath('data.data.0.total_jp', 6);

        $jpDetail = $this->withHeader('Authorization', 'Bearer ' . $kepegawaianToken)
            ->getJson('/api/integration/jp/' . $this->peserta->nip);
        $jpDetail->assertStatus(200)
            ->assertJsonPath('data.total_jp', 6)
            ->assertJsonPath('data.riwayat_pelatihan.0.nomor_sertifikat', '800/001/XII/BKPSDM/2026');

        // 2. Client khusus sertifikat:read
        $sertifikatResp = $this->withHeader('Authorization', 'Bearer ' . $rootToken)
            ->postJson('/api/root/api-clients', [
                'nama_aplikasi' => 'Portal Verifikasi Sertifikat',
                'kode_aplikasi' => 'portal-sertifikat',
                'scopes' => ['sertifikat:read'],
            ]);
        $sertifikatResp->assertStatus(201);
        $sertifikatToken = $sertifikatResp->json('plain_token');

        // Akses endpoint pegawai ditolak 403
        $this->withHeader('Authorization', 'Bearer ' . $sertifikatToken)
            ->getJson('/api/integration/pegawai')
            ->assertStatus(403)
            ->assertJsonPath('required_scopes', ['pegawai:read']);

        // List sertifikat dengan query ?id=<uuid>
        $certList = $this->withHeader('Authorization', 'Bearer ' . $sertifikatToken)
            ->getJson('/api/integration/sertifikat?id=' . $sertifikat->sertifikat_id);
        $certList->assertStatus(200)
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.sertifikat_id', $sertifikat->sertifikat_id)
            ->assertJsonPath('data.data.0.nomor_sertifikat', '800/001/XII/BKPSDM/2026')
            ->assertJsonPath('data.data.0.is_signed', true);

        // Detail sertifikat via UUID dan via nomor sertifikat yang mengandung slash
        $this->withHeader('Authorization', 'Bearer ' . $sertifikatToken)
            ->getJson('/api/integration/sertifikat/' . $sertifikat->sertifikat_id)
            ->assertStatus(200)
            ->assertJsonPath('data.verification_code', 'VER-TEST-001');

        $this->withHeader('Authorization', 'Bearer ' . $sertifikatToken)
            ->getJson('/api/integration/sertifikat/800/001/XII/BKPSDM/2026')
            ->assertStatus(200)
            ->assertJsonPath('data.sertifikat_id', $sertifikat->sertifikat_id);

        // Stream PDF inline untuk preview visual di Postman
        $pdfResponse = $this->withHeader('Authorization', 'Bearer ' . $sertifikatToken)
            ->get('/api/integration/sertifikat/' . $sertifikat->sertifikat_id . '/pdf');
        $pdfResponse->assertStatus(200);
        $this->assertStringContainsString('application/pdf', (string) $pdfResponse->headers->get('Content-Type'));
        $this->assertStringContainsString('inline;', (string) $pdfResponse->headers->get('Content-Disposition'));

        // Endpoint API tak dikenal tidak boleh jatuh ke catch-all SPA HTML (harus 404)
        $this->getJson('/api/integration/endpoint-tidak-ada')
            ->assertStatus(404);
    }
}
