<?php
declare(strict_types=1);

namespace OfCors\Tests;

use OfCors\App\Viewer;
use PHPUnit\Framework\TestCase;

final class ViewerTest extends TestCase
{
    private const ID = 'abcdefghijklmnopqrstuvwxyz';
    private const CACHE = 'https://of-cors-cache.koowee.org';

    public function test_id_must_match_regex(): void
    {
        $bad = ['abc.defghijklmnopqrstuvwxyz', 'abc/defghijklmnopqrstuvwxyz', 'abc@defghijklmnopqrstuvwxyz', 'abc\\defghijklmnopqrstuvwxyz',
            'https://of-cors-cache.koowee.org/p/abcdefghijklmnopqrstuvwxyz', substr(self::ID, 0, 25), self::ID . 'a', strtoupper(self::ID), '',
            self::ID . "\n", 'abcdefghijklmnopqrstuvwxy"', 'abcdefghijklmnopqrstuvwxy<'];
        foreach ($bad as $id) {
            try {
                Viewer::render($id);
                $this->fail('accepted ' . json_encode($id));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
            $this->assertFalse(Viewer::validId($id), json_encode($id));
        }
        $this->assertTrue(Viewer::validId(self::ID));
        $this->assertTrue(Viewer::validId('a1b2c3d4e5f6g7h8i9j0k1l2m3'));
    }

    public function test_iframe_has_exact_sandbox_and_src(): void
    {
        $html = Viewer::render(self::ID);
        $this->assertSame(1, substr_count($html, '<iframe'));
        $this->assertStringContainsString('sandbox="allow-scripts allow-forms allow-popups"', $html);
        $this->assertStringContainsString('src="' . self::CACHE . '/p/' . self::ID . '"', $html);
        $this->assertSame(1, preg_match('#<iframe sandbox="allow-scripts allow-forms allow-popups" src="https://of-cors-cache\.koowee\.org/p/[a-z0-9]{26}"[^>]*></iframe>#', $html));
    }

    public function test_viewer_csp(): void
    {
        $csp = Viewer::headers()['Content-Security-Policy'];
        $this->assertStringContainsString('frame-src ' . self::CACHE, $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        $this->assertStringContainsString("default-src 'none'", $csp);
        $this->assertStringNotContainsString('unsafe-inline', $csp);
        $this->assertStringNotContainsString('script-src', $csp, 'the viewer runs no script of its own');
        $this->assertSame('same-origin', Viewer::headers()['Cross-Origin-Opener-Policy']);
        $this->assertSame('no-referrer', Viewer::headers()['Referrer-Policy']);
    }

    public function test_banner_text_is_fixed_and_outside_the_frame(): void
    {
        $a = Viewer::render(self::ID);
        $b = Viewer::render('zyxwvutsrqponmlkjihgfedcba');
        $this->assertSame(
            str_replace('zyxwvutsrqponmlkjihgfedcba', 'ID', $b),
            str_replace(self::ID, 'ID', $a),
            'the page differs only by the id',
        );
        $banner = strpos($a, 'id="banner"');
        $frame = strpos($a, '<iframe');
        $this->assertNotFalse($banner);
        $this->assertLessThan($frame, $banner, 'the banner comes before the frame');
        $this->assertSame(1, preg_match('#<div id="banner"[^>]*>.*?</div>#s', $a, $m));
        $this->assertStringNotContainsString('<iframe', $m[0], 'the banner is not inside the frame');
        $this->assertStringContainsString('look-alike', $m[0]);
        $this->assertStringContainsString('koowee.org', $m[0]);
        $this->assertStringNotContainsString(self::ID, $m[0], 'the banner holds nothing the page can choose');
    }

    public function test_no_allow_same_origin_anywhere(): void
    {
        $all = Viewer::render(self::ID) . json_encode(Viewer::headers());
        foreach (['allow-same-origin', 'allow-top-navigation', 'allow-modals', 'allow-downloads', 'allow-popups-to-escape-sandbox'] as $bad) {
            $this->assertStringNotContainsString($bad, $all);
        }
    }

    public function test_the_page_has_no_script_and_no_inline_style(): void
    {
        $html = Viewer::render(self::ID);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('style=', $html);
        $this->assertStringNotContainsString('<style', $html);
        $this->assertStringContainsString('<link rel="stylesheet" href="/web/viewer.css">', $html);
    }

    public function test_response_holds_the_headers_and_no_cookie(): void
    {
        $r = Viewer::response(self::ID);
        $this->assertSame(200, $r['status']);
        $this->assertSame('text/html; charset=utf-8', $r['headers']['Content-Type']);
        $this->assertSame('noindex', $r['headers']['X-Robots-Tag']);
        foreach (array_keys($r['headers']) as $n) {
            $this->assertNotSame('set-cookie', strtolower($n));
        }
        $this->assertSame(404, Viewer::response('bad')['status']);
    }
}
