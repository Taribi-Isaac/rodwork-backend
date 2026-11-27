<?php

namespace App\Http\Controllers\Provider;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\ProviderProfile;
use App\Services\ProviderPhotoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PhotoUploadController extends Controller
{
    public function __construct(
        private readonly ProviderPhotoService $photos,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'string', Rule::in([
                ProviderPhotoService::TYPE_PROFILE,
                ProviderPhotoService::TYPE_BUSINESS,
            ])],
            'photo' => [
                'required',
                'file',
                'max:2048', // KB → 2 MB
                'mimes:jpeg,jpg,png',
                'mimetypes:image/jpeg,image/png',
            ],
        ]);

        $profile = $this->ownProvider($request->user()->id);
        $result = $this->photos->upload(
            $profile,
            $request->file('photo'),
            (string) $validated['type'],
            (int) $request->user()->id,
        );

        return response()->json([
            'photo_url' => $result['photo_url'],
            'type' => $result['type'],
        ]);
    }

    public function destroy(Request $request, string $type): JsonResponse
    {
        if (! in_array($type, [
            ProviderPhotoService::TYPE_PROFILE,
            ProviderPhotoService::TYPE_BUSINESS,
        ], true)) {
            throw new ApiException('invalid_photo_type', 'Photo type must be profile or business.', 422);
        }

        $profile = $this->ownProvider($request->user()->id);
        $this->photos->delete($profile, $type, (int) $request->user()->id);

        return response()->json(['success' => true, 'type' => $type]);
    }

    private function ownProvider(int $userId): ProviderProfile
    {
        $profile = ProviderProfile::query()->where('user_id', $userId)->first();
        if ($profile === null) {
            throw new ApiException(
                'provider_required',
                'A provider profile is required before uploading photos.',
                400,
            );
        }

        return $profile;
    }
}
