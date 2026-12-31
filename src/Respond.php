<?php
declare(strict_types=1);

namespace OfCors;

/** Headers that every response on the echo and cache hosts carries, and the one way to send a response. */
final class Respond
{
    /** @return array<string,string> */
    public static function safeHeaders(): array
    {
        return [
            'Content-Security-Policy' => 'sandbox allow-scripts allow-forms allow-popups',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ];
    }

    /** Call first in a front controller: headers go out before any code that can fail. */
    public static function begin(): void
    {
        ob_start();
        foreach (self::safeHeaders() as $name => $value) {
            header("$name: $value");
        }
        header_remove('Set-Cookie');
    }

    /**
     * @param array{status:int,headers:array<string,string>,body:string} $r
     */
    public static function send(array $r): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean(); // drop any stray output, such as a PHP warning
        }
        http_response_code($r['status']);
        foreach ($r['headers'] as $name => $value) {
            header("$name: $value");
        }
        header_remove('Set-Cookie');
        echo $r['body'];
    }

    /** A fixed-text response that carries the safe headers. */
    public static function plain(int $status, string $text): array
    {
        return [
            'status' => $status,
            'headers' => self::safeHeaders() + ['Content-Type' => 'text/plain; charset=utf-8'],
            'body' => $text,
        ];
    }
}
