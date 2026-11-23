<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProviderCoverageArea extends Model
{
    protected $fillable = [
        'provider_id',
        'service_category_id',
        'area_type',
        'centroid_lat',
        'centroid_lng',
        'radius_meters',
        'polygon_json',
        'named_area',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'centroid_lat' => 'decimal:7',
            'centroid_lng' => 'decimal:7',
            'radius_meters' => 'integer',
            'polygon_json' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(ProviderProfile::class, 'provider_id');
    }

    public function serviceCategory(): BelongsTo
    {
        return $this->belongsTo(ServiceCategory::class, 'service_category_id');
    }
}
