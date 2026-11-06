<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FcmToken;
use Illuminate\Http\Request;

class FcmTokenController extends Controller
{
    /**
     * POST /api/fcm-tokens
     * Mendaftarkan atau memperbarui FCM registration token milik pengguna aktif.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'min:20', 'max:512'],
            'device_type' => ['nullable', 'string', 'in:web,android,ios'],
            'device_name' => ['nullable', 'string', 'max:191'],
        ]);

        $user = $request->user();
        $tokenString = trim($validated['token']);
        $deviceType = $validated['device_type'] ?? 'web';
        $deviceName = $validated['device_name'] ?? substr((string) $request->userAgent(), 0, 191);

        // Upsert berdasarkan token unik: jika perangkat berganti akun pada browser yang sama,
        // kepemilikan token diperbarui secara aman ke pengguna yang sedang terautentikasi.
        $fcmToken = FcmToken::updateOrCreate(
            ['token' => $tokenString],
            [
                'user_id' => $user->pengguna_id,
                'device_type' => $deviceType,
                'device_name' => $deviceName,
                'last_used_at' => now(),
            ]
        );

        return response()->json([
            'message' => 'FCM token berhasil disimpan.',
            'data' => [
                'id' => $fcmToken->id,
                'device_type' => $fcmToken->device_type,
                'last_used_at' => $fcmToken->last_used_at,
            ],
        ]);
    }

    /**
     * DELETE /api/fcm-tokens/current
     * Menghapus FCM token perangkat saat ini (mis. saat logout).
     */
    public function destroyCurrent(Request $request)
    {
        $validated = $request->validate([
            'token' => ['nullable', 'string', 'max:512'],
        ]);

        $user = $request->user();
        $tokenString = trim((string) ($validated['token'] ?? $request->header('X-FCM-Token', '')));

        if ($tokenString !== '') {
            FcmToken::where('user_id', $user->pengguna_id)
                ->where('token', $tokenString)
                ->delete();
        }

        return response()->json([
            'message' => 'FCM token perangkat saat ini berhasil dihapus.',
        ]);
    }

    /**
     * DELETE /api/fcm-tokens
     * Menghapus token tertentu milik pengguna yang sedang login.
     */
    public function destroy(Request $request)
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:512'],
        ]);

        $user = $request->user();

        FcmToken::where('user_id', $user->pengguna_id)
            ->where('token', trim($validated['token']))
            ->delete();

        return response()->json([
            'message' => 'FCM token berhasil dihapus.',
        ]);
    }
}

