<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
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

class PaymentPremiumTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'sk_test_rodwork_unit';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(PlanSeeder::class);
        config([
            'services.paystack.secret_key' => self::SECRET,
            'services.paystack.public_key' => 'pk_test_rodwork_unit',
        ]);
    }

    public function test_webhook_rejects_invalid_signature(): void
    {
        $body = json_encode([
            'event' => 'charge.success',
            'data' => ['reference' => 'RW_TEST', 'status' => 'success'],
        ], JSON_THROW_ON_ERROR);

        $this->call(
            'POST',
            '/api/payments/webhook',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_PAYSTACK_SIGNATURE' => 'not-valid',
            ],
            $body,
        )->assertStatus(400)
            ->assertJsonPath('code', 'invalid_signature');
    }

    public function test_webhook_grants_premium_on_successful_charge(): void
    {
        $user = User::factory()->create([
            'recovery_email' => 'provider@example.com',
        ]);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
            'is_premium' => false,
        ]);

        $plan = Plan::query()->where('type', Plan::TYPE_PREMIUM)->firstOrFail();
        $tx = Transaction::query()->create([
            'user_id' => $user->id,
            'reference' => 'RW_WEBHOOK_OK',
            'amount' => 2500,
            'currency' => 'NGN',
            'status' => Transaction::STATUS_PENDING,
            'purpose' => Transaction::PURPOSE_PREMIUM,
            'plan_id' => $plan->id,
        ]);

        $payload = [
            'event' => 'charge.success',
            'data' => [
                'reference' => 'RW_WEBHOOK_OK',
                'status' => 'success',
                'amount' => 250000,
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
        )->assertOk()
            ->assertJsonPath('status', 'ok');

        $this->assertSame(Transaction::STATUS_SUCCESS, $tx->fresh()->status);
        $provider->refresh();
        $this->assertTrue((bool) $provider->is_premium);
        $this->assertNotNull($provider->premium_expires_at);
        $this->assertTrue(
            AuditEvent::query()->where('action', 'payment.success')->where('target_id', $tx->id)->exists()
        );
    }

    public function test_verify_endpoint_grants_premium_when_paystack_reports_success(): void
    {
        Http::fake([
            'api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'message' => 'Verification successful',
                'data' => [
                    'status' => 'success',
                    'reference' => 'RW_VERIFY_OK',
                    'amount' => 250000,
                    'currency' => 'NGN',
                ],
            ], 200),
        ]);

        $user = User::factory()->create([
            'recovery_email' => 'verify@example.com',
        ]);
        ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
            'is_premium' => false,
        ]);
        $plan = Plan::query()->where('type', Plan::TYPE_PREMIUM)->firstOrFail();
        Transaction::query()->create([
            'user_id' => $user->id,
            'reference' => 'RW_VERIFY_OK',
            'amount' => 2500,
            'currency' => 'NGN',
            'status' => Transaction::STATUS_PENDING,
            'purpose' => Transaction::PURPOSE_PREMIUM,
            'plan_id' => $plan->id,
        ]);

        Sanctum::actingAs($user);

        $this->postJson('/api/payments/verify', ['reference' => 'RW_VERIFY_OK'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('is_premium', true);

        $this->assertTrue(
            ProviderProfile::query()->where('user_id', $user->id)->firstOrFail()->isPremiumActive()
        );
    }

    public function test_initialize_rejects_already_premium_provider(): void
    {
        $user = User::factory()->create([
            'recovery_email' => 'premium@example.com',
        ]);
        ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
            'is_premium' => true,
            'premium_expires_at' => now()->addDays(10),
        ]);
        $plan = Plan::query()->where('type', Plan::TYPE_PREMIUM)->firstOrFail();

        Sanctum::actingAs($user);

        $this->postJson('/api/payments/initialize', ['plan_id' => $plan->id])
            ->assertStatus(400)
            ->assertJsonPath('code', 'already_premium');
    }
}
