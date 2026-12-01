<?php

declare(strict_types=1);

/**
 * Public profile of a studio user (display name, bio, avatar, links) and the extra profile fields plugins add with
 * PluginApi::userField(). Profile data is what a site may show: author pages, bylines and feeds. It never holds
 * anything secret. Plugin values live in user_meta, one row per user, plugin and key.
 */
final class UserProfiles
{
    public const TYPES = ['text', 'textarea', 'number', 'checkbox', 'select', 'url'];

    private const MAX_LINKS = 10;

    /** @var array<string, array<string, array<string, mixed>>> plugin id => key => normalized field spec */
    private static array $fields = [];

    public static function ensureTables(PDO $pdo): void
    {
        $have = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name');
        foreach (
            [
                'display_name' => "TEXT NOT NULL DEFAULT ''",
                'bio' => "TEXT NOT NULL DEFAULT ''",
                'avatar_media_id' => 'INTEGER',
                'links' => "TEXT NOT NULL DEFAULT ''",
            ] as $column => $type
        ) {
            if (!in_array($column, $have, true)) {
                $pdo->exec("ALTER TABLE users ADD COLUMN {$column} {$type}");
            }
        }
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS user_meta (
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    plugin_id TEXT NOT NULL,
    meta_key TEXT NOT NULL,
    value_json TEXT NOT NULL,
    PRIMARY KEY (user_id, plugin_id, meta_key)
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
            throw new PluginException('User field key is invalid');
        }
        if (!is_string($label) || trim($label) === '') {
            throw new PluginException('User field label is required');
        }
        if (!is_string($type) || !in_array($type, self::TYPES, true)) {
            throw new PluginException('User field type must be one of ' . implode(', ', self::TYPES));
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
                throw new PluginException('Select user field requires options');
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

    /** @return list<array<string, mixed>> every declared field, for the profile form */
    public static function declaredList(): array
    {
        $out = [];
        foreach (self::$fields as $fields) {
            foreach ($fields as $field) {
                $out[] = $field;
            }
        }
        return $out;
    }

    public static function forget(string $pluginId): void
    {
        unset(self::$fields[$pluginId]);
    }

    public static function reset(): void
    {
        self::$fields = [];
    }

    /**
     * Profiles of studio users, ordered by username. Plugin values of every plugin are under "meta".
     *
     * @param array<string, mixed> $filter ids (list of user ids), role (admin or editor)
     * @return list<array<string, mixed>>
     */
    public static function all(array $filter = []): array
    {
        $where = [];
        $params = [];
        if (isset($filter['ids']) && is_array($filter['ids'])) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $filter['ids']), static fn (int $id): bool => $id > 0)));
            if ($ids === []) {
                return [];
            }
            $where[] = 'id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            array_push($params, ...$ids);
        }
        if (isset($filter['role']) && in_array($filter['role'], ['admin', 'editor'], true)) {
            $where[] = 'role = ?';
            $params[] = $filter['role'];
        }
        $stmt = Database::pdo()->prepare(
            'SELECT id, username, role, display_name, bio, avatar_media_id, links, created_at FROM users'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY username'
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll() ?: [];
        $meta = [];
        if ($rows !== []) {
            $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
            $m = Database::pdo()->prepare(
                'SELECT user_id, plugin_id, meta_key, value_json FROM user_meta WHERE user_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
            );
            $m->execute($ids);
            foreach ($m->fetchAll() as $r) {
                $meta[(int) $r['user_id']][(string) $r['plugin_id']][(string) $r['meta_key']] = json_decode((string) $r['value_json'], true);
            }
        }
        return array_map(static fn (array $r): array => self::format($r, $meta[(int) $r['id']] ?? []), $rows);
    }

    /** @return array<string, mixed>|null */
    public static function get(int $userId): ?array
    {
        return self::all(['ids' => [$userId]])[0] ?? null;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, array<string, mixed>> $meta
     * @return array<string, mixed>
     */
    private static function format(array $row, array $meta): array
    {
        $links = json_decode((string) ($row['links'] ?? ''), true);
        $name = trim((string) ($row['display_name'] ?? ''));
        return [
            'id' => (int) $row['id'],
            'username' => (string) $row['username'],
            'role' => (string) $row['role'],
            'display_name' => $name !== '' ? $name : (string) $row['username'],
            'has_display_name' => $name !== '',
            'bio' => (string) ($row['bio'] ?? ''),
            'avatar_media_id' => isset($row['avatar_media_id']) ? (int) $row['avatar_media_id'] : null,
            'links' => is_array($links) ? array_values($links) : [],
            'meta' => $meta,
            'created_at' => (string) ($row['created_at'] ?? ''),
        ];
    }

    /**
     * Save the profile the studio sent. Keys left out keep their value. Plugin values are accepted for declared
     * fields only and coerced to the field type.
     *
     * @param array<string, mixed> $data display_name, bio, avatar_media_id (null clears), links, meta
     * @return array<string, mixed> the saved profile
     */
    public static function save(int $userId, array $data): array
    {
        if (self::get($userId) === null) {
            throw new PluginException('User not found');
        }
        $set = [];
        $params = [];
        if (array_key_exists('display_name', $data)) {
            $name = trim((string) preg_replace('/\s+/u', ' ', (string) $data['display_name']));
            if (mb_strlen($name) > 80) {
                throw new PluginException('Display name can be at most 80 characters');
            }
            $set[] = 'display_name = ?';
            $params[] = $name;
        }
        if (array_key_exists('bio', $data)) {
            $bio = trim((string) $data['bio']);
            if (mb_strlen($bio) > 2000) {
                throw new PluginException('Bio can be at most 2000 characters');
            }
            $set[] = 'bio = ?';
            $params[] = $bio;
        }
        if (array_key_exists('avatar_media_id', $data)) {
            $avatar = $data['avatar_media_id'];
            if ($avatar === null || $avatar === '' || (int) $avatar === 0) {
                $set[] = 'avatar_media_id = NULL';
            } else {
                $stmt = Database::pdo()->prepare('SELECT mime FROM media WHERE id = ?');
                $stmt->execute([(int) $avatar]);
                $mime = $stmt->fetchColumn();
                if (!is_string($mime) || !str_starts_with($mime, 'image/')) {
                    throw new PluginException('The avatar has to be an image from the media library');
                }
                $set[] = 'avatar_media_id = ?';
                $params[] = (int) $avatar;
            }
        }
        if (array_key_exists('links', $data)) {
            $set[] = 'links = ?';
            $params[] = (string) json_encode(self::cleanLinks($data['links']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if ($set !== []) {
            $params[] = $userId;
            Database::pdo()->prepare('UPDATE users SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($params);
        }
        if (isset($data['meta']) && is_array($data['meta'])) {
            self::saveSubmitted($userId, $data['meta']);
        }
        return self::get($userId) ?? [];
    }

    /**
     * @return list<array{label: string, url: string}>
     */
    public static function cleanLinks(mixed $links): array
    {
        if (!is_array($links)) {
            return [];
        }
        $out = [];
        foreach ($links as $link) {
            if (!is_array($link)) {
                continue;
            }
            $url = trim((string) ($link['url'] ?? ''));
            $label = trim((string) ($link['label'] ?? ''));
            if ($url === '') {
                continue;
            }
            if (preg_match('#^https?://[^\s<>"\']+$#i', $url) !== 1 || mb_strlen($url) > 300) {
                throw new PluginException('Links have to be http or https addresses');
            }
            $out[] = ['label' => mb_substr($label !== '' ? $label : (string) parse_url($url, PHP_URL_HOST), 0, 60), 'url' => $url];
            if (count($out) > self::MAX_LINKS) {
                throw new PluginException('A profile can have at most ' . self::MAX_LINKS . ' links');
            }
        }
        return $out;
    }

    /** @return array<string, mixed> key => value of one plugin for one user */
    public static function meta(int $userId, string $pluginId): array
    {
        $stmt = Database::pdo()->prepare('SELECT meta_key, value_json FROM user_meta WHERE user_id = ? AND plugin_id = ?');
        $stmt->execute([$userId, $pluginId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[(string) $row['meta_key']] = json_decode((string) $row['value_json'], true);
        }
        return $out;
    }

    /** Store one plugin value. Null deletes it. */
    public static function setMeta(int $userId, string $pluginId, string $key, mixed $value): void
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,40}$/', $key)) {
            throw new PluginException('User meta key is invalid');
        }
        $stmt = Database::pdo()->prepare('SELECT 1 FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        if (!$stmt->fetchColumn()) {
            throw new PluginException('User not found');
        }
        if ($value === null) {
            Database::pdo()->prepare('DELETE FROM user_meta WHERE user_id = ? AND plugin_id = ? AND meta_key = ?')->execute([$userId, $pluginId, $key]);
            return;
        }
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || strlen($json) > 20000) {
            throw new PluginException('User meta value cannot be stored');
        }
        Database::pdo()->prepare(
            'INSERT INTO user_meta (user_id, plugin_id, meta_key, value_json) VALUES (?, ?, ?, ?)
             ON CONFLICT(user_id, plugin_id, meta_key) DO UPDATE SET value_json = excluded.value_json'
        )->execute([$userId, $pluginId, $key, $json]);
    }

    /**
     * @param array<string, mixed> $meta plugin id => key => value
     */
    private static function saveSubmitted(int $userId, array $meta): void
    {
        foreach ($meta as $pluginId => $values) {
            if (!is_string($pluginId) || !is_array($values) || !isset(self::$fields[$pluginId])) {
                continue;
            }
            foreach ($values as $key => $value) {
                $field = self::$fields[$pluginId][$key] ?? null;
                if ($field === null) {
                    continue;
                }
                self::setMeta($userId, $pluginId, (string) $key, self::coerce($field, $value));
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
            case 'checkbox':
                return (bool) $value;
            case 'number':
                if (!is_numeric($value)) {
                    throw new PluginException($field['label'] . ' has to be a number');
                }
                return $value + 0;
            case 'select':
                $allowed = array_column($field['options'], 'value');
                if (!in_array((string) $value, $allowed, true)) {
                    throw new PluginException($field['label'] . ' has to be one of the options');
                }
                return (string) $value;
            case 'url':
                if (preg_match('#^https?://[^\s<>"\']+$#i', (string) $value) !== 1) {
                    throw new PluginException($field['label'] . ' has to be an http or https address');
                }
                return (string) $value;
            default:
                return mb_substr((string) $value, 0, $field['type'] === 'textarea' ? 5000 : 500);
        }
    }
}
