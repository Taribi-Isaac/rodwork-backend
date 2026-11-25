<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreReviewRequest;
use App\Services\ReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    public function __construct(
        private readonly ReviewService $reviews,
    ) {}

    public function store(StoreReviewRequest $request): JsonResponse
    {
        $review = $this->reviews->upsertForCustomer(
            $request->user(),
            $request->validated(),
        );

        return response()->json([
            'review' => $this->reviews->publicPayload($review),
        ], 201);
    }

    public function indexForProvider(Request $request, int $provider): JsonResponse
    {
        $payload = $this->reviews->listForProvider(
            $provider,
            (int) $request->query('per_page', 20),
        );

        return response()->json($payload);
    }
}
