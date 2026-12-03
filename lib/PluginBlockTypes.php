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

    private static bool $listening = false;

    /**
     * @param array<string, mixed> $spec slug, name, category, icon, schema, css, js, render
     * @return array<string, mixed> the block type row
     */
    public static function register(string $pluginId, array $spec): array
    {
        $slug = TemplateRepository::slug($pluginId . '-' . (string) ($spec['slug'] ?? ''));
        $name = trim((string) ($spec['name'] ?? ''));
        $render = $spec['render'] ?? null;
        if (trim((string) ($spec['slug'] ?? '')) === '' || $name === '' || !is_callable($render)) {
            throw new PluginException('registerBlockType() needs slug, name and a render callback');
        }
        $schema = is_array($spec['schema'] ?? null) ? $spec['schema'] : [];
        $schema['plugin'] = $pluginId;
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
