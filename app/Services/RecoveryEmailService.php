<?php

namespace App\Services;

use App\Contracts\RecoveryEmailSender;
use App\Exceptions\ApiException;
use App\Models\RecoveryEmailChallenge;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class RecoveryEmailService
{
    public const EXPIRES_MINUTES = 60;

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

            $token = Str::random(64);

            $challenge = RecoveryEmailChallenge::query()->create([
                'user_id' => $user->id,
                'email' => $email,
                'token_hash' => Hash::make($token),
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
        DB::transaction(function () use ($user, $token) {
            $challenge = RecoveryEmailChallenge::query()
                ->where('user_id', $user->id)
                ->where('expires_at', '>', now())
                ->whereNull('consumed_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($challenge === null || ! Hash::check($token, $challenge->token_hash)) {
                throw new ApiException('recovery_token_invalid', 'Invalid or expired recovery email token.', 422);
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
