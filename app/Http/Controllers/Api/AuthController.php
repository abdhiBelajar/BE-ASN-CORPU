<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Pengguna;
use App\Services\SimpegApiService;
use App\Services\OtpService;
use App\Models\Verification;
use App\Mail\ForgotPasswordOtpMail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Services\LogAktivitasService;

class AuthController extends Controller
{
    protected $simpegApi;
    protected $otp;

    public function __construct(SimpegApiService $simpegApi, OtpService $otp)
    {
        $this->simpegApi = $simpegApi;
        $this->otp = $otp;
    }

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
     * Autentikasi Pengguna (Login)
     * Menggunakan NIP (atau Email) dan Password kustom yang telah dibuat.
     * Dibatasi 3 kali kesempatan gagal; jika 3 kali salah, dikunci selama 3 menit.
     */
    public function login(Request $request)
    {
        $request->validate([
            'nip' => 'required|string',
            'password' => 'required|string',
            'recaptcha_token' => app()->environment('testing') ? 'nullable' : ['required', new \App\Rules\Recaptcha()],
        ], [
            'recaptcha_token.required' => 'Silakan centang verifikasi "Saya bukan robot" terlebih dahulu.',
        ]);

        $identifier = trim($request->nip);
        [$cleanDeviceId, $deviceCookie] = $this->getDeviceSessionId($request);

        $deviceKey = 'login_failed_device:' . $cleanDeviceId;
        $accountKey = 'login_failed_account:' . strtolower($identifier);
        $ipKey = 'login_failed_ip:' . $request->ip();
        $maxAttempts = 3;
        $maxDeviceAttempts = 5;
        $maxIpAttempts = 10;
        $lockoutSeconds = 180; // 3 menit waktu tunggu setelah 3 kali gagal

        // Cek jika akun target (3x gagal), perangkat (5x gagal), atau IP (10x gagal) sedang dalam masa lockout
        $isAccountLocked = RateLimiter::tooManyAttempts($accountKey, $maxAttempts);
        $isDeviceLocked = RateLimiter::tooManyAttempts($deviceKey, $maxDeviceAttempts);
        $isIpLocked = RateLimiter::tooManyAttempts($ipKey, $maxIpAttempts);

        if ($isAccountLocked || $isDeviceLocked || $isIpLocked) {
            $lockKey = $isAccountLocked ? $accountKey : ($isDeviceLocked ? $deviceKey : $ipKey);
            $seconds = RateLimiter::availableIn($lockKey);
            $minutes = ceil($seconds / 60);
            $reason = $isAccountLocked 
                ? "Akses untuk akun {$identifier} dikunci sementara akibat 3 kali percobaan gagal."
                : ($isDeviceLocked 
                    ? "Terlalu banyak percobaan login yang gagal pada perangkat ini."
                    : "Terlalu banyak percobaan login gagal dari alamat IP ini.");

            return response()->json([
                'message' => "{$reason} Akses login dikunci sementara demi keamanan. Silakan tunggu {$minutes} menit ({$seconds} detik) sebelum mencoba kembali.",
                'retry_after' => $seconds,
                'remaining_attempts' => 0,
                'locked' => true,
            ], 429)->header('Retry-After', $seconds)->withCookie($deviceCookie);
        }

        $pengguna = Pengguna::where('nip', $identifier)
            ->orWhere('email', $identifier)
            ->first();

        // Cek status akun: jika dinonaktifkan oleh admin, langsung tolak login dengan pemberitahuan jelas
        if ($pengguna && $pengguna->status !== 'aktif') {
            LogAktivitasService::log([
                'user'        => $pengguna,
                'module'      => 'AUTENTIKASI',
                'action'      => 'LOGIN_GAGAL',
                'status'      => 'gagal',
                'severity'    => 'danger',
                'nip'         => $pengguna->nip,
                'description' => "Percobaan login ditolak: Akun {$pengguna->nama_lengkap} (NIP: {$pengguna->nip}) dinonaktifkan oleh Administrator BKPSDM",
            ]);

            return response()->json([
                'status' => 'error',
                'error_type' => 'account_inactive',
                'message' => 'Akun Anda sedang dinonaktifkan oleh Administrator BKPSDM. Anda tidak dapat masuk ke sistem. Silakan hubungi BKPSDM Kabupaten Buleleng.',
            ], 403);
        }

        // Hash::check selalu dijalankan agar waktu respons tidak membedakan NIP ada/tidak ada.
        $dummy = Cache::rememberForever('auth:dummy_hash', fn () => Hash::make(Str::random(16)));
        $cocok = Hash::check($request->password, $pengguna?->kata_sandi_hash ?? $dummy);

        if (!$pengguna || !$cocok || !$pengguna->sudah_aktivasi) {
            RateLimiter::hit($deviceKey, $lockoutSeconds);
            RateLimiter::hit($accountKey, $lockoutSeconds);
            RateLimiter::hit($ipKey, $lockoutSeconds);

            $attempts = RateLimiter::attempts($accountKey);
            $remaining = max(0, $maxAttempts - $attempts);

            LogAktivitasService::log([
                'module'      => 'AUTENTIKASI',
                'action'      => 'LOGIN_GAGAL',
                'status'      => 'gagal',
                'severity'    => 'warning',
                'nip'         => $identifier,
                'description' => "Percobaan login gagal untuk {$identifier} (Kredensial tidak cocok atau akun belum aktivasi)",
            ]);

            if ($remaining === 0) {
                $seconds = max(RateLimiter::availableIn($deviceKey), RateLimiter::availableIn($accountKey));
                $minutes = ceil($seconds / 60);
                return response()->json([
                    'message' => "Kata sandi atau NIP salah. Anda telah mencapai batas maksimal {$maxAttempts} kali percobaan. Akses login dikunci sementara, silakan tunggu {$minutes} menit ({$seconds} detik) sebelum mencoba kembali.",
                    'retry_after' => $seconds,
                    'remaining_attempts' => 0,
                    'locked' => true,
                ], 429)->header('Retry-After', $seconds)->withCookie($deviceCookie);
            }

            return response()->json([
                'message' => "NIP atau kata sandi salah. Sisa kesempatan mencoba: {$remaining} kali lagi. Jika ini pertama kali Anda masuk atau Anda lupa kata sandi, gunakan \"Lupa Kata Sandi\".",
                'remaining_attempts' => $remaining,
                'locked' => false,
            ], 401)->withCookie($deviceCookie);
        }

        // Login sukses, bersihkan counter kegagalan pada seluruh dimensi kunci
        RateLimiter::clear($deviceKey);
        RateLimiter::clear($accountKey);
        RateLimiter::clear($ipKey);

        LogAktivitasService::logAuth('LOGIN', $pengguna, "Pengguna {$pengguna->nama_lengkap} (NIP: {$pengguna->nip}) berhasil masuk sistem");

        if ($pengguna->status !== 'aktif') {
            return response()->json(['message' => 'Akun Anda sedang dinonaktifkan. Hubungi administrator BKPSDM.'], 403);
        }

        // Sinkronisasi data dengan SIMPEG agar selalu mutakhir
        $pegawai = $this->simpegApi->getPegawaiByNip($pengguna->nip);
        if ($pegawai) {
            $pengguna->update([
                'nama_lengkap' => $pegawai['nama_lengkap'],
                'jabatan' => $pegawai['jabatan'],
                'rumpun_jabatan' => $pegawai['rumpun_jabatan'],
                'unit_kerja' => $pegawai['unit_kerja'],
            ]);
        }

        // Generate token Sanctum
        $token = $pengguna->createToken('auth_token')->plainTextToken;

        // Ambil daftar peran multi-role yang sah
        $roles = $pengguna->roles_list;
        $activeRole = in_array($pengguna->peran, $roles, true) ? $pengguna->peran : ($roles[0] ?? 'peserta');

        $komunitasId = null;
        if (in_array('admin_komunitas', $roles, true)) {
            $peranRecord = \App\Models\PenggunaPeran::where('pengguna_id', $pengguna->pengguna_id)
                ->where('peran', 'admin_komunitas')
                ->first();
            $komunitasId = $peranRecord?->komunitas_id;
            if (!$komunitasId) {
                $ak = \App\Models\AdminKomunitas::where('pengguna_id', $pengguna->pengguna_id)->first();
                $komunitasId = $ak?->komunitas_id;
            }
        }

        $userData = $pengguna->toArray();
        $userData['roles'] = $roles;
        $userData['active_role'] = $activeRole;
        if ($komunitasId) {
            $userData['komunitas_id'] = $komunitasId;
        }

        return response()->json([
            'message' => 'Login berhasil',
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => $userData
        ])->withCookie($deviceCookie);
    }

    public function me(Request $request)
    {
        $user = $request->user();
        $roles = $user->roles_list;
        $activeRole = $request->header('X-Active-Role') ?: ($user->peran ?: ($roles[0] ?? 'peserta'));
        if (!in_array($activeRole, $roles, true)) {
            $activeRole = $roles[0] ?? 'peserta';
        }

        $userData = $user->toArray();
        $userData['roles'] = $roles;
        $userData['active_role'] = $activeRole;

        return response()->json($userData);
    }

    public function switchRole(Request $request)
    {
        $request->validate([
            'target_role' => 'required|in:root,admin_bkpsdm,admin_komunitas,peserta',
        ]);

        $user = $request->user();
        $targetRole = $request->target_role;

        // Hanya akun root resmi yang diizinkan beralih ke peran root
        if ($targetRole === 'root' && strtolower((string) $user->nip) !== 'root') {
            return response()->json([
                'status'  => 'error',
                'message' => 'Akses ditolak: Peran Admin Sistem (Root) hanya dapat diakses melalui kredensial resmi Admin Sistem.'
            ], 403);
        }

        $allowedRoles = $user->roles_list;

        if (!in_array($targetRole, $allowedRoles, true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Akses ditolak: Anda tidak memiliki wewenang untuk peran ' . $targetRole
            ], 403);
        }

        $komunitasId = null;
        if ($targetRole === 'admin_komunitas') {
            $peranRecord = \App\Models\PenggunaPeran::where('pengguna_id', $user->pengguna_id)
                ->where('peran', 'admin_komunitas')
                ->first();
            $komunitasId = $peranRecord?->komunitas_id;
            if (!$komunitasId) {
                $ak = \App\Models\AdminKomunitas::where('pengguna_id', $user->pengguna_id)->first();
                $komunitasId = $ak?->komunitas_id;
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Berhasil beralih ke peran ' . $targetRole,
            'active_role' => $targetRole,
            'roles' => $allowedRoles,
            'komunitas_id' => $komunitasId,
            'redirect_url' => match ($targetRole) {
                'root' => '/admin-system',
                'admin_bkpsdm' => '/admin',
                'admin_komunitas' => '/admin-komunitas',
                default => '/',
            }
        ]);
    }

    public function logout(Request $request)
    {
        $user = $request->user();
        if ($user) {
            LogAktivitasService::logAuth('LOGOUT', $user, "Pengguna {$user->nama_lengkap} (NIP: {$user->nip}) keluar dari sistem");
        }
        $request->user()?->currentAccessToken()?->delete();

        return response()->json([
            'message' => 'Logout berhasil'
        ]);
    }

    public function changePasswordRequestOtp(Request $request)
    {
        $pengguna = $request->user();

        if (empty($pengguna->email)) {
            return response()->json([
                'message' => 'Akun belum memiliki email resmi terdaftar. Silakan hubungi administrator BKPSDM.'
            ], 400);
        }

        // Batalkan verifikasi active sebelumnya
        Verification::where('user_id', $pengguna->pengguna_id)
            ->where('type', 'reset_password')
            ->where('status', 'active')
            ->update(['status' => 'invalid']);

        $otp = (string) random_int(100000, 999999);
        $verification = Verification::create([
            'user_id'   => $pengguna->pengguna_id,
            'unique_id' => (string) Str::uuid(),
            'otp'       => Hash::make($otp),
            'type'      => 'reset_password',
            'send_via'  => 'email',
            'resent'    => 0,
            'attempts'  => 0,
            'status'    => 'active',
            'expires_at' => now()->addMinutes(5),
        ]);

        try {
            Mail::to($pengguna->email)->queue(new ForgotPasswordOtpMail($otp));
        } catch (\Throwable $e) {
            Log::error('Gagal kirim email OTP ubah password: ' . $e->getMessage());
            return response()->json([
                'message' => 'Gagal mengirim email OTP. Silakan coba beberapa saat lagi.'
            ], 500);
        }

        return response()->json([
            'message' => 'Kode OTP telah dikirim ke email terdaftar Anda.',
            'unique_id' => $verification->unique_id,
        ]);
    }

    public function changePasswordVerify(Request $request)
    {
        $pengguna = $request->user();

        $request->validate([
            'otp' => 'required|digits:6',
            'password_sebelumnya' => 'required|string',
            'password_baru' => Pengguna::aturanKataSandi($pengguna->nip),
        ]);

        // Validasi password lama
        if (!Hash::check($request->password_sebelumnya, $pengguna->kata_sandi_hash)) {
            return response()->json([
                'message' => 'Password sebelumnya tidak sesuai.'
            ], 400);
        }

        $verification = Verification::where('user_id', $pengguna->pengguna_id)
            ->where('type', 'reset_password')
            ->where('status', 'active')
            ->latest()
            ->first();

        if (!$verification) {
            return response()->json([
                'message' => 'Kode OTP tidak valid atau sudah kedaluwarsa.'
            ], 422);
        }

        if ($verification->expires_at && now()->greaterThan($verification->expires_at)) {
            $verification->update(['status' => 'invalid']);
            return response()->json([
                'message' => 'Kode OTP tidak valid atau sudah kedaluwarsa.'
            ], 422);
        }

        if ($verification->attempts >= 5) {
            $verification->update(['status' => 'invalid']);
            return response()->json([
                'message' => 'Kode OTP tidak valid atau sudah kedaluwarsa.'
            ], 422);
        }

        $verification->increment('attempts');

        if (!Hash::check($request->otp, $verification->otp)) {
            return response()->json([
                'message' => 'Kode OTP tidak valid atau sudah kedaluwarsa.'
            ], 422);
        }

        if (Hash::check($request->password_baru, $pengguna->kata_sandi_hash)) {
            return response()->json([
                'message' => 'Password baru tidak boleh sama dengan password sebelumnya.'
            ], 400);
        }

        $verification->update(['status' => 'used']);
        $pengguna->setKataSandiPengguna($request->password_baru)->save();

        // Hapus token lain selain sesi aktif
        $currentTokenId = $pengguna->currentAccessToken()?->id;
        if ($currentTokenId) {
            $pengguna->tokens()->where('id', '!=', $currentTokenId)->delete();
        }

        return response()->json([
            'message' => 'Password berhasil diubah.'
        ]);
    }

    /**
     * Cek keberadaan NIP dan kembalikan email bertopeng (masked) untuk panduan reset kata sandi
     */
    public function checkNip(Request $request)
    {
        $request->validate([
            'nip' => 'required|string',
        ]);

        $nip = trim($request->nip);

        $pengguna = Pengguna::where('nip', $nip)->first();
        if (!$pengguna) {
            $pegawai = \App\Models\PegawaiSimpeg::where('nip', $nip)->first();
            if ($pegawai) {
                app(\App\Services\PenggunaProvisioningService::class)->provision($pegawai);
                $pengguna = Pengguna::where('nip', $nip)->first();
            }
        }

        if (!$pengguna) {
            return response()->json([
                'status' => 'error',
                'error_type' => 'nip_not_found',
                'message' => 'NIP tidak terdaftar dalam pangkalan data pengguna. Silakan periksa kembali NIP Anda.',
            ], 404);
        }

        if (strtolower((string) $pengguna->nip) === 'root' || $pengguna->peran === 'root') {
            return response()->json([
                'status' => 'error',
                'error_type' => 'forbidden',
                'message' => 'Akun Admin Sistem (Root) dilindungi dan tidak dapat di-reset melalui fitur publik.',
            ], 403);
        }

        if ($pengguna->status !== 'aktif') {
            return response()->json([
                'status' => 'error',
                'error_type' => 'account_inactive',
                'message' => 'Akun dengan NIP ini sedang dinonaktifkan. Hubungi administrator BKPSDM.',
            ], 403);
        }

        $rawEmail = trim((string) $pengguna->email);
        $hasEmail = !empty($rawEmail) && filter_var($rawEmail, FILTER_VALIDATE_EMAIL);

        return response()->json([
            'status' => 'success',
            'nip' => $pengguna->nip,
            'nama_lengkap' => $pengguna->nama_lengkap,
            'has_email' => (bool) $hasEmail,
            'masked_email' => $hasEmail ? $this->maskEmail($rawEmail) : null,
        ]);
    }

    /**
     * Samarkan karakter nama email dengan karakter asterisks (*)
     * Contoh: ketutsupartha@bulelengkab.go.id -> ke********ha@bulelengkab.go.id
     */
    protected function maskEmail(string $email): string
    {
        $parts = explode('@', $email, 2);
        if (count($parts) < 2) {
            return $email;
        }

        $username = $parts[0];
        $domain = $parts[1];
        $len = strlen($username);

        if ($len <= 2) {
            $maskedUser = substr($username, 0, 1) . '*';
        } elseif ($len <= 4) {
            $maskedUser = substr($username, 0, 1) . str_repeat('*', $len - 2) . substr($username, -1);
        } else {
            $asteriskCount = max(4, $len - 4);
            $maskedUser = substr($username, 0, 2) . str_repeat('*', $asteriskCount) . substr($username, -2);
        }

        return $maskedUser . '@' . $domain;
    }

    public function forgotPassword(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'nip'   => 'nullable|string',
            'recaptcha_token' => app()->environment('testing') ? 'nullable' : ['required', new \App\Rules\Recaptcha()],
        ], [
            'recaptcha_token.required' => 'Silakan centang verifikasi "Saya bukan robot" terlebih dahulu.',
        ]);

        [$cleanDeviceId, $deviceCookie] = $this->getDeviceSessionId($request);

        $email = strtolower(trim($request->email));
        $nip = $request->filled('nip') ? trim($request->nip) : null;

        $pengguna = null;
        if ($nip) {
            $pengguna = Pengguna::where('nip', $nip)->first();
            if (!$pengguna) {
                $pegawai = \App\Models\PegawaiSimpeg::where('nip', $nip)->first();
                if ($pegawai) {
                    app(\App\Services\PenggunaProvisioningService::class)->provision($pegawai);
                    $pengguna = Pengguna::where('nip', $nip)->first();
                }
            }

            if (!$pengguna) {
                return response()->json([
                    'status' => 'error',
                    'error_type' => 'nip_not_found',
                    'message' => 'NIP tidak terdaftar dalam pangkalan data pengguna. Silakan periksa kembali NIP Anda.',
                ], 404)->withCookie($deviceCookie);
            }
        } else {
            $pengguna = Pengguna::whereRaw('LOWER(email) = ?', [$email])->first();
            if (!$pengguna) {
                return response()->json([
                    'status' => 'error',
                    'error_type' => 'email_not_found',
                    'message' => 'Alamat email tidak terdaftar dalam pangkalan data.',
                ], 404)->withCookie($deviceCookie);
            }
        }

        if (strtolower((string) $pengguna->nip) === 'root' || $pengguna->peran === 'root') {
            return response()->json([
                'status' => 'error',
                'error_type' => 'forbidden',
                'message' => 'Akun Admin Sistem (Root) dilindungi dan tidak dapat di-reset melalui fitur publik.',
            ], 403)->withCookie($deviceCookie);
        }

        // 1. Cek status blokir sesi / cookie terlebih dahulu
        $blockedSessionKey = 'forgot_password_session_blocked:' . $cleanDeviceId;
        if (Cache::get($blockedSessionKey)) {
            return response()->json([
                'status' => 'error',
                'error_type' => 'account_inactive',
                'message' => 'Akses lupa kata sandi pada sesi/perangkat ini telah dinonaktifkan karena telah mencapai batas 4 kali salah verifikasi. Silakan hubungi Administrator BKPSDM (untuk pergantian email dan pengaktifan kembali).',
                'locked' => true,
                'is_blocked' => true,
            ], 403)->withCookie($deviceCookie);
        }

        // 2. Cek status akun terlebih dahulu
        if ($pengguna->status !== 'aktif') {
            return response()->json([
                'status' => 'error',
                'error_type' => 'account_inactive',
                'message' => 'Akun dengan NIP ini sedang dinonaktifkan oleh Administrator BKPSDM. Silakan hubungi Administrator BKPSDM untuk pengaktifan kembali akun Anda.',
            ], 403)->withCookie($deviceCookie);
        }

        $nipKey = strtolower($pengguna->nip);
        // Batas percobaan dan cooldown dihitung berbasis Sesi / Cookie (bukan by NIP)
        $attemptsKey = 'forgot_password_session_attempts:' . $cleanDeviceId;
        $cooldownKey = 'forgot_password_session_cooldown:' . $cleanDeviceId;

        // 3. Cek apakah sesi / perangkat ini sedang dalam masa COOLDOWN 15 MENIT (setelah 3x gagal)
        if (RateLimiter::tooManyAttempts($cooldownKey, 1)) {
            $seconds = RateLimiter::availableIn($cooldownKey);
            $minutes = ceil($seconds / 60);
            return response()->json([
                'status' => 'error',
                'error_type' => 'locked',
                'message' => "Terlalu banyak percobaan verifikasi yang salah (3 kali). Akses pada sesi ini dibatasi selama 15 menit demi keamanan. Silakan tunggu {$minutes} menit ({$seconds} detik) sebelum mencoba kembali.",
                'retry_after' => $seconds,
                'remaining_attempts' => 0,
                'locked' => true,
            ], 429)->header('Retry-After', $seconds)->withCookie($deviceCookie);
        }

        $registeredEmail = strtolower(trim($pengguna->email ?? ''));

        // Proteksi Keamanan Kritis: Jika akun belum memiliki email terdaftar di SIMPEG/database
        if (empty($registeredEmail)) {
            return response()->json([
                'status' => 'error',
                'error_type' => 'no_registered_email',
                'message' => 'Akun dengan NIP ini belum memiliki alamat email resmi terdaftar di data kepegawaian. Silakan hubungi Administrator BKPSDM untuk mendaftarkan email resmi Anda terlebih dahulu.',
            ], 422)->withCookie($deviceCookie);
        }

        // Verifikasi Kecocokan Email Terdaftar
        if (!hash_equals($registeredEmail, $email)) {
            $attempts = (int) Cache::get($attemptsKey, 0) + 1;
            Cache::put($attemptsKey, $attempts, 86400); // 24 jam

            // PERCOBAAN 1 & 2
            if ($attempts < 3) {
                $remaining = 3 - $attempts;
                return response()->json([
                    'status' => 'error',
                    'error_type' => 'email_mismatch',
                    'message' => "Alamat email tidak sesuai dengan email terdaftar pada akun NIP ini. Sisa percobaan: {$remaining} kali sebelum sesi ini terkunci sementara.",
                    'remaining_attempts' => $remaining,
                ], 422)->withCookie($deviceCookie);
            }

            // PERCOBAAN 3 -> MASUK COOLDOWN 15 MENIT PADA SESI/COOKIE
            if ($attempts === 3) {
                RateLimiter::hit($cooldownKey, 900); // 15 menit
                $seconds = 900;
                return response()->json([
                    'status' => 'error',
                    'error_type' => 'locked',
                    'message' => "Alamat email salah. Anda telah 3 kali salah memasukkan alamat email. Akses pada sesi ini dibatasi selama 15 menit demi keamanan akun. Silakan coba kembali setelah 15 menit.",
                    'retry_after' => $seconds,
                    'remaining_attempts' => 0,
                    'locked' => true,
                ], 429)->header('Retry-After', $seconds)->withCookie($deviceCookie);
            }

            // PERCOBAAN 4 (FINAL) -> AKUN OTOMATIS NON-AKTIF DI DATABASE & BLOKIR SESI!
            $pengguna->status = 'nonaktif';
            $pengguna->save();
            $pengguna->tokens()->delete();

            // Batalkan tiket verifikasi yang aktif
            Verification::where('user_id', $pengguna->pengguna_id)
                ->where('type', 'reset_password')
                ->update(['status' => 'invalid']);

            RateLimiter::clear($cooldownKey);
            Cache::put($blockedSessionKey, true, 86400 * 30);
            RateLimiter::hit('login_blocked_device:' . $cleanDeviceId, 86400 * 30);

            // Petakan sesi perangkat ini ke NIP akun agar Admin BKPSDM dapat memulihkannya saat mengaktifkan akun
            $blockedSessions = Cache::get('nip_blocked_sessions:' . $nipKey, []);
            if (!in_array($cleanDeviceId, $blockedSessions, true)) {
                $blockedSessions[] = $cleanDeviceId;
                Cache::put('nip_blocked_sessions:' . $nipKey, $blockedSessions, 86400 * 30);
            }

            LogAktivitasService::log([
                'user'        => $pengguna,
                'module'      => 'AUTENTIKASI',
                'action'      => 'AKUN_DINONAKTIFKAN_LUPA_PASSWORD',
                'status'      => 'gagal',
                'severity'    => 'danger',
                'nip'         => $pengguna->nip,
                'description' => "Akun {$pengguna->nama_lengkap} (NIP: {$pengguna->nip}) dinonaktifkan otomatis oleh sistem karena telah 4 kali salah verifikasi lupa kata sandi dari sesi {$cleanDeviceId}. Silakan hubungi Admin BKPSDM.",
            ]);

            return response()->json([
                'status' => 'error',
                'error_type' => 'account_inactive',
                'message' => 'Akun Anda telah dinonaktifkan secara otomatis karena mencapai batas maksimal 4 kali salah verifikasi lupa kata sandi. Silakan hubungi Administrator BKPSDM (untuk pergantian email dan pengaktifan kembali akun).',
                'locked' => true,
                'is_blocked' => true,
            ], 403)->withCookie($deviceCookie);
        }

        // Email cocok! Bersihkan status percobaan pada sesi ini
        Cache::forget($attemptsKey);
        RateLimiter::clear($cooldownKey);

        // Nonaktifkan verifikasi aktif/valid sebelumnya milik pengguna ini
        Verification::where('user_id', $pengguna->pengguna_id)
            ->where('type', 'reset_password')
            ->whereIn('status', ['active', 'valid'])
            ->update(['status' => 'invalid']);

        // Buat record verifikasi baru yang langsung berstatus 'valid' (tanpa perlu kirim OTP)
        $verification = Verification::create([
            'user_id'    => $pengguna->pengguna_id,
            'unique_id'  => (string) Str::uuid(),
            'otp'        => Hash::make(Str::random(32)), // Dummy random hash yang aman
            'type'       => 'reset_password',
            'send_via'   => 'email',
            'resent'     => 0,
            'attempts'   => 0,
            'status'     => 'valid', // LANGSUNG VALID KARENA EMAIL TELAH TERVERIFIKASI
            'expires_at' => now()->addMinutes(10), // Berlaku 10 menit
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Alamat email terdaftar berhasil diverifikasi. Silakan buat kata sandi baru Anda.',
            'unique_id' => $verification->unique_id,
        ]);
    }

    public function verifyOtp(Request $request)
    {
        $request->validate([
            'otp' => 'required|digits:6',
        ]);

        $uniqueId = $request->input('unique_id');
        $nip = $request->input('nip');

        $verification = null;
        if ($uniqueId) {
            $verification = Verification::with('user')
                ->where('unique_id', $uniqueId)
                ->where('type', 'reset_password')
                ->first();
        }

        if (!$verification && $nip) {
            $pengguna = Pengguna::where('nip', trim($nip))->first();
            if ($pengguna) {
                $verification = Verification::with('user')
                    ->where('user_id', $pengguna->pengguna_id)
                    ->where('type', 'reset_password')
                    ->latest()
                    ->first();
            }
        }

        $userNip = $verification?->user?->nip ?? ($nip ? trim($nip) : null);
        if (($userNip && strtolower($userNip) === 'root') || ($verification?->user?->peran === 'root') || ($pengguna?->peran === 'root')) {
            return response()->json(['message' => 'Akun Admin Sistem (Root) dilindungi dan tidak dapat di-reset melalui fitur publik.'], 403);
        }
        $identifier = $userNip ? strtolower($userNip) : null;
        $verifyLockKey = $identifier ? ('otp_verify_lockout:' . $identifier) : null;

        // 1. Cek apakah user saat ini sedang terkena lockout 30 menit
        if ($verifyLockKey && RateLimiter::tooManyAttempts($verifyLockKey, 3)) {
            $seconds = RateLimiter::availableIn($verifyLockKey);
            $minutes = ceil($seconds / 60);
            return response()->json([
                'message' => "Terlalu banyak percobaan OTP yang salah (3 kali). Akses dibatasi selama 30 menit demi keamanan. Silakan tunggu {$minutes} menit ({$seconds} detik) sebelum mencoba kembali.",
                'retry_after' => $seconds,
                'remaining_attempts' => 0,
                'locked' => true,
            ], 429)->header('Retry-After', $seconds);
        }

        if (!$verification) {
            return response()->json(['message' => 'Kode OTP tidak valid atau sudah kedaluwarsa.'], 422);
        }

        if ($verification->status === 'used') {
            return response()->json(['message' => 'Sesi verifikasi ini sudah selesai digunakan. Silakan mulai kembali dari langkah awal.'], 422);
        }

        if ($verification->expires_at && now()->greaterThan($verification->expires_at)) {
            $verification->update(['status' => 'invalid']);
            return response()->json(['message' => 'OTP sudah kedaluwarsa. Silakan meminta OTP baru.'], 422);
        }

        if ($verification->attempts >= 3) {
            $verification->update(['status' => 'invalid']);
            if ($verifyLockKey) {
                while (RateLimiter::attempts($verifyLockKey) < 3) {
                    RateLimiter::hit($verifyLockKey, 1800);
                }
            }
            $seconds = $verifyLockKey ? RateLimiter::availableIn($verifyLockKey) : 1800;
            $minutes = ceil($seconds / 60);
            return response()->json([
                'message' => "Anda telah mencapai batas 3 kali salah memasukkan kode OTP. Akses dibatasi selama 30 menit demi keamanan. Silakan tunggu {$minutes} menit ({$seconds} detik).",
                'retry_after' => $seconds,
                'remaining_attempts' => 0,
                'locked' => true,
            ], 429)->header('Retry-After', $seconds);
        }

        $verification->increment('attempts');

        if (!Hash::check($request->otp, $verification->otp)) {
            if ($verifyLockKey) {
                RateLimiter::hit($verifyLockKey, 1800);
            }
            $currentAttempts = $verification->fresh()->attempts;
            $sisa = max(0, 3 - $currentAttempts);

            if ($sisa === 0 || ($verifyLockKey && RateLimiter::tooManyAttempts($verifyLockKey, 3))) {
                $verification->update(['status' => 'invalid']);
                if ($verifyLockKey) {
                    while (RateLimiter::attempts($verifyLockKey) < 3) {
                        RateLimiter::hit($verifyLockKey, 1800);
                    }
                }
                $seconds = $verifyLockKey ? RateLimiter::availableIn($verifyLockKey) : 1800;
                $minutes = ceil($seconds / 60);
                return response()->json([
                    'message' => "Kode OTP salah. Anda telah 3 kali salah memasukkan kode OTP. Akses dibatasi selama 30 menit demi keamanan. Silakan coba kembali setelah 30 menit.",
                    'retry_after' => $seconds,
                    'remaining_attempts' => 0,
                    'locked' => true,
                ], 429)->header('Retry-After', $seconds);
            }

            return response()->json([
                'message' => "Kode OTP tidak valid. Sisa percobaan: {$sisa} kali.",
                'remaining_attempts' => $sisa,
            ], 422);
        }

        $verification->update(['status' => 'valid']);
        if ($verifyLockKey) {
            RateLimiter::clear($verifyLockKey);
        }

        return response()->json([
            'message' => 'Kode OTP berhasil diverifikasi.',
            'unique_id' => $verification->unique_id,
        ]);
    }

    public function resendOtp(Request $request)
    {
        $uniqueId = $request->input('unique_id');
        $nip = $request->input('nip');

        $verification = null;

        // 1. Cari berdasarkan unique_id terlebih dahulu
        if ($uniqueId) {
            $verification = Verification::with('user')->where('unique_id', $uniqueId)
                ->where('type', 'reset_password')
                ->first();
        }

        // 2. Jika tidak ditemukan lewat unique_id, cari lewat NIP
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
        if (($userNip && strtolower($userNip) === 'root') || ($verification?->user?->peran === 'root') || ($pengguna?->peran === 'root')) {
            return response()->json(['message' => 'Akun Admin Sistem (Root) dilindungi dan tidak dapat di-reset melalui fitur publik.'], 403);
        }
        $identifier = $userNip ? strtolower($userNip) : null;
        $verifyLockKey = $identifier ? ('otp_verify_lockout:' . $identifier) : null;
        $resendLockKey = $identifier ? ('otp_resend_lockout:' . $identifier) : null;

        // Cek lockout akibat salah OTP 3x
        if ($verifyLockKey && RateLimiter::tooManyAttempts($verifyLockKey, 3)) {
            $seconds = RateLimiter::availableIn($verifyLockKey);
            $minutes = ceil($seconds / 60);
            return response()->json([
                'message' => "Akses sedang dibatasi selama 30 menit karena 3 kali salah memasukkan kode OTP. Silakan tunggu {$minutes} menit ({$seconds} detik).",
                'retry_after' => $seconds,
                'locked' => true,
            ], 429)->header('Retry-After', $seconds);
        }

        // Cek lockout akibat pengiriman ulang 3x
        if ($resendLockKey && RateLimiter::tooManyAttempts($resendLockKey, 3)) {
            $seconds = RateLimiter::availableIn($resendLockKey);
            $minutes = ceil($seconds / 60);
            return response()->json([
                'message' => "Batas pengiriman ulang kode OTP telah tercapai (maksimal 3 kali). Akses dibatasi selama 30 menit. Silakan tunggu {$minutes} menit ({$seconds} detik) sebelum mencoba kembali.",
                'retry_after' => $seconds,
                'locked' => true,
            ], 429)->header('Retry-After', $seconds);
        }

        // 3. Jika sesi verifikasi belum ada sama sekali, buat sesi baru jika NIP valid
        if (!$verification) {
            if ($nip) {
                $pengguna = Pengguna::where('nip', trim($nip))->first();
                if ($pengguna && filled($pengguna->email)) {
                    $otp = (string) random_int(100000, 999999);
                    $verification = Verification::create([
                        'user_id'    => $pengguna->pengguna_id,
                        'unique_id'  => (string) Str::uuid(),
                        'otp'        => Hash::make($otp),
                        'type'       => 'reset_password',
                        'send_via'   => 'email',
                        'resent'     => 1,
                        'attempts'   => 0,
                        'status'     => 'active',
                        'expires_at' => now()->addMinutes(5),
                    ]);

                    if ($resendLockKey) {
                        RateLimiter::hit($resendLockKey, 1800);
                    }

                    try {
                        Mail::to($pengguna->email)->queue(new ForgotPasswordOtpMail($otp));
                    } catch (\Throwable $e) {
                        Log::error('Gagal kirim resend OTP reset: ' . $e->getMessage());
                    }

                    return response()->json([
                        'message'    => 'Kode OTP baru telah dikirim ke email Anda. (Pengiriman ke-1 dari 3)',
                        'unique_id'  => $verification->unique_id,
                        'resent'     => 1,
                        'max_resend' => 3,
                    ]);
                }
            }

            return response()->json(['message' => 'Sesi verifikasi tidak ditemukan. Silakan kembali ke langkah awal.'], 404);
        }

        // 4. Jika sesi verifikasi sudah pernah selesai digunakan
        if ($verification->status === 'used') {
            return response()->json(['message' => 'Sesi verifikasi ini sudah selesai digunakan. Silakan mulai kembali dari langkah awal.'], 422);
        }

        // 5. Cek batas maksimal pengiriman ulang (maksimal 3 kali)
        if ($verification->resent >= 3) {
            if ($resendLockKey) {
                while (RateLimiter::attempts($resendLockKey) < 3) {
                    RateLimiter::hit($resendLockKey, 1800);
                }
                $seconds = RateLimiter::availableIn($resendLockKey);
            } else {
                $seconds = 1800;
            }
            $minutes = ceil($seconds / 60);
            return response()->json([
                'message'    => "Batas pengiriman ulang kode OTP telah tercapai (maksimal 3 kali). Akses dibatasi selama 30 menit demi keamanan. Silakan tunggu {$minutes} menit ({$seconds} detik).",
                'retry_after' => $seconds,
                'resent'     => 3,
                'max_resend' => 3,
                'locked'     => true,
            ], 429)->header('Retry-After', $seconds);
        }

        $user = Pengguna::find($verification->user_id);
        if (!$user || empty($user->email)) {
            return response()->json(['message' => 'Akun pengguna atau alamat email tidak valid.'], 404);
        }

        // 6. Generate OTP baru & aktifkan kembali sesi
        $otp = (string) random_int(100000, 999999);
        $newResent = $verification->resent + 1;

        if ($resendLockKey) {
            RateLimiter::hit($resendLockKey, 1800);
            if ($newResent >= 3) {
                while (RateLimiter::attempts($resendLockKey) < 3) {
                    RateLimiter::hit($resendLockKey, 1800);
                }
            }
        }

        $verification->update([
            'otp'        => Hash::make($otp),
            'resent'     => $newResent,
            'attempts'   => 0, // Reset attempt untuk OTP baru
            'expires_at' => now()->addMinutes(5),
            'status'     => 'active', // Pastikan aktif kembali
        ]);

        if ($verifyLockKey) {
            RateLimiter::clear($verifyLockKey);
        }

        try {
            Mail::to($user->email)->queue(new ForgotPasswordOtpMail($otp));
        } catch (\Throwable $e) {
            Log::error('Gagal kirim resend OTP reset: ' . $e->getMessage());
        }

        return response()->json([
            'message'    => "Kode OTP baru telah dikirim ke email Anda. (Pengiriman ke-{$newResent} dari 3)",
            'unique_id'  => $verification->unique_id,
            'resent'     => $newResent,
            'max_resend' => 3,
        ]);
    }

    public function resetPassword(Request $request)
    {
        $uniqueId = $request->input('unique_id');
        $nip = $request->input('nip');

        $pengguna = null;
        $verification = null;

        if ($uniqueId) {
            $verification = Verification::where('unique_id', $uniqueId)
                ->where('type', 'reset_password')
                ->first();
            if ($verification) {
                $pengguna = Pengguna::find($verification->user_id);
            }
        } elseif ($nip) {
            $pengguna = Pengguna::where('nip', trim($nip))->first();
            if ($pengguna) {
                $verification = Verification::where('user_id', $pengguna->pengguna_id)
                    ->where('type', 'reset_password')
                    ->latest()
                    ->first();
            }
        }

        if ($pengguna && (strtolower((string) $pengguna->nip) === 'root' || $pengguna->peran === 'root')) {
            return response()->json(['message' => 'Akun Admin Sistem (Root) dilindungi dan tidak dapat di-reset melalui fitur publik.'], 403);
        }

        // Validasi aturan password baru terlebih dahulu
        $request->validate([
            'password_baru' => Pengguna::aturanKataSandi($pengguna?->nip ?? $nip),
        ]);

        $otpValid = false;

        // Jika alur 1-step (langsung kirim OTP bersama password baru)
        if ($verification && $verification->status === 'active' && $request->filled('otp')) {
            if ($verification->expires_at && now()->greaterThan($verification->expires_at)) {
                $verification->update(['status' => 'invalid']);
                return response()->json(['message' => 'Kode OTP tidak valid atau sudah kedaluwarsa.'], 422);
            }

            if ($verification->attempts >= 3) {
                $verification->update(['status' => 'invalid']);
                return response()->json(['message' => 'Kode OTP tidak valid atau sudah kedaluwarsa.'], 422);
            }

            $verification->increment('attempts');

            if (Hash::check($request->otp, $verification->otp)) {
                $verification->update(['status' => 'valid']);
                $otpValid = true;
            } else {
                return response()->json(['message' => 'Kode OTP tidak valid atau sudah kedaluwarsa.'], 422);
            }
        } elseif ($verification && $verification->status === 'valid') {
            if ($verification->expires_at && now()->greaterThan($verification->expires_at)) {
                $verification->update(['status' => 'invalid']);
                return response()->json(['message' => 'Sesi verifikasi telah kedaluwarsa. Silakan ulangi langkah verifikasi data Anda.'], 422);
            }
            $otpValid = true;
        }

        // Fallback untuk OtpService jika tidak menggunakan tabel verifications
        if (!$otpValid && $this->otp && $pengguna && $request->filled('otp')) {
            $otpValid = $this->otp->verifikasi('reset', $pengguna->nip, $request->otp);
        }

        if (!$pengguna || $pengguna->status !== 'aktif' || !$otpValid) {
            return response()->json([
                'message' => 'Sesi verifikasi tidak valid atau sudah kedaluwarsa. Silakan ulangi verifikasi data Anda.'
            ], 422);
        }

        $pengguna->setKataSandiPengguna($request->password_baru)->save();
        $pengguna->tokens()->delete();
        if ($verification) {
            $verification->update(['status' => 'used']);
        }
        RateLimiter::clear('login_failed:' . strtolower($pengguna->nip) . '|' . $request->ip());
        RateLimiter::clear('otp_verify_lockout:' . strtolower($pengguna->nip));
        RateLimiter::clear('email_verify_lockout:' . strtolower($pengguna->nip));
        RateLimiter::clear('otp_resend_lockout:' . strtolower($pengguna->nip));
        Cache::forget('forgot_password_attempts:' . strtolower($pengguna->nip));
        RateLimiter::clear('forgot_password_cooldown:' . strtolower($pengguna->nip));

        [$cleanDeviceId, $deviceCookie] = $this->getDeviceSessionId($request);
        Cache::forget('forgot_password_session_attempts:' . $cleanDeviceId);
        RateLimiter::clear('forgot_password_session_cooldown:' . $cleanDeviceId);
        Cache::forget('forgot_password_session_blocked:' . $cleanDeviceId);
        RateLimiter::clear('login_blocked_device:' . $cleanDeviceId);

        LogAktivitasService::logAuth('RESET_PASSWORD', $pengguna, "Pengguna {$pengguna->nama_lengkap} (NIP: {$pengguna->nip}) berhasil mengatur kata sandi baru");

        return response()->json([
            'message' => 'Kata sandi berhasil dibuat. Silakan masuk dengan kata sandi baru Anda.'
        ])->withCookie($deviceCookie);
    }
}
