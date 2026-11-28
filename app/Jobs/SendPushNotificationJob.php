<?php

namespace App\Jobs;

use App\Services\FirebaseNotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendPushNotificationJob implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array<string, scalar|null>  $data
     */
    public function __construct(
        public readonly int $userId,
        public readonly string $title,
        public readonly string $body,
        public readonly array $data = [],
    ) {}

    public function handle(FirebaseNotificationService $notifications): void
    {
        try {
            $notifications->send($this->userId, $this->title, $this->body, $this->data);
        } catch (Throwable $e) {
            Log::warning('SendPushNotificationJob failed', [
                'user_id' => $this->userId,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
