<?php
declare(strict_types=1);

namespace OfCors\Tests;

use OfCors\HtmlBase;
use PHPUnit\Framework\TestCase;

final class HtmlBaseTest extends TestCase
{
    private const BASE = 'https://a.example/app/';

    private function bases(string $html): array
    {
        $doc = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $out = [];
        foreach ($doc->getElementsByTagName('base') as $b) {
            $out[] = $b->getAttribute('href');
        }
        return $out;
    }

    public function test_base_is_first_child_of_head(): void
    {
        $out = HtmlBase::insert('<!DOCTYPE html><html><head><title>t</title></head><body>hi</body></html>', self::BASE);
        $this->assertStringContainsString('<head><base href="https://a.example/app/"><title>t</title>', $out);
        $this->assertSame([self::BASE], $this->bases($out));
    }

    public function test_doctype_is_kept_so_the_page_does_not_change_mode(): void
    {
        $out = HtmlBase::insert('<!DOCTYPE html><html><head></head><body></body></html>', self::BASE);
        $this->assertStringStartsWith('<!DOCTYPE html>', $out);
    }

    public function test_page_without_head_gets_one(): void
    {
        $out = HtmlBase::insert('<p>hi</p>', self::BASE);
        $this->assertStringContainsString('<head><base href="https://a.example/app/"></head>', $out);
        $this->assertStringContainsString('<p>hi</p>', $out);
        $this->assertSame([self::BASE], $this->bases($out));
    }

    public function test_bom_is_accepted(): void
    {
        $out = HtmlBase::insert("\xEF\xBB\xBF<html><head><title>t</title></head><body>x</body></html>", self::BASE);
        $this->assertSame([self::BASE], $this->bases($out));
        $this->assertStringContainsString('<title>t</title>', $out);
    }

    public function test_existing_base_is_resolved_against_the_target_and_not_doubled(): void
    {
        $out = HtmlBase::insert('<html><head><title>t</title><base href="/sub/" target="_blank"></head><body></body></html>', self::BASE);
        $this->assertSame(['https://a.example/sub/'], $this->bases($out));
        $this->assertStringContainsString('<head><base href="https://a.example/sub/" target="_blank"><title>', $out);
    }

    public function test_existing_relative_base_without_leading_slash(): void
    {
        $out = HtmlBase::insert('<html><head><base href="lib/"></head></html>', self::BASE);
        $this->assertSame(['https://a.example/app/lib/'], $this->bases($out));
    }

    public function test_existing_base_with_unusable_href_falls_back_to_the_target(): void
    {
        $out = HtmlBase::insert('<html><head><base href="javascript:alert(1)"></head></html>', self::BASE);
        $this->assertSame([self::BASE], $this->bases($out));
    }

    public function test_head_text_inside_a_script_is_not_a_head(): void
    {
        $html = '<html><head><script>var s = "<head>";</script></head><body></body></html>';
        $out = HtmlBase::insert($html, self::BASE);
        $this->assertStringContainsString('<script>var s = "<head>";</script>', $out);
        $this->assertSame([self::BASE], $this->bases($out));
    }

    public function test_php_tags_are_text(): void
    {
        $out = HtmlBase::insert('<p>a</p><?php echo 1; ?>', self::BASE);
        // The HTML parser keeps it as a comment: it is data and never runs.
        $this->assertStringContainsString('php echo 1;', $out);
        $this->assertStringNotContainsString('<?php', $out);
    }

    public function test_target_base_cannot_break_out_of_the_attribute(): void
    {
        $out = HtmlBase::insert('<html><head></head></html>', 'https://a.example/x"><script>alert(1)</script>');
        $this->assertStringNotContainsString('<script>', $out);
        $this->assertCount(1, $this->bases($out));
    }

    public function test_target_base_must_be_http_or_https(): void
    {
        foreach (['javascript:alert(1)', 'data:text/html,x', 'file:///x', '', '//a.example/'] as $b) {
            try {
                HtmlBase::insert('<p>x</p>', $b);
                $this->fail("accepted: $b");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_two_bases_the_first_href_wins_as_in_a_browser(): void
    {
        $out = HtmlBase::insert('<html><head><base href="/a/"><base href="/b/"></head></html>', self::BASE);
        $this->assertSame(['https://a.example/a/'], $this->bases($out));
    }

    public function test_href_and_target_come_from_the_first_base_that_has_each(): void
    {
        $out = HtmlBase::insert('<html><head><base target="_top"><base href="/b/" target="_blank"></head></html>', self::BASE);
        $this->assertSame(['https://a.example/b/'], $this->bases($out));
        $this->assertStringContainsString('<base href="https://a.example/b/" target="_top">', $out);
    }

    public function test_an_svg_base_is_not_an_html_base(): void
    {
        $out = HtmlBase::insert('<html><head></head><body><svg><base href="/evil/"></svg></body></html>', self::BASE);
        $doc = \Dom\HTMLDocument::createFromString($out, LIBXML_NOERROR);
        $all = iterator_to_array($doc->getElementsByTagName('base'));
        $html = array_values(array_filter($all, fn ($e) => $e->namespaceURI === 'http://www.w3.org/1999/xhtml'));
        $svg = array_values(array_filter($all, fn ($e) => $e->namespaceURI === 'http://www.w3.org/2000/svg'));
        $this->assertCount(1, $html, 'one HTML base');
        $this->assertSame(self::BASE, $html[0]->getAttribute('href'));
        $this->assertCount(1, $svg, 'the svg element is left in place');
        $this->assertSame('/evil/', $svg[0]->getAttribute('href'));
    }
}
