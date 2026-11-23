<?php

namespace Tests\Unit;

use App\Models\ProviderLocationObservation;
use App\Models\ProviderProfile;
use App\Models\User;
use App\Services\GpsFreshnessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GpsFreshnessServiceTest extends TestCase
{
    use RefreshDatabase;

    private GpsFreshnessService $service;

    private ProviderProfile $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new GpsFreshnessService;
        $user = User::factory()->create(['phone' => '+2348070000001']);
        $this->provider = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'profile_type' => 'individual',
            'is_mobile' => true,
            'display_name' => 'Mobile Pro',
            'onboarding_state' => 'discoverable',
        ]);
    }

    public function test_no_observation_not_fresh(): void
    {
        $state = $this->service->freshnessState($this->provider);

        $this->assertFalse($state['fresh']);
        $this->assertNull($state['age_seconds']);
        $this->assertSame('no_observation', $state['reason_code']);
    }

    public function test_one_second_old_is_fresh(): void
    {
        $this->observe(now()->subSeconds(1));
        $state = $this->service->freshnessState($this->provider);

        $this->assertTrue($state['fresh']);
        $this->assertSame(1, $state['age_seconds']);
    }

    public function test_899_seconds_old_is_fresh(): void
    {
        $this->observe(now()->subSeconds(899));
        $state = $this->service->freshnessState($this->provider);

        $this->assertTrue($state['fresh']);
        $this->assertSame(899, $state['age_seconds']);
    }

    public function test_900_seconds_old_is_fresh_inclusive(): void
    {
        $this->observe(now()->subSeconds(900));
        $state = $this->service->freshnessState($this->provider);

        $this->assertTrue($state['fresh']);
        $this->assertSame(900, $state['age_seconds']);
    }

    public function test_901_seconds_old_is_stale(): void
    {
        $this->observe(now()->subSeconds(901));
        $state = $this->service->freshnessState($this->provider);

        $this->assertFalse($state['fresh']);
        $this->assertSame(901, $state['age_seconds']);
        $this->assertSame('stale_observation', $state['reason_code']);
    }

    private function observe(\Carbon\CarbonInterface $capturedAt): void
    {
        ProviderLocationObservation::query()->create([
            'provider_id' => $this->provider->id,
            'lat' => 4.8156,
            'lng' => 7.0498,
            'accuracy_meters' => 10,
            'captured_at' => $capturedAt,
            'created_at' => now(),
        ]);
    }
}
