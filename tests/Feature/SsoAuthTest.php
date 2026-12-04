<?php

namespace Tests\Feature;

use App\Models\PegawaiSimpeg;
use App\Models\Pengguna;
use App\Models\PenggunaPeran;
use App\Models\SsoSession;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SsoAuthTest extends TestCase
{
    use RefreshDatabase;

    protected string $privateKeyPem;
    protected array $jwksPayload;
    protected string $issuer = 'https://sso.bllkom.site/kc/realms/Buleleng';
    protected string $portalUrl = 'https://sso.bllkom.site';
    protected string $clientId = 'corpu-client';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config()->set('services.sso', [
            'enabled' => true,
            'issuer' => $this->issuer,
            'portal_url' => $this->portalUrl,
            'client_id' => $this->clientId,
            'client_secret' => 'corpu-secret',
            'redirect_uri' => 'http://localhost:5173/sso/callback',
            'scopes' => 'openid profile email',
            'verify_ssl' => false,
            'auto_provision' => true,
        ]);

        ['privateKeyPem' => $privateKeyPem, 'details' => $details] = $this->generateRsaKeyPair();

        $this->privateKeyPem = $privateKeyPem;
        $this->jwksPayload = [
            'keys' => [[
                'kty' => 'RSA',
                'use' => 'sig',
                'alg' => 'RS256',
                'kid' => 'test-key-1',
                'n' => $this->base64UrlEncode($details['rsa']['n']),
                'e' => $this->base64UrlEncode($details['rsa']['e']),
            ]],
        ];
    }

    protected function generateRsaKeyPair(): array
    {
        $options = [
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];

        $configCandidates = array_filter([
            getenv('OPENSSL_CONF') ?: null,
            dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'extras' . DIRECTORY_SEPARATOR . 'ssl' . DIRECTORY_SEPARATOR . 'openssl.cnf',
            dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'extras' . DIRECTORY_SEPARATOR . 'ssl' . DIRECTORY_SEPARATOR . 'openssl.cnf',
            'C:/laragon/etc/ssl/openssl.cnf',
        ]);

        $keyResource = @openssl_pkey_new($options);
        $usedConfig = null;

        if ($keyResource === false) {
            foreach ($configCandidates as $candidate) {
                if (is_file($candidate)) {
                    $candidateOptions = $options + ['config' => $candidate];
                    $keyResource = @openssl_pkey_new($candidateOptions);
                    if ($keyResource !== false) {
                        $usedConfig = $candidate;
                        break;
                    }
                }
            }
        }

        if ($keyResource === false) {
            $this->fail('OpenSSL gagal membuat RSA keypair untuk pengujian SSO.');
        }

        $exportOptions = $usedConfig !== null ? ['config' => $usedConfig] : [];
        if (!@openssl_pkey_export($keyResource, $privateKeyPem, null, $exportOptions)) {
            $this->fail('OpenSSL gagal mengekspor private key RSA untuk pengujian SSO.');
        }

        $details = openssl_pkey_get_details($keyResource);

        return [
            'privateKeyPem' => $privateKeyPem,
            'details' => $details,
        ];
    }

    protected function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    protected function signJwt(array $claims, ?string $privateKey = null, string $kid = 'test-key-1'): string
    {
        return JWT::encode($claims, $privateKey ?? $this->privateKeyPem, 'RS256', $kid);
    }

    protected function seedLoginState(string $state = 'valid-state-123', string $verifier = 'valid-verifier-1234567890'): void
    {
        Cache::put("sso:state:{$state}", [
            'code_verifier' => $verifier,
        ], now()->addMinutes(5));
    }

    protected function fakeKeycloakTokenAndJwks(array $accessOverrides = [], array $idOverrides = []): void
    {
        $now = time();

        $accessToken = $this->signJwt(array_merge([
            'iss' => $this->issuer,
            'sub' => 'kc-sub-1001',
            'sid' => 'kc-sid-1001',
            'preferred_username' => '199001012020011001',
            'name' => 'Pegawai SSO',
            'email' => 'pegawai.sso@bulelengkab.go.id',
            'realm_access' => ['roles' => ['user']],
            'iat' => $now,
            'exp' => $now + 300,
        ], $accessOverrides));

        $idToken = $this->signJwt(array_merge([
            'iss' => $this->issuer,
            'aud' => $this->clientId,
            'sub' => 'kc-sub-1001',
            'sid' => 'kc-sid-1001',
            'preferred_username' => '199001012020011001',
            'name' => 'Pegawai SSO',
            'email' => 'pegawai.sso@bulelengkab.go.id',
            'iat' => $now,
            'exp' => $now + 300,
        ], $idOverrides));

        Http::fake([
            $this->issuer . '/protocol/openid-connect/token' => Http::response([
                'access_token' => $accessToken,
                'id_token' => $idToken,
                'token_type' => 'Bearer',
                'expires_in' => 300,
            ], 200),
            $this->issuer . '/protocol/openid-connect/certs' => Http::response($this->jwksPayload, 200),
        ]);
    }

    public function test_login_url_returns_keycloak_authorize_url_and_stores_state(): void
    {
        $response = $this->getJson('/api/sso/login-url');

        $response->assertStatus(200)->assertJsonStructure(['url']);
        $url = $response->json('url');

        $this->assertStringStartsWith($this->issuer . '/protocol/openid-connect/auth?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertEquals($this->clientId, $query['client_id'] ?? null);
        $this->assertEquals('http://localhost:5173/sso/callback', $query['redirect_uri'] ?? null);
        $this->assertEquals('code', $query['response_type'] ?? null);
        $this->assertEquals('S256', $query['code_challenge_method'] ?? null);
        $this->assertNotEmpty($query['state'] ?? null);
        $this->assertNotEmpty($query['code_challenge'] ?? null);

        $cached = Cache::get('sso:state:' . $query['state']);
        $this->assertIsArray($cached);
        $this->assertNotEmpty($cached['code_verifier'] ?? null);
    }

    public function test_callback_rejects_invalid_or_reused_state(): void
    {
        $respInvalid = $this->postJson('/api/sso/callback', [
            'code' => 'auth-code-1',
            'state' => 'unknown-state',
        ]);
        $respInvalid->assertStatus(400)->assertJson(['error_type' => 'invalid_state']);

        $this->seedLoginState('one-time-state');
        $this->fakeLoginWithoutErrors();

        $this->postJson('/api/sso/callback', [
            'code' => 'auth-code-1',
            'state' => 'one-time-state',
        ])->assertStatus(200);

        // State hanya boleh dipakai sekali
        $this->postJson('/api/sso/callback', [
            'code' => 'auth-code-2',
            'state' => 'one-time-state',
        ])->assertStatus(400)->assertJson(['error_type' => 'invalid_state']);
    }

    protected function fakeLoginWithoutErrors(): void
    {
        $this->fakeKeycloakTokenAndJwks([
            'sub' => 'kc-sub-onetime',
            'preferred_username' => '199001012020011099',
        ], [
            'sub' => 'kc-sub-onetime',
            'preferred_username' => '199001012020011099',
        ]);
    }

    public function test_callback_rejects_user_without_aplikasi_umum_role(): void
    {
        $this->seedLoginState('state-no-role');
        $this->fakeKeycloakTokenAndJwks([
            'realm_access' => ['roles' => ['uma_authorization']],
        ]);

        $response = $this->postJson('/api/sso/callback', [
            'code' => 'auth-code-no-role',
            'state' => 'state-no-role',
        ]);

        $response->assertStatus(403)->assertJson(['error_type' => 'sso_role_denied']);
    }

    public function test_callback_links_existing_unactivated_user_and_ignores_sso_root_role(): void
    {
        $pengguna = new Pengguna([
            'nip' => '199001012020011002',
            'nama_lengkap' => 'ASN Belum Aktivasi',
            'email' => 'belum.aktivasi@bulelengkab.go.id',
            'peran' => 'peserta',
            'status' => 'aktif',
        ]);
        $pengguna->acakKataSandi()->save();
        PenggunaPeran::create([
            'pengguna_id' => $pengguna->pengguna_id,
            'peran' => 'peserta',
        ]);

        $this->seedLoginState('state-link');
        $this->fakeKeycloakTokenAndJwks([
            'sub' => 'kc-sub-link-2',
            'sid' => 'kc-sid-link-2',
            'preferred_username' => '199001012020011002',
            'realm_access' => ['roles' => ['root']],
        ], [
            'sub' => 'kc-sub-link-2',
            'sid' => 'kc-sid-link-2',
            'preferred_username' => '199001012020011002',
        ]);

        $response = $this->postJson('/api/sso/callback', [
            'code' => 'auth-code-link',
            'state' => 'state-link',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'auth_source' => 'sso',
                'token_type' => 'Bearer',
            ]);

        $userPayload = $response->json('user');
        $this->assertContains('peserta', $userPayload['roles']);
        $this->assertNotContains('root', $userPayload['roles']);
        $this->assertEquals('peserta', $userPayload['active_role']);

        $fresh = $pengguna->fresh();
        $this->assertEquals('kc-sub-link-2', $fresh->external_auth_id);
        $this->assertFalse($fresh->sudah_aktivasi);

        $session = SsoSession::where('pengguna_id', $fresh->pengguna_id)->first();
        $this->assertNotNull($session);
        $this->assertEquals('kc-sub-link-2', $session->sso_sub);
        $this->assertEquals('kc-sid-link-2', $session->sso_sid);
        $this->assertNotEquals($session->id_token, $session->getRawOriginal('id_token'));
    }

    public function test_callback_auto_provisions_new_user_and_normalizes_email_and_rumpun(): void
    {
        // Buat pengguna lain agar email bentrok saat auto-provisioning
        $existing = new Pengguna([
            'nip' => '198801012015011001',
            'nama_lengkap' => 'Pengguna Existing',
            'email' => 'bentrok.sso@bulelengkab.go.id',
            'peran' => 'peserta',
            'status' => 'aktif',
        ]);
        $existing->acakKataSandi()->save();

        PegawaiSimpeg::create([
            'nip' => '199501012022011005',
            'nama_lengkap' => 'ASN Baru Dari SIMPEG',
            'jabatan' => 'Pengadministrasi Perkantoran',
            'rumpun_jabatan' => 'JP',
            'unit_kerja' => 'BKPSDM Kabupaten Buleleng',
            'email' => 'bentrok.sso@bulelengkab.go.id',
        ]);

        $this->seedLoginState('state-provision');
        $this->fakeKeycloakTokenAndJwks([
            'sub' => 'kc-sub-new-5',
            'sid' => 'kc-sid-new-5',
            'preferred_username' => '199501012022011005',
            'name' => 'Nama SSO Fallback',
            'email' => 'bentrok.sso@bulelengkab.go.id',
            'realm_access' => ['roles' => ['user']],
        ], [
            'sub' => 'kc-sub-new-5',
            'sid' => 'kc-sid-new-5',
            'preferred_username' => '199501012022011005',
            'name' => 'Nama SSO Fallback',
            'email' => 'bentrok.sso@bulelengkab.go.id',
        ]);

        $response = $this->postJson('/api/sso/callback', [
            'code' => 'auth-code-provision',
            'state' => 'state-provision',
        ]);

        $response->assertStatus(200)->assertJson(['auth_source' => 'sso']);

        $provisioned = Pengguna::where('nip', '199501012022011005')->first();
        $this->assertNotNull($provisioned);
        $this->assertEquals('peserta', $provisioned->peran);
        $this->assertEquals('aktif', $provisioned->status);
        $this->assertEquals('kc-sub-new-5', $provisioned->external_auth_id);
        $this->assertEquals('ASN Baru Dari SIMPEG', $provisioned->nama_lengkap);
        $this->assertEquals('JP', $provisioned->rumpun_jabatan);
        $this->assertNull($provisioned->kata_sandi_diatur_pada);
        $this->assertNull($provisioned->email);

        $this->assertDatabaseHas('pengguna_peran', [
            'pengguna_id' => $provisioned->pengguna_id,
            'peran' => 'peserta',
        ]);

        // Pastikan pemetaan 'Pelaksana' -> 'JP' dan nilai tak dikenal -> null
        $this->assertEquals('JP', \App\Services\PenggunaProvisioningService::normalizeRumpunJabatan('Pelaksana'));
        $this->assertNull(\App\Services\PenggunaProvisioningService::normalizeRumpunJabatan('LAINNYA'));
    }

    public function test_callback_rejects_nip_longer_than_20_characters(): void
    {
        $this->seedLoginState('state-long-nip');
        $this->fakeKeycloakTokenAndJwks([
            'sub' => 'kc-sub-long',
            'preferred_username' => str_repeat('1', 21),
        ], [
            'sub' => 'kc-sub-long',
            'preferred_username' => str_repeat('1', 21),
        ]);

        $response = $this->postJson('/api/sso/callback', [
            'code' => 'auth-code-long',
            'state' => 'state-long-nip',
        ]);

        $response->assertStatus(422)->assertJson(['error_type' => 'nip_too_long']);
    }

    public function test_callback_rejects_inactive_and_soft_deleted_pengguna(): void
    {
        $inactive = new Pengguna([
            'nip' => '199001012020011003',
            'nama_lengkap' => 'ASN Nonaktif',
            'email' => 'nonaktif@bulelengkab.go.id',
            'peran' => 'peserta',
            'status' => 'nonaktif',
            'external_auth_id' => 'kc-sub-inactive',
        ]);
        $inactive->acakKataSandi()->save();

        $this->seedLoginState('state-inactive');
        $this->fakeKeycloakTokenAndJwks([
            'sub' => 'kc-sub-inactive',
            'preferred_username' => '199001012020011003',
        ], [
            'sub' => 'kc-sub-inactive',
            'preferred_username' => '199001012020011003',
        ]);

        $this->postJson('/api/sso/callback', [
            'code' => 'code-inactive',
            'state' => 'state-inactive',
        ])->assertStatus(403)->assertJson(['error_type' => 'account_inactive']);

        $deleted = new Pengguna([
            'nip' => '199001012020011004',
            'nama_lengkap' => 'ASN Dihapus',
            'email' => 'deleted@bulelengkab.go.id',
            'peran' => 'peserta',
            'status' => 'aktif',
            'external_auth_id' => 'kc-sub-deleted',
        ]);
        $deleted->acakKataSandi()->save();
        $deleted->delete();

        $this->seedLoginState('state-deleted');
        $this->fakeKeycloakTokenAndJwks([
            'sub' => 'kc-sub-deleted',
            'preferred_username' => '199001012020011004',
        ], [
            'sub' => 'kc-sub-deleted',
            'preferred_username' => '199001012020011004',
        ]);

        $this->postJson('/api/sso/callback', [
            'code' => 'code-deleted',
            'state' => 'state-deleted',
        ])->assertStatus(403)->assertJson(['error_type' => 'account_inactive']);
    }

    public function test_backchannel_logout_rejects_invalid_tokens(): void
    {
        Http::fake([
            $this->issuer . '/protocol/openid-connect/certs' => Http::response($this->jwksPayload, 200),
        ]);

        $now = time();

        // 1. Signature dari private key lain
        ['privateKeyPem' => $otherPrivatePem] = $this->generateRsaKeyPair();
        $badSigToken = $this->signJwt([
            'iss' => $this->issuer,
            'aud' => $this->clientId,
            'sub' => 'kc-sub-1',
            'sid' => 'kc-sid-1',
            'iat' => $now,
            'exp' => $now + 120,
            'events' => ['http://schemas.openid.net/event/backchannel-logout' => new \stdClass()],
        ], $otherPrivatePem);

        $this->post('/api/sso/backchannel-logout', ['logout_token' => $badSigToken])->assertStatus(400);

        // 2. Audience salah
        $wrongAudToken = $this->signJwt([
            'iss' => $this->issuer,
            'aud' => 'other-client',
            'sub' => 'kc-sub-1',
            'sid' => 'kc-sid-1',
            'iat' => $now,
            'exp' => $now + 120,
            'events' => ['http://schemas.openid.net/event/backchannel-logout' => new \stdClass()],
        ]);
        $this->post('/api/sso/backchannel-logout', ['logout_token' => $wrongAudToken])->assertStatus(400);

        // 3. Tanpa event backchannel-logout
        $missingEventsToken = $this->signJwt([
            'iss' => $this->issuer,
            'aud' => $this->clientId,
            'sub' => 'kc-sub-1',
            'sid' => 'kc-sid-1',
            'iat' => $now,
            'exp' => $now + 120,
        ]);
        $this->post('/api/sso/backchannel-logout', ['logout_token' => $missingEventsToken])->assertStatus(400);

        // 4. Mengandung nonce (dilarang oleh OIDC Back-Channel Logout 1.0)
        $nonceToken = $this->signJwt([
            'iss' => $this->issuer,
            'aud' => $this->clientId,
            'sub' => 'kc-sub-1',
            'sid' => 'kc-sid-1',
            'nonce' => 'forbidden-nonce',
            'iat' => $now,
            'exp' => $now + 120,
            'events' => ['http://schemas.openid.net/event/backchannel-logout' => new \stdClass()],
        ]);
        $this->post('/api/sso/backchannel-logout', ['logout_token' => $nonceToken])->assertStatus(400);
    }

    public function test_backchannel_logout_revokes_sanctum_token_and_sso_session(): void
    {
        $this->seedLoginState('state-bc');
        $this->fakeKeycloakTokenAndJwks([
            'sub' => 'kc-sub-bc',
            'sid' => 'kc-sid-bc',
            'preferred_username' => '199101012020011011',
        ], [
            'sub' => 'kc-sub-bc',
            'sid' => 'kc-sid-bc',
            'preferred_username' => '199101012020011011',
        ]);

        $loginResp = $this->postJson('/api/sso/callback', [
            'code' => 'code-bc',
            'state' => 'state-bc',
        ])->assertStatus(200);

        $bearer = $loginResp->json('access_token');
        $this->assertEquals(1, SsoSession::where('sso_sid', 'kc-sid-bc')->count());

        $this->withHeader('Authorization', 'Bearer ' . $bearer)
            ->getJson('/api/me')
            ->assertStatus(200);

        $now = time();
        $logoutToken = $this->signJwt([
            'iss' => $this->issuer,
            'aud' => $this->clientId,
            'sub' => 'kc-sub-bc',
            'sid' => 'kc-sid-bc',
            'jti' => 'logout-jti-1',
            'iat' => $now,
            'exp' => $now + 120,
            'events' => ['http://schemas.openid.net/event/backchannel-logout' => new \stdClass()],
        ]);

        $this->post('/api/sso/backchannel-logout', [
            'logout_token' => $logoutToken,
        ])->assertStatus(200)->assertJson([
            'status' => 'ok',
            'revoked_sessions' => 1,
        ]);

        $this->assertEquals(0, SsoSession::where('sso_sid', 'kc-sid-bc')->count());

        // Pastikan token benar-benar dicabut saat dipakai ulang ke /api/me
        app('auth')->forgetGuards();
        $this->withHeader('Authorization', 'Bearer ' . $bearer)
            ->getJson('/api/me')
            ->assertStatus(401);
    }

    public function test_sso_logout_returns_local_and_global_redirect_urls_and_revokes_token(): void
    {
        // 1. Mode local
        $this->seedLoginState('state-logout-local');
        $this->fakeKeycloakTokenAndJwks([
            'sub' => 'kc-sub-logout-1',
            'sid' => 'kc-sid-logout-1',
            'preferred_username' => '199201012020011022',
        ], [
            'sub' => 'kc-sub-logout-1',
            'sid' => 'kc-sid-logout-1',
            'preferred_username' => '199201012020011022',
        ]);

        $localLogin = $this->postJson('/api/sso/callback', [
            'code' => 'code-local',
            'state' => 'state-logout-local',
        ])->assertStatus(200);

        $localBearer = $localLogin->json('access_token');
        $localResp = $this->withHeader('Authorization', 'Bearer ' . $localBearer)
            ->postJson('/api/sso/logout', ['mode' => 'local']);

        $localResp->assertStatus(200)
            ->assertJson([
                'mode' => 'local',
                'redirect_url' => $this->portalUrl . '/layanan-berakhir?app=' . $this->clientId,
            ]);
        $this->assertEquals(0, SsoSession::where('sso_sid', 'kc-sid-logout-1')->count());

        // 2. Mode global (reset cached Sanctum guard sebelum berpindah Bearer token dalam satu test)
        app('auth')->forgetGuards();
        $this->seedLoginState('state-logout-global');
        $this->fakeKeycloakTokenAndJwks([
            'sub' => 'kc-sub-logout-2',
            'sid' => 'kc-sid-logout-2',
            'preferred_username' => '199201012020011023',
        ], [
            'sub' => 'kc-sub-logout-2',
            'sid' => 'kc-sid-logout-2',
            'preferred_username' => '199201012020011023',
        ]);

        $globalLogin = $this->postJson('/api/sso/callback', [
            'code' => 'code-global',
            'state' => 'state-logout-global',
        ])->assertStatus(200);

        $globalBearer = $globalLogin->json('access_token');
        $globalResp = $this->withHeader('Authorization', 'Bearer ' . $globalBearer)
            ->postJson('/api/sso/logout', ['mode' => 'global']);

        $globalResp->assertStatus(200)->assertJson(['mode' => 'global']);
        $redirectUrl = $globalResp->json('redirect_url');
        $this->assertStringStartsWith($this->issuer . '/protocol/openid-connect/logout?', $redirectUrl);
        parse_str((string) parse_url($redirectUrl, PHP_URL_QUERY), $query);
        $this->assertEquals($this->portalUrl . '/login', $query['post_logout_redirect_uri'] ?? null);
        $this->assertNotEmpty($query['id_token_hint'] ?? null);
        $this->assertEquals(0, SsoSession::where('sso_sid', 'kc-sid-logout-2')->count());
    }
}
