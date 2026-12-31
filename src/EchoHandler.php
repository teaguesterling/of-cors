<?php
declare(strict_types=1);

namespace OfCors;

use OfCors\Cache\TypeClass;

/** POST /serve: returns the body the browser posted, with the CORS headers the user chose. */
final class EchoHandler
{
    /**
     * @param array<string,mixed> $server like $_SERVER
     * @param array<string,mixed> $post like $_POST
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    public static function handle(array $server, array $post, int $now, ?\Closure $insertBase = null): array
    {
        $r = self::run($server, $post, $now, $insertBase ?? HtmlBase::insert(...));
        $r['headers']['Cache-Control'] = 'no-store';
        return $r;
    }

    /**
     * @param \Closure(string,string):string $insertBase
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    private static function run(array $server, array $post, int $now, \Closure $insertBase): array
    {
        if (($server['REQUEST_METHOD'] ?? '') !== 'POST') {
            return Respond::plain(405, 'Use POST.');
        }
        // The app host is the only caller. Never reflect: compare to one fixed value.
        if (($server['HTTP_ORIGIN'] ?? null) !== 'https://' . Config::get('APP_HOST')) {
            return Respond::plain(403, 'Not allowed.');
        }
        $token = $post['token'] ?? null;
        // The signature, age and host. No database yet: an invalid token is refused without one.
        $found = is_string($token) ? Token::check($token, (string) Config::get('ECHO_HOST'), $now) : null;
        if ($found === null) {
            return Respond::plain(403, 'Not allowed.');
        }

        $body = $post['body'] ?? null;
        $cors = $post['cors'] ?? [];
        $base = $post['base'] ?? null;
        $type = $post['type'] ?? 'text/html';
        if (!is_string($body) || !is_array($cors) || ($base !== null && !is_string($base)) || !is_string($type)) {
            return Respond::plain(400, 'Bad request.');
        }
        $contentType = TypeClass::header($type);
        if ($contentType === null) {
            return Respond::plain(400, 'This content type is not allowed.');
        }
        $policy = HeaderPolicy::check(array_map(fn ($v) => is_string($v) ? $v : "\0", $cors));
        if (!$policy['ok']) {
            return Respond::plain(400, implode("\n", $policy['errors']));
        }
        if ($base !== null && $base !== '' && (!preg_match('#^https?://#i', $base) || TargetUrl::parse($base) === null)) {
            return Respond::plain(400, 'Bad base URL.');
        }

        // Last of the checks, because it uses the token up and is the first use of the database.
        if (!Token::consume($found)) {
            return Respond::plain(403, 'Not allowed.');
        }
        if ($base !== null && $base !== '' && TypeClass::of($type) === 'html') {
            $body = $insertBase($body, $base);   // after the token, so a replay never reaches the parser
        }

        return [
            'status' => 200,
            'headers' => $policy['headers'] + Respond::safeHeaders() + ['Content-Type' => $contentType],
            'body' => $body,
        ];
    }
}
