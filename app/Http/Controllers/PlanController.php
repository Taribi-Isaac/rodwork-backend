<?php

namespace App\Http\Controllers;

use App\Models\Plan;
use Illuminate\Http\JsonResponse;

class PlanController extends Controller
{
    public function index(): JsonResponse
    {
        $plans = Plan::query()
            ->active()
            ->orderBy('type')
            ->orderBy('duration_days')
            ->orderBy('id')
            ->get()
            ->map(fn (Plan $plan) => $plan->toApiArray())
            ->values()
            ->all();

        $byType = [
            Plan::TYPE_PREMIUM => [],
            Plan::TYPE_PROMOTION => [],
        ];
        foreach ($plans as $plan) {
            $type = $plan['type'];
            if (! array_key_exists($type, $byType)) {
                $byType[$type] = [];
            }
            $byType[$type][] = $plan;
        }

        return response()->json([
            'data' => $plans,
            'by_type' => $byType,
        ]);
    }
}
