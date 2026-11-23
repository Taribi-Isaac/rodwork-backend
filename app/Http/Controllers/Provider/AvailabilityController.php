<?php

namespace App\Http\Controllers\Provider;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Provider\ShowAvailabilityRequest;
use App\Http\Requests\Provider\UpdateAvailabilityRequest;
use App\Models\ProviderProfile;
use App\Services\ProviderAvailabilityService;
use Illuminate\Http\JsonResponse;

class AvailabilityController extends Controller
{
    public function __construct(
        private readonly ProviderAvailabilityService $availability,
    ) {}

    public function show(ShowAvailabilityRequest $request): JsonResponse
    {
        $provider = $this->ownProvider($request->user()->id);
        $this->authorize('manageAvailability', $provider);

        return response()->json($this->availability->get($provider));
    }

    public function update(UpdateAvailabilityRequest $request): JsonResponse
    {
        $provider = $this->ownProvider($request->user()->id);
        $this->authorize('manageAvailability', $provider);

        $result = $this->availability->put(
            $request->user(),
            $provider,
            (bool) $request->boolean('is_available'),
            $request->validated('unavailable_reason') ?? null,
        );

        return response()->json($result);
    }

    private function ownProvider(int $userId): ProviderProfile
    {
        $provider = ProviderProfile::query()->where('user_id', $userId)->first();

        if ($provider === null) {
            throw new ApiException('provider_required', 'Start provider onboarding before managing availability.', 422);
        }

        return $provider;
    }
}
