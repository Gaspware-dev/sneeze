<?php

declare(strict_types=1);

/**
 * Permissions a plugin defines for its own features ("cms.publish"). Sneeze keeps its two roles, admin and
 * editor. A permission names the roles that have it by default; an admin can grant it to, or take it from, one
 * person. Admins always have every permission, so nobody can be locked out. Sneeze itself does not check plugin
 * permissions: the plugin asks PluginApi::can() where it needs to, for example in a publish.before listener.
 */
final class UserPermissions
{
    /** @var array<string, array<string, mixed>> permission => {key, plugin_id, label, roles} */
    private static array $declared = [];

    /** Permissions Sneeze itself defines. They survive reset() and forget(). */
    public const CORE_PUBLISH = 'core.publish';

    /** @return array<string, array<string, mixed>> */
    private static function core(): array
    {
        return [
            self::CORE_PUBLISH => [
                'key' => self::CORE_PUBLISH,
                'plugin_id' => 'core',
                'label' => 'Publish pages',
                'roles' => ['admin', 'editor'],
            ],
        ];
    }

    public static function ensureTable(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS user_permissions (
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    permission TEXT NOT NULL,
    allowed INTEGER NOT NULL,
    PRIMARY KEY (user_id, permission)
)
SQL);
    }

    /**
     * @param list<string> $roles roles that have it unless changed for a person: admin, editor
     * @return array<string, mixed>
     */
    public static function declare(string $pluginId, string $key, array $roles, string $label = ''): array
    {
        if (preg_match('/^[a-z][a-z0-9_-]{0,30}\.[a-z][a-z0-9_.-]{0,40}$/', $key) !== 1 || !str_starts_with($key, $pluginId . '.')) {
            throw new PluginException('A permission is named "' . $pluginId . '.something" in lowercase letters, digits, - and _');
        }
        $roles = array_values(array_unique(array_filter($roles, static fn ($r): bool => in_array($r, ['admin', 'editor'], true))));
        if (!in_array('admin', $roles, true)) {
            $roles[] = 'admin';
        }
        return self::$declared[$key] = [
            'key' => $key,
            'plugin_id' => $pluginId,
            'label' => $label !== '' ? $label : $key,
            'roles' => $roles,
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function declared(): array
    {
        return self::$declared;
    }

    /** Sneeze's own permissions and the plugins'. @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return self::core() + self::$declared;
    }

    public static function forget(string $pluginId): void
    {
        self::$declared = array_filter(self::$declared, static fn (array $p): bool => $p['plugin_id'] !== $pluginId);
    }

    public static function reset(): void
    {
        self::$declared = [];
    }

    /** Whether a person has a permission. A permission nobody declared belongs to admins only. */
    public static function can(int $userId, string $permission): bool
    {
        $stmt = Database::pdo()->prepare('SELECT role FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $role = $stmt->fetchColumn();
        if (!is_string($role)) {
            return false;
        }
        if ($role === 'admin') {
            return true;
        }
        $declared = self::all()[$permission] ?? null;
        if ($declared === null) {
            return false;
        }
        $override = Database::pdo()->prepare('SELECT allowed FROM user_permissions WHERE user_id = ? AND permission = ?');
        $override->execute([$userId, $permission]);
        $value = $override->fetchColumn();
        if ($value !== false) {
            return (bool) $value;
        }
        return in_array($role, $declared['roles'], true);
    }

    /**
     * Every declared permission for one person: key => bool.
     *
     * @return array<string, bool>
     */
    public static function forUser(int $userId): array
    {
        $out = [];
        foreach (self::$declared as $key => $_) {
            $out[$key] = self::can($userId, $key);
        }
        return $out;
    }

    /** Grants and refusals set for one person on top of the roles: permission => bool. @return array<string, bool> */
    public static function overrides(int $userId): array
    {
        $stmt = Database::pdo()->prepare('SELECT permission, allowed FROM user_permissions WHERE user_id = ?');
        $stmt->execute([$userId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[(string) $row['permission']] = (bool) $row['allowed'];
        }
        return $out;
    }

    /** Grant (true), refuse (false) or return to the role default (null). Only for declared permissions. */
    public static function set(int $userId, string $permission, ?bool $allowed): void
    {
        if (!isset(self::all()[$permission])) {
            throw new PluginException('Unknown permission ' . $permission);
        }
        $stmt = Database::pdo()->prepare('SELECT 1 FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        if (!$stmt->fetchColumn()) {
            throw new PluginException('User not found');
        }
        if ($allowed === null) {
            Database::pdo()->prepare('DELETE FROM user_permissions WHERE user_id = ? AND permission = ?')->execute([$userId, $permission]);
            return;
        }
        Database::pdo()->prepare(
            'INSERT INTO user_permissions (user_id, permission, allowed) VALUES (?, ?, ?)
             ON CONFLICT(user_id, permission) DO UPDATE SET allowed = excluded.allowed'
        )->execute([$userId, $permission, $allowed ? 1 : 0]);
    }
}
