<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\ServiceCategory;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TaxonomyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_taxonomy_create_update_preserves_history_and_slug_immutable_when_referenced(): void
    {
        $admin = $this->adminWithTaxonomy();

        Sanctum::actingAs($admin);
        $create = $this->postJson('/api/admin/taxonomy/categories', [
            'name' => 'Plumbing',
            'slug' => 'plumbing',
        ])->assertCreated();

        $id = $create->json('category.id');

        $this->patchJson('/api/admin/taxonomy/categories/'.$id, [
            'name' => 'Plumbing & Pipes',
        ])->assertOk()->assertJsonPath('category.name', 'Plumbing & Pipes')
            ->assertJsonPath('category.slug', 'plumbing');

        $this->assertTrue(AuditEvent::query()->where('action', 'taxonomy.category_created')->exists());
        $this->assertTrue(AuditEvent::query()->where('action', 'taxonomy.category_updated')->exists());

        // Unreferenced slug change still allowed.
        $this->patchJson('/api/admin/taxonomy/categories/'.$id, [
            'slug' => 'plumbing-services',
        ])->assertOk()->assertJsonPath('category.slug', 'plumbing-services');

        $providerUser = User::factory()->create(['phone' => '+2348030000001']);
        $provider = ProviderProfile::factory()->create([
            'user_id' => $providerUser->id,
            'display_name' => 'Pipes Co',
            'profile_type' => 'business',
            'onboarding_state' => 'details_submitted',
        ]);
        ProviderCoverageArea::query()->create([
            'provider_id' => $provider->id,
            'service_category_id' => $id,
            'area_type' => 'named_area',
            'named_area' => 'Port Harcourt',
            'is_active' => true,
        ]);

        $this->patchJson('/api/admin/taxonomy/categories/'.$id, [
            'slug' => 'plumbing-v2',
        ])->assertStatus(422)->assertJsonPath('code', 'slug_immutable');
    }

    public function test_synonym_add_remove_writes_audit_event(): void
    {
        $admin = $this->adminWithTaxonomy();
        Sanctum::actingAs($admin);

        $categoryId = $this->postJson('/api/admin/taxonomy/categories', [
            'name' => 'Electrical',
            'slug' => 'electrical',
        ])->assertCreated()->json('category.id');

        $synonymId = $this->postJson('/api/admin/taxonomy/categories/'.$categoryId.'/synonyms', [
            'term' => 'electrician',
        ])->assertCreated()->json('synonym.id');

        $this->assertTrue(AuditEvent::query()->where('action', 'taxonomy.synonym_added')->exists());

        $this->deleteJson('/api/admin/taxonomy/categories/'.$categoryId.'/synonyms/'.$synonymId)
            ->assertOk();

        $this->assertTrue(AuditEvent::query()->where('action', 'taxonomy.synonym_removed')->exists());
    }

    public function test_non_admin_cannot_post_taxonomy(): void
    {
        $user = User::factory()->create(['phone' => '+2348030000002']);
        Sanctum::actingAs($user);

        $this->postJson('/api/admin/taxonomy/categories', [
            'name' => 'Forbidden',
            'slug' => 'forbidden',
        ])->assertStatus(403)->assertJsonPath('code', 'forbidden');
    }

    public function test_public_taxonomy_lists_active_only(): void
    {
        ServiceCategory::query()->create([
            'slug' => 'active-cat',
            'name' => 'Active',
            'is_active' => true,
            'sort_order' => 1,
        ]);
        ServiceCategory::query()->create([
            'slug' => 'inactive-cat',
            'name' => 'Inactive',
            'is_active' => false,
            'sort_order' => 2,
        ]);

        $response = $this->getJson('/api/taxonomy/categories')->assertOk();
        $slugs = collect($response->json('data'))->pluck('slug');
        $this->assertTrue($slugs->contains('active-cat'));
        $this->assertFalse($slugs->contains('inactive-cat'));
    }

    private function adminWithTaxonomy(): User
    {
        $admin = User::factory()->create(['phone' => '+2348030000099']);
        $permissionId = DB::table('permissions')->where('name', 'taxonomy.manage')->value('id');
        DB::table('user_permission')->insert([
            'user_id' => $admin->id,
            'permission_id' => $permissionId,
            'expires_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $admin;
    }
}
