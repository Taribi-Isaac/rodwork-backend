<?php

namespace Tests\Feature;

use App\Contracts\SmsSender;
use App\Models\AuditEvent;
use App\Models\ProviderProfile;
use App\Models\User;
use App\Services\RecordingSmsSender;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class RemindEmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    private RecordingSmsSender $sms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->sms = $this->app->make(SmsSender::class);
        $this->assertInstanceOf(RecordingSmsSender::class, $this->sms);
    }

    public function test_provider_auto_suspended_after_seven_day_deadline(): void
    {
        Carbon::setTestNow('2026-11-28 04:00:00');

        $user = User::factory()->create([
            'phone' => '+2348099900001',
            'account_status' => 'active',
            'recovery_email' => null,
            'recovery_email_verified_at' => null,
        ]);
        $profile = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
            'recovery_email_required_by' => now()->subMinute(),
        ]);

        Artisan::call('rodwork:remind-email-verification');

        $profile->refresh();
        $user->refresh();
        $this->assertSame(ProviderProfile::STATE_SUSPENDED, $profile->onboarding_state);
        $this->assertFalse((bool) $profile->is_discoverable);
        $this->assertSame('suspended', $user->account_status);
        $this->assertTrue(
            AuditEvent::query()->where('action', 'provider.auto_suspended_email')->exists()
        );
        $this->assertStringContainsString(
            'paused to protect your account',
            (string) $this->sms->lastMessageFor('+2348099900001'),
        );
    }

    public function test_gentle_reminder_sent_near_deadline(): void
    {
        Carbon::setTestNow('2026-11-28 04:00:00');

        $user = User::factory()->create([
            'phone' => '+2348099900002',
            'account_status' => 'active',
            'recovery_email_verified_at' => null,
        ]);
        ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
            'recovery_email_required_by' => now()->addDay(),
        ]);

        Artisan::call('rodwork:remind-email-verification');

        $this->assertTrue(
            AuditEvent::query()->where('action', 'recovery_email.reminder_sent')->exists()
        );
        $this->assertStringContainsString(
            'verify your email',
            strtolower((string) $this->sms->lastMessageFor('+2348099900002')),
        );
    }
}
