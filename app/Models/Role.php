<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Role extends Model
{
    protected $fillable = [
        'name',
        'description',
        'is_super_administrator',
    ];

    protected function casts(): array
    {
        return [
            'is_super_administrator' => 'boolean',
        ];
    }

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(
            Permission::class,
            'role_permission',
            'role_id',
            'permission_id',
        )->withTimestamps();
    }

    public function isSystemProtected(): bool
    {
        return (bool) $this->is_super_administrator;
    }
}
