<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class GymPolicy
{
    /** The Super Admin holds every Gym Park administrator right; "super" and "owner" are the two exclusive policies. */
    private const ROLES = [
        'admin' => ['ADMIN', 'SUPER_ADMIN'], 'staff' => ['ADMIN', 'EMPLOYEE', 'SUPER_ADMIN'], 'member' => ['MEMBER'],
        'super' => ['SUPER_ADMIN'], 'owner' => ['ADMIN'],
    ];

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
