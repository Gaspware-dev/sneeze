<?php

declare(strict_types=1);

/**
 * Multilingual sites.
 *
 * Languages live in config.json as {"default": "en", "items": [{"code": "en", "label": "English"}, ...]}.
 * Multilingual mode is on when two or more languages are configured; with fewer, nothing changes.
 *
 * A translation is a normal page with pages.lang set to its language and pages.translation_group
 * pointing at the group it shares with the other versions of the same page. The default language
 * publishes at the top of the site. Every other language publishes under its code, because its
 * slugs are prefixed with it ("no/about" -> no/about.html, its home page is "no/index").
 */
class Languages
{
    public const MAX_LANGUAGES = 30;

    /** @return array{default: string, items: list<array{code: string, label: string}>} */
    public static function settings(): array
    {
        $raw = Config::get(ConfigKeys::LANGUAGES, []);
        return self::normalize(is_array($raw) ? $raw : []);
    }

    /** @return array{default: string, items: list<array{code: string, label: string}>} */
    public static function normalize(array $body): array
    {
        $items = [];
        $seen = [];
        foreach (is_array($body['items'] ?? null) ? $body['items'] : [] as $item) {
            if (!is_array($item) || count($items) >= self::MAX_LANGUAGES) {
                continue;
            }
            $code = self::cleanCode($item['code'] ?? '');
            if ($code === '' || isset($seen[$code])) {
                continue;
            }
            $seen[$code] = true;
            $label = trim(is_scalar($item['label'] ?? null) ? (string) $item['label'] : '');
            $items[] = ['code' => $code, 'label' => $label !== '' ? mb_substr($label, 0, 60) : strtoupper($code)];
        }
        $default = self::cleanCode($body['default'] ?? '');
        if ($items !== [] && !isset($seen[$default])) {
            $default = $items[0]['code'];
        }
        return ['default' => $items === [] ? '' : $default, 'items' => $items];
    }

    /** Language codes are BCP 47 style: "en", "nb", "pt-br". */
    public static function cleanCode(mixed $value): string
    {
        $code = strtolower(trim(is_scalar($value) ? (string) $value : ''));
        return preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})*$/', $code) === 1 ? $code : '';
    }

    public static function save(array $body): array
    {
        $settings = self::normalize($body);
        if (count($settings['items']) === 1) {
            Response::error('Add at least two languages, or none to turn translations off');
        }
        // A language may not be removed while pages still use it.
        $kept = array_column($settings['items'], 'code');
        $used = Database::pdo()->query(
            "SELECT DISTINCT lang FROM pages WHERE lang != '' AND archived_at IS NULL"
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($used as $code) {
            if (!in_array((string) $code, $kept, true) && (string) $code !== self::defaultCode()) {
                Response::error('Move or archive the pages written in "' . $code . '" before removing it');
            }
        }
        Config::set(ConfigKeys::LANGUAGES, $settings);
        Config::save();
        return self::settings();
    }

    public static function enabled(): bool
    {
        return count(self::settings()['items']) >= 2;
    }

    public static function defaultCode(): string
    {
        return self::settings()['default'];
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return array_column(self::settings()['items'], 'code');
    }

    public static function label(string $code): string
    {
        foreach (self::settings()['items'] as $item) {
            if ($item['code'] === $code) {
                return $item['label'];
            }
        }
        return strtoupper($code);
    }

    /** The language a page is written in. Pages with no language follow the default. */
    public static function pageLang(array $page): string
    {
        if (!self::enabled()) {
            return '';
        }
        if (!array_key_exists('lang', $page) && !empty($page['id'])) {
            $stmt = Database::pdo()->prepare('SELECT lang FROM pages WHERE id = ?');
            $stmt->execute([(int) $page['id']]);
            $page['lang'] = (string) ($stmt->fetchColumn() ?: '');
        }
        $lang = (string) ($page['lang'] ?? '');
        return in_array($lang, self::codes(), true) ? $lang : self::defaultCode();
    }

    public static function isDefault(string $lang): bool
    {
        return $lang === '' || $lang === self::defaultCode();
    }

    /** Slug for a page in $lang: non-default languages live under "<code>/". */
    public static function slugFor(string $slug, string $lang): string
    {
        if (self::isDefault($lang)) {
            return $slug;
        }
        $slug = trim($slug, '/');
        $prefix = $lang . '/';
        if ($slug === '' || $slug === 'index') {
            return $prefix . 'index';
        }
        return str_starts_with($slug, $prefix) ? $slug : $prefix . $slug;
    }

    /**
     * Active pages that are versions of this page (itself included), keyed by language.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function versions(array $page): array
    {
        // Read the group fresh: a page array may predate the link that was just made.
        $group = (int) ($page['translation_group'] ?? 0);
        if (!empty($page['id'])) {
            $stmt = Database::pdo()->prepare('SELECT translation_group FROM pages WHERE id = ?');
            $stmt->execute([(int) $page['id']]);
            $group = (int) $stmt->fetchColumn();
        }
        $out = [];
        $self = (int) ($page['id'] ?? 0);
        foreach (PageRepository::active() as $candidate) {
            $isSelf = (int) $candidate['id'] === $self;
            if ($isSelf || ($group > 0 && (int) $candidate['translation_group'] === $group)) {
                $out[self::pageLang($candidate)] = $candidate;
            }
        }
        return $out;
    }

    /** The home page of a language, if it has one. */
    public static function homePage(string $lang): ?array
    {
        $slug = self::isDefault($lang) ? 'index' : $lang . '/index';
        foreach (PageRepository::active() as $page) {
            if ($page['slug'] === $slug) {
                return $page;
            }
        }
        return null;
    }

    /**
     * Language switcher for {{#each languages}}: one entry per language that has this page or a
     * home page to land on. Empty when translations are off.
     *
     * @return list<array{code: string, label: string, url: string, current: bool, translated: bool}>
     */
    public static function switcher(array $page, ?string $webBase = null): array
    {
        if (!self::enabled()) {
            return [];
        }
        $current = self::pageLang($page);
        $versions = self::versions($page);
        $out = [];
        foreach (self::settings()['items'] as $item) {
            $code = $item['code'];
            $target = $versions[$code] ?? null;
            $translated = $target !== null;
            if ($target === null && $code !== $current) {
                $target = self::homePage($code);
            }
            if ($target === null) {
                continue;
            }
            $out[] = [
                'code' => $code,
                'label' => $item['label'],
                'url' => Compiler::pageUrl((string) $target['slug'], $webBase),
                'current' => $code === $current,
                'translated' => $translated,
            ];
        }
        return count($out) > 1 ? $out : [];
    }

    /**
     * hreflang alternates for a page: each published-or-draft translation plus x-default (the
     * default language's version). Needs a page with at least one translation.
     *
     * @return list<array{hreflang: string, path: string}>
     */
    public static function alternates(array $page): array
    {
        if (!self::enabled()) {
            return [];
        }
        $versions = self::versions($page);
        if (count($versions) < 2) {
            return [];
        }
        $out = [];
        foreach (self::codes() as $code) {
            if (isset($versions[$code]) && empty($versions[$code]['noindex'])) {
                $out[] = ['hreflang' => $code, 'path' => Compiler::pageUrl((string) $versions[$code]['slug'])];
            }
        }
        $default = self::defaultCode();
        if (isset($versions[$default]) && empty($versions[$default]['noindex'])) {
            $out[] = ['hreflang' => 'x-default', 'path' => Compiler::pageUrl((string) $versions[$default]['slug'])];
        }
        return count($out) > 1 ? $out : [];
    }

    /**
     * The version of $page in $lang, or null. Used by navigation to show the menu in the
     * reader's language.
     */
    public static function versionIn(array $page, string $lang): ?array
    {
        return self::versions($page)[$lang] ?? null;
    }

    /** Set a page's language and, optionally, make it a translation of another page. */
    public static function assign(int $pageId, string $lang, ?int $translationOf): void
    {
        $pdo = Database::pdo();
        $lang = self::cleanCode($lang);
        if ($lang !== '' && !in_array($lang, self::codes(), true)) {
            Response::error('Unknown language "' . $lang . '"');
        }
        $pdo->prepare('UPDATE pages SET lang = ? WHERE id = ?')->execute([$lang, $pageId]);
        if ($translationOf !== null) {
            self::link($pageId, $translationOf);
        }
    }

    /** Put two pages in one translation group. Refuses two versions in one language. */
    public static function link(int $pageId, int $otherId): void
    {
        if ($pageId === $otherId) {
            Response::error('A page cannot be a translation of itself');
        }
        $page = PageRepository::get($pageId, false);
        $other = PageRepository::get($otherId, false);
        $pdo = Database::pdo();

        $groupOf = static fn (array $p): int => (int) ($p['translation_group'] ?? 0);
        $group = $groupOf($other) ?: $groupOf($page) ?: (int) $other['id'];

        $members = [$page, $other];
        foreach ([$groupOf($page), $groupOf($other)] as $g) {
            if ($g > 0) {
                $stmt = $pdo->prepare('SELECT id FROM pages WHERE translation_group = ?');
                $stmt->execute([$g]);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                    $members[] = PageRepository::get((int) $id, false);
                }
            }
        }
        $langs = [];
        $ids = [];
        foreach ($members as $member) {
            if (isset($ids[$member['id']])) {
                continue;
            }
            $ids[$member['id']] = true;
            $lang = self::pageLang($member);
            if (isset($langs[$lang])) {
                Response::error('Both pages are written in ' . self::label($lang) . '. Pick a page in another language.', 409);
            }
            $langs[$lang] = true;
        }
        $set = $pdo->prepare('UPDATE pages SET translation_group = ? WHERE id = ?');
        foreach (array_keys($ids) as $id) {
            $set->execute([$group, $id]);
        }
    }

    /** Take a page out of its translation group. */
    public static function unlink(int $pageId): void
    {
        Database::pdo()->prepare('UPDATE pages SET translation_group = NULL WHERE id = ?')->execute([$pageId]);
    }

    /**
     * A copy of the page, in $lang, linked as its translation. The copy is a draft with the same
     * blocks to translate, and a slug under the language's prefix.
     */
    public static function translate(int $pageId, string $lang): array
    {
        $lang = self::cleanCode($lang);
        if (!self::enabled() || !in_array($lang, self::codes(), true)) {
            Response::error('Choose one of the configured languages');
        }
        $source = PageRepository::get($pageId, false);
        if (self::pageLang($source) === $lang) {
            Response::error('This page is already written in ' . self::label($lang));
        }
        if (isset(self::versions($source)[$lang])) {
            Response::error('This page already has a ' . self::label($lang) . ' version', 409);
        }
        $copy = PageRepository::duplicate($pageId);
        $title = preg_replace('/ \(copy\)$/', '', (string) $copy['title']) ?? (string) $copy['title'];
        $slug = TemplateRepository::uniqueSlug('pages', self::slugFor((string) $source['slug'], $lang));
        $pdo = Database::pdo();
        $pdo->prepare('UPDATE pages SET title = ?, seo_title = ?, slug = ?, lang = ? WHERE id = ?')
            ->execute([$title, $title, $slug, $lang, (int) $copy['id']]);
        self::link((int) $copy['id'], $pageId);
        return PageRepository::get((int) $copy['id']);
    }
}
