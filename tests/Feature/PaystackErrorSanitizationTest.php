<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\ProviderProfile;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaystackErrorSanitizationTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'sk_test_sanitize_unit';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(PlanSeeder::class);
        config([
            'services.paystack.secret_key' => self::SECRET,
            'services.paystack.public_key' => 'pk_test_sanitize_unit',
        ]);
    }

    public function test_paystack_error_is_sanitized_for_client_and_logged_raw(): void
    {
        Log::spy();

        Http::fake([
            'api.paystack.co/transaction/initialize' => Http::response([
                'status' => false,
                'message' => 'Invalid key: sk_test leaked detail for forensic',
            ], 401),
        ]);

        $user = User::factory()->create([
            'recovery_email' => 'sanitize@example.com',
        ]);
        ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
            'is_premium' => false,
        ]);
        $plan = Plan::query()->where('type', Plan::TYPE_PREMIUM)->firstOrFail();

        Sanctum::actingAs($user);

        $this->postJson('/api/payments/initialize', ['plan_id' => $plan->id])
            ->assertStatus(503)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('code', 'PAYMENT_SERVICE_UNAVAILABLE')
            ->assertJsonPath(
                'message',
                'Payment service temporarily unavailable. Please try again.',
            )
            ->assertJsonMissing(['message' => 'Invalid key: sk_test leaked detail for forensic']);

        Log::shouldHaveReceived('warning')
            ->withArgs(function (string $message, array $context = []): bool {
                if (! str_contains($message, 'Paystack initialize failed')) {
                    return false;
                }

                $raw = (string) ($context['message'] ?? '');

                return str_contains($raw, 'Invalid key: sk_test leaked detail for forensic');
            })
            ->atLeast()
            ->once();
    }
}
