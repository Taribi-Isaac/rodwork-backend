<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\ProviderProfile;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PremiumPromotionDiscountTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'sk_test_discount_unit';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(PlanSeeder::class);
        config([
            'services.paystack.secret_key' => self::SECRET,
            'services.paystack.public_key' => 'pk_test_discount_unit',
        ]);
    }

    public function test_premium_provider_gets_20_percent_off_promotion_initialize(): void
    {
        Http::fake([
            'api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'message' => 'Authorization URL created',
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/discount',
                    'access_code' => 'access_discount',
                    'reference' => 'RW_DISC_PROMO',
                ],
            ], 200),
        ]);

        $user = User::factory()->create(['recovery_email' => 'disc@example.com']);
        ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
            'is_premium' => true,
            'premium_expires_at' => now()->addDays(10),
        ]);
        $plan = Plan::query()->where('type', Plan::TYPE_PROMOTION)->firstOrFail();
        $expectedKobo = (int) round($plan->price * 0.8);
        $expectedNgn = round($expectedKobo / 100, 2);
        $discountNgn = round(($plan->price - $expectedKobo) / 100, 2);

        Sanctum::actingAs($user);
        $response = $this->postJson('/api/payments/initialize', [
            'plan_id' => $plan->id,
        ])->assertOk()
            ->assertJsonPath('discount_applied', true);

        $this->assertEqualsWithDelta($expectedNgn, (float) $response->json('amount'), 0.001);
        $this->assertEqualsWithDelta($discountNgn, (float) $response->json('discount_amount'), 0.001);

        $tx = Transaction::query()->where('reference', $response->json('reference'))->first();
        $this->assertNotNull($tx);
        $this->assertTrue((bool) $tx->discount_applied);
        $this->assertEqualsWithDelta($expectedNgn, (float) $tx->amount, 0.001);
        $this->assertEqualsWithDelta($discountNgn, (float) $tx->discount_amount, 0.001);

        Http::assertSent(function ($request) use ($expectedKobo) {
            $data = $request->data();

            return str_contains($request->url(), 'transaction/initialize')
                && (int) ($data['amount'] ?? 0) === $expectedKobo;
        });
    }

    public function test_non_premium_provider_pays_full_promotion_price(): void
    {
        Http::fake([
            'api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'message' => 'Authorization URL created',
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/full',
                    'access_code' => 'access_full',
                    'reference' => 'RW_FULL_PROMO',
                ],
            ], 200),
        ]);

        $user = User::factory()->create(['recovery_email' => 'full@example.com']);
        ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
            'is_premium' => false,
        ]);
        $plan = Plan::query()->where('type', Plan::TYPE_PROMOTION)->firstOrFail();

        Sanctum::actingAs($user);
        $response = $this->postJson('/api/payments/initialize', ['plan_id' => $plan->id])
            ->assertOk()
            ->assertJsonPath('discount_applied', false);

        $this->assertEqualsWithDelta($plan->amountNgn(), (float) $response->json('amount'), 0.001);
    }
}
