<?php

namespace App\Support;

/**
 * ASP.NET Core Identity PasswordHasher format, so hashes created by the former .NET API stay valid.
 * v3: 0x01 | PRF (u32) | iterations (u32) | salt length (u32) | salt | subkey
 * v2: 0x00 | salt (16) | subkey (32), PBKDF2-HMAC-SHA1, 1000 iterations
 */
final class Password
{
    private const ITERATIONS = 210000;

    /** Work factor of new hashes (diagnostics only; never lowered for speed). */
    public static function iterations(): int
    {
        return self::ITERATIONS;
    }

    private const PRF = [0 => 'sha1', 1 => 'sha256', 2 => 'sha512'];

    public static function hash(string $password): string
    {
        $salt = random_bytes(16);
        $subkey = hash_pbkdf2('sha512', $password, $salt, self::ITERATIONS, 32, true);

        return base64_encode("\x01".pack('NNN', 2, self::ITERATIONS, 16).$salt.$subkey);
    }

    public static function verify(string $stored, string $password): bool
    {
        $bytes = base64_decode($stored, true);
        if ($bytes === false || $bytes === '') {
            return false;
        }
        if ($bytes[0] === "\x00" && strlen($bytes) === 49) {
            return hash_equals(substr($bytes, 17), hash_pbkdf2('sha1', $password, substr($bytes, 1, 16), 1000, 32, true));
        }
        if ($bytes[0] !== "\x01" || strlen($bytes) < 13) {
            return false;
        }
        ['prf' => $prf, 'iterations' => $iterations, 'salt' => $saltLength] = unpack('Nprf/Niterations/Nsalt', substr($bytes, 1, 12));
        $keyLength = strlen($bytes) - 13 - $saltLength;
        if (! isset(self::PRF[$prf]) || $iterations < 1 || $iterations > 1000000 || $saltLength < 16 || $keyLength < 16) {
            return false;
        }

        return hash_equals(
            substr($bytes, 13 + $saltLength),
            hash_pbkdf2(self::PRF[$prf], $password, substr($bytes, 13, $saltLength), $iterations, $keyLength, true),
        );
    }

    public static function temporary(): string
    {
        return 'Gp-7'.strtoupper(bin2hex(random_bytes(12)));
    }

    public static function validate(string $password): void
    {
        $length = mb_strlen($password);
        if ($length < 12 || $length > 128 || ! preg_match('/\p{Lu}/u', $password) || ! preg_match('/\p{Ll}/u', $password)
            || ! preg_match('/\p{Nd}/u', $password) || ! preg_match('/[^\p{L}\p{Nd}]/u', $password)) {
            throw new ApiException(400, 'Utilisez 12 à 128 caractères avec majuscule, minuscule, chiffre et symbole.', 'password_policy');
        }
    }
}
