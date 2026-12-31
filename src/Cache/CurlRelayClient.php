<?php
declare(strict_types=1);

namespace OfCors\Cache;

final class CurlRelayClient implements RelayClient
{
    public function __construct(private string $baseUrl, private string $token)
    {
        $p = parse_url($baseUrl);
        $host = is_array($p) ? ($p['host'] ?? '') : '';
        $clean = !preg_match('/[\x00-\x20\x7f]/', $baseUrl);   // no space, tab, newline or control character
        $ok = $clean && is_array($p) && !isset($p['query']) && !isset($p['fragment']) && !str_contains($baseUrl, '#') && !str_contains($baseUrl, '?')
            && !isset($p['user']) && !isset($p['pass']) && $host !== ''
            && (($p['scheme'] ?? '') === 'https' || (($p['scheme'] ?? '') === 'http' && $host === '127.0.0.1'));
        if (!$ok) {
            throw new \InvalidArgumentException('The relay URL must be https (or http on 127.0.0.1 for tests).');
        }
    }

    public function request(string $method, string $path, ?array $json = null): array
    {
        $ch = curl_init(rtrim($this->baseUrl, '/') . $path);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->token, 'Content-Type: application/json'],
        ]);
        if ($json !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_THROW_ON_ERROR));
        }
        $text = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($text === false) {
            return ['status' => 0, 'json' => null];
        }
        $decoded = json_decode($text, true);
        return ['status' => $status, 'json' => is_array($decoded) ? $decoded : null];
    }
}
