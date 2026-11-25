<?php

namespace App\Http\Controllers\Provider;

use App\Http\Controllers\Controller;
use App\Http\Requests\Provider\RespondToReviewRequest;
use App\Models\Review;
use App\Services\ReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProviderReviewController extends Controller
{
    public function __construct(
        private readonly ReviewService $reviews,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $payload = $this->reviews->listForOwner(
            $request->user(),
            (int) $request->query('per_page', 20),
        );

        return response()->json($payload);
    }

    public function respond(RespondToReviewRequest $request, Review $review): JsonResponse
    {
        $updated = $this->reviews->respondAsProvider(
            $request->user(),
            $review,
            (string) $request->validated('response_text'),
        );

        return response()->json([
            'review' => $this->reviews->publicPayload($updated),
        ]);
    }
}
