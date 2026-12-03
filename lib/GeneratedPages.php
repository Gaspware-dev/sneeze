<?php

declare(strict_types=1);

/**
 * Pages a plugin generates that have no page row (API 7): a blog index, tag and archive pages, paginated lists.
 *
 * A plugin hands over documents through PluginApi::generatedPages() (or listens on the generated.pages filter). Sneeze
 * then writes them as static HTML on every publish, and treats them like pages everywhere else: the sitemap (with
 * hreflang alternates), site search, llms.txt, the Publish all check and deploys. Files that a plugin listed earlier and
 * no longer lists are removed. Visitors only ever get the HTML files.
 */
class GeneratedPages
{
    public const FILTER = 'generated.pages';

    public const CHANGEFREQ = ['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never'];

    /** @var list<array<string, mixed>>|null */
    private static ?array $cache = null;

    /** @var list<string> */
    private static array $errors = [];

    /** @var array<string, true> plugins that registered a provider in this request */
    private static array $providers = [];

    /** Forget the documents read in this request, so the next live() asks the plugins again. */
    public static function refresh(): void
    {
        self::$cache = null;
    }

    public static function reset(): void
    {
        self::$cache = null;
        self::$errors = [];
        self::$providers = [];
    }

    /** @return list<string> */
    public static function errors(): array
    {
        return self::$errors;
    }

    /**
     * Wrap a provider so its documents carry the plugin id.
     *
     * @param callable(): mixed $provider returns list of documents
     */
    public static function provider(string $pluginId, callable $provider): callable
    {
        self::$providers[$pluginId] = true;
        return static function (mixed $value) use ($pluginId, $provider): mixed {
            $docs = is_array($value) ? $value : [];
            $mine = $provider();
            foreach (is_array($mine) ? $mine : [] as $doc) {
                if (is_array($doc)) {
                    $doc['owner'] = $pluginId;
                    $docs[] = $doc;
                }
            }
            return $docs;
        };
    }

    /** UTC "Y-m-d H:i:s" from a date string, or null. */
    private static function utc(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable(trim($value), new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    /** A clean slug ("blog/tag/php"), or null when it cannot be one. */
    public static function slug(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $slug = trim(str_replace('\\', '/', $value), '/ ');
        $slug = preg_replace('/\.html$/', '', $slug) ?? $slug;
        if ($slug === '' || strlen($slug) > 200 || preg_match('#^[a-zA-Z0-9][a-zA-Z0-9_\-./]*$#', $slug) !== 1
            || str_contains($slug, '..') || str_contains($slug, '//') || preg_match('#(^|/)\.#', $slug) === 1) {
            return null;
        }
        return $slug;
    }

    /**
     * The documents that are live now (not before publish_at, not after unpublish_at), cleaned.
     *
     * @return list<array<string, mixed>>
     */
    public static function live(?DateTimeImmutable $now = null): array
    {
        if ($now === null && self::$cache !== null) {
            return self::$cache;
        }
        $utc = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $raw = PluginHooks::filter(self::FILTER, []);
        $seen = [];
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $doc) {
            if (!is_array($doc)) {
                continue;
            }
            $slug = self::slug($doc['slug'] ?? null);
            $html = is_string($doc['html'] ?? null) ? $doc['html'] : '';
            if ($slug === null || trim($html) === '' || isset($seen[$slug])) {
                continue;
            }
            $from = self::utc($doc['publish_at'] ?? null);
            $until = self::utc($doc['unpublish_at'] ?? null);
            if (($from !== null && $from > $utc) || ($until !== null && $until <= $utc)) {
                continue;
            }
            $seen[$slug] = true;
            $title = mb_substr(trim((string) ($doc['title'] ?? '')) ?: $slug, 0, 200);
            $clean = [
                'slug' => $slug,
                'title' => $title,
                'html' => $html,
                'owner' => preg_match('/^[a-z][a-z0-9-]{0,40}$/', (string) ($doc['owner'] ?? '')) === 1 ? (string) $doc['owner'] : '',
                'description' => mb_substr(trim((string) ($doc['description'] ?? '')), 0, 500),
                'lang' => mb_substr(trim((string) ($doc['lang'] ?? '')), 0, 20),
                'noindex' => !empty($doc['noindex']),
                'weight' => isset($doc['weight']) ? max(0.1, min(10.0, (float) $doc['weight'])) : 1.0,
                'lastmod' => preg_match('/^\d{4}-\d{2}-\d{2}/', (string) ($doc['lastmod'] ?? '')) === 1 ? substr((string) $doc['lastmod'], 0, 10) : gmdate('Y-m-d'),
                'text' => mb_substr(trim((string) ($doc['text'] ?? '')), 0, 3000),
            ];
            if (isset($doc['priority']) && is_numeric($doc['priority'])) {
                $clean['priority'] = max(0.0, min(1.0, (float) $doc['priority']));
            }
            if (in_array($doc['changefreq'] ?? '', self::CHANGEFREQ, true)) {
                $clean['changefreq'] = $doc['changefreq'];
            }
            $alts = [];
            foreach (is_array($doc['alternates'] ?? null) ? $doc['alternates'] : [] as $alt) {
                $path = is_array($alt) ? self::slug($alt['slug'] ?? ($alt['path'] ?? null)) : null;
                $lang = is_array($alt) ? trim((string) ($alt['hreflang'] ?? ($alt['lang'] ?? ''))) : '';
                if ($path !== null && $lang !== '') {
                    $alts[] = ['hreflang' => mb_substr($lang, 0, 20), 'slug' => $path];
                }
            }
            $clean['alternates'] = $alts;
            $out[] = $clean;
        }
        if ($now === null) {
            self::$cache = $out;
        }
        return $out;
    }

    /** Public path of a document, as served ("blog/tag/php.html"). */
    public static function url(string $slug): string
    {
        return Compiler::pageUrl($slug);
    }

    /**
     * Write the live documents and remove the ones a plugin stopped listing.
     *
     * @return array{written: list<string>, removed: list<string>, skipped: list<string>}
     */
    public static function sync(Publisher $publisher): array
    {
        self::$cache = null;
        self::$errors = [];
        $written = [];
        $removed = [];
        $skipped = [];
        $keep = [];
        $reserved = [];
        foreach (PageRepository::all() as $page) {
            $reserved[Compiler::outputPath((string) ($page['published_slug'] ?? $page['slug'] ?? ''))] = true;
            $reserved[Compiler::outputPath((string) ($page['slug'] ?? ''))] = true;
        }
        foreach (self::live() as $doc) {
            $path = Compiler::outputPath($doc['slug']);
            if (isset($reserved[$path])) {
                self::$errors[] = $doc['slug'] . ' is the address of a page, so the generated page was skipped';
                $skipped[] = $path;
                continue;
            }
            $owner = $doc['owner'] !== '' ? 'generated:' . $doc['owner'] : 'generated:';
            $held = PluginOutputs::ownerOf($path);
            if ($held !== null && PluginOutputs::base($held) !== PluginOutputs::base($owner)) {
                self::$errors[] = $path . ' belongs to ' . PluginOutputs::base($held);
                $skipped[] = $path;
                continue;
            }
            $html = PluginHooks::filter('generated.html', $doc['html'], ['doc' => $doc]);
            $html = is_string($html) && trim($html) !== '' ? $html : $doc['html'];
            $publisher->writeSiteFile($path, $html);
            PluginOutputs::declare($path, $owner);
            $keep[$path] = true;
            $written[] = $path;
        }
        foreach (PluginOutputs::all() as $path => $owner) {
            // Only a plugin that is loaded in this request can take its pages back: a plugin that failed to boot or
            // is off keeps its files until it comes back or is uninstalled.
            $base = PluginOutputs::base($owner);
            if (str_starts_with($owner, 'generated:') && !isset($keep[$path]) && ($base === '' || isset(self::$providers[$base]))) {
                $publisher->removeSiteFile($path);
                PluginOutputs::release($path);
                $removed[] = $path;
            }
        }
        return ['written' => $written, 'removed' => $removed, 'skipped' => $skipped];
    }

    /**
     * Sitemap entries for the live documents.
     *
     * @return list<array<string, mixed>>
     */
    public static function sitemapEntries(): array
    {
        $out = [];
        foreach (self::live() as $doc) {
            if ($doc['noindex']) {
                continue;
            }
            $entry = [
                'loc' => SiteFiles::absolute(Compiler::absoluteUrl(Compiler::pageUrl($doc['slug']))),
                'lastmod' => $doc['lastmod'],
            ];
            foreach (['priority', 'changefreq'] as $key) {
                if (isset($doc[$key])) {
                    $entry[$key] = $doc[$key];
                }
            }
            foreach ($doc['alternates'] as $alt) {
                $entry['alternates'][] = [
                    'hreflang' => $alt['hreflang'],
                    'href' => SiteFiles::absolute(Compiler::absoluteUrl(Compiler::pageUrl($alt['slug']))),
                ];
            }
            $out[] = $entry;
        }
        return $out;
    }

    /**
     * Search entries ({t, u, d, x, l, w}) for the live documents.
     *
     * @return list<array<string, mixed>>
     */
    public static function searchEntries(bool $multilingual): array
    {
        $out = [];
        foreach (self::live() as $doc) {
            if ($doc['noindex']) {
                continue;
            }
            $entry = [
                't' => $doc['title'],
                'u' => Compiler::pageUrl($doc['slug']),
                'd' => $doc['description'],
                'x' => $doc['text'] !== '' ? $doc['text'] : SiteSearch::text($doc['html']),
                'w' => $doc['weight'],
            ];
            if ($multilingual && $doc['lang'] !== '') {
                $entry['l'] = $doc['lang'];
            }
            $out[] = $entry;
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    public static function llmsEntries(): array
    {
        $out = [];
        foreach (self::live() as $doc) {
            if ($doc['noindex']) {
                continue;
            }
            $entry = [
                'title' => $doc['title'],
                'url' => SiteFiles::absolute(Compiler::absoluteUrl(Compiler::pageUrl($doc['slug']))),
                'description' => $doc['description'],
                'section' => 'Pages',
            ];
            if ($doc['lang'] !== '') {
                $entry['lang'] = $doc['lang'];
            }
            $out[] = $entry;
        }
        return $out;
    }

    /**
     * Split items into pages. Page 1 lives at $base, the others at "$base/page/2" and so on (slugs; pass them to
     * generatedPages() or to publicPath()).
     *
     * @param list<mixed> $items
     * @return list<array{number: int, total: int, slug: string, path: string, items: list<mixed>, prev: ?string, next: ?string, first: string, last: string}>
     */
    public static function paginate(array $items, int $perPage, string $base): array
    {
        $baseSlug = self::slug($base);
        if ($baseSlug === null) {
            throw new PluginException('paginate() needs a base address such as "blog"');
        }
        $perPage = max(1, min(500, $perPage));
        $chunks = array_chunk(array_values($items), $perPage);
        if ($chunks === []) {
            $chunks = [[]];
        }
        $total = count($chunks);
        $slugOf = static fn (int $n): string => $n === 1 ? $baseSlug : $baseSlug . '/page/' . $n;
        $pathOf = static fn (int $n): string => Compiler::pageUrl($slugOf($n));
        $pages = [];
        foreach ($chunks as $i => $chunk) {
            $n = $i + 1;
            $pages[] = [
                'number' => $n,
                'total' => $total,
                'slug' => $slugOf($n),
                'path' => $pathOf($n),
                'items' => $chunk,
                'prev' => $n > 1 ? $pathOf($n - 1) : null,
                'next' => $n < $total ? $pathOf($n + 1) : null,
                'first' => $pathOf(1),
                'last' => $pathOf($total),
            ];
        }
        return $pages;
    }
}
