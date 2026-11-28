<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Messaging\AndroidConfig;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification;

/**
 * FCM v1 notification sender.
 */
class FirebaseNotificationService
{
    public const ANDROID_ICON = 'ic_notification';

    public const ANDROID_COLOR = '#03FEFE'; // Rodwork brand cyan

    /**
     * @param  array<string, mixed>  $data
     */
    public function send(int $userId, string $title, string $body, array $data = []): bool
    {
        $user = User::query()->find($userId);
        $token = $user?->fcm_token;

        if (! is_string($token) || $token === '') {
            Log::info('FCM skip: user has no fcm_token', ['user_id' => $userId]);

            return false;
        }

        if (! $this->isConfigured()) {
            Log::warning('FCM skip: Firebase is not configured', ['user_id' => $userId]);

            return false;
        }

        try {
            $factory = (new Factory)
                ->withServiceAccount([
                    'type' => 'service_account',
                    'project_id' => (string) config('services.firebase.project_id'),
                    'private_key' => str_replace('\\n', "\n", (string) config('services.firebase.private_key')),
                    'client_email' => (string) config('services.firebase.client_email'),
                ]);

            $messaging = $factory->createMessaging();

            $stringData = [];
            foreach ($data as $key => $value) {
                $stringData[(string) $key] = is_scalar($value) || $value === null
                    ? (string) $value
                    : json_encode($value, JSON_THROW_ON_ERROR);
            }

            $message = CloudMessage::new()
                ->toToken($token)
                ->withNotification(Notification::create($title, $body))
                ->withData($stringData)
                ->withAndroidConfig(AndroidConfig::fromArray([
                    'priority' => 'high',
                    'notification' => [
                        'icon' => self::ANDROID_ICON,
                        'color' => self::ANDROID_COLOR,
                        'channel_id' => 'rodwork_calls',
                    ],
                ]));

            $messaging->send($message);

            return true;
        } catch (\Throwable $e) {
            Log::warning('FCM send failed', [
                'user_id' => $userId,
                'message' => $e->getMessage(),
            ]);

            return false;
        }
    }

    public function isConfigured(): bool
    {
        return filled(config('services.firebase.project_id'))
            && filled(config('services.firebase.private_key'))
            && filled(config('services.firebase.client_email'));
    }
}
