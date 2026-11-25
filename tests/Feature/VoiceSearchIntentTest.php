<?php

namespace Tests\Feature;

use App\Models\ProviderAvailability;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\ServiceCategory;
use App\Models\ServiceSynonym;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class VoiceSearchIntentTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, array{lat: float, lng: float, display_name: string}> */
    private array $cityLookup = [
        'lagos' => ['lat' => 6.524, 'lng' => 3.379, 'display_name' => 'Lagos'],
        'ikeja' => ['lat' => 6.6018, 'lng' => 3.3515, 'display_name' => 'Ikeja'],
        'yaba' => ['lat' => 6.5095, 'lng' => 3.3711, 'display_name' => 'Yaba'],
        'lekki' => ['lat' => 6.4474, 'lng' => 3.472, 'display_name' => 'Lekki'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        RateLimiter::clear('discovery-ip:127.0.0.1');
    }

    public function test_electrician_in_ikeja_parses_service_and_location(): void
    {
        $cat = $this->category('electrician', 'Electrician');
        $this->providerWithCategory('+2348091000001', $cat->id, 6.6018, 3.3515);

        $response = $this->postJson('/api/voice-search', [
            'transcript' => 'I need an electrician in Ikeja',
            'lat' => 6.524,
            'lng' => 3.379,
            'city_lookup' => $this->cityLookup,
        ])->assertOk();

        $this->assertSame('Electrician', $response->json('parsed_query'));
        $this->assertEqualsWithDelta(6.6018, (float) $response->json('parsed_lat'), 0.0001);
        $this->assertEqualsWithDelta(3.3515, (float) $response->json('parsed_lng'), 0.0001);
        $this->assertSame('Ikeja', $response->json('parsed_area_label'));
        $this->assertFalse($response->json('use_gps'));
        $this->assertSame($cat->id, $response->json('service_category_id'));
        $this->assertIsArray($response->json('providers'));
    }

    public function test_sink_leaking_in_yaba_matches_plumber_synonym(): void
    {
        $cat = $this->category('plumber', 'Plumber');
        ServiceSynonym::query()->create([
            'service_category_id' => $cat->id,
            'term' => 'sink is leaking',
        ]);
        $this->providerWithCategory('+2348091000002', $cat->id, 6.5095, 3.3711);

        $response = $this->postJson('/api/voice-search', [
            'transcript' => 'My sink is leaking in Yaba',
            'lat' => 6.524,
            'lng' => 3.379,
            'city_lookup' => $this->cityLookup,
        ])->assertOk();

        $this->assertSame('Plumber', $response->json('parsed_query'));
        $this->assertEqualsWithDelta(6.5095, (float) $response->json('parsed_lat'), 0.0001);
        $this->assertEqualsWithDelta(3.3711, (float) $response->json('parsed_lng'), 0.0001);
        $this->assertSame('Yaba', $response->json('parsed_area_label'));
    }

    public function test_find_me_a_mechanic_uses_request_lat_lng(): void
    {
        $cat = $this->category('mechanic', 'Mechanic');
        $this->providerWithCategory('+2348091000003', $cat->id, 6.524, 3.379);

        $response = $this->postJson('/api/voice-search', [
            'transcript' => 'Find me a mechanic',
            'lat' => 6.524,
            'lng' => 3.379,
            'city_lookup' => $this->cityLookup,
            'area_label' => 'your current location',
        ])->assertOk();

        $this->assertSame('Mechanic', $response->json('parsed_query'));
        $this->assertEqualsWithDelta(6.524, (float) $response->json('parsed_lat'), 0.0001);
        $this->assertEqualsWithDelta(3.379, (float) $response->json('parsed_lng'), 0.0001);
        $this->assertSame('your current location', $response->json('parsed_area_label'));
    }

    public function test_bare_electrician_uses_request_lat_lng(): void
    {
        $cat = $this->category('electrician', 'Electrician');
        $this->providerWithCategory('+2348091000004', $cat->id, 6.4541, 3.3947);

        $response = $this->postJson('/api/voice-search', [
            'transcript' => 'Electrician',
            'lat' => 6.4541,
            'lng' => 3.3947,
            'city_lookup' => $this->cityLookup,
        ])->assertOk();

        $this->assertSame('Electrician', $response->json('parsed_query'));
        $this->assertEqualsWithDelta(6.4541, (float) $response->json('parsed_lat'), 0.0001);
        $this->assertEqualsWithDelta(3.3947, (float) $response->json('parsed_lng'), 0.0001);
    }

    private function category(string $slug, string $name): ServiceCategory
    {
        return ServiceCategory::query()->create([
            'slug' => $slug,
            'name' => $name,
            'is_active' => true,
            'sort_order' => 1,
        ]);
    }

    private function providerWithCategory(
        string $phone,
        int $categoryId,
        float $lat,
        float $lng,
    ): ProviderProfile {
        $user = User::factory()->create([
            'phone' => $phone,
            'account_status' => 'active',
        ]);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'display_name' => 'Voice Pro '.$phone,
            'profile_type' => 'individual',
            'onboarding_state' => 'discoverable',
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
