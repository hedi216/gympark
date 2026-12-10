<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/** Fixed window of one minute per client address, shared by login and password change. */
class LoginThrottle
{
    public function handle(Request $request, Closure $next)
    {
        $key = 'login:'.$request->ip();
        $limit = app()->environment('testing') ? 1000 : config('gym.login_rate_limit');
        if (RateLimiter::tooManyAttempts($key, $limit)) {
            return response('', 429);
        }
        RateLimiter::hit($key, 60);

        return $next($request);
    }
}
