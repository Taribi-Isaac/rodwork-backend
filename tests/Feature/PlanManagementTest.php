<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\ProviderProfile;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlanManagementTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'sk_test_plans_unit';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(PlanSeeder::class);
        config([
            'services.paystack.secret_key' => self::SECRET,
            'services.paystack.public_key' => 'pk_test_plans_unit',
        ]);
    }

    public function test_public_plans_returns_active_defaults(): void
    {
        $inactive = Plan::query()->create([
            'name' => 'Hidden Plan',
            'type' => Plan::TYPE_PREMIUM,
            'price' => 500000,
            'duration_days' => 60,
            'is_active' => false,
        ]);

        $response = $this->getJson('/api/plans')->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains(
            Plan::query()->where('name', 'Premium Monthly')->value('id'),
            $ids,
        );
        $this->assertContains(
            Plan::query()->where('name', '7-Day Boost')->value('id'),
            $ids,
        );
        $this->assertNotContains($inactive->id, $ids);
        $this->assertNotEmpty($response->json('by_type.premium'));
        $this->assertNotEmpty($response->json('by_type.promotion'));
    }

    public function test_admin_can_create_and_update_plan(): void
    {
        $admin = $this->makeConfigAdmin();
        Sanctum::actingAs($admin);

        $create = $this->postJson('/api/admin/plans', [
            'name' => 'Premium Quarterly',
            'type' => 'premium',
            'price' => 700000,
            'duration_days' => 90,
        ])->assertCreated()
            ->assertJsonPath('plan.name', 'Premium Quarterly')
            ->assertJsonPath('plan.price', 700000)
            ->assertJsonPath('plan.price_ngn', 7000)
            ->assertJsonPath('plan.duration_days', 90);

        $planId = (int) $create->json('plan.id');

        $this->patchJson("/api/admin/plans/{$planId}", [
            'price' => 650000,
            'is_active' => false,
        ])->assertOk()
            ->assertJsonPath('plan.price', 650000)
            ->assertJsonPath('plan.price_ngn', 6500)
            ->assertJsonPath('plan.is_active', false);

        $this->getJson('/api/admin/plans')
            ->assertOk()
            ->assertJsonFragment(['id' => $planId, 'is_active' => false]);
    }

    public function test_admin_plans_forbidden_without_config_manage(): void
    {
        $user = User::factory()->create(['account_status' => 'active']);
        $permId = DB::table('permissions')->where('name', 'taxonomy.manage')->value('id');
        DB::table('user_permission')->insert([
            'user_id' => $user->id,
            'permission_id' => $permId,
            'expires_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Sanctum::actingAs($user);

        $this->getJson('/api/admin/plans')->assertForbidden();
    }

    public function test_initialize_uses_plan_price_kobo_and_stores_ngn(): void
    {
        Http::fake([
            'api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'message' => 'Authorization URL created',
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/plan_test',
                    'access_code' => 'access_plan',
                    'reference' => 'RW_PLAN_INIT',
                ],
            ], 200),
        ]);

        $plan = Plan::query()->where('type', Plan::TYPE_PREMIUM)->firstOrFail();
        $user = User::factory()->create(['recovery_email' => 'plan-pay@example.com']);
        ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
            'is_premium' => false,
        ]);

        Sanctum::actingAs($user);
        $this->postJson('/api/payments/initialize', ['plan_id' => $plan->id])
            ->assertOk()
            ->assertJsonPath('purpose', 'premium')
            ->assertJsonPath('plan_id', $plan->id)
            ->assertJsonPath('amount', 2500);

        $this->assertDatabaseHas('transactions', [
            'reference' => 'RW_PLAN_INIT',
            'amount' => 2500,
            'purpose' => 'premium',
            'plan_id' => $plan->id,
            'status' => Transaction::STATUS_PENDING,
        ]);

        Http::assertSent(function ($request) use ($plan) {
            if (! str_contains($request->url(), 'transaction/initialize')) {
                return false;
            }
            $data = $request->data();

            return (int) ($data['amount'] ?? 0) === (int) $plan->price;
        });
    }

    public function test_webhook_uses_plan_duration_days_for_premium(): void
    {
        $plan = Plan::query()->create([
            'name' => 'Premium 14 Days',
            'type' => Plan::TYPE_PREMIUM,
            'price' => 150000,
            'duration_days' => 14,
            'is_active' => true,
        ]);

        $user = User::factory()->create(['recovery_email' => 'dur@example.com']);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
            'is_premium' => false,
        ]);

        $tx = Transaction::query()->create([
            'user_id' => $user->id,
            'reference' => 'RW_PLAN_DUR',
            'amount' => 1500,
            'currency' => 'NGN',
            'status' => Transaction::STATUS_PENDING,
            'purpose' => Transaction::PURPOSE_PREMIUM,
            'plan_id' => $plan->id,
        ]);

        $payload = [
            'event' => 'charge.success',
            'data' => [
                'reference' => 'RW_PLAN_DUR',
                'status' => 'success',
                'amount' => 150000,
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

        $provider->refresh();
        $this->assertTrue((bool) $provider->is_premium);
        $this->assertNotNull($provider->premium_expires_at);
        $this->assertTrue(
            $provider->premium_expires_at->between(
                now()->addDays(13),
                now()->addDays(15),
            )
        );
        $this->assertSame(Transaction::STATUS_SUCCESS, $tx->fresh()->status);
    }

    private function makeConfigAdmin(): User
    {
        $user = User::factory()->create([
            'account_status' => 'active',
            'email' => 'config-admin@example.com',
        ]);
        $permId = DB::table('permissions')->where('name', 'config.manage')->value('id');
        DB::table('user_permission')->insert([
            'user_id' => $user->id,
            'permission_id' => $permId,
            'expires_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }
}
