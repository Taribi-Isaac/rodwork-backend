<?php

namespace App\Services;

use App\Models\ProviderProfile;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class PremiumPaymentService
{
    public const PREMIUM_AMOUNT_NGN = 2500.00;

    public const PREMIUM_AMOUNT_KOBO = 250000;

    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function isPremiumActive(ProviderProfile $profile): bool
    {
        if (! (bool) $profile->is_premium) {
            return false;
        }

        if ($profile->premium_expires_at === null) {
            return true;
        }

        return $profile->premium_expires_at->isFuture();
    }

    /**
     * Idempotently mark a pending transaction successful and grant premium when applicable.
     *
     * @return array{granted: bool, transaction: Transaction, provider: ProviderProfile|null}
     */
    public function completeSuccessfulPayment(Transaction $transaction, ?int $actorUserId = null): array
    {
        return DB::transaction(function () use ($transaction, $actorUserId) {
            /** @var Transaction $locked */
            $locked = Transaction::query()->whereKey($transaction->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === Transaction::STATUS_SUCCESS) {
                $provider = ProviderProfile::query()
                    ->where('user_id', $locked->user_id)
                    ->first();

                return [
                    'granted' => false,
                    'transaction' => $locked,
                    'provider' => $provider,
                ];
            }

            $locked->forceFill(['status' => Transaction::STATUS_SUCCESS])->save();

            $provider = null;
            $granted = false;

            if ($locked->purpose === Transaction::PURPOSE_PREMIUM) {
                $provider = ProviderProfile::query()
                    ->where('user_id', $locked->user_id)
                    ->lockForUpdate()
                    ->first();

                if ($provider !== null) {
                    $provider->forceFill([
                        'is_premium' => true,
                        'premium_expires_at' => now()->addMonth(),
                    ])->save();
                    $granted = true;
                }
            }

            $this->auditLogger->write(
                actorUserId: $actorUserId ?? $locked->user_id,
                action: 'payment.success',
                targetType: $locked,
                targetId: $locked->id,
                reason: $locked->purpose,
                metadata: [
                    'reference' => $locked->reference,
                    'amount' => (string) $locked->amount,
                    'currency' => $locked->currency,
                    'purpose' => $locked->purpose,
                    'premium_granted' => $granted,
                    'provider_id' => $provider?->id,
                ],
            );

            return [
                'granted' => $granted,
                'transaction' => $locked->refresh(),
                'provider' => $provider?->refresh(),
            ];
        });
    }

    public function billingEmailFor(User $user): string
    {
        foreach ([$user->recovery_email, $user->email] as $candidate) {
            if (is_string($candidate) && filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
                return $candidate;
            }
        }

        return 'provider'.$user->id.'@payments.rodwork.local';
    }
}
