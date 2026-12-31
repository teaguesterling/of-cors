<?php
declare(strict_types=1);

namespace OfCors\Cache;

/** The rules every store shares. A subclass only keeps and returns bytes. */
abstract class BasePageStore implements PageStore
{
    private const ID = '/^[a-z2-7]{26}$/D';

    /** @param \Closure():int $clock */
    public function __construct(protected \Closure $clock, protected ?AbuseLog $log = null)
    {
    }

    /** @param array{account:string,type:string,size:int,created:int,expires:int} $meta */
    abstract protected function write(string $id, array $meta, string $body): void;

    /** @return array{meta:array{account:string,type:string,size:int,created:int,expires:int},body:string}|null */
    abstract protected function read(string $id): ?array;

    abstract protected function remove(string $id): bool;

    public function put(string $account, string $contentType, string $body): string
    {
        $type = TypeClass::canonical($contentType)
            ?? throw new \InvalidArgumentException('This content type is not allowed.');
        if (strlen($body) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('The page is over the limit of 1 MiB (1048576 bytes).');
        }
        $now = ($this->clock)();
        $id = self::newId();
        $this->write($id, [
            'account' => $account, 'type' => $type, 'size' => strlen($body),
            'created' => $now, 'expires' => $now + self::LIFETIME,
        ], $body);
        $this->log?->record('put', $id, $account, strlen($body));
        return $id;
    }

    public function get(string $id): ?array
    {
        if (!preg_match(self::ID, $id)) {
            return null;
        }
        $r = $this->read($id);
        if ($r === null) {
            return null;
        }
        if (($this->clock)() >= $r['meta']['expires']) {
            $this->remove($id);
            return null;
        }
        return ['type' => $r['meta']['type'], 'body' => $r['body']];
    }

    public function delete(string $id, string $account): bool
    {
        $r = preg_match(self::ID, $id) ? $this->read($id) : null;
        if ($r === null || !hash_equals($r['meta']['account'], $account)) {
            return false;
        }
        $this->remove($id);
        $this->log?->record('delete', $id, $account, $r['meta']['size']);
        return true;
    }

    public function takedown(string $id, string $reason): bool
    {
        $r = preg_match(self::ID, $id) ? $this->read($id) : null;
        if ($r === null) {
            return false;
        }
        $this->remove($id);
        $this->log?->record('takedown', $id, $r['meta']['account'], $r['meta']['size'], $reason);
        return true;
    }

    /** 128 bits from the system CSPRNG, as 26 lower-case base32 characters. */
    public static function newId(): string
    {
        $bytes = random_bytes(16);
        $bits = '';
        foreach (str_split($bytes) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $alphabet = 'abcdefghijklmnopqrstuvwxyz234567';
        $out = '';
        foreach (str_split($bits . '00', 5) as $chunk) {   // 130 bits: two bits of padding
            $out .= $alphabet[bindec($chunk)];
        }
        return $out;
    }
}
