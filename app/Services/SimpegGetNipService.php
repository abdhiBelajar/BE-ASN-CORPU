<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SimpegGetNipService
{
    public const CACHE_KEY = 'simpeg_lite_access_token';
    public const IP_CACHE_KEY_PREFIX = 'simpeg_lite_resolved_ip_';

    // Token SIMPEG berlaku 60 menit; simpan 55 menit agar tidak kedaluwarsa di tengah request.
    public const CACHE_TTL_SECONDS = 3300;
    public const IP_CACHE_TTL_SECONDS = 1800;

    public function getByNip(string $nip, bool $includeName = false): array
    {
        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'code' => 'NOT_CONFIGURED',
                'http_status' => 503,
                'message' => 'Konfigurasi API SIMPEG belum lengkap.',
            ];
        }

        $baseUrl = $this->baseUrl();

        try {
            $token = $this->resolveToken();
            if ($token === null) {
                return [
                    'success' => false,
                    'code' => 'AUTH_FAILED',
                    'http_status' => 502,
                    'message' => 'Gagal mendapatkan token autentikasi dari server SIMPEG.',
                ];
            }

            $response = $this->requestDataPns($baseUrl, $token, $nip);

            if ($response->status() === 401) {
                Cache::forget(self::CACHE_KEY);
                $freshToken = $this->fetchFreshToken();
                if ($freshToken === null) {
                    return [
                        'success' => false,
                        'code' => 'AUTH_FAILED',
                        'http_status' => 502,
                        'message' => 'Gagal memperbarui token autentikasi server SIMPEG.',
                    ];
                }

                $response = $this->requestDataPns($baseUrl, $freshToken, $nip);
            }

            if ($response->successful()) {
                $payload = $response->json();
                $isSuccess = is_array($payload) && ($payload['success'] ?? false) === true;
                $data = is_array($payload) && isset($payload['data']) && is_array($payload['data'])
                    ? $payload['data']
                    : null;

                if ($isSuccess && !empty($data)) {
                    return [
                        'success' => true,
                        'http_status' => 200,
                        'source' => 'simpeg',
                        'data' => $this->normalizePayload($data, $nip, $includeName),
                    ];
                }

                return [
                    'success' => false,
                    'code' => 'NOT_FOUND',
                    'http_status' => 404,
                    'message' => $this->extractMessage($payload, 'Data NIP tidak ditemukan di SIMPEG.'),
                ];
            }

            if ($response->status() === 404) {
                return [
                    'success' => false,
                    'code' => 'NOT_FOUND',
                    'http_status' => 404,
                    'message' => $this->extractMessage($response->json(), 'Data NIP tidak ditemukan di SIMPEG.'),
                ];
            }

            Log::warning('API SIMPEG api_lite mengembalikan status HTTP tidak sukses.', [
                'nip' => $nip,
                'status' => $response->status(),
            ]);

            return [
                'success' => false,
                'code' => 'UPSTREAM_ERROR',
                'http_status' => 502,
                'message' => 'Server SIMPEG mengembalikan respons yang tidak dapat diproses.',
            ];
        } catch (\Throwable $e) {
            Log::warning('Koneksi ke API SIMPEG api_lite gagal atau timeout.', [
                'nip' => $nip,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'code' => 'UNREACHABLE',
                'http_status' => 502,
                'message' => 'Server SIMPEG tidak dapat dijangkau atau koneksi timeout.',
            ];
        }
    }

    public function checkConnection(): array
    {
        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'code' => 'NOT_CONFIGURED',
                'http_status' => 503,
                'message' => 'Konfigurasi API SIMPEG belum lengkap.',
            ];
        }

        try {
            $token = $this->fetchFreshToken();
            if ($token === null) {
                return [
                    'success' => false,
                    'code' => 'AUTH_FAILED',
                    'http_status' => 502,
                    'message' => 'Autentikasi ke server SIMPEG gagal.',
                ];
            }

            return [
                'success' => true,
                'http_status' => 200,
                'message' => 'Koneksi dan autentikasi ke server SIMPEG berhasil.',
            ];
        } catch (\Throwable $e) {
            Log::warning('Uji koneksi API SIMPEG api_lite gagal.', [
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'code' => 'UNREACHABLE',
                'http_status' => 502,
                'message' => 'Server SIMPEG tidak dapat dijangkau atau koneksi timeout.',
            ];
        }
    }

    protected function isConfigured(): bool
    {
        return (bool) config('services.simpeg_lite.enabled', true)
            && $this->baseUrl() !== ''
            && trim((string) config('services.simpeg_lite.client_id', '')) !== ''
            && trim((string) config('services.simpeg_lite.client_secret', '')) !== '';
    }

    protected function baseUrl(): string
    {
        return rtrim(trim((string) config('services.simpeg_lite.base_url', '')), '/');
    }

    protected function resolveToken(): ?string
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_string($cached) && trim($cached) !== '') {
            return trim($cached);
        }

        return $this->fetchFreshToken();
    }

    protected function fetchFreshToken(): ?string
    {
        $response = $this->executeWithDnsFallback(fn () => $this->buildHttpClient()
            ->asForm()
            ->post($this->baseUrl() . '/generate_token', [
                'client_id' => trim((string) config('services.simpeg_lite.client_id', '')),
                'client_secret' => trim((string) config('services.simpeg_lite.client_secret', '')),
            ]));

        if (!$response->successful()) {
            Log::warning('Gagal memperoleh token dari API SIMPEG api_lite.', [
                'status' => $response->status(),
            ]);
            return null;
        }

        $token = $response->json('access_token')
            ?? $response->json('data.access_token')
            ?? $response->json('token');

        if (!is_string($token) || trim($token) === '') {
            Log::warning('Respons generate_token SIMPEG tidak memuat access_token.');
            return null;
        }

        $cleanToken = trim($token);
        Cache::put(self::CACHE_KEY, $cleanToken, self::CACHE_TTL_SECONDS);

        return $cleanToken;
    }

    protected function requestDataPns(string $baseUrl, string $token, string $nip): Response
    {
        return $this->executeWithDnsFallback(fn () => $this->buildHttpClient()
            ->withToken($token)
            ->get($baseUrl . '/get_data_pns/' . rawurlencode($nip)));
    }

    protected function executeWithDnsFallback(callable $requestCallback): Response
    {
        $usedCachedIp = $this->getCachedResolvedIp() !== null;

        try {
            $response = $requestCallback();
            $this->rememberResolvedIp($response);
            return $response;
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            if ($usedCachedIp) {
                $this->forgetCachedResolvedIp();
                $response = $requestCallback();
                $this->rememberResolvedIp($response);
                return $response;
            }

            throw $e;
        }
    }

    protected function buildHttpClient(): PendingRequest
    {
        $connectTimeout = max((int) config('services.simpeg_lite.connect_timeout', 15), 1);
        $timeout = max((int) config('services.simpeg_lite.timeout', 20), 1);

        $client = Http::acceptJson()
            ->connectTimeout($connectTimeout)
            ->timeout($timeout);

        $options = [];

        if (config('services.simpeg_lite.force_ipv4', true)) {
            $options['force_ip_resolve'] = 'v4';
        }

        // Pakai IP hasil resolusi sebelumnya agar permintaan berikutnya tidak terhambat DNS lambat.
        $resolveEntry = $this->buildCurlResolveEntry();
        if ($resolveEntry !== null && defined('CURLOPT_RESOLVE')) {
            $options['curl'] = [CURLOPT_RESOLVE => [$resolveEntry]];
        }

        if (!empty($options)) {
            $client = $client->withOptions($options);
        }

        if (!config('services.simpeg_lite.verify_ssl', true)) {
            $client = $client->withoutVerifying();
        }

        return $client;
    }

    protected function buildCurlResolveEntry(): ?string
    {
        $parts = parse_url($this->baseUrl());
        $host = is_array($parts) ? ($parts['host'] ?? '') : '';
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP)) {
            return null;
        }

        $configuredIp = trim((string) config('services.simpeg_lite.resolve_ip', ''));
        $ip = filter_var($configuredIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            ? $configuredIp
            : $this->getCachedResolvedIp();

        if ($ip === null) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $port = (int) ($parts['port'] ?? ($scheme === 'http' ? 80 : 443));

        return "{$host}:{$port}:{$ip}";
    }

    protected function resolvedIpCacheKey(): ?string
    {
        $host = parse_url($this->baseUrl(), PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }

        return self::IP_CACHE_KEY_PREFIX . strtolower($host);
    }

    protected function getCachedResolvedIp(): ?string
    {
        $key = $this->resolvedIpCacheKey();
        if ($key === null) {
            return null;
        }

        $cached = Cache::get($key);
        if (is_string($cached) && filter_var($cached, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $cached;
        }

        return null;
    }

    protected function rememberResolvedIp(Response $response): void
    {
        $key = $this->resolvedIpCacheKey();
        if ($key === null) {
            return;
        }

        $stats = $response->handlerStats();
        $primaryIp = is_array($stats) ? ($stats['primary_ip'] ?? null) : null;
        if (is_string($primaryIp) && filter_var($primaryIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            Cache::put($key, $primaryIp, self::IP_CACHE_TTL_SECONDS);
        }
    }

    protected function forgetCachedResolvedIp(): void
    {
        $key = $this->resolvedIpCacheKey();
        if ($key !== null) {
            Cache::forget($key);
        }
    }

    /**
     * Hapus gelar belakang (mulai dari tanda koma pertama) dan gelar depan umum agar nama tersimpan tanpa gelar.
     */
    public static function stripNamaGelar(?string $rawName): ?string
    {
        if ($rawName === null) {
            return null;
        }

        $trimmed = trim((string) preg_replace('/\s+/', ' ', $rawName));
        if ($trimmed === '') {
            return null;
        }

        $parts = explode(',', $trimmed);
        $clean = self::stripLeadingTitles($parts[0]);

        if ($clean === '' && isset($parts[1])) {
            $clean = self::stripLeadingTitles($parts[1]);
        }

        if ($clean === '') {
            return null;
        }

        return mb_substr($clean, 0, 200);
    }

    protected static function stripLeadingTitles(string $segment): string
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', $segment));
        // Hanya hapus gelar depan baku yang diakhiri titik agar awalan nama Bali (I, Ni, Ida, Dewa) tetap utuh.
        $clean = (string) preg_replace(
            '/^(?:(?:Prof|Dr|Drs|Dra|Ir|dr|drg|drh|Ns|Apt|KH|K\.H|H|Hj)\.(?:\s+|$))+/iu',
            '',
            $clean
        );

        return trim($clean, " \t\n\r\0\x0B,.");
    }

    protected function normalizePayload(array $data, string $fallbackNip, bool $includeName = false): array
    {
        $jabatan = trim((string) ($data['jabatan'] ?? ''));
        $unitKerjaRaw = trim((string) ($data['unit_kerja'] ?? ''));
        $subUnitKerjaRaw = trim((string) ($data['sub_unit_kerja'] ?? ''));
        $unitKerjaSource = $unitKerjaRaw !== '' ? $unitKerjaRaw : $subUnitKerjaRaw;
        $rawName = $data['nama'] ?? $data['nama_lengkap'] ?? null;

        // Selalu kembalikan nama_lengkap bersih tanpa gelar agar Edit dan Tambah Pengguna konsisten.
        $normalized = [
            'nip' => trim((string) ($data['nip'] ?? $fallbackNip)) ?: $fallbackNip,
            'nama_lengkap' => is_scalar($rawName)
                ? self::stripNamaGelar((string) $rawName)
                : null,
            'jabatan' => $jabatan !== '' ? mb_substr($jabatan, 0, 150) : null,
            'rumpun_jabatan' => PenggunaProvisioningService::normalizeRumpunJabatan(
                isset($data['rumpun_jabatan']) ? (string) $data['rumpun_jabatan'] : null
            ),
            'unit_kerja' => $unitKerjaSource !== '' ? mb_substr($unitKerjaSource, 0, 200) : null,
            'pangkat' => $this->nullableTrimmed($data['pangkat'] ?? null),
            'golongan' => $this->nullableTrimmed($data['golongan'] ?? null),
            'sub_unit_kerja' => $this->nullableTrimmed($data['sub_unit_kerja'] ?? null),
            'eselon' => $this->nullableTrimmed($data['eselon'] ?? null),
            'status' => $this->nullableTrimmed($data['status'] ?? null),
        ];

        if ($includeName) {
            $rawEmail = strtolower(trim((string) ($data['email'] ?? '')));
            $normalized['email'] = ($rawEmail !== '' && filter_var($rawEmail, FILTER_VALIDATE_EMAIL))
                ? $rawEmail
                : null;
        }

        return $normalized;
    }

    protected function nullableTrimmed(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $trimmed = trim((string) $value);
        return $trimmed !== '' ? $trimmed : null;
    }

    protected function extractMessage(mixed $payload, string $fallback): string
    {
        if (is_array($payload) && is_string($payload['message'] ?? null) && trim($payload['message']) !== '') {
            return trim($payload['message']);
        }

        return $fallback;
    }
}
