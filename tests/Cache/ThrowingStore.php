<?php
declare(strict_types=1);

namespace OfCors\Tests\Cache;

use OfCors\Cache\PageStore;

final class ThrowingStore implements PageStore
{
    public function put(string $account, string $contentType, string $body): string
    {
        throw new \RuntimeException('down');
    }

    public function get(string $id): ?array
    {
        throw new \RuntimeException('down');
    }

    public function delete(string $id, string $account): bool
    {
        throw new \RuntimeException('down');
    }

    public function takedown(string $id, string $reason): bool
    {
        throw new \RuntimeException('down');
    }
}
