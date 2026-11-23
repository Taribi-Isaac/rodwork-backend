<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ServiceCategory extends Model
{
    protected $fillable = [
        'parent_id',
        'slug',
        'name',
        'description',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function synonyms(): HasMany
    {
        return $this->hasMany(ServiceSynonym::class);
    }

    public function coverageAreas(): HasMany
    {
        return $this->hasMany(ProviderCoverageArea::class, 'service_category_id');
    }

    public function isReferenced(): bool
    {
        return $this->coverageAreas()->exists() || $this->children()->exists();
    }
}
