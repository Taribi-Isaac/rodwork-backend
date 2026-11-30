<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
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

    /**
     * Active coverage for a requested service.
     * null $categoryId = "any service" (all active rows).
     * non-null = matching category OR admin null/"all services" rows.
     *
     * @param  Builder<ProviderCoverageArea>  $query
     * @return Builder<ProviderCoverageArea>
     */
    public function scopeActiveForService(Builder $query, ?int $categoryId): Builder
    {
        $query->where('is_active', true);

        if ($categoryId === null) {
            return $query;
        }

        return $query->where(function (Builder $inner) use ($categoryId) {
            $inner->where('service_category_id', $categoryId)
                ->orWhereNull('service_category_id');
        });
    }
}
