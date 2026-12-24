<?php

namespace App\Providers;

use App\Support\ApiUserResolver;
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
        // Per request (and per queued job), so a switch flipped by an admin applies straight away.
        $this->app->scoped(\App\Services\FeatureService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            // Per account when signed in, so people on one salon Wi-Fi do not share a limit.
            $user = ApiUserResolver::fromRequest($request);
            $who = $user ? 'user:' . $user->id : 'ip:' . $request->ip();

            // One page makes up to 8 reads and guests on one connection share an address;
            // changes keep the tighter limit. Counted apart, so browsing never blocks a checkout.
            return $request->isMethodSafe()
                ? Limit::perMinute(300)->by('read:' . $who)
                : Limit::perMinute(60)->by('write:' . $who);
        });

        // Event-listener bindings are auto-discovered by Laravel from app/Listeners/.
        // See: OrderPlaced -> SendOrderConfirmation, SendNewOrderAdminNotification
        //      OrderStatusUpdated -> SendOrderStatusUpdate
    }
}
