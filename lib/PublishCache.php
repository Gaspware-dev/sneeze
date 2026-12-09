<?php

declare(strict_types=1);

/**
 * What the last publish of each page was built from, so Publish all can skip pages whose inputs and
 * output file have not changed. A page's input hash covers the page itself (settings, block tree,
 * custom fields) plus a site hash for everything shared: templates, design, chrome, global sections,
 * media, plugins and their data, the settings and the Sneeze version. A skipped page is not compiled,
 * gets no new revision and runs no per-page publish hooks. The output file is also checked against the
 * hash of what was written, so a page whose file was deleted or edited by hand is rebuilt.
 *
 * Also adds the indexes the studio and publisher need on the main tables.
 */
final class PublishCache
{
    /** Tables that never affect a page's HTML, or that are hashed per page instead. */
    private const IGNORED_TABLES = [
        'pages', 'page_blocks', 'page_meta', 'page_revisions', 'page_presence', 'page_comments', 'page_reviews',
        'sessions', 'audit_log', 'login_attempts', 'users', 'user_permissions', 'user_meta', 'api_tokens',
        'password_resets', 'recovery_codes', 'signed_links', 'notifications', 'notification_state',
        'form_submissions', 'deploy_targets', 'deploy_files', 'deploy_log', 'draft_checkpoints',
        'plugin_jobs', 'plugin_usage', 'publish_cache', 'redirects', 'page_redirects', 'toolchain',
    ];

    /** Page columns that change when a page is published or edited without changing its HTML. */
    private const VOLATILE_PAGE_COLUMNS = ['status', 'published_at', 'publish_at', 'updated_at', 'created_at', 'published_slug'];

    public static function ensureTable(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS publish_cache (
    page_id INTEGER PRIMARY KEY,
    input_hash TEXT NOT NULL,
    output_hash TEXT NOT NULL,
    output_path TEXT NOT NULL,
    built_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);
        self::ensureIndexes($pdo);
    }

    /** Indexes for the lookups the publisher and studio make on every page. Each is skipped when a column is missing. */
    public static function ensureIndexes(PDO $pdo): void
    {
        $indexes = [
            'idx_page_blocks_page' => 'page_blocks (page_id, parent_id, slot, sort_order)',
            'idx_page_blocks_parent' => 'page_blocks (parent_id)',
            'idx_page_revisions_page' => 'page_revisions (page_id, id)',
            'idx_pages_status' => 'pages (status, archived_at)',
            'idx_pages_template' => 'pages (template_id)',
            'idx_pages_kind' => 'pages (kind, archived_at)',
            'idx_cms_entries_source' => 'cms_entries (source_id)',
            'idx_sessions_expires' => 'sessions (expires_at)',
            'idx_audit_target' => 'audit_log (target_path)',
        ];
        foreach ($indexes as $name => $on) {
            try {
                $pdo->exec('CREATE INDEX IF NOT EXISTS ' . $name . ' ON ' . $on);
            } catch (Throwable) {
                // The table or a column does not exist in this install.
            }
        }
    }

    /** Everything shared between pages, as one hash. Compute once per run. */
    public static function siteHash(): string
    {
        $pdo = Database::pdo();
        $ctx = hash_init('sha256');
        // site_files_written only records hashes of generated files (robots.txt, .md copies); it never changes a page.
        $settings = array_diff_key(Config::all(), [ConfigKeys::SITE_FILES_WRITTEN => true]);
        hash_update($ctx, 'v1|' . Version::current() . '|' . date('Y') . '|' . json_encode($settings));
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            if (in_array($table, self::IGNORED_TABLES, true)) {
                continue;
            }
            hash_update($ctx, "\n#" . $table . "\n");
            $quoted = '"' . str_replace('"', '""', (string) $table) . '"';
            $stmt = $pdo->query('SELECT * FROM ' . $quoted . ' ORDER BY rowid');
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                hash_update($ctx, json_encode($row) . "\n");
            }
        }
        // Other pages matter only by what they are called and where they live (navigation, links, sitemap);
        // global sections are part of every page that uses them, so they count in full.
        hash_update($ctx, "\n#pages\n");
        $stmt = $pdo->query('SELECT * FROM pages ORDER BY id');
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (($row['kind'] ?? 'page') === 'global') {
                hash_update($ctx, json_encode($row) . '|' . self::blocksJson((int) $row['id']) . "\n");
                continue;
            }
            hash_update($ctx, json_encode([
                $row['id'], $row['slug'] ?? '', $row['title'] ?? '', $row['archived_at'] ?? null,
                $row['folder'] ?? '', $row['plugin_kind'] ?? '', $row['lang'] ?? '',
            ]) . "\n");
        }
        return hash_final($ctx);
    }

    /** Hash of one page's own inputs combined with the site hash. */
    public static function inputHash(int $pageId, string $siteHash): string
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM pages WHERE id = ?');
        $stmt->execute([$pageId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return '';
        }
        if (($row['kind'] ?? 'page') !== 'global') {
            foreach (self::VOLATILE_PAGE_COLUMNS as $col) {
                unset($row[$col]);
            }
        }
        $meta = $pdo->prepare('SELECT plugin_id, meta_key, value_json FROM page_meta WHERE page_id = ? ORDER BY plugin_id, meta_key');
        $meta->execute([$pageId]);
        return hash('sha256', $siteHash . '|' . json_encode($row) . '|' . self::blocksJson($pageId) . '|' . json_encode($meta->fetchAll(PDO::FETCH_NUM)));
    }

    private static function blocksJson(int $pageId): string
    {
        $stmt = Database::pdo()->prepare(
            'SELECT id, block_type_id, parent_id, slot, sort_order, data_json, cms_source_id, cms_entry_key
             FROM page_blocks WHERE page_id = ? ORDER BY id'
        );
        $stmt->execute([$pageId]);
        return json_encode($stmt->fetchAll(PDO::FETCH_NUM)) ?: '';
    }

    /**
     * Whether the page can be skipped: same inputs as its last publish and the file on disk still
     * holds what that publish wrote.
     */
    public static function isCurrent(int $pageId, string $inputHash, Publisher $publisher): bool
    {
        if ($inputHash === '') {
            return false;
        }
        $stmt = Database::pdo()->prepare('SELECT input_hash, output_hash, output_path FROM publish_cache WHERE page_id = ?');
        $stmt->execute([$pageId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !hash_equals((string) $row['input_hash'], $inputHash)) {
            return false;
        }
        $file = $publisher->siteFile((string) $row['output_path']);
        return $file !== null && is_file($file) && hash_file('sha256', $file) === (string) $row['output_hash'];
    }

    public static function record(int $pageId, string $inputHash, string $html, string $relativePath): void
    {
        if ($inputHash === '') {
            return;
        }
        Database::pdo()->prepare(
            "INSERT INTO publish_cache (page_id, input_hash, output_hash, output_path, built_at) VALUES (?, ?, ?, ?, datetime('now'))
             ON CONFLICT(page_id) DO UPDATE SET input_hash = excluded.input_hash, output_hash = excluded.output_hash,
                 output_path = excluded.output_path, built_at = excluded.built_at"
        )->execute([$pageId, $inputHash, hash('sha256', $html), $relativePath]);
    }

    public static function forget(int $pageId): void
    {
        Database::pdo()->prepare('DELETE FROM publish_cache WHERE page_id = ?')->execute([$pageId]);
    }

    public static function clear(): void
    {
        Database::pdo()->exec('DELETE FROM publish_cache');
    }
}
