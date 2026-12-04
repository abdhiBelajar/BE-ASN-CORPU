<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Pengguna;
use App\Models\SsoSession;
use App\Services\LogAktivitasService;
use App\Services\PenggunaProvisioningService;
use App\Services\SimpegApiService;
use App\Services\SsoKeycloakService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class SsoController extends Controller
{
    public function __construct(
        protected SsoKeycloakService $sso,
        protected SimpegApiService $simpegApi,
        protected PenggunaProvisioningService $provisioning
    ) {
    }

    public function loginUrl()
    {
        if (!$this->sso->isConfigured()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Layanan login SSO belum dikonfigurasi pada server.',
            ], 503);
        }

        $state = Str::random(40);
        $codeVerifier = Str::random(64);
        $codeChallenge = $this->sso->generateCodeChallenge($codeVerifier);

        Cache::put("sso:state:{$state}", [
            'code_verifier' => $codeVerifier,
        ], now()->addMinutes(5));

        return response()->json([
            'url' => $this->sso->buildAuthorizationUrl($state, $codeChallenge),
        ]);
    }

    public function callback(Request $request)
    {
        if (!$this->sso->isConfigured()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Layanan login SSO belum dikonfigurasi pada server.',
            ], 503);
        }

        $validated = $request->validate([
            'code' => 'required|string',
            'state' => 'required|string',
        ]);

        $statePayload = Cache::pull("sso:state:{$validated['state']}");
        if (!is_array($statePayload) || empty($statePayload['code_verifier'])) {
            return response()->json([
                'status' => 'error',
                'error_type' => 'invalid_state',
                'message' => 'Sesi login SSO tidak valid atau sudah kedaluwarsa. Silakan ulangi login.',
            ], 400);
        }

        try {
            $tokens = $this->sso->exchangeAuthorizationCode($validated['code'], $statePayload['code_verifier']);
            $accessClaims = $this->sso->decodeAndVerifyJwt($tokens['access_token'], null);
            $idClaims = $this->sso->decodeAndVerifyJwt($tokens['id_token'], $this->sso->clientId());

            if (!empty($accessClaims->sub) && !empty($idClaims->sub) && (string) $accessClaims->sub !== (string) $idClaims->sub) {
                throw new \RuntimeException('Subject pada access_token dan id_token tidak cocok.');
            }
        } catch (\Throwable $e) {
            Log::warning('SSO callback token verification failed: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'error_type' => 'sso_token_invalid',
                'message' => 'Verifikasi autentikasi SSO gagal. Silakan coba masuk kembali.',
            ], 401);
        }

        $realmAccess = $accessClaims->realm_access ?? null;
        $realmRoles = [];
        if (is_object($realmAccess) && isset($realmAccess->roles) && is_array($realmAccess->roles)) {
            $realmRoles = $realmAccess->roles;
        } elseif (is_array($realmAccess) && isset($realmAccess['roles']) && is_array($realmAccess['roles'])) {
            $realmRoles = $realmAccess['roles'];
        }

        if (!in_array('user', $realmRoles, true) && !in_array('root', $realmRoles, true)) {
            return response()->json([
                'status' => 'error',
                'error_type' => 'sso_role_denied',
                'message' => 'Akun SSO Anda tidak memiliki hak akses Aplikasi Umum untuk layanan ini.',
            ], 403);
        }

        $sub = trim((string) ($idClaims->sub ?? $accessClaims->sub ?? ''));
        $sid = trim((string) ($idClaims->sid ?? $accessClaims->sid ?? ''));
        $preferredUsername = trim((string) ($idClaims->preferred_username ?? $accessClaims->preferred_username ?? ''));
        $name = trim((string) ($idClaims->name ?? $accessClaims->name ?? ''));
        $email = trim((string) ($idClaims->email ?? $accessClaims->email ?? ''));

        if ($sub === '' || $preferredUsername === '') {
            return response()->json([
                'status' => 'error',
                'error_type' => 'sso_claims_incomplete',
                'message' => 'Identitas NIP/NIK atau subject dari SSO tidak lengkap.',
            ], 422);
        }

        if (strlen($preferredUsername) > 20) {
            return response()->json([
                'status' => 'error',
                'error_type' => 'nip_too_long',
                'message' => 'Identifier NIP/NIK melebihi batas maksimal 20 karakter.',
            ], 422);
        }

        $justProvisioned = false;
        $pengguna = Pengguna::withTrashed()->where('external_auth_id', $sub)->first();

        if (!$pengguna) {
            $pengguna = Pengguna::withTrashed()->where('nip', $preferredUsername)->first();

            if ($pengguna) {
                if ($pengguna->trashed() || $pengguna->status !== 'aktif') {
                    $this->logDeniedLogin($pengguna, $preferredUsername);
                    return response()->json([
                        'status' => 'error',
                        'error_type' => 'account_inactive',
                        'message' => 'Akun Anda sedang dinonaktifkan oleh Administrator BKPSDM. Anda tidak dapat masuk ke sistem. Silakan hubungi BKPSDM Kabupaten Buleleng.',
                    ], 403);
                }

                if (!empty($pengguna->external_auth_id) && $pengguna->external_auth_id !== $sub) {
                    return response()->json([
                        'status' => 'error',
                        'error_type' => 'sso_identity_mismatch',
                        'message' => 'Akun NIP ini sudah terhubung dengan identitas SSO yang berbeda.',
                    ], 403);
                }

                if (empty($pengguna->external_auth_id)) {
                    $pengguna->external_auth_id = $sub;
                    $pengguna->save();
                }
            } else {
                if (!config('services.sso.auto_provision', true)) {
                    return response()->json([
                        'status' => 'error',
                        'error_type' => 'account_not_registered',
                        'message' => 'Akun Anda belum terdaftar pada sistem CORPU.',
                    ], 403);
                }

                $simpegData = $this->simpegApi->getPegawaiByNip($preferredUsername);
                $pengguna = $this->provisioning->provisionFromSso(
                    $preferredUsername,
                    $sub,
                    $simpegData,
                    [
                        'name' => $name,
                        'email' => $email,
                    ]
                );
                $justProvisioned = true;
            }
        }

        if ($pengguna->trashed() || $pengguna->status !== 'aktif') {
            $this->logDeniedLogin($pengguna, $preferredUsername);
            return response()->json([
                'status' => 'error',
                'error_type' => 'account_inactive',
                'message' => 'Akun Anda sedang dinonaktifkan oleh Administrator BKPSDM. Anda tidak dapat masuk ke sistem. Silakan hubungi BKPSDM Kabupaten Buleleng.',
            ], 403);
        }

        if (!$justProvisioned) {
            $pegawai = $this->simpegApi->getPegawaiByNip($pengguna->nip);
            if (is_array($pegawai)) {
                $updates = [];
                if (!empty($pegawai['nama_lengkap'])) {
                    $updates['nama_lengkap'] = mb_substr(trim((string) $pegawai['nama_lengkap']), 0, 200);
                }
                if (array_key_exists('jabatan', $pegawai)) {
                    $updates['jabatan'] = $pegawai['jabatan'] !== null
                        ? mb_substr(trim((string) $pegawai['jabatan']), 0, 150)
                        : null;
                }
                if (array_key_exists('rumpun_jabatan', $pegawai)) {
                    $updates['rumpun_jabatan'] = PenggunaProvisioningService::normalizeRumpunJabatan($pegawai['rumpun_jabatan']);
                }
                if (array_key_exists('unit_kerja', $pegawai)) {
                    $updates['unit_kerja'] = $pegawai['unit_kerja'] !== null
                        ? mb_substr(trim((string) $pegawai['unit_kerja']), 0, 200)
                        : null;
                }
                if (!empty($updates)) {
                    $pengguna->update($updates);
                }
            }
        }

        $tokenResult = $pengguna->createToken('sso_auth_token');
        SsoSession::create([
            'pengguna_id' => $pengguna->pengguna_id,
            'token_id' => $tokenResult->accessToken->id,
            'sso_sub' => $sub,
            'sso_sid' => $sid !== '' ? $sid : null,
            'id_token' => $tokens['id_token'],
        ]);

        LogAktivitasService::logAuth('LOGIN_SSO', $pengguna, "Pengguna {$pengguna->nama_lengkap} (NIP: {$pengguna->nip}) berhasil masuk melalui SSO SANG BULELENG");

        return response()->json([
            'message' => 'Login SSO berhasil',
            'access_token' => $tokenResult->plainTextToken,
            'token_type' => 'Bearer',
            'auth_source' => 'sso',
            'user' => AuthController::buildAuthenticatedUserPayload($pengguna->fresh()),
        ]);
    }

    public function logout(Request $request)
    {
        $validated = $request->validate([
            'mode' => 'required|in:local,global',
        ]);

        $user = $request->user();
        $currentToken = $user?->currentAccessToken();
        $idToken = null;

        if ($currentToken) {
            $session = SsoSession::where('token_id', $currentToken->id)->first();
            $idToken = $session?->id_token;
            $currentToken->delete();
        }

        if ($user) {
            $modeLabel = $validated['mode'] === 'global' ? 'Keluar Total (Global)' : 'Keluar Layanan (Lokal)';
            LogAktivitasService::logAuth('LOGOUT_SSO', $user, "Pengguna {$user->nama_lengkap} (NIP: {$user->nip}) melakukan {$modeLabel}");
        }

        $redirectUrl = $validated['mode'] === 'global'
            ? $this->sso->buildGlobalLogoutUrl($idToken)
            : $this->sso->buildLocalLogoutUrl();

        return response()->json([
            'message' => 'Logout SSO berhasil',
            'mode' => $validated['mode'],
            'redirect_url' => $redirectUrl,
        ]);
    }

    public function backchannelLogout(Request $request)
    {
        $logoutToken = trim((string) $request->input('logout_token', ''));
        if ($logoutToken === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'logout_token wajib disertakan.',
            ], 400);
        }

        try {
            $claims = $this->sso->verifyLogoutToken($logoutToken);
        } catch (\Throwable $e) {
            Log::warning('SSO backchannel logout token invalid: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'logout_token tidak valid.',
            ], 400);
        }

        $query = SsoSession::query();
        if (!empty($claims['sid'])) {
            $query->where('sso_sid', $claims['sid']);
            if (!empty($claims['sub'])) {
                $query->where('sso_sub', $claims['sub']);
            }
        } else {
            $query->where('sso_sub', $claims['sub']);
        }

        $sessions = $query->get();
        $tokenIds = $sessions->pluck('token_id')->filter()->values()->all();

        $revokedCount = 0;
        if (!empty($tokenIds)) {
            $revokedCount = PersonalAccessToken::whereIn('id', $tokenIds)->delete();
        }

        LogAktivitasService::log([
            'pengguna_id' => $sessions->first()?->pengguna_id,
            'module' => 'AUTENTIKASI',
            'action' => 'BACKCHANNEL_LOGOUT_SSO',
            'status' => 'sukses',
            'severity' => 'info',
            'description' => 'Back-channel logout SSO mencabut ' . $revokedCount . ' sesi aktif',
        ]);

        return response()->json([
            'status' => 'ok',
            'revoked_sessions' => $revokedCount,
        ]);
    }

    protected function logDeniedLogin(Pengguna $pengguna, string $nip): void
    {
        LogAktivitasService::log([
            'user' => $pengguna,
            'module' => 'AUTENTIKASI',
            'action' => 'LOGIN_SSO_GAGAL',
            'status' => 'gagal',
            'severity' => 'danger',
            'nip' => $nip,
            'description' => "Percobaan login SSO ditolak: Akun {$pengguna->nama_lengkap} (NIP: {$pengguna->nip}) nonaktif atau dihapus",
        ]);
    }
}
