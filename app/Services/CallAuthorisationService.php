<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Jobs\SendPushNotificationJob;
use App\Models\CallAuthorisationAttempt;
use App\Models\ContactReference;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\User;
use App\Services\Eligibility\EligibilityResult;
use App\Services\Eligibility\ProviderContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Call authorisation. Customer location is authoritative for /authorize;
 * never substitute provider centroid.
 */
class CallAuthorisationService
{
    public const TOKEN_TTL_SECONDS = 30;

    public function __construct(
        private readonly EligibilityEvaluator $evaluator,
        private readonly EligibilityService $availability,
        private readonly GpsFreshnessService $gpsFreshness,
        private readonly AuditLogger $auditLogger,
        private readonly BlockService $blocks,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function authorize(
        User $customer,
        int $providerId,
        int $contactReferenceId,
        string $clientIdempotencyKey,
        float $customerLat,
        float $customerLng,
        ?int $requestedServiceCategoryId = null,
    ): array {
        return DB::transaction(function () use (
            $customer,
            $providerId,
            $contactReferenceId,
            $clientIdempotencyKey,
            $customerLat,
            $customerLng,
            $requestedServiceCategoryId,
        ) {
            $existing = CallAuthorisationAttempt::query()
                ->where('client_idempotency_key', $clientIdempotencyKey)
                ->where('customer_user_id', $customer->id)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                // Idempotent replay: return the stored response (same token, no new row).
                return $existing->response_snapshot ?? [
                    'decision' => $existing->server_decision,
                    'reason_code' => $existing->reason_code,
                    'provider_unavailable_label' => 'Provider unavailable',
                    'idempotent_replay' => true,
                ];
            }

            $contact = ContactReference::query()
                ->whereKey($contactReferenceId)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $contact->customer_user_id !== (int) $customer->id) {
                throw new AuthorizationException('You are not authorised to perform this action.');
            }

            if ((int) $contact->provider_id !== $providerId) {
                throw new ApiException('contact_provider_mismatch', 'Contact reference does not match provider.', 422);
            }

            if (! $contact->isUsable()) {
                return $this->deny(
                    $customer,
                    $providerId,
                    $contact->id,
                    $clientIdempotencyKey,
                    'contact_expired',
                    'Provider unavailable',
                    null,
                    null,
                    $requestedServiceCategoryId,
                );
            }

            $provider = ProviderProfile::query()
                ->with('user')
                ->whereKey($providerId)
                ->lockForUpdate()
                ->firstOrFail();

            // Block denials must not leak "blocked" — reuse generic unavailable path.
            if ($this->blocks->isBlocked($provider->id, $customer->id)) {
                return $this->deny(
                    $customer,
                    $provider->id,
                    $contact->id,
                    $clientIdempotencyKey,
                    'customer_blocked',
                    'Provider unavailable',
                    null,
                    null,
                    $requestedServiceCategoryId,
                );
            }

            // Fresh availability read inside call-auth transaction (do not reuse discovery cache).
            $availability = $this->availability->evaluateAvailability($provider, lockForUpdate: true);
            $gps = $this->gpsFreshness->freshnessState($provider);

            $coverageRows = ProviderCoverageArea::query()
                ->where('provider_id', $provider->id)
                ->activeForService(null) // load all active; evaluator filters by category
                ->get()
                ->map(fn (ProviderCoverageArea $row) => [
                    'id' => $row->id,
                    'area_type' => $row->area_type,
                    'service_category_id' => $row->service_category_id,
                    'centroid_lat' => $row->centroid_lat !== null ? (float) $row->centroid_lat : null,
                    'centroid_lng' => $row->centroid_lng !== null ? (float) $row->centroid_lng : null,
                    'radius_meters' => $row->radius_meters,
                    'polygon_json' => $row->polygon_json,
                    'named_area' => $row->named_area,
                    'is_active' => $row->is_active,
                ])->values()->all();

            // Customer location is authoritative for /authorize; never substitute provider centroid.
            $ctx = new ProviderContext(
                providerId: $provider->id,
                accountStatus: $provider->user->account_status,
                onboardingState: $provider->onboarding_state,
                profileType: $provider->profile_type,
                isAvailable: $availability['is_available'],
                unavailableReason: $availability['reason_code'],
                requestedServiceCategoryId: $requestedServiceCategoryId,
                lat: $customerLat,
                lng: $customerLng,
                requestedNamedArea: null,
                coverageRows: $coverageRows,
                isMobile: (bool) $provider->is_mobile,
                gpsFresh: $gps['fresh'],
                gpsFreshReason: $gps['reason_code'],
                hasFreshCallAuthorisation: false,
            );

            $eligibility = $this->evaluator->evaluate($ctx);

            if (! $eligibility->contactEligible) {
                $label = $this->resolveDenyLabel(
                    $eligibility->contactEligibleReason ?? 'not_contact_eligible',
                    $availability['reason_code'],
                );

                return $this->deny(
                    $customer,
                    $provider->id,
                    $contact->id,
                    $clientIdempotencyKey,
                    $eligibility->contactEligibleReason ?? 'not_contact_eligible',
                    $label,
                    $eligibility,
                    $availability['reason_code'],
                    $requestedServiceCategoryId,
                );
            }

            $plainToken = Str::random(48);
            $expiresAt = now()->addSeconds(self::TOKEN_TTL_SECONDS);
            $phone = $provider->user->phone ?? '';
            $masked = $this->maskPhone($phone);

            $response = [
                'decision' => 'allow',
                'authorisation_token' => $plainToken,
                'expires_at' => $expiresAt->toIso8601String(),
                'provider' => [
                    'id' => $provider->id,
                    'display_name' => $provider->display_name,
                    'phone_masked' => $masked,
                ],
            ];

            $attempt = CallAuthorisationAttempt::query()->create([
                'customer_user_id' => $customer->id,
                'provider_id' => $provider->id,
                'contact_reference_id' => $contact->id,
                'requested_at' => now(),
                'server_decision' => 'allow',
                'reason_code' => null,
                'policy_version' => EligibilityEvaluator::POLICY_VERSION,
                'client_idempotency_key' => $clientIdempotencyKey,
                'authorisation_token_hash' => hash('sha256', $plainToken),
                'authorisation_expires_at' => $expiresAt,
                'consumed_at' => null,
                'response_snapshot' => $response,
                'dialler_handoff_state' => 'not_attempted',
                'created_at' => now(),
            ]);

            $this->auditLogger->write(
                actorUserId: $customer->id,
                action: 'call_authorised',
                targetType: $attempt,
                targetId: $attempt->id,
                reason: 'allow',
                metadata: ['provider_id' => $provider->id],
            );

            $providerUserId = (int) $provider->user_id;
            $providerIdForPush = (int) $provider->id;
            $customerIdForPush = (int) $customer->id;

            // Fire-and-forget after commit — never blocks /authorize, never carries PII.
            DB::afterCommit(function () use ($providerUserId, $providerIdForPush, $customerIdForPush) {
                try {
                    SendPushNotificationJob::dispatch(
                        $providerUserId,
                        'Incoming call',
                        'A customer is calling you now.',
                        [
                            'type' => 'incoming_call',
                            'provider_id' => $providerIdForPush,
                            'customer_id' => $customerIdForPush,
                        ],
                    );
                } catch (Throwable $e) {
                    Log::warning('Failed to queue incoming-call push', [
                        'provider_user_id' => $providerUserId,
                        'message' => $e->getMessage(),
                    ]);
                }
            });

            return $response;
        });
    }

    /**
     * Whether a fresh allow-token exists for this customer/provider/contact.
     */
    public function hasFreshAuthorisation(int $customerId, int $providerId, int $contactReferenceId): bool
    {
        return CallAuthorisationAttempt::query()
            ->where('customer_user_id', $customerId)
            ->where('provider_id', $providerId)
            ->where('contact_reference_id', $contactReferenceId)
            ->where('server_decision', 'allow')
            ->whereNull('consumed_at')
            ->where('authorisation_expires_at', '>', now())
            ->exists();
    }

    /**
     * @return array<string, mixed>
     */
    private function deny(
        User $customer,
        int $providerId,
        int $contactReferenceId,
        string $clientIdempotencyKey,
        string $reasonCode,
        string $label,
        ?EligibilityResult $eligibility = null,
        ?string $unavailableReason = null,
        ?int $requestedServiceCategoryId = null,
    ): array {
        // Client-facing reason_code: keep underlying code except account_*
        // which map to provider_unavailable (no account-status leak).
        // outside_declared_coverage / service_category_mismatch returned as-is.
        $safeReason = match ($reasonCode) {
            'account_suspended', 'account_closed', 'account_inactive', 'customer_blocked' => 'provider_unavailable',
            default => $reasonCode,
        };

        $safeLabel = $this->resolveDenyLabel($reasonCode, $unavailableReason, $label);

        $response = [
            'decision' => 'deny',
            'reason_code' => $safeReason,
            'provider_unavailable_label' => $safeLabel,
        ];

        $attempt = CallAuthorisationAttempt::query()->create([
            'customer_user_id' => $customer->id,
            'provider_id' => $providerId,
            'contact_reference_id' => $contactReferenceId,
            'requested_at' => now(),
            'server_decision' => 'deny',
            'reason_code' => $reasonCode,
            'unavailable_reason_snapshot' => $unavailableReason,
            'policy_version' => $eligibility?->policyVersion ?? EligibilityEvaluator::POLICY_VERSION,
            'client_idempotency_key' => $clientIdempotencyKey,
            'authorisation_token_hash' => null,
            'authorisation_expires_at' => null,
            'consumed_at' => null,
            'response_snapshot' => $response,
            'dialler_handoff_state' => 'not_attempted',
            'created_at' => now(),
        ]);

        $this->auditLogger->write(
            actorUserId: $customer->id,
            action: 'call_denied',
            targetType: $attempt,
            targetId: $attempt->id,
            reason: $reasonCode,
            // Coordinates / phone stay out of audit metadata; unavailable_reason is allowed.
            metadata: [
                'provider_id' => $providerId,
                'unavailable_reason' => $unavailableReason,
                'service_category_id' => $requestedServiceCategoryId,
            ],
        );

        return $response;
    }

    /**
     * Decision 1B: paused/offline get specific copy; everything else generic.
     */
    private function resolveDenyLabel(
        string $reasonCode,
        ?string $unavailableReason = null,
        ?string $fallback = null,
    ): string {
        $labels = config('deny_labels', []);

        if ($reasonCode === 'provider_unavailable') {
            if (in_array($unavailableReason, ['paused', 'offline'], true)) {
                return $labels[$unavailableReason] ?? 'This provider is not taking calls right now. Try again later.';
            }
            if (in_array($unavailableReason, ['suspended', 'reviewing'], true)) {
                return $labels[$unavailableReason] ?? 'Provider unavailable';
            }
        }

        if (isset($labels[$reasonCode])) {
            return $labels[$reasonCode];
        }

        return $fallback ?? 'Provider unavailable';
    }

    private function maskPhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($digits) < 4) {
            return '****';
        }

        return '***'.substr($digits, -4);
    }
}
