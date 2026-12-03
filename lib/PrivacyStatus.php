<?php

declare(strict_types=1);

/**
 * The privacy check's last answer per page, kept for the dashboard. Each time a page is published its published
 * HTML is scanned (PrivacyChecker::scan) and the facts are stored in data/privacy-status.json; the dashboard then
 * evaluates them against the site's current settings without compiling anything. A page that was never
 * published since this feature arrived is counted as "not checked yet". Advisory only, like the check itself.
 */
final class PrivacyStatus
{
    private const MAX_ITEMS = 6;

    private static function path(): string
    {
        return Config::dataDir() . '/privacy-status.json';
    }

    /** @return array<string, array<string, mixed>> */
    private static function load(): array
    {
        $raw = @file_get_contents(self::path());
        $data = $raw === false ? null : json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    /** @param array<string, array<string, mixed>> $data */
    private static function store(array $data): void
    {
        @file_put_contents(self::path(), json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    /** Remember what a freshly published page does. Never throws: a failed scan must not fail a publish. */
    public static function record(int $pageId, array $page, string $html): void
    {
        try {
            $data = self::load();
            $data[(string) $pageId] = [
                'title' => (string) ($page['title'] ?? ''),
                'slug' => (string) ($page['slug'] ?? ''),
                'at' => date('c'),
                'facts' => PrivacyChecker::scan($html),
            ];
            self::store($data);
        } catch (Throwable $e) {
            error_log('Sneeze privacy status skipped: ' . $e->getMessage());
        }
    }

    /**
     * @return array{count: int, items: list<array{page_id: int, title: string, detail: string}>, more: int, unchecked: int, regimes: list<string>}
     */
    public static function summary(): array
    {
        $cache = self::load();
        $regimes = PrivacyChecker::regimes();
        $active = PageRepository::active();
        $known = [];
        $unchecked = 0;
        $privacyPage = false;
        foreach ($active as $page) {
            $entry = $cache[(string) $page['id']] ?? null;
            if (!is_array($entry) || !is_array($entry['facts'] ?? null)) {
                $unchecked += ($page['status'] ?? '') === 'published' ? 1 : 0;
                continue;
            }
            $known[] = [$page, $entry['facts']];
            $privacyPage = $privacyPage || !empty($entry['facts']['privacy_block']) || PrivacyChecker::looksLikePrivacyPage($page);
        }
        // A privacy page that is published but not scanned yet still counts, so it is not flagged as missing.
        foreach ($active as $page) {
            if (!isset($cache[(string) $page['id']]) && PrivacyChecker::looksLikePrivacyPage($page)) {
                $privacyPage = true;
            }
        }
        $site = PrivacyChecker::siteFacts($privacyPage);
        $items = [];
        foreach ($known as [$page, $facts]) {
            $result = PrivacyChecker::evaluate($facts, $regimes, $site, PrivacyChecker::disclosures($page, $regimes));
            foreach ($result['actions'] as $action) {
                $items[] = ['page_id' => (int) $page['id'], 'title' => (string) $page['title'], 'detail' => $action['what'] . ' Missing: ' . implode('; ', $action['missing']) . '.'];
            }
        }
        return [
            'count' => count($items),
            'items' => array_slice($items, 0, self::MAX_ITEMS),
            'more' => max(0, count($items) - self::MAX_ITEMS),
            'unchecked' => $unchecked,
            'regimes' => array_map(static fn (string $r): string => PrivacyChecker::REGIMES[$r] ?? $r, $regimes),
        ];
    }
}
