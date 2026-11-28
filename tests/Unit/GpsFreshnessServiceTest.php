<?php

namespace Tests\Unit;

use App\Models\ProviderLocationObservation;
use App\Models\ProviderProfile;
use App\Models\User;
use App\Services\GpsFreshnessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class GpsFreshnessServiceTest extends TestCase
{
    use RefreshDatabase;

    private GpsFreshnessService $service;

    private ProviderProfile $provider;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-28 12:00:00'));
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

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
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

    public function test_900_seconds_old_is_fresh_inclusive_boundary(): void
    {
        $this->observe(now()->subSeconds(GpsFreshnessService::FRESH_SECONDS));
        $state = $this->service->freshnessState($this->provider);

        $this->assertTrue($state['fresh']);
        $this->assertSame(GpsFreshnessService::FRESH_SECONDS, $state['age_seconds']);
        $this->assertNull($state['reason_code']);
    }

    public function test_901_seconds_old_is_stale(): void
    {
        $this->observe(now()->subSeconds(GpsFreshnessService::FRESH_SECONDS + 1));
        $state = $this->service->freshnessState($this->provider);

        $this->assertFalse($state['fresh']);
        $this->assertSame(GpsFreshnessService::FRESH_SECONDS + 1, $state['age_seconds']);
        $this->assertSame('stale_observation', $state['reason_code']);
    }

    public function test_boundary_is_stable_when_clock_is_frozen(): void
    {
        // Regression for the prior flake: wall-clock drift between observe() and assert.
        $this->observe(now()->subSeconds(GpsFreshnessService::FRESH_SECONDS));
        $a = $this->service->freshnessState($this->provider);
        $b = $this->service->freshnessState($this->provider, now());

        $this->assertSame($a, $b);
        $this->assertTrue($a['fresh']);
        $this->assertSame(900, $a['age_seconds']);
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
