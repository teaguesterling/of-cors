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
        // A path that does not exist, so a config.local.php in the repo cannot change the result.
        Config::load('/nonexistent/' . bin2hex(random_bytes(4)));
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

    public function test_secret_refuses_the_default_empty_value(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'ofc');
        file_put_contents($f, "<?php return [];");
        Config::load($f);
        $this->expectException(\RuntimeException::class);
        try {
            Config::secret('TOKEN_SECRET');
        } finally {
            unlink($f);
        }
    }

    public function test_secret_refuses_31_bytes_and_accepts_32(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'ofc');
        file_put_contents($f, "<?php return ['TOKEN_SECRET' => '" . str_repeat('a', 31) . "'];");
        Config::load($f);
        try {
            Config::secret('TOKEN_SECRET');
            $this->fail('accepted 31 bytes');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }
        file_put_contents($f, "<?php return ['TOKEN_SECRET' => '" . str_repeat('a', 32) . "'];");
        Config::load($f);
        $this->assertSame(str_repeat('a', 32), Config::secret('TOKEN_SECRET'));
        unlink($f);
    }

    public function test_secret_refuses_a_non_secret_key(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Config::secret('CACHE_ENABLED');
    }

    public function test_config_file_is_outside_the_web_root(): void
    {
        $public = realpath(dirname(__DIR__) . '/public');
        $this->assertNotFalse($public);
        $dir = realpath(dirname(Config::localPath()));
        $this->assertNotFalse($dir);
        $this->assertFalse(str_starts_with($dir . '/', $public . '/'), 'config.local.php must not be under public/');
    }
}

