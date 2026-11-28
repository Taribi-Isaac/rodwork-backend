<?php

namespace Tests\Feature;

use App\Models\ProviderProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProviderPortfolioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    public function test_upload_four_portfolio_images_succeeds(): void
    {
        [$user, $profile] = $this->providerUser();
        Sanctum::actingAs($user);

        for ($i = 0; $i < 4; $i++) {
            $this->post('/api/provider/portfolio', [
                'image' => $this->jpegFixture(200 + $i, 200 + $i),
            ], ['Accept' => 'application/json'])
                ->assertOk()
                ->assertJsonCount($i + 1, 'portfolio_images')
                ->assertJsonCount($i + 1, 'portfolio_image_urls');
        }

        $paths = $profile->fresh()->portfolio_images;
        $this->assertIsArray($paths);
        $this->assertCount(4, $paths);
        foreach ($paths as $path) {
            Storage::disk('public')->assertExists($path);
        }
    }

    public function test_fifth_portfolio_image_rejected(): void
    {
        [$user, $profile] = $this->providerUser();
        Sanctum::actingAs($user);

        for ($i = 0; $i < 4; $i++) {
            $this->post('/api/provider/portfolio', [
                'image' => $this->jpegFixture(),
            ], ['Accept' => 'application/json'])->assertOk();
        }

        $this->post('/api/provider/portfolio', [
            'image' => $this->jpegFixture(),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'portfolio_full');

        $this->assertCount(4, $profile->fresh()->portfolio_images ?? []);
    }

    public function test_delete_index_zero_shifts_array(): void
    {
        [$user, $profile] = $this->providerUser();
        Sanctum::actingAs($user);

        $paths = [];
        for ($i = 0; $i < 3; $i++) {
            $response = $this->post('/api/provider/portfolio', [
                'image' => $this->jpegFixture(300 + $i, 300 + $i),
            ], ['Accept' => 'application/json'])->assertOk();
            $paths = $response->json('portfolio_images');
        }

        $first = $paths[0];
        $second = $paths[1];
        $third = $paths[2];

        $this->deleteJson('/api/provider/portfolio/0')
            ->assertOk()
            ->assertJsonPath('portfolio_images.0', $second)
            ->assertJsonPath('portfolio_images.1', $third)
            ->assertJsonCount(2, 'portfolio_images');

        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);
        $this->assertSame([$second, $third], $profile->fresh()->portfolio_images);
    }

    public function test_svg_rejected(): void
    {
        [$user] = $this->providerUser();
        Sanctum::actingAs($user);

        $svg = UploadedFile::fake()->createWithContent(
            'evil.svg',
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
        );

        $this->post('/api/provider/portfolio', [
            'image' => $svg,
        ], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    public function test_exif_stripped_from_portfolio(): void
    {
        [$user] = $this->providerUser();
        Sanctum::actingAs($user);

        $response = $this->post('/api/provider/portfolio', [
            'image' => $this->jpegWithFakeExif(),
        ], ['Accept' => 'application/json'])->assertOk();

        $path = $response->json('portfolio_images.0');
        $this->assertIsString($path);
        $bytes = Storage::disk('public')->get($path);
        $this->assertIsString($bytes);
        $this->assertStringNotContainsString('Exif', $bytes);
        $this->assertStringNotContainsString("\xFF\xE1", $bytes);
    }

    public function test_public_provider_detail_includes_portfolio_urls_not_phone(): void
    {
        [$user, $profile] = $this->providerUser(['phone' => '+2348099990000']);
        Sanctum::actingAs($user);

        $this->post('/api/provider/portfolio', [
            'image' => $this->jpegFixture(),
        ], ['Accept' => 'application/json'])->assertOk();

        $response = $this->getJson('/api/providers/'.$profile->id)
            ->assertOk()
            ->assertJsonCount(1, 'provider.portfolio_image_urls');

        $json = $response->json('provider');
        $this->assertArrayNotHasKey('phone', $json);
        $this->assertArrayNotHasKey('recovery_email', $json);
        $this->assertArrayHasKey('portfolio_image_urls', $json);
        $this->assertStringNotContainsString('+2348099990000', json_encode($json));
    }

    /**
     * @param  array<string, mixed>  $userAttrs
     * @return array{0: User, 1: ProviderProfile}
     */
    private function providerUser(array $userAttrs = []): array
    {
        $user = User::factory()->create(array_merge([
            'recovery_email' => 'portfolio@example.com',
        ], $userAttrs));
        $profile = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'display_name' => 'Portfolio Provider',
            'profile_type' => 'individual',
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
        ]);

        return [$user, $profile];
    }

    private function jpegFixture(int $width = 900, int $height = 700): UploadedFile
    {
        $manager = new ImageManager(new Driver);
        $image = $manager->create($width, $height)->fill('00aa55');
        $tmp = tempnam(sys_get_temp_dir(), 'rwport');
        $path = $tmp.'.jpg';
        rename($tmp, $path);
        file_put_contents($path, (string) $image->toJpeg(90));

        return new UploadedFile($path, 'portfolio.jpg', 'image/jpeg', null, true);
    }

    private function jpegWithFakeExif(): UploadedFile
    {
        $base = $this->jpegFixture(200, 200);
        $bytes = file_get_contents($base->getRealPath());
        $this->assertIsString($bytes);
        $fakeExif = "\xFF\xE1\x00\x10Exif\x00\x00FAKEEXIFDATA";
        $injected = substr($bytes, 0, 2).$fakeExif.substr($bytes, 2);
        $path = tempnam(sys_get_temp_dir(), 'rwexif').'.jpg';
        file_put_contents($path, $injected);

        return new UploadedFile($path, 'exif.jpg', 'image/jpeg', null, true);
    }
}
