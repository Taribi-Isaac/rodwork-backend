<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Http\Requests\Voice\VoiceSearchRequest;
use App\Services\DiscoveryQuery;
use App\Services\IntentParserService;
use Illuminate\Http\JsonResponse;

class VoiceSearchController extends Controller
{
    public function __construct(
        private readonly IntentParserService $parser,
        private readonly DiscoveryQuery $discovery,
    ) {}

    public function __invoke(VoiceSearchRequest $request): JsonResponse
    {
        $transcript = trim((string) $request->validated('transcript'));
        if ($transcript === '') {
            throw new ApiException(
                'query_empty',
                'Please say or enter a service to search for.',
                422,
            );
        }

        /** @var array<string, array{lat?: mixed, lng?: mixed, display_name?: mixed, displayName?: mixed}> $cityLookup */
        $cityLookup = $request->validated('city_lookup');

        $parsed = $this->parser->parse(
            transcript: $transcript,
            fallbackLat: (float) $request->validated('lat'),
            fallbackLng: (float) $request->validated('lng'),
            cityLookup: $cityLookup,
            fallbackAreaLabel: $request->validated('area_label'),
        );

        $parsedQuery = trim($parsed['parsed_query']);
        if ($parsedQuery === '') {
            throw new ApiException(
                'query_empty',
                'Please say or enter a service to search for.',
                422,
            );
        }

        $viewer = $request->user() ?? $request->user('sanctum');

        $result = $this->discovery->search(
            serviceCategoryId: $parsed['service_category_id'],
            lat: $parsed['parsed_lat'],
            lng: $parsed['parsed_lng'],
            radiusKm: (float) ($request->validated('radius_km') ?? 25),
            limit: (int) ($request->validated('limit') ?? 20),
            namedArea: null,
            cursor: null,
            q: $parsedQuery,
            viewerUserId: $viewer?->id,
        );

        return response()->json([
            'parsed_query' => $parsedQuery,
            'parsed_lat' => $parsed['parsed_lat'],
            'parsed_lng' => $parsed['parsed_lng'],
            'parsed_area_label' => $parsed['parsed_area_label'],
            'service_category_id' => $parsed['service_category_id'],
            'use_gps' => $parsed['use_gps'],
            'providers' => $result['data'],
        ]);
    }
}
