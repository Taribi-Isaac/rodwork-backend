<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\CallAuthorisationAttempt;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class CallHandoffService
{
    public const AUTH_TOKEN_TTL_SECONDS = 30;

    public const HANDOFF_TOKEN_TTL_SECONDS = 60;

    public const OUTCOMES = [
        'user_confirmed_call',
        'user_cancelled',
        'os_unavailable',
        'unknown',
    ];

    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Sole phone-reveal endpoint. Releases raw E.164 exactly once per auth token.
     * Do NOT log tel_uri — log handoff_token reference only.
     *
     * @return array{tel_uri: string, dialler_handoff_state: string, handoff_token: string}
     */
    public function handoff(User $customer, string $authToken, ?string $requestedState = null): array
    {
        return DB::transaction(function () use ($customer, $authToken) {
            $hash = hash('sha256', $authToken);

            $attempt = CallAuthorisationAttempt::query()
                ->with(['provider.user'])
                ->where('authorisation_token_hash', $hash)
                ->lockForUpdate()
                ->first();

            if ($attempt === null) {
                throw new ApiException('token_expired', 'Authorisation token is unknown or expired.', 422);
            }

            if ((int) $attempt->customer_user_id !== (int) $customer->id) {
                throw new AuthorizationException('You are not authorised to perform this action.');
            }

            if ($attempt->server_decision !== 'allow') {
                throw new ApiException('not_authorised', 'This authorisation was not allowed.', 422);
            }

            $expiresAt = $attempt->authorisation_expires_at
                ?? $attempt->requested_at?->copy()->addSeconds(self::AUTH_TOKEN_TTL_SECONDS);

            if ($expiresAt === null || $expiresAt->isPast()) {
                throw new ApiException('token_expired', 'Authorisation token has expired.', 422);
            }

            if ($attempt->phone_revealed_at !== null || $attempt->dialler_handoff_state !== 'not_attempted') {
                throw new ApiException('token_consumed', 'This authorisation token has already been used for handoff.', 422);
            }

            $phone = $attempt->provider?->user?->phone;
            if (! filled($phone)) {
                throw new ApiException('not_authorised', 'Provider phone is unavailable.', 422);
            }

            $e164 = $this->toE164($phone);
            $handoffToken = Str::random(48);

            $attempt->forceFill([
                'dialler_handoff_state' => 'attempted',
                'phone_revealed_at' => now(),
                'consumed_at' => now(),
                'handoff_token_hash' => hash('sha256', $handoffToken),
                'handoff_token_expires_at' => now()->addSeconds(self::HANDOFF_TOKEN_TTL_SECONDS),
            ])->save();

            $this->auditLogger->write(
                actorUserId: $customer->id,
                action: 'dialler_handoff_attempted',
                targetType: $attempt,
                targetId: $attempt->id,
                reason: 'handoff',
                metadata: [
                    'provider_id' => $attempt->provider_id,
                    'attempt_id' => $attempt->id,
                    // Never log tel_uri / phone — handoff_token reference only.
                    'handoff_token_ref' => substr(hash('sha256', $handoffToken), 0, 12),
                ],
            );

            Log::info('dialler_handoff_attempted', [
                'attempt_id' => $attempt->id,
                'handoff_token_ref' => substr(hash('sha256', $handoffToken), 0, 12),
            ]);

            return [
                'tel_uri' => 'tel:'.$e164,
                'dialler_handoff_state' => 'attempted',
                'handoff_token' => $handoffToken,
            ];
        });
    }

    /**
     * Best-effort EO-05 outcome reporter. Absence of a report is expected.
     *
     * @return array{status: string, dialler_handoff_state: string}
     */
    public function reportOutcome(User $customer, string $handoffToken, string $outcome): array
    {
        if (! in_array($outcome, self::OUTCOMES, true)) {
            throw new ApiException('invalid_outcome', 'Invalid handoff outcome.', 422);
        }

        return DB::transaction(function () use ($customer, $handoffToken, $outcome) {
            $hash = hash('sha256', $handoffToken);

            $attempt = CallAuthorisationAttempt::query()
                ->where('handoff_token_hash', $hash)
                ->lockForUpdate()
                ->first();

            if ($attempt === null) {
                throw new ApiException('token_expired', 'Handoff token is unknown or expired.', 422);
            }

            if ((int) $attempt->customer_user_id !== (int) $customer->id) {
                throw new AuthorizationException('You are not authorised to perform this action.');
            }

            if ($attempt->handoff_token_expires_at !== null && $attempt->handoff_token_expires_at->isPast()) {
                // Still record late outcomes as evidence, but mark expired tokens.
                // Prefer accepting the outcome if phone was revealed.
                if ($attempt->phone_revealed_at === null) {
                    throw new ApiException('token_expired', 'Handoff token has expired.', 422);
                }
            }

            $attempt->forceFill([
                'dialler_handoff_state' => $outcome,
            ])->save();

            $this->auditLogger->write(
                actorUserId: $customer->id,
                action: 'dialler_handoff_outcome',
                targetType: $attempt,
                targetId: $attempt->id,
                reason: $outcome,
                metadata: [
                    'provider_id' => $attempt->provider_id,
                    'attempt_id' => $attempt->id,
                    'outcome' => $outcome,
                ],
            );

            return [
                'status' => 'recorded',
                'dialler_handoff_state' => $outcome,
            ];
        });
    }

    private function toE164(string $phone): string
    {
        // Keep leading + and digits only — strip spaces, dashes, brackets.
        $cleaned = preg_replace('/[^0-9+]/', '', $phone) ?? '';
        if ($cleaned === '') {
            return '';
        }
        if (str_starts_with($cleaned, '+')) {
            return $cleaned;
        }
        if (str_starts_with($cleaned, '234')) {
            return '+'.$cleaned;
        }

        return '+'.$cleaned;
    }
}
