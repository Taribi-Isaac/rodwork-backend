<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProviderProfile;
use App\Models\Report;
use App\Models\Review;
use App\Models\User;
use Illuminate\Http\JsonResponse;

class AdminDashboardController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $providerUserIds = ProviderProfile::query()->pluck('user_id');

        $totalProviders = $providerUserIds->count();
        $activeProviders = ProviderProfile::query()
            ->where('onboarding_state', ProviderProfile::STATE_DISCOVERABLE)
            ->where('is_discoverable', true)
            ->count();

        $totalCustomers = User::query()
            ->whereNotIn('id', $providerUserIds->all() ?: [0])
            ->whereNotIn('id', function ($query) {
                $query->select('user_id')->from('user_role');
            })
            ->count();

        $pendingReports = Report::query()->where('status', 'pending')->count();
        $totalReviews = Review::query()->count();
        $pendingClosures = User::query()->where('account_status', 'pending_closure')->count();

        return response()->json([
            'total_customers' => $totalCustomers,
            'total_providers' => $totalProviders,
            'active_providers' => $activeProviders,
            'pending_reports' => $pendingReports,
            'total_reviews' => $totalReviews,
            'pending_closures' => $pendingClosures,
        ]);
    }
}
