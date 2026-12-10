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
        RateLimiter::for('android-release', function (Request $request): Limit {
            $user = $request->user()->getAuthIdentifier();

            return $request->query('upload') === 'chunk'
                ? Limit::perMinute(300)->by('chunk:'.$user)
                : Limit::perMinute(10)->by('publish:'.$user);
        });
    }
}
