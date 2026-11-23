<?php

namespace App\Http\Controllers;

use App\Http\Requests\Taxonomy\ListCategoriesRequest;
use App\Models\ServiceCategory;
use Illuminate\Http\JsonResponse;

class TaxonomyController extends Controller
{
    /**
     * Public read of active categories (cursor-paginated).
     */
    public function index(ListCategoriesRequest $request): JsonResponse
    {
        $perPage = (int) ($request->validated('per_page') ?? 50);

        $categories = ServiceCategory::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->cursorPaginate($perPage);

        return response()->json($categories);
    }
}
