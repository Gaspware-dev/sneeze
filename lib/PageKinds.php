<?php

declare(strict_types=1);

/**
 * Page kinds a plugin owns, such as the posts of a CMS plugin. A kind is a label on an ordinary page
 * (pages.plugin_kind, "plugin.kind"), so publishing, history, comments, languages and redirects keep
 * working. A kind decides where its pages are listed and which editor opens them.
 *
 * The registry is rebuilt on every request by the plugins' boot(); nothing here is stored. A page whose
 * kind is not registered (the plugin is off or removed) behaves like an ordinary page.
 */
final class PageKinds
{
    /** Surfaces the studio lists pages on. */
    public const SURFACES = ['pages', 'tree', 'dashboard', 'link_picker', 'nav_picker'];

    /** @var array<string, array<string, mixed>> */
    private static array $kinds = [];

    /**
     * @param array<string, mixed> $spec
     * @return array<string, mixed> the stored kind
     */
    public static function register(string $pluginId, array $spec): array
    {
        $local = strtolower(trim((string) ($spec['id'] ?? '')));
        if (!preg_match('/^[a-z][a-z0-9_-]{0,30}$/', $local)) {
            throw new PluginException('Page kind id must be lowercase letters, digits, - or _');
        }
        $id = $pluginId . '.' . $local;
        if (isset(self::$kinds[$id])) {
            throw new PluginException('Page kind ' . $id . ' is already declared');
        }
        $label = trim((string) ($spec['label'] ?? ''));
        if ($label === '') {
            throw new PluginException('Page kind needs a label');
        }

        $prefix = '';
        if (isset($spec['prefix']) && trim((string) $spec['prefix']) !== '') {
            $prefix = strtolower(trim((string) $spec['prefix']));
            PageRepository::reservePrefix($pluginId, $prefix);
        }

        $listed = [];
        $given = is_array($spec['listed'] ?? null) ? $spec['listed'] : [];
        foreach (self::SURFACES as $surface) {
            // Hidden from the page editor's lists by default; link pickers still offer the pages.
            $default = in_array($surface, ['dashboard', 'link_picker'], true);
            $listed[$surface] = array_key_exists($surface, $given) ? (bool) $given[$surface] : $default;
        }

        $body = is_array($spec['body'] ?? null) ? $spec['body'] : [];
        $simpleBlock = (string) ($body['simple_block'] ?? 'richtext');
        $simpleField = (string) ($body['simple_field'] ?? 'body');
        if (!preg_match('/^[a-z0-9_-]{1,40}$/', $simpleBlock) || !preg_match('/^[a-z0-9_]{1,40}$/', $simpleField)) {
            throw new PluginException('body.simple_block and body.simple_field must be plain names');
        }

        $editor = is_array($spec['editor'] ?? null) ? $spec['editor'] : [];
        $templateId = isset($spec['template_id']) ? (int) $spec['template_id'] : null;

        return self::$kinds[$id] = [
            'id' => $id,
            'plugin_id' => $pluginId,
            'label' => $label,
            'plural' => trim((string) ($spec['plural'] ?? '')) ?: $label . 's',
            'prefix' => $prefix,
            'editor' => [
                'simple' => self::editorTarget($editor['simple'] ?? 'canvas', $pluginId),
                'pro' => self::editorTarget($editor['pro'] ?? 'canvas', $pluginId),
            ],
            'listed' => $listed,
            'body' => ['type' => 'blocks', 'simple_block' => $simpleBlock, 'simple_field' => $simpleField],
            'template_id' => $templateId !== null && $templateId > 0 ? $templateId : null,
        ];
    }

    /** "canvas" or "workspace:<id>[#fragment]"; the workspace id is this plugin's own workspace. */
    private static function editorTarget(mixed $value, string $pluginId): string
    {
        $value = trim((string) $value);
        if ($value === '' || $value === 'canvas') {
            return 'canvas';
        }
        if (!preg_match('/^workspace:([a-z0-9_-]{1,40})(#[A-Za-z0-9_{}.-]{0,60})?$/', $value, $m)) {
            throw new PluginException('Page kind editor must be "canvas" or "workspace:<id>[#fragment]"');
        }
        return $value;
    }

    public static function get(string $id): ?array
    {
        return self::$kinds[$id] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return self::$kinds;
    }

    /** @return list<array<string, mixed>> */
    public static function forPlugin(string $pluginId): array
    {
        return array_values(array_filter(self::$kinds, static fn (array $k): bool => $k['plugin_id'] === $pluginId));
    }

    /** The plugin that owns a kind id, whether or not it is registered right now. */
    public static function ownerOf(string $id): string
    {
        $dot = strpos($id, '.');
        return $dot === false ? '' : substr($id, 0, $dot);
    }

    /** A kind id as stored: "plugin.kind", lowercase, or '' for an ordinary page. */
    public static function clean(mixed $value): string
    {
        $value = strtolower(trim((string) $value));
        return preg_match('/^[a-z0-9_-]{1,40}\.[a-z][a-z0-9_-]{0,30}$/', $value) ? $value : '';
    }

    /** Whether pages of this kind show on a surface. Ordinary pages and unregistered kinds always do. */
    public static function listed(string $kindId, string $surface): bool
    {
        $kind = self::$kinds[$kindId] ?? null;
        return $kind === null || ($kind['listed'][$surface] ?? true);
    }

    /** Whether a slug sits under a prefix such as "posts/", with an optional language folder ("nb/posts/x") in front. */
    public static function inPrefix(string $slug, string $prefix): bool
    {
        $slug = strtolower($slug);
        return str_starts_with($slug, $prefix)
            || (bool) preg_match('#^[a-z]{2,3}(?:-[a-z0-9]+)?/#', $slug) && str_starts_with(substr($slug, (int) strpos($slug, '/') + 1), $prefix);
    }

    public static function forget(string $pluginId): void
    {
        self::$kinds = array_filter(self::$kinds, static fn (array $k): bool => $k['plugin_id'] !== $pluginId);
    }

    public static function reset(): void
    {
        self::$kinds = [];
    }
}
