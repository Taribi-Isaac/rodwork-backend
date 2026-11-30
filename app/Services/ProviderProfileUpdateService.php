<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\ProviderProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ProviderProfileUpdateService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly RecoveryEmailService $recoveryEmailService,
        private readonly ProviderPhotoService $photos,
        private readonly ProviderServiceSyncService $services,
    ) {}

    /**
     * @param  array{
     *   display_name: string,
     *   business_name?: string|null,
     *   recovery_email?: string|null,
     *   bio?: string|null,
     *   service_category_ids?: list<int>|null
     * }  $input
     * @return array{profile: array<string, mixed>, requires_email_verification: bool}
     */
    public function update(ProviderProfile $profile, User $actor, array $input): array
    {
        if ((int) $profile->user_id !== (int) $actor->id) {
            throw new ApiException(
                'forbidden',
                'You can only edit your own provider profile.',
                403,
            );
        }

        return DB::transaction(function () use ($profile, $actor, $input) {
            $changed = [];
            $requiresEmailVerification = false;

            $displayName = trim((string) $input['display_name']);
            if ($displayName !== (string) $profile->display_name) {
                $changed['display_name'] = [
                    'from' => $profile->display_name,
                    'to' => $displayName,
                ];
                $profile->display_name = $displayName;
            }

            $bio = array_key_exists('bio', $input)
                ? ($input['bio'] === null || $input['bio'] === '' ? null : trim((string) $input['bio']))
                : $profile->bio;
            if (array_key_exists('bio', $input) && $bio !== $profile->bio) {
                $changed['bio'] = ['from' => $profile->bio, 'to' => $bio];
                $profile->bio = $bio;
            }

            if ($profile->profile_type === 'business') {
                if (array_key_exists('business_name', $input)) {
                    $businessName = $input['business_name'] === null || $input['business_name'] === ''
                        ? null
                        : trim((string) $input['business_name']);
                    if ($businessName !== $profile->business_name) {
                        $changed['business_name'] = [
                            'from' => $profile->business_name,
                            'to' => $businessName,
                        ];
                        $profile->business_name = $businessName;
                    }
                }
            } elseif (array_key_exists('business_name', $input)
                && $input['business_name'] !== null
                && trim((string) $input['business_name']) !== ''
            ) {
                throw new ApiException(
                    'business_name_not_allowed',
                    'Business name is only available for business profiles.',
                    422,
                );
            }

            $profile->save();

            if (array_key_exists('service_category_ids', $input)) {
                $raw = $input['service_category_ids'];
                if (! is_array($raw)) {
                    throw new ApiException(
                        'services_required',
                        'Select at least one service you offer.',
                        422,
                    );
                }
                $from = $this->services->currentIds($profile);
                $to = $this->services->sync($profile, $raw, (int) $actor->id);
                if ($from !== $to) {
                    $changed['service_category_ids'] = [
                        'from' => $from,
                        'to' => $to,
                    ];
                }
            }

            if (array_key_exists('recovery_email', $input)) {
                $email = $input['recovery_email'] === null || $input['recovery_email'] === ''
                    ? null
                    : strtolower(trim((string) $input['recovery_email']));
                $current = $actor->recovery_email
                    ? strtolower((string) $actor->recovery_email)
                    : null;

                if ($email !== $current) {
                    $changed['recovery_email'] = [
                        'from' => $actor->recovery_email,
                        'to' => $email,
                    ];

                    if ($email === null) {
                        $actor->forceFill([
                            'recovery_email' => null,
                            'recovery_email_verified_at' => null,
                        ])->save();
                    } else {
                        $actor->forceFill([
                            'recovery_email_verified_at' => null,
                        ])->save();
                        $this->recoveryEmailService->request($actor->fresh(), $email);
                        $requiresEmailVerification = true;
                    }
                }
            }

            if ($changed !== []) {
                $this->auditLogger->write(
                    actorUserId: $actor->id,
                    action: 'provider.profile_updated',
                    targetType: $profile,
                    targetId: $profile->id,
                    reason: 'profile_edit',
                    metadata: ['changed' => $changed],
                );
            }

            return [
                'profile' => $this->serialize($profile->fresh(), $actor->fresh()),
                'requires_email_verification' => $requiresEmailVerification,
            ];
        });
    }

    /**
     * Owner-facing profile payload (includes phone + recovery email).
     *
     * @return array<string, mixed>
     */
    public function serialize(ProviderProfile $profile, User $owner): array
    {
        return [
            'id' => $profile->id,
            'display_name' => $profile->display_name,
            'business_name' => $profile->business_name,
            'bio' => $profile->bio,
            'profile_type' => $profile->profile_type,
            'is_mobile' => (bool) $profile->is_mobile,
            'phone' => $owner->phone,
            'recovery_email' => $owner->recovery_email,
            'recovery_email_verified_at' => optional($owner->recovery_email_verified_at)?->toIso8601String(),
            'profile_photo_url' => $this->photos->publicUrl($profile->profile_photo_path),
            'business_photo_url' => $this->photos->publicUrl($profile->business_photo_path),
            'portfolio_images' => array_values(
                array_filter(
                    is_array($profile->portfolio_images) ? $profile->portfolio_images : [],
                    fn ($p) => is_string($p) && $p !== '',
                ),
            ),
            'portfolio_image_urls' => $this->photos->portfolioUrls($profile),
            'service_category_ids' => $this->services->currentIds($profile),
        ];
    }
}
