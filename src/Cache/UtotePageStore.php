<?php
declare(strict_types=1);

namespace OfCors\Cache;

/**
 * Pages in plain utote collections. The relay limits one document to 1 MiB of JSON, so a page
 * is a header document in `pages` and up to three base64 parts in `page_parts`.
 * Needs a namespace with allow_plain on, and both collections declared with sealed:false.
 */
final class UtotePageStore extends BasePageStore
{
    private const PART_BYTES = 600000;   // 800000 base64 characters: under the 1 MiB document limit

    /** @param \Closure():int $clock */
    public function __construct(private RelayClient $relay, private string $ns, \Closure $clock, ?AbuseLog $log = null)
    {
        parent::__construct($clock, $log);
        if (!preg_match('#^[a-z0-9][a-z0-9._-]{0,63}/[a-z0-9][a-z0-9._-]{0,63}/[a-z0-9][a-z0-9._-]{0,63}$#D', $ns)) {
            throw new \InvalidArgumentException('namespace must be provider/app/instance');
        }
    }

    private function path(string $collection, string $key): string
    {
        return "/ns/{$this->ns}/docs/$collection/$key";
    }

    protected function write(string $id, array $meta, string $body): void
    {
        $parts = $body === '' ? [''] : str_split($body, self::PART_BYTES);
        $written = [];
        try {
            foreach ($parts as $i => $part) {
                $key = "$id-$i";
                $this->must($this->relay->request('PUT', $this->path('page_parts', $key), ['d' => base64_encode($part)]));
                $written[] = $key;
            }
            // The header goes last: a page is visible only when every part is in place.
            $this->must($this->relay->request('PUT', $this->path('pages', $id), $meta + ['parts' => count($parts)]));
        } catch (\Throwable $e) {
            foreach ($written as $key) {
                $this->relay->request('DELETE', $this->path('page_parts', $key));
            }
            throw $e instanceof \RuntimeException ? $e : new \RuntimeException('The page could not be stored.', 0, $e);
        }
    }

    protected function read(string $id): ?array
    {
        $r = $this->relay->request('GET', $this->path('pages', $id));
        $meta = $r['json']['body'] ?? null;
        if ($r['status'] !== 200 || !is_array($meta) || !isset($meta['parts'], $meta['account'], $meta['type'], $meta['size'], $meta['expires'])) {
            return null;
        }
        $body = '';
        for ($i = 0; $i < (int) $meta['parts']; $i++) {
            $p = $this->relay->request('GET', $this->path('page_parts', "$id-$i"));
            $d = $p['json']['body']['d'] ?? null;
            $raw = (is_string($d) && $p['status'] === 200) ? base64_decode($d, true) : false;
            if ($raw === false) {
                return null; // a missing or damaged part: never serve half a page
            }
            $body .= $raw;
        }
        if (strlen($body) !== (int) $meta['size']) {
            return null;
        }
        return ['meta' => [
            'account' => (string) $meta['account'], 'type' => (string) $meta['type'], 'size' => (int) $meta['size'],
            'created' => (int) ($meta['created'] ?? 0), 'expires' => (int) $meta['expires'],
        ], 'body' => $body];
    }

    protected function remove(string $id): bool
    {
        $r = $this->relay->request('GET', $this->path('pages', $id));
        $parts = (int) ($r['json']['body']['parts'] ?? 0);
        // Header first, so the page is gone before its parts are.
        $ok = $this->relay->request('DELETE', $this->path('pages', $id))['status'] === 200;
        for ($i = 0; $i < $parts; $i++) {
            $this->relay->request('DELETE', $this->path('page_parts', "$id-$i"));
        }
        return $ok;
    }

    /** @param array{status:int,json:?array} $r */
    private function must(array $r): void
    {
        if ($r['status'] !== 200) {
            throw new \RuntimeException('The store refused the write (status ' . $r['status'] . ').');
        }
    }
}
