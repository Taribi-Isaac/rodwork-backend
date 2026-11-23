<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Insert-only eligibility log. Flags must never be collapsed (R31-D01).
 */
class EligibilityState extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'provider_id',
        'public_eligible',
        'discoverable',
        'live_nearby',
        'contact_eligible',
        'call_authorized',
        'reason_code',
        'policy_version',
        'evaluated_at',
    ];

    protected function casts(): array
    {
        return [
            'public_eligible' => 'boolean',
            'discoverable' => 'boolean',
            'live_nearby' => 'boolean',
            'contact_eligible' => 'boolean',
            'call_authorized' => 'boolean',
            'evaluated_at' => 'datetime',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(ProviderProfile::class, 'provider_id');
    }
}
