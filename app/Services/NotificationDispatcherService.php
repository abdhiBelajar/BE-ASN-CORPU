<?php

namespace App\Services;

use App\Jobs\SendPushNotificationJob;
use App\Models\Pengguna;
use App\Models\UserNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class NotificationDispatcherService
{
    /**
     * Simpan In-App Notification ke database dan dispatch Web Push Notification via Queue.
     *
     * @param string $userId UUID pengguna penerima
     * @param string $type Jenis event (mis. module_approved, module_rejected, course_published, certificate_issued)
     * @param string $title Judul notifikasi
     * @param string $body Isi pesan notifikasi
     * @param array<string, mixed> $extraData Data navigasi tambahan (module_id, pembelajaran_id, url, route, dll.)
     * @param string|null $dedupKey Kunci opsional untuk mencegah duplikasi pengiriman dalam jendela waktu singkat
     */
    public static function sendToUser(
        string $userId,
        string $type,
        string $title,
        string $body,
        array $extraData = [],
        ?string $dedupKey = null
    ): ?UserNotification {
        if (trim($userId) === '') {
            return null;
        }

        try {
            if ($dedupKey) {
                $cacheKey = 'notif_dedup_' . md5($userId . '|' . $type . '|' . $dedupKey);
                if (!Cache::add($cacheKey, true, now()->addSeconds(15))) {
                    return null;
                }
            }

            if (!Schema::hasTable('notifications')) {
                return null;
            }

            $notificationId = (string) Str::uuid();
            $payloadData = array_merge($extraData, [
                'type' => $type,
                'title' => $title,
                'body' => $body,
                'notification_id' => $notificationId,
            ]);

            $record = UserNotification::create([
                'id' => $notificationId,
                'type' => $type,
                'notifiable_type' => Pengguna::class,
                'notifiable_id' => $userId,
                'data' => $payloadData,
                'read_at' => null,
            ]);

            SendPushNotificationJob::dispatch(
                $userId,
                [
                    'title' => $title,
                    'body' => $body,
                ],
                $payloadData
            );

            return $record;
        } catch (Throwable $e) {
            Log::warning('Gagal menjadwalkan notifikasi pengguna.', [
                'user_id' => $userId,
                'type' => $type,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Kirim notifikasi ke banyak pengguna sekaligus (unik per user_id).
     *
     * @param iterable<string> $userIds
     * @param string $type
     * @param string $title
     * @param string $body
     * @param array<string, mixed> $extraData
     * @param string|null $dedupKey
     */
    public static function sendToUsers(
        iterable $userIds,
        string $type,
        string $title,
        string $body,
        array $extraData = [],
        ?string $dedupKey = null
    ): void {
        $uniqueIds = collect($userIds)
            ->map(fn ($id) => trim((string) $id))
            ->filter()
            ->unique()
            ->values();

        foreach ($uniqueIds as $uid) {
            self::sendToUser($uid, $type, $title, $body, $extraData, $dedupKey);
        }
    }
}

