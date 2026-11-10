<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserNotification;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    /**
     * GET /api/notifications
     * Daftar notifikasi milik pengguna yang sedang login.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $perPage = min(50, max(5, (int) $request->query('per_page', 15)));

        $paginator = UserNotification::where('notifiable_id', $user->pengguna_id)
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);

        $unreadCount = UserNotification::where('notifiable_id', $user->pengguna_id)
            ->whereNull('read_at')
            ->count();

        $items = collect($paginator->items())->map(function (UserNotification $n) {
            $payload = is_array($n->data) ? $n->data : [];
            return [
                'id' => $n->id,
                'type' => $payload['type'] ?? $n->type,
                'title' => $payload['title'] ?? 'Notifikasi',
                'body' => $payload['body'] ?? '',
                'data' => $payload,
                'read_at' => $n->read_at ? $n->read_at->toIso8601String() : null,
                'created_at' => $n->created_at ? $n->created_at->toIso8601String() : null,
            ];
        })->values();

        return response()->json([
            'data' => $items,
            'meta' => [
                'unread_count' => $unreadCount,
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * GET /api/notifications/unread-count
     * Jumlah notifikasi yang belum dibaca milik pengguna.
     */
    public function unreadCount(Request $request)
    {
        $user = $request->user();

        $unreadCount = UserNotification::where('notifiable_id', $user->pengguna_id)
            ->whereNull('read_at')
            ->count();

        return response()->json([
            'data' => [
                'unread_count' => $unreadCount,
            ],
            'meta' => [
                'unread_count' => $unreadCount,
            ],
        ]);
    }

    /**
     * PATCH /api/notifications/{id}/read
     * Tandai satu notifikasi milik pengguna sebagai sudah dibaca.
     */
    public function markAsRead(Request $request, string $id)
    {
        $user = $request->user();

        $notification = UserNotification::where('notifiable_id', $user->pengguna_id)
            ->where('id', $id)
            ->firstOrFail();

        if (is_null($notification->read_at)) {
            $notification->update(['read_at' => now()]);
        }

        $unreadCount = UserNotification::where('notifiable_id', $user->pengguna_id)
            ->whereNull('read_at')
            ->count();

        return response()->json([
            'message' => 'Notifikasi ditandai sudah dibaca.',
            'data' => [
                'id' => $notification->id,
                'read_at' => $notification->read_at?->toIso8601String(),
            ],
            'meta' => [
                'unread_count' => $unreadCount,
            ],
        ]);
    }

    /**
     * PATCH /api/notifications/read-all
     * Tandai seluruh notifikasi milik pengguna sebagai sudah dibaca.
     */
    public function markAllAsRead(Request $request)
    {
        $user = $request->user();

        UserNotification::where('notifiable_id', $user->pengguna_id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json([
            'message' => 'Semua notifikasi ditandai sudah dibaca.',
            'meta' => [
                'unread_count' => 0,
            ],
        ]);
    }

    /**
     * DELETE /api/notifications/{id}
     * Hapus satu notifikasi milik pengguna.
     */
    public function destroy(Request $request, string $id)
    {
        $user = $request->user();

        $notification = UserNotification::where('notifiable_id', $user->pengguna_id)
            ->where('id', $id)
            ->firstOrFail();

        $notification->delete();

        $unreadCount = UserNotification::where('notifiable_id', $user->pengguna_id)
            ->whereNull('read_at')
            ->count();

        return response()->json([
            'message' => 'Notifikasi berhasil dihapus.',
            'data' => [
                'id' => $id,
            ],
            'meta' => [
                'unread_count' => $unreadCount,
            ],
        ]);
    }

    /**
     * DELETE /api/notifications/clear-all
     * Hapus seluruh notifikasi milik pengguna.
     */
    public function destroyAll(Request $request)
    {
        $user = $request->user();

        UserNotification::where('notifiable_id', $user->pengguna_id)
            ->delete();

        return response()->json([
            'message' => 'Semua notifikasi berhasil dihapus.',
            'meta' => [
                'unread_count' => 0,
            ],
        ]);
    }
}

