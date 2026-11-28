<?php

namespace App\Console\Commands;

use App\Jobs\SendPushNotificationJob;
use App\Models\ProviderAvailability;
use App\Models\ProviderLocationObservation;
use App\Models\ProviderProfile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class RemindAvailability extends Command
{
    protected $signature = 'rodwork:remind-availability';

    protected $description = 'Remind available providers whose GPS pings have gone stale.';

    public const STALE_MINUTES = 20;

    public const REMINDER_COOLDOWN_MINUTES = 60;

    public function handle(): int
    {
        $staleBefore = now()->subMinutes(self::STALE_MINUTES);
        $cooldownBefore = now()->subMinutes(self::REMINDER_COOLDOWN_MINUTES);

        $availableProviderIds = ProviderAvailability::query()
            ->where('is_available', true)
            ->pluck('provider_id');

        if ($availableProviderIds->isEmpty()) {
            $this->info('Reminders sent: 0');

            return self::SUCCESS;
        }

        $profiles = ProviderProfile::query()
            ->whereIn('id', $availableProviderIds)
            ->where('is_discoverable', true)
            ->where('onboarding_state', ProviderProfile::STATE_DISCOVERABLE)
            ->where(function ($q) use ($cooldownBefore) {
                $q->whereNull('last_availability_reminder_at')
                    ->orWhere('last_availability_reminder_at', '<=', $cooldownBefore);
            })
            ->get();

        $sent = 0;

        foreach ($profiles as $profile) {
            $latest = ProviderLocationObservation::query()
                ->where('provider_id', $profile->id)
                ->orderByDesc('captured_at')
                ->orderByDesc('id')
                ->first();

            $isStale = $latest === null || $latest->captured_at->lt($staleBefore);
            if (! $isStale) {
                continue;
            }

            try {
                DB::transaction(function () use ($profile, &$sent) {
                    /** @var ProviderProfile $locked */
                    $locked = ProviderProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();

                    $cooldownBefore = now()->subMinutes(self::REMINDER_COOLDOWN_MINUTES);
                    if ($locked->last_availability_reminder_at !== null
                        && $locked->last_availability_reminder_at->gt($cooldownBefore)
                    ) {
                        return;
                    }

                    $locked->forceFill(['last_availability_reminder_at' => now()])->save();

                    SendPushNotificationJob::dispatch(
                        (int) $locked->user_id,
                        'Stay discoverable',
                        "Your availability is on, but we haven't heard from you. Open Rodwork to refresh your location.",
                        [
                            'type' => 'availability_reminder',
                            'provider_id' => (int) $locked->id,
                        ],
                    );

                    $sent++;
                });
            } catch (Throwable $e) {
                Log::warning('Availability reminder failed', [
                    'provider_id' => $profile->id,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $this->info("Reminders sent: {$sent}");

        return self::SUCCESS;
    }
}
