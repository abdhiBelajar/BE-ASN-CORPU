<?php

namespace Tests\Feature;

use App\Mail\ForgotPasswordOtpMail;
use App\Models\Pengguna;
use App\Models\Verification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class ChangePasswordOtpSecurityTest extends TestCase
{
    protected Pengguna $user;
    protected string $plainPassword = 'PasswordLama123!';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        // Bersihkan seluruh rate limiter terkait fitur ini
        RateLimiter::clear('change_pwd_cooldown:test_user_id_123');
        RateLimiter::clear('change_pwd_req_account:test_user_id_123');
        RateLimiter::clear('change_pwd_verify_lockout:test_user_id_123');

        $this->user = Pengguna::updateOrCreate(
            ['nip' => '199201012015011001'],
            [
                'pengguna_id' => 'test_user_id_123',
                'nama_lengkap' => 'Pengguna Audit Test',
                'email' => 'pengguna.audit@bulelengkab.go.id',
                'kata_sandi_hash' => Hash::make($this->plainPassword),
                'kata_sandi_diatur_pada' => now(),
                'peran' => 'peserta',
                'status' => 'aktif',
            ]
        );
    }

    /** Skenario 1: Pengguna memasukkan email yang sesuai dengan akun login -> OTP berhasil dikirim */
    public function test_request_otp_with_matching_email_succeeds_and_hashes_otp(): void
    {
        $token = $this->user->createToken('test_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/change-password/request-otp', [
                'email' => 'pengguna.audit@bulelengkab.go.id',
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
            ])
            ->assertJsonStructure(['status', 'message', 'unique_id']);

        // OTP tidak boleh bocor pada response API
        $this->assertArrayNotHasKey('otp', $response->json());

        // Verifikasi database record
        $verification = Verification::where('user_id', $this->user->pengguna_id)->latest()->first();
        $this->assertNotNull($verification);
        $this->assertEquals('active', $verification->status);
        $this->assertEquals('reset_password', $verification->type);
        $this->assertNotEquals('123456', $verification->otp); // Pastikan tersimpan dalam bentuk hash
        $this->assertTrue($verification->expires_at->isFuture());

        // Pastikan email dikirimkan
        Mail::assertQueued(ForgotPasswordOtpMail::class, function ($mail) {
            return $mail->hasTo('pengguna.audit@bulelengkab.go.id');
        });
    }

    /** Skenario 2: Pengguna memasukkan email yang tidak sesuai -> OTP tidak dikirim */
    public function test_request_otp_with_mismatched_email_is_rejected(): void
    {
        $token = $this->user->createToken('test_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/change-password/request-otp', [
                'email' => 'email.palsu@bulelengkab.go.id',
            ]);

        $response->assertStatus(422)
            ->assertJson([
                'status' => 'error',
                'error_type' => 'email_mismatch',
            ]);

        Mail::assertNothingOutgoing();
    }

    /** Skenario 3: Pengguna memasukkan email milik akun lain -> OTP tidak dikirim */
    public function test_request_otp_with_another_users_email_is_rejected(): void
    {
        $otherUser = Pengguna::updateOrCreate(
            ['nip' => '199302022016021002'],
            [
                'nama_lengkap' => 'Korban Akun Lain',
                'email' => 'korban.lain@bulelengkab.go.id',
                'kata_sandi_hash' => Hash::make('PasswordLain123!'),
                'peran' => 'peserta',
                'status' => 'aktif',
            ]
        );

        $token = $this->user->createToken('test_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/change-password/request-otp', [
                'email' => $otherUser->email,
            ]);

        $response->assertStatus(422)
            ->assertJson([
                'status' => 'error',
                'error_type' => 'email_mismatch',
            ]);

        Mail::assertNothingOutgoing();
    }

    /** Skenario 4 & 5: Pembatasan pengiriman OTP & cooldown 60 detik */
    public function test_rate_limiting_cooldown_and_max_requests(): void
    {
        $token = $this->user->createToken('test_token')->plainTextToken;

        // Permintaan ke-1: Berhasil
        $res1 = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/change-password/request-otp', [
                'email' => 'pengguna.audit@bulelengkab.go.id',
            ]);
        $res1->assertStatus(200);

        // Permintaan ke-2 langsung tanpa jeda 60 detik: Ditolak cooldown (429)
        $res2 = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/change-password/request-otp', [
                'email' => 'pengguna.audit@bulelengkab.go.id',
            ]);
        $res2->assertStatus(429)
            ->assertJson([
                'status' => 'error',
                'error_type' => 'rate_limit_cooldown',
            ]);

        // Simulasikan cooldown selesai tetapi batas 3 kali tercapai
        RateLimiter::clear('change_pwd_cooldown:' . $this->user->pengguna_id);
        RateLimiter::hit('change_pwd_req_account:' . $this->user->pengguna_id, 900);
        RateLimiter::hit('change_pwd_req_account:' . $this->user->pengguna_id, 900);

        // Permintaan ke-4 dalam 15 menit: Ditolak rate limit 3x (429)
        $res3 = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/change-password/request-otp', [
                'email' => 'pengguna.audit@bulelengkab.go.id',
            ]);
        $res3->assertStatus(429)
            ->assertJson([
                'status' => 'error',
                'error_type' => 'rate_limit_exceeded',
            ]);
    }

    /** Skenario 6 & 13: Memasukkan OTP yang benar & menyelesaikan proses ganti password */
    public function test_verify_with_correct_otp_and_valid_passwords_succeeds(): void
    {
        $otp = '654321';
        $verification = Verification::create([
            'user_id' => $this->user->pengguna_id,
            'unique_id' => '00000000-0000-0000-0000-000000000001',
            'otp' => Hash::make($otp),
            'type' => 'reset_password',
            'status' => 'active',
            'attempts' => 0,
            'expires_at' => now()->addMinutes(5),
        ]);

        $token = $this->user->createToken('test_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/change-password/verify', [
                'otp' => $otp,
                'unique_id' => $verification->unique_id,
                'password_sebelumnya' => $this->plainPassword,
                'password_baru' => 'PasswordBaru999!',
                'password_baru_confirmation' => 'PasswordBaru999!',
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
            ]);

        // Skenario 9: Jaminan single-use OTP (status berubah menjadi 'used')
        $verification->refresh();
        $this->assertEquals('used', $verification->status);

        // Verifikasi kata sandi baru tersimpan dengan hashing aman
        $this->user->refresh();
        $this->assertTrue(Hash::check('PasswordBaru999!', $this->user->kata_sandi_hash));
    }

    /** Skenario 7: Memasukkan OTP yang salah -> Verifikasi ditolak */
    public function test_verify_with_wrong_otp_is_rejected_and_increments_attempts(): void
    {
        $verification = Verification::create([
            'user_id' => $this->user->pengguna_id,
            'unique_id' => '00000000-0000-0000-0000-000000000002',
            'otp' => Hash::make('123456'),
            'type' => 'reset_password',
            'status' => 'active',
            'attempts' => 0,
            'expires_at' => now()->addMinutes(5),
        ]);

        $token = $this->user->createToken('test_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/change-password/verify', [
                'otp' => '999999',
                'unique_id' => $verification->unique_id,
                'password_sebelumnya' => $this->plainPassword,
                'password_baru' => 'PasswordBaru999!',
                'password_baru_confirmation' => 'PasswordBaru999!',
            ]);

        $response->assertStatus(422)
            ->assertJson([
                'status' => 'error',
                'error_type' => 'otp_incorrect',
                'remaining_attempts' => 4,
            ]);

        $verification->refresh();
        $this->assertEquals(1, $verification->attempts);
    }

    /** Skenario 8: Memasukkan OTP setelah 5 menit (kedaluwarsa) -> Ditolak */
    public function test_verify_with_expired_otp_is_rejected(): void
    {
        $verification = Verification::create([
            'user_id' => $this->user->pengguna_id,
            'unique_id' => '00000000-0000-0000-0000-000000000003',
            'otp' => Hash::make('123456'),
            'type' => 'reset_password',
            'status' => 'active',
            'attempts' => 0,
            'expires_at' => now()->subMinute(), // Sudah lewat 1 menit lalu
        ]);

        $token = $this->user->createToken('test_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/change-password/verify', [
                'otp' => '123456',
                'unique_id' => $verification->unique_id,
                'password_sebelumnya' => $this->plainPassword,
                'password_baru' => 'PasswordBaru999!',
                'password_baru_confirmation' => 'PasswordBaru999!',
            ]);

        $response->assertStatus(422)
            ->assertJson([
                'status' => 'error',
                'error_type' => 'otp_expired',
            ]);

        $verification->refresh();
        $this->assertEquals('invalid', $verification->status);
    }

    /** Skenario 9: Pengguna menggunakan OTP yang sudah berhasil diverifikasi (single-use) -> Ditolak */
    public function test_used_otp_cannot_be_reused(): void
    {
        $verification = Verification::create([
            'user_id' => $this->user->pengguna_id,
            'unique_id' => '00000000-0000-0000-0000-000000000004',
            'otp' => Hash::make('123456'),
            'type' => 'reset_password',
            'status' => 'used',
            'attempts' => 1,
            'expires_at' => now()->addMinutes(5),
        ]);

        $token = $this->user->createToken('test_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/change-password/verify', [
                'otp' => '123456',
                'unique_id' => $verification->unique_id,
                'password_sebelumnya' => $this->plainPassword,
                'password_baru' => 'PasswordBaru999!',
                'password_baru_confirmation' => 'PasswordBaru999!',
            ]);

        $response->assertStatus(422)
            ->assertJson([
                'status' => 'error',
                'error_type' => 'otp_invalid',
            ]);
    }

    /** Skenario 10: Pengguna salah memasukkan OTP lebih dari 5 kali -> Dinonaktifkan */
    public function test_otp_is_invalidated_after_5_failed_attempts(): void
    {
        $verification = Verification::create([
            'user_id' => $this->user->pengguna_id,
            'unique_id' => '00000000-0000-0000-0000-000000000005',
            'otp' => Hash::make('123456'),
            'type' => 'reset_password',
            'status' => 'active',
            'attempts' => 4, // Percobaan ke-5 akan memblokir
            'expires_at' => now()->addMinutes(5),
        ]);

        $token = $this->user->createToken('test_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/change-password/verify', [
                'otp' => '000000',
                'unique_id' => $verification->unique_id,
                'password_sebelumnya' => $this->plainPassword,
                'password_baru' => 'PasswordBaru999!',
                'password_baru_confirmation' => 'PasswordBaru999!',
            ]);

        $response->assertStatus(422)
            ->assertJson([
                'status' => 'error',
                'error_type' => 'attempts_exceeded',
            ]);

        $verification->refresh();
        $this->assertEquals('invalid', $verification->status);
    }

    /** Skenario 11: Pengguna mencoba mengubah password tanpa verifikasi OTP */
    public function test_cannot_change_password_without_otp_request(): void
    {
        $token = $this->user->createToken('test_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/change-password/verify', [
                'otp' => '123456',
                'password_sebelumnya' => $this->plainPassword,
                'password_baru' => 'PasswordBaru999!',
                'password_baru_confirmation' => 'PasswordBaru999!',
            ]);

        $response->assertStatus(422)
            ->assertJson([
                'status' => 'error',
                'error_type' => 'otp_invalid',
            ]);
    }

    /** Skenario 12: Pengguna memasukkan password dan konfirmasi berbeda -> Ditolak */
    public function test_verify_fails_when_confirmation_does_not_match(): void
    {
        $token = $this->user->createToken('test_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/change-password/verify', [
                'otp' => '123456',
                'password_sebelumnya' => $this->plainPassword,
                'password_baru' => 'PasswordBaru999!',
                'password_baru_confirmation' => 'PasswordBerbeda999!',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['password_baru']);
    }

    /** Skenario Verifikasi Terpisah via /change-password/verify-otp */
    public function test_standalone_verify_otp_endpoint_succeeds_and_marks_status_valid(): void
    {
        $otp = '789012';
        $verification = Verification::create([
            'user_id' => $this->user->pengguna_id,
            'unique_id' => '00000000-0000-0000-0000-000000000006',
            'otp' => Hash::make($otp),
            'type' => 'reset_password',
            'status' => 'active',
            'attempts' => 0,
            'expires_at' => now()->addMinutes(5),
        ]);

        $token = $this->user->createToken('test_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/change-password/verify-otp', [
                'otp' => $otp,
                'unique_id' => $verification->unique_id,
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
            ]);

        $verification->refresh();
        $this->assertEquals('valid', $verification->status);
    }
}
