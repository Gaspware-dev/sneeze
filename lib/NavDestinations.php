<?php

declare(strict_types=1);

/**
 * Menu destinations a plugin offers, such as a blog index or a collection page that the plugin generates.
 * These are not rows in `pages`, so the menu picker would never list them. Settings → Navigation offers
 * them in custom and one-page menus; destinations declared with `auto` also join the automatic menu.
 *
 * The registry is rebuilt on every request by the plugins' boot(); nothing here is stored except the
 * menu items that point at a destination ({"type":"destination","dest":"cms.blog"}).
 */
final class NavDestinations
{
    /** @var array<string, array<string, mixed>> */
    private static array $items = [];

    /**
     * @param array<string, mixed> $spec id, label, url (a site path such as "posts.html"), auto?, lang?
     * @return array<string, mixed> the stored destination
     */
    public static function register(string $pluginId, array $spec): array
    {
        $local = strtolower(trim((string) ($spec['id'] ?? '')));
        if (!preg_match('/^[a-z][a-z0-9_-]{0,30}$/', $local)) {
            throw new PluginException('Nav destination id must be lowercase letters, digits, - or _');
        }
        $id = $pluginId . '.' . $local;
        if (isset(self::$items[$id])) {
            throw new PluginException('Nav destination ' . $id . ' is already declared');
        }
        $label = trim((string) ($spec['label'] ?? ''));
        if ($label === '') {
            throw new PluginException('Nav destination needs a label');
        }
        $url = NavRepository::cleanUrl($spec['url'] ?? '');
        if ($url === '') {
            throw new PluginException('Nav destination needs a valid url (a site path such as "posts.html")');
        }
        $lang = strtolower(trim((string) ($spec['lang'] ?? '')));
        return self::$items[$id] = [
            'id' => $id,
            'plugin_id' => $pluginId,
            'label' => mb_substr($label, 0, NavRepository::MAX_LABEL),
            'url' => $url,
            'auto' => !empty($spec['auto']),
            'lang' => preg_match('/^[a-z]{2,3}(?:-[a-z0-9]+)?$/', $lang) ? $lang : '',
        ];
    }

    public static function get(string $id): ?array
    {
        return self::$items[$id] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return self::$items;
    }

    public static function forget(string $pluginId): void
    {
        self::$items = array_filter(self::$items, static fn (array $d): bool => $d['plugin_id'] !== $pluginId);
    }

    public static function reset(): void
    {
        self::$items = [];
    }
}
