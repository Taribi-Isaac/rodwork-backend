<?php

namespace App\Providers;

use App\Contracts\RecoveryEmailSender;
use App\Contracts\SmsSender;
use App\Models\ProviderCoverageArea;
use App\Models\ProviderProfile;
use App\Models\ServiceCategory;
use App\Models\User;
use App\Policies\ProviderCoverageAreaPolicy;
use App\Policies\ProviderProfilePolicy;
use App\Policies\ServiceCategoryPolicy;
use App\Services\LoggingRecoveryEmailSender;
use App\Services\LoggingSmsSender;
use App\Services\MailRecoveryEmailSender;
use App\Services\PermissionService;
use App\Services\RecordingRecoveryEmailSender;
use App\Services\RecordingSmsSender;
use App\Services\Sms\FallbackSmsSender;
use App\Services\Sms\RobaseSmsSender;
use App\Services\TermiiSmsSender;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(SmsSender::class, function () {
            if ($this->app->environment('testing')) {
                return new RecordingSmsSender;
            }

            $driver = strtolower((string) config('services.sms.driver', 'log'));
            $primary = $this->makeSmsDriver($driver);

            $fallbackDriver = strtolower(trim((string) config('services.sms.fallback_driver', '')));
            if ($fallbackDriver === '' || $fallbackDriver === $driver) {
                return $primary;
            }

            return new FallbackSmsSender(
                primary: $primary,
                fallback: $this->makeSmsDriver($fallbackDriver),
            );
        });

        $this->app->singleton(RecoveryEmailSender::class, function () {
            if ($this->app->environment('testing')) {
                return new RecordingRecoveryEmailSender;
            }

            $mailer = (string) config('mail.default', 'log');

            return in_array($mailer, ['log', 'array'], true)
                ? new LoggingRecoveryEmailSender
                : new MailRecoveryEmailSender;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(ProviderProfile::class, ProviderProfilePolicy::class);
        Gate::policy(ServiceCategory::class, ServiceCategoryPolicy::class);
        Gate::policy(ProviderCoverageArea::class, ProviderCoverageAreaPolicy::class);

        Gate::define('admin-access', function (User $user): bool {
            $permissions = app(PermissionService::class);

            return $permissions->userHas($user, 'provider.suspend')
                || $permissions->userHas($user, 'provider.close')
                || $permissions->userHas($user, 'provider.reinstate')
                || $permissions->userHas($user, 'taxonomy.manage')
                || $permissions->userHas($user, 'moderation.review')
                || $permissions->userHas($user, 'staff.manage')
                || $permissions->userHas($user, 'config.manage');
        });

        Gate::define('staff.manage', function (User $user): bool {
            return app(PermissionService::class)->userHas($user, 'staff.manage');
        });

        Gate::define('taxonomy.manage', function (User $user): bool {
            return app(PermissionService::class)->userHas($user, 'taxonomy.manage');
        });

        Gate::define('config.manage', function (User $user): bool {
            return app(PermissionService::class)->userHas($user, 'config.manage');
        });

        Gate::define('moderation.review', function (User $user): bool {
            return app(PermissionService::class)->userHas($user, 'moderation.review');
        });

        RateLimiter::for('health', function (Request $request) {
            return Limit::perMinute(30)->by($request->ip());
        });

        RateLimiter::for('otp-request', function (Request $request) {
            $phone = (string) $request->input('phone', 'unknown');

            return [
                Limit::perMinute(5)->by('otp-phone:'.$phone),
                Limit::perMinute(20)->by('otp-ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('otp-verify', function (Request $request) {
            // Strict IP cap (5/min); phone key remains a secondary guard.
            $phone = (string) $request->input('phone', 'unknown');

            return [
                Limit::perMinute(5)->by('otp-verify-ip:'.$request->ip()),
                Limit::perMinute(5)->by('otp-verify-phone:'.$phone),
            ];
        });

        RateLimiter::for('recovery-email', function (Request $request) {
            return Limit::perMinute(5)->by('recovery:'.($request->user()?->id ?? $request->ip()));
        });

        RateLimiter::for('taxonomy-public', function (Request $request) {
            return Limit::perMinute(60)->by('taxonomy-ip:'.$request->ip());
        });

        RateLimiter::for('discovery', function (Request $request) {
            return Limit::perMinute(60)->by('discovery-ip:'.$request->ip());
        });

        RateLimiter::for('provider-location', function (Request $request) {
            return Limit::perMinute(30)->by('loc:'.($request->user()?->id ?? $request->ip()));
        });

        RateLimiter::for('call-authorize', function (Request $request) {
            return Limit::perMinute(5)->by('call-auth:'.($request->user()?->id ?? $request->ip()));
        });

        RateLimiter::for('call-handoff', function (Request $request) {
            return Limit::perMinute(10)->by('call-handoff:'.($request->user()?->id ?? $request->ip()));
        });

        RateLimiter::for('reports', function (Request $request) {
            return Limit::perMinute(3)->by('reports:'.($request->user()?->id ?? $request->ip()));
        });

        RateLimiter::for('admin-login', function (Request $request) {
            $email = mb_strtolower(trim((string) $request->input('email', 'unknown')));

            return [
                Limit::perMinute(10)->by('admin-login-email:'.$email),
                Limit::perMinute(30)->by('admin-login-ip:'.$request->ip()),
            ];
        });
    }

    private function makeSmsDriver(string $driver): SmsSender
    {
        return match ($driver) {
            'robase' => new RobaseSmsSender,
            'termii' => new TermiiSmsSender,
            default => new LoggingSmsSender,
        };
    }
}
