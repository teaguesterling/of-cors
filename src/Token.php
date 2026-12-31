<?php
declare(strict_types=1);

namespace OfCors;

/**
 * Signed token for POST /serve: HMAC-SHA256, 60 seconds, single use, bound to one echo host.
 * Format: base64url(payload) . '.' . base64url(hmac). Payload: v1|host|issued|nonce.
 */
final class Token
{
    private const LIFETIME = 60;
    private const MAX_LENGTH = 512;
    private static ?NonceStore $store = null;

    public static function useStore(NonceStore $store): void
    {
        self::$store = $store;
    }

    public static function mint(string $echoHost, int $now): string
    {
        $payload = implode('|', ['v1', $echoHost, $now, bin2hex(random_bytes(16))]);
        return self::b64($payload) . '.' . self::b64(self::sign($payload));
    }

    /** Checks signature, age and host, in that order. Only then it uses up the nonce. */
    public static function verify(string $token, string $echoHost, int $now): bool
    {
        if (strlen($token) > self::MAX_LENGTH || substr_count($token, '.') !== 1) {
            return false;
        }
        [$p, $s] = explode('.', $token, 2);
        $payload = self::unb64($p);
        $sig = self::unb64($s);
        if ($payload === null || $sig === null) {
            return false;
        }
        if (!hash_equals(self::sign($payload), $sig)) {
            return false;
        }
        $parts = explode('|', $payload);
        if (count($parts) !== 4 || $parts[0] !== 'v1' || !ctype_digit($parts[2]) || !preg_match('/^[0-9a-f]{32}$/D', $parts[3])) {
            return false;
        }
        $issued = (int) $parts[2];
        if ($now < $issued || $now > $issued + self::LIFETIME) {
            return false;
        }
        if (!hash_equals($parts[1], $echoHost)) {
            return false;
        }
        $store = self::$store ?? throw new \RuntimeException('Token::useStore() was not called');
        return $store->consume($parts[3], $issued + self::LIFETIME);
    }

    private static function sign(string $payload): string
    {
        $secret = Config::get('TOKEN_SECRET');
        if (!is_string($secret) || strlen($secret) < 16) {
            throw new \RuntimeException('TOKEN_SECRET is missing or shorter than 16 characters');
        }
        return hash_hmac('sha256', $payload, $secret, true);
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
