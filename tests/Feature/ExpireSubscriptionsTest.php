<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\FeaturedPromotion;
use App\Models\ProviderProfile;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class ExpireSubscriptionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_expires_premium_when_premium_expires_at_is_past(): void
    {
        $user = User::factory()->create();
        $expired = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'is_premium' => true,
            'premium_expires_at' => now()->subHour(),
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
        ]);
        $activeUser = User::factory()->create();
        $stillActive = ProviderProfile::factory()->create([
            'user_id' => $activeUser->id,
            'is_premium' => true,
            'premium_expires_at' => now()->addDays(7),
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
        ]);

        Artisan::call('rodwork:expire-subscriptions');

        $this->assertFalse((bool) $expired->fresh()->is_premium);
        $this->assertTrue((bool) $stillActive->fresh()->is_premium);
        $this->assertTrue(
            AuditEvent::query()
                ->where('action', 'premium_expired')
                ->where('target_id', $expired->id)
                ->exists()
        );
        $this->assertFalse(
            AuditEvent::query()
                ->where('action', 'premium_expired')
                ->where('target_id', $stillActive->id)
                ->exists()
        );
    }

    public function test_expires_active_promotions_past_ends_at(): void
    {
        $user = User::factory()->create();
        $provider = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
        ]);

        $txExpired = Transaction::query()->create([
            'user_id' => $user->id,
            'reference' => 'RW_EXPIRE_PROMO_1',
            'amount' => 1000,
            'currency' => 'NGN',
            'status' => Transaction::STATUS_SUCCESS,
            'purpose' => Transaction::PURPOSE_PROMOTION,
        ]);
        $txActive = Transaction::query()->create([
            'user_id' => $user->id,
            'reference' => 'RW_EXPIRE_PROMO_2',
            'amount' => 1000,
            'currency' => 'NGN',
            'status' => Transaction::STATUS_SUCCESS,
            'purpose' => Transaction::PURPOSE_PROMOTION,
        ]);

        $expiredPromo = FeaturedPromotion::query()->create([
            'provider_id' => $provider->id,
            'service_category_id' => null,
            'starts_at' => now()->subDays(8),
            'ends_at' => now()->subHour(),
            'transaction_id' => $txExpired->id,
            'status' => FeaturedPromotion::STATUS_ACTIVE,
        ]);
        $activePromo = FeaturedPromotion::query()->create([
            'provider_id' => $provider->id,
            'service_category_id' => null,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(6),
            'transaction_id' => $txActive->id,
            'status' => FeaturedPromotion::STATUS_ACTIVE,
        ]);

        Artisan::call('rodwork:expire-subscriptions');

        $this->assertSame(FeaturedPromotion::STATUS_EXPIRED, $expiredPromo->fresh()->status);
        $this->assertSame(FeaturedPromotion::STATUS_ACTIVE, $activePromo->fresh()->status);
    }

    public function test_dry_run_does_not_mutate(): void
    {
        $user = User::factory()->create();
        $profile = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'is_premium' => true,
            'premium_expires_at' => now()->subMinute(),
        ]);

        Artisan::call('rodwork:expire-subscriptions', ['--dry-run' => true]);

        $this->assertTrue((bool) $profile->fresh()->is_premium);
        $this->assertFalse(
            AuditEvent::query()->where('action', 'premium_expired')->exists()
        );
    }
}
