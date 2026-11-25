<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\ContactReference;
use App\Models\ProviderProfile;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_create_a_review(): void
    {
        [$customer, $provider, $ref] = $this->seedContactPair();

        Sanctum::actingAs($customer);

        $this->postJson('/api/reviews', [
            'provider_id' => $provider->id,
            'contact_reference_id' => $ref->id,
            'rating' => 5,
            'text' => 'Fast and careful work.',
        ])
            ->assertCreated()
            ->assertJsonPath('review.rating', 5)
            ->assertJsonPath('review.text', 'Fast and careful work.')
            ->assertJsonStructure([
                'review' => [
                    'id',
                    'rating',
                    'text',
                    'provider_response',
                    'created_at',
                    'customer_name_masked',
                ],
            ]);

        $this->assertDatabaseHas('reviews', [
            'provider_id' => $provider->id,
            'customer_user_id' => $customer->id,
            'rating' => 5,
        ]);
        $this->assertTrue(AuditEvent::query()->where('action', 'review_created')->exists());
    }

    public function test_customer_cannot_create_review_without_valid_contact_ref(): void
    {
        [$customer, $provider] = $this->seedContactPair();
        $other = User::factory()->create();
        $foreignRef = ContactReference::query()->create([
            'provider_id' => $provider->id,
            'customer_user_id' => $other->id,
            'initiated_at' => now(),
            'provider_facing_visible_until' => now()->addDays(30),
            'ordinary_reference_expires_at' => now()->addDays(180),
        ]);

        Sanctum::actingAs($customer);

        $this->postJson('/api/reviews', [
            'provider_id' => $provider->id,
            'contact_reference_id' => $foreignRef->id,
            'rating' => 4,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_contact_reference');

        $this->postJson('/api/reviews', [
            'provider_id' => $provider->id,
            'contact_reference_id' => 999999,
            'rating' => 4,
        ])->assertStatus(422);
    }

    public function test_second_review_upserts_instead_of_creating_two(): void
    {
        [$customer, $provider, $ref] = $this->seedContactPair();
        Sanctum::actingAs($customer);

        $this->postJson('/api/reviews', [
            'provider_id' => $provider->id,
            'contact_reference_id' => $ref->id,
            'rating' => 3,
            'text' => 'Okay',
        ])->assertCreated();

        $this->postJson('/api/reviews', [
            'provider_id' => $provider->id,
            'contact_reference_id' => $ref->id,
            'rating' => 5,
            'text' => 'Actually excellent',
        ])
            ->assertCreated()
            ->assertJsonPath('review.rating', 5)
            ->assertJsonPath('review.text', 'Actually excellent');

        $this->assertSame(1, Review::query()->where('provider_id', $provider->id)->count());
        $this->assertTrue(AuditEvent::query()->where('action', 'review_updated')->exists());
    }

    public function test_provider_can_respond_to_own_review(): void
    {
        [$customer, $provider, $ref] = $this->seedContactPair();
        Sanctum::actingAs($customer);
        $created = $this->postJson('/api/reviews', [
            'provider_id' => $provider->id,
            'contact_reference_id' => $ref->id,
            'rating' => 4,
            'text' => 'Good job',
        ])->assertCreated()->json('review');

        $owner = $provider->user;
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($owner);

        $this->postJson('/api/provider/reviews/'.$created['id'].'/response', [
            'response_text' => 'Thank you for calling!',
        ])
            ->assertOk()
            ->assertJsonPath('review.provider_response', 'Thank you for calling!');

        $this->assertTrue(
            AuditEvent::query()->where('action', 'review_response_posted')->exists()
        );
    }

    public function test_provider_cannot_respond_to_another_providers_review(): void
    {
        [$customer, $provider, $ref] = $this->seedContactPair();
        Sanctum::actingAs($customer);
        $created = $this->postJson('/api/reviews', [
            'provider_id' => $provider->id,
            'contact_reference_id' => $ref->id,
            'rating' => 4,
        ])->assertCreated()->json('review');

        $stranger = User::factory()->create();
        ProviderProfile::factory()->create([
            'user_id' => $stranger->id,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
            'display_name' => 'Other',
        ]);

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($stranger);

        $this->postJson('/api/provider/reviews/'.$created['id'].'/response', [
            'response_text' => 'Not mine',
        ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'forbidden');
    }

    public function test_public_provider_reviews_list_includes_average(): void
    {
        [$customer, $provider, $ref] = $this->seedContactPair();
        Sanctum::actingAs($customer);
        $this->postJson('/api/reviews', [
            'provider_id' => $provider->id,
            'contact_reference_id' => $ref->id,
            'rating' => 4,
            'text' => 'Solid',
        ])->assertCreated();

        $this->app['auth']->forgetGuards();

        $this->getJson('/api/providers/'.$provider->id.'/reviews')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('average_rating', 4)
            ->assertJsonPath('data.0.rating', 4)
            ->assertJsonStructure([
                'data' => [
                    ['rating', 'text', 'created_at', 'customer_name_masked', 'provider_response'],
                ],
                'average_rating',
                'total',
            ]);
    }

    /**
     * @return array{0: User, 1: ProviderProfile, 2: ContactReference}
     */
    private function seedContactPair(): array
    {
        $customer = User::factory()->create(['phone' => '+2348011111111']);
        $owner = User::factory()->create(['phone' => '+2348022222222']);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $owner->id,
            'display_name' => 'Ada Plumbing',
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
            'is_mobile' => true,
        ]);
        $ref = ContactReference::query()->create([
            'provider_id' => $provider->id,
            'customer_user_id' => $customer->id,
            'initiated_at' => now(),
            'provider_facing_visible_until' => now()->addDays(30),
            'ordinary_reference_expires_at' => now()->addDays(180),
        ]);

        return [$customer, $provider, $ref];
    }
}
