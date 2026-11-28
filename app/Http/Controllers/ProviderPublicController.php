<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\Review;
use App\Services\ProviderPhotoService;
use App\Services\ReviewService;
use Illuminate\Http\JsonResponse;

/**
 * Public customer-facing provider detail (no phone, no exact GPS).
 */
class ProviderPublicController extends Controller
{
    public function __construct(
        private readonly ReviewService $reviews,
        private readonly ProviderPhotoService $photos,
    ) {}

    public function show(int $provider): JsonResponse
    {
        $profile = ProviderProfile::query()
            ->with([
                'availability',
                'coverageAreas' => fn ($q) => $q->where('is_active', true)->with('serviceCategory:id,name,slug'),
            ])
            ->whereKey($provider)
            ->first();

        if ($profile === null) {
            throw new ApiException('provider_not_found', 'Provider not found.', 404);
        }

        // Only expose profiles that are (or were) customer-visible / discoverable states.
        if (
            ! $profile->is_discoverable
            && ! in_array($profile->onboarding_state, [
                ProviderProfile::STATE_DISCOVERABLE,
                ProviderProfile::STATE_SUSPENDED,
            ], true)
        ) {
            throw new ApiException('provider_not_found', 'Provider not found.', 404);
        }

        $avg = Review::query()->where('provider_id', $profile->id)->avg('rating');
        $total = Review::query()->where('provider_id', $profile->id)->count();

        $recent = Review::query()
            ->with(['customer:id,phone'])
            ->where('provider_id', $profile->id)
            ->orderByDesc('id')
            ->limit(3)
            ->get()
            ->map(fn (Review $review) => $this->reviews->publicPayload($review))
            ->values()
            ->all();

        $services = $profile->coverageAreas
            ->pluck('serviceCategory')
            ->filter()
            ->unique('id')
            ->map(fn ($cat) => [
                'id' => $cat->id,
                'name' => $cat->name,
                'slug' => $cat->slug,
            ])
            ->values()
            ->all();

        $coversAllServices = $profile->coverageAreas->contains(
            fn (ProviderCoverageArea $area) => $area->service_category_id === null,
        );

        $namedAreas = $profile->coverageAreas
            ->where('area_type', 'named_area')
            ->pluck('named_area')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $availability = $profile->availability;
        $availabilityLabel = $availability?->plainLanguageLabel() ?? 'Availability unknown';

        return response()->json([
            'provider' => [
                'id' => $profile->id,
                'display_name' => $profile->display_name,
                'profile_type' => $profile->profile_type,
                'is_mobile' => (bool) $profile->is_mobile,
                'is_discoverable' => (bool) $profile->is_discoverable,
                'is_premium' => $profile->isPremiumActive(),
                'premium_expires_at' => optional($profile->premium_expires_at)?->toIso8601String(),
                'profile_photo_url' => $this->photos->publicUrl($profile->profile_photo_path),
                'business_photo_url' => $this->photos->publicUrl($profile->business_photo_path),
                'bio' => $profile->bio,
                'business_name' => $profile->business_name,
                'portfolio_image_urls' => $this->photos->portfolioUrls($profile),
                'availability_label' => $availabilityLabel,
                'coverage_summary' => [
                    'label' => $this->coverageSummaryLabel($namedAreas, $coversAllServices, (bool) $profile->is_mobile),
                    'named_areas' => $namedAreas,
                    'is_mobile' => (bool) $profile->is_mobile,
                    'covers_all_services' => $coversAllServices,
                ],
                'services' => $services,
                'average_rating' => $avg !== null ? round((float) $avg, 2) : null,
                'total_reviews' => (int) $total,
                'recent_reviews' => $recent,
            ],
        ]);
    }

    /**
     * @param  list<string>  $namedAreas
     */
    private function coverageSummaryLabel(array $namedAreas, bool $coversAllServices, bool $isMobile): string
    {
        if ($namedAreas !== []) {
            return 'Covers '.implode(', ', $namedAreas);
        }

        if ($isMobile) {
            return 'Mobile provider — serves nearby areas';
        }

        if ($coversAllServices) {
            return 'Covers all services in their area';
        }

        return 'Serves this area';
    }
}
