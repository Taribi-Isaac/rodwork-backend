<?php

namespace App\Services;

use App\Contracts\SmsSender;
use App\Exceptions\ApiException;
use App\Exceptions\SmsDeliveryException;
use App\Mail\OtpEmailMailable;
use App\Mail\WelcomeEmailMailable;
use App\Models\OtpChallenge;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class OtpService
{
    public const EXPIRES_MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    public const TOKEN_NAME = 'mobile';

    /** Store-reviewer demo phones only — OTP bypass never applies outside this set. */
    public const DEMO_PHONES = [
        '+2348000000001',
        '+2348000000002',
    ];

    public const DEMO_OTP_CODE = '000000';

    public function __construct(
        private readonly SmsSender $smsSender,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @return array{status: string, expires_in_seconds: int}
     */
    public function request(string $phone): array
    {
        return DB::transaction(function () use ($phone) {
            $prior = OtpChallenge::query()
                ->where('phone', $phone)
                ->where('purpose', OtpChallenge::PURPOSE_PHONE_AUTH)
                ->whereNull('consumed_at')
                ->where('expires_at', '>', now())
                ->get();

            foreach ($prior as $challenge) {
                $challenge->forceFill(['consumed_at' => now()])->save();
                $this->auditLogger->write(
                    actorUserId: $challenge->user_id,
                    action: 'otp.challenge_invalidated',
                    targetType: OtpChallenge::class,
                    targetId: $challenge->id,
                    reason: 'superseded_by_new_request',
                    metadata: ['phone' => $phone, 'purpose' => OtpChallenge::PURPOSE_PHONE_AUTH],
                );
            }

            $isDemo = $this->isEligibleDemoBypass($phone);
            // Demo accounts always verify with DEMO_OTP_CODE; never SMS/email them.
            $code = $isDemo
                ? self::DEMO_OTP_CODE
                : str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

            $challenge = OtpChallenge::query()->create([
                'user_id' => User::query()->where('phone', $phone)->value('id'),
                'phone' => $phone,
                'code_hash' => Hash::make($code),
                'purpose' => OtpChallenge::PURPOSE_PHONE_AUTH,
                'expires_at' => now()->addMinutes(self::EXPIRES_MINUTES),
                'consumed_at' => null,
                'attempts' => 0,
                'created_at' => now(),
            ]);

            if (! $isDemo) {
                $this->deliverCode($phone, $code, $challenge->user_id);
            }

            $this->auditLogger->write(
                actorUserId: $challenge->user_id,
                action: 'otp.challenge_created',
                targetType: OtpChallenge::class,
                targetId: $challenge->id,
                reason: $isDemo ? 'phone_auth_request_demo_skip_delivery' : 'phone_auth_request',
                metadata: [
                    'phone' => $phone,
                    'demo' => $isDemo,
                    'delivery_skipped' => $isDemo,
                ],
            );

            return [
                'status' => 'sent',
                'expires_in_seconds' => self::EXPIRES_MINUTES * 60,
            ];
        });
    }

    /**
     * Idempotent verify: if the same still-valid code was already consumed,
     * do not consume again. Sanctum cannot return the original plaintext
     * token, so we revoke existing "mobile" tokens and issue a fresh one.
     *
     * @return array{token: string, user: array{id: int, phone: ?string, account_status: string}}
     */
    public function verify(string $phone, string $code): array
    {
        // Store-reviewer demo accounts only: fixed code, no SMS challenge required.
        if ($code === self::DEMO_OTP_CODE && $this->isEligibleDemoBypass($phone)) {
            return $this->verifyDemoAccount($phone);
        }

        // Attempt counters must persist even when verification fails — do not
        // wrap failures in a transaction that would roll back increments.
        $challenge = OtpChallenge::query()
            ->where('phone', $phone)
            ->where('purpose', OtpChallenge::PURPOSE_PHONE_AUTH)
            ->where('expires_at', '>', now())
            ->orderByDesc('id')
            ->first();

        if ($challenge === null) {
            throw new ApiException('otp_invalid', 'That code is incorrect.', 422);
        }

        // Exhausted challenges stay rejected even with the correct code (lockout).
        if ($challenge->hasExhaustedAttempts(self::MAX_ATTEMPTS)) {
            if (! $challenge->isConsumed()) {
                $challenge->forceFill(['consumed_at' => now()])->save();
            }

            throw new ApiException(
                'otp_attempts_exceeded',
                'Too many incorrect attempts. Please request a new code.',
                422,
                ['attempts_remaining' => 0],
            );
        }

        if (! Hash::check($code, $challenge->code_hash)) {
            if (! $challenge->isConsumed()) {
                $challenge->increment('attempts');
                $challenge->refresh();

                $remaining = max(0, self::MAX_ATTEMPTS - (int) $challenge->attempts);

                if ($challenge->hasExhaustedAttempts(self::MAX_ATTEMPTS)) {
                    $challenge->forceFill(['consumed_at' => now()])->save();

                    throw new ApiException(
                        'otp_attempts_exceeded',
                        'Too many incorrect attempts. Please request a new code.',
                        422,
                        ['attempts_remaining' => 0],
                    );
                }

                throw new ApiException(
                    'otp_invalid',
                    'That code is incorrect.',
                    422,
                    ['attempts_remaining' => $remaining],
                );
            }

            throw new ApiException('otp_invalid', 'That code is incorrect.', 422);
        }

        if ($challenge->isExpired()) {
            throw new ApiException('otp_expired', 'This code has expired.', 422);
        }

        return DB::transaction(function () use ($phone, $challenge) {
            $challenge = OtpChallenge::query()->whereKey($challenge->id)->lockForUpdate()->firstOrFail();

            $alreadyConsumed = $challenge->isConsumed();

            if (! $alreadyConsumed) {
                $challenge->forceFill(['consumed_at' => now()])->save();
            }

            $user = User::query()->where('phone', $phone)->lockForUpdate()->first();
            $isNewUser = false;

            if ($user === null) {
                if ($alreadyConsumed) {
                    throw new ApiException('otp_invalid', 'Invalid or expired code.', 422);
                }

                $user = User::query()->forceCreate([
                    'phone' => $phone,
                    'account_status' => 'active',
                ]);
                $isNewUser = true;
            }

            // Decision 2A: pending_closure may still log in to cancel.
            if (in_array($user->account_status, ['suspended', 'closed'], true)) {
                throw new ApiException(
                    'account_'.$user->account_status,
                    'This account cannot sign in.',
                    403,
                );
            }

            $challenge->forceFill(['user_id' => $user->id])->save();

            // Idempotent retry: revoke prior "mobile" tokens, issue one fresh token.
            $user->tokens()->where('name', self::TOKEN_NAME)->delete();

            $newToken = $user->createToken(self::TOKEN_NAME)->plainTextToken;

            $this->auditLogger->write(
                actorUserId: $user->id,
                action: $alreadyConsumed ? 'otp.verify_idempotent' : 'otp.verify_success',
                targetType: User::class,
                targetId: $user->id,
                reason: 'phone_auth',
                metadata: [
                    'challenge_id' => $challenge->id,
                    'idempotent' => $alreadyConsumed,
                ],
            );

            if ($isNewUser) {
                $this->sendWelcomeIfPossible($user);
            }

            $payload = [
                'token' => $newToken,
                'user' => [
                    'id' => $user->id,
                    'phone' => $user->phone,
                    'account_status' => $user->account_status,
                ],
            ];

            if ($user->account_status === 'pending_closure') {
                $payload['pending_closure'] = true;
                $payload['closure_expires_at'] = optional($user->closure_requested_at)
                    ?->copy()
                    ->addDays(AccountClosureService::GRACE_DAYS)
                    ->toIso8601String();
            }

            return $payload;
        });
    }

    /**
     * Demo bypass is allowed only when:
     * 1) phone is in DEMO_PHONES, and
     * 2) an existing user with that phone has is_demo = true.
     */
    private function isEligibleDemoBypass(string $phone): bool
    {
        if (! in_array($phone, self::DEMO_PHONES, true)) {
            return false;
        }

        return User::query()
            ->where('phone', $phone)
            ->where('is_demo', true)
            ->exists();
    }

    /**
     * @return array{token: string, user: array{id: int, phone: ?string, account_status: string}}
     */
    private function verifyDemoAccount(string $phone): array
    {
        return DB::transaction(function () use ($phone) {
            $user = User::query()
                ->where('phone', $phone)
                ->where('is_demo', true)
                ->lockForUpdate()
                ->first();

            if ($user === null || ! in_array($phone, self::DEMO_PHONES, true)) {
                throw new ApiException('otp_invalid', 'That code is incorrect.', 422);
            }

            if (in_array($user->account_status, ['suspended', 'closed'], true)) {
                throw new ApiException(
                    'account_'.$user->account_status,
                    'This account cannot sign in.',
                    403,
                );
            }

            $user->tokens()->where('name', self::TOKEN_NAME)->delete();
            $newToken = $user->createToken(self::TOKEN_NAME)->plainTextToken;

            $this->auditLogger->write(
                actorUserId: $user->id,
                action: 'otp.verify_demo_bypass',
                targetType: User::class,
                targetId: $user->id,
                reason: 'store_reviewer_demo',
                metadata: [
                    'phone' => $phone,
                    'demo' => true,
                ],
            );

            return [
                'token' => $newToken,
                'user' => [
                    'id' => $user->id,
                    'phone' => $user->phone,
                    'account_status' => $user->account_status,
                ],
            ];
        });
    }

    private function deliverCode(string $phone, string $code, ?int $userId): void
    {
        try {
            $this->smsSender->send($phone, $code);

            return;
        } catch (SmsDeliveryException $e) {
            Log::warning('OTP SMS delivery failed; attempting email fallback', [
                'phone' => $phone,
                'code_key' => $e->codeKey,
                'message' => $e->getMessage(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('OTP SMS delivery failed; attempting email fallback', [
                'phone' => $phone,
                'message' => $e->getMessage(),
            ]);
        }

        $user = $userId !== null
            ? User::query()->find($userId)
            : User::query()->where('phone', $phone)->first();

        $email = $user?->recovery_email;
        if (! filled($email)) {
            throw new ApiException(
                'otp_delivery_failed',
                'We could not send a verification code by SMS, and no recovery email is on file.',
                503,
            );
        }

        Mail::to((string) $email)->send(new OtpEmailMailable($code));
    }

    private function sendWelcomeIfPossible(User $user): void
    {
        $email = $user->recovery_email ?: $user->email;
        if (! filled($email)) {
            return;
        }

        try {
            Mail::to((string) $email)->send(new WelcomeEmailMailable((string) ($user->phone ?? '')));
        } catch (\Throwable $e) {
            Log::warning('Welcome email failed', [
                'user_id' => $user->id,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
