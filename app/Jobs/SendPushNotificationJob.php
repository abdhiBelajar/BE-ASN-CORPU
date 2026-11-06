<?php

namespace App\Jobs;

use App\Models\FcmToken;
use App\Services\FirebaseMessagingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendPushNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Jumlah percobaan maksimal jika terjadi gangguan jaringan sementara.
     */
    public int $tries = 3;

    /**
     * Jeda antar percobaan ulang (detik).
     */
    public array $backoff = [10, 30, 60];

    /**
     * Batas waktu eksekusi job (detik).
     */
    public int $timeout = 30;

    public string $userId;
    public array $notification;
    public array $data;

    /**
     * @param string $userId UUID pengguna penerima
     * @param array{title: string, body: string} $notification
     * @param array<string, mixed> $data
     */
    public function __construct(string $userId, array $notification, array $data = [])
    {
        $this->userId = $userId;
        $this->notification = $notification;
        $this->data = $data;
        $this->afterCommit();
    }

    /**
     * Execute the job.
     */
    public function handle(FirebaseMessagingService $messagingService): void
    {
        $tokens = FcmToken::where('user_id', $this->userId)
            ->pluck('token')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($tokens)) {
            return;
        }

        try {
            $messagingService->sendToTokens($tokens, $this->notification, $this->data);
        } catch (Throwable $e) {
            Log::error('Gagal memproses SendPushNotificationJob.', [
                'user_id' => $this->userId,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }
}

