<?php
declare(strict_types=1);

namespace App;

final class Config
{
    public static function get(string $key, string $default = ''): string
    {
        $val = $_ENV[$key] ?? getenv($key);
        if ($val === false || $val === null || $val === '') {
            return $default;
        }
        return (string)$val;
    }

    public static function int(string $key, int $default = 0): int
    {
        $val = self::get($key, '');
        return $val === '' ? $default : (int)$val;
    }

    public static function appKey(): string
    {
        return self::get('APP_KEY', 'skud-default-dev-key-change-me');
    }
}
