<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountIsActive
{
    /**
     * Memastikan akun yang memiliki token aktif tidak berstatus nonaktif.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && isset($user->status) && $user->status !== 'aktif') {
            $user->tokens()->delete(); // Cabut seluruh token seketika
            return response()->json([
                'status' => 'error',
                'error_type' => 'account_inactive',
                'message' => 'Akun Anda sedang dinonaktifkan oleh Administrator BKPSDM. Akses ditolak.'
            ], 403);
        }

        return $next($request);
    }
}

