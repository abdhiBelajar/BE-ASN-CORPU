<?php

namespace App\Services;

use App\Models\FcmToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class FirebaseMessagingService
{
    private const OAUTH_SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';
    private const CACHE_KEY_PREFIX = 'fcm_oauth_access_token_';

    /**
     * Resolve dan validasi konfigurasi Service Account JSON.
     */
    public function resolveServiceAccount(): array
    {
        $configuredPath = (string) config('firebase.credentials', '');
        if (trim($configuredPath) === '') {
            throw new RuntimeException('Konfigurasi FIREBASE_CREDENTIALS belum diatur pada environment server.');
        }

        // Normalisasi pemisah direktori Windows/Unix
        $normalized = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, trim($configuredPath));

        if (is_file($normalized)) {
            $fullPath = $normalized;
        } else {
            $fullPath = base_path(ltrim($normalized, DIRECTORY_SEPARATOR));
        }

        if (!is_file($fullPath)) {
            $candidates = glob(storage_path('app/firebase/*.json')) ?: [];
            if (!empty($candidates) && is_file($candidates[0])) {
                $fullPath = $candidates[0];
            }
        }

        if (!is_file($fullPath)) {
            throw new RuntimeException('Berkas kredensial Firebase Service Account tidak ditemukan.');
        }

        $rawJson = @file_get_contents($fullPath);
        if ($rawJson === false || trim($rawJson) === '') {
            throw new RuntimeException('Berkas kredensial Firebase Service Account tidak dapat dibaca.');
        }
        $decoded = json_decode($rawJson, true);

        if (!is_array($decoded) || empty($decoded['client_email']) || empty($decoded['private_key'])) {
            throw new RuntimeException('Format berkas kredensial Firebase Service Account tidak valid.');
        }

        return $decoded;
    }

    /**
     * Ambil Project ID dari config atau dari Service Account JSON.
     */
    public function getProjectId(?array $serviceAccount = null): string
    {
        $projectId = trim((string) config('firebase.project_id', ''));
        if ($projectId !== '') {
            return $projectId;
        }

        $sa = $serviceAccount ?? $this->resolveServiceAccount();
        $fromJson = trim((string) ($sa['project_id'] ?? ''));
        if ($fromJson === '') {
            throw new RuntimeException('Konfigurasi FIREBASE_PROJECT_ID tidak ditemukan.');
        }

        return $fromJson;
    }

    /**
     * Buat OAuth2 Access Token untuk FCM HTTP v1 API menggunakan RS256 JWT.
     */
    public function getAccessToken(): string
    {
        $sa = $this->resolveServiceAccount();
        $projectId = $this->getProjectId($sa);
        $cacheKey = self::CACHE_KEY_PREFIX . md5($projectId . '|' . $sa['client_email']);

        $cachedToken = Cache::get($cacheKey);
        if (is_string($cachedToken) && $cachedToken !== '') {
            return $cachedToken;
        }

        $now = time();
        $tokenUri = $sa['token_uri'] ?? 'https://oauth2.googleapis.com/token';

        $header = $this->base64UrlEncode(json_encode([
            'alg' => 'RS256',
            'typ' => 'JWT',
        ]));

        $claimSet = $this->base64UrlEncode(json_encode([
            'iss' => $sa['client_email'],
            'scope' => self::OAUTH_SCOPE,
            'aud' => $tokenUri,
            'iat' => $now,
            'exp' => $now + 3600,
        ]));

        $unsignedJwt = $header . '.' . $claimSet;
        $signature = '';

        $signed = openssl_sign($unsignedJwt, $signature, $sa['private_key'], OPENSSL_ALGO_SHA256);
        if (!$signed) {
            throw new RuntimeException('Gagal menandatangani assertion OAuth2 Firebase.');
        }

        $jwt = $unsignedJwt . '.' . $this->base64UrlEncode($signature);

        $response = Http::asForm()
            ->timeout(15)
            ->post($tokenUri, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ]);

        if (!$response->successful()) {
            Log::error('Gagal memperoleh OAuth2 access token dari Google untuk FCM.', [
                'status' => $response->status(),
            ]);
            throw new RuntimeException('Gagal mengautentikasi layanan Firebase Cloud Messaging (HTTP ' . $response->status() . ').');
        }

        $accessToken = (string) $response->json('access_token', '');
        $expiresIn = (int) $response->json('expires_in', 3600);

        if ($accessToken === '') {
            throw new RuntimeException('Respons OAuth2 Google tidak menyertakan access_token.');
        }

        Cache::put($cacheKey, $accessToken, now()->addSeconds(max(60, $expiresIn - 300)));

        return $accessToken;
    }

    /**
     * Kirim pesan FCM HTTP v1 ke satu token perangkat.
     *
     * @param string $token
     * @param array{title: string, body: string} $notification
     * @param array<string, mixed> $data
     * @return array{success: bool, invalid_token: bool, status?: int, error_code?: string}
     */
    public function sendToToken(string $token, array $notification, array $data = []): array
    {
        $sa = $this->resolveServiceAccount();
        $projectId = $this->getProjectId($sa);
        $accessToken = $this->getAccessToken();

        $endpoint = "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send";

        // FCM HTTP v1 mengharuskan seluruh nilai di dalam map "data" bertipe string
        $stringifiedData = [];
        foreach ($data as $key => $val) {
            if ($val === null) {
                continue;
            }
            $stringifiedData[(string) $key] = is_scalar($val)
                ? (string) $val
                : json_encode($val);
        }

        $targetUrl = $stringifiedData['url'] ?? '/';

        $payload = [
            'message' => [
                'token' => $token,
                'notification' => [
                    'title' => (string) ($notification['title'] ?? 'Notifikasi Baru'),
                    'body' => (string) ($notification['body'] ?? ''),
                ],
                'data' => $stringifiedData,
                'webpush' => [
                    'fcm_options' => [
                        'link' => $targetUrl,
                    ],
                ],
            ],
        ];

        $response = Http::withToken($accessToken)
            ->acceptJson()
            ->timeout(15)
            ->post($endpoint, $payload);

        if ($response->successful()) {
            FcmToken::where('token', $token)->update(['last_used_at' => now()]);
            return [
                'success' => true,
                'invalid_token' => false,
                'status' => $response->status(),
            ];
        }

        $status = $response->status();
        $errorBody = $response->json('error') ?? [];
        $errorStatus = (string) ($errorBody['status'] ?? '');
        $details = is_array($errorBody['details'] ?? null) ? $errorBody['details'] : [];

        $fcmErrorCode = $errorStatus;
        foreach ($details as $detail) {
            if (!empty($detail['errorCode'])) {
                $fcmErrorCode = (string) $detail['errorCode'];
                break;
            }
        }

        $isInvalidToken = in_array($fcmErrorCode, ['UNREGISTERED', 'INVALID_ARGUMENT'], true)
            || in_array($status, [404, 410], true);

        if ($isInvalidToken) {
            FcmToken::where('token', $token)->delete();
            Log::info('FCM token tidak valid / kedaluwarsa telah dihapus.', [
                'token_prefix' => substr($token, 0, 12) . '...',
                'error_code' => $fcmErrorCode,
            ]);
        } else {
            Log::warning('Pengiriman FCM gagal sementara.', [
                'token_prefix' => substr($token, 0, 12) . '...',
                'http_status' => $status,
                'error_code' => $fcmErrorCode,
            ]);
        }

        return [
            'success' => false,
            'invalid_token' => $isInvalidToken,
            'status' => $status,
            'error_code' => $fcmErrorCode,
        ];
    }

    /**
     * Kirim pesan FCM ke banyak token sekaligus (satu atau beberapa perangkat pengguna).
     *
     * @param iterable<string> $tokens
     * @param array{title: string, body: string} $notification
     * @param array<string, mixed> $data
     * @return array{sent: int, failed: int, removed: int}
     */
    public function sendToTokens(iterable $tokens, array $notification, array $data = []): array
    {
        $sent = 0;
        $failed = 0;
        $removed = 0;

        foreach ($tokens as $token) {
            $cleanToken = trim((string) $token);
            if ($cleanToken === '') {
                continue;
            }

            $result = $this->sendToToken($cleanToken, $notification, $data);
            if ($result['success']) {
                $sent++;
            } else {
                $failed++;
                if ($result['invalid_token']) {
                    $removed++;
                }
            }
        }

        return [
            'sent' => $sent,
            'failed' => $failed,
            'removed' => $removed,
        ];
    }

    private function base64UrlEncode(string $input): string
    {
        return rtrim(strtr(base64_encode($input), '+/', '-_'), '=');
    }
}
