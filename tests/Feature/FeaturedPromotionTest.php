<?php

namespace Tests\Feature;

use App\Models\FeaturedPromotion;
use App\Models\Plan;
use App\Models\ProviderAvailability;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\ServiceCategory;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FeaturedPromotionTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'sk_test_promo_unit';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(PlanSeeder::class);
        RateLimiter::clear('discovery-ip:127.0.0.1');
        config([
            'services.paystack.secret_key' => self::SECRET,
            'services.paystack.public_key' => 'pk_test_promo_unit',
        ]);
    }

    public function test_webhook_creates_promotion_without_granting_premium(): void
    {
        $user = User::factory()->create(['recovery_email' => 'promo@example.com']);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
            'is_premium' => false,
        ]);
        $plan = Plan::query()->where('type', Plan::TYPE_PROMOTION)->firstOrFail();
        $tx = Transaction::query()->create([
            'user_id' => $user->id,
            'reference' => 'RW_PROMO_WEBHOOK',
            'amount' => 1000,
            'currency' => 'NGN',
            'status' => Transaction::STATUS_PENDING,
            'purpose' => Transaction::PURPOSE_PROMOTION,
            'plan_id' => $plan->id,
        ]);

        $payload = [
            'event' => 'charge.success',
            'data' => [
                'reference' => 'RW_PROMO_WEBHOOK',
                'status' => 'success',
                'amount' => 100000,
                'metadata' => ['service_category_id' => null],
            ],
        ];
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha512', $body, self::SECRET);

        $this->call(
            'POST',
            '/api/payments/webhook',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_PAYSTACK_SIGNATURE' => $signature,
            ],
            $body,
        )->assertOk();

        $this->assertSame(Transaction::STATUS_SUCCESS, $tx->fresh()->status);
        $this->assertFalse((bool) $provider->fresh()->is_premium);
        $this->assertDatabaseHas('featured_promotions', [
            'provider_id' => $provider->id,
            'transaction_id' => $tx->id,
            'status' => FeaturedPromotion::STATUS_ACTIVE,
        ]);
    }

    public function test_discovery_injects_sponsored_and_removes_organic_duplicate(): void
    {
        $cat = ServiceCategory::query()->create([
            'slug' => 'electrician',
            'name' => 'Electrician',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $organicNear = $this->providerWithCategory('+2348088000001', $cat->id, 'Near Organic', 6.524, 3.379);
        $sponsoredFar = $this->providerWithCategory('+2348088000002', $cat->id, 'Sponsored Far', 6.60, 3.45);

        $tx = Transaction::query()->create([
            'user_id' => $sponsoredFar->user_id,
            'reference' => 'RW_PROMO_DISC',
            'amount' => 1000,
            'currency' => 'NGN',
            'status' => Transaction::STATUS_SUCCESS,
            'purpose' => Transaction::PURPOSE_PROMOTION,
        ]);
        FeaturedPromotion::query()->create([
            'provider_id' => $sponsoredFar->id,
            'service_category_id' => $cat->id,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addDays(7),
            'transaction_id' => $tx->id,
            'status' => FeaturedPromotion::STATUS_ACTIVE,
        ]);

        $response = $this->getJson('/api/discovery/providers?'.http_build_query([
            'service_category_id' => $cat->id,
            'lat' => 6.524,
            'lng' => 3.379,
            'radius_km' => 30,
        ]))->assertOk();

        $data = $response->json('data');
        $this->assertGreaterThanOrEqual(2, count($data));
        $this->assertSame($sponsoredFar->id, $data[0]['provider_id']);
        $this->assertTrue($data[0]['is_sponsored']);

        $ids = array_map(static fn (array $row) => $row['provider_id'], $data);
        $this->assertSame(1, count(array_keys($ids, $sponsoredFar->id, true)));
        $this->assertContains($organicNear->id, $ids);
    }

    public function test_verify_promotion_creates_featured_row(): void
    {
        Http::fake([
            'api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'message' => 'Verification successful',
                'data' => [
                    'status' => 'success',
                    'reference' => 'RW_PROMO_VERIFY',
                    'amount' => 100000,
                    'currency' => 'NGN',
                    'metadata' => ['service_category_id' => null],
                ],
            ], 200),
        ]);

        $user = User::factory()->create(['recovery_email' => 'verify-promo@example.com']);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
            'is_premium' => false,
        ]);
        $plan = Plan::query()->where('type', Plan::TYPE_PROMOTION)->firstOrFail();
        Transaction::query()->create([
            'user_id' => $user->id,
            'reference' => 'RW_PROMO_VERIFY',
            'amount' => 1000,
            'currency' => 'NGN',
            'status' => Transaction::STATUS_PENDING,
            'purpose' => Transaction::PURPOSE_PROMOTION,
            'plan_id' => $plan->id,
        ]);

        Sanctum::actingAs($user);
        $this->postJson('/api/payments/verify', ['reference' => 'RW_PROMO_VERIFY'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('purpose', 'promotion')
            ->assertJsonPath('is_premium', false);

        $this->assertFalse((bool) $provider->fresh()->is_premium);
        $this->assertTrue(
            FeaturedPromotion::query()
                ->where('provider_id', $provider->id)
                ->where('status', FeaturedPromotion::STATUS_ACTIVE)
                ->exists()
        );
    }

    private function providerWithCategory(
        string $phone,
        int $categoryId,
        string $name,
        float $lat,
        float $lng,
    ): ProviderProfile {
        $user = User::factory()->create([
            'phone' => $phone,
            'account_status' => 'active',
        ]);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'display_name' => $name,
            'profile_type' => 'individual',
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
            'is_mobile' => false,
        ]);
        ProviderAvailability::query()->create([
            'provider_id' => $provider->id,
            'is_available' => true,
            'updated_by_user_id' => $user->id,
        ]);
        ProviderCoverageArea::query()->create([
            'provider_id' => $provider->id,
            'service_category_id' => $categoryId,
            'area_type' => 'radius',
            'centroid_lat' => $lat,
            'centroid_lng' => $lng,
            'radius_meters' => 30000,
            'is_active' => true,
        ]);

        return $provider;
    }
}
