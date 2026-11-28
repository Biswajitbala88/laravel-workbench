<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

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
        // Resources are wrapped explicitly in controllers ({"message", "data"}).
        JsonResource::withoutWrapping();

        // API-only app: point reset emails at the frontend instead of a web route.
        ResetPassword::createUrlUsing(function (object $notifiable, string $token) {
            $frontend = rtrim(config('app.frontend_url', config('app.url')), '/');

            return $frontend.'/reset-password?token='.$token.'&email='.urlencode($notifiable->getEmailForPasswordReset());
        });

        $this->configureRateLimiting();
    }

    /**
     * Separate buckets per endpoint. Per-account limits stop guessing one
     * account's password; per-IP limits stop one client spraying many accounts.
     */
    private function configureRateLimiting(): void
    {
        $emailAndIp = fn (Request $request) => Str::lower((string) $request->input('email')).'|'.$request->ip();

        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by('login:'.$emailAndIp($request)),
            Limit::perMinute(20)->by('login:'.$request->ip()),
        ]);

        RateLimiter::for('register', fn (Request $request) => [
            Limit::perMinute(5)->by('register:'.$request->ip()),
        ]);

        RateLimiter::for('password', fn (Request $request) => [
            Limit::perMinute(5)->by('password:'.$emailAndIp($request)),
            Limit::perMinute(20)->by('password:'.$request->ip()),
        ]);
    }
}
