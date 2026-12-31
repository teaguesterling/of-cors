<?php
declare(strict_types=1);

namespace OfCors\Tests;

use OfCors\Config;
use OfCors\EchoHandler;
use OfCors\MemoryNonceStore;
use OfCors\Respond;
use OfCors\Token;
use PHPUnit\Framework\TestCase;

final class EchoTest extends TestCase
{
    private const APP = 'https://of-cors.koowee.org';
    private const ECHO_HOST = 'of-cors-echo.koowee.org';
    private const CACHE = 'https://of-cors-cache.koowee.org';
    private const NOW = 5000;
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

    /** @param array<string,mixed> $post */
    private function call(array $post, ?string $origin = self::APP, string $method = 'POST'): array
    {
        $server = ['REQUEST_METHOD' => $method];
        if ($origin !== null) {
            $server['HTTP_ORIGIN'] = $origin;
        }
        return EchoHandler::handle($server, $post, self::NOW);
    }

    private function good(array $extra = []): array
    {
        return $extra + [
            'token' => Token::mint(self::ECHO_HOST, self::NOW),
            'body' => '<p>hello</p>',
            'cors' => ['Access-Control-Allow-Origin' => 'https://b.example'],
        ];
    }

    private function assertSafe(array $r): void
    {
        $this->assertSame(Respond::safeHeaders()['Content-Security-Policy'], $r['headers']['Content-Security-Policy'] ?? null);
        $this->assertSame('nosniff', $r['headers']['X-Content-Type-Options'] ?? null);
        $this->assertSame('no-referrer', $r['headers']['Referrer-Policy'] ?? null);
    }

    public function test_safe_headers_are_exactly_the_three(): void
    {
        $this->assertSame([
            'Content-Security-Policy' => 'sandbox allow-scripts allow-forms allow-popups',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ], Respond::safeHeaders());
        $csp = Respond::safeHeaders()['Content-Security-Policy'];
        foreach (['allow-same-origin', 'allow-top-navigation', 'allow-modals', 'allow-downloads', 'allow-popups-to-escape-sandbox'] as $bad) {
            $this->assertStringNotContainsString($bad, $csp);
        }
    }

    public function test_echo_always_200_with_sandbox_header(): void
    {
        $r = $this->call($this->good());
        $this->assertSame(200, $r['status']);
        $this->assertSame('<p>hello</p>', $r['body']);
        $this->assertSafe($r);
        $this->assertSame('https://b.example', $r['headers']['Access-Control-Allow-Origin']);
    }

    public function test_echo_refuses_without_token(): void
    {
        $post = $this->good();
        unset($post['token']);
        $r = $this->call($post);
        $this->assertSame(403, $r['status']);
        $this->assertSafe($r);
        $this->assertStringNotContainsString('hello', $r['body']);
    }

    public function test_echo_refuses_a_used_token(): void
    {
        $post = $this->good();
        $this->assertSame(200, $this->call($post)['status']);
        $this->assertSame(403, $this->call($post)['status']);
    }

    public function test_echo_refuses_origin_null(): void
    {
        $r = $this->call($this->good(), 'null');
        $this->assertSame(403, $r['status']);
        $this->assertSafe($r);
    }

    public function test_echo_refuses_cache_host_origin(): void
    {
        $this->assertSame(403, $this->call($this->good(), self::CACHE)['status']);
    }

    public function test_echo_refuses_missing_and_look_alike_origin(): void
    {
        foreach ([null, 'https://of-cors.koowee.org.evil.example', 'http://of-cors.koowee.org', 'https://of-cors.koowee.org/', 'HTTPS://of-cors.koowee.org'] as $o) {
            $this->assertSame(403, $this->call($this->good(), $o)['status'], (string) $o);
        }
    }

    public function test_a_refused_origin_does_not_burn_the_token(): void
    {
        $post = $this->good();
        $this->assertSame(403, $this->call($post, 'null')['status']);
        $this->assertSame(200, $this->call($post)['status']);
    }

    public function test_echo_refuses_get(): void
    {
        $r = $this->call($this->good(), self::APP, 'GET');
        $this->assertSame(405, $r['status']);
        $this->assertSafe($r);
    }

    public function test_echo_refuses_a_token_for_another_host(): void
    {
        $post = $this->good(['token' => Token::mint('other.example', self::NOW)]);
        $this->assertSame(403, $this->call($post)['status']);
    }

    public function test_bad_cors_header_gives_400_and_no_body(): void
    {
        $r = $this->call($this->good(['cors' => ['Set-Cookie' => 'a=b']]));
        $this->assertSame(400, $r['status']);
        $this->assertSafe($r);
        $this->assertArrayNotHasKey('Set-Cookie', $r['headers']);
        $this->assertStringNotContainsString('hello', $r['body']);
    }

    public function test_echo_sets_no_cookie(): void
    {
        foreach ([$this->call($this->good()), $this->call([]), $this->call($this->good(), 'null')] as $r) {
            foreach (array_keys($r['headers']) as $name) {
                $this->assertNotSame('set-cookie', strtolower($name));
            }
        }
    }

    public function test_php_tags_are_returned_unchanged_and_not_run(): void
    {
        $body = '<?php echo 1; ?>';
        $r = $this->call($this->good(['body' => $body]));
        $this->assertSame($body, $r['body']);
    }

    public function test_base_is_inserted_only_when_asked(): void
    {
        $plain = $this->call($this->good(['body' => '<html><head></head></html>']));
        $this->assertStringNotContainsString('<base', $plain['body']);
        $with = $this->call($this->good(['body' => '<html><head></head></html>', 'base' => 'https://a.example/app/']));
        $this->assertStringContainsString('<head><base href="https://a.example/app/">', $with['body']);
    }

    public function test_bad_base_is_refused(): void
    {
        $this->assertSame(400, $this->call($this->good(['base' => 'javascript:alert(1)']))['status']);
    }

    public function test_content_type_defaults_to_html(): void
    {
        $this->assertSame('text/html; charset=utf-8', $this->call($this->good())['headers']['Content-Type']);
    }

    public function test_user_may_choose_a_type_from_the_lists(): void
    {
        $this->assertSame('text/javascript; charset=utf-8', $this->call($this->good(['type' => 'text/javascript']))['headers']['Content-Type']);
        $this->assertSame('application/json', $this->call($this->good(['type' => 'Application/JSON; charset=x']))['headers']['Content-Type']);
        $this->assertSame('image/svg+xml', $this->call($this->good(['type' => 'image/svg+xml']))['headers']['Content-Type']);
    }

    public function test_a_type_off_the_lists_is_refused_and_does_not_burn_the_token(): void
    {
        $post = $this->good(['type' => 'application/pdf']);
        $this->assertSame(400, $this->call($post)['status']);
        $post['type'] = 'text/plain';
        $this->assertSame(200, $this->call($post)['status'], 'the same token still works');
        foreach (["text/html\r\nSet-Cookie: a=b", ['x']] as $bad) {
            $this->assertSame(400, $this->call($this->good(['type' => $bad]))['status']);
        }
    }

    public function test_base_is_only_inserted_into_html_class_types(): void
    {
        $r = $this->call($this->good(['body' => '{"a":1}', 'type' => 'application/json', 'base' => 'https://a.example/']));
        $this->assertSame('{"a":1}', $r['body']);
    }

    public function test_non_string_fields_are_refused(): void
    {
        $this->assertSame(400, $this->call($this->good(['body' => ['x']]))['status']);
        $this->assertSame(403, $this->call($this->good(['token' => ['x']]))['status']);
    }

    public function test_base_must_use_the_target_grammar(): void
    {
        foreach (['https://user@a.example/', 'https://user:pw@a.example/', 'https://a.example\\@b.example/', "https://a.example/\x00",
                  'a.example/', '//a.example/', 'ftp://a.example/', 'https://a..example/', 'https://0x7f.1/', 'https://2130706433/'] as $bad) {
            $this->assertSame(400, $this->call($this->good(['base' => $bad]))['status'], $bad);
        }
        $this->assertSame(200, $this->call($this->good(['body' => '<html><head></head></html>', 'base' => 'http://device.local:8080/app/']))['status']);
    }

    public function test_a_400_does_not_burn_the_token(): void
    {
        // A field the token check does not look at. Red only if a refusal uses the token up.
        $post = $this->good(['cors' => ['Set-Cookie' => 'a=b']]);
        $this->assertSame(400, $this->call($post)['status']);
        $post['cors'] = ['Access-Control-Allow-Origin' => 'https://b.example'];
        $this->assertSame(200, $this->call($post)['status'], 'the same token still works');
        $this->assertSame(403, $this->call($post)['status'], 'and works once');
    }

    public function test_a_refused_base_does_not_burn_the_token(): void
    {
        // The base is the last check before the token is used up. Red if consume() moves above it.
        $post = $this->good(['base' => 'https://user@a.example/']);
        $this->assertSame(400, $this->call($post)['status']);
        $post['base'] = 'https://a.example/';
        $this->assertSame(200, $this->call($post)['status'], 'the same token still works after a refused base');
        $this->assertSame(403, $this->call($post)['status'], 'and works once');
    }

    public function test_the_database_is_not_touched_until_everything_else_has_passed(): void
    {
        Token::useStore(new class implements \OfCors\NonceStore {
            public function consume(string $nonce, int $expires): bool { throw new \RuntimeException('database down'); }
        });
        $this->assertSame(405, $this->call($this->good(), self::APP, 'GET')['status']);
        $this->assertSame(403, $this->call($this->good(), 'null')['status']);
        $this->assertSame(403, $this->call(['token' => 'junk', 'body' => 'x'])['status']);
        $this->assertSame(400, $this->call($this->good(['cors' => ['Set-Cookie' => 'a']]))['status']);
        $this->assertSame(400, $this->call($this->good(['type' => 'application/pdf']))['status']);
        $this->expectException(\RuntimeException::class);   // only a request that passed every check reaches the store
        $this->call($this->good());
    }

    public function test_unsigned_or_replayed_or_foreign_requests_never_reach_the_html_parser(): void
    {
        $calls = 0;
        $spy = function (string $html, string $base) use (&$calls): string { $calls++; return $html; };
        $good = $this->good(['body' => '<html><head></head></html>', 'base' => 'https://a.example/']);
        $run = fn (array $post, ?string $origin = self::APP, string $method = 'POST') =>
            EchoHandler::handle(['REQUEST_METHOD' => $method] + ($origin !== null ? ['HTTP_ORIGIN' => $origin] : []), $post, self::NOW, $spy);

        $unsigned = $good;
        $unsigned['token'] = 'junk';
        // Control first: the seam is wired and a good request reaches it. Without it, the cases below pass for nothing.
        $this->assertSame(200, EchoHandler::handle(['REQUEST_METHOD' => 'POST', 'HTTP_ORIGIN' => self::APP], $this->good(['body' => '<html><head></head></html>', 'base' => 'https://a.example/']), self::NOW, $spy)['status'], 'the parser seam is not wired');
        $this->assertSame(1, $calls, 'the parser seam is not wired');
        $calls = 0;
        $this->assertSame(403, $run($unsigned)['status']);
        $this->assertSame(403, $run($good, 'null')['status']);
        $this->assertSame(403, $run($good, null)['status']);
        $this->assertSame(405, $run($good, self::APP, 'GET')['status']);
        $other = $good;
        $other['token'] = Token::mint('other.example', self::NOW);
        $this->assertSame(403, $run($other)['status']);
        $bad = $good;
        $bad['cors'] = ['Set-Cookie' => 'a'];
        $this->assertSame(400, $run($bad)['status']);
        $this->assertSame(0, $calls, 'no request without a good token reached the parser');

        $this->assertSame(200, $run($good)['status']);
        $this->assertSame(1, $calls, 'a good request reached it once');
        $this->assertSame(403, $run($good)['status']);
        $this->assertSame(1, $calls, 'a replay did not');
    }

    public function test_every_echo_response_is_no_store(): void
    {
        foreach ([$this->call($this->good()), $this->call($this->good(), 'null'), $this->call([], self::APP, 'GET'),
                  $this->call($this->good(['type' => 'application/pdf']))] as $r) {
            $this->assertSame('no-store', $r['headers']['Cache-Control'] ?? null, (string) $r['status']);
        }
    }
}

