<?php

namespace App\Http\Controllers\Provider;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Provider\UploadPortfolioRequest;
use App\Models\ProviderProfile;
use App\Services\ProviderPhotoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PortfolioController extends Controller
{
    public function __construct(
        private readonly ProviderPhotoService $photos,
    ) {}

    public function store(UploadPortfolioRequest $request): JsonResponse
    {
        $profile = $this->ownProvider((int) $request->user()->id);
        $this->authorize('update', $profile);

        $index = $request->validated('index');
        if ($index !== null) {
            $result = $this->photos->replacePortfolio(
                $profile,
                (int) $index,
                $request->file('image'),
                (int) $request->user()->id,
            );
        } else {
            $result = $this->photos->uploadPortfolio(
                $profile,
                $request->file('image'),
                (int) $request->user()->id,
            );
        }

        return response()->json([
            'portfolio_images' => $result['portfolio_images'],
            'portfolio_image_urls' => $result['portfolio_image_urls'],
        ]);
    }

    public function destroy(Request $request, int $index): JsonResponse
    {
        $profile = $this->ownProvider((int) $request->user()->id);
        $this->authorize('update', $profile);

        $result = $this->photos->deletePortfolio(
            $profile,
            $index,
            (int) $request->user()->id,
        );

        return response()->json([
            'portfolio_images' => $result['portfolio_images'],
            'portfolio_image_urls' => $result['portfolio_image_urls'],
        ]);
    }

    private function ownProvider(int $userId): ProviderProfile
    {
        $profile = ProviderProfile::query()->where('user_id', $userId)->first();
        if ($profile === null) {
            throw new ApiException(
                'provider_required',
                'A provider profile is required before uploading portfolio photos.',
                400,
            );
        }

        return $profile;
    }
}
