<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AddSynonymRequest;
use App\Http\Requests\Admin\CreateCategoryRequest;
use App\Http\Requests\Admin\DestroySynonymRequest;
use App\Http\Requests\Admin\UpdateCategoryRequest;
use App\Models\ServiceCategory;
use App\Models\ServiceSynonym;
use App\Services\TaxonomyService;
use Illuminate\Http\JsonResponse;

class TaxonomyController extends Controller
{
    public function __construct(
        private readonly TaxonomyService $taxonomy,
    ) {}

    public function store(CreateCategoryRequest $request): JsonResponse
    {
        $this->authorize('create', ServiceCategory::class);

        $category = $this->taxonomy->createCategory($request->user(), $request->validated());

        return response()->json(['category' => $category], 201);
    }

    public function update(UpdateCategoryRequest $request, ServiceCategory $category): JsonResponse
    {
        $this->authorize('update', $category);

        $category = $this->taxonomy->updateCategory($request->user(), $category, $request->validated());

        return response()->json(['category' => $category]);
    }

    public function storeSynonym(AddSynonymRequest $request, ServiceCategory $category): JsonResponse
    {
        $this->authorize('update', $category);

        $synonym = $this->taxonomy->addSynonym($request->user(), $category, $request->validated('term'));

        return response()->json(['synonym' => $synonym], 201);
    }

    public function destroySynonym(
        DestroySynonymRequest $request,
        ServiceCategory $category,
        ServiceSynonym $synonym,
    ): JsonResponse {
        $this->authorize('update', $category);

        $this->taxonomy->removeSynonym($request->user(), $category, $synonym);

        return response()->json(['status' => 'removed']);
    }
}
