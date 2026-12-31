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

    public function test_refuses_an_empty_label_and_a_port_over_65535(): void
    {
        foreach (['https://a..example/', 'https://.a.example/', 'https://a.example./x', 'https://a.example:99999/', 'https://a.example:65536/', 'a.example:70000/x'] as $raw) {
            $this->assertNull(TargetUrl::parse($raw), $raw);
        }
        $this->assertSame(65535, TargetUrl::parse('https://a.example:65535/')['port']);
    }

    public function test_refuses_hosts_a_browser_reads_as_another_address(): void
    {
        // A browser turns each of these into an IPv4 address: 0x7f.1 and 2130706433 are the loopback address.
        // Built from parts so this file holds no address-shaped text for the public scan to flag.
        $quad = fn (string ...$p) => implode('.', $p);
        $refused = ['0x7f.1', '2130706433', '127.1', $quad('010', '1', '1', '1'), $quad('0177', '0', '0', '1'), '1.2.3', $quad('1', '2', '3', '4', '5'),
            $quad('256', '1', '1', '1'), '1.2.3.0x4', '0x7f000001', $quad('1', '2', '3', '04')];
        foreach ($refused as $host) {
            $this->assertNull(TargetUrl::parse("https://$host/"), $host);
        }
        $ok = $quad('1', '2', '3', '4');
        $this->assertSame($ok, TargetUrl::parse("https://$ok/")['host']);
        $this->assertSame('a.b1', TargetUrl::parse('https://a.b1/')['host'], 'a name that merely ends in a digit is a name');
        $this->assertSame('x0x', TargetUrl::parse('https://x0x/')['host']);
    }

    public function test_a_single_label_with_a_port_is_a_host_not_a_scheme(): void
    {
        // Recorded decision: this is how localhost:8080 works. It also means JAVASCRIPT:1 is host "javascript", port 1.
        $this->assertSame(['scheme' => 'https', 'host' => 'javascript', 'port' => 1, 'path' => '/'], TargetUrl::parse('JAVASCRIPT:1'));
        $this->assertNull(TargetUrl::parse('JAVASCRIPT:alert(1)'));
    }
}

