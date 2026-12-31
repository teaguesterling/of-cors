<?php
declare(strict_types=1);

namespace OfCors\Tests\Cache;

use OfCors\Cache\TypeClass;
use PHPUnit\Framework\TestCase;

final class TypeClassTest extends TestCase
{
    public function test_html_class(): void
    {
        foreach (['text/html', 'application/xhtml+xml', 'image/svg+xml', 'text/xml', 'application/xml'] as $t) {
            $this->assertSame('html', TypeClass::of($t), $t);
        }
    }

    public function test_data_class(): void
    {
        foreach (['application/json', 'text/plain', 'text/javascript', 'text/css', 'image/png', 'image/jpeg', 'image/gif', 'image/webp'] as $t) {
            $this->assertSame('data', TypeClass::of($t), $t);
        }
    }

    public function test_no_other_type(): void
    {
        foreach (['application/pdf', 'application/octet-stream', 'application/javascript', 'text/markdown', 'image/svg', 'text/htm', '', 'html', 'text/html/x', "text/html\r\nX: y", 'multipart/form-data'] as $t) {
            $this->assertNull(TypeClass::of($t), json_encode($t));
        }
    }

    public function test_parameters_and_case_are_ignored_by_of_and_canonical(): void
    {
        $this->assertSame('html', TypeClass::of('Text/HTML; charset=ISO-8859-1'));
        $this->assertSame('text/html', TypeClass::canonical('Text/HTML ; charset=x'));
        $this->assertNull(TypeClass::canonical('text/html;'.str_repeat('a', 5000) . "\n"));
    }

    public function test_header_value_adds_utf8_to_text_types_only(): void
    {
        $this->assertSame('text/html; charset=utf-8', TypeClass::header('text/html'));
        $this->assertSame('text/plain; charset=utf-8', TypeClass::header('text/plain; charset=latin1'));
        $this->assertSame('application/json', TypeClass::header('application/json'));
        $this->assertSame('image/png', TypeClass::header('image/png'));
        $this->assertNull(TypeClass::header('application/pdf'));
    }
}
