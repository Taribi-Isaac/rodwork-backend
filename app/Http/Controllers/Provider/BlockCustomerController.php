<?php

namespace App\Http\Controllers\Provider;

use App\Http\Controllers\Controller;
use App\Http\Requests\Provider\BlockCustomerRequest;
use App\Services\BlockService;
use Illuminate\Http\JsonResponse;

class BlockCustomerController extends Controller
{
    public function __construct(
        private readonly BlockService $blocks,
    ) {}

    public function store(BlockCustomerRequest $request): JsonResponse
    {
        $block = $this->blocks->blockCustomer(
            $request->user(),
            (int) $request->validated('customer_user_id'),
        );

        return response()->json([
            'ok' => true,
            'blocked' => [
                'id' => $block->id,
                'provider_id' => $block->provider_id,
                'customer_user_id' => $block->customer_user_id,
            ],
        ], 201);
    }
}
