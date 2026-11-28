<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\ProviderProfile;
use App\Models\User;
use App\Services\AccountClosureService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminClosureController extends Controller
{
    public function __construct(
        private readonly AccountClosureService $closure,
    ) {}

    public function index(): JsonResponse
    {
        $rows = User::query()
            ->where('account_status', 'pending_closure')
            ->with(['providerProfile:id,user_id,display_name,onboarding_state'])
            ->orderBy('closure_requested_at')
            ->limit(100)
            ->get()
            ->map(fn (User $user) => $this->serialize($user));

        $reasonBreakdown = User::query()
            ->where('account_status', 'pending_closure')
            ->whereNotNull('closure_reason')
            ->select('closure_reason', DB::raw('count(*) as total'))
            ->groupBy('closure_reason')
            ->pluck('total', 'closure_reason');

        $closedTotal = User::query()->where('account_status', 'closed')->count();

        return response()->json([
            'pending' => $rows,
            'analytics' => [
                'pending_total' => $rows->count(),
                'closed_total' => $closedTotal,
                'reason_breakdown' => $reasonBreakdown,
            ],
        ]);
    }

    public function cancel(Request $request, User $user): JsonResponse
    {
        $this->closure->cancelClosure($user, $request->user()?->id);

        return response()->json([
            'success' => true,
            'user' => $this->serialize($user->fresh(['providerProfile'])),
        ]);
    }

    public function forceClose(Request $request, User $user): JsonResponse
    {
        if ($user->account_status === 'closed') {
            throw new ApiException('account_closed', 'Account is already closed.', 422);
        }

        $this->closure->hardClose(
            $user,
            'admin_force_close',
            $request->user()?->id,
        );

        return response()->json(['success' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(User $user): array
    {
        $requested = $user->closure_requested_at;
        $expires = $requested?->copy()->addDays(AccountClosureService::GRACE_DAYS);
        $daysRemaining = $expires === null
            ? null
            : max(0, (int) now()->diffInDays($expires, false));

        $isProvider = $user->providerProfile !== null;

        return [
            'id' => $user->id,
            'name' => $user->name
                ?? $user->providerProfile?->display_name
                ?? null,
            'phone_masked' => $this->maskPhone($user->phone),
            'role' => $isProvider ? 'provider' : 'customer',
            'reason' => $user->closure_reason,
            'closure_requested_at' => optional($requested)?->toIso8601String(),
            'expires_at' => optional($expires)?->toIso8601String(),
            'days_remaining' => $daysRemaining,
            'account_status' => $user->account_status,
        ];
    }

    private function maskPhone(?string $phone): ?string
    {
        if ($phone === null || strlen($phone) < 4) {
            return $phone;
        }

        return str_repeat('*', max(0, strlen($phone) - 4)).substr($phone, -4);
    }
}
