<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OtpChallenge extends Model
{
    public const PURPOSE_PHONE_AUTH = 'phone_auth';

    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'phone',
        'code_hash',
        'purpose',
        'expires_at',
        'consumed_at',
        'attempts',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'created_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isConsumed(): bool
    {
        return $this->consumed_at !== null;
    }

    public function hasExhaustedAttempts(int $max = 5): bool
    {
        return $this->attempts >= $max;
    }
}
