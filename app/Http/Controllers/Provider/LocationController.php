<?php

namespace App\Http\Controllers\Provider;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Provider\PostLocationRequest;
use App\Models\ProviderProfile;
use App\Services\ProviderLocationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;

class LocationController extends Controller
{
    public function __construct(
        private readonly ProviderLocationService $locations,
    ) {}

    public function store(PostLocationRequest $request): JsonResponse
    {
        $provider = ProviderProfile::query()->where('user_id', $request->user()->id)->first();
        if ($provider === null) {
            throw new ApiException('provider_required', 'Start provider onboarding first.', 422);
        }

        $this->authorize('manageAvailability', $provider);

        $clientCapturedAt = $request->validated('captured_at')
            ? Carbon::parse($request->validated('captured_at'))
            : null;

        $result = $this->locations->observe(
            $request->user(),
            $provider,
            (float) $request->validated('lat'),
            (float) $request->validated('lng'),
            $request->validated('accuracy_meters'),
            $clientCapturedAt,
        );

        return response()->json($result, 201);
    }
}
