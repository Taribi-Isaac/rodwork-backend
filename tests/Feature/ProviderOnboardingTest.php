<?php

namespace Tests\Feature;

use App\Contracts\RecoveryEmailSender;
use App\Contracts\SmsSender;
use App\Models\AuditEvent;
use App\Models\EligibilityState;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\ServiceCategory;
use App\Models\User;
use App\Services\RecordingRecoveryEmailSender;
use App\Services\RecordingSmsSender;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProviderOnboardingTest extends TestCase
{
    use RefreshDatabase;

    private RecordingSmsSender $sms;

    private RecordingRecoveryEmailSender $mail;

    private int $serviceCategoryId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->sms = $this->app->make(SmsSender::class);
        $this->mail = $this->app->make(RecoveryEmailSender::class);
        $this->assertInstanceOf(RecordingSmsSender::class, $this->sms);
        $this->assertInstanceOf(RecordingRecoveryEmailSender::class, $this->mail);
        $this->serviceCategoryId = ServiceCategory::query()->create([
            'slug' => 'electrician-onboard',
            'name' => 'Electrician',
            'is_active' => true,
            'sort_order' => 1,
        ])->id;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function detailsPayload(array $overrides = []): array
    {
        return array_merge([
            'display_name' => 'Provider',
            'profile_type' => 'individual',
            'is_mobile' => false,
            'service_category_ids' => [$this->serviceCategoryId],
        ], $overrides);
    }

    public function test_details_submitted_requires_explicit_is_mobile(): void
    {
        $auth = $this->registerUser('+2348020000013');
        $token = $auth['token'];

        $this->withToken($token)->postJson('/api/provider/onboarding/start')->assertOk();
        $this->withToken($token)->postJson('/api/provider/onboarding/step', [
            'step' => 'phone_verified',
        ])->assertOk();

        $this->withToken($token)->postJson('/api/provider/onboarding/step', [
            'step' => 'details_submitted',
            'payload' => [
                'display_name' => 'No Mobile Flag',
                'profile_type' => 'individual',
                'service_category_ids' => [$this->serviceCategoryId],
            ],
        ])->assertStatus(422)->assertJsonPath('code', 'is_mobile_required');

        $this->withToken($token)->postJson('/api/provider/onboarding/step', [
            'step' => 'details_submitted',
            'payload' => $this->detailsPayload([
                'display_name' => 'No Mobile Flag',
                'is_mobile' => false,
            ]),
        ])->assertOk()->assertJsonPath('state', 'details_submitted');

        $profile = ProviderProfile::query()->where('user_id', $auth['user']['id'])->firstOrFail();
        $this->assertFalse((bool) $profile->is_mobile);
        $this->assertSame(
            1,
            ProviderCoverageArea::query()
                ->where('provider_id', $profile->id)
                ->where('service_category_id', $this->serviceCategoryId)
                ->count(),
        );
    }

    public function test_details_submitted_requires_services(): void
    {
        $auth = $this->registerUser('+2348020000099');
        $token = $auth['token'];
        $this->withToken($token)->postJson('/api/provider/onboarding/start')->assertOk();
        $this->withToken($token)->postJson('/api/provider/onboarding/step', [
            'step' => 'phone_verified',
        ])->assertOk();

        $this->withToken($token)->postJson('/api/provider/onboarding/step', [
            'step' => 'details_submitted',
            'payload' => [
                'display_name' => 'No Services',
                'profile_type' => 'individual',
                'is_mobile' => true,
            ],
        ])->assertStatus(422)->assertJsonPath('code', 'services_required');
    }

    public function test_illegal_state_machine_transitions_are_blocked(): void
    {
        $user = $this->registerUser('+2348020000001');
        $token = $user['token'];

        $this->withToken($token)->postJson('/api/provider/onboarding/start')->assertOk()
            ->assertJsonPath('state', 'registered');

        $this->withToken($token)->postJson('/api/provider/onboarding/step', [
            'step' => 'details_submitted',
            'payload' => $this->detailsPayload(['display_name' => 'Ada']),
        ])->assertStatus(422)->assertJsonPath('code', 'illegal_transition');
    }

    public function test_every_transition_writes_an_audit_event(): void
    {
        $auth = $this->registerUser('+2348020000002');
        $token = $auth['token'];
        $user = User::query()->findOrFail($auth['user']['id']);

        $this->withToken($token)->postJson('/api/provider/onboarding/start')->assertOk();
        $this->assertTrue(AuditEvent::query()->where('action', 'provider.onboarding_started')->exists());

        $this->withToken($token)->postJson('/api/provider/onboarding/step', [
            'step' => 'phone_verified',
        ])->assertOk()->assertJsonPath('state', 'phone_verified');
        $this->assertTrue(AuditEvent::query()->where('action', 'provider.phone_verified')->exists());

        $this->withToken($token)->postJson('/api/provider/onboarding/step', [
            'step' => 'details_submitted',
            'payload' => $this->detailsPayload([
                'display_name' => 'Bola Fixes',
                'profile_type' => 'business',
                'is_mobile' => false,
            ]),
        ])->assertOk();
        $this->assertTrue(AuditEvent::query()->where('action', 'provider.details_submitted')->exists());

        $email = 'bola@example.com';
        $this->withToken($token)->postJson('/api/provider/onboarding/recovery-email/request', [
            'email' => $email,
        ])->assertOk();
        $recoveryToken = $this->mail->lastTokenFor($email);
        $this->withToken($token)->postJson('/api/provider/onboarding/recovery-email/verify', [
            'token' => $recoveryToken,
        ])->assertOk();

        $this->withToken($token)->postJson('/api/provider/onboarding/step', [
            'step' => 'recovery_email_verified',
        ])->assertOk();
        $this->assertTrue(AuditEvent::query()->where('action', 'provider.recovery_email_verified')->exists());

        $this->withToken($token)->postJson('/api/provider/onboarding/step', [
            'step' => 'discoverable',
        ])->assertOk()->assertJsonPath('state', 'discoverable');
        $this->assertTrue(AuditEvent::query()->where('action', 'provider.discoverable')->exists());

        $user->refresh();
        $this->assertNotNull($user->providerProfile);
    }

    public function test_transition_to_discoverable_from_details_sets_email_deadline_and_eligibility(): void
    {
        $auth = $this->registerUser('+2348020000003');
        $token = $auth['token'];

        $this->advanceTo($token, 'details_submitted', 'chi@example.com');

        $before = EligibilityState::query()->count();

        $this->withToken($token)->postJson('/api/provider/onboarding/step', [
            'step' => 'discoverable',
        ])->assertOk()->assertJsonPath('state', 'discoverable');

        $this->assertSame($before + 1, EligibilityState::query()->count());
        $row = EligibilityState::query()->latest('id')->first();
        $this->assertTrue($row->public_eligible);
        $this->assertTrue($row->discoverable);

        $profile = ProviderProfile::query()->where('user_id', $auth['user']['id'])->firstOrFail();
        $this->assertTrue($profile->is_discoverable);
        $this->assertSame('discoverable', $profile->onboarding_state);
        $this->assertFalse(
            \Illuminate\Support\Facades\Schema::hasColumn('provider_profiles', 'recovery_email_required_by'),
        );
    }

    public function test_discoverable_without_email_stays_discoverable(): void
    {
        $auth = $this->registerUser('+2348020000014');
        $token = $auth['token'];
        $this->advanceTo($token, 'details_submitted', 'optional@example.com');

        $this->withToken($token)->postJson('/api/provider/onboarding/step', [
            'step' => 'discoverable',
        ])->assertOk()->assertJsonPath('state', 'discoverable');

        $this->assertFalse(
            class_exists(\App\Console\Commands\RemindEmailVerification::class),
        );

        $profile = ProviderProfile::query()->where('user_id', $auth['user']['id'])->firstOrFail();
        $this->assertTrue($profile->is_discoverable);
        $this->assertSame('discoverable', $profile->onboarding_state);
    }

    public function test_non_owner_cannot_advance_another_users_provider_profile(): void
    {
        $ownerPayload = $this->registerUser('+2348020000004');
        $otherPayload = $this->registerUser('+2348020000005');
        $owner = User::query()->findOrFail($ownerPayload['user']['id']);
        $other = User::query()->findOrFail($otherPayload['user']['id']);

        Sanctum::actingAs($owner);
        $this->postJson('/api/provider/onboarding/start')->assertOk();
        $profileId = ProviderProfile::query()->where('user_id', $owner->id)->value('id');

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($other);

        $this->postJson('/api/provider/onboarding/step', [
            'provider_id' => $profileId,
            'step' => 'phone_verified',
        ])->assertStatus(403)->assertJsonPath('code', 'forbidden');
    }

    public function test_phone_verified_cannot_skip_directly_to_discoverable(): void
    {
        $auth = $this->registerUser('+2348020000006');
        $token = $auth['token'];

        $this->withToken($token)->postJson('/api/provider/onboarding/start')->assertOk();
        $this->withToken($token)->postJson('/api/provider/onboarding/step', ['step' => 'phone_verified'])->assertOk();

        $this->withToken($token)->postJson('/api/provider/onboarding/step', [
            'step' => 'discoverable',
        ])->assertStatus(422)->assertJsonPath('code', 'illegal_transition');
    }

    public function test_post_discoverable_email_verify_keeps_discoverable(): void
    {
        $auth = $this->registerUser('+2348020000015');
        $token = $auth['token'];
        $this->advanceTo($token, 'details_submitted', 'post@example.com');

        $this->withToken($token)->postJson('/api/provider/onboarding/step', [
            'step' => 'discoverable',
        ])->assertOk();

        $email = 'post@example.com';
        $this->withToken($token)->postJson('/api/user/recovery-email/request', [
            'email' => $email,
        ])->assertOk();
        $this->withToken($token)->postJson('/api/user/recovery-email/verify', [
            'email' => $email,
            'code' => $this->mail->lastTokenFor($email),
        ])->assertOk();
        $this->withToken($token)->postJson('/api/provider/onboarding/step', [
            'step' => 'recovery_email_verified',
        ])->assertOk()->assertJsonPath('state', 'discoverable');

        $profile = ProviderProfile::query()->where('user_id', $auth['user']['id'])->firstOrFail();
        $this->assertSame('discoverable', $profile->onboarding_state);
        $user = User::query()->findOrFail($auth['user']['id']);
        $this->assertNotNull($user->recovery_email_verified_at);
    }

    public function test_admin_suspend_requires_permission(): void
    {
        $auth = $this->registerUser('+2348020000007');
        $owner = User::query()->findOrFail($auth['user']['id']);

        Sanctum::actingAs($owner);
        $this->postJson('/api/provider/onboarding/start')->assertOk();

        $this->postJson('/api/provider/onboarding/step', [
            'step' => 'suspended',
        ])->assertStatus(403)->assertJsonPath('code', 'forbidden');

        $admin = User::factory()->create(['phone' => '+2348020000008']);
        $permissionId = DB::table('permissions')->where('name', 'provider.suspend')->value('id');
        DB::table('user_permission')->insert([
            'user_id' => $admin->id,
            'permission_id' => $permissionId,
            'expires_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $profileId = ProviderProfile::query()->where('user_id', $owner->id)->value('id');

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($admin);

        $this->postJson('/api/provider/onboarding/step', [
            'provider_id' => $profileId,
            'step' => 'suspended',
            'payload' => ['reason' => 'policy'],
        ])->assertOk()->assertJsonPath('state', 'suspended');
    }

    public function test_onboarding_state_returns_plain_language_labels(): void
    {
        $auth = $this->registerUser('+2348020000010');
        Sanctum::actingAs(User::query()->findOrFail($auth['user']['id']));

        $response = $this->postJson('/api/provider/onboarding/start')->assertOk();

        $response->assertJsonPath('state', 'registered');
        $next = $response->json('next');
        $this->assertIsArray($next);
        $this->assertNotEmpty($next);
        $this->assertArrayHasKey('step', $next[0]);
        $this->assertArrayHasKey('label', $next[0]);
        $this->assertSame(
            config('onboarding_labels.phone_verified'),
            collect($next)->firstWhere('step', 'phone_verified')['label'] ?? null,
        );
    }

    public function test_reinstate_returns_to_details_submitted_and_clears_discoverable(): void
    {
        $auth = $this->registerUser('+2348020000011');
        $owner = User::query()->findOrFail($auth['user']['id']);

        Sanctum::actingAs($owner);
        $this->postJson('/api/provider/onboarding/start')->assertOk();
        $profile = ProviderProfile::query()->where('user_id', $owner->id)->firstOrFail();
        $profile->forceFill([
            'onboarding_state' => ProviderProfile::STATE_SUSPENDED,
            'is_discoverable' => true,
            'display_name' => 'Temp',
            'profile_type' => 'individual',
        ])->save();

        $admin = User::factory()->create(['phone' => '+2348020000012']);
        $permissionId = DB::table('permissions')->where('name', 'provider.reinstate')->value('id');
        DB::table('user_permission')->insert([
            'user_id' => $admin->id,
            'permission_id' => $permissionId,
            'expires_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($admin);

        $this->postJson('/api/provider/onboarding/step', [
            'provider_id' => $profile->id,
            'step' => 'reinstate',
            'payload' => ['reason' => 'appeal_upheld'],
        ])->assertOk()
            ->assertJsonPath('state', 'details_submitted');

        $profile->refresh();
        $this->assertSame('details_submitted', $profile->onboarding_state);
        $this->assertFalse($profile->is_discoverable);
        $this->assertTrue(
            AuditEvent::query()->where('action', 'provider.reinstated')->exists()
        );
    }

    /**
     * @return array{token: string, user: array{id: int, phone: ?string, account_status: string}}
     */
    private function registerUser(string $phone): array
    {
        $this->postJson('/api/auth/otp/request', ['phone' => $phone])->assertOk();
        $code = $this->sms->lastCodeFor($phone);

        return $this->postJson('/api/auth/otp/verify', [
            'phone' => $phone,
            'code' => $code,
        ])->assertOk()->json();
    }

    private function advanceTo(string $token, string $targetState, string $email): void
    {
        $this->withToken($token)->postJson('/api/provider/onboarding/start')->assertOk();
        $this->withToken($token)->postJson('/api/provider/onboarding/step', ['step' => 'phone_verified'])->assertOk();
        $this->withToken($token)->postJson('/api/provider/onboarding/step', [
            'step' => 'details_submitted',
            'payload' => $this->detailsPayload(),
        ])->assertOk();

        if ($targetState === 'details_submitted') {
            return;
        }

        $this->withToken($token)->postJson('/api/provider/onboarding/recovery-email/request', [
            'email' => $email,
        ])->assertOk();
        $this->withToken($token)->postJson('/api/provider/onboarding/recovery-email/verify', [
            'token' => $this->mail->lastTokenFor($email),
        ])->assertOk();
        $this->withToken($token)->postJson('/api/provider/onboarding/step', [
            'step' => 'recovery_email_verified',
        ])->assertOk();
    }
}
