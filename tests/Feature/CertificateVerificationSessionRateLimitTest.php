<?php

namespace Tests\Feature;

use App\Models\Sertifikat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class CertificateVerificationSessionRateLimitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_invalid_certificate_returns_404_with_remaining_attempts(): void
    {
        $response = $this->withHeaders([
            'X-Device-Session' => 'test_user_session_alpha_1',
        ])->getJson('/api/sertifikat/validasi/INVALID-CERT-CODE-12345');

        $response->assertStatus(404)
            ->assertJson([
                'is_valid'           => false,
                'status'             => 'tidak_valid',
                'remaining_attempts' => 4,
                'locked'             => false,
            ])
            ->assertPlainCookie('device_session_id', 'test_user_session_alpha_1');
    }

    public function test_exceeding_max_failed_attempts_locks_only_that_session(): void
    {
        $sessionAlpha = 'test_user_session_alpha_fail';

        // 4 kali salah -> 404
        for ($i = 1; $i <= 4; $i++) {
            $res = $this->withHeaders([
                'X-Device-Session' => $sessionAlpha,
            ])->getJson('/api/sertifikat/validasi/WRONG-CODE-' . $i);

            $res->assertStatus(404)
                ->assertJson([
                    'remaining_attempts' => 5 - $i,
                    'locked'             => false,
                ]);
        }

        // Percobaan ke-5 -> 429 Terkunci
        $fifthRes = $this->withHeaders([
            'X-Device-Session' => $sessionAlpha,
        ])->getJson('/api/sertifikat/validasi/WRONG-CODE-5');

        $fifthRes->assertStatus(429)
            ->assertJson([
                'is_valid'           => false,
                'status'             => 'terkunci',
                'locked'             => true,
                'remaining_attempts' => 0,
            ])
            ->assertHeader('Retry-After');

        // Percobaan ke-6 -> Masih terkunci 429
        $sixthRes = $this->withHeaders([
            'X-Device-Session' => $sessionAlpha,
        ])->getJson('/api/sertifikat/validasi/WRONG-CODE-6');

        $sixthRes->assertStatus(429)
            ->assertJson([
                'locked' => true,
                'status' => 'terkunci',
            ]);
    }

    public function test_another_user_on_the_same_ip_is_not_locked_out(): void
    {
        $sessionA = 'session_device_user_a_locked';
        $sessionB = 'session_device_user_b_safe';

        // User A gagal 5 kali dan terkunci
        for ($i = 1; $i <= 5; $i++) {
            $this->withHeaders([
                'X-Device-Session' => $sessionA,
            ])->withServerVariables(['REMOTE_ADDR' => '103.111.100.50'])
              ->getJson('/api/sertifikat/validasi/WRONG-CODE-A-' . $i);
        }

        // Verifikasi User A terkunci
        $resA = $this->withHeaders([
            'X-Device-Session' => $sessionA,
        ])->withServerVariables(['REMOTE_ADDR' => '103.111.100.50'])
          ->getJson('/api/sertifikat/validasi/WRONG-CODE-A-TEST');

        $resA->assertStatus(429)->assertJson(['locked' => true]);

        // User B mengakses dari IP YANG SAMA (103.111.100.50) dengan sesi berbeda
        $resB = $this->withHeaders([
            'X-Device-Session' => $sessionB,
        ])->withServerVariables(['REMOTE_ADDR' => '103.111.100.50'])
          ->getJson('/api/sertifikat/validasi/WRONG-CODE-B-1');

        // User B TIDAK BOLEH terkunci (harus 404, remaining attempts = 4)
        $resB->assertStatus(404)
            ->assertJson([
                'is_valid'           => false,
                'status'             => 'tidak_valid',
                'remaining_attempts' => 4,
                'locked'             => false,
            ]);
    }

    public function test_successful_verification_clears_failed_attempts(): void
    {
        $sessionC = 'session_device_user_c_success';

        // 2 kali salah terlebih dahulu
        for ($i = 1; $i <= 2; $i++) {
            $this->withHeaders([
                'X-Device-Session' => $sessionC,
            ])->getJson('/api/sertifikat/validasi/WRONG-CODE-' . $i);
        }

        // Verifikasi attempts di cache saat ini bernilai 2
        $this->assertEquals(2, Cache::get('cert_verify_attempts:' . $sessionC));

        // Buat atau ambil record sertifikat uji coba
        $cert = Sertifikat::first();
        if ($cert) {
            $validCode = $cert->verification_code ?: $cert->nomor_sertifikat;

            // Akses dengan kode valid
            $successRes = $this->withHeaders([
                'X-Device-Session' => $sessionC,
            ])->getJson('/api/sertifikat/validasi/' . urlencode($validCode));

            $successRes->assertStatus(200)->assertJson(['is_valid' => true]);

            // Verifikasi counter gagal telah di-reset ke null / 0
            $this->assertNull(Cache::get('cert_verify_attempts:' . $sessionC));
        }
    }

    public function test_client_without_session_receives_generated_cookie(): void
    {
        $response = $this->getJson('/api/sertifikat/validasi/SOME-RANDOM-CODE');

        $response->assertStatus(404)
            ->assertHeader('X-Device-Session');

        $response->assertPlainCookie('device_session_id');

        $cookies = $response->headers->getCookies();
        $deviceCookie = collect($cookies)->firstWhere(fn ($c) => $c->getName() === 'device_session_id');
        $this->assertNotNull($deviceCookie);
        $this->assertStringStartsWith('cert_dev_', $deviceCookie->getValue());
    }
}
