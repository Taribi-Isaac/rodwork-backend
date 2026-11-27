<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FeaturedPromotion;
use App\Models\ProviderProfile;
use App\Models\Transaction;
use App\Services\AuditLogger;
use App\Services\ProviderOnboardingStateMachine;
use App\Services\ProviderPhotoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminProviderController extends Controller
{
    public function __construct(
        private readonly ProviderOnboardingStateMachine $stateMachine,
        private readonly AuditLogger $auditLogger,
        private readonly ProviderPhotoService $photos,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', ProviderProfile::class);

        $query = ProviderProfile::query()
            ->with(['user:id,phone,email,account_status'])
            ->orderByDesc('id');

        if ($request->filled('onboarding_state')) {
            $query->where('onboarding_state', (string) $request->query('onboarding_state'));
        }

        if ($request->filled('account_status')) {
            $status = (string) $request->query('account_status');
            $query->whereHas('user', fn ($q) => $q->where('account_status', $status));
        }

        if ($request->filled('q') || $request->filled('search')) {
            $term = trim((string) ($request->query('q') ?? $request->query('search')));
            if ($term !== '') {
                $like = '%'.$term.'%';
                $query->where(function ($q) use ($like) {
                    $q->where('display_name', 'like', $like)
                        ->orWhereHas('user', function ($userQuery) use ($like) {
                            $userQuery->where('phone', 'like', $like)
                                ->orWhere('email', 'like', $like);
                        });
                });
            }
        }

        $paginator = $query->paginate(
            perPage: min(100, max(1, (int) $request->query('per_page', 20))),
        );

        $paginator->getCollection()->transform(fn (ProviderProfile $profile) => $this->listItem($profile));

        return response()->json($paginator);
    }

    public function show(ProviderProfile $provider): JsonResponse
    {
        $this->authorize('view', $provider);

        $provider->load([
            'user:id,phone,email,recovery_email,account_status,created_at',
            'coverageAreas.serviceCategory:id,name,slug',
        ]);

        return response()->json([
            'provider' => $this->detailPayload($provider),
        ]);
    }

    public function suspend(Request $request, ProviderProfile $provider): JsonResponse
    {
        $this->authorize('suspend', $provider);

        $reason = $request->input('reason');
        $reason = is_string($reason) ? $reason : null;

        $snapshot = DB::transaction(function () use ($provider, $request, $reason) {
            $snapshot = $this->stateMachine->suspend($provider, $request->user(), $reason);

            $user = $provider->user()->lockForUpdate()->first();
            if ($user !== null && $user->account_status !== 'suspended') {
                $from = $user->account_status;
                $user->forceFill(['account_status' => 'suspended'])->save();

                $this->auditLogger->write(
                    actorUserId: $request->user()->id,
                    action: 'user.account_suspended',
                    targetType: $user,
                    targetId: $user->id,
                    reason: $reason ?? 'admin_suspend',
                    metadata: [
                        'from' => $from,
                        'to' => 'suspended',
                        'provider_id' => $provider->id,
                    ],
                );
            }

            return $snapshot;
        });

        $provider->refresh()->load(['user:id,phone,email,account_status']);

        return response()->json([
            'provider' => $this->listItem($provider),
            'state' => $snapshot['state'],
        ]);
    }

    public function reinstate(Request $request, ProviderProfile $provider): JsonResponse
    {
        $this->authorize('reinstate', $provider);

        $reason = $request->input('reason');
        $reason = is_string($reason) ? $reason : null;

        $snapshot = DB::transaction(function () use ($provider, $request, $reason) {
            $snapshot = $this->stateMachine->reinstate($provider, $request->user(), $reason);

            $user = $provider->user()->lockForUpdate()->first();
            if ($user !== null && $user->account_status !== 'active') {
                $from = $user->account_status;
                $user->forceFill(['account_status' => 'active'])->save();

                $this->auditLogger->write(
                    actorUserId: $request->user()->id,
                    action: 'user.account_reinstated',
                    targetType: $user,
                    targetId: $user->id,
                    reason: $reason ?? 'admin_reinstate',
                    metadata: [
                        'from' => $from,
                        'to' => 'active',
                        'provider_id' => $provider->id,
                    ],
                );
            }

            return $snapshot;
        });

        $provider->refresh()->load(['user:id,phone,email,account_status']);

        return response()->json([
            'provider' => $this->listItem($provider),
            'state' => $snapshot['state'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function listItem(ProviderProfile $profile): array
    {
        return [
            'id' => $profile->id,
            'display_name' => $profile->display_name,
            'onboarding_state' => $profile->onboarding_state,
            'is_mobile' => (bool) $profile->is_mobile,
            'account_status' => $profile->user?->account_status,
            'created_at' => optional($profile->created_at)?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detailPayload(ProviderProfile $profile): array
    {
        $coverage = $profile->coverageAreas->map(function ($area) {
            return [
                'id' => $area->id,
                'area_type' => $area->area_type,
                'named_area' => $area->named_area,
                'centroid_lat' => $area->centroid_lat,
                'centroid_lng' => $area->centroid_lng,
                'radius_meters' => $area->radius_meters,
                'is_active' => (bool) $area->is_active,
                'service_category' => $area->serviceCategory === null ? null : [
                    'id' => $area->serviceCategory->id,
                    'name' => $area->serviceCategory->name,
                    'slug' => $area->serviceCategory->slug,
                ],
            ];
        })->values()->all();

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

        $transactions = Transaction::query()
            ->where('user_id', $profile->user_id)
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (Transaction $tx) => [
                'id' => $tx->id,
                'reference' => $tx->reference,
                'amount' => (string) $tx->amount,
                'currency' => $tx->currency,
                'status' => $tx->status,
                'purpose' => $tx->purpose,
                'created_at' => optional($tx->created_at)?->toIso8601String(),
            ])
            ->values()
            ->all();

        $promotions = FeaturedPromotion::query()
            ->with('serviceCategory:id,name,slug')
            ->where('provider_id', $profile->id)
            ->orderByDesc('id')
            ->limit(50)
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
                'transaction_id' => $promo->transaction_id,
            ])
            ->values()
            ->all();

        return [
            'id' => $profile->id,
            'display_name' => $profile->display_name,
            'profile_type' => $profile->profile_type,
            'onboarding_state' => $profile->onboarding_state,
            'is_mobile' => (bool) $profile->is_mobile,
            'is_discoverable' => (bool) $profile->is_discoverable,
            'is_premium' => $profile->isPremiumActive(),
            'premium_expires_at' => optional($profile->premium_expires_at)?->toIso8601String(),
            'profile_photo_url' => $this->photos->publicUrl($profile->profile_photo_path),
            'business_photo_url' => $this->photos->publicUrl($profile->business_photo_path),
            'created_at' => optional($profile->created_at)?->toIso8601String(),
            'user' => [
                'id' => $profile->user?->id,
                'phone' => $profile->user?->phone,
                'email' => $profile->user?->email,
                'recovery_email' => $profile->user?->recovery_email,
                'account_status' => $profile->user?->account_status,
            ],
            'coverage_areas' => $coverage,
            'services' => $services,
            'transactions' => $transactions,
            'promotions' => $promotions,
        ];
    }
}
