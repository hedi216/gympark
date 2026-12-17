<?php

namespace App\Http\Middleware;

use App\Services\AuthService;
use App\Services\ServiceGate;
use App\Support\Guid;
use Closure;
use Illuminate\Http\Request;

/** Same order as the former pipeline: authentication, CSRF check, mandatory password change. */
class GymSession
{
    private const ALLOWED_BEFORE_PASSWORD_CHANGE = ['api/public/pricing', 'api/auth/me', 'api/auth/change-password', 'api/auth/logout', 'api/auth/login'];

    public function __construct(private AuthService $auth) {}

    public function handle(Request $request, Closure $next)
    {
        $account = $this->auth->resolve($request->cookies->get(AuthService::COOKIE));
        $request->attributes->set('account', $account);

        if (! in_array($request->getRealMethod(), ['GET', 'HEAD', 'OPTIONS'], true) && ($account !== null || $request->path() === 'api/auth/login')) {
            $origin = (string) $request->headers->get('Origin');
            if ($request->headers->get('X-GymPark-Request') !== '1' || ($origin !== '' && ! in_array($origin, config('gym.origins'), true))) {
                return response()->json(['title' => 'Origine de requête non autorisée.', 'status' => 403], 403);
            }
        }
        // Suspended application: every session except the Super Admin's gets the neutral answer, whatever it was doing.
        if ($account !== null && $account->Role !== 'SUPER_ADMIN' && $request->path() !== 'api/auth/logout' && ServiceGate::isSuspended('app')) {
            return response()->json(self::suspended($account->Role), 503);
        }
        if ($account !== null && $account->MustChangePassword && ! in_array($request->path(), self::ALLOWED_BEFORE_PASSWORD_CHANGE, true)) {
            return response()->json(['title' => 'Modifiez votre mot de passe pour continuer.', 'code' => 'password_change_required', 'status' => 403], 403);
        }
        // UUIDs are compared byte for byte by the database.
        foreach ($request->route()?->parameters() ?? [] as $name => $value) {
            if (Guid::valid($value)) {
                $request->route()->setParameter($name, strtolower($value));
            }
        }

        return $next($request);
    }

    /** Neutral for everyone; the Gym Park administrator is told whom to contact. Never a reason, an amount or a dispute. */
    public static function suspended(?string $role): array
    {
        return ['title' => $role === 'ADMIN'
            ? 'Les services Gym Park sont temporairement suspendus. Veuillez contacter votre prestataire Comeleon Studio.'
            : 'Ce service est temporairement indisponible. Veuillez contacter l’administration.',
            'code' => 'service_suspended', 'audience' => $role === 'ADMIN' ? 'admin' : 'public', 'status' => 503];
    }
}
