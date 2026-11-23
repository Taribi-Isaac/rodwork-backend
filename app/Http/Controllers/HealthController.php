<?php

namespace App\Http\Controllers;

use App\Http\Requests\HealthRequest;
use Illuminate\Http\JsonResponse;

class HealthController extends Controller
{
    public function __invoke(HealthRequest $request): JsonResponse
    {
        return response()->json([
            'status' => 'ok',
            'app' => 'rodwork-backend',
            'time' => now()->toIso8601String(),
        ]);
    }
}
