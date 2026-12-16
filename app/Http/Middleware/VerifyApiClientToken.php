<?php

namespace App\Http\Middleware;

use App\Models\ApiClient;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyApiClientToken
{
    /**
     * Validasi Bearer token aplikasi client beserta status dan scope yang dibutuhkan.
     */
    public function handle(Request $request, Closure $next, string ...$requiredScopes): Response
    {
        $plainToken = trim((string) $request->bearerToken());
        if ($plainToken === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'Token API tidak ditemukan pada header Authorization Bearer.',
            ], 401);
        }

        $tokenHash = ApiClient::hashToken($plainToken);
        $client = ApiClient::where('token_hash', $tokenHash)->first();

        if (!$client || !hash_equals((string) $client->token_hash, $tokenHash)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Token API tidak valid.',
            ], 401);
        }

        if (!$client->isActive()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Akses aplikasi client sedang dinonaktifkan oleh Administrator Sistem.',
            ], 403);
        }

        if (!empty($requiredScopes) && !$client->hasAnyScope($requiredScopes)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Token API tidak memiliki hak akses (scope) untuk endpoint ini.',
                'required_scopes' => array_values($requiredScopes),
            ], 403);
        }

        $now = now();
        if (is_null($client->terakhir_digunakan_pada) || $client->terakhir_digunakan_pada->lt($now->copy()->subMinute())) {
            ApiClient::where('client_id', $client->client_id)->update([
                'terakhir_digunakan_pada' => $now,
            ]);
            $client->terakhir_digunakan_pada = $now;
        }

        $request->attributes->set('api_client', $client);

        return $next($request);
    }
}
