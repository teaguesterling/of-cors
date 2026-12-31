<?php
declare(strict_types=1);

namespace OfCors\Tests\Cache;

use OfCors\Cache\CacheHandler;
use OfCors\Cache\MemoryPageStore;
use OfCors\Cache\Navigation;
use OfCors\Cache\PageStore;
use OfCors\Respond;
use PHPUnit\Framework\TestCase;

final class CacheHostTest extends TestCase
{
    private PageStore $store;
    private string $htmlId;
    private string $jsonId;
    private string $svgId;

    protected function setUp(): void
    {
        $this->store = new MemoryPageStore(fn () => 1000, null);
        $this->htmlId = $this->store->put('a', 'text/html', '<h1>page</h1>');
        $this->jsonId = $this->store->put('a', 'application/json', '{"k":1}');
        $this->svgId = $this->store->put('a', 'image/svg+xml', '<svg xmlns="http://www.w3.org/2000/svg"><script>1</script></svg>');
    }

    private function get(string $uri, array $headers = [], string $method = 'GET', ?PageStore $store = null, bool $enabled = true): array
    {
        $server = ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $uri];
        foreach ($headers as $k => $v) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
        }
        return CacheHandler::handle($server, $store ?? $this->store, $enabled);
    }

    private function assertSafe(array $r, string $why = ''): void
    {
        foreach (Respond::safeHeaders() as $name => $value) {
            $this->assertSame($value, $r['headers'][$name] ?? null, "$name $why");
        }
    }

    public function test_path_rule(): void
    {
        $ok = $this->get("/p/{$this->htmlId}");
        $this->assertSame(200, $ok['status']);
        $this->assertSame('<h1>page</h1>', $ok['body']);
        $this->assertSafe($ok);

        $this->assertSame(200, $this->get("/p/{$this->htmlId}?x=1")['status'], 'a query string is ignored');

        $bad = [
            "/p/{$this->htmlId}/", '/p/' . strtoupper($this->htmlId), '/p/' . substr($this->htmlId, 0, 25),
            "/p/{$this->htmlId}a", '/', '/p/', '/index.php', '/p', "//p/{$this->htmlId}", "/x/p/{$this->htmlId}",
            "/p/{$this->htmlId}%2f", '/p/' . str_repeat('a', 26), "/p/{$this->htmlId}.html", '/p/../p/' . $this->htmlId,
        ];
        foreach ($bad as $uri) {
            $r = $this->get($uri);
            $this->assertSame(404, $r['status'], $uri);
            $this->assertSame('Not found.', $r['body'], $uri);
            $this->assertSafe($r, $uri);
        }
    }

    public function test_the_404_text_is_the_same_for_a_missing_page_and_a_bad_path(): void
    {
        $missing = $this->get('/p/' . str_repeat('a', 26));
        $bad = $this->get('/nope');
        $this->assertSame($missing['body'], $bad['body']);
        $this->assertSame($missing['status'], $bad['status']);
    }

    public function test_same_url_three_answers(): void
    {
        $uri = "/p/{$this->htmlId}";
        $doc = $this->get($uri, ['Sec-Fetch-Dest' => 'document', 'Sec-Fetch-Mode' => 'navigate', 'Accept' => 'text/html']);
        $this->assertSame(302, $doc['status']);
        $this->assertSame("https://of-cors.koowee.org/view/{$this->htmlId}", $doc['headers']['Location']);
        $this->assertSafe($doc);
        $this->assertSame('', $doc['body']);

        foreach (['iframe', 'empty'] as $dest) {
            $r = $this->get($uri, ['Sec-Fetch-Dest' => $dest]);
            $this->assertSame(200, $r['status'], $dest);
            $this->assertSame('<h1>page</h1>', $r['body'], $dest);
            $this->assertSame('text/html; charset=utf-8', $r['headers']['Content-Type']);
        }
    }

    public function test_other_fetch_destinations_get_raw_bytes(): void
    {
        foreach (['script', 'image', 'style', 'frame', 'embed', 'object', 'worker', 'sharedworker', 'serviceworker', 'unknown', ''] as $dest) {
            $this->assertSame(200, $this->get("/p/{$this->htmlId}", ['Sec-Fetch-Dest' => $dest])['status'], $dest);
        }
    }

    public function test_old_browser_fallback(): void
    {
        $uri = "/p/{$this->htmlId}";
        $this->assertSame(302, $this->get($uri, ['Accept' => 'text/html,application/xhtml+xml'])['status']);
        $this->assertSame(200, $this->get($uri, ['Accept' => '*/*'])['status']);
        $this->assertSame(200, $this->get($uri, ['Accept' => 'text/html', 'Origin' => 'null'])['status'], 'an Origin header means a data fetch');
        $this->assertSame(200, $this->get($uri, ['Accept' => 'text/html', 'Origin' => 'https://a.example'])['status']);
        $this->assertSame(200, $this->get($uri)['status'], 'no Accept at all');
    }

    public function test_a_fetch_metadata_browser_ignores_the_accept_fallback(): void
    {
        $r = $this->get("/p/{$this->htmlId}", ['Sec-Fetch-Mode' => 'cors', 'Accept' => 'text/html']);
        $this->assertSame(200, $r['status']);
    }

    public function test_data_class_never_redirected(): void
    {
        foreach ([['Sec-Fetch-Dest' => 'document'], ['Accept' => 'text/html'], ['Sec-Fetch-Dest' => 'document', 'Accept' => 'text/html']] as $h) {
            $r = $this->get("/p/{$this->jsonId}", $h);
            $this->assertSame(200, $r['status']);
            $this->assertSame('{"k":1}', $r['body']);
            $this->assertSame('application/json', $r['headers']['Content-Type']);
        }
    }

    public function test_svg_with_script_redirects_on_navigation(): void
    {
        $r = $this->get("/p/{$this->svgId}", ['Sec-Fetch-Dest' => 'document']);
        $this->assertSame(302, $r['status']);
        $this->assertSame('image/svg+xml', $this->get("/p/{$this->svgId}", ['Sec-Fetch-Dest' => 'iframe'])['headers']['Content-Type']);
    }

    public function test_the_type_comes_from_the_store_not_the_url(): void
    {
        $r = $this->get("/p/{$this->jsonId}?type=text/html&t=.html", ['Accept' => 'text/html']);
        $this->assertSame('application/json', $r['headers']['Content-Type']);
    }

    public function test_raw_answer_headers(): void
    {
        $r = $this->get("/p/{$this->htmlId}", ['Sec-Fetch-Dest' => 'iframe']);
        $this->assertSame('noindex', $r['headers']['X-Robots-Tag']);
        $this->assertSame('no-store', $r['headers']['Cache-Control']);
        $this->assertSame('Sec-Fetch-Dest, Sec-Fetch-Mode, Accept, Origin', $r['headers']['Vary']);
        $this->assertArrayNotHasKey('Access-Control-Allow-Origin', $r['headers'], 'the cache host adds no CORS header of its own');
    }

    public function test_header_on_404_405_500_head_options_redirect(): void
    {
        $id = $this->htmlId;
        $cases = [
            'missing' => $this->get('/p/' . str_repeat('a', 26)),
            'bad path' => $this->get('/x'),
            'post' => $this->get("/p/$id", [], 'POST'),
            'put' => $this->get("/p/$id", [], 'PUT'),
            'delete' => $this->get("/p/$id", [], 'DELETE'),
            'options' => $this->get("/p/$id", [], 'OPTIONS'),
            'head' => $this->get("/p/$id", [], 'HEAD'),
            'head nav' => $this->get("/p/$id", ['Sec-Fetch-Dest' => 'document'], 'HEAD'),
            'redirect' => $this->get("/p/$id", ['Sec-Fetch-Dest' => 'document']),
            'store error' => $this->get("/p/$id", [], 'GET', new ThrowingStore()),
        ];
        foreach ($cases as $name => $r) {
            $this->assertSafe($r, $name);
        }
        $this->assertSame(405, $cases['post']['status']);
        $this->assertSame(405, $cases['options']['status']);
        $this->assertSame('GET, HEAD', $cases['post']['headers']['Allow']);
        $this->assertSame(500, $cases['store error']['status']);
        $this->assertSame('Error.', $cases['store error']['body']);
        $this->assertSame(200, $cases['head']['status']);
        $this->assertSame('', $cases['head']['body']);
        $this->assertSame(302, $cases['head nav']['status']);
    }

    public function test_no_cookie_set_or_read(): void
    {
        $plain = $this->get("/p/{$this->htmlId}");
        $withCookie = $this->get("/p/{$this->htmlId}", ['Cookie' => 'session=abc']);
        $this->assertSame($plain, $withCookie, 'a Cookie header changes nothing');
        foreach ([$plain, $this->get('/x'), $this->get("/p/{$this->htmlId}", [], 'POST')] as $r) {
            foreach (array_keys($r['headers']) as $name) {
                $this->assertNotSame('set-cookie', strtolower($name));
            }
        }
    }

    public function test_cache_disabled_returns_404_with_header(): void
    {
        foreach (["/p/{$this->htmlId}", '/', '/p/' . str_repeat('a', 26)] as $uri) {
            $r = $this->get($uri, [], 'GET', null, false);
            $this->assertSame(404, $r['status'], $uri);
            $this->assertSame('Not found.', $r['body']);
            $this->assertSafe($r);
        }
    }

    public function test_navigation_is_a_function_of_the_headers_alone(): void
    {
        $this->assertTrue(Navigation::isNavigation(['sec-fetch-dest' => 'document']));
        $this->assertTrue(Navigation::isNavigation(['sec-fetch-dest' => 'Document']));
        $this->assertFalse(Navigation::isNavigation(['sec-fetch-dest' => 'iframe']));
        $this->assertFalse(Navigation::isNavigation(['sec-fetch-dest' => 'empty', 'accept' => 'text/html']));
        $this->assertTrue(Navigation::isNavigation(['accept' => 'text/html']));
        $this->assertFalse(Navigation::isNavigation(['accept' => 'text/html', 'origin' => 'null']));
        $this->assertFalse(Navigation::isNavigation(['accept' => 'application/json']));
        $this->assertFalse(Navigation::isNavigation([]));
    }

    public function test_injected_php_warning_still_has_header(): void
    {
        $port = random_int(20000, 40000);
        $script = dirname(__DIR__) . '/fixtures/warning_before_send.php';
        $proc = proc_open(
            ['php', '-d', 'display_errors=1', '-d', 'error_reporting=-1', '-S', "127.0.0.1:$port", $script],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        $this->assertIsResource($proc);
        try {
            $body = false;
            for ($i = 0; $i < 50 && $body === false; $i++) {
                usleep(100000);
                $body = @file_get_contents("http://127.0.0.1:$port/", false, stream_context_create(['http' => ['ignore_errors' => true]]));
            }
            $this->assertSame('Error.', $body, 'the warning text did not reach the body');
            $headers = $http_response_header ?? [];
            $this->assertContains('Content-Security-Policy: sandbox allow-scripts allow-forms allow-popups', $headers);
            $this->assertContains('X-Content-Type-Options: nosniff', $headers);
            $this->assertContains('Referrer-Policy: no-referrer', $headers);
            $this->assertStringContainsString('500', $headers[0]);
        } finally {
            proc_terminate($proc);
            proc_close($proc);
        }
    }

    public function test_a_stored_type_off_the_lists_is_refused_not_served_without_a_type(): void
    {
        // A record another writer left in the store, with a type put() would have refused.
        $store = new class(fn () => 1000, null) extends \OfCors\Cache\BasePageStore {
            public array $pages = [];
            protected function write(string $id, array $meta, string $body): void { $this->pages[$id] = ['meta' => $meta, 'body' => $body]; }
            protected function read(string $id): ?array { return $this->pages[$id] ?? null; }
            protected function remove(string $id): bool { unset($this->pages[$id]); return true; }
            public function plant(string $id, string $type): void
            {
                $this->pages[$id] = ['meta' => ['owner' => 'a', 'type' => $type, 'created' => 1000, 'expires' => 1000 + 86400, 'size' => 1, 'taken_down' => false], 'body' => 'x'];
            }
        };
        $id = 'abcdefghijklmnopqrstuvwxyz';
        $store->plant($id, 'application/pdf');
        $r = CacheHandler::handle(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => "/p/$id"], $store, true);
        $this->assertNotSame(200, $r['status']);
        $this->assertArrayNotHasKey('Content-Type', array_filter($r['headers'], fn ($v) => $v === ''), 'no empty Content-Type');
        $this->assertNotSame('', $r['headers']['Content-Type'] ?? 'text/plain; charset=utf-8');
        $this->assertSafe($r, 'refused type');
        $this->assertSame('noindex', $r['headers']['X-Robots-Tag']);
    }

    public function test_the_front_controllers_own_500_is_noindex_too(): void
    {
        $dir = sys_get_temp_dir() . '/ofc-cache-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $cfg = $dir . '/config.php';
        // CACHE_ENABLED on and a relay URL the client refuses: the front controller's catch answers.
        file_put_contents($cfg, '<?php return ' . var_export(['CACHE_ENABLED' => true, 'UTOTE_URL' => 'ftp://relay.example', 'UTOTE_NS' => 'a/b/c', 'UTOTE_TOKEN' => 't', 'APP_HOST' => 'of-cors.koowee.org'], true) . ';');
        $router = dirname(__DIR__) . '/fixtures/cache_router.php';
        $port = random_int(20000, 40000);
        $proc = proc_open(['php', '-d', 'display_errors=0', '-S', "127.0.0.1:$port", $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['OF_CORS_TEST_CONFIG' => $cfg, 'PATH' => (string) getenv('PATH')]);
        $this->assertIsResource($proc);
        try {
            $body = false;
            for ($i = 0; $i < 50 && $body === false; $i++) {
                usleep(100000);
                $body = @file_get_contents("http://127.0.0.1:$port/p/abcdefghijklmnopqrstuvwxyz", false, stream_context_create(['http' => ['ignore_errors' => true]]));
            }
            $headers = $http_response_header ?? [];
            $this->assertStringContainsString('500', $headers[0] ?? '');
            $this->assertContains('X-Robots-Tag: noindex', $headers);
            $this->assertContains('Cache-Control: no-store', $headers);
            $this->assertContains('Content-Security-Policy: sandbox allow-scripts allow-forms allow-popups', $headers);
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            @unlink($cfg);
            @rmdir($dir);
        }
    }

    public function test_a_php_fatal_in_the_cache_host_still_carries_every_header(): void
    {
        // A stub relay answers with a body bigger than the memory limit, so the real front controller dies in a fatal after its headers are set.
        $big = sys_get_temp_dir() . '/ofc-big-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($big, '<?php header("Content-Type: application/json"); echo str_repeat("x", 12 * 1024 * 1024);');
        $relayPort = random_int(20000, 30000);
        $cachePort = $relayPort + 1;
        $cfg = sys_get_temp_dir() . '/ofc-fatal-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($cfg, '<?php return ' . var_export(['CACHE_ENABLED' => true, 'UTOTE_URL' => "http://127.0.0.1:$relayPort", 'UTOTE_NS' => 'a/b/c', 'UTOTE_TOKEN' => 't', 'APP_HOST' => 'of-cors.koowee.org'], true) . ';');
        $quiet = [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
        $relay = proc_open(['php', '-d', 'memory_limit=256M', '-S', "127.0.0.1:$relayPort", $big], $quiet, $p1);
        $cache = proc_open(['php', '-d', 'memory_limit=8M', '-d', 'display_errors=1', '-S', "127.0.0.1:$cachePort", dirname(__DIR__) . '/fixtures/cache_router.php'], $quiet, $p2, null, ['OF_CORS_TEST_CONFIG' => $cfg, 'PATH' => (string) getenv('PATH')]);
        $this->assertIsResource($relay);
        $this->assertIsResource($cache);
        try {
            $body = false;
            for ($i = 0; $i < 50 && $body === false; $i++) {
                usleep(100000);
                $body = @file_get_contents("http://127.0.0.1:$cachePort/p/abcdefghijklmnopqrstuvwxyz", false, stream_context_create(['http' => ['ignore_errors' => true]]));
            }
            $headers = $http_response_header ?? [];
            $this->assertStringContainsString('Allowed memory size', (string) $body, 'the request did die in a PHP fatal (display_errors shows it)');
            $this->assertContains('Content-Security-Policy: sandbox allow-scripts allow-forms allow-popups', $headers);
            $this->assertContains('X-Content-Type-Options: nosniff', $headers);
            $this->assertContains('Referrer-Policy: no-referrer', $headers);
            $this->assertContains('X-Robots-Tag: noindex', $headers);
            $this->assertContains('Cache-Control: no-store', $headers);
        } finally {
            foreach ([$relay, $cache] as $proc) {
                proc_terminate($proc);
                proc_close($proc);
            }
            @unlink($big);
            @unlink($cfg);
        }
    }
}

