<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\ContactReference;
use App\Models\ProviderAvailability;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\ServiceCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CallAuthServiceCategoryTest extends TestCase
{
    use RefreshDatabase;

    private const INSIDE_LAT = 6.45;

    private const INSIDE_LNG = 3.39;

    public function test_specific_coverage_allows_authorize_without_category_recent_path(): void
    {
        [$customer, $provider, $electric] = $this->providerWithCategory();
        $contact = $this->contact($customer, $provider);
        Sanctum::actingAs($customer);

        $this->postJson('/api/calls/authorize', $this->payload($provider, $contact, 'idem-recent-null'))
            ->assertOk()
            ->assertJsonPath('decision', 'allow');
    }

    public function test_matching_service_category_allows(): void
    {
        [$customer, $provider, $electric] = $this->providerWithCategory();
        $contact = $this->contact($customer, $provider);
        Sanctum::actingAs($customer);

        $this->postJson('/api/calls/authorize', $this->payload(
            $provider,
            $contact,
            'idem-match-electric',
            $electric->id,
        ))->assertOk()->assertJsonPath('decision', 'allow');
    }

    public function test_mismatched_service_category_denies(): void
    {
        [$customer, $provider, $electric] = $this->providerWithCategory();
        $plumber = ServiceCategory::query()->create([
            'slug' => 'plumber-auth-'.uniqid(),
            'name' => 'Plumber',
            'is_active' => true,
            'sort_order' => 2,
        ]);
        $contact = $this->contact($customer, $provider);
        Sanctum::actingAs($customer);

        $this->postJson('/api/calls/authorize', $this->payload(
            $provider,
            $contact,
            'idem-mismatch-plumb',
            $plumber->id,
        ))->assertOk()
            ->assertJsonPath('decision', 'deny')
            ->assertJsonPath('reason_code', 'service_category_mismatch')
            ->assertJsonPath(
                'provider_unavailable_label',
                "This provider doesn't offer that service.",
            );

        $this->assertTrue(
            AuditEvent::query()
                ->where('action', 'call_denied')
                ->where('reason', 'service_category_mismatch')
                ->exists(),
        );
        $meta = AuditEvent::query()
            ->where('action', 'call_denied')
            ->where('reason', 'service_category_mismatch')
            ->latest('id')
            ->value('metadata');
        $this->assertIsArray($meta);
        $this->assertSame($plumber->id, (int) ($meta['service_category_id'] ?? 0));
    }

    public function test_multi_service_provider_allows_each_declared_category(): void
    {
        [$customer, $provider, $electric, $solar] = $this->multiServiceProvider();
        $contact = $this->contact($customer, $provider);
        Sanctum::actingAs($customer);

        $this->postJson('/api/calls/authorize', $this->payload(
            $provider,
            $contact,
            'idem-multi-electric',
            $electric->id,
        ))->assertOk()->assertJsonPath('decision', 'allow');

        $this->postJson('/api/calls/authorize', $this->payload(
            $provider,
            $contact,
            'idem-multi-solar',
            $solar->id,
        ))->assertOk()->assertJsonPath('decision', 'allow');
    }

    public function test_admin_null_coverage_allows_any_category(): void
    {
        [$customer, $provider] = $this->providerWithNullCoverage();
        $any = ServiceCategory::query()->create([
            'slug' => 'any-auth-'.uniqid(),
            'name' => 'Any Service',
            'is_active' => true,
            'sort_order' => 9,
        ]);
        $contact = $this->contact($customer, $provider);
        Sanctum::actingAs($customer);

        $this->postJson('/api/calls/authorize', $this->payload(
            $provider,
            $contact,
            'idem-all-services',
            $any->id,
        ))->assertOk()->assertJsonPath('decision', 'allow');
    }

    public function test_active_for_service_scope(): void
    {
        [, $provider, $electric] = $this->providerWithCategory();
        $plumber = ServiceCategory::query()->create([
            'slug' => 'plumber-scope-'.uniqid(),
            'name' => 'Plumber',
            'is_active' => true,
            'sort_order' => 3,
        ]);

        $this->assertSame(
            1,
            ProviderCoverageArea::query()
                ->where('provider_id', $provider->id)
                ->activeForService($electric->id)
                ->count(),
        );
        $this->assertSame(
            0,
            ProviderCoverageArea::query()
                ->where('provider_id', $provider->id)
                ->activeForService($plumber->id)
                ->count(),
        );
        $this->assertSame(
            1,
            ProviderCoverageArea::query()
                ->where('provider_id', $provider->id)
                ->activeForService(null)
                ->count(),
        );

        ProviderCoverageArea::query()->create([
            'provider_id' => $provider->id,
            'service_category_id' => null,
            'area_type' => 'radius',
            'centroid_lat' => self::INSIDE_LAT,
            'centroid_lng' => self::INSIDE_LNG,
            'radius_meters' => 10000,
            'is_active' => true,
        ]);
        // Plumber matches only the admin null/"all services" row (not electrician).
        $this->assertSame(
            1,
            ProviderCoverageArea::query()
                ->where('provider_id', $provider->id)
                ->activeForService($plumber->id)
                ->count(),
        );
    }

    /**
     * @return array{0: User, 1: ProviderProfile, 2: ServiceCategory}
     */
    private function providerWithCategory(): array
    {
        $electric = ServiceCategory::query()->create([
            'slug' => 'electrician-auth-'.uniqid(),
            'name' => 'Electrician',
            'is_active' => true,
            'sort_order' => 1,
        ]);
        [$customer, $provider] = $this->basePair();
        ProviderCoverageArea::query()->create([
            'provider_id' => $provider->id,
            'service_category_id' => $electric->id,
            'area_type' => 'radius',
            'centroid_lat' => self::INSIDE_LAT,
            'centroid_lng' => self::INSIDE_LNG,
            'radius_meters' => 50000,
            'is_active' => true,
        ]);

        return [$customer, $provider, $electric];
    }

    /**
     * @return array{0: User, 1: ProviderProfile, 2: ServiceCategory, 3: ServiceCategory}
     */
    private function multiServiceProvider(): array
    {
        $electric = ServiceCategory::query()->create([
            'slug' => 'electrician-ms-'.uniqid(),
            'name' => 'Electrician',
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $solar = ServiceCategory::query()->create([
            'slug' => 'solar-ms-'.uniqid(),
            'name' => 'Solar Installer',
            'is_active' => true,
            'sort_order' => 2,
        ]);
        [$customer, $provider] = $this->basePair();
        foreach ([$electric->id, $solar->id] as $cid) {
            ProviderCoverageArea::query()->create([
                'provider_id' => $provider->id,
                'service_category_id' => $cid,
                'area_type' => 'radius',
                'centroid_lat' => self::INSIDE_LAT,
                'centroid_lng' => self::INSIDE_LNG,
                'radius_meters' => 50000,
                'is_active' => true,
            ]);
        }

        return [$customer, $provider, $electric, $solar];
    }

    /**
     * @return array{0: User, 1: ProviderProfile}
     */
    private function providerWithNullCoverage(): array
    {
        [$customer, $provider] = $this->basePair();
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

    /**
     * @return array{0: User, 1: ProviderProfile}
     */
    private function basePair(): array
    {
        $customer = User::factory()->create(['phone' => '+234809'.random_int(1000000, 9999999)]);
        $providerUser = User::factory()->create([
            'phone' => '+234808'.random_int(1000000, 9999999),
            'account_status' => 'active',
        ]);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $providerUser->id,
            'display_name' => 'Category Gate Pro',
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

    /**
     * @return array<string, mixed>
     */
    private function payload(
        ProviderProfile $provider,
        ContactReference $contact,
        string $idempotencyKey,
        ?int $serviceCategoryId = null,
    ): array {
        $body = [
            'provider_id' => $provider->id,
            'contact_reference_id' => $contact->id,
            'client_idempotency_key' => $idempotencyKey,
            'customer_lat' => self::INSIDE_LAT,
            'customer_lng' => self::INSIDE_LNG,
        ];
        if ($serviceCategoryId !== null) {
            $body['service_category_id'] = $serviceCategoryId;
        }

        return $body;
    }
}
