<?php

declare(strict_types=1);

/**
 * Public, expiring links to a plugin route, for things like a shareable draft preview. A link names one plugin
 * route path and carries a secret in ?sig=. The route has to be registered with signed: true; anyone holding a
 * valid link can GET it without signing in, and nobody else can. Links expire and can be revoked. They live
 * under the studio address on purpose: they are for people looking at something unpublished, so a published page
 * never links to one.
 */
final class SignedLinks
{
    public const MIN_TTL = 60;
    public const MAX_TTL = 90 * 86400;
    public const DEFAULT_TTL = 7 * 86400;

    public static function ensureTable(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS signed_links (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    plugin_id TEXT NOT NULL,
    path TEXT NOT NULL,
    label TEXT NOT NULL DEFAULT '',
    token_hash TEXT NOT NULL,
    expires_at TEXT NOT NULL,
    revoked_at TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_signed_links_path ON signed_links (plugin_id, path)');
    }

    /** Create a link. Returns the sig value to put in the URL; it cannot be read back later. */
    public static function create(string $pluginId, string $path, int $ttl, string $label = ''): string
    {
        $ttl = max(self::MIN_TTL, min(self::MAX_TTL, $ttl));
        $secret = bin2hex(random_bytes(24));
        $pdo = Database::pdo();
        $pdo->exec("DELETE FROM signed_links WHERE expires_at < datetime('now', '-30 days')");
        $pdo->prepare("INSERT INTO signed_links (plugin_id, path, label, token_hash, expires_at) VALUES (?, ?, ?, ?, datetime('now', ?))")
            ->execute([$pluginId, $path, mb_substr($label, 0, 120), hash('sha256', $secret), '+' . $ttl . ' seconds']);
        return ((int) $pdo->lastInsertId()) . '.' . $secret;
    }

    /** Whether the sig is a live link for exactly this plugin route. */
    public static function valid(string $pluginId, string $path, string $sig): bool
    {
        if (preg_match('/^(\d{1,12})\.([0-9a-f]{48})$/', $sig, $m) !== 1) {
            return false;
        }
        $stmt = Database::pdo()->prepare(
            "SELECT token_hash FROM signed_links WHERE id = ? AND plugin_id = ? AND path = ? AND revoked_at IS NULL AND expires_at > datetime('now')"
        );
        $stmt->execute([(int) $m[1], $pluginId, $path]);
        $hash = $stmt->fetchColumn();
        return is_string($hash) && hash_equals($hash, hash('sha256', $m[2]));
    }

    /**
     * @return list<array{id: int, path: string, label: string, expires_at: string, created_at: string, expired: bool, revoked: bool}>
     */
    public static function list(string $pluginId, ?string $path = null): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT id, path, label, expires_at, created_at, revoked_at, (expires_at <= datetime('now')) AS expired FROM signed_links
             WHERE plugin_id = ?" . ($path !== null ? ' AND path = ?' : '') . ' ORDER BY id DESC LIMIT 500'
        );
        $stmt->execute($path !== null ? [$pluginId, $path] : [$pluginId]);
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'path' => (string) $r['path'],
            'label' => (string) $r['label'],
            'expires_at' => (string) $r['expires_at'],
            'created_at' => (string) $r['created_at'],
            'expired' => (bool) $r['expired'],
            'revoked' => $r['revoked_at'] !== null,
        ], $stmt->fetchAll() ?: []);
    }

    public static function revoke(string $pluginId, int $id): bool
    {
        $stmt = Database::pdo()->prepare("UPDATE signed_links SET revoked_at = datetime('now') WHERE id = ? AND plugin_id = ? AND revoked_at IS NULL");
        $stmt->execute([$id, $pluginId]);
        return $stmt->rowCount() > 0;
    }

    /** Revoke every link to a path that has not expired or been revoked. Returns how many. */
    public static function revokePath(string $pluginId, string $path): int
    {
        $stmt = Database::pdo()->prepare("UPDATE signed_links SET revoked_at = datetime('now') WHERE plugin_id = ? AND path = ? AND revoked_at IS NULL AND expires_at > datetime('now')");
        $stmt->execute([$pluginId, $path]);
        return $stmt->rowCount();
    }

    public static function deleteForPlugin(string $pluginId): void
    {
        Database::pdo()->prepare('DELETE FROM signed_links WHERE plugin_id = ?')->execute([$pluginId]);
    }

    /**
     * A keyed hash of $subject that only someone holding this live link could ask for, or null when the sig is
     * not a live link for the route. A page served through a link uses it to vouch for the files it embeds, so
     * the link opens exactly those files and not the rest of the library.
     */
    public static function proof(string $pluginId, string $path, string $sig, string $subject): ?string
    {
        if (!self::valid($pluginId, $path, $sig)) {
            return null;
        }
        [$id] = explode('.', $sig, 2);
        $stmt = Database::pdo()->prepare('SELECT token_hash FROM signed_links WHERE id = ?');
        $stmt->execute([(int) $id]);
        $hash = $stmt->fetchColumn();
        return is_string($hash) ? substr(hash_hmac('sha256', $subject, $hash), 0, 24) : null;
    }
}
