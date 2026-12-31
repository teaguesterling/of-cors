<?php
declare(strict_types=1);

namespace OfCors\Cache;

/** One JSON request to the utote relay. */
interface RelayClient
{
    /** @return array{status:int,json:?array} */
    public function request(string $method, string $path, ?array $json = null): array;
}
