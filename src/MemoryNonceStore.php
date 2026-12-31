<?php
declare(strict_types=1);

namespace OfCors;

final class MemoryNonceStore implements NonceStore
{
    /** @var array<string,int> */
    private array $seen = [];

    public function consume(string $nonce, int $expires): bool
    {
        if (isset($this->seen[$nonce])) {
            return false;
        }
        $this->seen[$nonce] = $expires;
        return true;
    }
}
