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
