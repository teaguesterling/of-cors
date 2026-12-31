<?php
declare(strict_types=1);

namespace OfCors\Tests\Cache;

use OfCors\Cache\RelayClient;

/** An in-memory stand-in for the utote relay's document routes, with its 1 MiB document limit. */
final class StubRelay implements RelayClient
{
    /** @var array<string,string> path => JSON text */
    private array $docs = [];
    public int $failOnPut = 0;
    private int $puts = 0;

    public function request(string $method, string $path, ?array $json = null): array
    {
        if (!preg_match('#^/ns/[^/]+/[^/]+/[^/]+/docs/[a-z_]+/([A-Za-z0-9._-]+)$#D', $path)) {
            return ['status' => 422, 'json' => ['error' => 'invalid']];
        }
        switch ($method) {
            case 'PUT':
                $this->puts++;
                if ($this->failOnPut > 0 && $this->puts === $this->failOnPut) {
                    return ['status' => 503, 'json' => ['error' => 'engine_unavailable']];
                }
                $text = json_encode($json, JSON_THROW_ON_ERROR);
                if (strlen($text) > 1048576) {
                    return ['status' => 413, 'json' => ['error' => 'too_large']];
                }
                $this->docs[$path] = $text;
                return ['status' => 200, 'json' => ['version' => 1]];
            case 'GET':
                return isset($this->docs[$path])
                    ? ['status' => 200, 'json' => ['body' => json_decode($this->docs[$path], true)]]
                    : ['status' => 404, 'json' => ['error' => 'not_found']];
            case 'DELETE':
                if (!isset($this->docs[$path])) {
                    return ['status' => 404, 'json' => ['error' => 'not_found']];
                }
                unset($this->docs[$path]);
                return ['status' => 200, 'json' => ['deleted' => true]];
        }
        return ['status' => 405, 'json' => null];
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->docs);
    }

    public function largestDocument(): int
    {
        return $this->docs === [] ? 0 : max(array_map('strlen', $this->docs));
    }

    public function dropPart(): void
    {
        foreach (array_keys($this->docs) as $p) {
            if (str_contains($p, '/page_parts/')) {
                unset($this->docs[$p]);
                return;
            }
        }
    }
}
