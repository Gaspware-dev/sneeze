<?php

declare(strict_types=1);

/**
 * Files and links that help search engines, AI assistants and curious people find out what a site is about.
 * Each one is switched on separately in Settings > Search engines & AI, and written on every publish:
 *
 * - A Markdown copy of every published page next to it (about.html gets about.md), announced with
 *   <link rel="alternate" type="text/markdown"> in the page head.
 * - llms-full.txt: the site summary, contact details and the full text of every page in one file.
 * - humans.txt: who is behind the site, from Site details, with a link in the head.
 * - A describedby link in every page head pointing at llms.txt (or llms-full.txt).
 *
 * Pages marked noindex and the 404 page are left out. Sneeze only replaces and removes files it wrote itself.
 */
final class DiscoveryFiles
{
    public const LLMS_FULL = 'llms-full.txt';
    public const HUMANS = 'humans.txt';

    private const CACHE_VERSION = 1;

    /** Markdown path for a page: about.html becomes about.md. */
    public static function markdownPath(string $slug): string
    {
        $path = Compiler::outputPath($slug);
        return (string) preg_replace('/\.html?$/i', '', $path) . '.md';
    }

    /**
     * Link tags for a page head. Empty in the studio preview and for plugin documents without a page row.
     *
     * @param array<string, mixed> $meta the page context
     * @return list<string>
     */
    public static function headTags(array $meta, bool $preview): array
    {
        if ($preview) {
            return [];
        }
        $s = SiteFiles::settings();
        $esc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $url = static fn (string $path): string => SiteFiles::absolute(Compiler::absoluteUrl($path));
        $tags = [];
        $id = (int) ($meta['id'] ?? 0);
        if ($s['markdown_pages'] && $id > 0 && empty($meta['noindex']) && $id !== $s['not_found_page_id']) {
            $tags[] = '<link rel="alternate" type="text/markdown" href="' . $esc($url(self::markdownPath((string) ($meta['slug'] ?? 'index')))) . '">';
        }
        if ($s['describedby_link'] && ($s['llms_enabled'] || $s['llms_full_enabled'])) {
            $file = $s['llms_enabled'] ? 'llms.txt' : self::LLMS_FULL;
            $tags[] = '<link rel="describedby" type="text/plain" href="' . $esc($url($file)) . '" title="' . $esc($file) . '">';
        }
        if ($s['humans_enabled']) {
            $tags[] = '<link rel="author" type="text/plain" href="' . $esc($url(self::HUMANS)) . '">';
        }
        return $tags;
    }

    /**
     * Paths of every discovery file that exists, for the deploy list.
     *
     * @return list<string>
     */
    public static function paths(): array
    {
        $out = [self::LLMS_FULL, self::HUMANS];
        foreach (Database::pdo()->query('SELECT published_slug FROM pages WHERE published_slug IS NOT NULL AND archived_at IS NULL')->fetchAll(PDO::FETCH_COLUMN) as $slug) {
            $out[] = self::markdownPath((string) $slug);
        }
        return $out;
    }

    /**
     * Write, refresh or remove every discovery file to match the settings. Called on every publish and save.
     *
     * @return array<string, string> what happened, per file
     */
    public static function write(Publisher $publisher): array
    {
        return SiteFiles::batch(static function () use ($publisher): array {
            $s = SiteFiles::settings();
            $report = [];

            $pages = ($s['markdown_pages'] || $s['llms_full_enabled']) ? self::pages($publisher, $s) : [];
            $report['Markdown pages'] = self::writeMarkdownPages($publisher, $s['markdown_pages'] ? $pages : []);

            if ($s['llms_full_enabled']) {
                $report[self::LLMS_FULL] = SiteFiles::writeManaged($publisher, self::LLMS_FULL, self::llmsFullTxt($pages), false);
            } else {
                $report[self::LLMS_FULL] = SiteFiles::removeGenerated($publisher, self::LLMS_FULL);
            }
            if ($s['humans_enabled']) {
                $report[self::HUMANS] = SiteFiles::writeManaged($publisher, self::HUMANS, self::humansTxt(), false);
            } else {
                $report[self::HUMANS] = SiteFiles::removeGenerated($publisher, self::HUMANS);
            }
            return $report;
        });
    }

    /**
     * The published, indexable pages with their Markdown.
     *
     * @param array<string, mixed> $s
     * @return list<array{path: string, title: string, description: string, url: string, markdown: string, lang: string}>
     */
    private static function pages(Publisher $publisher, array $s): array
    {
        $cache = self::loadCache();
        $fresh = [];
        $out = [];
        $multilingual = Languages::enabled();
        foreach (PageRepository::active() as $page) {
            $published = (string) ($page['published_slug'] ?? '');
            if ($published === '' || !empty($page['noindex']) || (int) $page['id'] === $s['not_found_page_id']) {
                continue;
            }
            $full = $publisher->siteFile(Compiler::outputPath($published));
            $html = $full !== null && is_file($full) ? file_get_contents($full) : false;
            if (!is_string($html)) {
                continue;
            }
            $url = SiteFiles::absolute(Compiler::absoluteUrl(Compiler::pageUrl($published)));
            $key = md5($url . "\0" . $html);
            $body = $fresh[$key] = $cache[$key] ?? HtmlToMarkdown::convert($html, $url);
            $title = trim((string) ($page['seo_title'] ?? '')) ?: (string) $page['title'];
            $description = trim((string) ($page['seo_description'] ?? ''));
            if (!str_starts_with($body, '# ')) {
                $body = '# ' . self::oneLine($title) . "\n\n" . ($description !== '' ? '> ' . self::oneLine($description) . "\n\n" : '') . $body;
            }
            $out[] = [
                'path' => self::markdownPath($published),
                'title' => $title,
                'description' => $description,
                'url' => $url,
                'markdown' => rtrim($body) . "\n",
                'lang' => $multilingual ? Languages::pageLang($page) : '',
            ];
        }
        if ($fresh !== $cache) {
            self::saveCache($fresh);
        }
        return $out;
    }

    /**
     * Write the .md copies and remove the ones Sneeze wrote earlier that no page needs now.
     *
     * @param list<array{path: string, markdown: string}> $pages
     */
    private static function writeMarkdownPages(Publisher $publisher, array $pages): string
    {
        $counts = ['written' => 0, 'unchanged' => 0, 'skipped' => 0, 'removed' => 0];
        $wanted = [];
        foreach ($pages as $page) {
            $wanted[$page['path']] = true;
            $result = SiteFiles::writeManaged($publisher, $page['path'], $page['markdown'], false);
            $counts[str_starts_with($result, 'skipped') ? 'skipped' : $result]++;
        }
        foreach (SiteFiles::writtenPaths() as $path) {
            if (str_ends_with($path, '.md') && !isset($wanted[$path]) && SiteFiles::removeGenerated($publisher, $path) === 'removed') {
                $counts['removed']++;
            }
        }
        if (array_sum($counts) === 0) {
            return 'off';
        }
        $parts = [];
        foreach ($counts as $what => $n) {
            if ($n > 0) {
                $parts[] = $n . ' ' . $what;
            }
        }
        return implode(', ', $parts);
    }

    /**
     * llms-full.txt: the same layout as llms.txt, but with the full text of every page.
     *
     * @param list<array{title: string, url: string, markdown: string, lang: string}> $pages
     */
    public static function llmsFullTxt(array $pages): string
    {
        $title = trim((string) Config::get(ConfigKeys::SITE_TITLE, ''));
        $out = '# ' . self::oneLine($title !== '' ? $title : 'Website') . "\n";
        $summary = trim(str_replace("\r\n", "\n", (string) Config::get(ConfigKeys::LLMS_SUMMARY, '')));
        if ($summary !== '') {
            $out .= "\n> " . str_replace("\n", "\n> ", $summary) . "\n";
        }
        $d = SiteDetails::tokens();
        $facts = [];
        foreach (['email' => 'Email', 'phone' => 'Phone', 'address' => 'Address', 'org_number' => 'Organization number'] as $key => $label) {
            if ((string) $d[$key] !== '') {
                $facts[] = '- ' . $label . ': ' . self::oneLine((string) $d[$key]);
            }
        }
        foreach ($d['social'] as $link) {
            $facts[] = '- ' . $link['label'] . ': ' . $link['url'];
        }
        if ($facts !== []) {
            $out .= "\n## Contact\n\n" . implode("\n", $facts) . "\n";
        }
        foreach ($pages as $page) {
            $out .= "\n---\n\n" . 'Source: ' . $page['url'] . ($page['lang'] !== '' ? ' (' . $page['lang'] . ')' : '') . "\n\n" . $page['markdown'];
        }
        return $out;
    }

    /** humans.txt: the people and tools behind the site, from Site details. */
    public static function humansTxt(): string
    {
        $d = SiteDetails::tokens();
        $title = trim((string) Config::get(ConfigKeys::SITE_TITLE, ''));
        $line = static fn (string $label, string $value): string => $value !== '' ? '    ' . $label . ': ' . self::oneLine($value) . "\n" : '';
        $out = "/* TEAM */\n"
            . $line('Name', (string) $d['legal_name'])
            . $line('Site', (string) $d['url'])
            . $line('Contact', (string) $d['email'])
            . $line('Phone', (string) $d['phone'])
            . $line('Location', (string) $d['address']);
        foreach ($d['social'] as $link) {
            $out .= $line($link['label'], $link['url']);
        }
        $out .= "\n/* SITE */\n"
            . $line('Title', $title)
            . $line('Last update', date('Y/m/d'))
            . $line('Standards', 'HTML5, CSS3')
            . $line('Software', 'Sneeze ' . Version::current());
        return $out;
    }

    private static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /**
     * Converted Markdown keyed by address and page HTML, so unchanged pages are not parsed on every publish.
     *
     * @return array<string, string>
     */
    private static function loadCache(): array
    {
        $raw = @file_get_contents(self::cachePath());
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || ($data['v'] ?? 0) !== self::CACHE_VERSION || !is_array($data['md'] ?? null)) {
            return [];
        }
        return array_filter($data['md'], 'is_string');
    }

    /** @param array<string, string> $md */
    private static function saveCache(array $md): void
    {
        $path = self::cachePath();
        $tmp = $path . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, json_encode(['v' => self::CACHE_VERSION, 'md' => $md], JSON_UNESCAPED_UNICODE)) !== false && !@rename($tmp, $path)) {
            @unlink($tmp);
        }
    }

    private static function cachePath(): string
    {
        return Config::dataDir() . '/markdown-cache.json';
    }
}
