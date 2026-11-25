<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\ProviderProfile;
use App\Models\Report;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ReportService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly ProviderOnboardingStateMachine $stateMachine,
        private readonly PermissionService $permissions,
    ) {}

    /**
     * @param  array{provider_id: int, reason_category: string, description?: ?string}  $data
     */
    public function create(User $reporter, array $data): Report
    {
        $providerId = (int) $data['provider_id'];
        $reason = (string) $data['reason_category'];
        $description = array_key_exists('description', $data) ? $data['description'] : null;
        if (is_string($description)) {
            $description = trim($description);
            $description = $description === '' ? null : $description;
        }

        if (! in_array($reason, Report::REASONS, true)) {
            throw new ApiException('invalid_reason', 'Choose a valid report reason.', 422);
        }

        $provider = ProviderProfile::query()->whereKey($providerId)->first();
        if ($provider === null) {
            throw new ApiException('provider_not_found', 'Provider not found.', 422);
        }

        if ((int) $provider->user_id === (int) $reporter->id) {
            throw new ApiException('invalid_report', 'You cannot report your own profile.', 422);
        }

        return DB::transaction(function () use ($reporter, $providerId, $reason, $description) {
            $report = Report::query()->forceCreate([
                'reporter_user_id' => $reporter->id,
                'reported_provider_id' => $providerId,
                'reason_category' => $reason,
                'description' => $description,
                'status' => 'pending',
            ]);

            $this->auditLogger->write(
                actorUserId: $reporter->id,
                action: 'report_created',
                targetType: $report,
                targetId: $report->id,
                reason: $reason,
                metadata: [
                    'provider_id' => $providerId,
                ],
            );

            return $report;
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listPending(User $actor): array
    {
        $this->assertModeration($actor);

        return Report::query()
            ->with([
                'reporter:id,phone,email',
                'provider:id,display_name,user_id',
            ])
            ->where('status', 'pending')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (Report $report) => $this->adminPayload($report))
            ->values()
            ->all();
    }

    /**
     * @param  array{action: string, reason?: ?string}  $data
     */
    public function resolve(User $actor, Report $report, array $data): Report
    {
        $this->assertModeration($actor);

        $action = (string) $data['action'];
        $reason = isset($data['reason']) && is_string($data['reason'])
            ? trim($data['reason'])
            : null;
        $reason = $reason === '' ? null : $reason;

        if (! in_array($action, ['suspend', 'dismiss'], true)) {
            throw new ApiException('invalid_action', 'Action must be suspend or dismiss.', 422);
        }

        if ($report->status !== 'pending') {
            throw new ApiException('already_resolved', 'This report was already handled.', 422);
        }

        return DB::transaction(function () use ($actor, $report, $action, $reason) {
            if ($action === 'suspend') {
                if (! $this->permissions->userHas($actor, 'provider.suspend')) {
                    throw new ApiException(
                        'forbidden',
                        'You do not have permission to suspend providers.',
                        403,
                    );
                }

                $provider = ProviderProfile::query()
                    ->whereKey($report->reported_provider_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                Gate::forUser($actor)->authorize('suspend', $provider);
                $this->stateMachine->suspend($provider, $actor, $reason ?? 'report_resolve');

                $user = $provider->user()->lockForUpdate()->first();
                if ($user !== null && $user->account_status !== 'suspended') {
                    $user->forceFill(['account_status' => 'suspended'])->save();
                }

                $report->forceFill([
                    'status' => 'resolved',
                    'resolved_by_user_id' => $actor->id,
                ])->save();

                $this->auditLogger->write(
                    actorUserId: $actor->id,
                    action: 'report_resolved',
                    targetType: $report,
                    targetId: $report->id,
                    reason: $reason ?? 'suspend',
                    metadata: [
                        'action' => 'suspend',
                        'provider_id' => $report->reported_provider_id,
                    ],
                );
            } else {
                $report->forceFill([
                    'status' => 'dismissed',
                    'resolved_by_user_id' => $actor->id,
                ])->save();

                $this->auditLogger->write(
                    actorUserId: $actor->id,
                    action: 'report_dismissed',
                    targetType: $report,
                    targetId: $report->id,
                    reason: $reason ?? 'dismiss',
                    metadata: [
                        'action' => 'dismiss',
                        'provider_id' => $report->reported_provider_id,
                    ],
                );
            }

            return $report->refresh()->load(['reporter:id,phone,email', 'provider:id,display_name,user_id']);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function adminPayload(Report $report): array
    {
        return [
            'id' => $report->id,
            'reason_category' => $report->reason_category,
            'description' => $report->description,
            'status' => $report->status,
            'created_at' => optional($report->created_at)?->toIso8601String(),
            'reporter' => [
                'id' => $report->reporter?->id,
                'email' => $report->reporter?->email,
                'phone' => $report->reporter?->phone,
            ],
            'provider' => [
                'id' => $report->provider?->id,
                'display_name' => $report->provider?->display_name,
            ],
        ];
    }

    private function assertModeration(User $actor): void
    {
        if (! $this->permissions->userHas($actor, 'moderation.review')) {
            throw new ApiException(
                'forbidden',
                'You are not authorised to review reports.',
                403,
            );
        }
    }
}
