<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Models\FeaturedPromotion;
use App\Models\Plan;
use App\Models\ProviderProfile;
use App\Models\Transaction;
use App\Services\PaystackService;
use App\Services\PremiumPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class PaymentController extends Controller
{
    public function __construct(
        private readonly PaystackService $paystack,
        private readonly PremiumPaymentService $premiumPayments,
    ) {}

    public function initialize(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'plan_id' => ['required', 'integer', 'exists:plans,id'],
            'service_category_id' => ['sometimes', 'nullable', 'integer', 'exists:service_categories,id'],
        ]);

        /** @var \App\Models\User $user */
        $user = $request->user();
        $profile = $user->providerProfile;

        if ($profile === null) {
            throw new ApiException(
                'provider_required',
                'A provider profile is required before purchasing platform products.',
                400,
            );
        }

        /** @var Plan $plan */
        $plan = Plan::query()->findOrFail($validated['plan_id']);

        if (! $plan->is_active) {
            throw new ApiException(
                'plan_inactive',
                'This plan is not available for purchase.',
                400,
            );
        }

        $purpose = $plan->type;
        $serviceCategoryId = array_key_exists('service_category_id', $validated)
            ? $validated['service_category_id']
            : null;

        if ($purpose === Plan::TYPE_PREMIUM && $this->premiumPayments->isPremiumActive($profile)) {
            throw new ApiException(
                'already_premium',
                'You are already Premium',
                400,
            );
        }

        $listKobo = (int) $plan->price;
        $discountApplied = false;
        $discountAmountNgn = 0.0;
        $amountKobo = $listKobo;

        if ($purpose === Plan::TYPE_PROMOTION && $this->premiumPayments->isPremiumActive($profile)) {
            $discountApplied = true;
            $amountKobo = (int) round($listKobo * 0.8);
            $discountAmountNgn = round(($listKobo - $amountKobo) / 100, 2);
        }

        $amountNgn = round($amountKobo / 100, 2);

        $reference = 'RW_'.Str::upper(Str::random(18));
        $callbackUrl = rtrim((string) config('app.url'), '/').'/api/payments/callback';

        $paystack = $this->paystack->initialize(
            email: $this->premiumPayments->billingEmailFor($user),
            amountKobo: $amountKobo,
            reference: $reference,
            callbackUrl: $callbackUrl,
            metadata: [
                'user_id' => $user->id,
                'provider_id' => $profile->id,
                'purpose' => $purpose,
                'plan_id' => $plan->id,
                'service_category_id' => $serviceCategoryId,
                'discount_applied' => $discountApplied,
                'discount_amount' => $discountAmountNgn,
            ],
        );

        Transaction::query()->create([
            'user_id' => $user->id,
            'reference' => $paystack['reference'] !== '' ? $paystack['reference'] : $reference,
            'amount' => $amountNgn,
            'currency' => 'NGN',
            'status' => Transaction::STATUS_PENDING,
            'purpose' => $purpose,
            'plan_id' => $plan->id,
            'discount_applied' => $discountApplied,
            'discount_amount' => $discountAmountNgn,
        ]);

        return response()->json([
            'authorization_url' => $paystack['authorization_url'],
            'access_code' => $paystack['access_code'],
            'reference' => $paystack['reference'] !== '' ? $paystack['reference'] : $reference,
            'public_key' => $this->paystack->publicKey(),
            'amount' => $amountNgn,
            'currency' => 'NGN',
            'purpose' => $purpose,
            'plan_id' => $plan->id,
            'discount_applied' => $discountApplied,
            'discount_amount' => $discountAmountNgn,
            'list_amount' => $plan->amountNgn(),
        ]);
    }

    public function webhook(Request $request): JsonResponse
    {
        $raw = $request->getContent();
        $signature = $request->header('x-paystack-signature');

        if (! $this->paystack->signatureIsValid($raw, $signature)) {
            return response()->json([
                'status' => 'error',
                'code' => 'invalid_signature',
                'message' => 'Invalid Paystack signature.',
            ], 400);
        }

        $payload = $request->json()->all();
        $event = is_string($payload['event'] ?? null) ? $payload['event'] : null;
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $reference = is_string($data['reference'] ?? null) ? $data['reference'] : null;
        $paystackStatus = is_string($data['status'] ?? null) ? $data['status'] : null;
        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $serviceCategoryId = isset($metadata['service_category_id'])
            ? (int) $metadata['service_category_id']
            : null;
        if ($serviceCategoryId === 0) {
            $serviceCategoryId = null;
        }

        if ($event === 'charge.success' && $reference !== null && $paystackStatus === 'success') {
            $transaction = Transaction::query()->where('reference', $reference)->first();
            if ($transaction !== null && $transaction->status === Transaction::STATUS_PENDING) {
                $this->premiumPayments->completeSuccessfulPayment(
                    $transaction,
                    serviceCategoryId: $serviceCategoryId,
                );
            }
        }

        return response()->json(['status' => 'ok'], 200);
    }

    public function verify(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reference' => ['required', 'string', 'max:120'],
            'service_category_id' => ['sometimes', 'nullable', 'integer', 'exists:service_categories,id'],
        ]);

        /** @var \App\Models\User $user */
        $user = $request->user();

        $transaction = Transaction::query()
            ->where('reference', $validated['reference'])
            ->where('user_id', $user->id)
            ->first();

        if ($transaction === null) {
            throw new ApiException('transaction_not_found', 'Transaction not found.', 404);
        }

        $serviceCategoryId = array_key_exists('service_category_id', $validated)
            ? $validated['service_category_id']
            : null;

        if ($transaction->status === Transaction::STATUS_SUCCESS) {
            return response()->json($this->successPayload($transaction, $user->id));
        }

        $verified = $this->paystack->verify($transaction->reference);

        if (($verified['status'] ?? '') !== 'success') {
            if ($transaction->status === Transaction::STATUS_PENDING) {
                $transaction->forceFill(['status' => Transaction::STATUS_FAILED])->save();
            }

            return response()->json([
                'success' => false,
                'status' => $verified['status'] ?? 'failed',
                'reference' => $transaction->reference,
            ]);
        }

        $meta = is_array($verified['raw']['metadata'] ?? null) ? $verified['raw']['metadata'] : [];
        if ($serviceCategoryId === null && isset($meta['service_category_id'])) {
            $serviceCategoryId = (int) $meta['service_category_id'] ?: null;
        }

        $this->premiumPayments->completeSuccessfulPayment(
            $transaction,
            actorUserId: $user->id,
            serviceCategoryId: $serviceCategoryId,
        );

        return response()->json($this->successPayload($transaction->fresh(), $user->id));
    }

    /**
     * @return array<string, mixed>
     */
    private function successPayload(Transaction $transaction, int $userId): array
    {
        $profile = ProviderProfile::query()->where('user_id', $userId)->first();
        $promotion = FeaturedPromotion::query()
            ->where('transaction_id', $transaction->id)
            ->first();

        return [
            'success' => true,
            'status' => 'success',
            'reference' => $transaction->reference,
            'purpose' => $transaction->purpose,
            'plan_id' => $transaction->plan_id,
            'is_premium' => $profile ? $this->premiumPayments->isPremiumActive($profile) : false,
            'premium_expires_at' => optional($profile?->premium_expires_at)?->toIso8601String(),
            'promotion' => $promotion === null ? null : [
                'id' => $promotion->id,
                'starts_at' => optional($promotion->starts_at)?->toIso8601String(),
                'ends_at' => optional($promotion->ends_at)?->toIso8601String(),
                'status' => $promotion->status,
                'service_category_id' => $promotion->service_category_id,
            ],
        ];
    }
}
