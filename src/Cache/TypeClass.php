<?php
declare(strict_types=1);

namespace OfCors\Cache;

/** The only media types the echo and the cache serve, and which of two classes each is in. */
final class TypeClass
{
    private const HTML = ['text/html', 'application/xhtml+xml', 'image/svg+xml', 'text/xml', 'application/xml'];
    private const DATA = ['application/json', 'text/plain', 'text/javascript', 'text/css', 'image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    /** The bare lower-case media type, or null when it is not on a list. Parameters are dropped. */
    public static function canonical(string $contentType): ?string
    {
        if (strlen($contentType) > 200 || !preg_match('/^[\x20-\x7E]+$/D', $contentType)) {
            return null;
        }
        $bare = strtolower(trim(explode(';', $contentType, 2)[0]));
        return in_array($bare, [...self::HTML, ...self::DATA], true) ? $bare : null;
    }

    /** 'html' (redirect on top-level navigation), 'data' (always raw bytes), or null. */
    public static function of(string $contentType): ?string
    {
        $t = self::canonical($contentType);
        if ($t === null) {
            return null;
        }
        return in_array($t, self::HTML, true) ? 'html' : 'data';
    }

    /** The Content-Type header value to send. Text types get a charset. */
    public static function header(string $contentType): ?string
    {
        $t = self::canonical($contentType);
        if ($t === null) {
            return null;
        }
        return str_starts_with($t, 'text/') ? "$t; charset=utf-8" : $t;
    }
}
