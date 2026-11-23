<?php

namespace App\Services;

use App\Models\AuditEvent;
use Illuminate\Database\Eloquent\Model;

class AuditLogger
{
    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public function write(
        ?int $actorUserId,
        string $action,
        Model|string $targetType,
        int $targetId,
        ?string $reason = null,
        ?array $metadata = null,
    ): AuditEvent {
        $type = $targetType instanceof Model
            ? $targetType->getMorphClass()
            : $targetType;

        return AuditEvent::query()->create([
            'actor_user_id' => $actorUserId,
            'action' => $action,
            'target_type' => $type,
            'target_id' => $targetId,
            'reason' => $reason,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }
}
