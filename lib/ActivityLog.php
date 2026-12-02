<?php

declare(strict_types=1);

/**
 * Studio activity log: who changed what, and when.
 *
 * Rows live in the audit_log table. Core writes through Auth::audit(), plugins through
 * PluginApi::audit(); both end up in record(). Columns beyond the original five are added
 * by column check (ensureColumns), not by a user_version step.
 */
final class ActivityLog
{
    public const MAX_LIMIT = 200;
    private const MAX_DETAILS_BYTES = 4000;

    /** @var array<string, string> category id => label */
    public const CATEGORIES = [
        'pages' => 'Pages',
        'publishing' => 'Publishing',
        'media' => 'Media',
        'design' => 'Design & templates',
        'settings' => 'Settings',
        'plugins' => 'Plugins',
        'users' => 'Users & sign-in',
        'other' => 'Other',
    ];

    /** @var array<string, string> exact action => category */
    private const ACTION_CATEGORY = [
        'create_page' => 'pages', 'save_page' => 'pages', 'delete_page' => 'pages', 'archive_page' => 'pages',
        'restore_page' => 'pages', 'restore_from_trash' => 'pages', 'empty_trash' => 'pages', 'purge_trash_item' => 'pages', 'find_replace' => 'pages', 'move_pages' => 'pages', 'duplicate_page' => 'pages', 'translate_page' => 'pages', 'import_html' => 'pages', 'import_site' => 'pages',
        'publish' => 'publishing', 'share_preview' => 'publishing', 'unpublish' => 'publishing', 'rollback' => 'publishing', 'site_rollback' => 'publishing',
        'deploy' => 'publishing', 'deploy_target_add' => 'publishing', 'deploy_target_save' => 'publishing',
        'deploy_target_delete' => 'publishing',
        'upload' => 'media', 'replace_media' => 'media', 'delete_media' => 'media', 'update_media' => 'media',
        'media_folder' => 'media', 'media_bulk' => 'media',
        'save_template' => 'design', 'delete_template' => 'design', 'save_block_type' => 'design',
        'delete_block_type' => 'design', 'save_navigation' => 'design', 'save_chrome' => 'design',
        'save_tokens' => 'design', 'save_stylesheet' => 'design', 'delete_stylesheet' => 'design',
        'save_script' => 'design', 'delete_script' => 'design', 'save_toolchain' => 'design',
        'save_settings' => 'settings', 'languages' => 'settings', 'site_files' => 'settings',
        'save_htaccess' => 'settings', 'restore_htaccess' => 'settings', 'update_sneeze' => 'settings',
        'download_site_backup' => 'settings', 'restore_site_backup' => 'settings',
        'install_plugin' => 'plugins', 'enable_plugin' => 'plugins', 'disable_plugin' => 'plugins',
        'plugin_settings' => 'plugins', 'uninstall_plugin' => 'plugins', 'delete_plugin' => 'plugins',
        'create_user' => 'users', 'delete_user' => 'users', 'reset_password' => 'users', 'change_password' => 'users',
        'request_review' => 'publishing', 'approve_page' => 'publishing', 'request_page_changes' => 'publishing',
        'enable_2fa' => 'users', 'disable_2fa' => 'users', 'reset_2fa' => 'users', 'regenerate_recovery_codes' => 'users',
        'create_api_token' => 'users', 'revoke_api_token' => 'users',
        'login' => 'users', 'login_failed' => 'users', 'export_activity' => 'settings', 'logout' => 'users', 'delete_form_submission' => 'users',
    ];

    public static function ensureColumns(PDO $pdo): void
    {
        $cols = [];
        foreach ($pdo->query('PRAGMA table_info(audit_log)')->fetchAll() as $col) {
            $cols[$col['name']] = true;
        }
        $alters = [
            'username' => 'ALTER TABLE audit_log ADD COLUMN username TEXT',
            'source' => "ALTER TABLE audit_log ADD COLUMN source TEXT NOT NULL DEFAULT 'core'",
            'category' => 'ALTER TABLE audit_log ADD COLUMN category TEXT',
            'details_json' => 'ALTER TABLE audit_log ADD COLUMN details_json TEXT',
        ];
        foreach ($alters as $name => $sql) {
            if (!isset($cols[$name])) {
                $pdo->exec($sql);
            }
        }
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_audit_created ON audit_log(created_at, id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_audit_user ON audit_log(user_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_audit_category ON audit_log(category)');

        // Rows written before these columns existed.
        $old = $pdo->query('SELECT DISTINCT action FROM audit_log WHERE category IS NULL')->fetchAll(PDO::FETCH_COLUMN);
        if ($old) {
            $up = $pdo->prepare('UPDATE audit_log SET category = ?, source = ? WHERE category IS NULL AND action = ?');
            foreach ($old as $action) {
                [$source, $name] = self::splitAction((string) $action);
                $up->execute([self::categoryFor($source, $name), $source, $action]);
            }
        }
        $pdo->exec('UPDATE audit_log SET username = (SELECT username FROM users WHERE users.id = audit_log.user_id) WHERE username IS NULL AND user_id IS NOT NULL AND user_id > 0');
    }

    /** @return array{0: string, 1: string} source ('core' or plugin id) and action name */
    public static function splitAction(string $action): array
    {
        if (!isset(self::ACTION_CATEGORY[$action]) && str_contains($action, '.')) {
            [$source, $name] = explode('.', $action, 2);
            return [$source, $name];
        }
        return ['core', $action];
    }

    public static function categoryFor(string $source, string $action): string
    {
        if ($source !== 'core') {
            return 'plugins';
        }
        return self::ACTION_CATEGORY[$action] ?? 'other';
    }

    /**
     * @param array<string, mixed> $details Small JSON-able facts: before/after values, counts, titles.
     */
    public static function record(int $userId, string $action, ?string $target = null, array $details = [], ?string $ip = null): void
    {
        $pdo = Database::pdo();
        [$source, $name] = self::splitAction($action);
        $username = null;
        if ($userId > 0) {
            $stmt = $pdo->prepare('SELECT username FROM users WHERE id = ?');
            $stmt->execute([$userId]);
            $username = $stmt->fetchColumn() ?: null;
        }
        $json = null;
        if ($details !== []) {
            $json = json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($json === false || strlen($json) > self::MAX_DETAILS_BYTES) {
                $json = json_encode(['truncated' => true]);
            }
        }
        $pdo->prepare(
            'INSERT INTO audit_log (user_id, username, action, target_path, ip, source, category, details_json)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $userId > 0 ? $userId : null,
            $username,
            $action,
            $target,
            $ip ?? ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'),
            $source,
            self::categoryFor($source, $name),
            $json,
        ]);
    }

    /**
     * @param array<string, mixed> $filters user_id, category, action, source, q, from, to (dates, UTC), limit, offset
     * @return array{entries: list<array<string, mixed>>, total: int, limit: int, offset: int}
     */
    public static function query(array $filters = []): array
    {
        [$where, $args] = self::where($filters);
        $limit = max(1, min(self::MAX_LIMIT, (int) ($filters['limit'] ?? 50)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));
        $pdo = Database::pdo();

        $count = $pdo->prepare('SELECT COUNT(*) FROM audit_log a' . $where);
        $count->execute($args);

        $stmt = $pdo->prepare(
            'SELECT a.id, a.user_id, COALESCE(u.username, a.username) AS username, a.action, a.target_path, a.ip,
                    a.source, a.category, a.details_json, a.created_at
             FROM audit_log a LEFT JOIN users u ON u.id = a.user_id' . $where .
            ' ORDER BY a.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $stmt->execute($args);
        $entries = [];
        foreach ($stmt->fetchAll() as $row) {
            $entries[] = self::shape($row);
        }
        return ['entries' => $entries, 'total' => (int) $count->fetchColumn(), 'limit' => $limit, 'offset' => $offset];
    }

    /** @return list<array<string, mixed>> every match, oldest first, for export */
    public static function export(array $filters = [], int $max = 5000): array
    {
        [$where, $args] = self::where($filters);
        $stmt = Database::pdo()->prepare(
            'SELECT a.id, a.user_id, COALESCE(u.username, a.username) AS username, a.action, a.target_path, a.ip,
                    a.source, a.category, a.details_json, a.created_at
             FROM audit_log a LEFT JOIN users u ON u.id = a.user_id' . $where .
            ' ORDER BY a.id DESC LIMIT ' . max(1, $max)
        );
        $stmt->execute($args);
        return array_reverse(array_map([self::class, 'shape'], $stmt->fetchAll()));
    }

    /** @return array{users: list<array<string, mixed>>, categories: array<string, string>, sources: list<string>} */
    public static function facets(): array
    {
        $pdo = Database::pdo();
        $users = $pdo->query(
            'SELECT a.user_id AS id, COALESCE(u.username, a.username) AS username
             FROM audit_log a LEFT JOIN users u ON u.id = a.user_id
             WHERE a.user_id IS NOT NULL GROUP BY a.user_id ORDER BY username COLLATE NOCASE'
        )->fetchAll();
        $sources = $pdo->query("SELECT DISTINCT source FROM audit_log WHERE source IS NOT NULL AND source <> 'core' ORDER BY source")
            ->fetchAll(PDO::FETCH_COLUMN);
        return [
            'users' => array_map(static fn ($r) => ['id' => (int) $r['id'], 'username' => (string) ($r['username'] ?? '#' . $r['id'])], $users),
            'categories' => self::CATEGORIES,
            'sources' => array_map('strval', $sources),
        ];
    }

    /** Delete entries older than $days. Returns the number removed. */
    public static function prune(int $days): int
    {
        if ($days < 1) {
            return 0;
        }
        $stmt = Database::pdo()->prepare("DELETE FROM audit_log WHERE created_at < datetime('now', ?)");
        $stmt->execute(['-' . $days . ' days']);
        return $stmt->rowCount();
    }

    /** @return array{0: string, 1: list<mixed>} */
    private static function where(array $f): array
    {
        $parts = [];
        $args = [];
        if (!empty($f['user_id'])) {
            $parts[] = 'a.user_id = ?';
            $args[] = (int) $f['user_id'];
        }
        if (!empty($f['category']) && is_string($f['category'])) {
            $parts[] = 'a.category = ?';
            $args[] = $f['category'];
        }
        if (!empty($f['source']) && is_string($f['source'])) {
            $parts[] = 'a.source = ?';
            $args[] = $f['source'];
        }
        if (!empty($f['action']) && is_string($f['action'])) {
            $parts[] = 'a.action = ?';
            $args[] = $f['action'];
        }
        if (isset($f['q']) && is_string($f['q']) && trim($f['q']) !== '') {
            $like = '%' . addcslashes(trim($f['q']), '%_\\') . '%';
            $parts[] = "(a.action LIKE ? ESCAPE '\\' OR a.target_path LIKE ? ESCAPE '\\' OR a.details_json LIKE ? ESCAPE '\\')";
            array_push($args, $like, $like, $like);
        }
        if (!empty($f['from']) && is_string($f['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['from'])) {
            $parts[] = 'a.created_at >= ?';
            $args[] = $f['from'] . ' 00:00:00';
        }
        if (!empty($f['to']) && is_string($f['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['to'])) {
            $parts[] = 'a.created_at <= ?';
            $args[] = $f['to'] . ' 23:59:59';
        }
        return [$parts ? ' WHERE ' . implode(' AND ', $parts) : '', $args];
    }

    /** @param array<string, mixed> $row */
    private static function shape(array $row): array
    {
        $details = $row['details_json'] ? json_decode((string) $row['details_json'], true) : null;
        return [
            'id' => (int) $row['id'],
            'user_id' => $row['user_id'] !== null ? (int) $row['user_id'] : null,
            'username' => $row['username'] ?? null,
            'action' => (string) $row['action'],
            'target' => $row['target_path'],
            'ip' => $row['ip'],
            'source' => (string) ($row['source'] ?? 'core'),
            'category' => (string) ($row['category'] ?? 'other'),
            'details' => is_array($details) ? $details : null,
            'created_at' => (string) $row['created_at'],
        ];
    }
}
