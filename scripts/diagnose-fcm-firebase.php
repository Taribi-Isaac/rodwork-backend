<?php

/**
 * Safe FCM credential / token diagnostics for diagnose-fcm.sh.
 * Does NOT send any push notifications.
 */

declare(strict_types=1);

use App\Services\FirebaseNotificationService;
use App\Models\User;
use Kreait\Firebase\Factory;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$exit = 0;

echo "=== Firebase SDK init ===\n";
$svc = app(FirebaseNotificationService::class);
if (! $svc->isConfigured()) {
    echo "FAIL: Firebase is not configured (project_id / private_key / client_email).\n";
    $exit = 1;
} else {
    try {
        $factory = (new Factory)->withServiceAccount([
            'type' => 'service_account',
            'project_id' => (string) config('services.firebase.project_id'),
            'private_key' => str_replace('\\n', "\n", (string) config('services.firebase.private_key')),
            'client_email' => (string) config('services.firebase.client_email'),
        ]);
        $factory->createMessaging();
        echo "OK: Firebase Factory + Messaging client initialized (no send).\n";
        echo '    project_id='.config('services.firebase.project_id')."\n";
        echo '    client_email='.config('services.firebase.client_email')."\n";
    } catch (Throwable $e) {
        echo 'FAIL: Firebase SDK init error: '.$e->getMessage()."\n";
        $exit = 1;
    }
}

echo "\n=== FCM tokens ===\n";
$count = User::query()
    ->whereNotNull('fcm_token')
    ->where('fcm_token', '!=', '')
    ->count();
echo "Users with fcm_token: {$count}\n";

$recent = User::query()
    ->whereNotNull('fcm_token')
    ->where('fcm_token', '!=', '')
    ->orderByDesc('updated_at')
    ->limit(5)
    ->get(['id', 'phone', 'fcm_token', 'updated_at']);

if ($recent->isEmpty()) {
    echo "(none)\n";
} else {
    echo "Last 5 (masked):\n";
    foreach ($recent as $user) {
        $token = (string) $user->fcm_token;
        $masked = strlen($token) <= 8
            ? str_repeat('*', strlen($token))
            : substr($token, 0, 8).'...';
        $phone = (string) ($user->phone ?? '');
        $phoneMasked = strlen($phone) > 4
            ? substr($phone, 0, 4).'****'.substr($phone, -2)
            : '****';
        echo "  user_id={$user->id} phone={$phoneMasked} token={$masked} updated_at={$user->updated_at}\n";
    }
}

exit($exit);
