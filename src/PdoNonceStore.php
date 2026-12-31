<?php
declare(strict_types=1);

namespace OfCors;

/**
 * MariaDB-backed store. The primary key makes the insert the single-use check.
 * Each call first deletes rows more than 120 seconds past their expiry.
 */
final class PdoNonceStore implements NonceStore
{
    private const KEEP_SECONDS = 120;

    private ?\PDO $pdo = null;

    /**
     * @param \PDO|\Closure():\PDO $db a connection, or a function that opens one. A function is
     *        called on first use, so a database that is down costs nothing until a request needs it.
     * @param \Closure():int|null $clock
     */
    public function __construct(private \PDO|\Closure $db, private ?\Closure $clock = null)
    {
    }

    private function pdo(): \PDO
    {
        if ($this->pdo === null) {
            $this->pdo = $this->db instanceof \Closure ? ($this->db)() : $this->db;
            $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        }
        return $this->pdo;
    }

    public function consume(string $nonce, int $expires): bool
    {
        $now = ($this->clock ?? fn () => time())();
        $this->pdo()->prepare('DELETE FROM of_cors_nonce WHERE expires < ?')->execute([$now - self::KEEP_SECONDS]);
        try {
            $this->pdo()->prepare('INSERT INTO of_cors_nonce (nonce, expires) VALUES (?, ?)')->execute([$nonce, $expires]);
            return true;
        } catch (\PDOException $e) {
            if ($e->getCode() === '23000') { // duplicate key: seen before
                return false;
            }
            throw $e;
        }
    }
}
