<?php

use App\Http\Controllers\Admin\AdminAuthController;
use App\Http\Controllers\Admin\AdminClosureController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminPlanController;
use App\Http\Controllers\Admin\AdminProviderController;
use App\Http\Controllers\Admin\AdminReportController;
use App\Http\Controllers\Admin\AdminRoleController;
use App\Http\Controllers\Admin\AdminStaffController;
use App\Http\Controllers\Admin\TaxonomyController as AdminTaxonomyController;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\Auth\OtpController;
use App\Http\Controllers\FcmTokenController;
use App\Http\Controllers\UserRecoveryEmailController;
use App\Http\Controllers\CallController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\DiscoveryController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\LocationShareController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\Provider\AvailabilityController;
use App\Http\Controllers\Provider\BlockCustomerController;
use App\Http\Controllers\Provider\CoverageController;
use App\Http\Controllers\Provider\LocationController;
use App\Http\Controllers\Provider\OnboardingController;
use App\Http\Controllers\Provider\PhotoUploadController;
use App\Http\Controllers\Provider\PortfolioController;
use App\Http\Controllers\Provider\ProfileController;
use App\Http\Controllers\Provider\PromotionController;
use App\Http\Controllers\Provider\ProviderReviewController;
use App\Http\Controllers\ProviderPublicController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\TaxonomyController;
use App\Http\Controllers\VoiceSearchController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class)
    ->middleware('throttle:health');

Route::prefix('auth/otp')->group(function () {
    Route::post('/request', [OtpController::class, 'request'])
        ->middleware('throttle:otp-request');
    Route::post('/verify', [OtpController::class, 'verify'])
        ->middleware('throttle:otp-verify');
});

Route::get('/taxonomy/categories', [TaxonomyController::class, 'index'])
    ->middleware('throttle:taxonomy-public');

Route::get('/plans', [PlanController::class, 'index'])
    ->middleware('throttle:60,1');

Route::get('/discovery/providers', [DiscoveryController::class, 'providers'])
    ->middleware('throttle:discovery');

Route::post('/voice-search', VoiceSearchController::class)
    ->middleware('throttle:discovery');

Route::post('/admin/login', [AdminAuthController::class, 'login'])
    ->middleware('throttle:admin-login');

Route::get('/providers/{provider}', [ProviderPublicController::class, 'show'])
    ->middleware('throttle:discovery');

Route::get('/providers/{provider}/reviews', [ReviewController::class, 'indexForProvider'])
    ->middleware('throttle:discovery');

Route::post('/payments/webhook', [PaymentController::class, 'webhook'])
    ->middleware('throttle:60,1');

Route::get('/location/track/{token}', [LocationShareController::class, 'track'])
    ->middleware('throttle:60,1');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/payments/initialize', [PaymentController::class, 'initialize'])
        ->middleware('throttle:20,1');
    Route::post('/payments/verify', [PaymentController::class, 'verify'])
        ->middleware('throttle:30,1');

    Route::post('/location/share', [LocationShareController::class, 'share'])
        ->middleware('throttle:20,1');
    Route::post('/location/revoke/{token}', [LocationShareController::class, 'revoke'])
        ->middleware('throttle:30,1');
    Route::get('/provider/active-shares', [LocationShareController::class, 'activeForProvider'])
        ->middleware('throttle:60,1');
    Route::get('/provider/promotions', [PromotionController::class, 'index'])
        ->middleware('throttle:60,1');
    Route::post('/provider/upload-photo', [PhotoUploadController::class, 'store'])
        ->middleware('throttle:10,1');
    Route::delete('/provider/upload-photo/{type}', [PhotoUploadController::class, 'destroy'])
        ->middleware('throttle:10,1');
    Route::get('/provider/profile', [ProfileController::class, 'show'])
        ->middleware('throttle:60,1');
    Route::patch('/provider/profile', [ProfileController::class, 'update'])
        ->middleware('throttle:30,1');
    Route::post('/provider/portfolio', [PortfolioController::class, 'store'])
        ->middleware('throttle:10,1');
    Route::delete('/provider/portfolio/{index}', [PortfolioController::class, 'destroy'])
        ->whereNumber('index')
        ->middleware('throttle:10,1');

    Route::post('/account/close', [AccountController::class, 'close'])
        ->middleware('throttle:5,1');
    Route::post('/account/cancel-closure', [AccountController::class, 'cancelClosure'])
        ->middleware('throttle:10,1');
    Route::get('/contacts/recent', [ContactController::class, 'recent'])
        ->middleware('throttle:60,1');
    Route::post('/user/fcm-token', [FcmTokenController::class, 'store'])
        ->middleware('throttle:30,1');

    Route::get('/user/recovery-email', [UserRecoveryEmailController::class, 'show'])
        ->middleware('throttle:60,1');
    Route::post('/user/recovery-email/request', [UserRecoveryEmailController::class, 'request'])
        ->middleware('throttle:recovery-email');
    Route::post('/user/recovery-email/verify', [UserRecoveryEmailController::class, 'verify'])
        ->middleware('throttle:recovery-email');

    Route::prefix('provider/onboarding')->group(function () {
        Route::post('/start', [OnboardingController::class, 'start']);
        Route::get('/state', [OnboardingController::class, 'state']);
        Route::post('/step', [OnboardingController::class, 'step']);
        // Deprecated: prefer /api/user/recovery-email/* (ROD-PO-RECOVERY-AMD-002).
        Route::post('/recovery-email/request', [OnboardingController::class, 'requestRecoveryEmail'])
            ->middleware('throttle:recovery-email');
        Route::post('/recovery-email/verify', [OnboardingController::class, 'verifyRecoveryEmail'])
            ->middleware('throttle:recovery-email');
    });

    Route::prefix('provider/coverage')->group(function () {
        Route::get('/', [CoverageController::class, 'index']);
        Route::post('/', [CoverageController::class, 'store']);
        Route::patch('/{coverage}', [CoverageController::class, 'update']);
        Route::delete('/{coverage}', [CoverageController::class, 'destroy']);
    });

    Route::get('/provider/availability', [AvailabilityController::class, 'show']);
    Route::put('/provider/availability', [AvailabilityController::class, 'update']);

    Route::post('/provider/location', [LocationController::class, 'store'])
        ->middleware('throttle:provider-location');

    Route::post('/contacts/initiate', [ContactController::class, 'initiate']);

    Route::post('/reviews', [ReviewController::class, 'store']);

    Route::post('/reports', [ReportController::class, 'store'])
        ->middleware('throttle:reports');

    Route::post('/provider/block-customer', [BlockCustomerController::class, 'store']);

    Route::get('/provider/reviews', [ProviderReviewController::class, 'index']);
    Route::post('/provider/reviews/{review}/response', [ProviderReviewController::class, 'respond']);

    Route::post('/calls/authorize', [CallController::class, 'authorizeCall'])
        ->middleware('throttle:call-authorize');

    Route::post('/calls/{authToken}/handoff', [CallController::class, 'handoff'])
        ->middleware('throttle:call-handoff');

    Route::post('/calls/handoff-outcome', [CallController::class, 'handoffOutcome'])
        ->middleware('throttle:call-handoff');

    Route::middleware('can:admin-access')->group(function () {
        Route::get('/admin/me/permissions', [AdminAuthController::class, 'permissions']);
        Route::get('/admin/dashboard', AdminDashboardController::class);

        Route::middleware('can:taxonomy.manage')->prefix('admin/taxonomy')->group(function () {
            Route::get('/categories', [AdminTaxonomyController::class, 'index']);
            Route::post('/categories', [AdminTaxonomyController::class, 'store']);
            Route::patch('/categories/{category}', [AdminTaxonomyController::class, 'update']);
            Route::post('/categories/{category}/synonyms', [AdminTaxonomyController::class, 'storeSynonym']);
            Route::post('/synonyms', [AdminTaxonomyController::class, 'storeSynonymByBody']);
            Route::delete('/categories/{category}/synonyms/{synonym}', [AdminTaxonomyController::class, 'destroySynonym']);
        });

        Route::prefix('admin/providers')->group(function () {
            Route::get('/', [AdminProviderController::class, 'index']);
            Route::get('/{provider}', [AdminProviderController::class, 'show']);
            Route::post('/{provider}/suspend', [AdminProviderController::class, 'suspend'])
                ->middleware('can:suspend,provider');
            Route::post('/{provider}/reinstate', [AdminProviderController::class, 'reinstate'])
                ->middleware('can:reinstate,provider');
        });

        Route::prefix('admin/reports')->group(function () {
            Route::get('/', [AdminReportController::class, 'index']);
            Route::post('/{report}/resolve', [AdminReportController::class, 'resolve']);
        });

        Route::middleware('can:moderation.review')->prefix('admin/closures')->group(function () {
            Route::get('/', [AdminClosureController::class, 'index']);
            Route::post('/{user}/cancel', [AdminClosureController::class, 'cancel']);
            Route::post('/{user}/force-close', [AdminClosureController::class, 'forceClose']);
        });

        Route::middleware('can:staff.manage')->group(function () {
            Route::get('/admin/roles', [AdminStaffController::class, 'roles']);
            Route::post('/admin/roles', [AdminRoleController::class, 'store']);
            Route::patch('/admin/roles/{role}', [AdminRoleController::class, 'update']);
            Route::delete('/admin/roles/{role}', [AdminRoleController::class, 'destroy']);
            Route::post('/admin/roles/{role}/permissions', [AdminRoleController::class, 'attachPermissions']);
            Route::delete('/admin/roles/{role}/permissions/{permission}', [AdminRoleController::class, 'detachPermission']);

            Route::get('/admin/staff', [AdminStaffController::class, 'index']);
            Route::post('/admin/staff', [AdminStaffController::class, 'store']);
            Route::patch('/admin/staff/{staff}', [AdminStaffController::class, 'update']);
            Route::post('/admin/staff/{staff}/reset-password', [AdminStaffController::class, 'resetPassword'])
                ->middleware('throttle:5,1');
            Route::delete('/admin/staff/{staff}', [AdminStaffController::class, 'destroy']);
        });

        Route::middleware('can:config.manage')->prefix('admin/plans')->group(function () {
            Route::get('/', [AdminPlanController::class, 'index']);
            Route::post('/', [AdminPlanController::class, 'store']);
            Route::patch('/{plan}', [AdminPlanController::class, 'update']);
        });
    });
});

