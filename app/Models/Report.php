<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Report extends Model
{
    public const REASONS = ['no_show', 'unprofessional', 'fraud', 'safety', 'other'];

    public const STATUSES = ['pending', 'resolved', 'dismissed'];

    protected $fillable = [
        'reporter_user_id',
        'reported_provider_id',
        'reason_category',
        'description',
        // status + resolved_by_user_id are moderation-controlled (forceFill only).
    ];

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_user_id');
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(ProviderProfile::class, 'reported_provider_id');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by_user_id');
    }
}
