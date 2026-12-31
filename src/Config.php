<?php
declare(strict_types=1);

namespace OfCors;

/**
 * Settings. Defaults are safe: the page cache is off until config.local.php
 * (not tracked) sets CACHE_ENABLED to the boolean true.
 */
final class Config
{
    private const DEFAULTS = [
        'CACHE_ENABLED' => false,
        'TOKEN_SECRET' => '',
        'APP_HOST' => 'of-cors.koowee.org',
        'ECHO_HOST' => 'of-cors-echo.koowee.org',
        'CACHE_HOST' => 'of-cors-cache.koowee.org',
        'NONCE_DSN' => '',
        'NONCE_USER' => '',
        'NONCE_PASS' => '',
    ];

    /** @var array<string,string|bool>|null */
    private static ?array $values = null;

    public static function reset(): void
    {
        self::$values = null;
    }

    /** Load overrides from a PHP file that returns an array. Unknown keys are ignored. */
    public static function load(string $file): void
    {
        $values = self::DEFAULTS;
        if (is_file($file)) {
            $local = require $file;
            if (is_array($local)) {
                foreach (self::DEFAULTS as $key => $default) {
                    if (!array_key_exists($key, $local)) {
                        continue;
                    }
                    $v = $local[$key];
                    if (is_bool($default)) {
                        $values[$key] = $v === true; // only a literal true turns a switch on
                    } elseif (is_string($v)) {
                        $values[$key] = $v;
                    }
                }
            }
        }
        self::$values = $values;
    }

    public static function get(string $key): string|bool
    {
        if (self::$values === null) {
            self::load(dirname(__DIR__) . '/config.local.php');
        }
        if (!array_key_exists($key, self::$values)) {
            throw new \InvalidArgumentException("Unknown config key: $key");
        }
        return self::$values[$key];
    }
}
