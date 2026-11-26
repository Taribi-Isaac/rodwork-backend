<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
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
            'purpose' => ['required', 'string', 'in:premium'],
        ]);

        /** @var \App\Models\User $user */
        $user = $request->user();
        $profile = $user->providerProfile;

        if ($profile === null) {
            throw new ApiException(
                'provider_required',
                'A provider profile is required before upgrading to Premium.',
                400,
            );
        }

        if ($this->premiumPayments->isPremiumActive($profile)) {
            throw new ApiException(
                'already_premium',
                'You are already Premium',
                400,
            );
        }

        $reference = 'RW_'.Str::upper(Str::random(18));
        $callbackUrl = rtrim((string) config('app.url'), '/').'/api/payments/callback';

        $paystack = $this->paystack->initialize(
            email: $this->premiumPayments->billingEmailFor($user),
            amountKobo: PremiumPaymentService::PREMIUM_AMOUNT_KOBO,
            reference: $reference,
            callbackUrl: $callbackUrl,
            metadata: [
                'user_id' => $user->id,
                'provider_id' => $profile->id,
                'purpose' => Transaction::PURPOSE_PREMIUM,
            ],
        );

        Transaction::query()->create([
            'user_id' => $user->id,
            'reference' => $paystack['reference'] !== '' ? $paystack['reference'] : $reference,
            'amount' => PremiumPaymentService::PREMIUM_AMOUNT_NGN,
            'currency' => 'NGN',
            'status' => Transaction::STATUS_PENDING,
            'purpose' => Transaction::PURPOSE_PREMIUM,
        ]);

        return response()->json([
            'authorization_url' => $paystack['authorization_url'],
            'access_code' => $paystack['access_code'],
            'reference' => $paystack['reference'] !== '' ? $paystack['reference'] : $reference,
            'public_key' => $this->paystack->publicKey(),
            'amount' => PremiumPaymentService::PREMIUM_AMOUNT_NGN,
            'currency' => 'NGN',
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

        if ($event === 'charge.success' && $reference !== null && $paystackStatus === 'success') {
            $transaction = Transaction::query()->where('reference', $reference)->first();
            if ($transaction !== null && $transaction->status === Transaction::STATUS_PENDING) {
                $this->premiumPayments->completeSuccessfulPayment($transaction);
            }
        }

        return response()->json(['status' => 'ok'], 200);
    }

    public function verify(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reference' => ['required', 'string', 'max:120'],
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

        if ($transaction->status === Transaction::STATUS_SUCCESS) {
            $profile = ProviderProfile::query()->where('user_id', $user->id)->first();

            return response()->json([
                'success' => true,
                'status' => 'success',
                'reference' => $transaction->reference,
                'is_premium' => $profile ? $this->premiumPayments->isPremiumActive($profile) : false,
                'premium_expires_at' => optional($profile?->premium_expires_at)?->toIso8601String(),
            ]);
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

        $result = $this->premiumPayments->completeSuccessfulPayment(
            $transaction,
            actorUserId: $user->id,
        );

        return response()->json([
            'success' => true,
            'status' => 'success',
            'reference' => $result['transaction']->reference,
            'is_premium' => $result['provider']
                ? $this->premiumPayments->isPremiumActive($result['provider'])
                : false,
            'premium_expires_at' => optional($result['provider']?->premium_expires_at)?->toIso8601String(),
        ]);
    }
}
