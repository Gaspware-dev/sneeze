<?php

declare(strict_types=1);

/**
 * Checks the links that leave the site. LinkChecker covers links to the site's own pages and files; this covers
 * https links to other sites, on demand from Settings (never when a visitor loads a page, and never during
 * Publish). Each address is asked with HEAD, then GET when the server dislikes HEAD, following up to three
 * redirects, through the same address-checked client plugins use (private and local addresses are refused).
 * Results are kept for a day in data/external-links.json, and the publish check lists the broken ones from there
 * without any network traffic.
 */
final class ExternalLinks
{
    public const TTL = 86400;
    public const BATCH = 8;
    public const TIMEOUT = 6;
    public const MAX_URLS = 400;

    /** Replaces the HTTP client in tests: fn(string $method, string $url): array{status:int, location:string}. */
    public static ?Closure $fetcher = null;

    private static function path(): string
    {
        return Config::dataDir() . '/external-links.json';
    }

    /** @return array<string, array{status: int, error: string, checked_at: int}> */
    public static function cache(): array
    {
        $raw = is_file(self::path()) ? json_decode((string) file_get_contents(self::path()), true) : null;
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $url => $row) {
            if (is_string($url) && is_array($row)) {
                $out[$url] = ['status' => (int) ($row['status'] ?? 0), 'error' => (string) ($row['error'] ?? ''), 'checked_at' => (int) ($row['checked_at'] ?? 0)];
            }
        }
        return $out;
    }

    /** @param array<string, array{status: int, error: string, checked_at: int}> $cache */
    private static function saveCache(array $cache): void
    {
        file_put_contents(self::path(), json_encode($cache, JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    /**
     * Every https link to another site in the pages' drafts, with the pages that use it.
     *
     * @return array<string, list<array{id: int, title: string, slug: string}>>
     */
    public static function collect(): array
    {
        $own = strtolower((string) parse_url(SiteFiles::siteUrl(), PHP_URL_HOST));
        $found = [];
        foreach (PageRepository::active() as $page) {
            try {
                $html = (new Compiler())->compilePage((int) $page['id'], true);
            } catch (Throwable) {
                continue;
            }
            if (!preg_match_all('#<a\b[^>]*\bhref=["\'](https://[^"\']+)#i', $html, $m)) {
                continue;
            }
            foreach ($m[1] as $href) {
                $url = self::normalize(html_entity_decode($href, ENT_QUOTES));
                $host = strtolower((string) parse_url($url, PHP_URL_HOST));
                if ($url === '' || $host === '' || $host === $own) {
                    continue;
                }
                $found[$url][$page['id']] = ['id' => (int) $page['id'], 'title' => (string) $page['title'], 'slug' => (string) $page['slug']];
                if (count($found) >= self::MAX_URLS) {
                    break 2;
                }
            }
        }
        return array_map(static fn (array $pages): array => array_values($pages), $found);
    }

    /** Drop the fragment; keep everything else. */
    public static function normalize(string $url): string
    {
        $url = trim((string) preg_replace('/#.*$/', '', trim($url)));
        return preg_match('#^https://[^\s/]+#i', $url) === 1 ? $url : '';
    }

    /**
     * Check up to BATCH addresses that have no fresh result. Returns the progress for the studio.
     *
     * @return array{checked: int, remaining: int, total: int}
     */
    public static function run(): array
    {
        $links = self::collect();
        $cache = self::cache();
        $now = time();
        $stale = array_values(array_filter(array_keys($links), static fn (string $u): bool => !isset($cache[$u]) || $now - $cache[$u]['checked_at'] > self::TTL));
        $batch = array_slice($stale, 0, self::BATCH);
        foreach ($batch as $url) {
            $cache[$url] = self::check($url) + ['checked_at' => $now];
        }
        // Forget addresses no page links to any more.
        $cache = array_intersect_key($cache, $links);
        self::saveCache($cache);
        return ['checked' => count($batch), 'remaining' => max(0, count($stale) - count($batch)), 'total' => count($links)];
    }

    /** @return array{status: int, error: string} */
    public static function check(string $url): array
    {
        $current = $url;
        for ($hop = 0; $hop <= 3; $hop++) {
            try {
                $res = self::request('HEAD', $current);
                if (in_array($res['status'], [400, 403, 404, 405, 501], true)) {
                    // Some servers refuse HEAD but serve the page.
                    $res = self::request('GET', $current);
                }
            } catch (Throwable $e) {
                return ['status' => 0, 'error' => mb_substr($e->getMessage(), 0, 120)];
            }
            if ($res['status'] >= 300 && $res['status'] < 400 && $res['location'] !== '') {
                $next = self::resolve($current, $res['location']);
                if ($next === '') {
                    return ['status' => $res['status'], 'error' => ''];
                }
                $current = $next;
                continue;
            }
            return ['status' => $res['status'], 'error' => ''];
        }
        return ['status' => 0, 'error' => 'Too many redirects'];
    }

    /** @return array{status: int, location: string} */
    private static function request(string $method, string $url): array
    {
        if (self::$fetcher !== null) {
            return (self::$fetcher)($method, $url);
        }
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            throw new RuntimeException('Not a web address');
        }
        $res = PluginHttp::request([strtolower((string) $parts['host'])], $method, $url, [
            'timeout' => self::TIMEOUT,
            'headers' => ['User-Agent' => 'Mozilla/5.0 (compatible; SneezeLinkCheck/1.0)', 'Accept' => '*/*'],
            'on_chunk' => static function (string $chunk): void {
            },
        ]);
        $headers = array_change_key_case($res['headers'], CASE_LOWER);
        return ['status' => (int) $res['status'], 'location' => (string) ($headers['location'] ?? '')];
    }

    private static function resolve(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }
        $p = parse_url($base);
        if (!is_array($p) || empty($p['host'])) {
            return '';
        }
        $origin = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        return str_starts_with($location, '/') ? $origin . $location : '';
    }

    /** A status that means the link is dead. 401, 403 and 429 are left alone: the page exists, it just does not talk to bots. */
    public static function broken(array $row): bool
    {
        if ($row['status'] === 0) {
            return true;
        }
        return $row['status'] >= 400 && !in_array($row['status'], [401, 403, 429, 999], true);
    }

    /**
     * The links the last checks found broken, with their pages.
     *
     * @return list<array{url: string, status: int, error: string, pages: list<array{id: int, title: string, slug: string}>}>
     */
    public static function report(bool $collect = true): array
    {
        $cache = self::cache();
        $links = $collect ? self::collect() : [];
        $out = [];
        foreach ($cache as $url => $row) {
            if (self::broken($row) && isset($links[$url])) {
                $out[] = ['url' => $url, 'status' => $row['status'], 'error' => $row['error'], 'pages' => $links[$url]];
            }
        }
        return $out;
    }

    /**
     * Messages for the publish check: the links in this page's HTML that the last check found broken.
     *
     * @param array<string, array{status: int, error: string, checked_at: int}> $cache
     * @return list<string>
     */
    public static function brokenIn(string $html, array $cache): array
    {
        if ($cache === [] || !preg_match_all('#<a\b[^>]*\bhref=["\'](https://[^"\']+)#i', $html, $m)) {
            return [];
        }
        $out = [];
        foreach (array_unique($m[1]) as $href) {
            $url = self::normalize(html_entity_decode($href, ENT_QUOTES));
            if (isset($cache[$url]) && self::broken($cache[$url])) {
                $out[] = 'Outbound link ' . ($cache[$url]['status'] > 0 ? 'answers ' . $cache[$url]['status'] : 'does not answer (' . $cache[$url]['error'] . ')') . ': ' . $url;
            }
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public static function payload(?array $progress = null): array
    {
        $cache = self::cache();
        $newest = $cache === [] ? 0 : max(array_column($cache, 'checked_at'));
        return ['broken' => self::report(), 'checked' => count($cache), 'last_checked_at' => $newest ?: null, 'progress' => $progress];
    }
}
