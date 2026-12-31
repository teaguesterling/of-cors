<?php
declare(strict_types=1);

namespace OfCors\Tests\Cache;

use OfCors\Cache\AbuseLog;
use OfCors\Cache\MemoryPageStore;
use OfCors\Cache\PageStore;
use OfCors\Cache\UtotePageStore;
use OfCors\Schema;
use PHPUnit\Framework\TestCase;

final class PageStoreTest extends TestCase
{
    public const MAX = 1048576;
    private int $now = 1_000_000;
    private \PDO $pdo;
    private AbuseLog $log;

    protected function setUp(): void
    {
        $this->pdo = new \PDO('sqlite::memory:');
        Schema::apply($this->pdo, dirname(__DIR__, 2) . '/schema-cache.sql');
        $this->log = new AbuseLog($this->pdo, fn () => $this->now);
    }

    /** @return array<string,array{0:string}> each store runs the same checks */
    public static function kinds(): array
    {
        return ['memory' => ['memory'], 'utote' => ['utote']];
    }

    private function make(string $kind, ?StubRelay &$relay = null): PageStore
    {
        $clock = fn () => $this->now;
        if ($kind === 'memory') {
            return new MemoryPageStore($clock, $this->log);
        }
        $relay = new StubRelay();
        return new UtotePageStore($relay, 'conf/of-cors/main', $clock, $this->log);
    }

    private function each(callable $check): void
    {
        foreach (array_keys(self::kinds()) as $kind) {
            $this->setUp();
            $check($kind, $this->make($kind, $relay), $relay);
        }
    }

    public function test_id_is_26_base32_chars_and_unique_in_10000(): void
    {
        $store = new MemoryPageStore(fn () => $this->now, null);
        $ids = [];
        for ($i = 0; $i < 10000; $i++) {
            $id = $store->put('acct', 'text/plain', 'x');
            $this->assertMatchesRegularExpression('/^[a-z2-7]{26}$/D', $id);
            $ids[$id] = true;
        }
        $this->assertCount(10000, $ids);
    }

    public function test_round_trip_keeps_bytes_and_stored_type(): void
    {
        $this->each(function (string $k, PageStore $s) {
            $body = "<h1>h\u{e9}llo</h1>\x00\xff binary-ish";
            $id = $s->put('acct', 'Text/HTML; charset=latin1', $body);
            $got = $s->get($id);
            $this->assertSame('text/html', $got['type'], $k);
            $this->assertSame($body, $got['body'], $k);
        });
    }

    public function test_refuses_1mb_plus_one_accepts_1mb(): void
    {
        $this->each(function (string $k, PageStore $s) {
            $ok = str_repeat('a', self::MAX);
            $id = $s->put('acct', 'text/plain', $ok);
            $this->assertSame($ok, $s->get($id)['body'], "$k at the limit");
            try {
                $s->put('acct', 'text/plain', $ok . 'a');
                $this->fail("$k accepted 1 MiB + 1");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('1 MiB', $e->getMessage());
            }
        });
    }

    public function test_unlisted_content_type_refused(): void
    {
        $this->each(function (string $k, PageStore $s) {
            foreach (['application/pdf', 'application/octet-stream', '', "text/html\r\nX: y"] as $t) {
                try {
                    $s->put('acct', $t, 'x');
                    $this->fail("$k accepted " . json_encode($t));
                } catch (\InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
        });
    }

    public function test_expiry_at_7_days_removes_page(): void
    {
        $this->each(function (string $k, PageStore $s, ?StubRelay $r) {
            $id = $s->put('acct', 'text/plain', 'x');
            $this->now += 7 * 86400 - 1;
            $this->assertNotNull($s->get($id), "$k one second before");
            $this->now += 1;
            $this->assertNull($s->get($id), "$k at 7 days");
            $this->assertNull($s->get($id), "$k stays gone");
            if ($r !== null) {
                $this->assertSame([], $r->keys(), 'the relay holds no leftover part');
            }
        });
    }

    public function test_delete_requires_owner(): void
    {
        $this->each(function (string $k, PageStore $s) {
            $id = $s->put('alice', 'text/plain', 'x');
            $this->assertFalse($s->delete($id, 'bob'), $k);
            $this->assertNotNull($s->get($id), $k);
            $this->assertTrue($s->delete($id, 'alice'), $k);
            $this->assertNull($s->get($id), $k);
            $this->assertFalse($s->delete($id, 'alice'), "$k second delete");
        });
    }

    public function test_takedown_removes_by_id_and_logs(): void
    {
        $this->each(function (string $k, PageStore $s) {
            $id = $s->put('alice', 'text/plain', 'x');
            $this->assertTrue($s->takedown($id, 'report'), $k);
            $this->assertNull($s->get($id), $k);
            $this->assertFalse($s->takedown($id, 'again'), $k);
            $events = array_column($this->log->rows(), 'event');
            $this->assertContains('takedown', $events, $k);
        });
    }

    public function test_get_refuses_a_malformed_id(): void
    {
        $this->each(function (string $k, PageStore $s) {
            foreach (['', 'short', str_repeat('a', 27), str_repeat('A', 26), '../' . str_repeat('a', 23), str_repeat('a', 25) . '/'] as $id) {
                $this->assertNull($s->get($id), $k);
            }
        });
    }

    public function test_php_body_stored_as_data_and_no_file_written(): void
    {
        $before = glob(dirname(__DIR__, 2) . '/{,public/*/,src/,web/}*', GLOB_BRACE);
        $this->each(function (string $k, PageStore $s) {
            $body = "<?php system('id'); ?>";
            $id = $s->put('acct', 'text/html', $body);
            $this->assertSame($body, $s->get($id)['body'], $k);
        });
        $this->assertSame($before, glob(dirname(__DIR__, 2) . '/{,public/*/,src/,web/}*', GLOB_BRACE), 'no file appeared under the document roots');
    }

    public function test_put_is_logged_with_size_and_no_body(): void
    {
        $this->each(function (string $k, PageStore $s) {
            $s->put('alice', 'text/plain', 'secret-body-text');
            $row = $this->log->rows()[0];
            $this->assertSame('put', $row['event']);
            $this->assertSame(16, (int) $row['size']);
            $this->assertStringNotContainsString('secret-body-text', json_encode($this->log->rows()));
        });
    }

    public function test_utote_store_splits_a_big_page_across_documents_under_the_relay_limit(): void
    {
        $s = $this->make('utote', $relay);
        $id = $s->put('acct', 'image/png', random_bytes(self::MAX));
        $this->assertGreaterThan(1, count($relay->keys()), 'a 1 MiB page is more than one document');
        $this->assertLessThanOrEqual(1048576, $relay->largestDocument());
        $this->assertNotNull($s->get($id));
    }

    public function test_utote_store_cleans_up_when_a_part_fails(): void
    {
        $relay = new StubRelay();
        $relay->failOnPut = 3; // the third write fails
        $s = new UtotePageStore($relay, 'conf/of-cors/main', fn () => $this->now, $this->log);
        try {
            $s->put('acct', 'image/png', random_bytes(self::MAX));
            $this->fail('put should fail');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame([], $relay->keys(), 'no half page is left behind');
    }

    public function test_utote_store_does_not_serve_a_page_with_a_missing_part(): void
    {
        $s = $this->make('utote', $relay);
        $id = $s->put('acct', 'image/png', random_bytes(self::MAX));
        $relay->dropPart();
        $this->assertNull($s->get($id));
    }
}
