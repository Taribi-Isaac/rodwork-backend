<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Review extends Model
{
    protected $fillable = [
        'provider_id',
        'customer_user_id',
        'contact_reference_id',
        'rating',
        'text',
        // provider_response is owner-written via respondAsProvider (forceFill).
    ];

    protected function casts(): array
    {
        return [
            'rating' => 'integer',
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

    public function contactReference(): BelongsTo
    {
        return $this->belongsTo(ContactReference::class, 'contact_reference_id');
    }
}
