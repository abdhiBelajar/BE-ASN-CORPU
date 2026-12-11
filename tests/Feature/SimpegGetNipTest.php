<?php

namespace Tests\Feature;

use App\Models\Pengguna;
use App\Models\PenggunaPeran;
use App\Services\PenggunaProvisioningService;
use App\Services\SimpegGetNipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SimpegGetNipTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_URL = 'https://simpeg.bulelengkab.go.id/index.php/api_lite';
    private const VALID_NIP = '199508112025061001';

    protected Pengguna $adminBkpsdm;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config()->set('services.simpeg_lite', [
            'enabled' => true,
            'base_url' => self::BASE_URL,
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
            'connect_timeout' => 3,
            'timeout' => 4,
            'verify_ssl' => true,
        ]);

        $this->adminBkpsdm = Pengguna::create([
            'nip' => '198001012005011099',
            'nama_lengkap' => 'Admin BKPSDM Uji',
            'email' => 'admin.simpeg@bkpsdm.go.id',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'admin_bkpsdm',
            'status' => 'aktif',
        ]);

        PenggunaPeran::create([
            'pengguna_id' => $this->adminBkpsdm->pengguna_id,
            'peran' => 'admin_bkpsdm',
        ]);
    }

    public function test_requires_authentication_and_admin_bkpsdm_role(): void
    {
        Http::fake();

        $this->getJson('/api/admin-bkpsdm/simpeg/pegawai/' . self::VALID_NIP)
            ->assertStatus(401);

        $peserta = Pengguna::create([
            'nip' => '199201012020011005',
            'nama_lengkap' => 'Peserta Biasa',
            'email' => 'peserta.simpeg@instansi.go.id',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'peserta',
            'status' => 'aktif',
        ]);
        PenggunaPeran::create([
            'pengguna_id' => $peserta->pengguna_id,
            'peran' => 'peserta',
        ]);

        $this->actingAs($peserta)
            ->withHeader('X-Active-Role', 'peserta')
            ->getJson('/api/admin-bkpsdm/simpeg/pegawai/' . self::VALID_NIP)
            ->assertStatus(403);

        Http::assertNothingSent();
    }

    public function test_rejects_non_18_digit_nip_without_calling_external_api(): void
    {
        Http::fake();

        foreach (['root', '12345', '19950811202506100A'] as $invalidNip) {
            $this->actingAs($this->adminBkpsdm)
                ->withHeader('X-Active-Role', 'admin_bkpsdm')
                ->getJson('/api/admin-bkpsdm/simpeg/pegawai/' . $invalidNip)
                ->assertStatus(422)
                ->assertJsonPath('success', false);
        }

        Http::assertNothingSent();
    }

    public function test_fetches_and_normalizes_simpeg_data_with_clean_nama_without_mutating_db(): void
    {
        $existingUser = Pengguna::create([
            'nip' => self::VALID_NIP,
            'nama_lengkap' => 'Uji Lama',
            'email' => 'gede.uji@bulelengkab.go.id',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'peserta',
            'jabatan' => 'Jabatan Lama',
            'rumpun_jabatan' => 'JP',
            'unit_kerja' => 'Unit Lama',
            'status' => 'aktif',
        ]);

        Http::fake([
            self::BASE_URL . '/generate_token' => Http::response([
                'access_token' => 'simpeg-token-123',
                'expires_in' => 3600,
            ], 200),
            self::BASE_URL . '/get_data_pns/' . self::VALID_NIP => Http::response([
                'success' => true,
                'data' => [
                    'nip' => self::VALID_NIP,
                    'nama' => 'Dr. I Gede Uji, S.Kom., M.TI.',
                    'jabatan' => 'Pranata Komputer Ahli Pertama',
                    'rumpun_jabatan' => 'Jabatan Fungsional Tertentu - JF',
                    'unit_kerja' => 'Badan Kepegawaian dan Pengembangan Sumber Daya Manusia',
                    'sub_unit_kerja' => 'Bidang Pengembangan Kompetensi',
                    'pangkat' => 'Penata Muda',
                    'golongan' => 'III/a',
                    'eselon' => '-',
                    'status' => 'PNS',
                ],
            ], 200),
        ]);

        $response = $this->actingAs($this->adminBkpsdm)
            ->withHeader('X-Active-Role', 'admin_bkpsdm')
            ->getJson('/api/admin-bkpsdm/simpeg/pegawai/' . self::VALID_NIP);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('source', 'simpeg')
            ->assertJsonPath('data.nip', self::VALID_NIP)
            ->assertJsonPath('data.nama_lengkap', 'I Gede Uji')
            ->assertJsonPath('data.jabatan', 'Pranata Komputer Ahli Pertama')
            ->assertJsonPath('data.rumpun_jabatan', 'JF')
            ->assertJsonPath('data.unit_kerja', 'Badan Kepegawaian dan Pengembangan Sumber Daya Manusia')
            ->assertJsonMissingPath('data.nama');

        // Record pengguna di DB tidak boleh langsung berubah sebelum Admin menekan Update.
        $freshUser = $existingUser->fresh();
        $this->assertSame('Uji Lama', $freshUser->nama_lengkap);
        $this->assertSame('Jabatan Lama', $freshUser->jabatan);
        $this->assertSame('JP', $freshUser->rumpun_jabatan);
        $this->assertSame('Unit Lama', $freshUser->unit_kerja);
        $this->assertSame('simpeg-token-123', Cache::get(SimpegGetNipService::CACHE_KEY));

        // Saat Admin menekan Update dengan nama hasil sinkronisasi, nama tersimpan tanpa gelar.
        $this->actingAs($this->adminBkpsdm)
            ->withHeader('X-Active-Role', 'admin_bkpsdm')
            ->putJson('/api/admin-bkpsdm/pengguna/' . $existingUser->pengguna_id, [
                'nama_lengkap' => 'Dr. I Gede Uji, S.Kom., M.TI.',
                'jabatan' => 'Pranata Komputer Ahli Pertama',
                'rumpun_jabatan' => 'JF',
                'unit_kerja' => 'Badan Kepegawaian dan Pengembangan Sumber Daya Manusia',
            ])
            ->assertOk()
            ->assertJsonPath('data.nama_lengkap', 'I Gede Uji');

        $this->assertSame('I Gede Uji', $existingUser->fresh()->nama_lengkap);
    }

    public function test_refreshes_cached_token_and_retries_once_on_401(): void
    {
        Cache::put(SimpegGetNipService::CACHE_KEY, 'expired-token', SimpegGetNipService::CACHE_TTL_SECONDS);

        $dataCalls = 0;

        Http::fake(function (Request $request) use (&$dataCalls) {
            if ($request->url() === self::BASE_URL . '/generate_token') {
                return Http::response([
                    'access_token' => 'fresh-token-456',
                    'expires_in' => 3600,
                ], 200);
            }

            if ($request->url() === self::BASE_URL . '/get_data_pns/' . self::VALID_NIP) {
                $dataCalls++;
                if ($request->hasHeader('Authorization', 'Bearer expired-token')) {
                    return Http::response(['message' => 'Token expired'], 401);
                }

                if ($request->hasHeader('Authorization', 'Bearer fresh-token-456')) {
                    return Http::response([
                        'success' => true,
                        'data' => [
                            'nip' => self::VALID_NIP,
                            'jabatan' => 'Analis SDM Aparatur Ahli Muda',
                            'rumpun_jabatan' => 'Jabatan Administrasi - JA',
                            'unit_kerja' => '',
                            'sub_unit_kerja' => 'Sekretariat BKPSDM',
                        ],
                    ], 200);
                }
            }

            return Http::response([], 500);
        });

        $response = $this->actingAs($this->adminBkpsdm)
            ->withHeader('X-Active-Role', 'admin_bkpsdm')
            ->getJson('/api/admin-bkpsdm/simpeg/pegawai/' . self::VALID_NIP);

        $response->assertOk()
            ->assertJsonPath('data.jabatan', 'Analis SDM Aparatur Ahli Muda')
            ->assertJsonPath('data.rumpun_jabatan', 'JA')
            ->assertJsonPath('data.unit_kerja', 'Sekretariat BKPSDM');

        $this->assertSame(2, $dataCalls);
        $this->assertSame('fresh-token-456', Cache::get(SimpegGetNipService::CACHE_KEY));
    }

    public function test_handles_404_not_found_and_connection_timeout_safely(): void
    {
        Http::fake([
            self::BASE_URL . '/generate_token' => Http::response([
                'access_token' => 'valid-token',
            ], 200),
            self::BASE_URL . '/get_data_pns/' . self::VALID_NIP => Http::response([
                'success' => false,
                'message' => 'Pegawai tidak ditemukan pada SIMPEG.',
            ], 404),
        ]);

        $this->actingAs($this->adminBkpsdm)
            ->withHeader('X-Active-Role', 'admin_bkpsdm')
            ->getJson('/api/admin-bkpsdm/simpeg/pegawai/' . self::VALID_NIP)
            ->assertStatus(404)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'NOT_FOUND')
            ->assertJsonPath('message', 'Pegawai tidak ditemukan pada SIMPEG.');

        Cache::flush();

        Http::fake(function () {
            throw new ConnectionException('cURL error 28: Connection timed out');
        });

        $timeoutResponse = $this->actingAs($this->adminBkpsdm)
            ->withHeader('X-Active-Role', 'admin_bkpsdm')
            ->getJson('/api/admin-bkpsdm/simpeg/pegawai/' . self::VALID_NIP);

        $timeoutResponse->assertStatus(502)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'UNREACHABLE');

        $this->assertStringNotContainsString('test-client-secret', $timeoutResponse->getContent());
        $this->assertStringNotContainsString('cURL error 28', $timeoutResponse->getContent());
    }

    public function test_returns_503_when_simpeg_credentials_are_not_configured(): void
    {
        Http::fake();

        config()->set('services.simpeg_lite.client_id', '');
        config()->set('services.simpeg_lite.client_secret', '');

        $this->actingAs($this->adminBkpsdm)
            ->withHeader('X-Active-Role', 'admin_bkpsdm')
            ->getJson('/api/admin-bkpsdm/simpeg/pegawai/' . self::VALID_NIP)
            ->assertStatus(503)
            ->assertJsonPath('code', 'NOT_CONFIGURED');

        Http::assertNothingSent();
    }

    public function test_normalizes_simpeg_rumpun_jabatan_formats(): void
    {
        $this->assertSame('JPT', PenggunaProvisioningService::normalizeRumpunJabatan('Jabatan Pimpinan Tinggi Pratama - JPT'));
        $this->assertSame('JPT', PenggunaProvisioningService::normalizeRumpunJabatan('Pimpinan Tinggi Madya'));
        $this->assertSame('JA', PenggunaProvisioningService::normalizeRumpunJabatan('Jabatan Administrasi - JA'));
        $this->assertSame('JA', PenggunaProvisioningService::normalizeRumpunJabatan('Jabatan Administrator'));
        $this->assertSame('JA', PenggunaProvisioningService::normalizeRumpunJabatan('Jabatan Pengawas'));
        $this->assertSame('JF', PenggunaProvisioningService::normalizeRumpunJabatan('Jabatan Fungsional Tertentu - JF'));
        $this->assertSame('JF', PenggunaProvisioningService::normalizeRumpunJabatan('Fungsional Umum'));
        $this->assertSame('JP', PenggunaProvisioningService::normalizeRumpunJabatan('Jabatan Pelaksana - JP'));
        $this->assertSame('JP', PenggunaProvisioningService::normalizeRumpunJabatan('Pelaksana'));
        $this->assertNull(PenggunaProvisioningService::normalizeRumpunJabatan('Tidak Dikenal'));
    }

    public function test_include_name_returns_cleaned_nama_lengkap_without_gelar(): void
    {
        Http::fake([
            self::BASE_URL . '/generate_token' => Http::response([
                'access_token' => 'simpeg-token-add',
                'expires_in' => 3600,
            ], 200),
            self::BASE_URL . '/get_data_pns/' . self::VALID_NIP => Http::response([
                'success' => true,
                'data' => [
                    'nip' => self::VALID_NIP,
                    'nama' => 'Dr. I Gede Uji, S.Kom., M.TI.',
                    'jabatan' => 'Pranata Komputer Ahli Pertama',
                    'rumpun_jabatan' => 'Jabatan Fungsional Tertentu - JF',
                    'unit_kerja' => 'Badan Kepegawaian dan Pengembangan Sumber Daya Manusia',
                ],
            ], 200),
        ]);

        $this->actingAs($this->adminBkpsdm)
            ->withHeader('X-Active-Role', 'admin_bkpsdm')
            ->getJson('/api/admin-bkpsdm/simpeg/pegawai/' . self::VALID_NIP . '?include_name=1')
            ->assertOk()
            ->assertJsonPath('data.nip', self::VALID_NIP)
            ->assertJsonPath('data.nama_lengkap', 'I Gede Uji')
            ->assertJsonPath('data.jabatan', 'Pranata Komputer Ahli Pertama')
            ->assertJsonPath('data.rumpun_jabatan', 'JF')
            ->assertJsonPath('data.unit_kerja', 'Badan Kepegawaian dan Pengembangan Sumber Daya Manusia');
    }

    public function test_include_name_returns_409_when_nip_already_registered(): void
    {
        Http::fake();

        Pengguna::create([
            'nip' => self::VALID_NIP,
            'nama_lengkap' => 'Sudah Ada',
            'email' => 'sudah.ada@bulelengkab.go.id',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'peserta',
            'status' => 'aktif',
        ]);

        $this->actingAs($this->adminBkpsdm)
            ->withHeader('X-Active-Role', 'admin_bkpsdm')
            ->getJson('/api/admin-bkpsdm/simpeg/pegawai/' . self::VALID_NIP . '?include_name=1')
            ->assertStatus(409)
            ->assertJsonPath('code', 'ALREADY_REGISTERED');

        Http::assertNothingSent();
    }

    public function test_strips_gelar_from_nama_and_on_store(): void
    {
        $this->assertSame('Budi Santoso', SimpegGetNipService::stripNamaGelar('Budi Santoso, S.Kom'));
        $this->assertSame('I Gede Uji', SimpegGetNipService::stripNamaGelar('I Gede Uji, S.Kom., M.TI.'));
        $this->assertSame('Ni Made Ayu', SimpegGetNipService::stripNamaGelar('Dr. Ni Made Ayu, S.Ked., M.Kes.'));
        $this->assertSame('I Wayan Jaya', SimpegGetNipService::stripNamaGelar('Prof. Dr. Ir. I Wayan Jaya, M.Sc.'));
        $this->assertSame('Luh Made Sukmawati', SimpegGetNipService::stripNamaGelar('dr. Luh Made Sukmawati, Sp.A'));
        $this->assertSame('Ahmad Fauzi', SimpegGetNipService::stripNamaGelar('H. Ahmad Fauzi, S.Ag.'));
        $this->assertSame('I Nyoman Adi Putra', SimpegGetNipService::stripNamaGelar('I Nyoman Adi Putra'));
        $this->assertSame('Hendra Wijaya', SimpegGetNipService::stripNamaGelar('Hendra Wijaya'));
        $this->assertSame('Irwan Santoso', SimpegGetNipService::stripNamaGelar('Irwan Santoso'));

        $this->actingAs($this->adminBkpsdm)
            ->withHeader('X-Active-Role', 'admin_bkpsdm')
            ->postJson('/api/admin-bkpsdm/pengguna', [
                'nip' => '199601012025061002',
                'nama_lengkap' => 'Dr. Putu Eka, S.Kom., M.M.',
                'email' => 'putu.eka@bulelengkab.go.id',
                'roles' => ['peserta'],
                'jabatan' => 'Pranata Komputer Ahli Pertama',
                'rumpun_jabatan' => 'JF',
                'unit_kerja' => 'BKPSDM',
            ])
            ->assertCreated()
            ->assertJsonPath('data.nama_lengkap', 'Putu Eka');

        $this->assertDatabaseHas('pengguna', [
            'nip' => '199601012025061002',
            'nama_lengkap' => 'Putu Eka',
        ]);
    }

    public function test_peserta_can_sync_own_profile_from_simpeg_and_persist_without_gelar(): void
    {
        $peserta = Pengguna::create([
            'nip' => self::VALID_NIP,
            'nama_lengkap' => 'Nama Lama',
            'email' => 'peserta.sync@bulelengkab.go.id',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'peserta',
            'jabatan' => 'Jabatan Lama',
            'rumpun_jabatan' => 'JP',
            'unit_kerja' => 'Unit Lama',
            'status' => 'aktif',
        ]);
        PenggunaPeran::create([
            'pengguna_id' => $peserta->pengguna_id,
            'peran' => 'peserta',
        ]);

        Http::fake([
            self::BASE_URL . '/generate_token' => Http::response([
                'access_token' => 'peserta-simpeg-token',
                'expires_in' => 3600,
            ], 200),
            self::BASE_URL . '/get_data_pns/' . self::VALID_NIP => Http::response([
                'success' => true,
                'data' => [
                    'nip' => self::VALID_NIP,
                    'nama' => 'Dr. Ni Luh Sari, S.Kom., M.TI.',
                    'jabatan' => 'Pranata Komputer Ahli Muda',
                    'rumpun_jabatan' => 'Jabatan Fungsional Tertentu - JF',
                    'unit_kerja' => 'Dinas Komunikasi, Informatika, Persandian, dan Statistik',
                ],
            ], 200),
        ]);

        $this->actingAs($peserta)
            ->withHeader('X-Active-Role', 'peserta')
            ->postJson('/api/user/sync-simpeg')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.nama_lengkap', 'Ni Luh Sari')
            ->assertJsonPath('data.jabatan', 'Pranata Komputer Ahli Muda')
            ->assertJsonPath('data.rumpun_jabatan', 'JF')
            ->assertJsonPath('data.unit_kerja', 'Dinas Komunikasi, Informatika, Persandian, dan Statistik');

        $fresh = $peserta->fresh();
        $this->assertSame('Ni Luh Sari', $fresh->nama_lengkap);
        $this->assertSame('Pranata Komputer Ahli Muda', $fresh->jabatan);
        $this->assertSame('JF', $fresh->rumpun_jabatan);
        $this->assertSame('Dinas Komunikasi, Informatika, Persandian, dan Statistik', $fresh->unit_kerja);
    }

    public function test_peserta_sync_rejects_non_18_digit_nip_and_keeps_data_on_error(): void
    {
        Http::fake();

        $non18Peserta = Pengguna::create([
            'nip' => '12345',
            'nama_lengkap' => 'Akun Uji',
            'email' => 'non18@bulelengkab.go.id',
            'kata_sandi_hash' => Hash::make('Password123!'),
            'kata_sandi_diatur_pada' => now(),
            'peran' => 'peserta',
            'status' => 'aktif',
        ]);
        PenggunaPeran::create([
            'pengguna_id' => $non18Peserta->pengguna_id,
            'peran' => 'peserta',
        ]);

        $this->actingAs($non18Peserta)
            ->withHeader('X-Active-Role', 'peserta')
            ->postJson('/api/user/sync-simpeg')
            ->assertStatus(422)
            ->assertJsonPath('code', 'INVALID_NIP');

        Http::assertNothingSent();
    }
}
