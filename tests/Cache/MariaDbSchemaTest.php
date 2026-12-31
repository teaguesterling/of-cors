<?php
declare(strict_types=1);

namespace OfCors\Tests\Cache;

use OfCors\Cache\AbuseLog;
use OfCors\Cache\Limits;
use OfCors\Schema;
use PHPUnit\Framework\TestCase;

/** The cache tables must work on MariaDB, where production runs, not only on SQLite. */
final class MariaDbSchemaTest extends TestCase
{
    public function test_limits_and_abuse_log_work_on_mariadb(): void
    {
        $dsn = getenv('OF_CORS_TEST_DSN');
        if ($dsn === false || $dsn === '') {
            $this->markTestSkipped('OF_CORS_TEST_DSN is not set: the MariaDB cache tables did NOT run.');
        }
        $pdo = new \PDO($dsn, (string) getenv('OF_CORS_TEST_USER'), (string) getenv('OF_CORS_TEST_PASS'));
        $pdo->exec('DROP TABLE IF EXISTS of_cors_hits');
        $pdo->exec('DROP TABLE IF EXISTS of_cors_abuse');
        Schema::apply($pdo, dirname(__DIR__, 2) . '/schema-cache.sql');
        Schema::apply($pdo, dirname(__DIR__, 2) . '/schema-cache.sql'); // twice: IF NOT EXISTS holds

        $limits = new Limits($pdo);
        for ($i = 0; $i < Limits::PER_ACCOUNT; $i++) {
            $this->assertTrue($limits->allow('acct', "ip-a$i", 5, 1000), "hit $i");
        }
        $this->assertFalse($limits->allow('acct', 'ip-a99', 5, 1000));

        $now = 5_000_000;
        $log = new AbuseLog($pdo, function () use (&$now) { return $now; });
        $log->record('put', str_repeat('a', 26), 'alice', 7);
        $now += 31 * 86400;
        $log->record('put', str_repeat('b', 26), 'alice', 7);
        $this->assertSame([str_repeat('b', 26)], array_column($log->rows(), 'page_id'));
    }
}
