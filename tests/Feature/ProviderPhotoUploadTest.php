<?php

namespace Tests\Feature;

use App\Models\ProviderProfile;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProviderPhotoUploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        Storage::fake('public');
    }

    public function test_valid_jpeg_upload_returns_public_url(): void
    {
        [$user] = $this->providerUser();
        Sanctum::actingAs($user);

        $file = $this->jpegFixture(600, 400);

        $response = $this->post('/api/provider/upload-photo', [
            'type' => 'profile',
            'photo' => $file,
        ], ['Accept' => 'application/json']);

        $response->assertOk()
            ->assertJsonStructure(['photo_url', 'type']);

        $url = $response->json('photo_url');
        $this->assertIsString($url);
        $this->assertStringContainsString('/storage/', $url);

        $path = $user->providerProfile->fresh()->profile_photo_path;
        $this->assertNotNull($path);
        Storage::disk('public')->assertExists($path);
    }

    public function test_svg_upload_is_rejected(): void
    {
        [$user] = $this->providerUser();
        Sanctum::actingAs($user);

        $svg = UploadedFile::fake()->createWithContent(
            'evil.svg',
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
        );

        $this->post('/api/provider/upload-photo', [
            'type' => 'profile',
            'photo' => $svg,
        ], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    public function test_renamed_php_file_is_rejected_by_magic_bytes(): void
    {
        [$user] = $this->providerUser();
        Sanctum::actingAs($user);

        $path = tempnam(sys_get_temp_dir(), 'rwphp').'.jpg';
        file_put_contents($path, "<?php echo 'pwned'; ?>");

        $malicious = new UploadedFile($path, 'shell.jpg', 'image/jpeg', null, true);

        $this->post('/api/provider/upload-photo', [
            'type' => 'profile',
            'photo' => $malicious,
        ], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    public function test_file_over_2mb_is_rejected(): void
    {
        [$user] = $this->providerUser();
        Sanctum::actingAs($user);

        $big = UploadedFile::fake()->image('big.jpg')->size(2049);

        $this->post('/api/provider/upload-photo', [
            'type' => 'profile',
            'photo' => $big,
        ], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    public function test_exif_data_is_stripped_from_uploaded_image(): void
    {
        [$user] = $this->providerUser();
        Sanctum::actingAs($user);

        $withExif = $this->jpegWithFakeExif();
        $this->post('/api/provider/upload-photo', [
            'type' => 'profile',
            'photo' => $withExif,
        ], ['Accept' => 'application/json'])->assertOk();

        $path = $user->providerProfile->fresh()->profile_photo_path;
        $this->assertNotNull($path);
        $bytes = Storage::disk('public')->get($path);
        $this->assertIsString($bytes);
        // APP1 EXIF marker should not survive re-encode.
        $this->assertStringNotContainsString('Exif', $bytes);
        $this->assertStringNotContainsString("\xFF\xE1", $bytes);
    }

    public function test_provider_cannot_delete_photo_without_admin_force(): void
    {
        [$user, $profile] = $this->providerUser();
        Sanctum::actingAs($user);

        $this->post('/api/provider/upload-photo', [
            'type' => 'business',
            'photo' => $this->jpegFixture(),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->deleteJson('/api/provider/upload-photo/business')
            ->assertStatus(403);

        $this->assertNotNull($profile->fresh()->business_photo_path);
    }

    public function test_profile_photo_cannot_be_nulled_after_upload(): void
    {
        [$user, $profile] = $this->providerUser();
        Sanctum::actingAs($user);

        $this->post('/api/provider/upload-photo', [
            'type' => 'profile',
            'photo' => $this->jpegFixture(),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->assertNotNull($profile->fresh()->profile_photo_path);

        $this->deleteJson('/api/provider/upload-photo/profile?force=true')
            ->assertStatus(403);

        $this->assertNotNull($profile->fresh()->profile_photo_path);
    }

    public function test_upload_replaces_existing_profile_photo(): void
    {
        [$user, $profile] = $this->providerUser();
        Sanctum::actingAs($user);

        $this->post('/api/provider/upload-photo', [
            'type' => 'profile',
            'photo' => $this->jpegFixture(),
        ], ['Accept' => 'application/json'])->assertOk();

        $first = $profile->fresh()->profile_photo_path;
        $this->assertNotNull($first);
        Storage::disk('public')->assertExists($first);

        $this->post('/api/provider/upload-photo', [
            'type' => 'profile',
            'photo' => $this->jpegFixture(500, 500),
        ], ['Accept' => 'application/json'])->assertOk();

        $second = $profile->fresh()->profile_photo_path;
        $this->assertNotNull($second);
        $this->assertNotSame($first, $second);
        Storage::disk('public')->assertExists($second);
        Storage::disk('public')->assertMissing($first);
    }

    public function test_oversize_photo_returns_human_message(): void
    {
        [$user] = $this->providerUser();
        Sanctum::actingAs($user);

        $big = UploadedFile::fake()->image('big.jpg')->size(2049);

        $this->post('/api/provider/upload-photo', [
            'type' => 'profile',
            'photo' => $big,
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Photo must be 2MB or smaller.');
    }

    /**
     * @return array{0: User, 1: ProviderProfile}
     */
    private function providerUser(): array
    {
        $user = User::factory()->create(['recovery_email' => 'photo@example.com']);
        $profile = ProviderProfile::factory()->create([
            'user_id' => $user->id,
            'display_name' => 'Photo Provider',
            'onboarding_state' => ProviderProfile::STATE_DISCOVERABLE,
            'is_discoverable' => true,
        ]);

        return [$user, $profile];
    }

    private function jpegFixture(int $width = 900, int $height = 700): UploadedFile
    {
        $manager = new ImageManager(new Driver);
        $image = $manager->create($width, $height)->fill('ff0000');
        $tmp = tempnam(sys_get_temp_dir(), 'rwjpg');
        $path = $tmp.'.jpg';
        rename($tmp, $path);
        file_put_contents($path, (string) $image->toJpeg(90));

        return new UploadedFile($path, 'avatar.jpg', 'image/jpeg', null, true);
    }

    private function jpegWithFakeExif(): UploadedFile
    {
        $base = $this->jpegFixture(200, 200);
        $bytes = file_get_contents($base->getRealPath());
        $this->assertIsString($bytes);
        // Inject a synthetic APP1/Exif segment after SOI for the strip assertion.
        $fakeExif = "\xFF\xE1\x00\x10Exif\x00\x00FAKEEXIFDATA";
        $injected = substr($bytes, 0, 2).$fakeExif.substr($bytes, 2);
        $path = tempnam(sys_get_temp_dir(), 'rwexif').'.jpg';
        file_put_contents($path, $injected);

        return new UploadedFile($path, 'exif.jpg', 'image/jpeg', null, true);
    }
}
