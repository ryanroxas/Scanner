<?php

declare(strict_types=1);

namespace App\Scanner\Html;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * A thin, forgiving wrapper over DOMDocument for the passive HTML checks
 * (SEO / accessibility). Parses real-world markup without throwing and exposes
 * the handful of queries those checks need. No network — it is handed HTML that
 * the Prober already fetched.
 */
final class HtmlDocument
{
    private ?DOMXPath $xpath = null;

    public function __construct(string $html)
    {
        $html = trim($html);
        if ($html === '') {
            return;
        }

        $dom = new DOMDocument;
        // Real pages are full of markup DOMDocument dislikes; swallow the noise
        // and parse best-effort. Force UTF-8 handling for the content encoding.
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $this->xpath = new DOMXPath($dom);
    }

    public function isEmpty(): bool
    {
        return $this->xpath === null;
    }

    /** First <title> text, trimmed, or null. */
    public function title(): ?string
    {
        return $this->firstText('//title');
    }

    /** content of <meta name="X"> (case-insensitive name), or null. */
    public function metaName(string $name): ?string
    {
        return $this->firstAttr(
            '//meta[translate(@name,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")='.self::lit(strtolower($name)).']',
            'content',
        );
    }

    /** content of <meta property="X"> (e.g. og:*), or null. */
    public function metaProperty(string $property): ?string
    {
        return $this->firstAttr('//meta[@property='.self::lit($property).']', 'content');
    }

    /** href of <link rel="X">, or null. */
    public function linkRel(string $rel): ?string
    {
        return $this->firstAttr(
            '//link[translate(@rel,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")='.self::lit(strtolower($rel)).']',
            'href',
        );
    }

    public function htmlLang(): ?string
    {
        return $this->firstAttr('//html', 'lang');
    }

    /** @return DOMElement[] */
    public function elements(string $tag): array
    {
        if ($this->xpath === null) {
            return [];
        }

        $out = [];
        foreach ($this->xpath->query('//'.$tag) ?: [] as $node) {
            if ($node instanceof DOMElement) {
                $out[] = $node;
            }
        }

        return $out;
    }

    public function count(string $xpathExpr): int
    {
        if ($this->xpath === null) {
            return 0;
        }

        $nodes = $this->xpath->query($xpathExpr);

        return $nodes ? $nodes->length : 0;
    }

    private function firstText(string $expr): ?string
    {
        if ($this->xpath === null) {
            return null;
        }
        $nodes = $this->xpath->query($expr);
        if (! $nodes || $nodes->length === 0) {
            return null;
        }
        $text = trim((string) $nodes->item(0)?->textContent);

        return $text === '' ? null : $text;
    }

    private function firstAttr(string $expr, string $attr): ?string
    {
        if ($this->xpath === null) {
            return null;
        }
        $nodes = $this->xpath->query($expr);
        if (! $nodes || $nodes->length === 0) {
            return null;
        }
        $node = $nodes->item(0);
        if (! $node instanceof DOMElement || ! $node->hasAttribute($attr)) {
            return null;
        }
        $value = trim($node->getAttribute($attr));

        return $value === '' ? null : $value;
    }

    /** XPath string literal, safe for values containing quotes. */
    private static function lit(string $value): string
    {
        if (! str_contains($value, "'")) {
            return "'".$value."'";
        }
        if (! str_contains($value, '"')) {
            return '"'.$value.'"';
        }

        return "concat('".str_replace("'", "',\"'\",'", $value)."')";
    }
}
