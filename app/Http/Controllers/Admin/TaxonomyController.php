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

    public function index(): JsonResponse
    {
        $this->authorize('viewAny', ServiceCategory::class);

        $categories = ServiceCategory::query()
            ->with(['synonyms' => fn ($q) => $q->orderBy('term')])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (ServiceCategory $category) => [
                'id' => $category->id,
                'parent_id' => $category->parent_id,
                'slug' => $category->slug,
                'name' => $category->name,
                'description' => $category->description,
                'is_active' => $category->is_active,
                'sort_order' => $category->sort_order,
                'synonyms' => $category->synonyms->map(fn ($s) => [
                    'id' => $s->id,
                    'term' => $s->term,
                ])->values()->all(),
            ]);

        return response()->json(['data' => $categories]);
    }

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

    public function storeSynonymByBody(AddSynonymRequest $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['required', 'integer', 'exists:service_categories,id'],
            'term' => ['required', 'string', 'max:255'],
        ]);

        $category = ServiceCategory::query()->findOrFail($validated['category_id']);
        $this->authorize('update', $category);

        $synonym = $this->taxonomy->addSynonym($request->user(), $category, $validated['term']);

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
