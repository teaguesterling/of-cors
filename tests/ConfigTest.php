<?php
declare(strict_types=1);

namespace OfCors\Tests;

use OfCors\Config;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    protected function setUp(): void
    {
        Config::reset();
    }

    public function test_cache_is_off_by_default(): void
    {
        $this->assertFalse(Config::get('CACHE_ENABLED'));
    }

    public function test_local_file_can_turn_cache_on(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'ofc');
        file_put_contents($f, "<?php return ['CACHE_ENABLED' => true];");
        Config::load($f);
        $this->assertTrue(Config::get('CACHE_ENABLED'));
        unlink($f);
    }

    public function test_only_literal_true_enables_cache(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'ofc');
        file_put_contents($f, "<?php return ['CACHE_ENABLED' => 'yes'];");
        Config::load($f);
        $this->assertFalse(Config::get('CACHE_ENABLED'));
        unlink($f);
    }
}
