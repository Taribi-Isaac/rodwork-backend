<?php

namespace App\Services;

use App\Contracts\SmsSender;
use App\Exceptions\ApiException;
use App\Models\ProviderProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class AccountClosureService
{
    public const GRACE_DAYS = 30;

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly SmsSender $sms,
    ) {}

    /**
     * Soft-close: enter 30-day pending_closure grace period.
     *
     * @return array{success: bool, expires_at: string}
     */
    public function requestClosure(User $user, string $reason): array
    {
        return DB::transaction(function () use ($user, $reason) {
            /** @var User $locked */
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($locked->account_status === 'closed') {
                throw new ApiException('account_closed', 'This account is already closed.', 422);
            }

            if ($locked->account_status === 'pending_closure') {
                throw new ApiException(
                    'closure_already_pending',
                    'Account closure is already scheduled.',
                    422,
                );
            }

            $requestedAt = now();
            $expiresAt = $requestedAt->copy()->addDays(self::GRACE_DAYS);

            $locked->forceFill([
                'account_status' => 'pending_closure',
                'closure_requested_at' => $requestedAt,
                'closure_reason' => $reason,
            ])->save();

            $profile = ProviderProfile::query()
                ->where('user_id', $locked->id)
                ->lockForUpdate()
                ->first();

            if ($profile !== null) {
                $profile->forceFill(['is_discoverable' => false])->save();
            }

            $this->auditLogger->write(
                actorUserId: $locked->id,
                action: 'account.closure_requested',
                targetType: $locked,
                targetId: $locked->id,
                reason: $reason,
                metadata: [
                    'provider_id' => $profile?->id,
                    'expires_at' => $expiresAt->toIso8601String(),
                ],
            );

            $this->notify(
                $locked,
                'Your account will be closed in 30 days. Log in anytime to cancel.',
            );

            // Keep session so client can show toast then logout deliberately.
            return [
                'success' => true,
                'expires_at' => $expiresAt->toIso8601String(),
            ];
        });
    }

    /**
     * Cancel a pending closure and restore discoverability when appropriate.
     */
    public function cancelClosure(User $user, ?int $actorUserId = null): void
    {
        DB::transaction(function () use ($user, $actorUserId) {
            /** @var User $locked */
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($locked->account_status !== 'pending_closure') {
                throw new ApiException(
                    'closure_not_pending',
                    'This account is not scheduled for closure.',
                    422,
                );
            }

            $locked->forceFill([
                'account_status' => 'active',
                'closure_requested_at' => null,
                'closure_reason' => null,
            ])->save();

            $profile = ProviderProfile::query()
                ->where('user_id', $locked->id)
                ->lockForUpdate()
                ->first();

            if ($profile !== null
                && $profile->onboarding_state === ProviderProfile::STATE_DISCOVERABLE
            ) {
                $profile->forceFill(['is_discoverable' => true])->save();
            }

            $this->auditLogger->write(
                actorUserId: $actorUserId ?? $locked->id,
                action: 'account.closure_cancelled',
                targetType: $locked,
                targetId: $locked->id,
                reason: 'cancel_closure',
                metadata: ['provider_id' => $profile?->id],
            );
        });
    }

    /**
     * Immediate hard-close (admin force or end of grace). Anonymizes PII.
     */
    public function hardClose(User $user, ?string $reason = null, ?int $actorUserId = null): void
    {
        DB::transaction(function () use ($user, $reason, $actorUserId) {
            /** @var User $locked */
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $profile = ProviderProfile::query()
                ->where('user_id', $locked->id)
                ->lockForUpdate()
                ->first();

            if ($profile !== null) {
                $this->purgePhoto($profile->profile_photo_path);
                $this->purgePhoto($profile->business_photo_path);
                $profile->forceFill([
                    'onboarding_state' => ProviderProfile::STATE_CLOSED,
                    'is_discoverable' => false,
                    'profile_photo_path' => null,
                    'business_photo_path' => null,
                    'recovery_email_required_by' => null,
                ])->save();
            }

            $locked->forceFill([
                'account_status' => 'closed',
                'phone' => null,
                'recovery_email' => null,
                'recovery_email_verified_at' => null,
                'email' => null,
                'name' => null,
                'closure_requested_at' => $locked->closure_requested_at ?? now(),
                'closure_reason' => $locked->closure_reason ?? $reason,
            ])->save();

            $locked->tokens()->delete();

            $this->auditLogger->write(
                actorUserId: $actorUserId,
                action: 'account.hard_closed',
                targetType: $locked,
                targetId: $locked->id,
                reason: $reason ?? 'grace_expired',
                metadata: [
                    'provider_id' => $profile?->id,
                    'pii_anonymized' => true,
                ],
            );
        });
    }

    private function notify(User $user, string $message): void
    {
        if (! filled($user->phone)) {
            return;
        }

        try {
            $this->sms->sendMessage((string) $user->phone, $message);
        } catch (Throwable) {
            // SMS failure must not roll back closure state.
        }
    }

    private function purgePhoto(?string $path): void
    {
        if (! is_string($path) || $path === '') {
            return;
        }

        $disk = Storage::disk('public');
        if ($disk->exists($path)) {
            $disk->delete($path);
        }
    }
}
