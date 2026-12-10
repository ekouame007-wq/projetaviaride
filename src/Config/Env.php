<?php
declare(strict_types=1);

namespace AvivaRide\Config;

final class Env
{
    private static bool $loaded = false;
    private static array $vars = [];

    public static function load(?string $envPath = null): void
    {
        if (self::$loaded) {
            return;
        }

        $path = $envPath ?? dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '.env';
        if (is_file($path) && is_readable($path)) {
            $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($lines !== false) {
                foreach ($lines as $line) {
                    $trimmed = trim($line);
                    if ($trimmed === '' || strpos($trimmed, '#') === 0) {
                        continue;
                    }
                    $pos = strpos($trimmed, '=');
                    if ($pos === false) {
                        continue;
                    }
                    $key = trim(substr($trimmed, 0, $pos));
                    $val = trim(substr($trimmed, $pos + 1));
                    if (
                        (strlen($val) >= 2 && $val[0] === '"' && $val[strlen($val) - 1] === '"') ||
                        (strlen($val) >= 2 && $val[0] === "'" && $val[strlen($val) - 1] === "'")
                    ) {
                        $val = substr($val, 1, -1);
                    }
                    self::$vars[$key] = $val;
                    if (getenv($key) === false) {
                        putenv("$key=$val");
                        $_ENV[$key] = $val;
                    }
                }
            }
        }

        self::$loaded = true;
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        self::load();
        if (array_key_exists($key, self::$vars)) {
            return self::$vars[$key];
        }
        $envVal = getenv($key);
        if ($envVal !== false) {
            return (string)$envVal;
        }
        return $default;
    }

    public static function getInt(string $key, int $default): int
    {
        $val = self::get($key);
        return $val !== null && is_numeric($val) ? (int)$val : $default;
    }

    public static function getBool(string $key, bool $default = false): bool
    {
        $val = self::get($key);
        if ($val === null) {
            return $default;
        }
        return in_array(strtolower($val), ['1', 'true', 'yes', 'on'], true);
    }
}
