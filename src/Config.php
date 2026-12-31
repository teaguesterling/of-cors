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
        'UTOTE_URL' => '',
        'UTOTE_NS' => '',
        'UTOTE_TOKEN' => '',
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

    /** Where overrides are read from. It sits in the repo root, never under public/. */
    public static function localPath(): string
    {
        return dirname(__DIR__) . '/config.local.php';
    }

    /** A secret value. Throws when it is empty or shorter than 32 bytes. */
    public static function secret(string $key): string
    {
        if ($key !== 'TOKEN_SECRET') {
            throw new \InvalidArgumentException("Not a secret key: $key");
        }
        $v = self::get($key);
        if (!is_string($v) || strlen($v) < 32) {
            throw new \RuntimeException("$key is missing or shorter than 32 bytes");
        }
        return $v;
    }

    public static function get(string $key): string|bool
    {
        if (self::$values === null) {
            self::load(self::localPath());
        }
        if (!array_key_exists($key, self::$values)) {
            throw new \InvalidArgumentException("Unknown config key: $key");
        }
        return self::$values[$key];
    }
}
