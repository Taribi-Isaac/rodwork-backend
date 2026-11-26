<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Models\LocationShare;
use App\Models\ProviderProfile;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class LocationShareController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function share(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'provider_id' => ['required', 'integer', 'exists:provider_profiles,id'],
            'duration_minutes' => ['required', 'integer', 'in:'.implode(',', LocationShare::ALLOWED_DURATIONS)],
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
        ]);

        /** @var \App\Models\User $user */
        $user = $request->user();

        $provider = ProviderProfile::query()->findOrFail((int) $validated['provider_id']);

        $share = LocationShare::query()->create([
            'customer_user_id' => $user->id,
            'provider_id' => $provider->id,
            'token' => (string) Str::uuid(),
            'lat' => $validated['lat'],
            'lng' => $validated['lng'],
            'expires_at' => now()->addMinutes((int) $validated['duration_minutes']),
            'revoked_at' => null,
        ]);

        $this->auditLogger->write(
            actorUserId: $user->id,
            action: 'location_share.created',
            targetType: $share,
            targetId: $share->id,
            reason: 'customer_share',
            metadata: [
                'provider_id' => $provider->id,
                'duration_minutes' => (int) $validated['duration_minutes'],
                'expires_at' => optional($share->expires_at)?->toIso8601String(),
            ],
        );

        return response()->json([
            'share_token' => $share->token,
            'expires_at' => optional($share->expires_at)?->toIso8601String(),
        ], 201);
    }

    public function track(string $token): JsonResponse
    {
        $share = LocationShare::query()
            ->with('customer:id,name,phone')
            ->where('token', $token)
            ->first();

        if ($share === null || ! $share->isActive()) {
            throw new ApiException(
                'location_share_gone',
                'This location share has expired or been revoked.',
                410,
            );
        }

        return response()->json([
            'lat' => (float) $share->lat,
            'lng' => (float) $share->lng,
            'expires_at' => optional($share->expires_at)?->toIso8601String(),
            'customer_first_name' => $this->customerFirstName($share),
        ]);
    }

    public function revoke(Request $request, string $token): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();

        $share = LocationShare::query()->where('token', $token)->first();
        if ($share === null) {
            throw new ApiException('location_share_not_found', 'Location share not found.', 404);
        }

        if ((int) $share->customer_user_id !== (int) $user->id) {
            throw new ApiException('forbidden', 'You cannot revoke this location share.', 403);
        }

        if ($share->revoked_at === null) {
            $share->forceFill(['revoked_at' => now()])->save();

            $this->auditLogger->write(
                actorUserId: $user->id,
                action: 'location_share.revoked',
                targetType: $share,
                targetId: $share->id,
                reason: 'customer_revoke',
                metadata: [
                    'provider_id' => $share->provider_id,
                    'token' => $share->token,
                ],
            );
        }

        return response()->json(['status' => 'ok'], 200);
    }

    public function activeForProvider(Request $request): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();
        $profile = $user->providerProfile;

        if ($profile === null) {
            throw new ApiException(
                'provider_required',
                'A provider profile is required to view active location shares.',
                400,
            );
        }

        $shares = LocationShare::query()
            ->active()
            ->with('customer:id,name,phone')
            ->where('provider_id', $profile->id)
            ->orderBy('expires_at')
            ->get()
            ->map(fn (LocationShare $share) => [
                'token' => $share->token,
                'lat' => (float) $share->lat,
                'lng' => (float) $share->lng,
                'expires_at' => optional($share->expires_at)?->toIso8601String(),
                'customer_first_name' => $this->customerFirstName($share),
                'minutes_remaining' => max(0, (int) now()->diffInMinutes($share->expires_at, false)),
            ])
            ->values()
            ->all();

        return response()->json(['data' => $shares]);
    }

    private function customerFirstName(LocationShare $share): string
    {
        $name = trim((string) ($share->customer?->name ?? ''));
        if ($name !== '') {
            $parts = preg_split('/\s+/', $name) ?: [];
            $first = $parts[0] ?? '';
            if ($first !== '') {
                return $first;
            }
        }

        return 'Customer';
    }
}
