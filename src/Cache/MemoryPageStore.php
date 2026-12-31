<?php
declare(strict_types=1);

namespace OfCors\Cache;

final class MemoryPageStore extends BasePageStore
{
    /** @var array<string,array{meta:array,body:string}> */
    private array $pages = [];

    protected function write(string $id, array $meta, string $body): void
    {
        $this->pages[$id] = ['meta' => $meta, 'body' => $body];
    }

    protected function read(string $id): ?array
    {
        return $this->pages[$id] ?? null;
    }

    protected function remove(string $id): bool
    {
        $had = isset($this->pages[$id]);
        unset($this->pages[$id]);
        return $had;
    }
}
