<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContactReference extends Model
{
    protected $fillable = [
        'provider_id',
        'customer_user_id',
        'initiated_at',
        'provider_facing_visible_until',
        'ordinary_reference_expires_at',
        'revoked_at',
        'pruned_at',
    ];

    protected function casts(): array
    {
        return [
            'initiated_at' => 'datetime',
            'provider_facing_visible_until' => 'datetime',
            'ordinary_reference_expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'pruned_at' => 'datetime',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(ProviderProfile::class, 'provider_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_user_id');
    }

    public function isExpired(): bool
    {
        return $this->ordinary_reference_expires_at->isPast();
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isUsable(): bool
    {
        return ! $this->isExpired() && ! $this->isRevoked();
    }
}
