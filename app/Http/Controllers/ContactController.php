<?php

namespace App\Http\Controllers;

use App\Http\Requests\Contact\InitiateContactRequest;
use App\Http\Requests\Contact\ListRecentContactsRequest;
use App\Models\ContactReference;
use App\Models\Review;
use App\Services\ContactReferenceService;
use App\Services\ProviderPhotoService;
use Illuminate\Http\JsonResponse;

class ContactController extends Controller
{
    public function __construct(
        private readonly ContactReferenceService $contacts,
        private readonly ProviderPhotoService $photos,
    ) {}

    public function initiate(InitiateContactRequest $request): JsonResponse
    {
        $result = $this->contacts->initiate(
            $request->user(),
            (int) $request->validated('provider_id'),
        );

        return response()->json($result, 201);
    }

    public function recent(ListRecentContactsRequest $request): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();
        $perPage = (int) ($request->validated('per_page') ?? 20);
        $perPage = max(1, min(50, $perPage));

        $paginator = ContactReference::query()
            ->with(['provider:id,display_name,profile_photo_path,onboarding_state,is_discoverable'])
            ->where('customer_user_id', $user->id)
            ->whereNull('revoked_at')
            ->whereNull('pruned_at')
            ->where('provider_facing_visible_until', '>', now())
            ->orderByDesc('initiated_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        $reviewedIds = Review::query()
            ->where('customer_user_id', $user->id)
            ->whereIn('contact_reference_id', $paginator->getCollection()->pluck('id'))
            ->pluck('contact_reference_id')
            ->all();
        $reviewedLookup = array_fill_keys(array_map('intval', $reviewedIds), true);

        $data = $paginator->getCollection()->map(function (ContactReference $ref) use ($reviewedLookup) {
            $provider = $ref->provider;

            return [
                'id' => $ref->id,
                'provider_id' => $ref->provider_id,
                'display_name' => $provider?->display_name,
                'photo_url' => $this->photos->publicUrl($provider?->profile_photo_path),
                'created_at' => optional($ref->initiated_at)?->toIso8601String(),
                'provider_facing_visible_until' => optional($ref->provider_facing_visible_until)?->toIso8601String(),
                'has_review' => isset($reviewedLookup[(int) $ref->id]),
            ];
        })->values()->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }
}
