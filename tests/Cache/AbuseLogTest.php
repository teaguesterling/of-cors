<?php
declare(strict_types=1);

namespace OfCors\Tests\Cache;

use OfCors\Cache\AbuseLog;
use OfCors\Schema;
use PHPUnit\Framework\TestCase;

final class AbuseLogTest extends TestCase
{
    public function test_abuse_log_drops_rows_after_30_days_and_holds_no_body(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        Schema::apply($pdo, dirname(__DIR__, 2) . '/schema-cache.sql');
        $now = 5_000_000;
        $log = new AbuseLog($pdo, function () use (&$now) { return $now; });

        $log->record('put', str_repeat('a', 26), 'alice', 12);
        $this->assertCount(1, $log->rows());
        $this->assertSame(['event', 'page_id', 'account', 'at', 'size', 'reason'], array_keys($log->rows()[0]), 'no column can hold a body');

        $now += 30 * 86400 - 1;
        $log->record('put', str_repeat('b', 26), 'alice', 1);
        $this->assertCount(2, $log->rows(), 'kept just inside 30 days');

        $now += 2;
        $log->record('put', str_repeat('c', 26), 'alice', 1);
        $ids = array_column($log->rows(), 'page_id');
        $this->assertNotContains(str_repeat('a', 26), $ids, 'the first row is older than 30 days');
        $this->assertContains(str_repeat('b', 26), $ids);
    }

    public function test_reason_is_cut_to_200_characters_and_control_characters_go(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        Schema::apply($pdo, dirname(__DIR__, 2) . '/schema-cache.sql');
        $log = new AbuseLog($pdo, fn () => 1000);
        $log->record('takedown', str_repeat('a', 26), 'x', 0, str_repeat('r', 300) . "\r\n");
        $reason = $log->rows()[0]['reason'];
        $this->assertSame(200, strlen($reason));
        $log->record('takedown', str_repeat('a', 26), 'x', 0, "a\r\nb");
        $this->assertSame('a??b', $log->rows()[1]['reason']);
    }
}
