<?php
declare(strict_types=1);

namespace OfCors;

/**
 * Parses the target a user types, and builds /configure links.
 * Parsing is a string check only. Nothing here opens a connection.
 */
final class TargetUrl
{
    private const HOST = '/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*|\[[0-9a-f:.]+\])$/D';

    /**
     * Accepts `scheme://host[:port]/path` or the shorthand `host[:port]/path`
     * (the shorthand means https).
     *
     * @return array{scheme:string,host:string,port:?int,path:string}|null
     *         `path` holds the path and the query. The fragment is dropped.
     */
    public static function parse(string $raw): ?array
    {
        // Printable ASCII only: no control character, no space, no Unicode separator. No backslash.
        if ($raw === '' || !preg_match('/^[\x21-\x7E]+$/D', $raw) || str_contains($raw, '\\')) {
            return null;
        }
        if (str_starts_with($raw, '//')) {
            return null;
        }

        if (preg_match('#^(https?)://#i', $raw)) {
            $full = $raw;
        } elseif (preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:(?!\d+(?:[\/?#]|$))/', $raw)) {
            return null; // a scheme other than http(s), such as javascript: or data:
        } else {
            $full = 'https://' . $raw;
        }

        $p = parse_url($full);
        if ($p === false || isset($p['user']) || isset($p['pass']) || !isset($p['host'], $p['scheme'])) {
            return null;
        }
        $authority = explode('/', substr($full, strpos($full, '//') + 2), 2)[0];
        $authority = explode('?', explode('#', $authority, 2)[0], 2)[0];
        if (str_contains($authority, '@')) {
            return null;
        }

        $host = strtolower($p['host']);
        if (!preg_match(self::HOST, $host)) {
            return null;
        }
        if (self::readAsAnotherAddress($host)) {
            return null;
        }
        $port = $p['port'] ?? null;
        if ($port !== null && ($port < 1 || $port > 65535)) {
            return null;
        }

        $path = ($p['path'] ?? '') === '' ? '/' : $p['path'];
        if (isset($p['query'])) {
            $path .= '?' . $p['query'];
        }
        return ['scheme' => strtolower($p['scheme']), 'host' => $host, 'port' => $port, 'path' => $path];
    }

    /**
     * A browser reads a host whose last label is a number (0x7f.1, 2130706433, 127.1) as an IPv4
     * address, so the name shown would not be the place reached. Only a plain dotted quad is allowed.
     */
    private static function readAsAnotherAddress(string $host): bool
    {
        if (str_starts_with($host, '[')) {
            return false;
        }
        $labels = explode('.', $host);
        if (!preg_match('/^(?:0x[0-9a-f]*|[0-9]+)$/', (string) end($labels))) {
            return false;   // the last label is a name, so the host is a name
        }
        if (!preg_match('/^(?:0|[1-9][0-9]{0,2})(?:\.(?:0|[1-9][0-9]{0,2})){3}$/D', $host)) {
            return true;
        }
        foreach ($labels as $l) {
            if ((int) $l > 255) {
                return true;
            }
        }
        return false;
    }

    /**
     * A relative /configure link. It fills the form only. It carries no cache
     * parameter, and only whitelisted CORS header names.
     *
     * @param array{scheme:string,host:string,port:?int,path:string} $target
     * @param array<string,string> $cors
     */
    public static function configureLink(array $target, array $cors): string
    {
        $url = $target['scheme'] . '://' . $target['host']
            . ($target['port'] !== null ? ':' . $target['port'] : '') . $target['path'];
        $query = ['url' => $url];
        foreach ($cors as $name => $value) {
            $canon = HeaderPolicy::canonicalName((string) $name);
            if ($canon !== null) {
                $query[$canon] = (string) $value;
            }
        }
        return '/configure?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
