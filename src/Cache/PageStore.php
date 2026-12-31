<?php
declare(strict_types=1);

namespace OfCors\Cache;

interface PageStore
{
    public const MAX_BYTES = 1048576;       // 1 MiB
    public const LIFETIME = 7 * 86400;      // 7 days

    /**
     * Stores a page and returns its 26-character id.
     * @throws \InvalidArgumentException for a type that is not on the lists or a body over 1 MiB
     */
    public function put(string $account, string $contentType, string $body): string;

    /** @return array{type:string,body:string}|null null for an unknown, expired or malformed id */
    public function get(string $id): ?array;

    /** Only the owner may delete. */
    public function delete(string $id, string $account): bool;

    /** Removes a page by id, whoever owns it, and logs it. */
    public function takedown(string $id, string $reason): bool;
}
