<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Anti-spam: a normal visitor is never blocked by this limit.
        RateLimiter::for('contact', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        RateLimiter::for('partnerships', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        // Rate limit public checkout attempts to keep donation creation sane.
        RateLimiter::for('checkout', function (Request $request) {
            return Limit::perMinute(10)->by($request->ip());
        });

        RateLimiter::for('donation-status', function (Request $request) {
            return Limit::perMinute(30)->by($request->ip());
        });

        RateLimiter::for('admin-login', function (Request $request) {
            $email = mb_strtolower((string) $request->input('email'));

            return [
                Limit::perMinute(5)->by('admin-login-email:'.$email),
                Limit::perMinute(30)->by('admin-login-ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('donor-access-request', function (Request $request) {
            $email = mb_strtolower(trim((string) $request->input('email')));

            return [
                Limit::perMinute(3)->by('donor-access-ip:'.$request->ip()),
                Limit::perHour(3)->by('donor-access-email:'.hash('sha256', $email)),
            ];
        });

        RateLimiter::for('donor-access-consume', function (Request $request) {
            return Limit::perMinute(10)->by('donor-access-consume:'.$request->ip());
        });
    }
}
