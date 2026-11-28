<?php

namespace App\Services;

use App\Contracts\RecoveryEmailSender;
use App\Exceptions\ApiException;
use App\Models\RecoveryEmailChallenge;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class RecoveryEmailService
{
    public const EXPIRES_MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly RecoveryEmailSender $sender,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @return array{status: string, expires_in_seconds: int}
     */
    public function request(User $user, string $email): array
    {
        return DB::transaction(function () use ($user, $email) {
            $user->forceFill(['recovery_email' => $email])->save();

            RecoveryEmailChallenge::query()
                ->where('user_id', $user->id)
                ->whereNull('consumed_at')
                ->where('expires_at', '>', now())
                ->update(['consumed_at' => now()]);

            $token = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

            $challenge = RecoveryEmailChallenge::query()->create([
                'user_id' => $user->id,
                'email' => $email,
                'token_hash' => Hash::make($token),
                'attempts' => 0,
                'expires_at' => now()->addMinutes(self::EXPIRES_MINUTES),
                'consumed_at' => null,
                'created_at' => now(),
            ]);

            $this->sender->send($email, $token);

            $this->auditLogger->write(
                actorUserId: $user->id,
                action: 'recovery_email.challenge_created',
                targetType: RecoveryEmailChallenge::class,
                targetId: $challenge->id,
                reason: 'recovery_email_request',
                metadata: ['email' => $email],
            );

            return [
                'status' => 'sent',
                'expires_in_seconds' => self::EXPIRES_MINUTES * 60,
            ];
        });
    }

    public function consume(User $user, string $token): void
    {
        /** @var ApiException|null $failure */
        $failure = null;

        DB::transaction(function () use ($user, $token, &$failure) {
            $challenge = RecoveryEmailChallenge::query()
                ->where('user_id', $user->id)
                ->where('expires_at', '>', now())
                ->whereNull('consumed_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($challenge === null) {
                $failure = new ApiException(
                    'recovery_token_invalid',
                    'Invalid or expired recovery email code.',
                    422,
                );

                return;
            }

            if ((int) $challenge->attempts >= self::MAX_ATTEMPTS) {
                $challenge->forceFill(['consumed_at' => now()])->save();
                $failure = new ApiException(
                    'recovery_token_invalid',
                    'Too many incorrect attempts. Request a new code.',
                    422,
                );

                return;
            }

            if (! Hash::check($token, $challenge->token_hash)) {
                $attempts = (int) $challenge->attempts + 1;
                $payload = ['attempts' => $attempts];
                if ($attempts >= self::MAX_ATTEMPTS) {
                    $payload['consumed_at'] = now();
                }
                $challenge->forceFill($payload)->save();

                $failure = new ApiException(
                    'recovery_token_invalid',
                    $attempts >= self::MAX_ATTEMPTS
                        ? 'Too many incorrect attempts. Request a new code.'
                        : 'Invalid or expired recovery email code.',
                    422,
                );

                return;
            }

            $challenge->forceFill(['consumed_at' => now()])->save();
            $user->forceFill([
                'recovery_email' => $challenge->email,
                'recovery_email_verified_at' => now(),
            ])->save();

            $this->auditLogger->write(
                actorUserId: $user->id,
                action: 'recovery_email.verified',
                targetType: User::class,
                targetId: $user->id,
                reason: 'recovery_email_token_consumed',
                metadata: ['challenge_id' => $challenge->id],
            );
        });

        if ($failure !== null) {
            throw $failure;
        }
    }

    public function hasConsumedToken(User $user): bool
    {
        return RecoveryEmailChallenge::query()
            ->where('user_id', $user->id)
            ->whereNotNull('consumed_at')
            ->exists()
            && $user->recovery_email_verified_at !== null
            && filled($user->recovery_email);
    }
}
