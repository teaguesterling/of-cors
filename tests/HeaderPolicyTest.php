<?php
declare(strict_types=1);

namespace OfCors\Tests;

use OfCors\HeaderPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HeaderPolicyTest extends TestCase
{
    #[DataProvider('forbiddenNames')]
    public function test_refuses_set_cookie_location_csp_refresh_link_disposition(string $name): void
    {
        $r = HeaderPolicy::check([$name => 'x']);
        $this->assertFalse($r['ok']);
        $this->assertSame([], $r['headers']);
        $this->assertNotEmpty($r['errors']);
    }

    public static function forbiddenNames(): array
    {
        return array_map(fn ($n) => [$n], [
            'Set-Cookie', 'Location', 'Content-Security-Policy', 'Refresh', 'Link',
            'Content-Disposition', 'Content-Type', 'X-Anything',
        ]);
    }

    public function test_refuses_crlf_and_unicode_line_separator(): void
    {
        foreach (["a\r\nb", "a\u{2028}b", "a\u{2029}b", "a\nb", "a\rb"] as $v) {
            $r = HeaderPolicy::check(['Access-Control-Allow-Headers' => $v]);
            $this->assertFalse($r['ok'], json_encode($v));
        }
    }

    public function test_refuses_tab_and_other_control_characters(): void
    {
        foreach (["a\tb", "a\x00b", "a\x7fb", "a\u{0085}b"] as $v) {
            $r = HeaderPolicy::check(['Access-Control-Allow-Headers' => $v]);
            $this->assertFalse($r['ok'], json_encode($v));
        }
    }

    public function test_refuses_257_chars_accepts_256(): void
    {
        $ok = str_repeat('a', 256);
        $this->assertTrue(HeaderPolicy::check(['Access-Control-Allow-Headers' => $ok])['ok']);
        $this->assertFalse(HeaderPolicy::check(['Access-Control-Allow-Headers' => $ok . 'a'])['ok']);
    }

    public function test_origin_must_be_scheme_host_port(): void
    {
        foreach (['https://a.example', 'http://a.example:8080', 'http://site2.local'] as $v) {
            $this->assertTrue(HeaderPolicy::check(['Access-Control-Allow-Origin' => $v])['ok'], $v);
        }
        foreach (['a.example', 'https://a.example/x', 'null', 'https://a.example/', 'ftp://a.example', 'https://', 'https://a b', 'https://a.example:99999x', ''] as $v) {
            $this->assertFalse(HeaderPolicy::check(['Access-Control-Allow-Origin' => $v])['ok'], $v);
        }
    }

    public function test_star_with_credentials_refused(): void
    {
        $r = HeaderPolicy::check([
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Credentials' => 'true',
        ]);
        $this->assertFalse($r['ok']);
    }

    public function test_star_alone_accepted(): void
    {
        $r = HeaderPolicy::check(['Access-Control-Allow-Origin' => '*']);
        $this->assertTrue($r['ok']);
        $this->assertSame(['Access-Control-Allow-Origin' => '*'], $r['headers']);
    }

    public function test_named_origin_with_credentials_accepted(): void
    {
        $r = HeaderPolicy::check([
            'Access-Control-Allow-Origin' => 'https://a.example',
            'Access-Control-Allow-Credentials' => 'true',
        ]);
        $this->assertTrue($r['ok']);
    }

    public function test_name_match_is_case_insensitive_and_exact(): void
    {
        $r = HeaderPolicy::check(['access-control-allow-origin' => 'https://a.example']);
        $this->assertTrue($r['ok']);
        $this->assertSame(['Access-Control-Allow-Origin' => 'https://a.example'], $r['headers'], 'output uses the canonical name');
        $this->assertFalse(HeaderPolicy::check(['Access-Control-Allow-Origin-X' => 'x'])['ok']);
        $this->assertFalse(HeaderPolicy::check(['X-Access-Control-Allow-Origin' => 'x'])['ok']);
    }

    public function test_one_bad_header_refuses_all_and_returns_none(): void
    {
        $r = HeaderPolicy::check([
            'Access-Control-Allow-Origin' => 'https://a.example',
            'Set-Cookie' => 'a=b',
        ]);
        $this->assertFalse($r['ok']);
        $this->assertSame([], $r['headers']);
    }

    public function test_duplicate_names_differing_in_case_are_refused(): void
    {
        $r = HeaderPolicy::check([
            'Access-Control-Max-Age' => '5',
            'access-control-max-age' => '6',
        ]);
        $this->assertFalse($r['ok']);
    }

    public function test_value_shapes(): void
    {
        $good = [
            'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
            'Access-Control-Allow-Headers' => 'Authorization, Content-Type',
            'Access-Control-Expose-Headers' => 'X-Total',
            'Access-Control-Max-Age' => '600',
            'Access-Control-Allow-Credentials' => 'true',
        ];
        $this->assertTrue(HeaderPolicy::check($good)['ok']);
        $this->assertFalse(HeaderPolicy::check(['Access-Control-Max-Age' => '-1'])['ok']);
        $this->assertFalse(HeaderPolicy::check(['Access-Control-Max-Age' => '1e3'])['ok']);
        $this->assertFalse(HeaderPolicy::check(['Access-Control-Allow-Credentials' => 'false'])['ok']);
        $this->assertFalse(HeaderPolicy::check(['Access-Control-Allow-Methods' => 'GET; x=1'])['ok']);
    }
}
