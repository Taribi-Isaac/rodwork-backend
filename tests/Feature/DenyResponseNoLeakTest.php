<?php

namespace Tests\Feature;

use App\Models\ContactReference;
use App\Models\ProviderAvailability;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Defense-in-depth: deny body must not leak internal availability/account words
 * except via intentional plain-language labels (which themselves must not
 * contain the raw tokens paused/offline/suspended/reviewing).
 */
class DenyResponseNoLeakTest extends TestCase
{
    use RefreshDatabase;

    private const INSIDE_LAT = 4.8156;

    private const INSIDE_LNG = 7.0498;

    private const OUTSIDE_LAT = 6.5244;

    private const OUTSIDE_LNG = 3.3792;

    private const ALLOWED_KEYS = ['decision', 'reason_code', 'provider_unavailable_label'];

    private const SENSITIVE = ['paused', 'offline', 'suspended', 'reviewing'];

    private const NOT_TAKING = 'This provider is not taking calls right now. Try again later.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_paused_deny_no_leak(): void
    {
        $this->assertDenyNoLeak(
            case: 'paused',
            setup: function (ProviderProfile $p): void {
                ProviderAvailability::query()->where('provider_id', $p->id)->update([
                    'is_available' => false,
                    'unavailable_reason' => 'paused',
                ]);
            },
            expectedReason: 'provider_unavailable',
            expectedLabel: self::NOT_TAKING,
        );
    }

    public function test_offline_deny_no_leak(): void
    {
        $this->assertDenyNoLeak(
            case: 'offline',
            setup: function (ProviderProfile $p): void {
                ProviderAvailability::query()->where('provider_id', $p->id)->update([
                    'is_available' => false,
                    'unavailable_reason' => 'offline',
                ]);
            },
            expectedReason: 'provider_unavailable',
            expectedLabel: self::NOT_TAKING,
        );
    }

    public function test_suspended_deny_no_leak(): void
    {
        $this->assertDenyNoLeak(
            case: 'suspended',
            setup: function (ProviderProfile $p): void {
                $p->user->forceFill(['account_status' => 'suspended'])->save();
            },
            expectedReason: 'provider_unavailable',
            expectedLabel: 'Provider unavailable',
        );
    }

    public function test_reviewing_deny_no_leak(): void
    {
        $this->assertDenyNoLeak(
            case: 'reviewing',
            setup: function (ProviderProfile $p): void {
                ProviderAvailability::query()->where('provider_id', $p->id)->update([
                    'is_available' => false,
                    'unavailable_reason' => 'reviewing',
                ]);
            },
            expectedReason: 'provider_unavailable',
            expectedLabel: 'Provider unavailable',
        );
    }

    public function test_outside_coverage_deny_no_leak(): void
    {
        $this->assertDenyNoLeak(
            case: 'outside',
            setup: function (ProviderProfile $p): void {},
            expectedReason: 'outside_declared_coverage',
            expectedLabel: 'Provider unavailable',
            lat: self::OUTSIDE_LAT,
            lng: self::OUTSIDE_LNG,
        );
    }

    private function assertDenyNoLeak(
        string $case,
        callable $setup,
        string $expectedReason,
        string $expectedLabel,
        float $lat = self::INSIDE_LAT,
        float $lng = self::INSIDE_LNG,
    ): void {
        [$customer, $provider, $contact] = $this->readyPair($case);
        $setup($provider);

        Sanctum::actingAs($customer);
        $response = $this->postJson('/api/calls/authorize', [
            'provider_id' => $provider->id,
            'contact_reference_id' => $contact->id,
            'client_idempotency_key' => 'noleak-'.$case,
            'customer_lat' => $lat,
            'customer_lng' => $lng,
        ])->assertOk()
            ->assertJsonPath('decision', 'deny')
            ->assertJsonPath('reason_code', $expectedReason)
            ->assertJsonPath('provider_unavailable_label', $expectedLabel);

        $json = $response->json();
        $this->assertIsArray($json);
        foreach (array_keys($json) as $key) {
            $this->assertContains($key, self::ALLOWED_KEYS, "Unexpected deny field: {$key}");
        }

        foreach (self::SENSITIVE as $word) {
            foreach ($json as $field => $value) {
                if (! is_string($value)) {
                    continue;
                }
                $this->assertStringNotContainsStringIgnoringCase(
                    $word,
                    $value,
                    "Deny field '{$field}' leaked internal word '{$word}'",
                );
            }
        }
    }

    /**
     * @return array{0: User, 1: ProviderProfile, 2: ContactReference}
     */
    private function readyPair(string $suffix): array
    {
        $n = abs(crc32($suffix)) % 90 + 10;
        $customer = User::factory()->create(['phone' => '+23480971000'.$n]);
        $providerUser = User::factory()->create([
            'phone' => '+23480972000'.$n,
            'account_status' => 'active',
        ]);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $providerUser->id,
            'display_name' => 'No Leak Pro',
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
        $contact = ContactReference::query()->create([
            'provider_id' => $provider->id,
            'customer_user_id' => $customer->id,
            'initiated_at' => now()->subDay(),
            'provider_facing_visible_until' => now()->addDays(29),
            'ordinary_reference_expires_at' => now()->addDays(179),
            'revoked_at' => null,
        ]);

        return [$customer, $provider, $contact];
    }
}
