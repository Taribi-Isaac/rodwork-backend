<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\ProviderProfile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;

class ProviderPhotoService
{
    public const TYPE_PROFILE = 'profile';

    public const TYPE_BUSINESS = 'business';

    public const MAX_EDGE = 800;

    public const MAX_PORTFOLIO = 4;

    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @return array{photo_url: string, path: string, type: string}
     */
    public function upload(ProviderProfile $profile, UploadedFile $photo, string $type, int $actorUserId): array
    {
        $column = $this->columnForType($type);
        $detectedMime = $this->assertMagicMime($photo);
        $extension = str_contains($detectedMime, 'png') ? 'png' : 'jpg';

        $filename = sprintf(
            'providers/%d/%s_%s.%s',
            $profile->id,
            $type,
            Str::lower(Str::random(16)),
            $extension === 'jpeg' ? 'jpg' : $extension,
        );

        $processed = $this->processImage($photo, $extension);

        $disk = Storage::disk('public');
        $stored = $disk->put($filename, $processed);
        if ($stored === false) {
            throw new ApiException('upload_failed', 'Could not store the photo.', 500);
        }

        $previous = $profile->{$column};
        $profile->forceFill([$column => $filename])->save();

        if (is_string($previous) && $previous !== '' && $previous !== $filename && $disk->exists($previous)) {
            $disk->delete($previous);
        }

        $this->auditLogger->write(
            actorUserId: $actorUserId,
            action: 'provider.photo_uploaded',
            targetType: $profile,
            targetId: $profile->id,
            reason: $type,
            metadata: ['path' => $filename, 'type' => $type],
        );

        return [
            'photo_url' => $this->publicUrl($filename),
            'path' => $filename,
            'type' => $type,
        ];
    }

    public function delete(ProviderProfile $profile, string $type, int $actorUserId): void
    {
        $column = $this->columnForType($type);
        $path = $profile->{$column};
        $disk = Storage::disk('public');

        // Profile photo may not return to null after the first successful upload.
        if ($type === self::TYPE_PROFILE && filled($path)) {
            throw new ApiException(
                'profile_photo_required',
                'Profile photo cannot be removed after it has been uploaded. Upload a new photo to replace it.',
                422,
            );
        }

        if (is_string($path) && $path !== '' && $disk->exists($path)) {
            $disk->delete($path);
        }

        $profile->forceFill([$column => null])->save();

        $this->auditLogger->write(
            actorUserId: $actorUserId,
            action: 'provider.photo_deleted',
            targetType: $profile,
            targetId: $profile->id,
            reason: $type,
            metadata: ['type' => $type, 'path' => $path],
        );
    }

    public function publicUrl(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        return Storage::disk('public')->url($path);
    }

    /**
     * @return list<string>
     */
    public function portfolioUrls(ProviderProfile $profile): array
    {
        $paths = $this->portfolioPaths($profile);
        $urls = [];
        foreach ($paths as $path) {
            $url = $this->publicUrl($path);
            if (is_string($url) && $url !== '') {
                $urls[] = $url;
            }
        }

        return $urls;
    }

    /**
     * Append one portfolio image (max 4). Reuses EXIF strip + resize.
     *
     * @return array{portfolio_images: list<string>, portfolio_image_urls: list<string>, path: string}
     */
    public function uploadPortfolio(ProviderProfile $profile, UploadedFile $photo, int $actorUserId): array
    {
        $paths = $this->portfolioPaths($profile);
        if (count($paths) >= self::MAX_PORTFOLIO) {
            throw new ApiException(
                'portfolio_full',
                'You can upload at most 4 portfolio photos.',
                422,
            );
        }

        $detectedMime = $this->assertMagicMime($photo);
        $extension = str_contains($detectedMime, 'png') ? 'png' : 'jpg';
        $filename = sprintf(
            'providers/%d/portfolio_%s.%s',
            $profile->id,
            Str::lower(Str::random(16)),
            $extension,
        );

        $processed = $this->processImage($photo, $extension);
        $disk = Storage::disk('public');
        if ($disk->put($filename, $processed) === false) {
            throw new ApiException('upload_failed', 'Could not store the photo.', 500);
        }

        $paths[] = $filename;
        $profile->forceFill(['portfolio_images' => $paths])->save();

        $this->auditLogger->write(
            actorUserId: $actorUserId,
            action: 'provider.portfolio_uploaded',
            targetType: $profile,
            targetId: $profile->id,
            reason: 'portfolio',
            metadata: ['path' => $filename, 'count' => count($paths)],
        );

        return [
            'portfolio_images' => $paths,
            'portfolio_image_urls' => $this->portfolioUrls($profile->fresh()),
            'path' => $filename,
        ];
    }

    /**
     * Replace portfolio image at index (or append if index == count when < 4).
     *
     * @return array{portfolio_images: list<string>, portfolio_image_urls: list<string>}
     */
    public function replacePortfolio(ProviderProfile $profile, int $index, UploadedFile $photo, int $actorUserId): array
    {
        $paths = $this->portfolioPaths($profile);
        if ($index < 0 || $index > count($paths) || $index >= self::MAX_PORTFOLIO) {
            throw new ApiException('invalid_portfolio_index', 'Portfolio image index is invalid.', 422);
        }

        $detectedMime = $this->assertMagicMime($photo);
        $extension = str_contains($detectedMime, 'png') ? 'png' : 'jpg';
        $filename = sprintf(
            'providers/%d/portfolio_%s.%s',
            $profile->id,
            Str::lower(Str::random(16)),
            $extension,
        );

        $processed = $this->processImage($photo, $extension);
        $disk = Storage::disk('public');
        if ($disk->put($filename, $processed) === false) {
            throw new ApiException('upload_failed', 'Could not store the photo.', 500);
        }

        if ($index < count($paths)) {
            $previous = $paths[$index];
            $paths[$index] = $filename;
            if (is_string($previous) && $previous !== '' && $previous !== $filename && $disk->exists($previous)) {
                $disk->delete($previous);
            }
        } else {
            $paths[] = $filename;
        }

        $profile->forceFill(['portfolio_images' => array_values($paths)])->save();

        $this->auditLogger->write(
            actorUserId: $actorUserId,
            action: 'provider.portfolio_replaced',
            targetType: $profile,
            targetId: $profile->id,
            reason: 'portfolio',
            metadata: ['path' => $filename, 'index' => $index],
        );

        return [
            'portfolio_images' => array_values($paths),
            'portfolio_image_urls' => $this->portfolioUrls($profile->fresh()),
        ];
    }

    /**
     * @return array{portfolio_images: list<string>, portfolio_image_urls: list<string>}
     */
    public function deletePortfolio(ProviderProfile $profile, int $index, int $actorUserId): array
    {
        $paths = $this->portfolioPaths($profile);
        if ($index < 0 || $index >= count($paths)) {
            throw new ApiException('invalid_portfolio_index', 'Portfolio image index is invalid.', 422);
        }

        $removed = $paths[$index];
        unset($paths[$index]);
        $paths = array_values($paths);

        $disk = Storage::disk('public');
        if (is_string($removed) && $removed !== '' && $disk->exists($removed)) {
            $disk->delete($removed);
        }

        $profile->forceFill([
            'portfolio_images' => $paths === [] ? null : $paths,
        ])->save();

        $this->auditLogger->write(
            actorUserId: $actorUserId,
            action: 'provider.portfolio_deleted',
            targetType: $profile,
            targetId: $profile->id,
            reason: 'portfolio',
            metadata: ['path' => $removed, 'index' => $index],
        );

        return [
            'portfolio_images' => $paths,
            'portfolio_image_urls' => $this->portfolioUrls($profile->fresh()),
        ];
    }

    /**
     * @return list<string>
     */
    private function portfolioPaths(ProviderProfile $profile): array
    {
        $raw = $profile->portfolio_images;
        if (! is_array($raw)) {
            return [];
        }

        $paths = [];
        foreach ($raw as $path) {
            if (is_string($path) && $path !== '') {
                $paths[] = $path;
            }
        }

        return array_values($paths);
    }

    private function columnForType(string $type): string
    {
        return match ($type) {
            self::TYPE_PROFILE => 'profile_photo_path',
            self::TYPE_BUSINESS => 'business_photo_path',
            default => throw new ApiException('invalid_photo_type', 'Photo type must be profile or business.', 422),
        };
    }

    private function processImage(UploadedFile $photo, string $extension): string
    {
        $manager = new ImageManager(new Driver);
        $image = $manager->read($photo->getRealPath());

        // Re-encode after scale-down — strips EXIF/metadata.
        $image->scaleDown(width: self::MAX_EDGE, height: self::MAX_EDGE);

        if ($extension === 'png') {
            return (string) $image->toPng();
        }

        return (string) $image->toJpeg(quality: 85);
    }

    /**
     * Reject renamed/non-image payloads even if the client spoofs MIME/extension.
     */
    private function assertMagicMime(UploadedFile $photo): string
    {
        $path = $photo->getRealPath();
        if (! is_string($path) || $path === '' || ! is_file($path)) {
            throw new ApiException('invalid_photo', 'Could not read the uploaded file.', 422);
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo === false) {
            throw new ApiException('upload_failed', 'Could not inspect the uploaded file.', 500);
        }

        $mime = finfo_file($finfo, $path);
        finfo_close($finfo);

        if (! is_string($mime) || ! in_array($mime, ['image/jpeg', 'image/png'], true)) {
            throw new ApiException(
                'invalid_photo',
                'Only JPEG and PNG images are allowed.',
                422,
            );
        }

        return $mime;
    }
}
