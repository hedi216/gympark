<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class GymPolicy
{
    private const ROLES = ['admin' => ['ADMIN'], 'staff' => ['ADMIN', 'EMPLOYEE'], 'member' => ['MEMBER']];

    public function handle(Request $request, Closure $next, string $policy = 'auth')
    {
        $account = $request->attributes->get('account');
        if ($account === null) {
            return response('', 401, ['WWW-Authenticate' => 'Bearer']);
        }
        if (isset(self::ROLES[$policy]) && ($account->MustChangePassword || ! in_array($account->Role, self::ROLES[$policy], true))) {
            return response('', 403);
        }

        return $next($request);
    }
}
