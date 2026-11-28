<?php

namespace App\Http\Controllers\Provider;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Provider\DestroyCoverageRequest;
use App\Http\Requests\Provider\ListCoverageRequest;
use App\Http\Requests\Provider\StoreCoverageRequest;
use App\Http\Requests\Provider\UpdateCoverageRequest;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Services\ProviderCoverageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

class CoverageController extends Controller
{
    public function __construct(
        private readonly ProviderCoverageService $coverage,
    ) {}

    public function index(ListCoverageRequest $request): JsonResponse
    {
        $provider = $this->ownProvider($request->user()->id);
        $this->authorize('viewAny', [ProviderCoverageArea::class, $provider]);

        $limit = min(50, max(1, (int) $request->validated('limit', 20)));

        $areas = ProviderCoverageArea::query()
            ->where('provider_id', $provider->id)
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        return response()->json(['coverage' => $areas]);
    }

    public function store(StoreCoverageRequest $request): JsonResponse
    {
        Log::info('Coverage store request payload', [
            'user_id' => $request->user()?->id,
            'payload' => $request->all(),
        ]);

        $provider = $this->ownProvider($request->user()->id);
        $this->authorize('create', [ProviderCoverageArea::class, $provider]);

        $area = $this->coverage->create($request->user(), $provider, $request->validated());

        Log::info('Coverage store succeeded', [
            'user_id' => $request->user()?->id,
            'coverage_id' => $area->id,
            'area_type' => $area->area_type,
            'is_active' => $area->is_active,
        ]);

        return response()->json(['coverage' => $area], 201);
    }

    public function update(UpdateCoverageRequest $request, ProviderCoverageArea $coverage): JsonResponse
    {
        $this->authorize('update', $coverage);

        $area = $this->coverage->update($request->user(), $coverage, $request->validated());

        return response()->json(['coverage' => $area]);
    }

    public function destroy(DestroyCoverageRequest $request, ProviderCoverageArea $coverage): JsonResponse
    {
        $this->authorize('delete', $coverage);

        $area = $this->coverage->deactivate($request->user(), $coverage);

        return response()->json(['coverage' => $area]);
    }

    private function ownProvider(int $userId): ProviderProfile
    {
        $provider = ProviderProfile::query()->where('user_id', $userId)->first();

        if ($provider === null) {
            throw new ApiException('provider_required', 'Start provider onboarding before managing coverage.', 422);
        }

        return $provider;
    }
}
