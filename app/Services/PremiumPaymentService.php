<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\FeaturedPromotion;
use App\Models\Plan;
use App\Models\ProviderProfile;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class PremiumPaymentService
{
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
     * Idempotently mark a pending transaction successful and fulfill purpose.
     *
     * @return array{
     *   granted: bool,
     *   promotion_created: bool,
     *   transaction: Transaction,
     *   provider: ProviderProfile|null,
     *   promotion: FeaturedPromotion|null
     * }
     */
    public function completeSuccessfulPayment(
        Transaction $transaction,
        ?int $actorUserId = null,
        ?int $serviceCategoryId = null,
    ): array {
        return DB::transaction(function () use ($transaction, $actorUserId, $serviceCategoryId) {
            /** @var Transaction $locked */
            $locked = Transaction::query()
                ->with('plan')
                ->whereKey($transaction->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === Transaction::STATUS_SUCCESS) {
                $provider = ProviderProfile::query()
                    ->where('user_id', $locked->user_id)
                    ->first();
                $promotion = FeaturedPromotion::query()
                    ->where('transaction_id', $locked->id)
                    ->first();

                return [
                    'granted' => false,
                    'promotion_created' => false,
                    'transaction' => $locked,
                    'provider' => $provider,
                    'promotion' => $promotion,
                ];
            }

            $plan = $locked->plan;
            if ($plan === null && $locked->plan_id !== null) {
                $plan = Plan::query()->find($locked->plan_id);
            }

            if ($plan === null) {
                throw new ApiException(
                    'plan_required',
                    'Transaction is missing an associated plan for fulfillment.',
                    500,
                );
            }

            $durationDays = max(1, (int) $plan->duration_days);

            $locked->forceFill(['status' => Transaction::STATUS_SUCCESS])->save();

            $provider = ProviderProfile::query()
                ->where('user_id', $locked->user_id)
                ->lockForUpdate()
                ->first();

            $granted = false;
            $promotionCreated = false;
            $promotion = null;

            if ($locked->purpose === Transaction::PURPOSE_PREMIUM && $provider !== null) {
                $provider->forceFill([
                    'is_premium' => true,
                    'premium_expires_at' => now()->addDays($durationDays),
                ])->save();
                $granted = true;
            }

            if ($locked->purpose === Transaction::PURPOSE_PROMOTION && $provider !== null) {
                $existing = FeaturedPromotion::query()
                    ->where('transaction_id', $locked->id)
                    ->first();

                if ($existing === null) {
                    $promotion = FeaturedPromotion::query()->create([
                        'provider_id' => $provider->id,
                        'service_category_id' => $serviceCategoryId,
                        'starts_at' => now(),
                        'ends_at' => now()->addDays($durationDays),
                        'transaction_id' => $locked->id,
                        'status' => FeaturedPromotion::STATUS_ACTIVE,
                    ]);
                    $promotionCreated = true;
                } else {
                    $promotion = $existing;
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
                    'plan_id' => $plan->id,
                    'duration_days' => $durationDays,
                    'premium_granted' => $granted,
                    'promotion_created' => $promotionCreated,
                    'provider_id' => $provider?->id,
                    'promotion_id' => $promotion?->id,
                    'service_category_id' => $serviceCategoryId,
                ],
            );

            return [
                'granted' => $granted,
                'promotion_created' => $promotionCreated,
                'transaction' => $locked->refresh(),
                'provider' => $provider?->refresh(),
                'promotion' => $promotion?->refresh(),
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
