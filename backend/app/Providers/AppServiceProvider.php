<?php

namespace App\Providers;

use App\Support\PostgresTlsPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        PostgresTlsPolicy::assertFromRuntime();

        // Named, route-scoped rate limiters. Laravel's unnamed `throttle:x,y`
        // omits the route URI from its key, causing separate endpoints to share
        // the same per-IP or per-user bucket.
        RateLimiter::for('auth-login', static function (Request $request): Limit {
            return Limit::perMinute(5)->by((string) $request->ip());
        });

        RateLimiter::for('mfa-verify', static function (Request $request): Limit {
            return Limit::perMinute(10)->by((string) $request->ip());
        });

        RateLimiter::for('mfa-enroll', static function (Request $request): Limit {
            return Limit::perMinute(5)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });

        RateLimiter::for('mfa-enroll-confirm', static function (Request $request): Limit {
            return Limit::perMinute(10)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });

        RateLimiter::for('mfa-recovery-regenerate', static function (Request $request): Limit {
            return Limit::perMinute(5)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });

        RateLimiter::for('mfa-disable', static function (Request $request): Limit {
            return Limit::perMinute(5)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });

        RateLimiter::for('users-update', static function (Request $request): Limit {
            return Limit::perMinute(10)->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });

        // UserObserver removed: faculty are records, not users.
        // Faculty profiles are created directly via Faculty Management.
    }
}
