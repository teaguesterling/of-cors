<?php
declare(strict_types=1);

namespace OfCors\Cache;

/** Page id, account, time, size. Never a body. Rows older than 30 days are dropped on each write. */
final class AbuseLog
{
    private const KEEP = 30 * 86400;

    /** @param \Closure():int $clock */
    public function __construct(private \PDO $pdo, private \Closure $clock)
    {
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    }

    public function record(string $event, string $pageId, string $account, int $size, string $reason = ''): void
    {
        $now = ($this->clock)();
        $this->pdo->prepare('DELETE FROM of_cors_abuse WHERE at < ?')->execute([$now - self::KEEP]);
        $reason = substr((string) preg_replace('/[^\x20-\x7E]/', '?', $reason), 0, 200);
        $this->pdo->prepare('INSERT INTO of_cors_abuse (event, page_id, account, at, size, reason) VALUES (?,?,?,?,?,?)')
            ->execute([substr($event, 0, 12), substr($pageId, 0, 26), substr($account, 0, 128), $now, $size, $reason]);
    }

    /** @return list<array{event:string,page_id:string,account:string,at:int|string,size:int|string,reason:string}> */
    public function rows(): array
    {
        return $this->pdo->query('SELECT event, page_id, account, at, size, reason FROM of_cors_abuse ORDER BY at')
            ->fetchAll(\PDO::FETCH_ASSOC);
    }
}
