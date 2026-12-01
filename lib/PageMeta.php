<?php

declare(strict_types=1);

/**
 * Custom page fields owned by plugins. A plugin declares fields with PluginApi::pageField(); the studio draws
 * them in the page settings and the values live in page_meta, one row per page, plugin and key.
 */
final class PageMeta
{
    public const TYPES = ['text', 'textarea', 'number', 'checkbox', 'select', 'date', 'image'];

    /** @var array<string, array<string, array<string, mixed>>> plugin id => key => normalized field spec */
    private static array $fields = [];

    public static function ensureTable(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS page_meta (
    page_id INTEGER NOT NULL,
    plugin_id TEXT NOT NULL,
    meta_key TEXT NOT NULL,
    value_json TEXT NOT NULL,
    PRIMARY KEY (page_id, plugin_id, meta_key)
)
SQL);
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    public static function declare(string $pluginId, array $spec): array
    {
        $key = $spec['key'] ?? '';
        $label = $spec['label'] ?? '';
        $type = $spec['type'] ?? 'text';
        if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,40}$/', $key)) {
            throw new PluginException('Page field key is invalid');
        }
        if (!is_string($label) || trim($label) === '') {
            throw new PluginException('Page field label is required');
        }
        if (!is_string($type) || !in_array($type, self::TYPES, true)) {
            throw new PluginException('Page field type must be one of ' . implode(', ', self::TYPES));
        }
        $field = ['key' => $key, 'label' => trim($label), 'type' => $type, 'plugin_id' => $pluginId];
        if ($type === 'select') {
            $options = [];
            foreach (is_array($spec['options'] ?? null) ? $spec['options'] : [] as $option) {
                if (is_string($option) && $option !== '') {
                    $options[] = ['value' => $option, 'label' => $option];
                } elseif (is_array($option) && is_string($option['value'] ?? null) && $option['value'] !== '') {
                    $options[] = ['value' => $option['value'], 'label' => (string) ($option['label'] ?? $option['value'])];
                }
            }
            if ($options === []) {
                throw new PluginException('Select page field requires options');
            }
            $field['options'] = $options;
        }
        if (isset($spec['help']) && is_string($spec['help'])) {
            $field['help'] = $spec['help'];
        }
        self::$fields[$pluginId][$key] = $field;
        return $field;
    }

    /** @return array<string, array<string, array<string, mixed>>> */
    public static function declared(): array
    {
        return self::$fields;
    }

    public static function forget(string $pluginId): void
    {
        unset(self::$fields[$pluginId]);
    }

    public static function reset(): void
    {
        self::$fields = [];
    }

    /** @return array<string, array<string, mixed>> plugin id => key => value, every plugin */
    public static function forPage(int $pageId): array
    {
        $stmt = Database::pdo()->prepare('SELECT plugin_id, meta_key, value_json FROM page_meta WHERE page_id = ?');
        $stmt->execute([$pageId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[(string) $row['plugin_id']][(string) $row['meta_key']] = json_decode((string) $row['value_json'], true);
        }
        return $out;
    }

    /** @return array<int, array<string, mixed>> page id => key => value, for one plugin */
    public static function forPlugin(string $pluginId): array
    {
        $stmt = Database::pdo()->prepare('SELECT page_id, meta_key, value_json FROM page_meta WHERE plugin_id = ?');
        $stmt->execute([$pluginId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[(int) $row['page_id']][(string) $row['meta_key']] = json_decode((string) $row['value_json'], true);
        }
        return $out;
    }

    /** Store one value. Null deletes it. */
    public static function set(int $pageId, string $pluginId, string $key, mixed $value): void
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,40}$/', $key)) {
            throw new PluginException('Page meta key is invalid');
        }
        if ($value === null) {
            Database::pdo()->prepare('DELETE FROM page_meta WHERE page_id = ? AND plugin_id = ? AND meta_key = ?')
                ->execute([$pageId, $pluginId, $key]);
            return;
        }
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || strlen($json) > 100000) {
            throw new PluginException('Page meta value cannot be stored');
        }
        Database::pdo()->prepare(
            'INSERT INTO page_meta (page_id, plugin_id, meta_key, value_json) VALUES (?, ?, ?, ?)
             ON CONFLICT(page_id, plugin_id, meta_key) DO UPDATE SET value_json = excluded.value_json'
        )->execute([$pageId, $pluginId, $key, $json]);
    }

    public static function deleteForPage(int $pageId): void
    {
        Database::pdo()->prepare('DELETE FROM page_meta WHERE page_id = ?')->execute([$pageId]);
    }

    /**
     * Save the values the studio sent. Only declared fields are accepted, coerced to the field type.
     *
     * @param array<string, mixed> $meta plugin id => key => value
     */
    public static function saveSubmitted(int $pageId, array $meta): void
    {
        foreach ($meta as $pluginId => $values) {
            if (!is_string($pluginId) || !is_array($values) || !isset(self::$fields[$pluginId])) {
                continue;
            }
            foreach ($values as $key => $value) {
                $field = self::$fields[$pluginId][(string) $key] ?? null;
                if ($field === null) {
                    continue;
                }
                self::set($pageId, $pluginId, (string) $key, self::coerce($field, $value));
            }
        }
    }

    /** @param array<string, mixed> $field */
    private static function coerce(array $field, mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }
        switch ($field['type']) {
            case 'number':
                return is_numeric($value) ? 0 + $value : null;
            case 'checkbox':
                return (bool) $value;
            case 'select':
                foreach ($field['options'] as $option) {
                    if ((string) $option['value'] === (string) $value) {
                        return (string) $value;
                    }
                }
                return null;
            case 'date':
                $text = is_scalar($value) ? trim((string) $value) : '';
                return preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) ? $text : null;
            default:
                return is_scalar($value) ? mb_substr((string) $value, 0, 20000) : null;
        }
    }
}
