<?php

declare(strict_types=1);

/**
 * Small speed helpers for the published site. Everything is static: no PHP runs when a visitor loads a page.
 *
 * - Instant page loads: a `speculationrules` script asks supporting browsers to prefetch same-site links when a
 *   visitor hovers or presses one ("moderate" eagerness). The studio folder is excluded. On by default.
 * - Preconnect: `<link rel="preconnect">` for up to three outside origins a page really loads from. On by default.
 * - Server rules: compression and browser caching, written as a marked block in the site's .htaccess and added to
 *   the generated nginx and Caddy rules. Off until switched on, because it edits the server file.
 * - Page tokens: {{page.updated}}, {{page.updated_text}} and {{page.reading_time}}.
 * - Image entries for sitemap.xml.
 *
 * Stored in config.json under "speed": {"speculation": bool, "preconnect": bool, "server": bool, "shared": bool, "minify_html": bool}.
 */
final class SiteSpeed
{
    public const BEGIN = '# BEGIN Sneeze speed (managed by the studio, edits here are overwritten)';
    public const END = '# END Sneeze speed';
    public const MAX_PRECONNECT = 3;
    public const MAX_SITEMAP_IMAGES = 50;

    /** @return array{speculation: bool, preconnect: bool, server: bool, shared: bool, minify_html: bool} */
    public static function stored(): array
    {
        $raw = Config::get(ConfigKeys::SPEED, []);
        $raw = is_array($raw) ? $raw : [];
        return [
            'speculation' => ($raw['speculation'] ?? true) !== false,
            'preconnect' => ($raw['preconnect'] ?? true) !== false,
            'server' => !empty($raw['server']),
            'shared' => !empty($raw['shared']),
            'minify_html' => !empty($raw['minify_html']),
        ];
    }

    /** @param array<string, mixed> $body */
    public static function save(array $body): void
    {
        $s = self::stored();
        foreach (array_keys($s) as $key) {
            if (array_key_exists($key, $body)) {
                $s[$key] = (bool) $body[$key];
            }
        }
        Config::set(ConfigKeys::SPEED, $s);
        Config::save();
    }

    // ---- Head tags ---------------------------------------------------------------------------

    /**
     * @return list<string>
     */
    public static function headTags(string $html, bool $preview): array
    {
        if ($preview) {
            return [];
        }
        $s = self::stored();
        $tags = [];
        if ($s['preconnect']) {
            foreach (self::preconnectOrigins($html) as $origin => $cors) {
                $tags[] = '<link rel="preconnect" href="' . htmlspecialchars($origin, ENT_QUOTES, 'UTF-8') . '"' . ($cors ? ' crossorigin' : '') . '>';
            }
        }
        if ($s['speculation']) {
            $tags[] = '<script type="speculationrules">' . self::speculationJson() . '</script>';
        }
        return $tags;
    }

    public static function speculationJson(): string
    {
        $base = rtrim(Config::siteWebBase(), '/');
        $studio = rtrim(ServerConfig::studioPath(), '/');
        $rules = ['prefetch' => [[
            'where' => ['and' => [
                ['href_matches' => $base . '/*'],
                ['not' => ['href_matches' => ($studio !== '' ? $studio : $base . '/studio') . '/*']],
                ['not' => ['selector_matches' => '[rel~=nofollow], [download]']],
            ]],
            'eagerness' => 'moderate',
        ]]];
        return (string) json_encode($rules, JSON_UNESCAPED_SLASHES);
    }

    /**
     * Outside origins the page loads scripts, styles, images or fonts from, most used first.
     *
     * @return array<string, bool> origin => needs crossorigin (fonts)
     */
    public static function preconnectOrigins(string $html): array
    {
        $own = (string) parse_url(SiteFiles::siteUrl(), PHP_URL_HOST);
        $count = [];
        $cors = [];
        $add = static function (string $url, bool $font) use (&$count, &$cors, $own): void {
            $url = html_entity_decode(trim($url), ENT_QUOTES);
            if (str_starts_with($url, '//')) {
                $url = 'https:' . $url;
            }
            $p = preg_match('#^https://#i', $url) === 1 ? parse_url($url) : false;
            if (!is_array($p) || empty($p['host']) || strtolower((string) $p['host']) === strtolower($own)) {
                return;
            }
            $origin = 'https://' . strtolower((string) $p['host']) . (isset($p['port']) ? ':' . $p['port'] : '');
            $count[$origin] = ($count[$origin] ?? 0) + 1;
            $cors[$origin] = ($cors[$origin] ?? false) || $font;
        };
        foreach ([
            '/<script\b[^>]*\bsrc=["\']([^"\']+)/i' => false,
            '/<link\b[^>]*\brel=["\']stylesheet["\'][^>]*\bhref=["\']([^"\']+)/i' => false,
            '/<img\b[^>]*\bsrc=["\']([^"\']+)/i' => false,
            '/<link\b[^>]*\brel=["\']preload["\'][^>]*\bhref=["\']([^"\']+)/i' => false,
        ] as $re => $font) {
            if (preg_match_all($re, $html, $m)) {
                foreach ($m[1] as $url) {
                    $add($url, $font);
                }
            }
        }
        if (preg_match_all('/url\(\s*["\']?(https?:[^)"\']+\.(?:woff2?|ttf|otf)[^)"\']*)/i', $html, $m)) {
            foreach ($m[1] as $url) {
                $add($url, true);
            }
        }
        // Do not repeat a hint the page already has.
        if (preg_match_all('/<link\b[^>]*\brel=["\'](?:preconnect|dns-prefetch)["\'][^>]*\bhref=["\']([^"\']+)/i', $html, $m)) {
            foreach ($m[1] as $url) {
                $p = parse_url(html_entity_decode($url, ENT_QUOTES));
                $origin = is_array($p) && !empty($p['host']) ? 'https://' . strtolower((string) $p['host']) . (isset($p['port']) ? ':' . $p['port'] : '') : '';
                unset($count[$origin]);
            }
        }
        arsort($count);
        $out = [];
        foreach (array_slice(array_keys($count), 0, self::MAX_PRECONNECT) as $origin) {
            $out[$origin] = $cors[$origin];
        }
        return $out;
    }

    // ---- Page tokens ---------------------------------------------------------------------------

    /**
     * {{page.updated}} (2026-12-03), {{page.updated_text}} (3 December 2026, in the page's language where PHP's
     * intl extension is available) and {{page.reading_time}} (whole minutes, at least 1). The date is the day
     * this version of the page was built, so a page that has not changed keeps its old date.
     *
     * @param array<string, mixed> $page
     * @return array{updated: string, updated_text: string, reading_time: int}
     */
    public static function pageTokens(array $page, string $lang): array
    {
        $now = new DateTimeImmutable('now');
        $text = $now->format('j F Y');
        if (class_exists('IntlDateFormatter') && $lang !== '') {
            $f = new IntlDateFormatter(str_replace('-', '_', $lang), IntlDateFormatter::LONG, IntlDateFormatter::NONE);
            $formatted = $f->format($now);
            $text = is_string($formatted) && $formatted !== '' ? $formatted : $text;
        }
        $id = (int) ($page['id'] ?? 0);
        return [
            'updated' => $now->format('Y-m-d'),
            'updated_text' => $text,
            'reading_time' => $id > 0 ? self::readingMinutes(PageRepository::tree($id)) : 1,
        ];
    }

    /** Reading time of a block tree at 200 words a minute, from the text fields (an estimate). */
    public static function readingMinutes(array $tree): int
    {
        $words = 0;
        $skip = ['url', 'src', 'image', 'href', 'id', 'class', 'style', 'anchor', 'embed', 'link', 'endpoint', 'form_id', 'email', 'phone'];
        $walk = static function (array $nodes) use (&$walk, &$words, $skip): void {
            foreach ($nodes as $node) {
                foreach ((array) ($node['data'] ?? []) as $key => $value) {
                    if (!is_string($value) || str_starts_with((string) $key, '_') || str_starts_with((string) $key, 'variant_') || in_array($key, $skip, true)) {
                        continue;
                    }
                    $text = trim(strip_tags(html_entity_decode($value, ENT_QUOTES)));
                    if ($text !== '' && !preg_match('#^(https?:|/|[\w.-]+\.(?:png|jpe?g|webp|gif|svg|mp4|pdf)$)#i', $text)) {
                        $words += preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\'’-]*/u', $text);
                    }
                }
                $walk((array) ($node['children'] ?? []));
            }
        };
        $walk($tree);
        return max(1, (int) ceil($words / 200));
    }

    // ---- Server rules --------------------------------------------------------------------------

    private const COMPRESS_TYPES = ['text/html', 'text/css', 'text/plain', 'text/xml', 'application/javascript', 'text/javascript', 'application/json', 'application/xml', 'application/manifest+json', 'image/svg+xml', 'font/ttf', 'font/otf'];

    /** The managed .htaccess block, or '' when switched off. */
    public static function htaccessBlock(): string
    {
        if (!self::stored()['server']) {
            return '';
        }
        return self::BEGIN . "\n"
            . "<IfModule mod_deflate.c>\n  AddOutputFilterByType DEFLATE " . implode(' ', self::COMPRESS_TYPES) . "\n</IfModule>\n"
            . "<IfModule mod_expires.c>\n"
            . "  ExpiresActive On\n"
            . "  ExpiresDefault \"access plus 1 hour\"\n"
            . "  ExpiresByType text/html \"access plus 5 minutes\"\n"
            . "  ExpiresByType application/json \"access plus 1 hour\"\n"
            . "  ExpiresByType text/xml \"access plus 1 hour\"\n"
            . "  ExpiresByType image/jpeg \"access plus 1 month\"\n  ExpiresByType image/png \"access plus 1 month\"\n  ExpiresByType image/webp \"access plus 1 month\"\n  ExpiresByType image/gif \"access plus 1 month\"\n  ExpiresByType image/svg+xml \"access plus 1 month\"\n"
            . "  ExpiresByType font/woff2 \"access plus 1 year\"\n  ExpiresByType font/woff \"access plus 1 year\"\n"
            . "</IfModule>\n"
            . self::END . "\n";
    }

    public static function mergeBlock(string $content, string $block): string
    {
        $pattern = '/^' . preg_quote(self::BEGIN, '/') . '\n.*?^' . preg_quote(self::END, '/') . '\n?/ms';
        if (preg_match($pattern, $content) === 1) {
            return (string) preg_replace_callback($pattern, static fn (): string => $block, $content, 1);
        }
        if ($block === '') {
            return $content;
        }
        $content = rtrim($content, "\n");
        return ($content === '' ? '' : $content . "\n\n") . $block;
    }

    /** nginx lines for inside a server block. */
    public static function nginxRules(): string
    {
        if (!self::stored()['server']) {
            return '';
        }
        return "    # Compression and browser caching (Sneeze speed)\n"
            . "    gzip on;\n    gzip_types " . implode(' ', array_filter(self::COMPRESS_TYPES, static fn (string $t): bool => $t !== 'text/html')) . ";\n"
            . "    location ~* \\.(?:woff2?)\$ { expires 1y; add_header Cache-Control \"public\"; }\n"
            . "    location ~* \\.(?:jpe?g|png|webp|gif|svg)\$ { expires 1M; add_header Cache-Control \"public\"; }\n"
            . "    location ~* \\.html\$ { expires 5m; }\n\n";
    }

    /** Caddy lines for inside a site block (compression is already on). */
    public static function caddyRules(): string
    {
        if (!self::stored()['server']) {
            return '';
        }
        return "    # Browser caching (Sneeze speed)\n"
            . "    @fonts path *.woff *.woff2\n    header @fonts Cache-Control \"public, max-age=31536000\"\n"
            . "    @images path *.jpg *.jpeg *.png *.webp *.gif *.svg\n    header @images Cache-Control \"public, max-age=2592000\"\n"
            . "    @pages path *.html\n    header @pages Cache-Control \"public, max-age=300\"\n\n";
    }

    /**
     * Write or remove the managed block in the site's .htaccess. Never throws.
     *
     * @return array{ok: bool, message: string}
     */
    public static function sync(): array
    {
        $block = self::htaccessBlock();
        $path = ServerConfig::htaccessPath();
        $current = is_file($path) ? str_replace(["\r\n", "\r"], "\n", (string) file_get_contents($path)) : '';
        if (!is_file($path) && $block === '') {
            return ['ok' => true, 'message' => ''];
        }
        // A site with no .htaccess yet gets the starter rules first, so clean URLs keep working.
        if (!is_file($path)) {
            $current = ServerConfig::starter();
        }
        $merged = self::mergeBlock($current, $block);
        if (trim($merged) === trim($current) && is_file($path)) {
            return ['ok' => true, 'message' => ''];
        }
        try {
            ServerConfig::save($merged);
        } catch (InvalidArgumentException | RuntimeException $e) {
            return ['ok' => false, 'message' => 'Saved, but .htaccess was not updated: ' . $e->getMessage()];
        }
        return ['ok' => true, 'message' => ''];
    }

    // ---- Sitemap images ------------------------------------------------------------------------

    /**
     * Absolute URLs of the images a published page shows from this site, for sitemap.xml.
     *
     * @return list<string>
     */
    public static function sitemapImages(Publisher $publisher, string $publishedSlug): array
    {
        $full = $publisher->siteFile(Compiler::outputPath($publishedSlug));
        $html = $full !== null && is_file($full) ? (string) file_get_contents($full) : '';
        if ($html === '' || !preg_match_all('#<img\b[^>]*\bsrc=["\']([^"\']+)#i', $html, $m)) {
            return [];
        }
        $own = SiteFiles::siteUrl();
        $out = [];
        foreach ($m[1] as $src) {
            $src = html_entity_decode(trim($src), ENT_QUOTES);
            if ($src === '' || str_starts_with($src, 'data:') || str_starts_with($src, '//')) {
                continue;
            }
            if (preg_match('#^https?://#i', $src) === 1) {
                if ($own === '' || !str_starts_with($src, $own . '/')) {
                    continue;
                }
                $out[$src] = true;
                continue;
            }
            // Published paths are relative to the page, so resolve them against the page's own address.
            $src = (string) preg_replace('/[?#].*$/', '', $src);
            if (!str_starts_with($src, '/')) {
                $dir = dirname(Compiler::pageUrl($publishedSlug));
                $src = ($dir === '.' || $dir === '\\' ? '' : rtrim($dir, '/')) . '/' . $src;
            }
            $parts = [];
            foreach (explode('/', $src) as $seg) {
                if ($seg === '..') {
                    array_pop($parts);
                } elseif ($seg !== '' && $seg !== '.') {
                    $parts[] = $seg;
                }
            }
            $out[SiteFiles::absolute('/' . implode('/', $parts))] = true;
        }
        return array_slice(array_keys($out), 0, self::MAX_SITEMAP_IMAGES);
    }
}
