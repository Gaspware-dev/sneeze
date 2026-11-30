<?php

declare(strict_types=1);

/**
 * Site navigation settings.
 *
 * Stored as JSON in site_chrome.nav_json:
 *   {"mode": "auto"|"custom", "items": [{"page_id": 1, "label": "", "children": [...]}]}
 *
 * In auto mode the menu lists every page that is not archived, as before.
 * In custom mode only the listed pages appear, in the stored order, with an
 * optional label override and one level of subitems.
 */
class NavRepository
{
    public const MAX_DEPTH = 2;
    public const MAX_ITEMS = 200;
    public const MAX_LABEL = 200;

    public static function settings(): array
    {
        DesignRepository::ensureChrome();
        $raw = Database::pdo()->query('SELECT nav_json FROM site_chrome WHERE id = 1')->fetchColumn();
        $decoded = json_decode((string) ($raw ?: ''), true);
        return self::normalize(is_array($decoded) ? $decoded : []);
    }

    public static function save(array $body): array
    {
        $settings = self::normalize($body);
        DesignRepository::ensureChrome();
        Database::pdo()->prepare(
            'UPDATE site_chrome SET nav_json = ?, updated_at = datetime(\'now\') WHERE id = 1'
        )->execute([Json::encode($settings)]);
        return self::settings();
    }

    public static function normalize(array $body): array
    {
        $mode = ($body['mode'] ?? 'auto') === 'custom' ? 'custom' : 'auto';
        $count = 0;
        $items = self::normalizeItems(is_array($body['items'] ?? null) ? $body['items'] : [], 1, $count);
        return ['mode' => $mode, 'items' => $items];
    }

    private static function normalizeItems(array $items, int $depth, int &$count): array
    {
        $out = [];
        foreach ($items as $item) {
            if (!is_array($item) || $count >= self::MAX_ITEMS) {
                continue;
            }
            $pageId = (int) ($item['page_id'] ?? 0);
            if ($pageId <= 0) {
                continue;
            }
            $count++;
            $label = trim((string) ($item['label'] ?? ''));
            if (function_exists('mb_substr')) {
                $label = mb_substr($label, 0, self::MAX_LABEL);
            } else {
                $label = substr($label, 0, self::MAX_LABEL);
            }
            $children = [];
            if (is_array($item['children'] ?? null)) {
                if ($depth < self::MAX_DEPTH) {
                    $children = self::normalizeItems($item['children'], $depth + 1, $count);
                } else {
                    // Too deep: lift grandchildren up to this level instead of dropping them.
                    $out[] = ['page_id' => $pageId, 'label' => $label, 'children' => []];
                    foreach (self::normalizeItems($item['children'], $depth, $count) as $lifted) {
                        $out[] = $lifted;
                    }
                    continue;
                }
            }
            $out[] = ['page_id' => $pageId, 'label' => $label, 'children' => $children];
        }
        return $out;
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

        if ($settings['mode'] !== 'custom') {
            $out = [];
            foreach ($active as $page) {
                $out[] = self::item($page, '', [], $currentPage, $webBase);
            }
            return $out;
        }

        return self::buildItems($settings['items'], $active, $currentPage, $webBase);
    }

    private static function buildItems(array $items, array $active, array $currentPage, string $webBase): array
    {
        $out = [];
        foreach ($items as $item) {
            $children = self::buildItems($item['children'] ?? [], $active, $currentPage, $webBase);
            $page = $active[(int) $item['page_id']] ?? null;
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
            'page_id' => $page['id'],
            'title' => $label !== '' ? $label : $pageTitle,
            'label' => $label,
            'page_title' => $pageTitle,
            'slug' => $page['slug'],
            'url' => Compiler::pageUrl((string) $page['slug'], $webBase),
            'current' => $current,
            'active' => $current || $childActive,
            'has_children' => $children !== [],
            'children' => $children,
        ];
    }
}
