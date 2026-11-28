<?php

namespace Tests\Feature;

use App\Contracts\RecoveryEmailSender;
use App\Models\AuditEvent;
use App\Models\ProviderProfile;
use App\Models\User;
use App\Services\RecordingRecoveryEmailSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProviderProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    private RecordingRecoveryEmailSender $mail;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mail = $this->app->make(RecoveryEmailSender::class);
        $this->assertInstanceOf(RecordingRecoveryEmailSender::class, $this->mail);
    }

    public function test_edit_display_name_succeeds(): void
    {
        [$user, $profile] = $this->individualProvider();
        Sanctum::actingAs($user);

        $this->patchJson('/api/provider/profile', [
            'display_name' => 'New Display',
            'bio' => 'I fix things fast.',
        ])
            ->assertOk()
            ->assertJsonPath('profile.display_name', 'New Display')
            ->assertJsonPath('profile.bio', 'I fix things fast.')
            ->assertJsonMissing(['requires_email_verification' => true]);

        $this->assertSame('New Display', $profile->fresh()->display_name);
        $this->assertTrue(
            AuditEvent::query()->where('action', 'provider.profile_updated')->exists()
        );
    }

    public function test_edit_phone_is_rejected(): void
    {
        [$user] = $this->individualProvider();
        Sanctum::actingAs($user);

        $this->patchJson('/api/provider/profile', [
            'display_name' => 'Keep Name',
            'phone' => '+2348099999999',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonPath(
                'message',
                'Phone number cannot be changed here. Contact support to change it.',
            );
    }

    public function test_edit_recovery_email_triggers_verification(): void
    {
        [$user] = $this->individualProvider([
            'recovery_email' => 'old@example.com',
            'recovery_email_verified_at' => now()->subDay(),
        ]);
        Sanctum::actingAs($user);

        $this->patchJson('/api/provider/profile', [
            'display_name' => 'Keep Name',
            'recovery_email' => 'new@example.com',
        ])
            ->assertOk()
            ->assertJsonPath('requires_email_verification', true)
            ->assertJsonPath('profile.recovery_email', 'new@example.com');

        $this->assertNull($user->fresh()->recovery_email_verified_at);
        $this->assertSame('new@example.com', $user->fresh()->recovery_email);
        $token = $this->mail->lastTokenFor('new@example.com');
        $this->assertNotNull($token);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $token);
    }

    public function test_edit_bio_succeeds(): void
    {
        [$user, $profile] = $this->individualProvider();
        Sanctum::actingAs($user);

        $this->patchJson('/api/provider/profile', [
            'display_name' => $profile->display_name,
            'bio' => str_repeat('a', 200),
        ])
            ->assertOk()
            ->assertJsonPath('profile.bio', str_repeat('a', 200));
    }

    public function test_business_can_edit_business_name(): void
    {
        [$user, $profile] = $this->businessProvider();
        Sanctum::actingAs($user);

        $this->patchJson('/api/provider/profile', [
            'display_name' => 'Shop Front',
            'business_name' => 'Acme Plumbing Ltd',
        ])
            ->assertOk()
            ->assertJsonPath('profile.business_name', 'Acme Plumbing Ltd');

        $this->assertSame('Acme Plumbing Ltd', $profile->fresh()->business_name);
    }

    public function test_individual_cannot_set_business_name(): void
    {
        [$user] = $this->individualProvider();
        Sanctum::actingAs($user);

        $this->patchJson('/api/provider/profile', [
            'display_name' => 'Solo Tech',
            'business_name' => 'Should Not Stick',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'business_name_not_allowed');
    }

    public function test_get_own_profile_includes_phone_and_portfolio_urls(): void
    {
        [$user, $profile] = $this->individualProvider(['phone' => '+2348011111111']);
        $profile->forceFill([
            'bio' => 'Hello',
            'portfolio_images' => ['providers/1/portfolio_a.jpg'],
        ])->save();
        Sanctum::actingAs($user);

        $this->getJson('/api/provider/profile')
            ->assertOk()
            ->assertJsonPath('profile.phone', '+2348011111111')
            ->assertJsonPath('profile.bio', 'Hello')
            ->assertJsonPath('profile.portfolio_images.0', 'providers/1/portfolio_a.jpg')
            ->assertJsonStructure(['profile' => ['portfolio_image_urls']]);
    }

    public function test_unauthenticated_profile_update_rejected(): void
    {
        $this->patchJson('/api/provider/profile', [
            'display_name' => 'Nope',
        ])->assertStatus(401);
    }

    /**
     * @param  array<string, mixed>  $userAttrs
     * @return array{0: User, 1: ProviderProfile}
     */
    private function individualProvider(array $userAttrs = []): array
    {
        $user = User::factory()->create(array_merge([
            'phone' => '+2348010000099',
            'recovery_email' => 'provider@example.com',
            'recovery_email_verified_at' => now(),
        ], $userAttrs));

        $profile = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'display_name' => 'Solo Tech',
            'profile_type' => 'individual',
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
        ]);

        return [$user, $profile];
    }

    /**
     * @return array{0: User, 1: ProviderProfile}
     */
    private function businessProvider(): array
    {
        $user = User::factory()->create([
            'phone' => '+2348010000088',
            'recovery_email' => 'biz@example.com',
            'recovery_email_verified_at' => now(),
        ]);

        $profile = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'display_name' => 'Shop Front',
            'profile_type' => 'business',
            'business_name' => 'Old Biz',
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
        ]);

        return [$user, $profile];
    }
}
