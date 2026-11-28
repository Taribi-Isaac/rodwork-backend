<?php

namespace Tests\Feature;

use App\Jobs\SendPushNotificationJob;
use App\Models\ProviderAvailability;
use App\Models\ProviderLocationObservation;
use App\Models\ProviderProfile;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class RemindAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_stale_available_provider_receives_hourly_reminder(): void
    {
        Bus::fake();

        $user = User::factory()->create([
            'phone' => '+2348092000001',
        ]);
        $user->forceFill(['fcm_token' => str_repeat('t', 40)])->save();
        $provider = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
            'last_availability_reminder_at' => null,
        ]);
        ProviderAvailability::query()->create([
            'provider_id' => $provider->id,
            'is_available' => true,
            'updated_by_user_id' => $user->id,
        ]);
        ProviderLocationObservation::query()->create([
            'provider_id' => $provider->id,
            'lat' => 4.8,
            'lng' => 7.0,
            'accuracy_meters' => 12,
            'captured_at' => now()->subMinutes(25),
            'created_at' => now()->subMinutes(25),
        ]);

        Artisan::call('rodwork:remind-availability');

        Bus::assertDispatched(SendPushNotificationJob::class, function (SendPushNotificationJob $job) use ($user) {
            return $job->userId === (int) $user->id
                && ($job->data['type'] ?? null) === 'availability_reminder'
                && str_contains($job->body, "haven't heard from you");
        });

        $this->assertNotNull($provider->fresh()->last_availability_reminder_at);

        Bus::fake();
        Artisan::call('rodwork:remind-availability');
        Bus::assertNotDispatched(SendPushNotificationJob::class);
    }

    public function test_fresh_gps_skips_reminder(): void
    {
        Bus::fake();

        $user = User::factory()->create(['phone' => '+2348092000002']);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
        ]);
        ProviderAvailability::query()->create([
            'provider_id' => $provider->id,
            'is_available' => true,
            'updated_by_user_id' => $user->id,
        ]);
        ProviderLocationObservation::query()->create([
            'provider_id' => $provider->id,
            'lat' => 4.8,
            'lng' => 7.0,
            'accuracy_meters' => 12,
            'captured_at' => now()->subMinutes(5),
            'created_at' => now()->subMinutes(5),
        ]);

        Artisan::call('rodwork:remind-availability');
        Bus::assertNotDispatched(SendPushNotificationJob::class);
    }
}
