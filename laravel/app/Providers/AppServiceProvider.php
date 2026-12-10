<?php

namespace App\Providers;

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Behind Cloudflare the client address comes from X-Forwarded-For of a trusted range only.
        if ($proxies = config('gym.trusted_proxies')) {
            TrustProxies::at($proxies);
        }
    }
}
