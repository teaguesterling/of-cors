<?php
declare(strict_types=1);

namespace OfCors\Cache;

/** Size and rate limits for cache writes. State is in the database; addresses are stored hashed. */
final class Limits
{
    public const WINDOW = 3600;
    public const PER_ACCOUNT = 20;
    public const PER_IP = 40;

    public function __construct(private \PDO $pdo)
    {
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    }

    public function allow(string $account, string $ip, int $size, int $now): bool
    {
        return $this->check($account, $ip, $size, $now) === null;
    }

    /** null when allowed (and the write is counted), else a plain refusal message. */
    public function check(string $account, string $ip, int $size, int $now): ?string
    {
        if ($size > PageStore::MAX_BYTES) {
            return 'The page is over the limit of 1 MiB (1048576 bytes).';
        }
        $a = hash('sha256', $account);
        $i = hash('sha256', $ip);
        $this->pdo->prepare('DELETE FROM of_cors_hits WHERE at <= ?')->execute([$now - self::WINDOW]);
        if ($this->count('account', $a, $now) >= self::PER_ACCOUNT) {
            return 'Too many pages stored by this account. Try again later.';
        }
        if ($this->count('ip', $i, $now) >= self::PER_IP) {
            return 'Too many pages stored from this address. Try again later.';
        }
        $ins = $this->pdo->prepare('INSERT INTO of_cors_hits (kind, subject, at) VALUES (?, ?, ?)');
        $ins->execute(['account', $a, $now]);
        $ins->execute(['ip', $i, $now]);
        return null;
    }

    private function count(string $kind, string $subject, int $now): int
    {
        $q = $this->pdo->prepare('SELECT COUNT(*) FROM of_cors_hits WHERE kind = ? AND subject = ? AND at > ?');
        $q->execute([$kind, $subject, $now - self::WINDOW]);
        return (int) $q->fetchColumn();
    }
}
