<?php

declare(strict_types=1);

/**
 * Block types a plugin ships in code (API 7, PluginApi::registerBlockType()).
 *
 * The type is a block_types row with is_system = 2 (read-only in the studio, slug "<plugin id>-<slug>"). Its render
 * callback runs at publish time through the block.data hook and the result is placed in the block template, so
 * the published page holds plain HTML. The row goes away with the plugin when no page uses it.
 */
final class PluginBlockTypes
{
    public const MANAGED = 2;

    /** @var array<string, callable> full slug => render(array $data, array $context): string */
    private static array $renderers = [];

    /** @var array<string, array<string, array{path: string, content: string, version: string}>> full slug => kind => synced asset */
    private static array $assets = [];

    /** @var array<string, array<string, array{path: string, content: string, version: string}>> full slug => name => lazy asset (API 9, never linked from pages) */
    private static array $lazy = [];

    private static bool $listening = false;

    /**
     * @param array<string, mixed> $spec slug, name, category, icon, schema, css, js, assets, render
     * @param array<string, string> $sources assets.css and assets.js as absolute paths inside the plugin folder
     * @param array<string, string> $lazy assets.lazy: name => absolute path of a .js or .css file inside the plugin folder (API 9)
     * @return array<string, mixed> the block type row
     */
    public static function register(string $pluginId, array $spec, array $sources = [], array $lazy = []): array
    {
        $slug = TemplateRepository::slug($pluginId . '-' . (string) ($spec['slug'] ?? ''));
        $name = trim((string) ($spec['name'] ?? ''));
        $render = $spec['render'] ?? null;
        if (trim((string) ($spec['slug'] ?? '')) === '' || $name === '' || !is_callable($render)) {
            throw new PluginException('registerBlockType() needs slug, name and a render callback');
        }
        $schema = is_array($spec['schema'] ?? null) ? $spec['schema'] : [];
        $schema['plugin'] = $pluginId;
        unset($schema['assets']);
        $synced = [];
        foreach ($sources as $kind => $source) {
            $synced[$kind] = self::syncAsset($pluginId, $slug, (string) $kind, $source);
        }
        if ($synced !== []) {
            $schema['assets'] = array_map(static fn (array $a): string => $a['path'], $synced);
        }
        self::$assets[$slug] = $synced;
        self::$lazy[$slug] = [];
        foreach ($lazy as $name => $source) {
            $ext = strtolower(pathinfo($source, PATHINFO_EXTENSION));
            self::$lazy[$slug][(string) $name] = self::syncAsset($pluginId, $slug, $ext, $source, (string) $name);
        }
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT id, is_system FROM block_types WHERE slug = ?');
        $stmt->execute([$slug]);
        $row = $stmt->fetch();
        $values = [
            $name,
            trim((string) ($spec['category'] ?? 'content')) ?: 'content',
            trim((string) ($spec['icon'] ?? '■')) ?: '■',
            Json::encode($schema),
            '{{{plugin_html}}}',
            (string) ($spec['css'] ?? ''),
            (string) ($spec['js'] ?? ''),
        ];
        if ($row) {
            if ((int) $row['is_system'] !== self::MANAGED) {
                throw new PluginException('Block type ' . $slug . ' already exists and is not managed by a plugin');
            }
            $pdo->prepare("UPDATE block_types SET name = ?, category = ?, icon = ?, schema_json = ?, html = ?, css = ?, js = ?, updated_at = datetime('now') WHERE id = ?")
                ->execute([...$values, (int) $row['id']]);
            $id = (int) $row['id'];
        } else {
            $pdo->prepare('INSERT INTO block_types (name, category, icon, schema_json, html, css, js, slug, is_system) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([...$values, $slug, self::MANAGED]);
            $id = (int) $pdo->lastInsertId();
        }
        self::$renderers[$slug] = $render;
        self::listen();
        return BlockTypeRepository::get($id);
    }

    /**
     * Copy a plugin file to plugin-assets/<plugin id>/<slug>.<kind> once (again only when its content changed) and
     * declare it as the plugin's output, so deploys carry it and uninstall removes it.
     *
     * @return array{path: string, content: string, version: string}
     */
    private static function syncAsset(string $pluginId, string $slug, string $kind, string $source, ?string $lazyName = null): array
    {
        $content = file_get_contents($source);
        if ($content === false) {
            throw new PluginException('registerBlockType() assets.' . $kind . ' cannot be read');
        }
        $path = 'plugin-assets/' . $pluginId . '/' . $slug . ($lazyName === null ? '' : '--' . $lazyName) . '.' . $kind;
        $asset = ['path' => $path, 'content' => $content, 'version' => substr(sha1($content), 0, 8)];
        $root = rtrim(Config::siteRoot(), '/\\');
        if ($root === '') {
            return $asset;
        }
        $full = $root . '/' . $path;
        try {
            if (!is_file($full) || file_get_contents($full) !== $content) {
                $dir = dirname($full);
                if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                    throw new RuntimeException('Could not create ' . dirname($path));
                }
                $tmp = $full . '.tmp.' . bin2hex(random_bytes(4));
                if (file_put_contents($tmp, $content) === false || !rename($tmp, $full)) {
                    @unlink($tmp);
                    throw new RuntimeException('Could not write ' . $path);
                }
            }
            if (PluginOutputs::ownerOf($path) !== $pluginId) {
                PluginOutputs::declare($path, $pluginId);
            }
        } catch (RuntimeException $e) {
            PluginLog::write($pluginId, 'warning', $e->getMessage());
        }
        return $asset;
    }

    /**
     * What a page that uses a block type needs from its asset files. Published pages link the site path (with a
     * version query so browsers fetch a changed file); the studio preview gets the content inline.
     *
     * @param array<string, mixed> $type block type with its schema
     * @return array{css: list<string>, js: list<string>, inline_css: string, inline_js: string}
     */
    public static function assetsFor(array $type, bool $preview): array
    {
        $out = ['css' => [], 'js' => [], 'inline_css' => '', 'inline_js' => ''];
        $declared = is_array($type['schema']['assets'] ?? null) ? $type['schema']['assets'] : [];
        foreach (['css', 'js'] as $kind) {
            $path = is_string($declared[$kind] ?? null) ? $declared[$kind] : '';
            if ($path === '') {
                continue;
            }
            $known = self::$assets[(string) ($type['slug'] ?? '')][$kind] ?? null;
            if ($preview) {
                $content = $known['content'] ?? null;
                if ($content === null) {
                    $file = rtrim(Config::siteRoot(), '/\\') . '/' . $path;
                    $content = is_file($file) ? (string) file_get_contents($file) : '';
                }
                $out['inline_' . $kind] = $content;
            } else {
                $out[$kind][] = Compiler::absoluteUrl($path) . ($known ? '?v=' . $known['version'] : '');
            }
        }
        return $out;
    }

    /**
     * Published URL of a lazy asset (assets.lazy, API 9) with the ?v= hash of its content, so a changed file is fetched
     * again. Absolute path on the site (or the full URL when the site has a base URL), the same form the linked assets use.
     */
    public static function lazyUrl(string $fullSlug, string $name): string
    {
        $asset = self::$lazy[$fullSlug][$name] ?? null;
        if ($asset === null) {
            throw new PluginException('No lazy asset "' . $name . '" for block type ' . $fullSlug);
        }
        return Compiler::absoluteUrl($asset['path']) . '?v=' . $asset['version'];
    }

    private static function listen(): void
    {
        if (self::$listening) {
            return;
        }
        self::$listening = true;
        PluginHooks::listen(PluginHooks::BLOCK_DATA, static function (mixed $data, array $context): mixed {
            $slug = (string) ($context['block']['slug'] ?? '');
            if (!is_array($data) || !isset(self::$renderers[$slug])) {
                return $data;
            }
            $html = (self::$renderers[$slug])($data, ['preview' => !empty($context['preview']), 'page' => $context['page'] ?? null, 'block' => $context['block']]);
            $data['plugin_html'] = is_string($html) ? $html : '';
            return $data;
        }, 5, 'core', 'filter');
    }

    public static function reset(): void
    {
        self::$renderers = [];
        self::$assets = [];
        self::$lazy = [];
        self::$listening = false;
    }

    /** Remove a plugin's block types that no page uses. Returns the slugs it removed. @return list<string> */
    public static function purge(string $pluginId): array
    {
        $pdo = Database::pdo();
        $removed = [];
        foreach ($pdo->query('SELECT id, slug, schema_json FROM block_types WHERE is_system = ' . self::MANAGED)->fetchAll() as $row) {
            if ((Json::object($row['schema_json'] ?? '{}')['plugin'] ?? '') !== $pluginId) {
                continue;
            }
            $used = $pdo->prepare('SELECT COUNT(*) FROM page_blocks WHERE block_type_id = ?');
            $used->execute([(int) $row['id']]);
            if ((int) $used->fetchColumn() === 0) {
                $pdo->prepare('DELETE FROM block_types WHERE id = ?')->execute([(int) $row['id']]);
                $removed[] = (string) $row['slug'];
            }
        }
        return $removed;
    }
}
