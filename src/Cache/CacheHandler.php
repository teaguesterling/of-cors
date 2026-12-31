<?php
declare(strict_types=1);

namespace OfCors\Cache;

use OfCors\Config;
use OfCors\Respond;

/** GET /p/<26 characters> on the cache host. The same URL gives a redirect, raw bytes, or a fixed 404. */
final class CacheHandler
{
    private const PATH = '#^/p/([a-z0-9]{26})$#D';

    /**
     * @param array<string,mixed> $server like $_SERVER
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    public static function handle(array $server, ?PageStore $store, bool $enabled): array
    {
        if (!$enabled) {
            return self::notFound();
        }
        $method = (string) ($server['REQUEST_METHOD'] ?? '');
        if ($method !== 'GET' && $method !== 'HEAD') {
            $r = self::wrap(Respond::plain(405, 'Use GET.'));
            $r['headers']['Allow'] = 'GET, HEAD';
            return $r;
        }
        $path = parse_url((string) ($server['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (!is_string($path) || !preg_match(self::PATH, $path, $m)) {
            return self::notFound();
        }
        try {
            $page = ($store ?? throw new \LogicException('no store'))->get($m[1]);
        } catch (\Throwable) {
            return self::wrap(Respond::plain(500, 'Error.'));
        }
        if ($page === null) {
            return self::notFound();
        }

        $headers = self::requestHeaders($server);
        if (TypeClass::of($page['type']) === 'html' && Navigation::isNavigation($headers)) {
            return self::wrap([
                'status' => 302,
                'headers' => Respond::safeHeaders() + ['Location' => 'https://' . Config::get('APP_HOST') . '/view/' . $m[1]],
                'body' => '',
            ]);
        }
        $contentType = TypeClass::header($page['type']);
        if ($contentType === null) {
            // A record that put() would have refused. Never serve it with an empty type.
            return self::wrap(Respond::plain(500, 'Error.'));
        }
        return self::wrap([
            'status' => 200,
            // The type is the stored one. Nothing in the URL or the request chooses it.
            'headers' => Respond::safeHeaders() + ['Content-Type' => $contentType],
            'body' => $method === 'HEAD' ? '' : $page['body'],
        ]);
    }

    private static function notFound(): array
    {
        return self::wrap(Respond::plain(404, 'Not found.'));
    }

    /** The answer for a failure outside this class: the front controller's catch uses it. */
    public static function failure(): array
    {
        return self::wrap(Respond::plain(500, 'Error.'));
    }

    /** @param array{status:int,headers:array<string,string>,body:string} $r */
    private static function wrap(array $r): array
    {
        $r['headers'] += [
            'X-Robots-Tag' => 'noindex',
            'Cache-Control' => 'no-store',
            'Vary' => 'Sec-Fetch-Dest, Sec-Fetch-Mode, Accept, Origin',
        ];
        return $r;
    }

    /** @return array<string,string> */
    private static function requestHeaders(array $server): array
    {
        $out = [];
        foreach (['SEC_FETCH_DEST', 'SEC_FETCH_MODE', 'SEC_FETCH_SITE', 'SEC_FETCH_USER', 'ACCEPT', 'ORIGIN'] as $k) {
            if (isset($server["HTTP_$k"]) && is_string($server["HTTP_$k"])) {
                $out[strtolower(str_replace('_', '-', $k))] = $server["HTTP_$k"];
            }
        }
        return $out;
    }
}
