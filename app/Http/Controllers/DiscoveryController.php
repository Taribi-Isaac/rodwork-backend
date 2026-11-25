<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Http\Requests\Discovery\DiscoverProvidersRequest;
use App\Services\DiscoveryQuery;
use Illuminate\Http\JsonResponse;

class DiscoveryController extends Controller
{
    public function __construct(
        private readonly DiscoveryQuery $discovery,
    ) {}

    public function providers(DiscoverProvidersRequest $request): JsonResponse
    {
        $rawQ = $request->validated('q');
        $normalizedQ = null;
        if ($rawQ !== null) {
            $normalizedQ = preg_replace('/\s+/u', ' ', trim((string) $rawQ)) ?? '';
            if ($normalizedQ === '') {
                throw new ApiException(
                    'query_empty',
                    'Please enter a service to search for.',
                    422,
                );
            }
        }

        // Optional Sanctum bearer: blocked providers stay hidden for that customer.
        $viewer = $request->user() ?? $request->user('sanctum');

        $result = $this->discovery->search(
            serviceCategoryId: $request->validated('service_category_id'),
            lat: (float) $request->validated('lat'),
            lng: (float) $request->validated('lng'),
            radiusKm: (float) ($request->validated('radius_km') ?? 25),
            limit: (int) ($request->validated('limit') ?? 20),
            namedArea: $request->validated('named_area'),
            cursor: $request->validated('cursor'),
            q: $normalizedQ,
            viewerUserId: $viewer?->id,
        );

        // Never expose raw SQL or coordinates in the public response.
        return response()->json([
            'data' => $result['data'],
            'next_cursor' => $result['next_cursor'],
        ]);
    }
}
