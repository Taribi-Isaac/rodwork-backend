<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\ContactReference;
use App\Models\ProviderProfile;
use App\Models\Review;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class ReviewService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @param  array{provider_id: int, contact_reference_id: int, rating: int, text?: ?string}  $data
     */
    public function upsertForCustomer(User $customer, array $data): Review
    {
        $providerId = (int) $data['provider_id'];
        $contactReferenceId = (int) $data['contact_reference_id'];
        $rating = (int) $data['rating'];
        $text = array_key_exists('text', $data) ? $data['text'] : null;
        if (is_string($text)) {
            $text = trim($text);
            $text = $text === '' ? null : $text;
        }

        if ($rating < 1 || $rating > 5) {
            throw new ApiException('invalid_rating', 'Rating must be between 1 and 5.', 422);
        }

        $provider = ProviderProfile::query()->whereKey($providerId)->first();
        if ($provider === null) {
            throw new ApiException('provider_not_found', 'Provider not found.', 422);
        }

        /** @var ContactReference|null $ref */
        $ref = ContactReference::query()->whereKey($contactReferenceId)->first();
        if (
            $ref === null
            || (int) $ref->customer_user_id !== (int) $customer->id
            || (int) $ref->provider_id !== $providerId
            || ! $ref->isUsable()
            || $ref->pruned_at !== null
        ) {
            throw new ApiException(
                'invalid_contact_reference',
                'That contact is not valid for leaving a review.',
                422,
            );
        }

        return DB::transaction(function () use ($customer, $providerId, $contactReferenceId, $rating, $text, $ref) {
            $existing = Review::query()
                ->where('provider_id', $providerId)
                ->where('customer_user_id', $customer->id)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                $existing->forceFill([
                    'contact_reference_id' => $contactReferenceId,
                    'rating' => $rating,
                    'text' => $text,
                ])->save();

                $this->auditLogger->write(
                    actorUserId: $customer->id,
                    action: 'review_updated',
                    targetType: $existing,
                    targetId: $existing->id,
                    reason: 'upsert',
                    metadata: [
                        'provider_id' => $providerId,
                        'contact_reference_id' => $contactReferenceId,
                        'rating' => $rating,
                    ],
                );

                return $existing->refresh();
            }

            $review = Review::query()->create([
                'provider_id' => $providerId,
                'customer_user_id' => $customer->id,
                'contact_reference_id' => $ref->id,
                'rating' => $rating,
                'text' => $text,
            ]);

            $this->auditLogger->write(
                actorUserId: $customer->id,
                action: 'review_created',
                targetType: $review,
                targetId: $review->id,
                reason: 'create',
                metadata: [
                    'provider_id' => $providerId,
                    'contact_reference_id' => $contactReferenceId,
                    'rating' => $rating,
                ],
            );

            return $review;
        });
    }

    /**
     * @return array{data: list<array<string, mixed>>, average_rating: float|null, total: int, current_page: int, last_page: int, per_page: int}
     */
    public function listForProvider(int $providerId, int $perPage = 20, bool $includeCustomerUserId = false): array
    {
        $provider = ProviderProfile::query()->whereKey($providerId)->first();
        if ($provider === null) {
            throw new ApiException('provider_not_found', 'Provider not found.', 404);
        }

        $avg = Review::query()->where('provider_id', $providerId)->avg('rating');
        $total = Review::query()->where('provider_id', $providerId)->count();

        /** @var LengthAwarePaginator $paginator */
        $paginator = Review::query()
            ->with(['customer:id,phone'])
            ->where('provider_id', $providerId)
            ->orderByDesc('id')
            ->paginate(min(50, max(1, $perPage)));

        $data = collect($paginator->items())
            ->map(function (Review $review) use ($includeCustomerUserId) {
                $payload = $this->publicPayload($review);
                if ($includeCustomerUserId) {
                    $payload['customer_user_id'] = (int) $review->customer_user_id;
                }

                return $payload;
            })
            ->values()
            ->all();

        return [
            'data' => $data,
            'average_rating' => $avg !== null ? round((float) $avg, 2) : null,
            'total' => (int) $total,
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
        ];
    }

    /**
     * Reviews for the authenticated provider's own profile (includes customer_user_id for blocking).
     *
     * @return array{data: list<array<string, mixed>>, average_rating: float|null, total: int, current_page: int, last_page: int, per_page: int}
     */
    public function listForOwner(User $actor, int $perPage = 20): array
    {
        $provider = ProviderProfile::query()->where('user_id', $actor->id)->first();
        if ($provider === null) {
            throw new ApiException(
                'provider_required',
                'Start provider onboarding before viewing reviews.',
                422,
            );
        }

        return $this->listForProvider($provider->id, $perPage, includeCustomerUserId: true);
    }

    public function respondAsProvider(User $actor, Review $review, string $responseText): Review
    {
        $responseText = trim($responseText);
        if ($responseText === '') {
            throw new ApiException('response_required', 'Please write a short reply.', 422);
        }

        $owned = ProviderProfile::query()
            ->where('user_id', $actor->id)
            ->whereKey($review->provider_id)
            ->exists();

        if (! $owned) {
            throw new ApiException('forbidden', 'You can only reply to reviews on your profile.', 403);
        }

        return DB::transaction(function () use ($actor, $review, $responseText) {
            $review->forceFill([
                'provider_response' => $responseText,
            ])->save();

            $this->auditLogger->write(
                actorUserId: $actor->id,
                action: 'review_response_posted',
                targetType: $review,
                targetId: $review->id,
                reason: 'provider_response',
                metadata: [
                    'provider_id' => $review->provider_id,
                ],
            );

            return $review->refresh();
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function publicPayload(Review $review): array
    {
        return [
            'id' => $review->id,
            'rating' => $review->rating,
            'text' => $review->text,
            'provider_response' => $review->provider_response,
            'created_at' => optional($review->created_at)?->toIso8601String(),
            'customer_name_masked' => $this->maskCustomer($review->customer),
        ];
    }

    private function maskCustomer(?User $customer): string
    {
        $phone = $customer?->phone;
        if (! is_string($phone) || $phone === '') {
            return 'Customer';
        }

        if (preg_match('/(\d{4})$/', $phone, $m) === 1) {
            return 'Customer •••'.$m[1];
        }

        return 'Customer';
    }
}
