<?php

namespace App\Http\Controllers\Provider;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\FeaturedPromotion;
use App\Models\ProviderProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PromotionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();
        $profile = $user->providerProfile;

        if ($profile === null) {
            throw new ApiException(
                'provider_required',
                'A provider profile is required to view promotions.',
                400,
            );
        }

        $promotions = FeaturedPromotion::query()
            ->with('serviceCategory:id,name,slug')
            ->where('provider_id', $profile->id)
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(fn (FeaturedPromotion $promo) => [
                'id' => $promo->id,
                'status' => $promo->status,
                'starts_at' => optional($promo->starts_at)?->toIso8601String(),
                'ends_at' => optional($promo->ends_at)?->toIso8601String(),
                'is_active' => $promo->isCurrentlyActive(),
                'service_category' => $promo->serviceCategory === null ? null : [
                    'id' => $promo->serviceCategory->id,
                    'name' => $promo->serviceCategory->name,
                    'slug' => $promo->serviceCategory->slug,
                ],
            ])
            ->values()
            ->all();

        return response()->json([
            'data' => $promotions,
            'active' => array_values(array_filter(
                $promotions,
                static fn (array $row): bool => (bool) $row['is_active'],
            )),
            'is_premium' => $profile->isPremiumActive(),
            'premium_discount_percent' => $profile->isPremiumActive() ? 20 : 0,
        ]);
    }
}
