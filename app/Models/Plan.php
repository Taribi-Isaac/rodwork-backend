<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    public const TYPE_PREMIUM = 'premium';

    public const TYPE_PROMOTION = 'promotion';

    protected $fillable = [
        'name',
        'type',
        'price',
        'duration_days',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'duration_days' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function amountNgn(): float
    {
        return round($this->price / 100, 2);
    }

    /**
     * @param  Builder<Plan>  $query
     * @return Builder<Plan>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @return array{
     *   id: int,
     *   name: string,
     *   type: string,
     *   price: int,
     *   price_ngn: float,
     *   duration_days: int,
     *   is_active: bool
     * }
     */
    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type,
            'price' => $this->price,
            'price_ngn' => $this->amountNgn(),
            'duration_days' => $this->duration_days,
            'is_active' => (bool) $this->is_active,
        ];
    }
}
