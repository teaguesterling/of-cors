<?php
declare(strict_types=1);

namespace OfCors\Tests\Cache;

use OfCors\Cache\Limits;
use OfCors\Schema;
use PHPUnit\Framework\TestCase;

final class LimitsTest extends TestCase
{
    private \PDO $pdo;
    private Limits $limits;

    protected function setUp(): void
    {
        $this->pdo = new \PDO('sqlite::memory:');
        Schema::apply($this->pdo, dirname(__DIR__, 2) . '/schema-cache.sql');
        $this->limits = new Limits($this->pdo);
    }

    public function test_size_limit_is_1_mib_inclusive(): void
    {
        $this->assertTrue($this->limits->allow('a', 'ip-a1', 1048576, 1000));
        $this->assertFalse($this->limits->allow('a', 'ip-a1', 1048577, 1000));
        $this->assertStringContainsString('1 MiB', (string) $this->limits->check('a', 'ip-a1', 1048577, 1000));
    }

    public function test_rate_limit_per_account_and_per_ip(): void
    {
        for ($i = 0; $i < Limits::PER_ACCOUNT; $i++) {
            $this->assertTrue($this->limits->allow('acct', "ip-a$i", 10, 1000 + $i), "account hit $i");
        }
        $this->assertFalse($this->limits->allow('acct', 'ip-a250', 10, 1100), 'account over its limit');
        $this->assertTrue($this->limits->allow('other', 'ip-a250', 10, 1100), 'another account is not affected');

        for ($i = 0; $i < Limits::PER_IP; $i++) {
            $this->assertTrue($this->limits->allow("n$i", 'ip-b9', 10, 2000 + $i), "ip hit $i");
        }
        $this->assertFalse($this->limits->allow('fresh', 'ip-b9', 10, 2100), 'ip over its limit');
    }

    public function test_the_window_slides(): void
    {
        for ($i = 0; $i < Limits::PER_ACCOUNT; $i++) {
            $this->limits->allow('acct', 'ip-a1', 10, 1000);
        }
        $this->assertFalse($this->limits->allow('acct', 'ip-a1', 10, 1000 + Limits::WINDOW - 1));
        $this->assertTrue($this->limits->allow('acct', 'ip-a1', 10, 1000 + Limits::WINDOW + 1));
    }

    public function test_a_refused_request_is_not_counted(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($this->limits->allow('acct', 'ip-a1', 2000000, 1000));
        }
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM of_cors_hits')->fetchColumn());
    }

    public function test_the_table_holds_no_raw_address(): void
    {
        $this->limits->allow('acct', 'ip-a77', 10, 1000);
        $rows = json_encode($this->pdo->query('SELECT * FROM of_cors_hits')->fetchAll(\PDO::FETCH_ASSOC));
        $this->assertStringNotContainsString('ip-a77', $rows);
    }
}
