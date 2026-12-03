<?php

declare(strict_types=1);

/**
 * Columns and badges a plugin adds to the studio's Pages list (API 7, PluginApi::pageListColumn()).
 *
 * A column shows a page meta key of the plugin, or values the plugin returns from the pages.column_values filter,
 * optionally mapped to a badge ("scheduled" -> warn). The registry is rebuilt on every request by boot().
 */
final class PluginListColumns
{
    public const TONES = ['neutral', 'good', 'warn', 'bad'];

    /** @var array<string, array<string, mixed>> */
    private static array $columns = [];

    /**
     * @param array<string, mixed> $spec id, label, key (page meta key), badges ({value: {label?, tone?}}), order
     * @return array<string, mixed>
     */
    public static function register(string $pluginId, array $spec): array
    {
        $local = strtolower(trim((string) ($spec['id'] ?? '')));
        if (preg_match('/^[a-z][a-z0-9_-]{0,30}$/', $local) !== 1) {
            throw new PluginException('Column id must be lowercase letters, digits, - or _');
        }
        $id = $pluginId . '.' . $local;
        if (isset(self::$columns[$id])) {
            throw new PluginException('Column ' . $id . ' is already declared');
        }
        $label = trim((string) ($spec['label'] ?? ''));
        if ($label === '') {
            throw new PluginException('A column needs a label');
        }
        $badges = [];
        foreach (is_array($spec['badges'] ?? null) ? $spec['badges'] : [] as $value => $badge) {
            $badge = is_array($badge) ? $badge : ['label' => (string) $badge];
            $badges[(string) $value] = [
                'label' => mb_substr(trim((string) ($badge['label'] ?? $value)), 0, 40),
                'tone' => in_array($badge['tone'] ?? '', self::TONES, true) ? $badge['tone'] : 'neutral',
            ];
        }
        return self::$columns[$id] = [
            'id' => $id,
            'plugin_id' => $pluginId,
            'label' => mb_substr($label, 0, 40),
            'key' => preg_match('/^[a-z][a-z0-9_]{0,40}$/', (string) ($spec['key'] ?? '')) === 1 ? (string) $spec['key'] : '',
            'badges' => $badges,
            'order' => max(-1000, min(1000, (int) ($spec['order'] ?? 0))),
        ];
    }

    public static function forget(string $pluginId): void
    {
        self::$columns = array_filter(self::$columns, static fn (array $c): bool => $c['plugin_id'] !== $pluginId);
    }

    public static function reset(): void
    {
        self::$columns = [];
    }

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        $list = array_values(self::$columns);
        usort($list, static fn (array $a, array $b): int => $a['order'] <=> $b['order'] ?: strcmp($a['id'], $b['id']));
        return $list;
    }

    /**
     * Values for the pages in a list: {column id: {page id: scalar}}.
     *
     * @param list<array<string, mixed>> $pages
     * @return array<string, array<int, string>>
     */
    public static function values(array $pages): array
    {
        $out = [];
        foreach (self::$columns as $id => $col) {
            $out[$id] = [];
            if ($col['key'] === '') {
                continue;
            }
            $meta = PageMeta::forPlugin((string) $col['plugin_id']);
            foreach ($pages as $page) {
                $value = $meta[(int) $page['id']][$col['key']] ?? null;
                if (is_scalar($value) && (string) $value !== '') {
                    $out[$id][(int) $page['id']] = mb_substr((string) $value, 0, 120);
                }
            }
        }
        if (self::$columns === []) {
            return [];
        }
        $filtered = PluginHooks::filter('pages.column_values', $out, ['columns' => array_keys(self::$columns), 'page_ids' => array_map(static fn (array $p): int => (int) $p['id'], $pages)]);
        $clean = [];
        foreach (is_array($filtered) ? $filtered : [] as $id => $values) {
            if (!isset(self::$columns[$id]) || !is_array($values)) {
                continue;
            }
            foreach ($values as $pageId => $value) {
                if (is_scalar($value) && (string) $value !== '') {
                    $clean[$id][(int) $pageId] = mb_substr((string) $value, 0, 120);
                }
            }
        }
        return $clean;
    }
}
