<?php

namespace Tests\Feature;

use App\Models\ProviderAvailability;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\ServiceCategory;
use App\Models\User;
use App\Services\DiscoveryQuery;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class DiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private ServiceCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->category = ServiceCategory::query()->create([
            'slug' => 'plumbing',
            'name' => 'Plumbing',
            'is_active' => true,
            'sort_order' => 1,
        ]);
        RateLimiter::clear('discovery-ip:127.0.0.1');
    }

    public function test_discovery_returns_eligible_provider_with_approximate_distance(): void
    {
        $provider = $this->makeDiscoverableProvider('+2348060000001', [
            'area_type' => 'radius',
            'centroid_lat' => 4.8156,
            'centroid_lng' => 7.0498,
            'radius_meters' => 10000,
        ], available: true);

        $response = $this->getJson('/api/discovery/providers?'.http_build_query([
            'service_category_id' => $this->category->id,
            'lat' => 4.8156,
            'lng' => 7.0498,
            'radius_km' => 25,
        ]))->assertOk();

        $row = collect($response->json('data'))->firstWhere('provider_id', $provider->id);
        $this->assertNotNull($row);
        $this->assertEqualsWithDelta(0.0, (float) $row['approximate_distance_km'], 0.05);
        $this->assertFalse($row['is_live_nearby']);
        $this->assertSame(config('availability_labels.available'), $row['availability_label']);
        $this->assertArrayNotHasKey('centroid_lat', $row);
        $this->assertArrayNotHasKey('lat', $row);
        $this->assertArrayNotHasKey('lng', $row);
    }

    public function test_unavailable_provider_is_returned_but_not_live_nearby(): void
    {
        $provider = $this->makeDiscoverableProvider('+2348060000002', [
            'area_type' => 'radius',
            'centroid_lat' => 4.8156,
            'centroid_lng' => 7.0498,
            'radius_meters' => 10000,
        ], available: false, unavailableReason: 'paused');

        $response = $this->getJson('/api/discovery/providers?'.http_build_query([
            'lat' => 4.8156,
            'lng' => 7.0498,
        ]))->assertOk();

        $row = collect($response->json('data'))->firstWhere('provider_id', $provider->id);
        $this->assertNotNull($row, 'discoverable-but-unavailable must still appear');
        $this->assertFalse($row['is_live_nearby']);
        $this->assertSame(config('availability_labels.paused'), $row['availability_label']);
    }

    public function test_provider_outside_radius_not_returned(): void
    {
        $this->makeDiscoverableProvider('+2348060000003', [
            'area_type' => 'radius',
            'centroid_lat' => 4.8156,
            'centroid_lng' => 7.0498,
            'radius_meters' => 1000,
        ]);

        // ~20 km away
        $response = $this->getJson('/api/discovery/providers?'.http_build_query([
            'lat' => 5.0000,
            'lng' => 7.0498,
            'radius_km' => 5,
        ]))->assertOk();

        $this->assertSame([], $response->json('data'));
    }

    public function test_polygon_coverage_inside_and_outside(): void
    {
        $provider = $this->makeDiscoverableProvider('+2348060000004', [
            'area_type' => 'polygon',
            'polygon_json' => [
                ['lat' => 4.80, 'lng' => 7.00],
                ['lat' => 4.80, 'lng' => 7.10],
                ['lat' => 4.90, 'lng' => 7.10],
                ['lat' => 4.90, 'lng' => 7.00],
            ],
        ]);

        $inside = $this->getJson('/api/discovery/providers?'.http_build_query([
            'lat' => 4.85,
            'lng' => 7.05,
        ]))->assertOk();
        $this->assertNotNull(collect($inside->json('data'))->firstWhere('provider_id', $provider->id));

        $outside = $this->getJson('/api/discovery/providers?'.http_build_query([
            'lat' => 4.95,
            'lng' => 7.05,
            'radius_km' => 50,
        ]))->assertOk();
        $this->assertNull(collect($outside->json('data'))->firstWhere('provider_id', $provider->id));
    }

    public function test_named_area_exact_match_and_mismatch(): void
    {
        $provider = $this->makeDiscoverableProvider('+2348060000005', [
            'area_type' => 'named_area',
            'named_area' => 'Port Harcourt',
        ]);

        $match = $this->getJson('/api/discovery/providers?'.http_build_query([
            'lat' => 4.8156,
            'lng' => 7.0498,
            'named_area' => 'port harcourt',
        ]))->assertOk();
        $this->assertNotNull(collect($match->json('data'))->firstWhere('provider_id', $provider->id));

        $mismatch = $this->getJson('/api/discovery/providers?'.http_build_query([
            'lat' => 4.8156,
            'lng' => 7.0498,
            'named_area' => 'Lagos',
        ]))->assertOk();
        $this->assertNull(collect($mismatch->json('data'))->firstWhere('provider_id', $provider->id));
    }

    public function test_cursor_pagination(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->makeDiscoverableProvider('+23480600001'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), [
                'area_type' => 'radius',
                'centroid_lat' => 4.8156,
                'centroid_lng' => 7.0498,
                'radius_meters' => 20000,
            ]);
        }

        $page1 = $this->getJson('/api/discovery/providers?'.http_build_query([
            'lat' => 4.8156,
            'lng' => 7.0498,
            'limit' => 2,
        ]))->assertOk();

        $this->assertCount(2, $page1->json('data'));
        $cursor = $page1->json('next_cursor');
        $this->assertNotNull($cursor);

        $page2 = $this->getJson('/api/discovery/providers?'.http_build_query([
            'lat' => 4.8156,
            'lng' => 7.0498,
            'limit' => 2,
            'cursor' => $cursor,
        ]))->assertOk();

        $ids1 = collect($page1->json('data'))->pluck('provider_id');
        $ids2 = collect($page2->json('data'))->pluck('provider_id');
        $this->assertSame([], $ids1->intersect($ids2)->all());
    }

    public function test_response_contains_no_raw_coordinates(): void
    {
        $this->makeDiscoverableProvider('+2348060000006', [
            'area_type' => 'radius',
            'centroid_lat' => 4.8156,
            'centroid_lng' => 7.0498,
            'radius_meters' => 5000,
        ]);

        $payload = $this->getJson('/api/discovery/providers?lat=4.8156&lng=7.0498')
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('centroid_lat', $payload);
        $this->assertStringNotContainsString('centroid_lng', $payload);
        $this->assertStringNotContainsString('"lat":', $payload);
        $this->assertStringNotContainsString('"lng":', $payload);
    }

    public function test_discovery_throttle_enforced(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/api/discovery/providers?lat=4.8&lng=7.0')->assertOk();
        }

        $this->getJson('/api/discovery/providers?lat=4.8&lng=7.0')
            ->assertStatus(429)
            ->assertJsonPath('code', 'too_many_requests');
    }

    public function test_suspended_provider_with_valid_coverage_not_in_discovery(): void
    {
        $provider = $this->makeDiscoverableProvider('+2348060000008', [
            'area_type' => 'radius',
            'centroid_lat' => 4.8156,
            'centroid_lng' => 7.0498,
            'radius_meters' => 10000,
        ]);

        $provider->user->forceFill(['account_status' => 'suspended'])->save();

        $response = $this->getJson('/api/discovery/providers?'.http_build_query([
            'lat' => 4.8156,
            'lng' => 7.0498,
        ]))->assertOk();

        $this->assertNull(collect($response->json('data'))->firstWhere('provider_id', $provider->id));
    }

    public function test_bounding_box_sql_uses_centroid_between(): void
    {
        $this->makeDiscoverableProvider('+2348060000007', [
            'area_type' => 'radius',
            'centroid_lat' => 4.8156,
            'centroid_lng' => 7.0498,
            'radius_meters' => 5000,
        ]);

        $result = app(DiscoveryQuery::class)->search(
            serviceCategoryId: null,
            lat: 4.8156,
            lng: 7.0498,
            radiusKm: 25,
            limit: 20,
        );

        $sql = strtolower($result['sql']);
        $this->assertStringContainsString('centroid_lat', $sql);
        $this->assertStringContainsString('centroid_lng', $sql);
        $this->assertStringContainsString('between', $sql);
    }

    /**
     * @param  array<string, mixed>  $coverage
     */
    private function makeDiscoverableProvider(
        string $phone,
        array $coverage,
        bool $available = true,
        ?string $unavailableReason = null,
    ): ProviderProfile {
        $user = User::factory()->create([
            'phone' => $phone,
            'account_status' => 'active',
        ]);

        $provider = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'display_name' => 'Provider '.$phone,
            'profile_type' => 'individual',
            'onboarding_state' => 'discoverable',
            'is_discoverable' => true,
        ]);

        ProviderAvailability::query()->create([
            'provider_id' => $provider->id,
            'is_available' => $available,
            'unavailable_reason' => $available ? null : ($unavailableReason ?? 'paused'),
            'updated_by_user_id' => $user->id,
        ]);

        $payload = array_merge([
            'provider_id' => $provider->id,
            'service_category_id' => null,
            'is_active' => true,
            'centroid_lat' => null,
            'centroid_lng' => null,
            'radius_meters' => null,
            'polygon_json' => null,
            'named_area' => null,
        ], $coverage);

        if (($payload['area_type'] ?? null) === 'polygon' && is_array($payload['polygon_json'] ?? null)) {
            $centroid = \App\Support\GeoMath::polygonCentroid($payload['polygon_json']);
            $payload['centroid_lat'] = $centroid['lat'] ?? null;
            $payload['centroid_lng'] = $centroid['lng'] ?? null;
        }

        ProviderCoverageArea::query()->create($payload);

        return $provider;
    }
}
