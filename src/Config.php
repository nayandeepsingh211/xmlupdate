<?php

declare(strict_types=1);

namespace App;

final class Config
{
    private static bool $loaded = false;

    public static function loadEnv(?string $envPath = null): void
    {
        if (self::$loaded) {
            return;
        }
        self::$loaded = true;

        $path = $envPath ?? dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env';
        if (!is_file($path)) {
            return;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $pos = strpos($trimmed, '=');
            if ($pos === false) {
                continue;
            }
            $key = trim(substr($trimmed, 0, $pos));
            $val = trim(substr($trimmed, $pos + 1));
            if (getenv($key) === false) {
                putenv("{$key}={$val}");
                $_ENV[$key] = $val;
            }
        }
    }

    public static function get(string $key, string $default = ''): string
    {
        self::loadEnv();
        $val = getenv($key);
        return $val === false ? $default : $val;
    }

    public static function port(): int
    {
        return (int) self::get('PORT', '8000');
    }

    public static function dbHost(): string
    {
        return self::get('DB_HOST', 'localhost');
    }

    public static function dbPort(): int
    {
        return (int) self::get('DB_PORT', '3306');
    }

    public static function dbUser(): string
    {
        return self::get('DB_USER', 'root');
    }

    public static function dbPassword(): string
    {
        return self::get('DB_PASSWORD', '');
    }

    public static function dbName(): string
    {
        return self::get('DB_NAME', 'tally_ingestion');
    }

    public static function maxUploadBytes(): int
    {
        return (int) self::get('MAX_UPLOAD_BYTES', (string) (10 * 1024 * 1024));
    }

    public static function apiKey(): string
    {
        return self::get('API_KEY', '');
    }
}
