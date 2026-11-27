<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminPlanController extends Controller
{
    public function index(): JsonResponse
    {
        $plans = Plan::query()
            ->orderBy('type')
            ->orderByDesc('is_active')
            ->orderBy('id')
            ->get()
            ->map(fn (Plan $plan) => $plan->toApiArray())
            ->values()
            ->all();

        return response()->json(['data' => $plans]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', 'string', Rule::in([Plan::TYPE_PREMIUM, Plan::TYPE_PROMOTION])],
            'price' => ['required', 'integer', 'min:100'],
            'duration_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $plan = Plan::query()->create([
            'name' => $validated['name'],
            'type' => $validated['type'],
            'price' => $validated['price'],
            'duration_days' => $validated['duration_days'],
            'is_active' => array_key_exists('is_active', $validated)
                ? (bool) $validated['is_active']
                : true,
        ]);

        return response()->json(['plan' => $plan->toApiArray()], 201);
    }

    public function update(Request $request, Plan $plan): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'type' => ['sometimes', 'string', Rule::in([Plan::TYPE_PREMIUM, Plan::TYPE_PROMOTION])],
            'price' => ['sometimes', 'integer', 'min:100'],
            'duration_days' => ['sometimes', 'integer', 'min:1', 'max:3650'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $plan->forceFill($validated)->save();

        return response()->json(['plan' => $plan->fresh()->toApiArray()]);
    }
}
