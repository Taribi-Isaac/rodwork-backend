<?php

namespace Tests\Feature;

use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProviderCoverageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_coverage_rejects_mixed_shapes(): void
    {
        [$user, $provider] = $this->providerReady('+2348040000001');
        Sanctum::actingAs($user);

        $this->postJson('/api/provider/coverage', [
            'area_type' => 'radius',
            'centroid_lat' => 4.8156,
            'centroid_lng' => 7.0498,
            'radius_meters' => 5000,
            'polygon_json' => [['lat' => 4.8, 'lng' => 7.0]],
        ])->assertStatus(422)->assertJsonPath('code', 'mixed_shapes');
    }

    public function test_non_owner_cannot_mutate_another_providers_coverage(): void
    {
        [$owner] = $this->providerReady('+2348040000002');
        [$other] = $this->providerReady('+2348040000003');

        Sanctum::actingAs($owner);
        $areaId = $this->postJson('/api/provider/coverage', [
            'area_type' => 'named_area',
            'named_area' => 'Diobu',
        ])->assertCreated()->json('coverage.id');

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($other);

        $this->patchJson('/api/provider/coverage/'.$areaId, [
            'area_type' => 'named_area',
            'named_area' => 'Rumuola',
        ])->assertStatus(403)->assertJsonPath('code', 'forbidden');

        $this->deleteJson('/api/provider/coverage/'.$areaId)
            ->assertStatus(403)->assertJsonPath('code', 'forbidden');
    }

    public function test_owner_can_create_list_and_soft_deactivate_coverage(): void
    {
        [$user] = $this->providerReady('+2348040000004');
        Sanctum::actingAs($user);

        $id = $this->postJson('/api/provider/coverage', [
            'area_type' => 'radius',
            'centroid_lat' => 4.8156,
            'centroid_lng' => 7.0498,
            'radius_meters' => 3000,
        ])->assertCreated()->json('coverage.id');

        $this->getJson('/api/provider/coverage')
            ->assertOk()
            ->assertJsonCount(1, 'coverage');

        $this->deleteJson('/api/provider/coverage/'.$id)
            ->assertOk()
            ->assertJsonPath('coverage.is_active', false);

        $this->assertDatabaseHas('provider_coverage_areas', [
            'id' => $id,
            'is_active' => 0,
        ]);
        $this->assertSame(1, ProviderCoverageArea::query()->count());
    }

    public function test_radius_coverage_saves_and_upserts_without_duplicates(): void
    {
        [$user] = $this->providerReady('+2348040000005');
        Sanctum::actingAs($user);

        $first = $this->postJson('/api/provider/coverage', [
            'area_type' => 'radius',
            'centroid_lat' => 4.8156,
            'centroid_lng' => 7.0498,
            'radius_meters' => 5000,
        ])->assertCreated()
            ->assertJsonPath('coverage.area_type', 'radius')
            ->assertJsonPath('coverage.radius_meters', 5000)
            ->assertJsonPath('coverage.is_active', true)
            ->json('coverage.id');

        $second = $this->postJson('/api/provider/coverage', [
            'area_type' => 'radius',
            'centroid_lat' => 4.82,
            'centroid_lng' => 7.05,
            'radius_meters' => 10000,
        ])->assertSuccessful()
            ->assertJsonPath('coverage.id', $first)
            ->assertJsonPath('coverage.radius_meters', 10000)
            ->json('coverage.id');

        $this->assertSame($first, $second);
        $this->assertSame(1, ProviderCoverageArea::query()->where('is_active', true)->count());
        $this->assertDatabaseHas('provider_coverage_areas', [
            'id' => $first,
            'radius_meters' => 10000,
            'is_active' => 1,
        ]);
    }

    /**
     * @return array{0: User, 1: ProviderProfile}
     */
    private function providerReady(string $phone): array
    {
        $user = User::factory()->create(['phone' => $phone]);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'display_name' => 'Coverage Pro',
            'profile_type' => 'individual',
            'onboarding_state' => 'details_submitted',
        ]);

        return [$user, $provider];
    }
}
