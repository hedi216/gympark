<?php

namespace App\Support;

use RuntimeException;

/** Minimal HS256 JWT: the only algorithm this application issues or accepts. */
final class Jwt
{
    private static function key(): string
    {
        $key = (string) config('gym.jwt_key');
        if (strlen($key) < 32) {
            throw new RuntimeException('Set GYMPARK_JWT_KEY to a random secret of at least 32 bytes.');
        }

        return $key;
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function decode(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/'));
    }

    public static function issue(array $claims, int $expires): string
    {
        $body = self::encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'])).'.'
            .self::encode(json_encode($claims + ['exp' => $expires, 'iss' => 'GymPark', 'aud' => 'GymParkApps']));

        return $body.'.'.self::encode(hash_hmac('sha256', $body, self::key(), true));
    }

    /** Returns the claims of a genuine, unexpired token, or null. */
    public static function read(?string $token): ?array
    {
        $parts = explode('.', (string) $token);
        if (count($parts) !== 3 || ! hash_equals(self::encode(hash_hmac('sha256', "$parts[0].$parts[1]", self::key(), true)), $parts[2])) {
            return null;
        }
        $header = json_decode(self::decode($parts[0]), true);
        $claims = json_decode(self::decode($parts[1]), true);
        if (! is_array($claims) || ($header['alg'] ?? '') !== 'HS256' || ($claims['iss'] ?? '') !== 'GymPark'
            || ($claims['aud'] ?? '') !== 'GymParkApps' || ($claims['exp'] ?? 0) + 10 < Time::now()->getTimestamp()) {
            return null;
        }

        return $claims;
    }
}
