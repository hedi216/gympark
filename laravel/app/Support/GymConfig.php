<?php

namespace App\Support;

use RuntimeException;

/** config/gym-park.json: the same version-controlled business facts the React build reads. */
final class GymConfig
{
    private static array $cache = [];

    public static function raw(): string
    {
        $path = config('gym.config_path');
        if (! $path) {
            $packaged = resource_path('gym-park.json');
            $path = is_file($packaged) ? $packaged : base_path('../config/gym-park.json');
        }
        if (! isset(self::$cache[$path])) {
            $content = is_file($path) ? file_get_contents($path) : false;
            if ($content === false) {
                throw new RuntimeException('Gym Park configuration is missing.');
            }
            self::$cache[$path] = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        }

        return self::$cache[$path];
    }

    public static function data(): array
    {
        return json_decode(self::raw(), true, 64, JSON_THROW_ON_ERROR);
    }

    public static function text(string $property): string
    {
        return self::data()[$property] ?? throw new RuntimeException("Gym Park configuration property $property is missing.");
    }
}
