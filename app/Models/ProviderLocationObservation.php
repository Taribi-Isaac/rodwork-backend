<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only GPS observation log. Never update/delete via product paths.
 */
class ProviderLocationObservation extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'provider_id',
        'lat',
        'lng',
        'accuracy_meters',
        'captured_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'lat' => 'decimal:7',
            'lng' => 'decimal:7',
            'accuracy_meters' => 'integer',
            'captured_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(ProviderProfile::class, 'provider_id');
    }
}
