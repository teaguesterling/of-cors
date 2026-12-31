<?php
declare(strict_types=1);

namespace OfCors\Tests;

use OfCors\MemoryNonceStore;
use OfCors\NonceStore;
use OfCors\PdoNonceStore;
use PHPUnit\Framework\TestCase;

final class NonceStoreTest extends TestCase
{
    /** @return list<array{string,\Closure():NonceStore}> */
    public static function stores(): array
    {
        return [
            'memory' => [fn () => new MemoryNonceStore()],
            'mariadb' => [function (): NonceStore {
                $dsn = getenv('OF_CORS_TEST_DSN');
                if ($dsn === false || $dsn === '') {
                    self::markTestSkipped('OF_CORS_TEST_DSN is not set: the MariaDB store did NOT run.');
                }
                $pdo = new \PDO($dsn, (string) getenv('OF_CORS_TEST_USER'), (string) getenv('OF_CORS_TEST_PASS'));
                $pdo->exec('DROP TABLE IF EXISTS of_cors_nonce');
                $pdo->exec((string) file_get_contents(dirname(__DIR__) . '/schema.sql'));
                return new PdoNonceStore($pdo, fn () => 1000);
            }],
        ];
    }

    /** Each store runs through the same checks. */
    public function test_first_consume_true_second_false(): void
    {
        foreach (self::stores() as $name => [$make]) {
            $s = $make();
            $this->assertTrue($s->consume('n1', 1060), "$name first");
            $this->assertFalse($s->consume('n1', 1060), "$name second");
            $this->assertTrue($s->consume('n2', 1060), "$name other nonce");
        }
    }

    public function test_mariadb_store_purges_rows_older_than_120_seconds(): void
    {
        $s = self::stores()['mariadb'][0]();
        $this->assertTrue($s->consume('old', 100));   // clock is 1000: expired 900 s ago
        $this->assertTrue($s->consume('old', 100), 'the old row was purged, so the nonce is new again');
        $this->assertTrue($s->consume('fresh', 950));
        $this->assertFalse($s->consume('fresh', 950), 'a row expired 50 s ago is still kept');
    }

    public function test_pdo_store_connects_only_when_it_is_used(): void
    {
        $opened = 0;
        $store = new PdoNonceStore(function () use (&$opened): \PDO {
            $opened++;
            $pdo = new \PDO('sqlite::memory:');
            $pdo->exec('CREATE TABLE of_cors_nonce (nonce CHAR(32) NOT NULL PRIMARY KEY, expires INT NOT NULL)');
            return $pdo;
        }, fn () => 1000);
        $this->assertSame(0, $opened, 'building the store opens nothing');
        $this->assertTrue($store->consume('n1', 1060));
        $this->assertFalse($store->consume('n1', 1060));
        $this->assertSame(1, $opened, 'one connection, made on first use');
    }

    public function test_pdo_store_reports_a_database_that_is_down(): void
    {
        $store = new PdoNonceStore(fn () => new \PDO('mysql:host=127.0.0.1;port=1;dbname=x', 'u', 'p'), fn () => 1000);
        $this->expectException(\PDOException::class);
        $store->consume('n1', 1060);
    }
}

