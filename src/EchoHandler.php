<?php
declare(strict_types=1);

namespace OfCors;

/** POST /serve: returns the body the browser posted, with the CORS headers the user chose. */
final class EchoHandler
{
    /**
     * @param array<string,mixed> $server like $_SERVER
     * @param array<string,mixed> $post like $_POST
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    public static function handle(array $server, array $post, int $now): array
    {
        if (($server['REQUEST_METHOD'] ?? '') !== 'POST') {
            return Respond::plain(405, 'Use POST.');
        }
        // The app host is the only caller. Never reflect: compare to one fixed value.
        if (($server['HTTP_ORIGIN'] ?? null) !== 'https://' . Config::get('APP_HOST')) {
            return Respond::plain(403, 'Not allowed.');
        }
        $token = $post['token'] ?? null;
        if (!is_string($token)) {
            return Respond::plain(403, 'Not allowed.');
        }

        $body = $post['body'] ?? null;
        $cors = $post['cors'] ?? [];
        $base = $post['base'] ?? null;
        if (!is_string($body) || !is_array($cors) || ($base !== null && !is_string($base))) {
            return Respond::plain(400, 'Bad request.');
        }
        $policy = HeaderPolicy::check(array_map(fn ($v) => is_string($v) ? $v : "\0", $cors));
        if (!$policy['ok']) {
            return Respond::plain(400, implode("\n", $policy['errors']));
        }
        if ($base !== null && $base !== '') {
            try {
                $body = HtmlBase::insert($body, $base);
            } catch (\InvalidArgumentException) {
                return Respond::plain(400, 'Bad base URL.');
            }
        }

        // Last, because it uses the token up.
        if (!Token::verify($token, (string) Config::get('ECHO_HOST'), $now)) {
            return Respond::plain(403, 'Not allowed.');
        }

        return [
            'status' => 200,
            'headers' => $policy['headers'] + Respond::safeHeaders() + ['Content-Type' => 'text/html; charset=utf-8'],
            'body' => $body,
        ];
    }
}
