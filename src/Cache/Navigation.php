<?php
declare(strict_types=1);

namespace OfCors\Cache;

/** Tells a top-level page load from a data fetch of the same URL, from request headers alone. */
final class Navigation
{
    /** @param array<string,string> $headers lower-case header name => value */
    public static function isNavigation(array $headers): bool
    {
        foreach (array_keys($headers) as $name) {
            if (str_starts_with($name, 'sec-fetch-')) {
                // A browser that sends Fetch Metadata is trusted on the destination alone.
                return strtolower(trim($headers['sec-fetch-dest'] ?? '')) === 'document';
            }
        }
        // An older browser: a page load asks for HTML and sends no Origin header.
        return !isset($headers['origin'])
            && isset($headers['accept'])
            && stripos($headers['accept'], 'text/html') !== false;
    }
}
