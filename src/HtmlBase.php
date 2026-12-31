<?php
declare(strict_types=1);

namespace OfCors;

use Dom\HTMLDocument;
use Uri\WhatWg\Url;

/** Puts a <base> first in <head>, using the HTML parser, never string search. */
final class HtmlBase
{
    /**
     * @throws \InvalidArgumentException when $targetBase is not an http(s) URL
     */
    public static function insert(string $html, string $targetBase): string
    {
        $base = self::parseHttp($targetBase)
            ?? throw new \InvalidArgumentException('targetBase must be an http or https URL');

        $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $head = $doc->head;
        if ($head === null) { // the parser makes a head for any document, so this is a guard only
            throw new \RuntimeException('document has no head');
        }

        // A base the page already has keeps its meaning: resolve it against the target.
        $href = $base->toAsciiString();
        $target = null;
        $hrefSeen = false;
        foreach (iterator_to_array($doc->getElementsByTagName('base')) as $old) {
            if ($old->namespaceURI !== 'http://www.w3.org/1999/xhtml') {
                continue; // an svg or math element named base is not an HTML base
            }
            // A browser uses the first base that has an href, and the first that has a target.
            if (!$hrefSeen && $old->hasAttribute('href')) {
                $hrefSeen = true;
                $resolved = Url::parse($old->getAttribute('href'), $base);
                if ($resolved !== null && self::isHttp($resolved)) {
                    $href = $resolved->toAsciiString();
                }
            }
            if ($target === null && $old->hasAttribute('target')) {
                $target = $old->getAttribute('target');
            }
            $old->remove();
        }

        $el = $doc->createElement('base');
        $el->setAttribute('href', $href);
        if ($target !== null) {
            $el->setAttribute('target', $target);
        }
        $head->insertBefore($el, $head->firstChild);

        return $doc->saveHtml();
    }

    private static function parseHttp(string $u): ?Url
    {
        if (!preg_match('#^https?://#i', $u)) {
            return null;
        }
        $url = Url::parse($u);
        return ($url !== null && self::isHttp($url)) ? $url : null;
    }

    private static function isHttp(Url $u): bool
    {
        return in_array($u->getScheme(), ['http', 'https'], true);
    }
}
