<?php

declare(strict_types=1);

/**
 * The studio notification center: comments, review requests, failed publishes, failed
 * background jobs and notices plugins post with PluginApi::notify().
 *
 * Rows live in `notifications`; who has read or dismissed one lives in `notification_state`,
 * one row per user and notification, so one person clearing their list leaves everyone
 * else's alone. Tables are created on connect (ensureTable), so there is no user_version step.
 *
 * Audience: "all" (every user), "admins", or "user" (the one user in user_id).
 * link is a studio route ("pages/about", "settings/activity") or an https:// URL.
 */
final class Notifications
{
    public const AUDIENCES = ['all', 'admins', 'user'];
    public const LEVELS = ['info', 'success', 'error'];
    public const MAX_TITLE = 200;
    public const MAX_BODY = 1000;
    public const MAX_ROWS = 500;
    public const MAX_AGE_DAYS = 90;
    public const MAX_LIMIT = 100;

    public static function ensureTable(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS notifications (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    kind TEXT NOT NULL DEFAULT 'notice',
    level TEXT NOT NULL DEFAULT 'info',
    title TEXT NOT NULL,
    body TEXT NOT NULL DEFAULT '',
    link TEXT NOT NULL DEFAULT '',
    source TEXT NOT NULL DEFAULT 'core',
    audience TEXT NOT NULL DEFAULT 'all',
    user_id INTEGER,
    dedupe_key TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_notifications_created ON notifications(id DESC)');
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS notification_state (
    notification_id INTEGER NOT NULL REFERENCES notifications(id) ON DELETE CASCADE,
    user_id INTEGER NOT NULL,
    read_at TEXT,
    dismissed INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (notification_id, user_id)
)
SQL);
    }

    /**
     * Post a notification. opts: kind, level, body, link, source, audience, user_id, dedupe_key.
     * With a dedupe_key, an equal notice posted in the last 24 hours is not added again.
     * Returns the new id, or null when it was a duplicate.
     *
     * @param array<string, mixed> $opts
     */
    public static function add(string $title, array $opts = []): ?int
    {
        $title = mb_substr(trim($title), 0, self::MAX_TITLE);
        if ($title === '') {
            throw new InvalidArgumentException('A notification needs a title');
        }
        $audience = (string) ($opts['audience'] ?? 'all');
        if (!in_array($audience, self::AUDIENCES, true)) {
            throw new InvalidArgumentException('Notification audience must be all, admins or user');
        }
        $userId = isset($opts['user_id']) ? (int) $opts['user_id'] : null;
        if ($audience === 'user' && !$userId) {
            throw new InvalidArgumentException('A notification for one user needs user_id');
        }
        $level = (string) ($opts['level'] ?? 'info');
        if (!in_array($level, self::LEVELS, true)) {
            throw new InvalidArgumentException('Notification level must be info, success or error');
        }
        $link = self::cleanLink((string) ($opts['link'] ?? ''));
        $key = isset($opts['dedupe_key']) && $opts['dedupe_key'] !== '' ? mb_substr((string) $opts['dedupe_key'], 0, 200) : null;
        $pdo = Database::pdo();
        if ($key !== null) {
            $stmt = $pdo->prepare("SELECT 1 FROM notifications WHERE dedupe_key = ? AND created_at > datetime('now', '-1 day') LIMIT 1");
            $stmt->execute([$key]);
            if ($stmt->fetchColumn() !== false) {
                return null;
            }
        }
        $pdo->prepare(
            'INSERT INTO notifications (kind, level, title, body, link, source, audience, user_id, dedupe_key)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            preg_replace('/[^a-z0-9_.-]/', '', strtolower((string) ($opts['kind'] ?? 'notice'))) ?: 'notice',
            $level,
            $title,
            mb_substr(trim((string) ($opts['body'] ?? '')), 0, self::MAX_BODY),
            $link,
            mb_substr((string) ($opts['source'] ?? 'core'), 0, 80),
            $audience,
            $audience === 'user' ? $userId : null,
            $key,
        ]);
        $id = (int) $pdo->lastInsertId();
        self::prune();
        return $id;
    }

    /** Core events must never fail because a notice could not be written. */
    public static function tryAdd(string $title, array $opts = []): void
    {
        try {
            self::add($title, $opts);
        } catch (Throwable $e) {
            error_log('Sneeze notification skipped: ' . $e->getMessage());
        }
    }

    /** Notify each of these users (ids), skipping $exceptUserId (the person who did the thing). */
    public static function addForUsers(array $userIds, string $title, array $opts = [], ?int $exceptUserId = null): void
    {
        foreach (array_unique(array_map('intval', $userIds)) as $id) {
            if ($id > 0 && $id !== $exceptUserId) {
                self::tryAdd($title, ['audience' => 'user', 'user_id' => $id] + $opts);
            }
        }
    }

    /** A studio route such as "pages/about", or an https URL. Anything else is dropped. */
    public static function cleanLink(string $link): string
    {
        $link = trim($link);
        if ($link === '') {
            return '';
        }
        if (preg_match('#^https://[^\s]+$#i', $link) === 1) {
            return mb_substr($link, 0, 500);
        }
        if (preg_match('#^[A-Za-z0-9_\-./%]+(\?[A-Za-z0-9_\-.%=&]*)?$#', $link) === 1 && !str_contains($link, '..') && !str_starts_with($link, '/')) {
            return mb_substr($link, 0, 300);
        }
        return '';
    }

    /**
     * What this user sees, newest first. $beforeId pages backwards.
     *
     * @param array<string, mixed> $user
     * @return array{notifications: list<array<string, mixed>>, unread: int, has_more: bool}
     */
    public static function forUser(array $user, int $limit = 30, bool $unreadOnly = false, ?int $beforeId = null): array
    {
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        [$visible, $params] = self::visibleSql($user);
        $params[':uid'] = (int) $user['id'];
        $sql = "SELECT n.*, s.read_at FROM notifications n
                LEFT JOIN notification_state s ON s.notification_id = n.id AND s.user_id = :uid
                WHERE {$visible} AND COALESCE(s.dismissed, 0) = 0";
        if ($unreadOnly) {
            $sql .= ' AND s.read_at IS NULL';
        }
        if ($beforeId !== null) {
            $sql .= ' AND n.id < :before';
            $params[':before'] = $beforeId;
        }
        $sql .= ' ORDER BY n.id DESC LIMIT ' . ($limit + 1);
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        return [
            'notifications' => array_map(static fn (array $r): array => [
                'id' => (int) $r['id'],
                'kind' => (string) $r['kind'],
                'level' => (string) $r['level'],
                'title' => (string) $r['title'],
                'body' => (string) $r['body'],
                'link' => (string) $r['link'],
                'source' => (string) $r['source'],
                'created_at' => (string) $r['created_at'],
                'read' => $r['read_at'] !== null,
            ], $rows),
            'unread' => self::unreadCount($user),
            'has_more' => $more,
        ];
    }

    /** @param array<string, mixed> $user */
    public static function unreadCount(array $user): int
    {
        [$visible, $params] = self::visibleSql($user);
        $params[':uid'] = (int) $user['id'];
        $stmt = Database::pdo()->prepare(
            "SELECT COUNT(*) FROM notifications n
             LEFT JOIN notification_state s ON s.notification_id = n.id AND s.user_id = :uid
             WHERE {$visible} AND COALESCE(s.dismissed, 0) = 0 AND s.read_at IS NULL"
        );
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Mark notifications read for this user. $ids null means all they can see.
     *
     * @param array<string, mixed> $user
     * @param list<int>|null $ids
     */
    public static function markRead(array $user, ?array $ids = null): void
    {
        self::setState($user, $ids, 'read_at = COALESCE(read_at, datetime(\'now\'))', "datetime('now')", 0);
    }

    /**
     * Remove notifications from this user's list. $ids null clears all they can see.
     *
     * @param array<string, mixed> $user
     * @param list<int>|null $ids
     */
    public static function dismiss(array $user, ?array $ids = null): void
    {
        self::setState($user, $ids, "dismissed = 1, read_at = COALESCE(read_at, datetime('now'))", "datetime('now')", 1);
    }

    /**
     * @param array<string, mixed> $user
     * @param list<int>|null $ids
     */
    private static function setState(array $user, ?array $ids, string $update, string $readExpr, int $dismissed): void
    {
        [$visible, $params] = self::visibleSql($user);
        $sql = "SELECT n.id FROM notifications n WHERE {$visible}";
        if ($ids !== null) {
            $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0));
            if ($ids === []) {
                return;
            }
            $sql .= ' AND n.id IN (' . implode(',', $ids) . ')';
        }
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);
        $pdo = Database::pdo();
        $insert = $pdo->prepare(
            "INSERT INTO notification_state (notification_id, user_id, read_at, dismissed) VALUES (?, ?, {$readExpr}, ?)
             ON CONFLICT(notification_id, user_id) DO UPDATE SET {$update}"
        );
        $pdo->beginTransaction();
        try {
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $insert->execute([(int) $id, (int) $user['id'], $dismissed]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * SQL condition (on alias n) for notifications this user may see, with its parameters.
     *
     * @param array<string, mixed> $user
     * @return array{0: string, 1: array<string, mixed>}
     */
    private static function visibleSql(array $user): array
    {
        $admin = ($user['role'] ?? '') === 'admin';
        $sql = "(n.audience = 'all' OR (n.audience = 'user' AND n.user_id = :uid2)" . ($admin ? " OR n.audience = 'admins'" : '') . ')';
        return [$sql, [':uid2' => (int) $user['id']]];
    }

    /** ids of all users with this role. @return list<int> */
    public static function userIdsWithRole(string $role): array
    {
        $stmt = Database::pdo()->prepare('SELECT id FROM users WHERE role = ?');
        $stmt->execute([$role]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    private static function prune(): void
    {
        $pdo = Database::pdo();
        $pdo->exec("DELETE FROM notifications WHERE created_at < datetime('now', '-" . self::MAX_AGE_DAYS . " days')");
        $pdo->exec('DELETE FROM notifications WHERE id <= (SELECT MAX(id) FROM notifications) - ' . self::MAX_ROWS);
        $pdo->exec('DELETE FROM notification_state WHERE notification_id NOT IN (SELECT id FROM notifications)');
    }
}
