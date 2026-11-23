<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\ServiceCategory;
use App\Models\ServiceSynonym;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sole writer for service_categories / service_synonyms. Never edit those tables directly.
 */
class TaxonomyService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @param  array{name: string, slug?: string, description?: ?string, parent_id?: ?int, is_active?: bool, sort_order?: int}  $data
     */
    public function createCategory(User $actor, array $data): ServiceCategory
    {
        return DB::transaction(function () use ($actor, $data) {
            $slug = $data['slug'] ?? Str::slug($data['name']);

            if (ServiceCategory::query()->where('slug', $slug)->exists()) {
                throw new ApiException('slug_taken', 'That category slug is already in use.', 422);
            }

            $category = ServiceCategory::query()->create([
                'parent_id' => $data['parent_id'] ?? null,
                'slug' => $slug,
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'is_active' => $data['is_active'] ?? true,
                'sort_order' => $data['sort_order'] ?? 0,
            ]);

            $this->auditLogger->write(
                actorUserId: $actor->id,
                action: 'taxonomy.category_created',
                targetType: $category,
                targetId: $category->id,
                reason: 'create',
                metadata: ['slug' => $category->slug, 'name' => $category->name],
            );

            return $category;
        });
    }

    /**
     * @param  array{name?: string, description?: ?string, parent_id?: ?int, is_active?: bool, sort_order?: int, slug?: string}  $data
     */
    public function updateCategory(User $actor, ServiceCategory $category, array $data): ServiceCategory
    {
        return DB::transaction(function () use ($actor, $category, $data) {
            $category = ServiceCategory::query()->whereKey($category->id)->lockForUpdate()->firstOrFail();

            if (array_key_exists('slug', $data) && $data['slug'] !== $category->slug) {
                if ($category->isReferenced()) {
                    throw new ApiException(
                        'slug_immutable',
                        'Category slug cannot change once the category is referenced.',
                        422,
                    );
                }

                if (ServiceCategory::query()->where('slug', $data['slug'])->where('id', '!=', $category->id)->exists()) {
                    throw new ApiException('slug_taken', 'That category slug is already in use.', 422);
                }

                $category->slug = $data['slug'];
            }

            foreach (['name', 'description', 'parent_id', 'is_active', 'sort_order'] as $field) {
                if (array_key_exists($field, $data)) {
                    $category->{$field} = $data[$field];
                }
            }

            $category->save();

            $this->auditLogger->write(
                actorUserId: $actor->id,
                action: 'taxonomy.category_updated',
                targetType: $category,
                targetId: $category->id,
                reason: 'update',
                metadata: ['slug' => $category->slug, 'name' => $category->name],
            );

            return $category->refresh();
        });
    }

    public function addSynonym(User $actor, ServiceCategory $category, string $term): ServiceSynonym
    {
        return DB::transaction(function () use ($actor, $category, $term) {
            $synonym = ServiceSynonym::query()->create([
                'service_category_id' => $category->id,
                'term' => $term,
            ]);

            $this->auditLogger->write(
                actorUserId: $actor->id,
                action: 'taxonomy.synonym_added',
                targetType: $synonym,
                targetId: $synonym->id,
                reason: 'create',
                metadata: ['service_category_id' => $category->id, 'term' => $term],
            );

            return $synonym;
        });
    }

    public function removeSynonym(User $actor, ServiceCategory $category, ServiceSynonym $synonym): void
    {
        DB::transaction(function () use ($actor, $category, $synonym) {
            if ((int) $synonym->service_category_id !== (int) $category->id) {
                throw new ApiException('synonym_mismatch', 'Synonym does not belong to this category.', 422);
            }

            $id = $synonym->id;
            $term = $synonym->term;
            $synonym->delete();

            $this->auditLogger->write(
                actorUserId: $actor->id,
                action: 'taxonomy.synonym_removed',
                targetType: ServiceSynonym::class,
                targetId: $id,
                reason: 'delete',
                metadata: ['service_category_id' => $category->id, 'term' => $term],
            );
        });
    }
}
