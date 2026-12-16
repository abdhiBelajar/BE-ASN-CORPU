<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->encryptCookies(except: [
            'device_session_id',
            'cert_session_id',
        ]);
        $middleware->alias([
            'role' => \App\Http\Middleware\CheckRole::class,
            'account_active' => \App\Http\Middleware\EnsureAccountIsActive::class,
            'api_client' => \App\Http\Middleware\VerifyApiClientToken::class,
        ]);
        $middleware->redirectGuestsTo(function (\Illuminate\Http\Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return null;
            }
            return null;
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (\Illuminate\Auth\AuthenticationException $e, \Illuminate\Http\Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => 'Unauthenticated.'
                ], 401);
            }
        });

        // Defensive database error shielding for API (Keamanan Database: Mencegah kebocoran skema SQL di API)
        $exceptions->render(function (\Illuminate\Database\QueryException $e, \Illuminate\Http\Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                if (!config('app.debug')) {
                    \Illuminate\Support\Facades\Log::error('Database Error: ' . $e->getMessage());
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Terjadi kendala pada pemrosesan basis data sistem. Permintaan tidak dapat dilanjutkan.'
                    ], 500);
                }
            }
        });
    })->create();
