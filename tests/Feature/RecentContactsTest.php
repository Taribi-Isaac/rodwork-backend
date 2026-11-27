<?php

namespace Tests\Feature;

use App\Models\ContactReference;
use App\Models\ProviderProfile;
use App\Models\Review;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RecentContactsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_lists_visible_contact_references_for_customer(): void
    {
        $customer = User::factory()->create();
        $other = User::factory()->create();
        $providerUser = User::factory()->create();
        $provider = ProviderProfile::factory()->create([
            'user_id' => $providerUser->id,
            'display_name' => 'Recent Pro',
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
        ]);

        $visible = ContactReference::query()->create([
            'provider_id' => $provider->id,
            'customer_user_id' => $customer->id,
            'initiated_at' => now()->subHour(),
            'provider_facing_visible_until' => now()->addDays(2),
            'ordinary_reference_expires_at' => now()->addDays(30),
        ]);
        ContactReference::query()->create([
            'provider_id' => $provider->id,
            'customer_user_id' => $customer->id,
            'initiated_at' => now()->subDays(10),
            'provider_facing_visible_until' => now()->subDay(),
            'ordinary_reference_expires_at' => now()->addDays(20),
        ]);
        ContactReference::query()->create([
            'provider_id' => $provider->id,
            'customer_user_id' => $other->id,
            'initiated_at' => now()->subHour(),
            'provider_facing_visible_until' => now()->addDays(2),
            'ordinary_reference_expires_at' => now()->addDays(30),
        ]);

        Review::query()->create([
            'provider_id' => $provider->id,
            'customer_user_id' => $customer->id,
            'contact_reference_id' => $visible->id,
            'rating' => 5,
            'text' => 'Great work',
        ]);

        Sanctum::actingAs($customer);
        $response = $this->getJson('/api/contacts/recent')->assertOk();

        $data = $response->json('data');
        $this->assertCount(1, $data);
        $this->assertSame($visible->id, $data[0]['id']);
        $this->assertSame('Recent Pro', $data[0]['display_name']);
        $this->assertTrue($data[0]['has_review']);
        $this->assertArrayHasKey('photo_url', $data[0]);
        $this->assertArrayHasKey('created_at', $data[0]);
    }

    public function test_recent_contacts_requires_auth(): void
    {
        $this->getJson('/api/contacts/recent')->assertUnauthorized();
    }
}
