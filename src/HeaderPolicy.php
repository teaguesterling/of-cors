<?php
declare(strict_types=1);

namespace OfCors;

/**
 * Whitelist and value checks for the CORS headers a user may ask for.
 * Nothing here reads a request header, so nothing is reflected.
 */
final class HeaderPolicy
{
    private const NAMES = [
        'access-control-allow-origin' => 'Access-Control-Allow-Origin',
        'access-control-allow-methods' => 'Access-Control-Allow-Methods',
        'access-control-allow-headers' => 'Access-Control-Allow-Headers',
        'access-control-max-age' => 'Access-Control-Max-Age',
        'access-control-allow-credentials' => 'Access-Control-Allow-Credentials',
        'access-control-expose-headers' => 'Access-Control-Expose-Headers',
    ];

    private const MAX_LENGTH = 256;
    /** printable ASCII only: no CR, LF, tab, controls, or Unicode separators */
    private const SAFE_VALUE = '/^[\x20-\x7E]+$/D';
    private const ORIGIN = '#^https?://[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?(:[0-9]{1,5})?$#D';
    private const TOKEN_LIST = "#^(?:[A-Za-z0-9!\#$%&'*+.^_`|~-]+)(?:, ?[A-Za-z0-9!\#$%&'*+.^_`|~-]+)*$#D";

    /** The canonical spelling of an allowed header name, or null. */
    public static function canonicalName(string $name): ?string
    {
        return self::NAMES[strtolower($name)] ?? null;
    }

    /**
     * @param array<string,string> $requested header name => value
     * @return array{ok:bool,headers:array<string,string>,errors:list<string>}
     */
    public static function check(array $requested): array
    {
        $errors = [];
        $headers = [];

        foreach ($requested as $name => $value) {
            $name = (string) $name;
            $canon = self::canonicalName($name);
            if ($canon === null) {
                $errors[] = "Header not allowed: " . self::show($name);
                continue;
            }
            if (isset($headers[$canon])) {
                $errors[] = "Header given twice: $canon";
                continue;
            }
            $value = (string) $value;
            $err = self::checkValue($canon, $value);
            if ($err !== null) {
                $errors[] = "$canon: $err";
                continue;
            }
            $headers[$canon] = $value;
        }

        if (
            $errors === []
            && ($headers['Access-Control-Allow-Origin'] ?? null) === '*'
            && ($headers['Access-Control-Allow-Credentials'] ?? null) === 'true'
        ) {
            $errors[] = 'Access-Control-Allow-Origin: * cannot be used with credentials';
        }

        if ($errors !== []) {
            return ['ok' => false, 'headers' => [], 'errors' => $errors];
        }
        return ['ok' => true, 'headers' => $headers, 'errors' => []];
    }

    private static function checkValue(string $canon, string $value): ?string
    {
        if (strlen($value) > self::MAX_LENGTH) {
            return 'value is longer than ' . self::MAX_LENGTH . ' characters';
        }
        if (!preg_match(self::SAFE_VALUE, $value)) {
            return 'value must be printable ASCII with no line break or tab';
        }
        return match ($canon) {
            'Access-Control-Allow-Origin' => ($value === '*' || preg_match(self::ORIGIN, $value))
                ? null : 'use * or scheme://host[:port]',
            'Access-Control-Allow-Credentials' => $value === 'true' ? null : 'the only valid value is true',
            'Access-Control-Max-Age' => preg_match('/^[0-9]{1,9}$/D', $value) ? null : 'use whole seconds',
            default => ($value === '*' || preg_match(self::TOKEN_LIST, $value))
                ? null : 'use a comma-separated list of names',
        };
    }

    /** Safe text for an error message. */
    private static function show(string $s): string
    {
        return substr(preg_replace('/[^\x20-\x7E]/', '?', $s) ?? '', 0, 64);
    }
}
