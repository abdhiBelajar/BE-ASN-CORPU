<?php

namespace App\Services;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class SsoKeycloakService
{
    public function isEnabled(): bool
    {
        return (bool) config('services.sso.enabled', true);
    }

    public function isConfigured(): bool
    {
        return $this->isEnabled()
            && $this->issuer() !== ''
            && $this->clientId() !== ''
            && $this->clientSecret() !== ''
            && $this->redirectUri() !== '';
    }

    public function issuer(): string
    {
        return rtrim((string) config('services.sso.issuer', ''), '/');
    }

    public function portalUrl(): string
    {
        return rtrim((string) config('services.sso.portal_url', ''), '/');
    }

    public function clientId(): string
    {
        return (string) config('services.sso.client_id', '');
    }

    public function clientSecret(): string
    {
        return (string) config('services.sso.client_secret', '');
    }

    public function redirectUri(): string
    {
        return (string) config('services.sso.redirect_uri', '');
    }

    public function scopes(): string
    {
        return trim((string) config('services.sso.scopes', 'openid profile email')) ?: 'openid profile email';
    }

    public function verifySsl(): bool
    {
        return (bool) config('services.sso.verify_ssl', true);
    }

    public function generateCodeChallenge(string $codeVerifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
    }

    public function buildAuthorizationUrl(string $state, string $codeChallenge): string
    {
        $query = http_build_query([
            'client_id' => $this->clientId(),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => $this->scopes(),
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
        ]);

        return $this->issuer() . '/protocol/openid-connect/auth?' . $query;
    }

    public function exchangeAuthorizationCode(string $code, string $codeVerifier): array
    {
        $response = Http::withOptions(['verify' => $this->verifySsl()])
            ->timeout(10)
            ->connectTimeout(5)
            ->asForm()
            ->post($this->issuer() . '/protocol/openid-connect/token', [
                'grant_type' => 'authorization_code',
                'client_id' => $this->clientId(),
                'client_secret' => $this->clientSecret(),
                'redirect_uri' => $this->redirectUri(),
                'code' => $code,
                'code_verifier' => $codeVerifier,
            ]);

        if (!$response->successful()) {
            throw new \RuntimeException('Gagal menukar authorization code ke server SSO (HTTP ' . $response->status() . ').');
        }

        $payload = $response->json();
        if (!is_array($payload) || empty($payload['access_token']) || empty($payload['id_token'])) {
            throw new \RuntimeException('Respons token dari server SSO tidak lengkap.');
        }

        return $payload;
    }

    public function getJwksKeys(bool $forceRefresh = false): array
    {
        $cacheKey = 'sso:keycloak:jwks:' . md5($this->issuer());

        if ($forceRefresh) {
            Cache::forget($cacheKey);
        }

        $jwks = Cache::remember($cacheKey, now()->addHour(), function () {
            $response = Http::withOptions(['verify' => $this->verifySsl()])
                ->timeout(10)
                ->connectTimeout(5)
                ->get($this->issuer() . '/protocol/openid-connect/certs');

            if (!$response->successful()) {
                throw new \RuntimeException('Gagal mengambil JWKS dari server SSO (HTTP ' . $response->status() . ').');
            }

            $json = $response->json();
            if (!is_array($json) || empty($json['keys'])) {
                throw new \RuntimeException('Data JWKS dari server SSO tidak valid.');
            }

            return $json;
        });

        return JWK::parseKeySet($jwks, 'RS256');
    }

    public function decodeAndVerifyJwt(string $jwt, ?string $expectedAudience = null): object
    {
        $kid = $this->extractJwtKid($jwt);
        $keys = $this->getJwksKeys(false);

        if ($kid !== null && !isset($keys[$kid])) {
            $keys = $this->getJwksKeys(true);
        }

        $claims = JWT::decode($jwt, $keys);

        $tokenIssuer = rtrim((string) ($claims->iss ?? ''), '/');
        if ($tokenIssuer === '' || $tokenIssuer !== $this->issuer()) {
            throw new \RuntimeException('Issuer token SSO tidak valid.');
        }

        if ($expectedAudience !== null && $expectedAudience !== '') {
            $rawAud = $claims->aud ?? null;
            $audiences = is_array($rawAud) ? $rawAud : (is_string($rawAud) ? [$rawAud] : []);
            if (!in_array($expectedAudience, $audiences, true)) {
                throw new \RuntimeException('Audience token SSO tidak sesuai.');
            }
        }

        return $claims;
    }

    public function verifyLogoutToken(string $logoutToken): array
    {
        $claims = $this->decodeAndVerifyJwt($logoutToken, $this->clientId());

        if (property_exists($claims, 'nonce')) {
            throw new \RuntimeException('Logout token tidak boleh mengandung klaim nonce.');
        }

        $events = $claims->events ?? null;
        $eventsArray = is_object($events) ? get_object_vars($events) : (is_array($events) ? $events : []);
        if (!array_key_exists('http://schemas.openid.net/event/backchannel-logout', $eventsArray)) {
            throw new \RuntimeException('Logout token tidak memiliki event backchannel-logout.');
        }

        $sub = trim((string) ($claims->sub ?? ''));
        $sid = trim((string) ($claims->sid ?? ''));

        if ($sub === '' && $sid === '') {
            throw new \RuntimeException('Logout token wajib memiliki klaim sub atau sid.');
        }

        return [
            'sub' => $sub !== '' ? $sub : null,
            'sid' => $sid !== '' ? $sid : null,
            'jti' => isset($claims->jti) ? (string) $claims->jti : null,
        ];
    }

    public function buildLocalLogoutUrl(): string
    {
        return $this->portalUrl() . '/layanan-berakhir?' . http_build_query([
            'app' => $this->clientId(),
        ]);
    }

    public function buildGlobalLogoutUrl(?string $idToken = null): string
    {
        $params = [
            'post_logout_redirect_uri' => $this->portalUrl() . '/login',
        ];

        if (!empty($idToken)) {
            $params['id_token_hint'] = $idToken;
        } elseif ($this->clientId() !== '') {
            $params['client_id'] = $this->clientId();
        }

        return $this->issuer() . '/protocol/openid-connect/logout?' . http_build_query($params);
    }

    protected function extractJwtKid(string $jwt): ?string
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }

        $padded = strtr($parts[0], '-_', '+/');
        $remainder = strlen($padded) % 4;
        if ($remainder > 0) {
            $padded .= str_repeat('=', 4 - $remainder);
        }

        $header = json_decode(base64_decode($padded), true);
        if (!is_array($header) || empty($header['kid'])) {
            return null;
        }

        return (string) $header['kid'];
    }
}
