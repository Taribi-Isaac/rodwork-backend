<?php

namespace App\Console\Commands;

use App\Models\FeaturedPromotion;
use App\Models\ProviderProfile;
use App\Services\AuditLogger;
use Illuminate\Console\Command;

class ExpireSubscriptions extends Command
{
    protected $signature = 'rodwork:expire-subscriptions {--dry-run : Report counts without mutating}';

    protected $description = 'Expire premium flags and featured promotions past their end dates';

    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $now = now();

        $premiumQuery = ProviderProfile::query()
            ->where('is_premium', true)
            ->whereNotNull('premium_expires_at')
            ->where('premium_expires_at', '<', $now);

        $premiumCount = (clone $premiumQuery)->count();

        $promoQuery = FeaturedPromotion::query()
            ->where('status', FeaturedPromotion::STATUS_ACTIVE)
            ->where('ends_at', '<', $now);

        $promoCount = (clone $promoQuery)->count();

        $this->info(
            ($dryRun ? '[dry-run] ' : '').
            "premium_expired={$premiumCount} promotions_expired={$promoCount}"
        );

        if ($dryRun) {
            return self::SUCCESS;
        }

        $premiumQuery->orderBy('id')->chunkById(100, function ($profiles) {
            foreach ($profiles as $profile) {
                /** @var ProviderProfile $profile */
                $profile->forceFill(['is_premium' => false])->save();
                $this->auditLogger->write(
                    actorUserId: null,
                    action: 'premium_expired',
                    targetType: $profile,
                    targetId: $profile->id,
                    reason: 'scheduled_expiry',
                    metadata: [
                        'premium_expires_at' => optional($profile->premium_expires_at)?->toIso8601String(),
                    ],
                );
            }
        });

        $promoQuery->update(['status' => FeaturedPromotion::STATUS_EXPIRED]);

        return self::SUCCESS;
    }
}
