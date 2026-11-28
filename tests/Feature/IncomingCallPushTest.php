<?php

namespace Tests\Feature;

use App\Jobs\SendPushNotificationJob;
use App\Models\ContactReference;
use App\Models\ProviderAvailability;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\User;
use App\Services\FirebaseNotificationService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class IncomingCallPushTest extends TestCase
{
    use RefreshDatabase;

    private const INSIDE_LAT = 4.8156;

    private const INSIDE_LNG = 7.0498;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_successful_authorize_queues_incoming_call_push_without_pii(): void
    {
        Bus::fake();

        [$customer, $provider] = $this->customerAndDiscoverableProvider();
        $contact = $this->contact($customer, $provider);
        Sanctum::actingAs($customer);

        $this->postJson('/api/calls/authorize', [
            'provider_id' => $provider->id,
            'contact_reference_id' => $contact->id,
            'client_idempotency_key' => 'push-allow-1',
            'customer_lat' => self::INSIDE_LAT,
            'customer_lng' => self::INSIDE_LNG,
        ])->assertOk()->assertJsonPath('decision', 'allow');

        Bus::assertDispatched(SendPushNotificationJob::class, function (SendPushNotificationJob $job) use ($provider, $customer) {
            $this->assertSame((int) $provider->user_id, $job->userId);
            $this->assertSame('Incoming call', $job->title);
            $this->assertSame('A customer is calling you now.', $job->body);
            $this->assertSame('incoming_call', $job->data['type'] ?? null);
            $this->assertSame((int) $provider->id, (int) ($job->data['provider_id'] ?? 0));
            $this->assertSame((int) $customer->id, (int) ($job->data['customer_id'] ?? 0));

            $serialized = strtolower($job->title.' '.$job->body.' '.json_encode($job->data));
            $this->assertStringNotContainsString('+234', $serialized);
            $this->assertStringNotContainsString('phone', $serialized);
            $this->assertStringNotContainsString((string) self::INSIDE_LAT, $serialized);
            $this->assertStringNotContainsString('customer is calling you now. their', $serialized);

            return true;
        });
    }

    public function test_push_failure_does_not_break_authorize(): void
    {
        Bus::fake();

        [$customer, $provider] = $this->customerAndDiscoverableProvider();
        $contact = $this->contact($customer, $provider);
        Sanctum::actingAs($customer);

        $this->postJson('/api/calls/authorize', [
            'provider_id' => $provider->id,
            'contact_reference_id' => $contact->id,
            'client_idempotency_key' => 'push-allow-2',
            'customer_lat' => self::INSIDE_LAT,
            'customer_lng' => self::INSIDE_LNG,
        ])->assertOk()->assertJsonPath('decision', 'allow');

        $job = null;
        Bus::assertDispatched(SendPushNotificationJob::class, function (SendPushNotificationJob $dispatched) use (&$job) {
            $job = $dispatched;

            return true;
        });

        $this->assertNotNull($job);

        $fake = new class extends FirebaseNotificationService
        {
            public function send(int $userId, string $title, string $body, array $data = []): bool
            {
                throw new \RuntimeException('firebase down');
            }
        };

        // Job swallows exceptions from the sender wrapper.
        $job->handle($fake);
        $this->assertTrue(true);
    }

    /**
     * @return array{0: User, 1: ProviderProfile}
     */
    private function customerAndDiscoverableProvider(): array
    {
        $customer = User::factory()->create(['phone' => '+2348091000001']);
        $providerUser = User::factory()->create([
            'phone' => '+2348091000002',
            'account_status' => 'active',
        ]);
        $providerUser->forceFill(['fcm_token' => str_repeat('f', 40)])->save();
        $provider = ProviderProfile::factory()->create([
            'user_id' => $providerUser->id,
            'display_name' => 'Call Pro',
            'profile_type' => 'individual',
            'is_mobile' => false,
            'onboarding_state' => 'discoverable',
            'is_discoverable' => true,
        ]);
        ProviderAvailability::query()->create([
            'provider_id' => $provider->id,
            'is_available' => true,
            'updated_by_user_id' => $providerUser->id,
        ]);
        ProviderCoverageArea::query()->create([
            'provider_id' => $provider->id,
            'service_category_id' => null,
            'area_type' => 'radius',
            'centroid_lat' => self::INSIDE_LAT,
            'centroid_lng' => self::INSIDE_LNG,
            'radius_meters' => 50000,
            'is_active' => true,
        ]);

        return [$customer, $provider];
    }

    private function contact(User $customer, ProviderProfile $provider): ContactReference
    {
        $now = now();

        return ContactReference::query()->create([
            'provider_id' => $provider->id,
            'customer_user_id' => $customer->id,
            'initiated_at' => $now->copy()->subDay(),
            'provider_facing_visible_until' => $now->copy()->addDays(29),
            'ordinary_reference_expires_at' => $now->copy()->addDays(179),
            'revoked_at' => null,
        ]);
    }
}
