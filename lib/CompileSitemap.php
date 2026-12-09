<?php

declare(strict_types=1);

/** sitemap.xml rendering. */
final class CompileSitemap
{
    /**
     * @param list<array<string, mixed>> $entries
     */
    public static function build(array $entries): string
    {
        $body = '';
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $loc = $entry['loc'] ?? '';
            if (!is_string($loc) || $loc === '') {
                continue;
            }
            $last = $entry['lastmod'] ?? '';
            if (!is_string($last)) {
                $last = '';
            }
            $loc = htmlspecialchars($loc, ENT_QUOTES, 'UTF-8');
            $last = htmlspecialchars($last, ENT_QUOTES, 'UTF-8');
            $links = '';
            foreach (is_array($entry['alternates'] ?? null) ? $entry['alternates'] : [] as $alt) {
                // Plugins may write {lang, href}; core entries use {hreflang, href}.
                $hreflang = is_array($alt) ? ($alt['hreflang'] ?? $alt['lang'] ?? null) : null;
                if (!is_array($alt) || !is_string($hreflang) || $hreflang === '' || !is_string($alt['href'] ?? null)) {
                    continue;
                }
                $links .= '<xhtml:link rel="alternate" hreflang="' . htmlspecialchars($hreflang, ENT_QUOTES, 'UTF-8')
                    . '" href="' . htmlspecialchars($alt['href'], ENT_QUOTES, 'UTF-8') . '"/>';
                $hasAlternates = true;
            }
            $extra = '';
            foreach (array_slice(array_filter(is_array($entry['images'] ?? null) ? $entry['images'] : [], 'is_string'), 0, SiteSpeed::MAX_SITEMAP_IMAGES) as $img) {
                $extra .= '<image:image><image:loc>' . htmlspecialchars($img, ENT_QUOTES, 'UTF-8') . '</image:loc></image:image>';
                $hasImages = true;
            }
            $changefreq = $entry['changefreq'] ?? null;
            if (is_string($changefreq) && in_array($changefreq, ['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never'], true)) {
                $extra .= "<changefreq>{$changefreq}</changefreq>";
            }
            $priority = $entry['priority'] ?? null;
            if ((is_int($priority) || is_float($priority) || (is_string($priority) && is_numeric($priority))) && $priority >= 0 && $priority <= 1) {
                $extra .= '<priority>' . number_format((float) $priority, 1, '.', '') . '</priority>';
            }
            $note = '';
            if (is_array($entry['anchors'] ?? null) && $entry['anchors'] !== []) {
                $names = array_map(static fn ($a): string => '#' . trim((string) preg_replace('/-{2,}/', '-', (string) $a), '-'), $entry['anchors']);
                $note = '<!-- sections: ' . str_replace(['<', '>'], '', implode(' ', $names)) . ' -->';
            }
            $body .= "<url><loc>{$loc}</loc><lastmod>{$last}</lastmod>{$extra}{$links}</url>{$note}\n";
        }
        $xhtml = (!empty($hasAlternates) ? ' xmlns:xhtml="http://www.w3.org/1999/xhtml"' : '')
            . (!empty($hasImages) ? ' xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"' : '');
        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\"{$xhtml}>\n"
            . $body
            . "</urlset>\n";
    }
}
