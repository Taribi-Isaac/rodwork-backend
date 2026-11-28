<?php

namespace App\Console\Commands;

use App\Contracts\SmsSender;
use App\Models\AuditEvent;
use App\Models\ProviderProfile;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class RemindEmailVerification extends Command
{
    protected $signature = 'rodwork:remind-email-verification';

    protected $description = 'Remind providers to verify recovery email; auto-suspend after deadline.';

    public function __construct(
        private readonly SmsSender $sms,
        private readonly AuditLogger $auditLogger,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $reminded = $this->sendGentleReminders();
        $suspended = $this->suspendOverdue();

        $this->info("Reminders sent: {$reminded}; auto-suspended: {$suspended}");

        return self::SUCCESS;
    }

    private function sendGentleReminders(): int
    {
        $count = 0;
        $windowStart = now();
        $windowEnd = now()->addDays(2);

        $profiles = ProviderProfile::query()
            ->with('user')
            ->where('onboarding_state', ProviderProfile::STATE_DISCOVERABLE)
            ->whereNotNull('recovery_email_required_by')
            ->where('recovery_email_required_by', '>', $windowStart)
            ->where('recovery_email_required_by', '<=', $windowEnd)
            ->get();

        foreach ($profiles as $profile) {
            $user = $profile->user;
            if ($user === null || ! filled($user->phone)) {
                continue;
            }
            if ($user->recovery_email_verified_at !== null) {
                continue;
            }
            if ($this->alreadyRemindedToday($profile->id)) {
                continue;
            }

            $daysLeft = max(1, (int) now()->diffInDays($profile->recovery_email_required_by, false));
            $message = "Rodwork reminder: verify your email within {$daysLeft} day(s) to keep your profile active.";

            try {
                $this->sms->sendMessage((string) $user->phone, $message);
            } catch (Throwable) {
                continue;
            }

            $this->auditLogger->write(
                actorUserId: null,
                action: 'recovery_email.reminder_sent',
                targetType: $profile,
                targetId: $profile->id,
                reason: 'gentle_reminder',
                metadata: ['days_left' => $daysLeft],
            );
            $count++;
        }

        return $count;
    }

    private function suspendOverdue(): int
    {
        $count = 0;

        $profiles = ProviderProfile::query()
            ->with('user')
            ->where('onboarding_state', ProviderProfile::STATE_DISCOVERABLE)
            ->whereNotNull('recovery_email_required_by')
            ->where('recovery_email_required_by', '<=', now())
            ->get();

        foreach ($profiles as $profile) {
            $user = $profile->user;
            if ($user === null) {
                continue;
            }
            if ($user->recovery_email_verified_at !== null
                && filled($user->recovery_email)
            ) {
                // Verified late; clear deadline without suspending.
                $profile->forceFill(['recovery_email_required_by' => null])->save();

                continue;
            }

            DB::transaction(function () use ($profile, $user, &$count) {
                /** @var ProviderProfile $locked */
                $locked = ProviderProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
                if ($locked->onboarding_state !== ProviderProfile::STATE_DISCOVERABLE) {
                    return;
                }
                if ($locked->recovery_email_required_by === null
                    || $locked->recovery_email_required_by->isFuture()
                ) {
                    return;
                }

                /** @var User $lockedUser */
                $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

                $locked->forceFill([
                    'onboarding_state' => ProviderProfile::STATE_SUSPENDED,
                    'is_discoverable' => false,
                ])->save();

                if ($lockedUser->account_status === 'active') {
                    $lockedUser->forceFill(['account_status' => 'suspended'])->save();
                }

                $this->auditLogger->write(
                    actorUserId: null,
                    action: 'provider.auto_suspended_email',
                    targetType: $locked,
                    targetId: $locked->id,
                    reason: 'recovery_email_deadline_missed',
                    metadata: [
                        'recovery_email_required_by' => optional($locked->recovery_email_required_by)?->toIso8601String(),
                    ],
                );

                if (filled($lockedUser->phone)) {
                    try {
                        $this->sms->sendMessage(
                            (string) $lockedUser->phone,
                            'Your Rodwork profile has been paused to protect your account. Verify your email to continue receiving customer calls.',
                        );
                    } catch (Throwable) {
                        // Ignore SMS failures after state change.
                    }
                }

                $count++;
            });
        }

        return $count;
    }

    private function alreadyRemindedToday(int $providerId): bool
    {
        return AuditEvent::query()
            ->where('action', 'recovery_email.reminder_sent')
            ->where('target_type', (new ProviderProfile)->getMorphClass())
            ->where('target_id', $providerId)
            ->where('created_at', '>=', now()->startOfDay())
            ->exists();
    }
}
