<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ProviderProfile extends Model
{
    use HasFactory;

    public const STATE_REGISTERED = 'registered';

    public const STATE_PHONE_VERIFIED = 'phone_verified';

    public const STATE_DETAILS_SUBMITTED = 'details_submitted';

    public const STATE_RECOVERY_EMAIL_VERIFIED = 'recovery_email_verified';

    public const STATE_DISCOVERABLE = 'discoverable';

    public const STATE_SUSPENDED = 'suspended';

    public const STATE_CLOSED = 'closed';

    protected $fillable = [
        'user_id',
        'profile_type',
        'is_mobile',
        'display_name',
        // Photo paths are set via ProviderPhotoService (forceFill).
        // is_discoverable + onboarding_state are privilege-sensitive —
        // mutate only via ProviderOnboardingStateMachine (forceFill).
    ];

    protected function casts(): array
    {
        return [
            'is_discoverable' => 'boolean',
            'is_mobile' => 'boolean',
            'is_premium' => 'boolean',
            'premium_expires_at' => 'datetime',
            'recovery_email_required_by' => 'datetime',
            'last_availability_reminder_at' => 'datetime',
            'portfolio_images' => 'array',
        ];
    }

    public function isPremiumActive(): bool
    {
        if (! (bool) $this->is_premium) {
            return false;
        }

        if ($this->premium_expires_at === null) {
            return true;
        }

        return $this->premium_expires_at->isFuture();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function coverageAreas(): HasMany
    {
        return $this->hasMany(ProviderCoverageArea::class, 'provider_id');
    }

    public function availability(): HasOne
    {
        return $this->hasOne(ProviderAvailability::class, 'provider_id');
    }

    public function locationObservations(): HasMany
    {
        return $this->hasMany(ProviderLocationObservation::class, 'provider_id');
    }

    public function eligibilityStates(): HasMany
    {
        return $this->hasMany(EligibilityState::class, 'provider_id');
    }
}
