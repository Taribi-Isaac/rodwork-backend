<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProviderAvailability extends Model
{
    protected $table = 'provider_availability';

    public const REASONS = ['paused', 'offline', 'suspended', 'reviewing'];

    protected $fillable = [
        'provider_id',
        'is_available',
        'unavailable_reason',
        'updated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'is_available' => 'boolean',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(ProviderProfile::class, 'provider_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    public function plainLanguageLabel(): string
    {
        $labels = config('availability_labels', []);

        if ($this->is_available) {
            return $labels['available'] ?? 'Available';
        }

        $reason = $this->unavailable_reason ?? 'offline';

        return $labels[$reason] ?? ($labels['offline'] ?? 'Unavailable');
    }
}
