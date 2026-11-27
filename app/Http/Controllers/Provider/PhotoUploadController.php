<?php

namespace App\Http\Controllers\Provider;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Provider\DeletePhotoRequest;
use App\Http\Requests\Provider\UploadPhotoRequest;
use App\Models\ProviderProfile;
use App\Services\ProviderPhotoService;
use Illuminate\Http\JsonResponse;

class PhotoUploadController extends Controller
{
    public function __construct(
        private readonly ProviderPhotoService $photos,
    ) {}

    public function store(UploadPhotoRequest $request): JsonResponse
    {
        $profile = $this->ownProvider($request->user()->id);
        $result = $this->photos->upload(
            $profile,
            $request->file('photo'),
            (string) $request->validated('type'),
            (int) $request->user()->id,
        );

        return response()->json([
            'photo_url' => $result['photo_url'],
            'type' => $result['type'],
        ]);
    }

    public function destroy(DeletePhotoRequest $request, string $type): JsonResponse
    {
        $profile = $this->ownProvider($request->user()->id);
        $this->photos->delete($profile, (string) $request->validated('type'), (int) $request->user()->id);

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
