<?php

declare(strict_types=1);

/**
 * Site navigation settings.
 *
 * Stored as JSON in site_chrome.nav_json:
 *   {"mode": "auto"|"custom", "items": [
 *     {"type": "page", "page_id": 1, "label": "", "children": [...]},
 *     {"type": "link", "url": "https://example.com", "label": "Shop", "children": [...]},
 *     {"type": "group", "label": "About us", "children": [...]}
 *   ]}
 *
 * In auto mode the menu lists every page that is not archived, as before, plus plugin destinations declared with auto.
 * {"type":"destination","dest":"cms.blog"} points at a destination a plugin registered (NavDestinations).
 * "sections_items" holds the one-page menu's own list (sections placeholder, links, pages, destinations); empty means sections only.
 * In sections mode the menu is the home page's blocks flagged "Show in menu"
 * (one-page sites); a custom menu can include them with a {"type":"sections"}
 * item, which expands in place.
 * A group is a label with no link: a heading that opens a dropdown of its
 * children (pages, links, #section links or the sections placeholder). Its
 * url is empty, and a group without any visible child is left out.
 * In custom mode only the listed items appear, in the stored order, with one
 * level of subitems. Page items take an optional label override; link items
 * point at any URL (external, mailto:, tel:, an anchor or a site path) and
 * need a label.
 */
class NavRepository
{
    public const MAX_DEPTH = 2;
    public const MAX_ITEMS = 200;
    public const MAX_LABEL = 200;
    public const MAX_URL = 2000;

    private static ?Db $db = null;

    /** Use another Db (tests); null goes back to the shared one. */
    public static function useDb(?Db $db): void
    {
        self::$db = $db;
    }

    private static function db(): Db
    {
        return self::$db ?? Database::db();
    }

    public static function settings(): array
    {
        DesignRepository::ensureChrome();
        $raw = self::db()->value('SELECT nav_json FROM site_chrome WHERE id = 1');
        $decoded = json_decode((string) ($raw ?: ''), true);
        return self::normalize(is_array($decoded) ? $decoded : []);
    }

    public static function save(array $body): array
    {
        $settings = self::normalize($body);
        DesignRepository::ensureChrome();
        self::db()->run(
            'UPDATE site_chrome SET nav_json = ?, updated_at = datetime(\'now\') WHERE id = 1',
            [Json::encode($settings)]
        );
        return self::settings();
    }

    public static function normalize(array $body): array
    {
        $mode = in_array($body['mode'] ?? 'auto', ['custom', 'sections'], true) ? $body['mode'] : 'auto';
        $count = 0;
        $items = self::normalizeItems(is_array($body['items'] ?? null) ? $body['items'] : [], 1, $count);
        // The one-page menu keeps its own list so switching modes never loses either menu.
        $count = 0;
        $sectionItems = self::normalizeItems(is_array($body['sections_items'] ?? null) ? $body['sections_items'] : [], 1, $count);
        return ['mode' => $mode, 'items' => $items, 'sections_items' => $sectionItems];
    }

    private static function normalizeItems(array $items, int $depth, int &$count): array
    {
        $out = [];
        $hasSections = false;
        foreach ($items as $item) {
            if (!is_array($item) || $count >= self::MAX_ITEMS) {
                continue;
            }
            $label = self::cleanLabel($item['label'] ?? '');
            if (($item['type'] ?? 'page') === 'sections') {
                // Placeholder: expands to the home page's "Show in menu" sections at build time.
                if (!$hasSections) {
                    $hasSections = true;
                    $count++;
                    $out[] = ['type' => 'sections', 'label' => '', 'children' => []];
                }
                continue;
            }
            if (($item['type'] ?? 'page') === 'group') {
                if ($label === '') {
                    continue;
                }
                $entry = ['type' => 'group', 'label' => $label];
            } elseif (($item['type'] ?? 'page') === 'destination') {
                // A plugin's menu destination (see NavDestinations); it need not be registered right now.
                $dest = strtolower(trim((string) ($item['dest'] ?? '')));
                if (!preg_match('/^[a-z0-9_-]{1,40}\.[a-z][a-z0-9_-]{0,30}$/', $dest)) {
                    continue;
                }
                $entry = ['type' => 'destination', 'dest' => $dest, 'label' => $label];
            } elseif (($item['type'] ?? 'page') === 'link') {
                $url = self::cleanUrl($item['url'] ?? '');
                if ($url === '' || $label === '') {
                    continue;
                }
                $entry = ['type' => 'link', 'url' => $url, 'label' => $label];
            } else {
                $pageId = (int) ($item['page_id'] ?? 0);
                if ($pageId <= 0) {
                    continue;
                }
                $entry = ['type' => 'page', 'page_id' => $pageId, 'label' => $label];
            }
            $count++;
            $children = [];
            if (is_array($item['children'] ?? null)) {
                if ($depth < self::MAX_DEPTH) {
                    $children = self::normalizeItems($item['children'], $depth + 1, $count);
                } else {
                    // Too deep: lift grandchildren up to this level instead of dropping them.
                    $out[] = $entry + ['children' => []];
                    foreach (self::normalizeItems($item['children'], $depth, $count) as $lifted) {
                        $out[] = $lifted;
                    }
                    continue;
                }
            }
            $out[] = $entry + ['children' => $children];
        }
        return $out;
    }

    private static function cleanLabel(mixed $value): string
    {
        $label = trim(is_scalar($value) ? (string) $value : '');
        return function_exists('mb_substr') ? mb_substr($label, 0, self::MAX_LABEL) : substr($label, 0, self::MAX_LABEL);
    }

    /**
     * Allow http(s), mailto:, tel:, anchors and relative or site paths.
     * Anything else with a scheme (javascript:, data:, ...) is refused.
     */
    public static function cleanUrl(mixed $value): string
    {
        $url = trim(is_scalar($value) ? (string) $value : '');
        if ($url === '' || strlen($url) > self::MAX_URL || preg_match('/[\x00-\x20\x7f]/', $url)) {
            return '';
        }
        if (str_starts_with($url, '//')) {
            return '';
        }
        if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $url, $m)) {
            if (strtolower($m[1]) === 'sz') {
                return FormModal::isOpenUrl($url) ? $url : '';
            }
            return in_array(strtolower($m[1]), ['http', 'https', 'mailto', 'tel'], true) ? $url : '';
        }
        return $url;
    }

    /**
     * Menu tree for the template context. Every item carries the same keys
     * (including an empty children list) so nested {{#each}} never inherits
     * values from its parent item.
     */
    public static function build(array $currentPage, ?string $webBase = null, ?array $settings = null): array
    {
        $webBase = $webBase ?? Config::siteWebBase();
        $settings = $settings ?? self::settings();
        $active = [];
        foreach (PageRepository::active() as $page) {
            $active[(int) $page['id']] = $page;
        }
        // Multilingual sites show each reader the menu in their own language.
        $lang = Languages::enabled() ? Languages::pageLang($currentPage) : null;

        if ($settings['mode'] === 'sections') {
            // Without extra items the menu is just the home page's sections, as before.
            if (($settings['sections_items'] ?? []) === []) {
                return self::sectionItems($active, $currentPage, $webBase, $lang);
            }
            return self::buildItems($settings['sections_items'], $active, $currentPage, $webBase, $lang);
        }

        if ($settings['mode'] !== 'custom') {
            $out = [];
            $notFound = SiteFiles::notFoundPageId();
            foreach ($active as $page) {
                if ((int) $page['id'] === $notFound || !PageKinds::listed((string) ($page['page_kind'] ?? ''), 'nav_picker') || ($lang !== null && Languages::pageLang($page) !== $lang)) {
                    continue;
                }
                $out[] = self::item($page, '', [], $currentPage, $webBase);
            }
            foreach (NavDestinations::all() as $dest) {
                if ($dest['auto'] && self::destinationInLang($dest, $lang)) {
                    $out[] = self::destinationItem($dest, '', [], $currentPage, $webBase);
                }
            }
            return $out;
        }

        return self::buildItems($settings['items'], $active, $currentPage, $webBase, $lang);
    }

    private static function buildItems(array $items, array $active, array $currentPage, string $webBase, ?string $lang = null): array
    {
        $out = [];
        foreach ($items as $item) {
            if (($item['type'] ?? 'page') === 'sections') {
                foreach (self::sectionItems($active, $currentPage, $webBase, $lang) as $section) {
                    $out[] = $section;
                }
                continue;
            }
            $children = self::buildItems($item['children'] ?? [], $active, $currentPage, $webBase, $lang);
            if (($item['type'] ?? 'page') === 'group') {
                if ($children !== []) {
                    $out[] = self::groupItem($item, $children);
                }
                continue;
            }
            if (($item['type'] ?? 'page') === 'link') {
                $out[] = self::linkItem($item, $children);
                continue;
            }
            if (($item['type'] ?? 'page') === 'destination') {
                $dest = NavDestinations::get((string) $item['dest']);
                if ($dest === null || !self::destinationInLang($dest, $lang)) {
                    // Plugin off or destination gone: keep subitems visible one level up.
                    foreach ($children as $child) {
                        $out[] = $child;
                    }
                    continue;
                }
                $out[] = self::destinationItem($dest, (string) ($item['label'] ?? ''), $children, $currentPage, $webBase);
                continue;
            }
            $page = $active[(int) $item['page_id']] ?? null;
            if ($page !== null && $lang !== null && Languages::pageLang($page) !== $lang) {
                // The menu lists pages once; show this reader's translation, or skip the item.
                $page = Languages::versionIn($page, $lang);
            }
            if ($page === null) {
                // Archived or deleted page: keep its subitems visible one level up.
                foreach ($children as $child) {
                    $out[] = $child;
                }
                continue;
            }
            $out[] = self::item($page, (string) ($item['label'] ?? ''), $children, $currentPage, $webBase);
        }
        return $out;
    }

    /** A heading with no address; `active` when a child is the current page or the section in view. */
    private static function groupItem(array $item, array $children): array
    {
        $childActive = false;
        foreach ($children as $child) {
            if ($child['active'] || $child['current']) {
                $childActive = true;
            }
        }
        return [
            'id' => null,
            'type' => 'group',
            'page_id' => null,
            'title' => (string) $item['label'],
            'label' => (string) $item['label'],
            'page_title' => '',
            'slug' => '',
            'url' => '',
            'external' => false,
            'current' => false,
            'active' => $childActive,
            'section' => false,
            'group' => true,
            'anchor' => '',
            'has_children' => true,
            'children' => $children,
        ];
    }

    private static function destinationInLang(array $dest, ?string $lang): bool
    {
        return $lang === null || $dest['lang'] === '' || $dest['lang'] === $lang;
    }

    /** A plugin destination: a link to a path under the site root (or any address a custom link accepts). */
    private static function destinationItem(array $dest, string $label, array $children, array $currentPage, string $webBase): array
    {
        $childActive = false;
        foreach ($children as $child) {
            if ($child['active']) {
                $childActive = true;
            }
        }
        $raw = (string) $dest['url'];
        $relative = !preg_match('#^([a-z][a-z0-9+.\-]*:|/|\#)#i', $raw);
        $url = $relative ? ($webBase === '/' ? $raw : $webBase . ltrim($raw, '/')) : $raw;
        $file = ltrim(strtok($raw, '#?') ?: '', '/');
        $current = $relative && $file !== '' && $file === ($currentPage['slug'] ?? null) . '.html';
        $title = $label !== '' ? $label : (string) $dest['label'];
        return [
            'id' => null,
            'type' => 'destination',
            'page_id' => null,
            'title' => $title,
            'label' => $title,
            'page_title' => '',
            'slug' => '',
            'url' => $url,
            'external' => preg_match('#^https?://#i', $url) === 1,
            'current' => $current,
            'active' => $current || $childActive,
            'section' => false,
            'group' => false,
            'anchor' => '',
            'has_children' => $children !== [],
            'children' => $children,
        ];
    }

    private static function linkItem(array $item, array $children): array
    {
        $childActive = false;
        foreach ($children as $child) {
            if ($child['active']) {
                $childActive = true;
            }
        }
        $url = (string) $item['url'];
        return [
            'id' => null,
            'type' => 'link',
            'page_id' => null,
            'title' => (string) $item['label'],
            'label' => (string) $item['label'],
            'page_title' => '',
            'slug' => '',
            'url' => $url,
            'external' => preg_match('#^https?://#i', $url) === 1,
            'current' => false,
            'active' => $childActive,
            'section' => false,
            'group' => false,
            'anchor' => '',
            'has_children' => $children !== [],
            'children' => $children,
        ];
    }

    /**
     * Menu items for the home page's blocks flagged "Show in menu".
     * On the home page they are plain #anchor links; elsewhere they point at the home page.
     */
    private static function sectionItems(array $active, array $currentPage, string $webBase, ?string $lang): array
    {
        $homeSlug = ($lang !== null && $lang !== '') ? Languages::slugFor('index', $lang) : 'index';
        $home = null;
        foreach ($active as $page) {
            if ($page['slug'] === $homeSlug) {
                $home = $page;
                break;
            }
        }
        if ($home === null) {
            return [];
        }
        $onHome = (string) $home['id'] === (string) ($currentPage['id'] ?? '') || $homeSlug === ($currentPage['slug'] ?? null);
        $base = $onHome ? '' : Compiler::pageUrl($homeSlug, $webBase);
        $out = [];
        foreach (BlockOptions::menuSections(PageRepository::tree((int) $home['id'])) as $section) {
            $out[] = [
                'id' => null,
                'type' => 'section',
                'page_id' => null,
                'title' => $section['label'],
                'label' => $section['label'],
                'page_title' => '',
                'slug' => '',
                'url' => $base . '#' . $section['anchor'],
                'external' => false,
                'current' => false,
                'active' => false,
                'section' => true,
                'group' => false,
                'anchor' => $section['anchor'],
                'has_children' => false,
                'children' => [],
            ];
        }
        return $out;
    }

    private static function item(array $page, string $label, array $children, array $currentPage, string $webBase): array
    {
        $current = (string) $page['id'] === (string) ($currentPage['id'] ?? '')
            || $page['slug'] === ($currentPage['slug'] ?? null);
        $childActive = false;
        foreach ($children as $child) {
            if ($child['active']) {
                $childActive = true;
            }
        }
        $pageTitle = (string) $page['title'];
        return [
            'id' => $page['id'],
            'type' => 'page',
            'page_id' => $page['id'],
            'title' => $label !== '' ? $label : $pageTitle,
            'label' => $label,
            'page_title' => $pageTitle,
            'slug' => $page['slug'],
            'url' => Compiler::pageUrl((string) $page['slug'], $webBase),
            'external' => false,
            'current' => $current,
            'active' => $current || $childActive,
            'section' => false,
            'group' => false,
            'anchor' => '',
            'has_children' => $children !== [],
            'children' => $children,
        ];
    }
}
