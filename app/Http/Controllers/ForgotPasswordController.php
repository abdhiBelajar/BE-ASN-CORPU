<?php

namespace App\Http\Controllers;

use App\Mail\ForgotPasswordOtpMail;
use App\Models\Pengguna;
use App\Models\Verification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class ForgotPasswordController extends Controller
{
    /**
     * Dapatkan ID sesi perangkat unik dan cookie pendukung
     */
    protected function getDeviceSessionId(Request $request): array
    {
        $rawDeviceId = $request->cookie('device_session_id')
            ?: $request->header('X-Device-Session')
            ?: ($request->hasSession() ? $request->session()->getId() : '');
        $cleanDeviceId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $rawDeviceId);
        if (strlen($cleanDeviceId) < 12) {
            $cleanDeviceId = 'dev_' . \Illuminate\Support\Str::random(32);
        }
        $deviceCookie = cookie('device_session_id', $cleanDeviceId, 60 * 24 * 365, '/', null, false, false, false, 'Lax');

        return [$cleanDeviceId, $deviceCookie];
    }

    /**
     * Halaman Forgot Password
     */
    public function index()
    {
        return view('auth.forgot-password');
    }

    /**
     * Generate dan kirim OTP.
     */
    public function sendOtp(Request $request)
    {
        $request->validate([
            'email' => [
                'required',
                'email',
            ],
            'nip' => [
                'nullable',
                'string',
            ],
        ]);

        $email = strtolower(trim($request->email));
        $nip = $request->filled('nip') ? trim($request->nip) : null;
        [$cleanDeviceId, $deviceCookie] = $this->getDeviceSessionId($request);

        $user = null;
        if ($nip) {
            $user = Pengguna::where('nip', $nip)->first();
            if (!$user) {
                $pegawai = \App\Models\PegawaiSimpeg::where('nip', $nip)->first();
                if ($pegawai) {
                    app(\App\Services\PenggunaProvisioningService::class)->provision($pegawai);
                    $user = Pengguna::where('nip', $nip)->first();
                }
            }
        } else {
            $user = Pengguna::whereRaw('LOWER(email) = ?', [$email])->first();
        }

        if (!$user) {
            $errMsg = 'NIP tidak terdaftar dalam pangkalan data pengguna. Silakan periksa kembali NIP Anda.';
            if ($request->wantsJson()) {
                return response()->json(['message' => $errMsg], 404)->withCookie($deviceCookie);
            }
            return back()->with('error', $errMsg)->withCookie($deviceCookie);
        }

        if (strtolower((string) $user->nip) === 'root' || $user->peran === 'root') {
            $errMsg = 'Akun Admin Sistem (Root) dilindungi dan tidak dapat di-reset melalui fitur publik.';
            if ($request->wantsJson()) {
                return response()->json(['status' => 'error', 'message' => $errMsg], 403)->withCookie($deviceCookie);
            }
            return back()->with('error', $errMsg)->withCookie($deviceCookie);
        }

        // 1. Cek status blokir sesi / cookie terlebih dahulu
        $blockedSessionKey = 'forgot_password_session_blocked:' . $cleanDeviceId;
        if (\Illuminate\Support\Facades\Cache::get($blockedSessionKey)) {
            $errMsg = 'Akses lupa kata sandi pada sesi/perangkat ini telah dinonaktifkan karena telah mencapai batas 4 kali salah verifikasi. Silakan hubungi Administrator BKPSDM (untuk pergantian email dan pengaktifan kembali).';
            if ($request->wantsJson()) {
                return response()->json([
                    'status' => 'error',
                    'error_type' => 'account_inactive',
                    'message' => $errMsg,
                    'locked' => true,
                    'is_blocked' => true,
                ], 403)->withCookie($deviceCookie);
            }
            return back()->with('error', $errMsg)->withCookie($deviceCookie);
        }

        if ($user->status !== 'aktif') {
            $errMsg = 'Akun dengan NIP ini sedang dinonaktifkan oleh Administrator BKPSDM. Hubungi administrator BKPSDM.';
            if ($request->wantsJson()) {
                return response()->json(['message' => $errMsg], 403)->withCookie($deviceCookie);
            }
            return back()->with('error', $errMsg)->withCookie($deviceCookie);
        }

        $nipKey = strtolower($user->nip);
        // Batas percobaan dan cooldown dihitung berbasis Sesi / Cookie (bukan by NIP)
        $attemptsKey = 'forgot_password_session_attempts:' . $cleanDeviceId;
        $cooldownKey = 'forgot_password_session_cooldown:' . $cleanDeviceId;

        if (RateLimiter::tooManyAttempts($cooldownKey, 1)) {
            $seconds = RateLimiter::availableIn($cooldownKey);
            $minutes = ceil($seconds / 60);
            $errMsg = "Terlalu banyak percobaan verifikasi yang salah (3 kali). Akses pada sesi ini dibatasi selama 15 menit demi keamanan. Silakan tunggu {$minutes} menit ({$seconds} detik) sebelum mencoba kembali.";
            if ($request->wantsJson()) {
                return response()->json([
                    'status' => 'error',
                    'error_type' => 'locked',
                    'message' => $errMsg,
                    'retry_after' => $seconds,
                    'remaining_attempts' => 0,
                    'locked' => true,
                ], 429)->header('Retry-After', $seconds)->withCookie($deviceCookie);
            }
            return back()->with('error', $errMsg)->withCookie($deviceCookie);
        }

        $registeredEmail = strtolower(trim($user->email ?? ''));

        // Proteksi Keamanan Kritis: Jika akun belum memiliki email terdaftar
        if (empty($registeredEmail)) {
            $errMsg = 'Akun dengan NIP ini belum memiliki alamat email resmi terdaftar di data kepegawaian. Silakan hubungi Administrator BKPSDM untuk mendaftarkan email Anda terlebih dahulu.';
            if ($request->wantsJson()) {
                return response()->json([
                    'status' => 'error',
                    'error_type' => 'no_registered_email',
                    'message' => $errMsg,
                ], 422)->withCookie($deviceCookie);
            }
            return back()->with('error', $errMsg)->withCookie($deviceCookie);
        }

        // Verifikasi Kecocokan Email Terdaftar
        if (!hash_equals($registeredEmail, $email)) {
            $attempts = (int) \Illuminate\Support\Facades\Cache::get($attemptsKey, 0) + 1;
            \Illuminate\Support\Facades\Cache::put($attemptsKey, $attempts, 86400);

            if ($attempts < 3) {
                $remaining = 3 - $attempts;
                $errMsg = "Alamat email tidak sesuai dengan email yang terdaftar pada akun NIP ini. Sisa percobaan: {$remaining} kali sebelum sesi ini terkunci sementara.";
                if ($request->wantsJson()) {
                    return response()->json([
                        'status' => 'error',
                        'error_type' => 'email_mismatch',
                        'message' => $errMsg,
                        'remaining_attempts' => $remaining,
                    ], 422)->withCookie($deviceCookie);
                }
                return back()->with('error', $errMsg)->withCookie($deviceCookie);
            }

            if ($attempts === 3) {
                RateLimiter::hit($cooldownKey, 900);
                $seconds = 900;
                $errMsg = "Alamat email salah. Anda telah 3 kali salah memasukkan alamat email. Akses pada sesi ini dibatasi selama 15 menit demi keamanan akun. Silakan coba kembali setelah 15 menit.";
                if ($request->wantsJson()) {
                    return response()->json([
                        'status' => 'error',
                        'error_type' => 'locked',
                        'message' => $errMsg,
                        'retry_after' => $seconds,
                        'remaining_attempts' => 0,
                        'locked' => true,
                    ], 429)->header('Retry-After', $seconds)->withCookie($deviceCookie);
                }
                return back()->with('error', $errMsg)->withCookie($deviceCookie);
            }

            // Attempts >= 4: AKUN OTOMATIS NON-AKTIF DI DATABASE & BLOKIR SESI!
            $user->status = 'nonaktif';
            $user->save();
            $user->tokens()->delete();

            \App\Models\Verification::where('user_id', $user->pengguna_id)
                ->where('type', 'reset_password')
                ->update(['status' => 'invalid']);

            RateLimiter::clear($cooldownKey);
            \Illuminate\Support\Facades\Cache::put($blockedSessionKey, true, 86400 * 30);
            RateLimiter::hit('login_blocked_device:' . $cleanDeviceId, 86400 * 30);

            $blockedSessions = \Illuminate\Support\Facades\Cache::get('nip_blocked_sessions:' . $nipKey, []);
            if (!in_array($cleanDeviceId, $blockedSessions, true)) {
                $blockedSessions[] = $cleanDeviceId;
                \Illuminate\Support\Facades\Cache::put('nip_blocked_sessions:' . $nipKey, $blockedSessions, 86400 * 30);
            }

            $errMsg = 'Akun Anda telah dinonaktifkan secara otomatis karena mencapai batas maksimal 4 kali salah verifikasi lupa kata sandi. Silakan hubungi Administrator BKPSDM (untuk pergantian email dan pengaktifan kembali akun).';
            if ($request->wantsJson()) {
                return response()->json([
                    'status' => 'error',
                    'error_type' => 'account_inactive',
                    'message' => $errMsg,
                    'locked' => true,
                    'is_blocked' => true,
                ], 403)->withCookie($deviceCookie);
            }
            return back()->with('error', $errMsg)->withCookie($deviceCookie);
        }

        // Email cocok! Bersihkan status percobaan pada sesi ini
        \Illuminate\Support\Facades\Cache::forget($attemptsKey);
        RateLimiter::clear($cooldownKey);

        if ($identifier) {
            RateLimiter::clear($verifyLockKey);
        }

        /*
         * Nonaktifkan verification reset_password
         * sebelumnya yang masih active/valid.
         */
        Verification::where('user_id', $user->pengguna_id)
            ->where('type', 'reset_password')
            ->whereIn('status', ['active', 'valid'])
            ->update([
                'status' => 'invalid',
            ]);

        /*
         * Buat verification baru yang langsung berstatus 'valid' (tanpa perlu kirim OTP).
         */
        $verification = Verification::create([
            'user_id'   => $user->pengguna_id,
            'unique_id' => (string) Str::uuid(),
            'otp'       => Hash::make(Str::random(32)),
            'type'      => 'reset_password',
            'send_via'  => 'email',
            'resent'    => 0,
            'attempts'  => 0,
            'status'    => 'valid',
            'expires_at' => now()->addMinutes(10),
        ]);

        if ($request->wantsJson()) {
            return response()->json([
                'status' => 'success',
                'message' => 'Alamat email terdaftar berhasil diverifikasi. Silakan buat kata sandi baru Anda.',
                'unique_id' => $verification->unique_id,
            ]);
        }

        return redirect()->route(
            'forgot-password.reset',
            $verification->unique_id
        )->with(
            'success',
            'Alamat email terdaftar berhasil diverifikasi. Silakan buat kata sandi baru Anda.'
        );
    }

    /**
     * Halaman input OTP.
     */
    public function showVerify(string $uniqueId)
    {
        $verification = Verification::where('unique_id', $uniqueId)
            ->where('type', 'reset_password')
            ->where('status', 'active')
            ->first();

        if (!$verification) {
            abort(404);
        }

        /*
         * Jika OTP sudah expired, verification dibuat invalid.
         */
        if (
            $verification->expires_at &&
            now()->greaterThan($verification->expires_at)
        ) {
            $verification->update([
                'status' => 'invalid',
            ]);

            return redirect()
                ->route('forgot-password')
                ->with(
                    'error',
                    'OTP sudah kedaluwarsa. Silakan meminta OTP baru.'
                );
        }

        return view(
            'auth.verify-forgot-password',
            compact('verification')
        );
    }

    /**
     * Validasi OTP.
     */
    public function verifyOtp(Request $request, ?string $uniqueId = null)
    {
        $targetUniqueId = $uniqueId ?: $request->input('unique_id');

        $request->validate([
            'otp' => [
                'required',
                'digits:6',
            ],
        ]);

        $verification = Verification::with('user')
            ->where('unique_id', $targetUniqueId)
            ->where('type', 'reset_password')
            ->first();

        $userNip = $verification?->user?->nip ?? ($request->filled('nip') ? trim($request->nip) : null);
        $identifier = $userNip ?: $request->ip();
        $verifyLockKey = 'otp_verify_lockout:' . strtolower($identifier);

        if (RateLimiter::tooManyAttempts($verifyLockKey, 3)) {
            $seconds = RateLimiter::availableIn($verifyLockKey);
            $minutes = ceil($seconds / 60);
            $errMsg = "Terlalu banyak percobaan OTP yang salah (3 kali). Akses dibatasi selama 30 menit demi keamanan. Silakan tunggu {$minutes} menit ({$seconds} detik) sebelum mencoba kembali.";
            if ($request->wantsJson()) {
                return response()->json([
                    'message' => $errMsg,
                    'retry_after' => $seconds,
                    'remaining_attempts' => 0,
                    'locked' => true,
                ], 429)->header('Retry-After', $seconds);
            }
            return back()->with('error', $errMsg);
        }

        if (!$verification) {
            if ($request->wantsJson()) {
                return response()->json(['message' => 'Sesi verifikasi tidak valid atau tidak ditemukan.'], 404);
            }
            abort(404);
        }

        if ($verification->status === 'used') {
            $errMsg = 'Sesi verifikasi ini sudah selesai digunakan. Silakan mulai kembali dari awal.';
            if ($request->wantsJson()) {
                return response()->json(['message' => $errMsg], 422);
            }
            return back()->with('error', $errMsg);
        }

        /*
         * Cek expiration.
         */
        if (
            $verification->expires_at &&
            now()->greaterThan($verification->expires_at)
        ) {
            $verification->update([
                'status' => 'invalid',
            ]);

            $errMsg = 'OTP sudah kedaluwarsa. Silakan meminta OTP baru.';
            if ($request->wantsJson()) {
                return response()->json(['message' => $errMsg], 422);
            }
            return back()->with('error', $errMsg);
        }

        /*
         * Batasi jumlah percobaan OTP (maks 3).
         */
        if ($verification->attempts >= 3) {
            $verification->update([
                'status' => 'invalid',
            ]);
            while (RateLimiter::attempts($verifyLockKey) < 3) {
                RateLimiter::hit($verifyLockKey, 1800);
            }
            $seconds = RateLimiter::availableIn($verifyLockKey);
            $minutes = ceil($seconds / 60);
            $errMsg = "Anda telah mencapai batas 3 kali salah memasukkan kode OTP. Akses dibatasi selama 30 menit demi keamanan. Silakan tunggu {$minutes} menit ({$seconds} detik).";
            if ($request->wantsJson()) {
                return response()->json([
                    'message' => $errMsg,
                    'retry_after' => $seconds,
                    'remaining_attempts' => 0,
                    'locked' => true,
                ], 429)->header('Retry-After', $seconds);
            }
            return back()->with('error', $errMsg);
        }

        /*
         * Tambahkan jumlah attempts.
         */
        $verification->increment('attempts');

        /*
         * Validasi OTP via Hash::check.
         */
        if (!Hash::check($request->otp, $verification->otp)) {
            RateLimiter::hit($verifyLockKey, 1800);
            $currentAttempts = $verification->fresh()->attempts;
            $sisa = max(0, 3 - $currentAttempts);

            if ($sisa === 0 || RateLimiter::tooManyAttempts($verifyLockKey, 3)) {
                $verification->update(['status' => 'invalid']);
                while (RateLimiter::attempts($verifyLockKey) < 3) {
                    RateLimiter::hit($verifyLockKey, 1800);
                }
                $seconds = RateLimiter::availableIn($verifyLockKey);
                $minutes = ceil($seconds / 60);
                $errMsg = "Kode OTP salah. Anda telah 3 kali salah memasukkan kode OTP. Akses dibatasi selama 30 menit demi keamanan. Silakan coba kembali setelah 30 menit.";
                if ($request->wantsJson()) {
                    return response()->json([
                        'message' => $errMsg,
                        'retry_after' => $seconds,
                        'remaining_attempts' => 0,
                        'locked' => true,
                    ], 429)->header('Retry-After', $seconds);
                }
                return back()->with('error', $errMsg);
            }

            $errMsg = "Kode OTP tidak valid. Sisa percobaan: {$sisa} kali.";
            if ($request->wantsJson()) {
                return response()->json([
                    'message' => $errMsg,
                    'remaining_attempts' => $sisa,
                ], 422);
            }
            return back()->with('error', $errMsg);
        }

        /*
         * OTP benar -> status = valid.
         */
        $verification->update([
            'status' => 'valid',
        ]);
        RateLimiter::clear($verifyLockKey);

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Kode OTP berhasil diverifikasi.',
                'unique_id' => $verification->unique_id,
            ]);
        }

        return redirect()->route(
            'forgot-password.reset',
            $verification->unique_id
        );
    }

    /**
     * Halaman reset password.
     */
    public function showResetPassword(string $uniqueId)
    {
        $verification = Verification::where('unique_id', $uniqueId)
            ->where('type', 'reset_password')
            ->where('status', 'valid')
            ->first();

        if (!$verification) {
            abort(403);
        }

        return view(
            'auth.reset-password',
            compact('verification')
        );
    }

    /**
     * Update password baru.
     */
    public function resetPassword(Request $request, ?string $uniqueId = null)
    {
        $targetUniqueId = $uniqueId ?: $request->input('unique_id');

        $verification = Verification::where('unique_id', $targetUniqueId)
            ->where('type', 'reset_password')
            ->where('status', 'valid')
            ->first();

        if (!$verification) {
            if ($request->wantsJson()) {
                return response()->json(['message' => 'Sesi reset kata sandi tidak valid atau telah kedaluwarsa.'], 403);
            }
            abort(403);
        }

        $user = Pengguna::find($verification->user_id);
        if (!$user) {
            if ($request->wantsJson()) {
                return response()->json(['message' => 'Pengguna tidak ditemukan.'], 404);
            }
            abort(404);
        }

        if (strtolower((string) $user->nip) === 'root' || $user->peran === 'root') {
            if ($request->wantsJson()) {
                return response()->json(['message' => 'Akun Admin Sistem (Root) dilindungi dan tidak dapat di-reset melalui fitur publik.'], 403);
            }
            abort(403);
        }

        $passwordRule = Pengguna::aturanKataSandi($user->nip);

        $request->validate([
            'password' => $passwordRule,
        ]);

        /*
         * Update password pengguna & tandai aktivasi.
         */
        $user->setKataSandiPengguna($request->password)->save();

        /*
         * Verification hanya boleh digunakan sekali (status = used).
         */
        $verification->update([
            'status' => 'used',
        ]);

        // Revoke token lama & reset lockout login
        $user->tokens()->delete();
        RateLimiter::clear('login_failed:' . strtolower($user->nip) . '|' . $request->ip());
        RateLimiter::clear('otp_verify_lockout:' . strtolower($user->nip));
        RateLimiter::clear('otp_resend_lockout:' . strtolower($user->nip));

        [$cleanDeviceId, $deviceCookie] = $this->getDeviceSessionId($request);
        \Illuminate\Support\Facades\Cache::forget('forgot_password_session_attempts:' . $cleanDeviceId);
        RateLimiter::clear('forgot_password_session_cooldown:' . $cleanDeviceId);
        \Illuminate\Support\Facades\Cache::forget('forgot_password_session_blocked:' . $cleanDeviceId);
        RateLimiter::clear('login_blocked_device:' . $cleanDeviceId);

        $successMsg = 'Password berhasil diubah. Silakan login kembali.';

        if ($request->wantsJson()) {
            return response()->json(['message' => $successMsg])->withCookie($deviceCookie);
        }

        return redirect()
            ->route('login')
            ->with('success', $successMsg)
            ->withCookie($deviceCookie);
    }

    /**
     * Resend OTP.
     */
    public function resendOtp(Request $request, ?string $uniqueId = null)
    {
        $targetUniqueId = $uniqueId ?: $request->input('unique_id');
        $nip = $request->input('nip');

        $verification = null;
        if ($targetUniqueId) {
            $verification = Verification::with('user')->where('unique_id', $targetUniqueId)
                ->where('type', 'reset_password')
                ->first();
        }

        if (!$verification && $nip) {
            $pengguna = Pengguna::where('nip', trim($nip))->first();
            if ($pengguna) {
                $verification = Verification::with('user')->where('user_id', $pengguna->pengguna_id)
                    ->where('type', 'reset_password')
                    ->latest()
                    ->first();
            }
        }

        $userNip = $verification?->user?->nip ?? ($nip ? trim($nip) : null);
        $identifier = $userNip ?: $request->ip();
        $verifyLockKey = 'otp_verify_lockout:' . strtolower($identifier);
        $resendLockKey = 'otp_resend_lockout:' . strtolower($identifier);

        if (RateLimiter::tooManyAttempts($verifyLockKey, 3)) {
            $seconds = RateLimiter::availableIn($verifyLockKey);
            $minutes = ceil($seconds / 60);
            $errMsg = "Akses sedang dibatasi selama 30 menit karena 3 kali salah memasukkan kode OTP. Silakan tunggu {$minutes} menit ({$seconds} detik).";
            if ($request->wantsJson()) {
                return response()->json([
                    'message' => $errMsg,
                    'retry_after' => $seconds,
                    'locked' => true,
                ], 429)->header('Retry-After', $seconds);
            }
            return back()->with('error', $errMsg);
        }

        if (RateLimiter::tooManyAttempts($resendLockKey, 3)) {
            $seconds = RateLimiter::availableIn($resendLockKey);
            $minutes = ceil($seconds / 60);
            $errMsg = "Batas pengiriman ulang kode OTP telah tercapai (maksimal 3 kali). Akses dibatasi selama 30 menit. Silakan tunggu {$minutes} menit ({$seconds} detik) sebelum mencoba kembali.";
            if ($request->wantsJson()) {
                return response()->json([
                    'message' => $errMsg,
                    'retry_after' => $seconds,
                    'locked' => true,
                ], 429)->header('Retry-After', $seconds);
            }
            return back()->with('error', $errMsg);
        }

        if (!$verification) {
            if ($request->wantsJson()) {
                return response()->json(['message' => 'Sesi verifikasi tidak ditemukan.'], 404);
            }
            return redirect()->route('forgot-password')->with('error', 'Sesi verifikasi tidak ditemukan.');
        }

        if ($verification->status === 'used') {
            $errMsg = 'Sesi verifikasi ini sudah selesai digunakan.';
            if ($request->wantsJson()) {
                return response()->json(['message' => $errMsg], 422);
            }
            return back()->with('error', $errMsg);
        }

        /*
         * Maksimal 3 kali resend.
         */
        if ($verification->resent >= 3) {
            while (RateLimiter::attempts($resendLockKey) < 3) {
                RateLimiter::hit($resendLockKey, 1800);
            }
            $seconds = RateLimiter::availableIn($resendLockKey);
            $minutes = ceil($seconds / 60);
            $errMsg = "Batas pengiriman ulang kode OTP telah tercapai (maksimal 3 kali). Akses dibatasi selama 30 menit demi keamanan. Silakan tunggu {$minutes} menit ({$seconds} detik).";
            if ($request->wantsJson()) {
                return response()->json([
                    'message'    => $errMsg,
                    'retry_after' => $seconds,
                    'resent'     => 3,
                    'max_resend' => 3,
                    'locked'     => true,
                ], 429)->header('Retry-After', $seconds);
            }
            return back()->with('error', $errMsg);
        }

        $user = Pengguna::find($verification->user_id);
        if (!$user || empty($user->email)) {
            if ($request->wantsJson()) {
                return response()->json(['message' => 'Akun pengguna atau alamat email tidak valid.'], 404);
            }
            abort(404);
        }

        $otp = (string) random_int(100000, 999999);
        $newResent = $verification->resent + 1;

        RateLimiter::hit($resendLockKey, 1800);
        if ($newResent >= 3) {
            while (RateLimiter::attempts($resendLockKey) < 3) {
                RateLimiter::hit($resendLockKey, 1800);
            }
        }

        $verification->update([
            'otp'        => Hash::make($otp),
            'resent'     => $newResent,
            'attempts'   => 0,
            'expires_at' => now()->addMinutes(5),
            'status'     => 'active',
        ]);

        RateLimiter::clear($verifyLockKey);

        Mail::to($user->email)
            ->queue(new ForgotPasswordOtpMail($otp));

        $msg = "Kode OTP baru telah dikirim ke email Anda. (Pengiriman ke-{$newResent} dari 3)";
        if ($request->wantsJson()) {
            return response()->json([
                'message'    => $msg,
                'unique_id'  => $verification->unique_id,
                'resent'     => $newResent,
                'max_resend' => 3,
            ]);
        }

        return back()->with('success', $msg);
    }
}
