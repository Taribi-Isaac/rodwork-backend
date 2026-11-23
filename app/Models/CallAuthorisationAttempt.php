<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CallAuthorisationAttempt extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'customer_user_id',
        'provider_id',
        'contact_reference_id',
        'requested_at',
        'server_decision',
        'reason_code',
        'unavailable_reason_snapshot',
        'policy_version',
        'client_idempotency_key',
        'authorisation_token_hash',
        'authorisation_expires_at',
        'consumed_at',
        'response_snapshot',
        'handoff_token_hash',
        'handoff_token_expires_at',
        'phone_revealed_at',
        'dialler_handoff_state',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'authorisation_expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'handoff_token_expires_at' => 'datetime',
            'phone_revealed_at' => 'datetime',
            'created_at' => 'datetime',
            'response_snapshot' => 'array',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_user_id');
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(ProviderProfile::class, 'provider_id');
    }

    public function contactReference(): BelongsTo
    {
        return $this->belongsTo(ContactReference::class, 'contact_reference_id');
    }

    public function isFreshAuthorisation(): bool
    {
        return $this->server_decision === 'allow'
            && $this->authorisation_expires_at !== null
            && $this->authorisation_expires_at->isFuture()
            && $this->consumed_at === null;
    }
}
