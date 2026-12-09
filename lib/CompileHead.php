<?php

declare(strict_types=1);

/** Head metadata: html lang, og:locale, robots/canonical/Open Graph/Twitter/hreflang tags, structured data. */
final class CompileHead
{
    /** Set the lang attribute on <html> to the page's language. */
    public static function setHtmlLang(string $html, string $lang): string
    {
        if ($lang === '' || !preg_match('/<html\b[^>]*>/i', $html, $m)) {
            return $html;
        }
        $tag = $m[0];
        $new = preg_match('/\blang\s*=/i', $tag)
            ? preg_replace('/\blang\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', 'lang="' . $lang . '"', $tag, 1)
            : preg_replace('/<html\b/i', '<html lang="' . $lang . '"', $tag, 1);
        return $new === null ? $html : substr_replace($html, $new, (int) strpos($html, $tag), strlen($tag));
    }

    /** og:locale from a language code: "nb" -> nb_NO, "en-gb" -> en_GB. Codes with no known region are left out. */
    public static function ogLocale(string $lang): string
    {
        $lang = strtolower(str_replace('_', '-', trim($lang)));
        if (preg_match('/^([a-z]{2,3})-([a-z]{2})$/', $lang, $m)) {
            return $m[1] . '_' . strtoupper($m[2]);
        }
        $regions = [
            'en' => 'US', 'nb' => 'NO', 'no' => 'NO', 'nn' => 'NO', 'sv' => 'SE', 'da' => 'DK', 'fi' => 'FI', 'de' => 'DE',
            'fr' => 'FR', 'es' => 'ES', 'it' => 'IT', 'nl' => 'NL', 'pt' => 'PT', 'pl' => 'PL', 'is' => 'IS', 'cs' => 'CZ',
            'ja' => 'JP', 'zh' => 'CN', 'ko' => 'KR', 'ru' => 'RU', 'ar' => 'AR', 'tr' => 'TR', 'el' => 'GR', 'hu' => 'HU',
        ];
        $base = explode('-', $lang)[0];
        if ($base === 'no') {
            $base = 'nb';
        }
        return isset($regions[$base]) ? $base . '_' . $regions[$lang === 'no' ? 'nb' : $base] : '';
    }

    /**
     * Add robots, canonical, Open Graph and Twitter tags to <head>. Runs after the media rewrite so
     * og:image is never inlined as a data URI. A tag the template already outputs is left alone.
     *
     * @param array<string, mixed> $meta
     */
    public static function injectHeadMeta(string $html, array $meta, bool $preview, bool $core = true): string
    {
        if (stripos($html, '</head>') === false) {
            return $html;
        }
        $has = static fn (string $attr, string $value): bool => preg_match(
            '/<(?:meta|link)\b[^>]*\b' . $attr . '\s*=\s*["\']?' . preg_quote($value, '/') . '["\'\s>]/i',
            $html
        ) === 1;
        $esc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

        $canonical = (string) ($meta['canonical'] ?? '');
        $origin = preg_match('#^(https?://[^/?\#]+)#i', $canonical, $m) ? $m[1] : '';
        $title = (string) ($meta['og_title'] ?? '');
        $description = trim((string) ($meta['seo_description'] ?? ''));
        $image = MediaStore::shareUrl((string) ($meta['og_image'] ?? ''), $preview, $origin);
        $size = $image !== '' ? MediaStore::shareSize((string) ($meta['og_image'] ?? '')) : null;
        $imageAlt = $image !== '' ? trim((string) ($meta['og_image_alt'] ?? '')) : '';
        if ($image === '' && !$preview && $core) {
            // No sharing image of its own: use the card made at publish time (OgCard), when there is one.
            $card = OgCard::url((string) ($meta['slug'] ?? ''), $origin !== '' ? $origin : SiteFiles::siteUrl());
            if ($card !== '') {
                $image = $card;
                $size = ['width' => OgCard::W, 'height' => OgCard::H];
                $imageAlt = $title;
            }
        }
        $siteName = trim((string) ($meta['site_name'] ?? ''));
        $htmlLang = preg_match('/<html\b[^>]*\blang\s*=\s*["\']?([A-Za-z0-9-]+)/i', $html, $lm) ? $lm[1] : '';
        $locale = $htmlLang !== '' ? self::ogLocale($htmlLang) : '';
        $lang = $htmlLang;

        $tags = [];
        if (!$core) {
            // Only the head.tags filter below adds tags.
            $canonical = '';
            $meta['alternates'] = [];
            $title = $description = $image = $imageAlt = $siteName = $locale = '';
            $size = null;
            $meta['noindex'] = false;
        }
        if (!empty($meta['noindex']) && !$has('name', 'robots')) {
            $tags[] = '<meta name="robots" content="noindex">';
        }
        if ($canonical !== '' && !$has('rel', 'canonical')) {
            $tags[] = '<link rel="canonical" href="' . $esc($canonical) . '">';
        }
        // hreflang needs full addresses, so it waits until the site address is known.
        if (!empty($meta['alternates']) && preg_match('/<link\b[^>]*\bhreflang\s*=/i', $html) !== 1) {
            foreach ($meta['alternates'] as $alt) {
                $href = SiteFiles::absolute((string) $alt['path']);
                if (preg_match('#^https?://#i', $href)) {
                    $tags[] = '<link rel="alternate" hreflang="' . $esc((string) $alt['hreflang']) . '" href="' . $esc($href) . '">';
                }
            }
        }
        $og = [
            'og:type' => trim((string) ($meta['og_type'] ?? '')) ?: 'website',
            'og:title' => $title,
            'og:description' => $description,
            'og:url' => $canonical,
            'og:image' => $image,
            'og:image:width' => $size !== null ? (string) $size['width'] : '',
            'og:image:height' => $size !== null ? (string) $size['height'] : '',
            'og:image:alt' => $imageAlt,
            'og:site_name' => $siteName,
            'og:locale' => $locale,
        ];
        if (!$core) {
            $og = [];
        }
        foreach ($og as $property => $value) {
            if ($value !== '' && !$has('property', $property)) {
                $tags[] = '<meta property="' . $property . '" content="' . $esc($value) . '">';
            }
        }
        $twitter = [
            'twitter:card' => $image !== '' ? 'summary_large_image' : 'summary',
            'twitter:title' => $title,
            'twitter:description' => $description,
            'twitter:image' => $image,
            'twitter:image:alt' => $imageAlt,
        ];
        if (!$core) {
            $twitter = [];
        }
        foreach ($twitter as $name => $value) {
            if ($value !== '' && !$has('name', $name)) {
                $tags[] = '<meta name="' . $name . '" content="' . $esc($value) . '">';
            }
        }
        if ($core) {
            $tags = array_merge($tags, Fonts::preloadTags($preview), DiscoveryFiles::headTags($meta, $preview), SiteIcon::headTags($preview), SiteSpeed::headTags($html, $preview));
            if (!$preview) {
                $tags = array_merge($tags, StructuredData::tags(StructuredData::nodes($meta, $lang, $image, $html)));
            }
        }
        $filteredTags = PluginHooks::filter(PluginHooks::HEAD_TAGS, $tags, ['preview' => $preview, 'meta' => $meta]);
        if (is_array($filteredTags)) {
            $tags = array_values(array_filter($filteredTags, static fn ($t): bool => is_string($t) && $t !== ''));
        }
        if ($tags === []) {
            return $html;
        }
        // Before the first inline <style>/<script> in <head>, so styles stay last in the head.
        $headEnd = (int) stripos($html, '</head>');
        $at = $headEnd;
        if (preg_match('/<(?:style|script)\b/i', $html, $m, PREG_OFFSET_CAPTURE) && $m[0][1] < $headEnd) {
            $at = (int) $m[0][1];
        }
        return substr($html, 0, $at) . implode("\n", $tags) . "\n" . substr($html, $at);
    }
}
