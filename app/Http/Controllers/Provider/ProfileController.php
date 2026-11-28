<?php

namespace App\Http\Controllers\Provider;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Provider\UpdateProfileRequest;
use App\Models\ProviderProfile;
use App\Services\ProviderProfileUpdateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProfileController extends Controller
{
    public function __construct(
        private readonly ProviderProfileUpdateService $profiles,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $profile = $this->ownProvider((int) $request->user()->id);

        return response()->json([
            'profile' => $this->profiles->serialize($profile, $request->user()),
        ]);
    }

    public function update(UpdateProfileRequest $request): JsonResponse
    {
        $profile = $this->ownProvider((int) $request->user()->id);
        $this->authorize('update', $profile);

        $result = $this->profiles->update(
            $profile,
            $request->user(),
            $request->validated(),
        );

        $payload = ['profile' => $result['profile']];
        if ($result['requires_email_verification']) {
            $payload['requires_email_verification'] = true;
        }

        return response()->json($payload);
    }

    private function ownProvider(int $userId): ProviderProfile
    {
        $profile = ProviderProfile::query()->where('user_id', $userId)->first();
        if ($profile === null) {
            throw new ApiException(
                'provider_required',
                'A provider profile is required.',
                400,
            );
        }

        return $profile;
    }
}
