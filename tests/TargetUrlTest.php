<?php
declare(strict_types=1);

namespace OfCors\Tests;

use OfCors\TargetUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TargetUrlTest extends TestCase
{
    #[DataProvider('nonHttp')]
    public function test_refuses_non_http_scheme(string $raw): void
    {
        $this->assertNull(TargetUrl::parse($raw));
    }

    public static function nonHttp(): array
    {
        return array_map(fn ($u) => [$u], [
            'javascript:alert(1)', 'file:///etc/passwd', 'data:text/html,hi', 'ftp://a.example/x',
            'JAVASCRIPT:alert(1)', 'vbscript:x', 'blob:https://a.example/x',
        ]);
    }

    public function test_refuses_userinfo(): void
    {
        $this->assertNull(TargetUrl::parse('https://user:pw@a.example/x'));
        $this->assertNull(TargetUrl::parse('https://user@a.example/x'));
        $this->assertNull(TargetUrl::parse('a.example@b.example/x'));
    }

    public function test_refuses_leading_double_slash(): void
    {
        $this->assertNull(TargetUrl::parse('//a.example/x'));
        $this->assertNull(TargetUrl::parse('///a.example/x'));
    }

    public function test_refuses_backslash_and_control_chars(): void
    {
        foreach (["https://a.example\\@b.example/", "https://a.example/x\ty", "https://a.example/x\ny",
                  "https://a.example/\x00", "https://a.example/ x", "https://a.exa\u{2028}mple/", "https://a.example/\x7f"] as $raw) {
            $this->assertNull(TargetUrl::parse($raw), json_encode($raw));
        }
    }

    public function test_refuses_empty_and_bad_hosts_and_ports(): void
    {
        foreach (['', 'https://', 'https:///x', 'https://a.example:0/', 'https://a.example:65536/', 'https://a.example:x/',
                  'https://-a.example/', 'https://a_b.example/'] as $raw) {
            $this->assertNull(TargetUrl::parse($raw), $raw);
        }
    }

    public function test_accepts_host_with_port(): void
    {
        $this->assertSame(
            ['scheme' => 'http', 'host' => 'device.local', 'port' => 8080, 'path' => '/app/index.html'],
            TargetUrl::parse('http://device.local:8080/app/index.html'),
        );
    }

    public function test_shorthand_without_scheme_means_https(): void
    {
        $this->assertSame(
            ['scheme' => 'https', 'host' => 'host.com', 'port' => null, 'path' => '/page.html'],
            TargetUrl::parse('host.com/page.html'),
        );
    }

    public function test_empty_path_is_slash_and_query_is_kept_fragment_dropped(): void
    {
        $this->assertSame('/', TargetUrl::parse('https://a.example')['path']);
        $this->assertSame('/x?a=1&b=2', TargetUrl::parse('https://a.example/x?a=1&b=2#frag')['path']);
    }

    public function test_host_is_lowercased(): void
    {
        $this->assertSame('a.example', TargetUrl::parse('HTTPS://A.Example/x')['host']);
    }

    public function test_configure_link_is_relative_and_encoded(): void
    {
        $t = TargetUrl::parse('https://a.example:8443/x?a=1&b=2');
        $link = TargetUrl::configureLink($t, ['Access-Control-Allow-Origin' => 'https://b.example']);
        $this->assertStringStartsWith('/configure?', $link);
        $this->assertStringNotContainsString('//a.example', $link, 'target is encoded, not raw');
        $this->assertStringNotContainsString('&b=2', $link);
        parse_str((string) parse_url($link, PHP_URL_QUERY), $q);
        $this->assertSame('https://a.example:8443/x?a=1&b=2', $q['url']);
        $this->assertSame('https://b.example', $q['Access-Control-Allow-Origin']);
    }

    public function test_link_never_sets_cache_flag(): void
    {
        $t = TargetUrl::parse('https://a.example/');
        $link = TargetUrl::configureLink($t, ['cache' => '1', 'Cache' => 'true', 'Access-Control-Max-Age' => '5']);
        $this->assertStringNotContainsStringIgnoringCase('cache', $link);
        $this->assertStringContainsString('Access-Control-Max-Age=5', $link);
    }

    public function test_link_drops_headers_outside_the_whitelist(): void
    {
        $t = TargetUrl::parse('https://a.example/');
        $link = TargetUrl::configureLink($t, ['Set-Cookie' => 'a=b']);
        $this->assertStringNotContainsString('Set-Cookie', $link);
    }
}
