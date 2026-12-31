<?php
declare(strict_types=1);

namespace OfCors\App;

use OfCors\Config;
use OfCors\TargetUrl;
use OfCors\Token;

/** Routes of the app host. A pure function of the request, so tests need no web server. */
final class AppHandler
{
    private const STATIC_FILES = [
        'probe.js' => 'text/javascript; charset=utf-8',
        'configure.js' => 'text/javascript; charset=utf-8',
        'settings.js' => 'text/javascript; charset=utf-8',
        'viewer.css' => 'text/css; charset=utf-8',
        'app.css' => 'text/css; charset=utf-8',
    ];

    /**
     * @param array<string,mixed> $server like $_SERVER
     * @param array<string,mixed> $query like $_GET
     * @param array<string,mixed> $post like $_POST
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    public static function handle(array $server, array $query, array $post, int $now): array
    {
        $method = (string) ($server['REQUEST_METHOD'] ?? '');
        $path = parse_url((string) ($server['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $path = is_string($path) ? $path : '';
        $https = ($server['HTTPS'] ?? '') !== '' && strtolower((string) $server['HTTPS']) !== 'off';

        if (!$https) {
            if ($method === 'GET' && $path === '/') {
                return self::wrap(['status' => 301, 'headers' => ['Location' => 'https://' . Config::get('APP_HOST') . '/'], 'body' => '']);
            }
            return self::text(403, 'This site works over https only.');
        }

        if ($path === '/signin') {
            return self::signin($server, $method);
        }
        if ($path === '/token') {
            return self::token($server, $method, $now);
        }
        if (preg_match('#^/view/([^/]*)$#D', $path, $m)) {
            return $method === 'GET' ? self::wrap(Viewer::response($m[1])) : self::text(405, 'Use GET.');
        }
        if (preg_match('#^/web/([A-Za-z0-9._-]+)$#D', $path, $m)) {
            return $method === 'GET' ? self::staticFile($m[1]) : self::text(405, 'Use GET.');
        }

        $pages = ['/' => 'index', '/configure' => 'configure', '/warning' => 'warning'];
        if (!isset($pages[$path])) {
            return self::text(404, 'Not found.');
        }
        // The home form posts its address to /configure, so a server log never keeps it. A ?url= link still fills the form.
        if ($method !== 'GET' && !($method === 'POST' && $path === '/configure')) {
            return self::text(405, 'Use GET.');
        }
        return match ($pages[$path]) {
            'index' => self::html(self::indexPage()),
            'configure' => self::html(self::configurePage($method === 'POST' ? ['url' => $post['url'] ?? ''] : $query), ['Referrer-Policy' => 'strict-origin-when-cross-origin']),
            'warning' => self::html((string) file_get_contents(dirname(__DIR__, 2) . '/web/warning.html')),
        };
    }

    // ---- routes ----

    private static function signin(array $server, string $method): array
    {
        if ($method !== 'POST') {
            return self::text(405, 'Use POST.');
        }
        if (($server['HTTP_ORIGIN'] ?? null) !== 'https://' . Config::get('APP_HOST')) {
            return self::text(403, 'Not allowed.');
        }
        // The utote login is not wired yet. This route refuses, and says why, rather than guess a flow.
        return self::text(501, 'Sign-in is not connected yet.');
    }

    private static function token(array $server, string $method, int $now): array
    {
        if ($method !== 'GET') {
            return self::text(405, 'Use GET.');
        }
        // Only this site's own pages may ask. Origin is absent on a same-origin GET, so absent is allowed.
        $origin = $server['HTTP_ORIGIN'] ?? null;
        if ($origin !== null && $origin !== 'https://' . Config::get('APP_HOST')) {
            return self::text(403, 'Not allowed.');
        }
        $site = $server['HTTP_SEC_FETCH_SITE'] ?? null;
        if ($site !== null && !in_array($site, ['same-origin', 'none'], true)) {
            return self::text(403, 'Not allowed.');
        }
        $token = Token::mint((string) Config::get('ECHO_HOST'), $now);
        return self::wrap([
            'status' => 200,
            'headers' => ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'],
            'body' => json_encode(['token' => $token], JSON_THROW_ON_ERROR),
        ]);
    }

    private static function staticFile(string $name): array
    {
        $type = self::STATIC_FILES[$name] ?? null;
        $file = dirname(__DIR__, 2) . '/web/' . $name;
        if ($type === null || !is_file($file)) {
            return self::text(404, 'Not found.');
        }
        return self::wrap([
            'status' => 200,
            'headers' => ['Content-Type' => $type, 'Cache-Control' => 'no-cache'],
            'body' => (string) file_get_contents($file),
        ]);
    }

    // ---- pages ----

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    private static function shell(string $title, string $main, string $script = ''): string
    {
        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
            . '<title>' . self::e($title) . '</title><link rel="stylesheet" href="/web/app.css"></head><body><main>'
            . $main . '</main>' . $script . '</body></html>';
    }

    private static function indexPage(): string
    {
        return self::shell('of-cors', '<h1>of-cors</h1>'
            . '<p>Serve a page with the CORS headers you choose. Enter its address. Nothing is fetched until you ask.</p>'
            . '<form action="/configure" method="post"><label for="url">Page address</label>'
            . '<input type="text" id="url" name="url" placeholder="host.example/page.html" autocomplete="off" spellcheck="false">'
            . '<button type="submit">Set up</button></form>'
            . '<p><a href="/warning">How it works, and what it costs</a></p>');
    }

    /** @param array<string,mixed> $query */
    private static function configurePage(array $query): string
    {
        $raw = $query['url'] ?? '';
        $target = is_string($raw) && $raw !== '' ? TargetUrl::parse($raw) : null;
        $head = '<h1>Set up</h1>';
        if ($target === null) {
            $head .= '<p id="target-error" role="alert">' . ($raw === '' || !is_string($raw)
                ? 'Enter a page address on the first page.' : 'That address is not a web address this site can use.') . '</p>';
            $url = '';
            $hostLabel = '';
        } else {
            $url = $target['scheme'] . '://' . $target['host'] . ($target['port'] !== null ? ':' . $target['port'] : '') . $target['path'];
            $hostLabel = $target['host'] . ($target['port'] !== null ? ':' . $target['port'] : '');
            $head .= '<p>This page will be downloaded from <strong id="target-host">' . self::e($hostLabel) . '</strong> by your browser.</p>';
        }

        $fields = '';
        foreach ([
            'Access-Control-Allow-Origin' => 'Allowed origins (https://site.example, or *)',
            'Access-Control-Allow-Methods' => 'Allowed methods',
            'Access-Control-Allow-Headers' => 'Allowed request headers',
            'Access-Control-Expose-Headers' => 'Exposed response headers',
            'Access-Control-Max-Age' => 'Max age (seconds)',
            'Access-Control-Allow-Credentials' => 'Allow credentials (true, or empty)',
        ] as $name => $label) {
            $v = $query[$name] ?? '';
            $fields .= '<label for="' . $name . '">' . self::e($label) . '</label>'
                . '<input type="text" id="' . $name . '" name="' . $name . '" value="' . self::e(is_string($v) ? $v : '') . '">';
        }
        $form = '<form id="serve-form" method="post" action="/configure" data-echo="https://' . self::e((string) Config::get('ECHO_HOST')) . '/serve" data-target="' . self::e($url) . '">'
            . '<input type="hidden" name="url" value="' . self::e($url) . '">'
            . $fields
            . '<label for="serve">Serve the page over</label><select id="serve" name="serve" required>'
            . '<option value="" selected>Choose…</option><option value="https">https</option></select>'
            . '<label><input type="checkbox" name="cache" value="1"' . (Config::get('CACHE_ENABLED') === true ? '' : ' disabled') . '> Also keep a copy at a link anyone can open (7 days)'
            . (Config::get('CACHE_ENABLED') === true ? '' : ' (the page cache is off)') . '</label>'
            . '<button type="submit">Download and serve</button></form>'
            . '<p id="probe-result" class="note" hidden></p>'
            . '<p><a href="/warning">How it works, and what it costs</a></p>';
        return self::shell('Set up', $head . $form, '<script type="module" src="/web/configure.js"></script>');
    }

    // ---- responses ----

    /** @return array{status:int,headers:array<string,string>,body:string} */
    private static function html(string $body, array $headers = []): array
    {
        return self::wrap(['status' => 200, 'headers' => $headers + ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store'], 'body' => $body]);
    }

    private static function text(int $status, string $body): array
    {
        return self::wrap(['status' => $status, 'headers' => ['Content-Type' => 'text/plain; charset=utf-8'], 'body' => $body]);
    }

    /**
     * Adds the app host's headers. The viewer brings its own CSP, which is stricter, so it is kept.
     * @param array{status:int,headers:array<string,string>,body:string} $r
     */
    private static function wrap(array $r): array
    {
        $echo = 'https://' . Config::get('ECHO_HOST');
        $r['headers'] += [
            'Content-Security-Policy' => "default-src 'none'; script-src 'self'; style-src 'self'; connect-src *; img-src 'self'; "
                . "form-action 'self' $echo; frame-ancestors 'none'; base-uri 'none'; object-src 'none'",
        ];
        $r['headers'] += [
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ];
        return $r;
    }
}
