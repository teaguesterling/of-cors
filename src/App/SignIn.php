<?php
declare(strict_types=1);

namespace OfCors\App;

use OfCors\Config;

/**
 * The session cookie of the app host. `__Host-` makes a browser refuse a Domain attribute or a
 * non-Secure cookie, so no sibling host can set or shadow it. The echo and cache hosts never see it.
 * The utote login that decides who may sign in is not wired yet (see AppHandler, /signin).
 */
final class SignIn
{
    public const NAME = '__Host-of-cors';
    public const LIFETIME = 12 * 3600;

    public static function cookie(string $account, int $now): string
    {
        if (!preg_match('/^[\x21-\x7B\x7D-\x7E]{1,128}$/D', $account)) {   // printable, no space, no |
            throw new \InvalidArgumentException('bad account name');
        }
        $payload = implode('|', ['v1', $account, $now]);
        $value = self::b64($payload) . '.' . self::b64(self::sign($payload));
        return self::NAME . "=$value; Path=/; Secure; HttpOnly; SameSite=Lax; Max-Age=" . self::LIFETIME;
    }

    /** The signed-in account from a Cookie request header, or null. */
    public static function account(string $cookieHeader, int $now): ?string
    {
        foreach (explode(';', $cookieHeader) as $part) {
            $part = trim($part);
            if (!str_starts_with($part, self::NAME . '=')) {
                continue;
            }
            $value = substr($part, strlen(self::NAME) + 1);
            if (strlen($value) > 600 || substr_count($value, '.') !== 1) {
                return null;
            }
            [$p, $s] = explode('.', $value, 2);
            $payload = self::unb64($p);
            $sig = self::unb64($s);
            if ($payload === null || $sig === null || !hash_equals(self::sign($payload), $sig)) {
                return null;
            }
            $f = explode('|', $payload);
            if (count($f) !== 3 || $f[0] !== 'v1' || !ctype_digit($f[2])) {
                return null;
            }
            $issued = (int) $f[2];
            return ($now >= $issued && $now <= $issued + self::LIFETIME) ? $f[1] : null;
        }
        return null;
    }

    private static function sign(string $payload): string
    {
        // A separate label, so a session value can never verify as a token.
        return hash_hmac('sha256', 'session:' . $payload, Config::secret('TOKEN_SECRET'), true);
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function unb64(string $s): ?string
    {
        if ($s === '' || !preg_match('/^[A-Za-z0-9_-]+$/D', $s)) {
            return null;
        }
        $r = base64_decode(strtr($s, '-_', '+/'), true);
        return $r === false ? null : $r;
    }
}
