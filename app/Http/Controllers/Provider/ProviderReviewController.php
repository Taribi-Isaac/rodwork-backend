<?php

namespace App\Http\Controllers\Provider;

use App\Http\Controllers\Controller;
use App\Http\Requests\Provider\RespondToReviewRequest;
use App\Models\Review;
use App\Services\ReviewService;
use Illuminate\Http\JsonResponse;

class ProviderReviewController extends Controller
{
    public function __construct(
        private readonly ReviewService $reviews,
    ) {}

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
