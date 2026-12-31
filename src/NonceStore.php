<?php
declare(strict_types=1);

namespace OfCors;

/** Remembers token nonces so each token works once. */
interface NonceStore
{
    /** Returns true the first time a nonce is seen, false after that. `$expires` is a Unix time. */
    public function consume(string $nonce, int $expires): bool;
}
