<?php
declare(strict_types=1);

namespace OfCors\Tests;

use OfCors\App\AppHandler;
use OfCors\Config;
use OfCors\MemoryNonceStore;
use OfCors\Token;
use PHPUnit\Framework\TestCase;

final class AppTest extends TestCase
{
    private const APP = 'https://of-cors.koowee.org';
    private string $cfg = '';

    protected function setUp(): void
    {
        $this->cfg = tempnam(sys_get_temp_dir(), 'ofc');
        file_put_contents($this->cfg, "<?php return ['TOKEN_SECRET' => '" . bin2hex(random_bytes(16)) . "'];");
        Config::load($this->cfg);
        Token::useStore(new MemoryNonceStore());
    }

    protected function tearDown(): void
    {
        @unlink($this->cfg);
        Config::reset();
    }

    private function req(string $uri, array $query = [], array $headers = [], bool $https = true, string $method = 'GET', array $post = []): array
    {
        $server = ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $uri];
        if ($https) {
            $server['HTTPS'] = 'on';
        }
        foreach ($headers as $k => $v) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
        }
        return AppHandler::handle($server, $query, $post, 5000);
    }

    public function test_form_only_fills_never_fetches(): void
    {
        $r = $this->req('/configure', ['url' => 'device.local:8080/app/index.html']);
        $this->assertSame(200, $r['status']);
        $this->assertStringContainsString('value="https://device.local:8080/app/index.html"', $r['body']);
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc="\/web\/)/', $r['body'], 'no inline script, only our own files');
        $this->assertDoesNotMatchRegularExpression('/(src|href|action|data)="[^"]*device\.local/', $r['body'], 'the target is never a link the page loads');
        $this->assertStringNotContainsString('http-equiv="refresh"', $r['body']);
    }

    public function test_the_cache_box_is_never_ticked_by_a_query(): void
    {
        foreach ([[], ['cache' => '1'], ['cache' => 'on'], ['cache' => 'true', 'Cache' => 'checked'], ['checked' => '1']] as $extra) {
            $r = $this->req('/configure', ['url' => 'https://a.example/x'] + $extra);
            $this->assertMatchesRegularExpression('/<input[^>]*name="cache"[^>]*>/', $r['body']);
            $this->assertDoesNotMatchRegularExpression('/<input[^>]*name="cache"[^>]*checked/', $r['body'], json_encode($extra));
        }
    }

    public function test_the_form_shows_the_target_host_first(): void
    {
        $r = $this->req('/configure', ['url' => 'https://Device.Local:8443/a']);
        $this->assertMatchesRegularExpression('#id="target-host"[^>]*>device\.local:8443<#', $r['body']);
        $this->assertLessThan(strpos($r['body'], 'name="Access-Control-Allow-Origin"'), strpos($r['body'], 'id="target-host"'));
    }

    public function test_cors_settings_are_filled_from_the_query_and_escaped(): void
    {
        $r = $this->req('/configure', [
            'url' => 'https://a.example/', 'Access-Control-Allow-Origin' => 'https://b.example"><script>alert(1)</script>',
            'Access-Control-Max-Age' => '600', 'Set-Cookie' => 'x=y', 'body' => 'SECRETBODY',
        ]);
        $this->assertStringNotContainsString('<script>alert(1)', $r['body']);
        $this->assertStringContainsString('&quot;&gt;&lt;script&gt;', $r['body']);
        $this->assertStringContainsString('value="600"', $r['body']);
        $this->assertStringNotContainsString('Set-Cookie', $r['body'], 'only the six names are read');
        $this->assertStringNotContainsString('SECRETBODY', $r['body'], 'a body in a query is never used');
    }

    public function test_a_bad_target_shows_an_error_and_no_value(): void
    {
        foreach (['javascript:alert(1)', 'file:///x', '//a.example/x', 'https://user@a.example/'] as $u) {
            $r = $this->req('/configure', ['url' => $u]);
            $this->assertStringContainsString('id="target-error"', $r['body'], $u);
            $this->assertStringNotContainsString('value="' . $u, $r['body']);
        }
    }

    public function test_there_is_no_silent_default_for_how_the_page_is_served(): void
    {
        $r = $this->req('/configure', ['url' => 'https://a.example/']);
        $this->assertMatchesRegularExpression('#<select[^>]*name="serve"[^>]*>\s*<option value="" selected>#', $r['body']);
    }

    public function test_cookies_are_host_prefixed(): void
    {
        foreach (['/', '/configure', '/warning', '/token', '/view/' . str_repeat('a', 26), '/nope', '/web/probe.js'] as $uri) {
            $r = $this->req($uri);
            foreach ($r['headers'] as $name => $value) {
                if (strtolower($name) === 'set-cookie') {
                    $this->assertStringStartsWith('__Host-', $value, $uri);
                }
            }
        }
        $this->addToAssertionCount(1);
    }

    public function test_headers(): void
    {
        foreach (['/', '/configure', '/warning', '/token', '/view/' . str_repeat('a', 26), '/nope', '/web/probe.js'] as $uri) {
            $r = $this->req($uri);
            $this->assertSame('same-origin', $r['headers']['Cross-Origin-Opener-Policy'] ?? null, $uri);
            $this->assertStringContainsString("frame-ancestors 'none'", $r['headers']['Content-Security-Policy'] ?? '', $uri);
            $this->assertSame('nosniff', $r['headers']['X-Content-Type-Options'] ?? null, $uri);
            $this->assertSame($uri === '/configure' ? 'strict-origin-when-cross-origin' : 'no-referrer', $r['headers']['Referrer-Policy'] ?? null, $uri);
        }
    }

    public function test_page_csp_allows_posting_only_to_the_echo_host_and_itself(): void
    {
        $csp = $this->req('/configure', ['url' => 'https://a.example/'])['headers']['Content-Security-Policy'];
        $this->assertStringContainsString("form-action 'self' https://of-cors-echo.koowee.org", $csp);
        $this->assertStringContainsString("script-src 'self'", $csp);
        $this->assertStringNotContainsString('unsafe-inline', $csp);
        $this->assertStringNotContainsString('unsafe-eval', $csp);
        $this->assertStringContainsString("base-uri 'none'", $csp);
    }

    public function test_refuses_http_for_configure_and_signin(): void
    {
        $this->assertSame(403, $this->req('/configure', ['url' => 'https://a.example/'], [], false)['status']);
        $this->assertSame(403, $this->req('/signin', [], [], false, 'POST')['status']);
        $this->assertSame(403, $this->req('/token', [], [], false)['status']);
        $this->assertSame(403, $this->req('/view/' . str_repeat('a', 26), [], [], false)['status']);
        foreach (['', 'off'] as $off) {
            $r = AppHandler::handle(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/configure', 'HTTPS' => $off], [], [], 5000);
            $this->assertSame(403, $r['status'], "HTTPS=$off");
        }
    }

    public function test_the_root_page_over_http_redirects_to_https(): void
    {
        $r = $this->req('/', [], [], false);
        $this->assertSame(301, $r['status']);
        $this->assertSame('https://of-cors.koowee.org/', $r['headers']['Location']);
    }

    public function test_refuses_origin_null_on_token(): void
    {
        $this->assertSame(403, $this->req('/token', [], ['Origin' => 'null'])['status']);
        $this->assertSame(403, $this->req('/token', [], ['Origin' => 'https://evil.example'])['status']);
        $this->assertSame(403, $this->req('/token', [], ['Origin' => 'https://of-cors-echo.koowee.org'])['status']);
        $this->assertSame(403, $this->req('/token', [], ['Sec-Fetch-Site' => 'cross-site'])['status']);
        $this->assertSame(403, $this->req('/token', [], ['Sec-Fetch-Site' => 'same-site'])['status']);
        $this->assertSame(200, $this->req('/token', [], ['Origin' => self::APP, 'Sec-Fetch-Site' => 'same-origin'])['status']);
        $this->assertSame(200, $this->req('/token')['status'], 'a same-origin GET may carry no Origin');
    }

    public function test_token_is_fresh_json_bound_to_the_echo_host(): void
    {
        $a = json_decode($this->req('/token')['body'], true);
        $b = json_decode($this->req('/token')['body'], true);
        $this->assertNotSame($a['token'], $b['token']);
        $this->assertTrue(Token::verify($a['token'], 'of-cors-echo.koowee.org', 5000));
        $this->assertFalse(Token::verify($b['token'], 'of-cors.koowee.org', 5000), 'not valid for the app host');
        $r = $this->req('/token');
        $this->assertSame('no-store', $r['headers']['Cache-Control']);
        $this->assertSame('application/json', $r['headers']['Content-Type']);
    }

    public function test_token_route_takes_get_only(): void
    {
        $this->assertSame(405, $this->req('/token', [], [], true, 'POST')['status']);
    }

    public function test_warning_names_each_cost(): void
    {
        $r = $this->req('/warning');
        $this->assertSame(200, $r['status']);
        $text = strtolower(html_entity_decode(strip_tags($r['body'])));
        foreach ([
            'no stored data', 'origin: null', 'never null for a cookie api', 'no service workers',
            'same domain as other sites', 'can make the site unreachable', 'send a typed key to its own server',
            'old browsers', 'http mode sends text in the clear',
        ] as $phrase) {
            $this->assertStringContainsString($phrase, $text, "the warning lacks: $phrase");
        }
    }

    public function test_view_route_uses_the_viewer(): void
    {
        $r = $this->req('/view/' . str_repeat('a', 26));
        $this->assertSame(200, $r['status']);
        $this->assertStringContainsString('<iframe sandbox="allow-scripts allow-forms allow-popups"', $r['body']);
        $this->assertStringContainsString("frame-src https://of-cors-cache.koowee.org", $r['headers']['Content-Security-Policy']);
        $this->assertSame(404, $this->req('/view/short')['status']);
        $this->assertSame(404, $this->req('/view/' . str_repeat('a', 26) . '/')['status']);
    }

    public function test_static_files_are_a_fixed_list(): void
    {
        $js = $this->req('/web/probe.js');
        $this->assertSame(200, $js['status']);
        $this->assertSame('text/javascript; charset=utf-8', $js['headers']['Content-Type']);
        $this->assertSame(200, $this->req('/web/viewer.css')['status']);
        foreach (['/web/../src/Config.php', '/web/nope.js', '/web/', '/web/probe.js/x', '/web/%2e%2e/src/Config.php', '/web/warning.html', '/web/.htaccess', '/web/probe.js%00'] as $uri) {
            $this->assertSame(404, $this->req($uri)['status'], $uri);
        }
    }

    public function test_unknown_routes_and_methods(): void
    {
        $this->assertSame(404, $this->req('/nope')['status']);
        $this->assertSame(404, $this->req('/index.php')['status']);
        $this->assertSame(405, $this->req('/', [], [], true, 'POST')['status']);
        $this->assertSame(405, $this->req('/configure', ['url' => 'https://a.example'], [], true, 'DELETE')['status']);
    }

    public function test_signin_is_not_connected_and_says_so(): void
    {
        $r = $this->req('/signin', [], ['Origin' => self::APP], true, 'POST');
        $this->assertSame(501, $r['status']);
        $this->assertSame(403, $this->req('/signin', [], ['Origin' => 'null'], true, 'POST')['status']);
        $this->assertSame(403, $this->req('/signin', [], [], true, 'POST')['status'], 'a POST with no Origin is refused');
    }

    public function test_root_page_has_a_url_box_and_nothing_to_load(): void
    {
        $r = $this->req('/');
        $this->assertStringContainsString('name="url"', $r['body']);
        $this->assertStringContainsString('action="/configure"', $r['body']);
        $this->assertStringContainsString('method="post"', $r['body']);
        $this->assertStringNotContainsString('method="get"', $r['body'], 'a GET form would put the address in a log');
        $this->assertStringContainsString('href="/warning"', $r['body']);
        $this->assertStringNotContainsString('<script', $r['body']);
    }

    public function test_the_configure_page_lets_the_echo_host_see_the_app_origin(): void
    {
        // A form POST sent under Referrer-Policy no-referrer (or same-origin) carries "Origin: null",
        // and the echo host refuses that. This page is the one that posts, so it uses a policy that keeps the origin.
        $r = $this->req('/configure', ['url' => 'https://a.example/']);
        $this->assertSame('strict-origin-when-cross-origin', $r['headers']['Referrer-Policy']);
        foreach (['/', '/warning', '/token', '/view/' . str_repeat('a', 26)] as $uri) {
            $this->assertSame('no-referrer', $this->req($uri)['headers']['Referrer-Policy'], $uri);
        }
    }

    public function test_the_home_form_posts_so_the_address_stays_out_of_logs(): void
    {
        $r = $this->req('/configure', [], [], true, 'POST', ['url' => 'device.local:8080/app/index.html']);
        $this->assertSame(200, $r['status']);
        $this->assertStringContainsString('data-target="https://device.local:8080/app/index.html"', $r['body']);
        $this->assertSame('strict-origin-when-cross-origin', $r['headers']['Referrer-Policy']);
        $this->assertSame('no-store', $r['headers']['Cache-Control']);
        // A link with ?url= still fills the form (recorded in the design), and a POST to any other page is refused.
        $this->assertStringContainsString('data-target="https://a.example/"', $this->req('/configure', ['url' => 'a.example/'])['body']);
        $this->assertSame(405, $this->req('/', [], [], true, 'POST', ['url' => 'a.example'])['status']);
        $this->assertSame(405, $this->req('/warning', [], [], true, 'POST')['status']);
    }

    public function test_the_serve_form_never_falls_back_to_a_get(): void
    {
        // If configure.js fails to load, the browser submits the form itself. A GET would put the target and every CORS field in a log.
        $body = $this->req('/configure', ['url' => 'https://a.example/'])['body'];
        $this->assertSame(1, preg_match('#<form id="serve-form"[^>]*>#', $body, $m));
        $this->assertStringContainsString('method="post"', $m[0]);
        $this->assertStringContainsString('action="/configure"', $m[0]);
        $this->assertStringNotContainsString('method="get"', $body);
    }
}

