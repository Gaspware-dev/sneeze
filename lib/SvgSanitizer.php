<?php

declare(strict_types=1);

/**
 * Makes an SVG safe to serve from the site's own origin: no scripts, no event handlers, no embedded
 * documents, no external or script-bearing references. Anything that is not a plain, parseable SVG
 * document is refused (null).
 */
final class SvgSanitizer
{
    private const DROP_ELEMENTS = [
        'script', 'foreignobject', 'iframe', 'object', 'embed', 'audio', 'video', 'canvas',
        'handler', 'listener', 'set', 'animate', 'animatemotion', 'animatetransform',
    ];

    private const MAX_BYTES = 8 * 1024 * 1024;

    public static function clean(string $svg): ?string
    {
        if ($svg === '' || strlen($svg) > self::MAX_BYTES) {
            return null;
        }
        // DTDs and entities are how XML bombs and file reads hide; a real icon needs neither.
        if (preg_match('/<!(DOCTYPE|ENTITY)/i', $svg) === 1) {
            return null;
        }
        $prev = libxml_use_internal_errors(true);
        $doc = new DOMDocument();
        $ok = $doc->loadXML($svg, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok || $doc->documentElement === null || strtolower($doc->documentElement->localName) !== 'svg') {
            return null;
        }
        self::walk($doc->documentElement);
        $out = $doc->saveXML($doc->documentElement);
        return is_string($out) && $out !== '' ? $out : null;
    }

    /** Sanitize a file in place. False when it cannot be made safe (the file is left as it was). */
    public static function cleanFile(string $path): bool
    {
        $raw = @file_get_contents($path);
        $clean = is_string($raw) ? self::clean($raw) : null;
        if ($clean === null) {
            return false;
        }
        return $clean === $raw || file_put_contents($path, $clean) !== false;
    }

    private static function walk(DOMElement $el): void
    {
        foreach (iterator_to_array($el->childNodes) as $child) {
            if ($child instanceof DOMElement) {
                if (in_array(strtolower($child->localName), self::DROP_ELEMENTS, true)) {
                    $el->removeChild($child);
                    continue;
                }
                self::walk($child);
            } elseif ($child instanceof DOMProcessingInstruction) {
                $el->removeChild($child);
            }
        }
        foreach (iterator_to_array($el->attributes) as $attr) {
            $name = strtolower($attr->nodeName);
            $local = strtolower($attr->localName);
            $value = trim((string) $attr->value);
            if (str_starts_with($local, 'on')) {
                $el->removeAttributeNode($attr);
                continue;
            }
            if ($local === 'href' || $name === 'xlink:href' || $local === 'src') {
                // Only same-document fragments and inline raster images.
                if (!str_starts_with($value, '#') && preg_match('#^data:image/(png|jpe?g|gif|webp);base64,#i', $value) !== 1) {
                    $el->removeAttributeNode($attr);
                }
                continue;
            }
            // url(...) in styles and presentation attributes: fragments only. Also kills javascript:/expression().
            if (preg_match('/javascript:|expression\s*\(|@import|behaviou?r\s*:/i', $value) === 1
                || preg_match('/url\(\s*[\'"]?(?!#)/i', $value) === 1) {
                $el->removeAttributeNode($attr);
            }
        }
        if (strtolower($el->localName) === 'style') {
            $css = (string) $el->textContent;
            if (preg_match('/@import|javascript:|expression\s*\(|url\(\s*[\'"]?(?!#|data:image)/i', $css) === 1) {
                $el->textContent = '';
            }
        }
    }
}
