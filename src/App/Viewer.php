<?php
declare(strict_types=1);

namespace OfCors\App;

use OfCors\Config;

/** /view/<id> on the app host: a fixed banner, then the cached page in a sandboxed frame. */
final class Viewer
{
    private const ID = '/^[a-z0-9]{26}$/D';

    public static function validId(string $id): bool
    {
        return (bool) preg_match(self::ID, $id);
    }

    /** @throws \InvalidArgumentException */
    public static function render(string $id): string
    {
        if (!self::validId($id)) {
            throw new \InvalidArgumentException('bad page id');
        }
        $cache = 'https://' . Config::get('CACHE_HOST');
        // The banner is fixed text. Nothing in it comes from the page or from the request.
        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex">'
            . '<title>Shared page</title>'
            . '<link rel="stylesheet" href="/web/viewer.css"></head><body>'
            . '<div id="banner" role="note"><strong>A visitor stored this page. This site did not write it.</strong> '
            . 'It runs in a sandbox with no access to this site or to your data on other pages of koowee.org. '
            . 'It can still look like another site, so treat it as a look-alike until you know who sent the link. '
            . 'Do not type a password or a key unless you trust the person who shared it.</div>'
            . '<iframe sandbox="allow-scripts allow-forms allow-popups" src="' . $cache . '/p/' . $id . '" title="Shared page"></iframe>'
            . '</body></html>';
    }

    /** @return array<string,string> */
    public static function headers(): array
    {
        $cache = 'https://' . Config::get('CACHE_HOST');
        return [
            'Content-Security-Policy' => "default-src 'none'; style-src 'self'; frame-src $cache; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex',
            'Cache-Control' => 'no-store',
        ];
    }

    /** @return array{status:int,headers:array<string,string>,body:string} */
    public static function response(string $id): array
    {
        if (!self::validId($id)) {
            return ['status' => 404, 'headers' => self::headers() + ['Content-Type' => 'text/plain; charset=utf-8'], 'body' => 'Not found.'];
        }
        return ['status' => 200, 'headers' => self::headers() + ['Content-Type' => 'text/html; charset=utf-8'], 'body' => self::render($id)];
    }
}
