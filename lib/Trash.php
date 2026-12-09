<?php

declare(strict_types=1);

/**
 * Trash: deleted pages and media files wait here for 30 days (setting `trash_days`) before they are gone for good.
 *
 * A page is copied into `trash_items` (its row, its blocks and its plugin fields) just before the delete, so
 * every other query in Sneeze keeps seeing a plain deleted page. A media file keeps its row, tags and draft
 * file (and thumbnail) in `data/trash/{id}/`. Restoring puts the same ids back. Revisions, comments and
 * published files are not kept: a restored page comes back as a draft, to publish again.
 *
 * A page that was deleted frees its address at once; if someone has taken it by the time the page is
 * restored, the restored page gets a numbered address.
 */
final class Trash
{
    public const DEFAULT_DAYS = 30;

    public static function ensureTable(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS trash_items (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    type TEXT NOT NULL CHECK(type IN ('page', 'media')),
    title TEXT NOT NULL,
    detail TEXT NOT NULL DEFAULT '',
    payload_json TEXT NOT NULL,
    deleted_by INTEGER,
    deleted_at TEXT NOT NULL
)
SQL);
    }

    public static function days(): int
    {
        return max(1, min(365, (int) Config::get(ConfigKeys::TRASH_DAYS, self::DEFAULT_DAYS)));
    }

    private static function dir(int $trashId): string
    {
        return Config::dataDir() . '/trash/' . $trashId;
    }

    // ---- Pages ---------------------------------------------------------------------------

    /** Copy a page into the trash. Call before the page row is deleted. */
    public static function capturePage(int $pageId): int
    {
        $pdo = Database::pdo();
        $page = $pdo->prepare('SELECT * FROM pages WHERE id = ?');
        $page->execute([$pageId]);
        $row = $page->fetch();
        if (!$row) {
            return 0;
        }
        $blocks = $pdo->prepare('SELECT * FROM page_blocks WHERE page_id = ? ORDER BY id');
        $blocks->execute([$pageId]);
        $meta = $pdo->prepare('SELECT plugin_id, meta_key, value_json FROM page_meta WHERE page_id = ?');
        $meta->execute([$pageId]);
        $payload = ['page' => $row, 'blocks' => $blocks->fetchAll(), 'meta' => $meta->fetchAll()];
        $user = Auth::user();
        return self::insert('page', (string) $row['title'], '/' . $row['slug'], $payload, $user ? (int) $user['id'] : null);
    }

    /** @return array<string, mixed> the restored page */
    private static function restorePage(array $payload): array
    {
        $pdo = Database::pdo();
        $page = $payload['page'];
        $slug = (string) $page['slug'];
        $taken = $pdo->prepare('SELECT 1 FROM pages WHERE slug = ?');
        $base = $slug;
        for ($n = 2;; $n++) {
            $taken->execute([$slug]);
            if (!$taken->fetchColumn()) {
                break;
            }
            $slug = $base . '-' . $n;
        }
        $page['slug'] = $slug;
        $page['status'] = 'draft';
        $page['published_slug'] = null;
        $page['published_at'] = null;
        $page['archived_at'] = null;
        $page['publish_at'] = null;
        $page['unpublish_at'] = null;
        $exists = static function (string $table, mixed $id) use ($pdo): bool {
            if ($id === null || $id === '') {
                return false;
            }
            $stmt = $pdo->prepare("SELECT 1 FROM {$table} WHERE id = ?");
            $stmt->execute([$id]);
            return (bool) $stmt->fetchColumn();
        };
        if (!$exists('templates', $page['template_id'] ?? null)) {
            $page['template_id'] = (int) $pdo->query('SELECT id FROM templates ORDER BY id LIMIT 1')->fetchColumn() ?: null;
        }
        $pdo->beginTransaction();
        try {
            if ($exists('pages', $page['id'])) {
                unset($page['id']);
            }
            $newId = self::insertRow($pdo, 'pages', $page);
            $parents = [];
            $idMap = [];
            foreach ($payload['blocks'] as $block) {
                if (!$exists('block_types', $block['block_type_id'])) {
                    continue; // The block type was deleted meanwhile; its blocks cannot come back.
                }
                if (isset($block['cms_source_id']) && !$exists('cms_sources', $block['cms_source_id'])) {
                    $block['cms_source_id'] = null;
                }
                $oldId = (int) $block['id'];
                $parents[$oldId] = $block['parent_id'] !== null ? (int) $block['parent_id'] : null;
                $block['page_id'] = $newId;
                $block['parent_id'] = null;
                unset($block['id']);
                $idMap[$oldId] = self::insertRow($pdo, 'page_blocks', $block);
            }
            $link = $pdo->prepare('UPDATE page_blocks SET parent_id = ? WHERE id = ?');
            foreach ($parents as $oldId => $oldParent) {
                if ($oldParent !== null && isset($idMap[$oldParent])) {
                    $link->execute([$idMap[$oldParent], $idMap[$oldId]]);
                }
            }
            $meta = $pdo->prepare('INSERT OR REPLACE INTO page_meta (page_id, plugin_id, meta_key, value_json) VALUES (?, ?, ?, ?)');
            foreach ($payload['meta'] as $m) {
                $meta->execute([$newId, $m['plugin_id'], $m['meta_key'], $m['value_json']]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        $restored = PageRepository::get($newId, false);
        $user = Auth::user();
        PluginHooks::action(PluginHooks::PAGE_SAVED, [
            'page_id' => $newId,
            'slug' => (string) $restored['slug'],
            'old_slug' => null,
            'page_kind' => (string) $restored['page_kind'],
            'created' => true,
            'user_id' => $user ? (int) $user['id'] : null,
        ]);
        return $restored;
    }

    // ---- Media ---------------------------------------------------------------------------

    /**
     * Keep a media file's row, tags, draft file and thumbnail. Moves the files into the trash folder, so the
     * caller's own clean-up of the draft file and thumbnail finds nothing left to delete.
     *
     * @param array<string, mixed> $row
     */
    public static function captureMedia(array $row, string $draftFile, string $thumbFile): int
    {
        $pdo = Database::pdo();
        $tags = $pdo->prepare('SELECT tag FROM media_tags WHERE media_id = ?');
        $tags->execute([(int) $row['id']]);
        $user = Auth::user();
        $id = self::insert(
            'media',
            (string) ($row['title'] ?? '') !== '' ? (string) $row['title'] : (string) $row['filename'],
            (string) $row['mime'],
            ['media' => $row, 'tags' => $tags->fetchAll(PDO::FETCH_COLUMN), 'had_file' => is_file($draftFile), 'had_thumb' => is_file($thumbFile)],
            $user ? (int) $user['id'] : null
        );
        $dir = self::dir($id);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        if (is_file($draftFile)) {
            @rename($draftFile, $dir . '/file') || (@copy($draftFile, $dir . '/file') && @unlink($draftFile));
        }
        if (is_file($thumbFile)) {
            @rename($thumbFile, $dir . '/thumb.jpg');
        }
        return $id;
    }

    /** @return array<string, mixed> the restored file's row */
    private static function restoreMedia(int $trashId, array $payload): array
    {
        $pdo = Database::pdo();
        $row = $payload['media'];
        $dir = self::dir($trashId);
        $key = MediaStore::storageKey((string) $row['path']);
        $target = MediaStore::draftAbs($key);
        if (is_file($target)) {
            // A newer upload has the same name; the restored file takes a numbered one.
            $info = pathinfo($key);
            for ($n = 2;; $n++) {
                $candidate = ($info['dirname'] !== '.' ? $info['dirname'] . '/' : '') . $info['filename'] . '-' . $n . (isset($info['extension']) ? '.' . $info['extension'] : '');
                if (!is_file(MediaStore::draftAbs($candidate))) {
                    $key = $candidate;
                    break;
                }
            }
            $row['path'] = (str_starts_with((string) $row['path'], Config::uploadDir() . '/') ? Config::uploadDir() . '/' : '') . $key;
            $target = MediaStore::draftAbs($key);
        }
        if (!empty($payload['had_file'])) {
            if (!is_file($dir . '/file')) {
                Response::error('The file itself is gone from the trash, so it cannot be restored', 410);
            }
            @mkdir(dirname($target), 0755, true);
            if (!@rename($dir . '/file', $target) && !(@copy($dir . '/file', $target) && @unlink($dir . '/file'))) {
                Response::error('Could not move the file back. Check that the uploads folder is writable.', 500);
            }
        }
        if (!empty($payload['had_thumb']) && is_file($dir . '/thumb.jpg')) {
            @mkdir(Config::dataDir() . '/thumbs', 0750, true);
            @rename($dir . '/thumb.jpg', Config::dataDir() . '/thumbs/' . (int) $row['id'] . '.jpg');
        }
        $folder = $row['folder_id'] ?? null;
        if ($folder !== null) {
            $has = $pdo->prepare('SELECT 1 FROM media_folders WHERE id = ?');
            $has->execute([$folder]);
            if (!$has->fetchColumn()) {
                $row['folder_id'] = null;
            }
        }
        $pdo->beginTransaction();
        try {
            self::insertRow($pdo, 'media', $row, true);
            $tag = $pdo->prepare('INSERT OR IGNORE INTO media_tags (media_id, tag) VALUES (?, ?)');
            foreach ($payload['tags'] as $t) {
                $tag->execute([(int) $row['id'], (string) $t]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $row;
    }

    // ---- The list --------------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public static function items(): array
    {
        self::expire();
        $rows = Database::pdo()->query('SELECT id, type, title, detail, deleted_by, deleted_at FROM trash_items ORDER BY id DESC')->fetchAll();
        $days = self::days();
        return array_map(static function (array $r) use ($days): array {
            $left = (int) ceil((strtotime((string) $r['deleted_at']) + $days * 86400 - time()) / 86400);
            return [
                'id' => (int) $r['id'],
                'type' => (string) $r['type'],
                'title' => (string) $r['title'],
                'detail' => (string) $r['detail'],
                'deleted_at' => (string) $r['deleted_at'],
                'days_left' => max(0, $left),
            ];
        }, $rows);
    }

    /** @return array<string, mixed> what came back: {type, page} or {type, media} */
    public static function restore(int $id): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM trash_items WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            Response::error('Not found in the trash', 404);
        }
        $payload = json_decode((string) $row['payload_json'], true);
        if (!is_array($payload)) {
            Response::error('This trash item is damaged', 500);
        }
        $result = $row['type'] === 'page'
            ? ['type' => 'page', 'page' => self::restorePage($payload)]
            : ['type' => 'media', 'media' => self::restoreMedia($id, $payload)];
        self::forget($id);
        return $result;
    }

    public static function purge(int $id): void
    {
        $stmt = Database::pdo()->prepare('SELECT 1 FROM trash_items WHERE id = ?');
        $stmt->execute([$id]);
        if (!$stmt->fetchColumn()) {
            Response::error('Not found in the trash', 404);
        }
        self::forget($id);
    }

    public static function empty(): int
    {
        $ids = Database::pdo()->query('SELECT id FROM trash_items')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            self::forget((int) $id);
        }
        return count($ids);
    }

    /** Remove what has been in the trash longer than the setting allows. */
    public static function expire(): int
    {
        $stmt = Database::pdo()->prepare('SELECT id FROM trash_items WHERE deleted_at < ?');
        $stmt->execute([date('Y-m-d H:i:s', time() - self::days() * 86400)]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            self::forget((int) $id);
        }
        return count($ids);
    }

    private static function forget(int $id): void
    {
        Database::pdo()->prepare('DELETE FROM trash_items WHERE id = ?')->execute([$id]);
        $dir = self::dir($id);
        if (is_dir($dir)) {
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    // ---- Helpers -----------------------------------------------------------------------------

    private static function insert(string $type, string $title, string $detail, array $payload, ?int $userId): int
    {
        self::expire();
        $pdo = Database::pdo();
        $pdo->prepare('INSERT INTO trash_items (type, title, detail, payload_json, deleted_by, deleted_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$type, mb_substr($title, 0, 200), mb_substr($detail, 0, 200), json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), $userId, date('Y-m-d H:i:s')]);
        return (int) $pdo->lastInsertId();
    }

    /**
     * Insert a row, using only the columns this table still has.
     *
     * @param array<string, mixed> $row
     */
    private static function insertRow(PDO $pdo, string $table, array $row, bool $keepId = false): int
    {
        $have = array_column($pdo->query("PRAGMA table_info({$table})")->fetchAll(), 'name');
        $row = array_intersect_key($row, array_flip($have));
        if (!$keepId) {
            unset($row['id']);
        }
        $cols = array_keys($row);
        $pdo->prepare(
            "INSERT INTO {$table} (" . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')'
        )->execute(array_values($row));
        return $keepId && isset($row['id']) ? (int) $row['id'] : (int) $pdo->lastInsertId();
    }
}
