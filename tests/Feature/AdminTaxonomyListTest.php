<?php

namespace Tests\Feature;

use App\Models\ServiceCategory;
use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminTaxonomyListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(AdminUserSeeder::class);
    }

    public function test_admin_can_list_categories_with_synonyms(): void
    {
        $category = ServiceCategory::query()->create([
            'slug' => 'plumbing',
            'name' => 'Plumbing',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $admin = User::query()->where('email', 'admin@rodworkapp.com')->firstOrFail();
        Sanctum::actingAs($admin);

        $this->postJson('/api/admin/taxonomy/synonyms', [
            'category_id' => $category->id,
            'term' => 'plumber',
        ])->assertCreated();

        $this->getJson('/api/admin/taxonomy/categories')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Plumbing')
            ->assertJsonPath('data.0.synonyms.0.term', 'plumber');
    }
}
