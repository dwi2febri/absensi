<?php

namespace App\Providers;

use App\Services\SemarDataApi;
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
        RateLimiter::for('semar-data', function (Request $request): Limit {
            return Limit::perMinute(app(SemarDataApi::class)->requestsPerMinute())
                ->by('semar-data:'.$request->user()->getAuthIdentifier());
        });

        RateLimiter::for('android-release', function (Request $request): Limit {
            if ($request->query('upload') === 'chunk') {
                return Limit::none();
            }

            return Limit::perMinute(10)->by('publish:'.$request->user()->getAuthIdentifier());
        });
    }
}
