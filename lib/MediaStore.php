<?php

declare(strict_types=1);

/**
 * The studio media library: files in data/uploads, their metadata (title, alt text, caption,
 * dimensions), folders, tags, usage, and how references are rewritten on preview and publish.
 *
 * Folders and tags only organise the library. They never change a file's storage key, so moving
 * or tagging a file does not change any URL a page already uses.
 */
class MediaStore
{
    private const ALLOWED = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/svg+xml' => 'svg',
        'image/avif' => 'avif',
        'application/pdf' => 'pdf',
        'font/woff' => 'woff',
        'font/woff2' => 'woff2',
        'application/font-woff' => 'woff',
        'application/font-woff2' => 'woff2',
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'audio/mpeg' => 'mp3',
        'audio/ogg' => 'ogg',
        'audio/wav' => 'wav',
        'audio/x-wav' => 'wav',
    ];

    /** Used when finfo reports a generic type for a file whose extension is known. */
    private const BY_EXTENSION = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'svg' => 'image/svg+xml',
        'avif' => 'image/avif',
        'pdf' => 'application/pdf',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'mp3' => 'audio/mpeg',
        'ogg' => 'audio/ogg',
        'wav' => 'audio/wav',
    ];

    /** Library categories accepted by the type filter. */
    public const TYPES = ['image', 'video', 'audio', 'document', 'font'];

    public const SORTS = ['newest', 'oldest', 'name', 'size'];

    private const MAX_SIZE = 10 * 1024 * 1024;

    private const THUMB_SIZE = 400;

    private const MAX_TAGS = 30;

    private const MAX_TAG_LENGTH = 40;

    private const MAX_FOLDER_NAME = 80;

    /**
     * Store an uploaded file ($_FILES entry). $meta accepts folder_id, tags, title, alt, caption,
     * and dedupe. With dedupe (the default for studio uploads), a file whose bytes are already in
     * the library is not stored again: the existing item comes back with duplicate set to true.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public function upload(array $file, int $userId, array $meta = []): array
    {
        $tmp = self::checkUpload($file);
        $item = $this->storeFromPath($tmp, (string) ($file['name'] ?? 'upload'), $userId, true, true, $meta);
        if ($item === null) {
            Response::error('Failed to store upload', 500);
        }
        if (is_file($tmp) && realpath($tmp) !== realpath(self::draftAbs($item['storage_key']))) {
            @unlink($tmp);
        }
        return $item;
    }

    /**
     * Store a file that is already on disk (plugin imports, HTML import). The source is copied.
     *
     * @param array<string, mixed> $meta same keys as upload(); dedupe defaults to false here
     * @return array<string, mixed>|null
     */
    public function ingest(string $sourcePath, string $filename, int $userId, bool $strict = true, array $meta = []): ?array
    {
        if (!is_file($sourcePath)) {
            if ($strict) {
                Response::error('File not found');
            }
            return null;
        }
        if (filesize($sourcePath) > self::absoluteMaxBytes()) {
            if ($strict) {
                Response::error('File too large (max ' . self::formatLimit(self::absoluteMaxBytes()) . ')');
            }
            return null;
        }
        return $this->storeFromPath($sourcePath, $filename, $userId, false, $strict, $meta + ['dedupe' => false]);
    }

    /**
     * One piece of a file too big for a single request (see limits()). The studio sends upload_id (16 to 64 hex
     * characters it makes up), index (from 0), total (number of pieces), name, size (bytes of the whole file),
     * the piece itself as the file "chunk", and the same folder_id, tags, title and alt it would send with a
     * normal upload. Pieces may arrive in any order. When the last one has arrived the file is checked against
     * the limit of its type and stored, and the answer is {complete: true, item, duplicate}; until then it is
     * {complete: false, received, total}.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $file a $_FILES entry
     * @return array<string, mixed>
     */
    public function receiveChunk(array $post, array $file, int $userId): array
    {
        $uploadId = strtolower((string) ($post['upload_id'] ?? ''));
        $index = (int) ($post['index'] ?? -1);
        $total = (int) ($post['total'] ?? 0);
        $size = (int) ($post['size'] ?? 0);
        $name = (string) ($post['name'] ?? '');
        if (preg_match('/^[a-f0-9]{16,64}$/', $uploadId) !== 1 || $total < 1 || $total > 2000 || $index < 0 || $index >= $total || $name === '') {
            Response::error('Invalid upload piece');
        }
        if ($size < 1 || $size > self::absoluteMaxBytes()) {
            Response::error('File too large (max ' . self::formatLimit(self::absoluteMaxBytes()) . ')');
        }
        $tmp = self::checkUpload($file);
        $limits = self::limits();
        if (filesize($tmp) > max($limits['chunk_bytes'], $limits['max_bytes'])) {
            Response::error('Upload piece too large');
        }

        $root = Config::dataDir() . '/tmp/media-chunks';
        self::sweepChunks($root);
        $dir = $root . '/' . $uploadId;
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            Response::error('Failed to store upload', 500);
        }
        $ownerFile = $dir . '/owner';
        if (is_file($ownerFile)) {
            if ((int) file_get_contents($ownerFile) !== $userId) {
                Response::error('Invalid upload piece', 403);
            }
        } else {
            file_put_contents($ownerFile, (string) $userId);
        }
        $part = $dir . '/' . $index . '.part';
        if (!@move_uploaded_file($tmp, $part) && !copy($tmp, $part)) {
            Response::error('Failed to store upload', 500);
        }

        $lock = fopen($dir . '/lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            Response::error('Failed to store upload', 500);
        }
        try {
            $parts = glob($dir . '/*.part') ?: [];
            $bytes = 0;
            foreach ($parts as $p) {
                $bytes += (int) filesize($p);
            }
            if ($bytes > $size) {
                self::removeDir($dir);
                Response::error('The pieces are larger than the file said');
            }
            if (count($parts) < $total) {
                return ['complete' => false, 'received' => count($parts), 'total' => $total];
            }
            $whole = $dir . '/whole';
            $out = fopen($whole, 'wb');
            if ($out === false) {
                Response::error('Failed to store upload', 500);
            }
            for ($i = 0; $i < $total; $i++) {
                $in = @fopen($dir . '/' . $i . '.part', 'rb');
                if ($in === false) {
                    fclose($out);
                    self::removeDir($dir);
                    Response::error('A piece of the upload is missing');
                }
                stream_copy_to_stream($in, $out);
                fclose($in);
            }
            fclose($out);
            if ((int) filesize($whole) !== $size) {
                self::removeDir($dir);
                Response::error('The upload is incomplete. Try again.');
            }
            $meta = [
                'folder_id' => $post['folder_id'] ?? null,
                'tags' => (string) ($post['tags'] ?? ''),
                'title' => (string) ($post['title'] ?? ''),
                'alt' => (string) ($post['alt'] ?? ''),
                'dedupe' => ($post['allow_duplicate'] ?? '') !== '1',
            ];
            $item = $this->storeFromPath($whole, $name, $userId, false, true, $meta);
            self::removeDir($dir);
            if ($item === null) {
                Response::error('Failed to store upload', 500);
            }
            return ['complete' => true, 'item' => $item, 'duplicate' => !empty($item['duplicate'])];
        } finally {
            fclose($lock);
        }
    }

    /** Forget half-finished chunked uploads that were left more than a day ago. */
    private static function sweepChunks(string $root): void
    {
        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if ((int) @filemtime($dir) < time() - 86400) {
                self::removeDir($dir);
            }
        }
    }

    private static function removeDir(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }

    /**
     * Every item, newest first. With a filter, only the matching items (see query()).
     *
     * @param array<string, mixed> $filter
     * @return list<array<string, mixed>>
     */
    public function list(array $filter = []): array
    {
        return $this->query($filter)['items'];
    }

    /**
     * Search the library.
     *
     * Filter keys, all optional:
     * - folder_id: omitted or null for every folder, 0 for files in no folder, or a folder id
     * - recursive: with folder_id, also include its subfolders
     * - tag: one tag or a list; an item must have all of them
     * - type: image, video, audio, document, or font
     * - q: text matched against filename, title, alt text, caption, and tags
     * - ids: only these ids
     * - sort: newest (default), oldest, name, or size (largest first)
     * - limit (1 to 500) and offset
     *
     * @param array<string, mixed> $filter
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function query(array $filter = []): array
    {
        [$where, $params] = self::filterSql($filter);
        $pdo = Database::pdo();

        $count = $pdo->prepare('SELECT COUNT(*) FROM media m' . $where);
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $order = match ((string) ($filter['sort'] ?? 'newest')) {
            'oldest' => 'm.created_at ASC, m.id ASC',
            'name' => 'm.filename COLLATE NOCASE ASC, m.id ASC',
            'size' => 'm.size DESC, m.id DESC',
            default => 'm.created_at DESC, m.id DESC',
        };
        $sql = 'SELECT m.* FROM media m' . $where . ' ORDER BY ' . $order;
        $limit = isset($filter['limit']) ? max(1, min(500, (int) $filter['limit'])) : 0;
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . max(0, (int) ($filter['offset'] ?? 0));
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return ['items' => self::formatRows($stmt->fetchAll() ?: []), 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     */
    public function get(int $id): array
    {
        return self::formatRows([self::row($id)])[0];
    }

    /**
     * Change an item's metadata. Accepts filename (display name; the stored file keeps its key),
     * title, alt, caption, folder_id (null or 0 for no folder), tags (replaces every tag),
     * add_tags, and remove_tags. Keys that are left out keep their value.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function update(int $id, array $data): array
    {
        $row = self::row($id);
        $sets = [];
        $params = [];
        $changes = [];

        if (array_key_exists('filename', $data)) {
            $name = self::cleanFilename((string) $data['filename']);
            if ($name === '') {
                Response::error('Name is required');
            }
            if ($name !== (string) $row['filename']) {
                $sets[] = 'filename = ?';
                $params[] = $name;
                $changes[] = 'filename';
            }
        }
        foreach (['title' => 200, 'alt' => 500, 'caption' => 2000] as $field => $max) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $value = self::cleanText((string) ($data[$field] ?? ''), $max);
            if ($value !== (string) ($row[$field] ?? '')) {
                $sets[] = $field . ' = ?';
                $params[] = $value;
                $changes[] = $field;
            }
        }
        if (array_key_exists('folder_id', $data)) {
            $folderId = self::folderIdOrNull($data['folder_id']);
            if ($folderId !== (isset($row['folder_id']) ? (int) $row['folder_id'] : null)) {
                $sets[] = 'folder_id = ?';
                $params[] = $folderId;
                $changes[] = 'folder_id';
            }
        }

        if (array_key_exists('focal', $data)) {
            $focal = self::normalizeFocal($data['focal']);
            $fx = $focal['x'] ?? null;
            $fy = $focal['y'] ?? null;
            $oldX = isset($row['focal_x']) ? (float) $row['focal_x'] : null;
            $oldY = isset($row['focal_y']) ? (float) $row['focal_y'] : null;
            if ($fx !== $oldX || $fy !== $oldY) {
                array_push($sets, 'focal_x = ?', 'focal_y = ?');
                array_push($params, $fx, $fy);
                $changes[] = 'focal';
            }
        }
        if (array_key_exists('crops', $data)) {
            $crops = self::normalizeCrops($data['crops']);
            $json = $crops === [] ? null : json_encode($crops, JSON_UNESCAPED_SLASHES);
            if ($json !== (($row['crops'] ?? '') === '' ? null : $row['crops'])) {
                $sets[] = 'crops = ?';
                $params[] = $json;
                $changes[] = 'crops';
            }
        }

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            if ($sets !== []) {
                $sets[] = "updated_at = datetime('now')";
                $params[] = $id;
                $pdo->prepare('UPDATE media SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
            }
            if (self::applyTags([$id], $data)) {
                $changes[] = 'tags';
                $pdo->prepare("UPDATE media SET updated_at = datetime('now') WHERE id = ?")->execute([$id]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        $item = $this->get($id);
        if ($changes !== []) {
            $user = Auth::user();
            PluginHooks::action(PluginHooks::MEDIA_UPDATED, [
                'id' => $id,
                'changes' => $changes,
                'item' => $item,
                'user_id' => $user ? (int) $user['id'] : null,
            ]);
        }
        return $item;
    }

    /**
     * Move several items to a folder and/or change their tags in one step. Accepts folder_id,
     * tags, add_tags, and remove_tags, as update() does.
     *
     * @param list<int> $ids
     * @param array<string, mixed> $data
     * @return list<array<string, mixed>>
     */
    public function updateMany(array $ids, array $data): array
    {
        $ids = self::cleanIds($ids);
        $allowed = array_intersect_key($data, array_flip(['folder_id', 'tags', 'add_tags', 'remove_tags']));
        $items = [];
        foreach ($ids as $id) {
            $items[] = $this->update($id, $allowed);
        }
        return $items;
    }

    /**
     * Swap the bytes of a library file and keep its id and storage key, so every page that uses
     * it shows the new file after the next publish. The replacement must have the same file
     * extension. The live site keeps the old copy until then.
     *
     * @return array<string, mixed>
     */
    public function replace(int $id, array $file, int $userId): array
    {
        $tmp = self::checkUpload($file);
        try {
            return $this->replaceFromPath($id, $tmp, $userId);
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function replaceFromPath(int $id, string $sourcePath, int $userId): array
    {
        $row = self::row($id);
        if (!is_file($sourcePath)) {
            Response::error('File not found');
        }
        if (filesize($sourcePath) > self::absoluteMaxBytes()) {
            Response::error('File too large (max ' . self::formatLimit(self::absoluteMaxBytes()) . ')');
        }
        $key = self::storageKey((string) $row['path']);
        $currentExt = strtolower(pathinfo($key, PATHINFO_EXTENSION));
        $mime = self::detectMime($sourcePath, (string) $row['filename']);
        if ($mime === null) {
            Response::error('File type not allowed');
        }
        self::assertSize($sourcePath, $mime, true);
        if ($mime === 'image/svg+xml') {
            $svgTmp = self::safeSvgCopy($sourcePath);
            if ($svgTmp === null) {
                Response::error('That SVG could not be made safe (scripts, DOCTYPE or invalid XML)');
            }
            $sourcePath = $svgTmp;
        }
        if (self::ALLOWED[$mime] !== $currentExt) {
            Response::error('The new file must be the same type (.' . $currentExt . ') so pages that use it keep working');
        }

        $dest = self::draftAbs($key);
        $dir = dirname($dest);
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $staging = $dest . '.replace';
        if (!copy($sourcePath, $staging) || !rename($staging, $dest)) {
            @unlink($staging);
            Response::error('Failed to store upload', 500);
        }
        clearstatcache(true, $dest);
        if (isset($svgTmp)) {
            @unlink($svgTmp);
        }

        [$width, $height] = self::dimensions($dest, $mime);
        Database::pdo()->prepare(
            "UPDATE media SET mime = ?, size = ?, width = ?, height = ?, sha1 = ?, updated_at = datetime('now') WHERE id = ?"
        )->execute([$mime, (int) filesize($dest), $width, $height, sha1_file($dest) ?: null, $id]);
        self::writeThumbnail($dest, $id, $mime);
        MediaRenditions::purge($id);

        $item = $this->get($id);
        $user = Auth::user();
        PluginHooks::action(PluginHooks::MEDIA_REPLACED, [
            'id' => $id,
            'path' => (string) $item['path'],
            'item' => $item,
            'user_id' => $user ? (int) $user['id'] : ($userId > 0 ? $userId : null),
        ]);
        return $item;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function allRows(): array
    {
        return Database::pdo()->query('SELECT * FROM media ORDER BY id')->fetchAll() ?: [];
    }

    /**
     * Pages that use a media file. "draft" means the page's current content (template, chrome,
     * blocks, custom CSS) references it, so the next publish needs the file. "live" means the
     * page's published HTML on disk references the copy in the site asset folder.
     *
     * @return list<array{id: int, title: string, slug: string, draft: bool, live: bool}>
     */
    public static function usage(int $id): array
    {
        self::row($id);
        return self::usageMap([$id])[$id] ?? [];
    }

    /**
     * usage() for several files at once. Each page is compiled and read once, however many
     * files are checked. Unknown ids are left out.
     *
     * @param list<int> $ids
     * @return array<int, list<array{id: int, title: string, slug: string, draft: bool, live: bool}>>
     */
    public static function usageMap(array $ids): array
    {
        $ids = self::cleanIds($ids);
        if ($ids === []) {
            return [];
        }
        $stmt = Database::pdo()->prepare(
            'SELECT id, path FROM media WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
        );
        $stmt->execute($ids);
        $keys = [];
        $result = [];
        foreach ($stmt->fetchAll() as $row) {
            $result[(int) $row['id']] = [];
            $key = self::storageKey((string) $row['path']);
            if ($key !== '') {
                $keys[(int) $row['id']] = $key;
            }
        }
        $refs = Database::pdo()->prepare(
            'SELECT media_id, ref, plugin_id, label FROM media_refs WHERE media_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY ref'
        );
        $refs->execute($ids);
        $refRows = $refs->fetchAll() ?: [];
        if ($keys === []) {
            self::addReferences($result, $refRows);
            return $result;
        }

        $root = rtrim(Config::siteRoot(), '/\\');
        foreach (PageRepository::active() as $page) {
            $pageId = (int) $page['id'];
            try {
                $preview = (new Compiler())->compilePage($pageId, true);
            } catch (Throwable) {
                // A page that cannot compile right now cannot be checked. Its live file still is.
                $preview = '';
            }
            $html = '';
            $liveSlug = (string) ($page['published_slug'] ?? '');
            if ($liveSlug !== '' && $root !== '') {
                $file = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, Compiler::outputPath($liveSlug));
                $html = is_file($file) ? (string) file_get_contents($file) : '';
            }
            foreach ($keys as $id => $key) {
                $draft = str_contains($preview, $key)
                    || preg_match('#api/media/file/' . $id . '(?!\d)#', $preview) === 1;
                $live = $html !== '' && str_contains($html, $key);
                if ($draft || $live) {
                    $result[$id][] = [
                        'id' => $pageId,
                        'title' => (string) $page['title'],
                        'slug' => (string) $page['slug'],
                        'draft' => $draft,
                        'live' => $live,
                    ];
                }
            }
        }
        self::addReferences($result, $refRows);
        return $result;
    }

    /**
     * Rows for things a plugin keeps outside pages (see setReferences()). They carry id 0 and no slug, so they are
     * told apart from pages by "ref".
     *
     * @param array<int, list<array<string, mixed>>> $result
     * @param list<array<string, mixed>> $refRows
     */
    private static function addReferences(array &$result, array $refRows): void
    {
        foreach ($refRows as $r) {
            $mediaId = (int) $r['media_id'];
            if (!isset($result[$mediaId])) {
                continue;
            }
            $result[$mediaId][] = [
                'id' => 0,
                'title' => (string) ($r['label'] !== '' ? $r['label'] : $r['ref']),
                'slug' => '',
                'draft' => true,
                'live' => true,
                'ref' => (string) $r['ref'],
                'plugin_id' => (string) $r['plugin_id'],
            ];
        }
    }

    /**
     * Record which library files something a plugin owns uses, for example "podcast.episode:7" using a cover and an
     * audio file. The list replaces the one stored for $ref; an empty list clears it. usage() reports these rows and
     * a delete without force is refused while they exist. A ref belongs to one plugin: it has to start with the
     * plugin id followed by "." or ":".
     *
     * @param list<int> $ids
     */
    public static function setReferences(string $pluginId, string $ref, array $ids, string $label = ''): void
    {
        if (preg_match('/^[a-z0-9_.:-]{1,120}$/i', $ref) !== 1
            || !(str_starts_with($ref, $pluginId . '.') || str_starts_with($ref, $pluginId . ':'))) {
            throw new PluginException('ref must be letters, digits and . : _ - and start with "' . $pluginId . '." or "' . $pluginId . ':"');
        }
        $ids = self::cleanIds($ids);
        if (count($ids) > 200) {
            throw new PluginException('A ref can hold at most 200 media files');
        }
        $pdo = Database::pdo();
        if ($ids !== []) {
            $stmt = $pdo->prepare('SELECT id FROM media WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $stmt->execute($ids);
            $known = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            $missing = array_diff($ids, $known);
            if ($missing !== []) {
                throw new PluginException('Media not found: ' . implode(', ', $missing));
            }
        }
        $own = $pdo->prepare('SELECT 1 FROM media_refs WHERE ref = ? AND plugin_id != ? LIMIT 1');
        $own->execute([$ref, $pluginId]);
        if ($own->fetchColumn()) {
            throw new PluginException('ref belongs to another plugin');
        }
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM media_refs WHERE ref = ?')->execute([$ref]);
            $insert = $pdo->prepare('INSERT INTO media_refs (ref, media_id, plugin_id, label) VALUES (?, ?, ?, ?)');
            $label = self::cleanText($label, 120);
            foreach ($ids as $id) {
                $insert->execute([$ref, $id, $pluginId, $label]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * The library item behind a file path, or null. Takes what a page stores: "uploads/2026/cat.jpg", the same with
     * a leading slash or the site base, a storage key ("2026/cat.jpg"), a relative "../uploads/..." from a page, or a
     * generated variant ("cat-960w.jpg", "cat.webp") of an item. A query string or fragment is ignored.
     *
     * @return array<string, mixed>|null
     */
    public function byPath(string $path): ?array
    {
        $path = rawurldecode((string) preg_replace('/[?#].*$/s', '', trim($path)));
        $path = str_replace('\\', '/', $path);
        $base = Config::siteWebBase();
        if ($base !== '/' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
        }
        $upload = Config::uploadDir();
        if ($upload !== '' && ($pos = strpos($path, $upload . '/')) !== false && ($pos === 0 || $path[$pos - 1] === '/')) {
            $path = substr($path, $pos);
        }
        $key = self::storageKey($path);
        if ($key === '' || str_contains($key, '..')) {
            return null;
        }
        $candidates = [$key];
        // Variants written at publish: name-960w.jpg, name.webp, name-crop-sm.jpg.
        $ext = strtolower(pathinfo($key, PATHINFO_EXTENSION));
        $stem = $ext === '' ? $key : substr($key, 0, -strlen($ext) - 1);
        $plain = (string) preg_replace('/-(?:\d+w|crop-[a-z]+)$/', '', $stem);
        foreach (array_unique([$plain, $stem]) as $name) {
            foreach (array_unique(array_merge(['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg'], [$ext])) as $e) {
                $candidates[] = $name . '.' . $e;
            }
        }
        $candidates = array_values(array_unique($candidates));
        $stmt = Database::pdo()->prepare('SELECT * FROM media WHERE path = ? OR path = ? LIMIT 1');
        foreach ($candidates as $candidate) {
            $stmt->execute([$candidate, $upload . '/' . $candidate]);
            $row = $stmt->fetch();
            if ($row) {
                return self::formatRows([$row])[0];
            }
        }
        return null;
    }

    /**
     * Delete a media file, its published copy, and its thumbnail. Unless $force is set, a file
     * that pages still use is refused with 409 and the list of pages under "used_on", so the
     * studio can show them and ask before breaking images on the live site.
     */
    public function delete(int $id, bool $force = false): void
    {
        $row = self::row($id);
        if (!$force) {
            $usedOn = self::usage($id);
            if ($usedOn !== []) {
                $titles = implode(', ', array_column($usedOn, 'title'));
                Response::error('Used on: ' . $titles . '. Confirm to delete it anyway.', 409, ['used_on' => $usedOn]);
            }
        }
        $this->remove($row);
    }

    /**
     * Delete several files. Unless $force is set, nothing is deleted when any of them is in use:
     * the answer is 409 with "used_on" keyed by media id.
     *
     * @param list<int> $ids
     * @return list<int> the ids that were deleted
     */
    public function deleteMany(array $ids, bool $force = false): array
    {
        $ids = self::cleanIds($ids);
        if ($ids === []) {
            return [];
        }
        if (!$force) {
            $used = array_filter(self::usageMap($ids), static fn(array $pages): bool => $pages !== []);
            if ($used !== []) {
                $count = count($used);
                Response::error(
                    $count . ($count === 1 ? ' file is' : ' files are') . ' used on pages. Confirm to delete anyway.',
                    409,
                    ['used_on' => $used]
                );
            }
        }
        $deleted = [];
        $stmt = Database::pdo()->prepare('SELECT * FROM media WHERE id = ?');
        foreach ($ids as $id) {
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            if ($row) {
                $this->remove($row);
                $deleted[] = $id;
            }
        }
        return $deleted;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function remove(array $row): void
    {
        $id = (int) $row['id'];
        $key = self::storageKey((string) $row['path']);
        $draft = self::draftAbs($key);
        // The draft file and thumbnail go to the trash (they come back on restore); the rest is rebuilt on publish.
        Trash::captureMedia($row, $draft, self::thumbPath($id));
        if (is_file($draft)) {
            @unlink($draft);
        }
        $published = self::publishedAbs($key);
        if (is_file($published)) {
            @unlink($published);
        }
        foreach (ImageOptimizer::derivedFiles($key) as $derived) {
            @unlink($derived);
        }
        MediaRenditions::purge($id);
        $thumb = self::thumbPath($id);
        if (is_file($thumb)) {
            @unlink($thumb);
        }

        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM media_tags WHERE media_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM media WHERE id = ?')->execute([$id]);
        $user = Auth::user();
        PluginHooks::action(PluginHooks::MEDIA_DELETED, [
            'id' => $id,
            'path' => self::publicPath((string) $row['path']),
            'user_id' => $user ? (int) $user['id'] : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(int $id): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM media WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            Response::error('Not found', 404);
        }
        return $row;
    }

    /**
     * Where the original of a library item is on disk: the draft copy, or the published copy when the draft is gone.
     * Null when the id does not exist. The path may not exist when both copies are missing.
     */
    public static function originalFile(int $id): ?string
    {
        $stmt = Database::pdo()->prepare('SELECT path FROM media WHERE id = ?');
        $stmt->execute([$id]);
        $stored = $stmt->fetchColumn();
        if ($stored === false) {
            return null;
        }
        $key = self::storageKey((string) $stored);
        $draft = self::draftAbs($key);
        if (is_file($draft)) {
            return $draft;
        }
        $published = self::publishedAbs($key);
        return is_file($published) ? $published : $draft;
    }

    public function stream(int $id): void
    {
        $row = self::row($id);
        $path = self::draftAbs(self::storageKey((string) $row['path']));
        if (!is_file($path)) {
            $published = self::publishedAbs(self::storageKey((string) $row['path']));
            $path = is_file($published) ? $published : $path;
        }
        if ((string) $row['mime'] === 'image/svg+xml' && !headers_sent()) {
            // Opened on its own, an SVG is a document on the studio origin. Keep its scripts from running there.
            header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox");
        }
        Response::file($path, (string) $row['mime'], (string) $row['filename']);
    }

    public function streamThumb(int $id): void
    {
        $thumb = self::thumbPath($id);
        if (!is_file($thumb)) {
            Response::error('Not found', 404);
        }
        Response::file($thumb, 'image/jpeg');
    }

    // ---- Folders ---------------------------------------------------------------------------

    /**
     * Every folder, sorted by path, with its direct item count.
     *
     * @return list<array{id: int, name: string, parent_id: int|null, path: string, depth: int, count: int}>
     */
    public static function folders(): array
    {
        $rows = Database::pdo()->query(
            'SELECT f.id, f.name, f.parent_id, (SELECT COUNT(*) FROM media m WHERE m.folder_id = f.id) AS count
             FROM media_folders f'
        )->fetchAll() ?: [];
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }
        $out = [];
        foreach ($byId as $id => $row) {
            $names = [];
            $seen = [];
            $cursor = $id;
            while ($cursor !== null && isset($byId[$cursor]) && !isset($seen[$cursor])) {
                $seen[$cursor] = true;
                array_unshift($names, (string) $byId[$cursor]['name']);
                $cursor = $byId[$cursor]['parent_id'] !== null ? (int) $byId[$cursor]['parent_id'] : null;
            }
            $out[] = [
                'id' => $id,
                'name' => (string) $row['name'],
                'parent_id' => $row['parent_id'] !== null ? (int) $row['parent_id'] : null,
                'path' => implode(' / ', $names),
                'depth' => count($names) - 1,
                'count' => (int) $row['count'],
            ];
        }
        usort($out, static function (array $a, array $b): int {
            return strnatcasecmp(str_replace(' / ', "\0", $a['path']), str_replace(' / ', "\0", $b['path']));
        });
        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public static function folder(int $id): array
    {
        foreach (self::folders() as $folder) {
            if ($folder['id'] === $id) {
                return $folder;
            }
        }
        Response::error('Folder not found', 404);
    }

    /**
     * @return array<string, mixed>
     */
    public static function createFolder(string $name, ?int $parentId = null): array
    {
        $name = self::folderName($name);
        $parentId = self::folderIdOrNull($parentId);
        self::assertUniqueFolder($name, $parentId, 0);
        Database::pdo()->prepare('INSERT INTO media_folders (name, parent_id) VALUES (?, ?)')->execute([$name, $parentId]);
        return self::folder((int) Database::pdo()->lastInsertId());
    }

    /**
     * Rename a folder (name) and/or move it under another folder (parent_id, null for the top).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function updateFolder(int $id, array $data): array
    {
        $folder = self::folder($id);
        $name = array_key_exists('name', $data) ? self::folderName((string) $data['name']) : $folder['name'];
        $parentId = array_key_exists('parent_id', $data) ? self::folderIdOrNull($data['parent_id']) : $folder['parent_id'];
        if ($parentId !== null) {
            $byId = array_column(self::folders(), null, 'id');
            for ($cursor = $parentId; $cursor !== null; $cursor = $byId[$cursor]['parent_id'] ?? null) {
                if ($cursor === $id) {
                    Response::error('A folder cannot move into itself');
                }
            }
        }
        self::assertUniqueFolder($name, $parentId, $id);
        Database::pdo()->prepare('UPDATE media_folders SET name = ?, parent_id = ? WHERE id = ?')->execute([$name, $parentId, $id]);
        return self::folder($id);
    }

    /**
     * Delete a folder. Its files and subfolders move up to its parent; no file is deleted.
     */
    public static function deleteFolder(int $id): void
    {
        $folder = self::folder($id);
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE media SET folder_id = ? WHERE folder_id = ?')->execute([$folder['parent_id'], $id]);
            foreach ($pdo->query('SELECT id, name FROM media_folders WHERE parent_id = ' . $id)->fetchAll() as $child) {
                // A subfolder whose name is taken in the parent gets a suffix instead of failing the delete.
                $name = (string) $child['name'];
                for ($n = 2; self::folderNameTaken($name, $folder['parent_id'], (int) $child['id']); $n++) {
                    $name = $child['name'] . ' ' . $n;
                }
                $pdo->prepare('UPDATE media_folders SET name = ?, parent_id = ? WHERE id = ?')
                    ->execute([$name, $folder['parent_id'], (int) $child['id']]);
            }
            $pdo->prepare('DELETE FROM media_folders WHERE id = ?')->execute([$id]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    // ---- Tags --------------------------------------------------------------------------------

    /**
     * Every tag in use, with how many items carry it, most used first.
     *
     * @return list<array{tag: string, count: int}>
     */
    public static function tags(): array
    {
        $rows = Database::pdo()->query(
            'SELECT tag, COUNT(*) AS count FROM media_tags GROUP BY tag ORDER BY count DESC, tag COLLATE NOCASE ASC'
        )->fetchAll() ?: [];
        return array_map(static fn(array $r): array => ['tag' => (string) $r['tag'], 'count' => (int) $r['count']], $rows);
    }

    /**
     * Normalise tags: lower case, single spaces, no commas, at most 40 characters each and
     * 30 per item. Accepts a list or a comma-separated string.
     *
     * @return list<string>
     */
    /**
     * Focal point as percentages of the image (0 to 100 from the left and top), or [] for none.
     * Accepts {x, y} or null/''.
     *
     * @return array{x?: float, y?: float}
     */
    public static function normalizeFocal(mixed $value): array
    {
        if (!is_array($value) || !isset($value['x'], $value['y']) || !is_numeric($value['x']) || !is_numeric($value['y'])) {
            return [];
        }
        return [
            'x' => round(max(0.0, min(100.0, (float) $value['x'])), 2),
            'y' => round(max(0.0, min(100.0, (float) $value['y'])), 2),
        ];
    }

    /**
     * Art-direction crops keyed by breakpoint (see ImageOptimizer::CROP_BREAKPOINTS). Each box is
     * {x, y, w, h} in percent of the image. Unknown breakpoints and boxes under 5% are dropped.
     *
     * @return array<string, array{x: float, y: float, w: float, h: float}>
     */
    public static function normalizeCrops(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach (ImageOptimizer::CROP_BREAKPOINTS as $name => $max) {
            $box = $value[$name] ?? null;
            if (!is_array($box)) {
                continue;
            }
            foreach (['x', 'y', 'w', 'h'] as $k) {
                if (!isset($box[$k]) || !is_numeric($box[$k])) {
                    continue 2;
                }
            }
            $w = max(0.0, min(100.0, (float) $box['w']));
            $h = max(0.0, min(100.0, (float) $box['h']));
            $x = max(0.0, min(100.0 - $w, (float) $box['x']));
            $y = max(0.0, min(100.0 - $h, (float) $box['y']));
            if ($w < 5.0 || $h < 5.0) {
                continue;
            }
            $out[$name] = ['x' => round($x, 2), 'y' => round($y, 2), 'w' => round($w, 2), 'h' => round($h, 2)];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{x: float, y: float}|null
     */
    public static function focalOf(array $row): ?array
    {
        if (!isset($row['focal_x'], $row['focal_y'])) {
            return null;
        }
        return ['x' => (float) $row['focal_x'], 'y' => (float) $row['focal_y']];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, array{x: float, y: float, w: float, h: float}>
     */
    public static function cropsOf(array $row): array
    {
        $raw = (string) ($row['crops'] ?? '');
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return self::normalizeCrops($decoded);
    }

    public static function normalizeTags(mixed $tags): array
    {
        if (is_string($tags)) {
            $tags = explode(',', $tags);
        }
        if (!is_array($tags)) {
            return [];
        }
        $out = [];
        foreach ($tags as $tag) {
            if (!is_scalar($tag)) {
                continue;
            }
            $tag = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', str_replace(',', ' ', (string) $tag))));
            if ($tag === '') {
                continue;
            }
            $tag = mb_substr($tag, 0, self::MAX_TAG_LENGTH);
            $out[$tag] = true;
            if (count($out) >= self::MAX_TAGS) {
                break;
            }
        }
        return array_keys($out);
    }

    // ---- Limits and maintenance --------------------------------------------------------------

    /**
     * What the studio may upload. max_bytes is what one request can carry (the smaller of the library limit
     * and the PHP upload limits). type_max_bytes is the size each kind of file may reach in total: a file
     * above max_bytes but within its type limit is sent in pieces of chunk_bytes (see receiveChunk()).
     *
     * @return array{max_bytes: int, type_max_bytes: array<string, int>, chunk_bytes: int, mime_types: list<string>, extensions: list<string>, extension_types: array<string, string>, types: list<string>}
     */
    public static function limits(): array
    {
        $php = PHP_INT_MAX;
        foreach (['upload_max_filesize', 'post_max_size'] as $ini) {
            $bytes = self::iniBytes((string) ini_get($ini));
            if ($bytes > 0) {
                $php = min($php, $bytes);
            }
        }
        $max = min(self::MAX_SIZE, $php);
        $extensions = array_values(array_unique(array_merge(array_keys(self::BY_EXTENSION), array_values(self::ALLOWED))));
        sort($extensions);
        $extensionTypes = [];
        foreach ($extensions as $ext) {
            $extensionTypes[$ext] = self::typeOf(self::BY_EXTENSION[$ext] ?? array_search($ext, self::ALLOWED, true) ?: '');
        }
        $typeMax = [];
        foreach (self::TYPES as $type) {
            $typeMax[$type] = self::maxBytesForType($type);
        }
        // A piece must fit one request with room for the form fields, and stays small enough for slow links.
        $chunk = (int) max(64 * 1024, min(8 * 1024 * 1024, ($php === PHP_INT_MAX ? 8 * 1024 * 1024 : (int) ($php * 0.9))));
        return [
            'max_bytes' => $max,
            'type_max_bytes' => $typeMax,
            'chunk_bytes' => $chunk,
            'mime_types' => array_keys(self::ALLOWED),
            'extensions' => $extensions,
            'extension_types' => $extensionTypes,
            'types' => self::TYPES,
        ];
    }

    /** Total size a file of this library type may reach. Audio is configurable (podcast episodes); the rest stay at 10 MB. */
    public static function maxBytesForType(string $type): int
    {
        return $type === 'audio' ? max(self::MAX_SIZE, Config::mediaAudioMaxBytes()) : self::MAX_SIZE;
    }

    public static function absoluteMaxBytes(): int
    {
        return max(self::MAX_SIZE, Config::mediaAudioMaxBytes());
    }

    /** Whether the file is within the limit of its type. With $strict an oversize file ends the request. */
    private static function assertSize(string $path, string $mime, bool $strict): bool
    {
        $limit = self::maxBytesForType(self::typeOf($mime));
        if ((int) filesize($path) <= $limit) {
            return true;
        }
        if ($strict) {
            Response::error('File too large (max ' . self::formatLimit($limit) . ')');
        }
        return false;
    }

    /**
     * Fill width, height, and content hash for items stored before those columns existed.
     * Cheap when there is nothing to do.
     */
    public static function backfillMeta(): void
    {
        $rows = Database::pdo()->query('SELECT id, path, mime FROM media WHERE sha1 IS NULL')->fetchAll() ?: [];
        if ($rows === []) {
            return;
        }
        $stmt = Database::pdo()->prepare('UPDATE media SET sha1 = ?, width = ?, height = ? WHERE id = ?');
        foreach ($rows as $row) {
            $path = self::draftAbs(self::storageKey((string) $row['path']));
            if (!is_file($path)) {
                $stmt->execute(['', null, null, (int) $row['id']]);
                continue;
            }
            [$w, $h] = self::dimensions($path, (string) $row['mime']);
            $stmt->execute([sha1_file($path) ?: '', $w, $h, (int) $row['id']]);
        }
    }

    public static function typeOf(string $mime): string
    {
        $mime = strtolower($mime);
        return match (true) {
            str_starts_with($mime, 'image/') => 'image',
            str_starts_with($mime, 'video/') => 'video',
            str_starts_with($mime, 'audio/') => 'audio',
            $mime === 'application/pdf' => 'document',
            str_starts_with($mime, 'font/'), str_starts_with($mime, 'application/font-') => 'font',
            default => 'other',
        };
    }

    // ---- URLs and publishing -----------------------------------------------------------------

    public static function fileUrl(int $id): string
    {
        return Config::sneezeOrigin() . Config::sneezeBasePath() . '/api/media/file/' . $id;
    }

    public static function publicPath(string $storageKey): string
    {
        return Config::uploadDir() . '/' . ltrim(self::storageKey($storageKey), '/');
    }

    public static function storageKey(string $path): string
    {
        $path = str_replace('\\', '/', ltrim($path, '/'));
        $upload = Config::uploadDir();
        if ($upload !== '' && str_starts_with($path, $upload . '/')) {
            return substr($path, strlen($upload) + 1);
        }
        return $path;
    }

    public static function draftAbs(string $storageKey): string
    {
        $key = self::storageKey($storageKey);
        return Config::draftUploadDir() . '/' . str_replace('/', DIRECTORY_SEPARATOR, $key);
    }

    public static function publishedAbs(string $storageKey): string
    {
        $rel = str_replace('/', DIRECTORY_SEPARATOR, self::publicPath($storageKey));
        return rtrim(Config::siteRoot(), '/\\') . DIRECTORY_SEPARATOR . $rel;
    }

    /**
     * Preview uses authenticated studio URLs. Publish copies draft files into the
     * site asset folder and rewrites to paths relative to the HTML file.
     */
    public static function applyToDocument(string $html, bool $preview, string $slug): string
    {
        $rows = self::referencedRows($html);
        usort($rows, static fn(array $a, array $b): int => strlen((string) $b['path']) <=> strlen((string) $a['path']));

        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $key = self::storageKey((string) $row['path']);
            if ($key === '') {
                continue;
            }
            $optimized = null;
            if ($preview) {
                $target = self::fileUrl($id);
            } else {
                $inline = self::dataUriForRow($row);
                if ($inline !== null) {
                    $target = $inline;
                } else {
                    $optimized = ImageOptimizer::publish($row);
                    if ($optimized === null) {
                        self::copyToSite($row);
                    }
                    $target = Publisher::relativeUrlTo(Compiler::outputPath($slug), self::publicPath($key));
                }
            }
            $html = self::replaceRefs($html, $id, $key, $target);
            $focal = self::focalOf($row);
            if ($focal !== null) {
                $html = ImageOptimizer::applyFocal($html, $target, $focal);
            }
            if ($optimized !== null) {
                $html = ImageOptimizer::rewriteImgTags($html, $target, $optimized, Compiler::outputPath($slug));
            }
        }

        if (!$preview && Config::imageLazy()) {
            $html = ImageOptimizer::addLazyLoading($html);
        }

        return $html;
    }

    /**
     * Library rows that a document refers to, by studio URL (api/media/file/{id}) or by upload
     * path. Reads the document once and fetches only those rows, so a large library does not
     * cost a scan per file on every compile.
     *
     * @return list<array<string, mixed>>
     */
    private static function referencedRows(string $html): array
    {
        $ids = [];
        if (preg_match_all('#api/media/file/(\d+)(?!\d)#', $html, $m)) {
            $ids = array_map('intval', array_unique($m[1]));
        }
        $paths = [];
        $upload = Config::uploadDir();
        if ($upload !== '' && preg_match_all('~' . preg_quote($upload, '~') . '/([^\s"\'()<>?#,\\\\]+)~', $html, $m)) {
            foreach (array_unique($m[1]) as $key) {
                $paths[] = $key;
                $paths[] = $upload . '/' . $key;
            }
        }
        if ($ids === [] && $paths === []) {
            return [];
        }
        $where = [];
        $params = [];
        foreach (array_chunk($ids, 400) as $chunk) {
            $where[] = 'id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')';
            array_push($params, ...$chunk);
        }
        foreach (array_chunk($paths, 400) as $chunk) {
            $where[] = 'path IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')';
            array_push($params, ...$chunk);
        }
        $stmt = Database::pdo()->prepare('SELECT * FROM media WHERE ' . implode(' OR ', $where));
        $stmt->execute($params);
        return $stmt->fetchAll() ?: [];
    }

    /**
     * URL for a share image (og:image). Library media is never inlined: on publish the file is copied
     * into the site and the site path is returned, prefixed with $origin when one is known. Absolute
     * URLs and anything that is not in the library pass through unchanged.
     */
    public static function shareUrl(string $ref, bool $preview, string $origin = ''): string
    {
        $ref = trim($ref);
        if ($ref === '' || preg_match('#^(https?:)?//#i', $ref) || str_starts_with($ref, 'data:')) {
            return $ref;
        }
        $path = ltrim(str_replace('\\', '/', $ref), '/');
        $web = trim(Config::siteWebBase(), '/');
        if ($web !== '' && str_starts_with($path, $web . '/')) {
            $path = substr($path, strlen($web) + 1);
        }
        $fileId = preg_match('#api/media/file/(\d+)$#', $path, $m) ? (int) $m[1] : 0;
        $key = self::storageKey($path);
        $stmt = Database::pdo()->prepare('SELECT * FROM media WHERE id = ? OR path = ? OR path = ? LIMIT 1');
        $stmt->execute([$fileId, $key, Config::uploadDir() . '/' . $key]);
        $row = $stmt->fetch();
        if ($row && self::storageKey((string) $row['path']) !== '') {
            if ($preview) {
                return self::fileUrl((int) $row['id']);
            }
            self::copyToSite($row);
            return rtrim($origin, '/') . Compiler::absoluteUrl(self::publicPath((string) $row['path']));
        }
        $url = str_starts_with($ref, '/') ? $ref : Compiler::absoluteUrl($path);
        return rtrim($origin, '/') . $url;
    }

    /**
     * Width and height of a library image, for og:image:width and og:image:height. Null for an address outside
     * the library, a file that is not an image, or a row with no stored size.
     *
     * @return array{width: int, height: int}|null
     */
    public static function shareSize(string $ref): ?array
    {
        $ref = trim($ref);
        if ($ref === '' || preg_match('#^(https?:)?//#i', $ref) || str_starts_with($ref, 'data:')) {
            return null;
        }
        $path = ltrim(str_replace('\\', '/', $ref), '/');
        $web = trim(Config::siteWebBase(), '/');
        if ($web !== '' && str_starts_with($path, $web . '/')) {
            $path = substr($path, strlen($web) + 1);
        }
        $fileId = preg_match('#api/media/file/(\d+)$#', $path, $m) ? (int) $m[1] : 0;
        $key = self::storageKey($path);
        $stmt = Database::pdo()->prepare('SELECT width, height FROM media WHERE id = ? OR path = ? OR path = ? LIMIT 1');
        $stmt->execute([$fileId, $key, Config::uploadDir() . '/' . $key]);
        $row = $stmt->fetch();
        if (!$row || (int) $row['width'] < 1 || (int) $row['height'] < 1) {
            return null;
        }
        return ['width' => (int) $row['width'], 'height' => (int) $row['height']];
    }

    /**
     * Small images become a data URI. Non-images and anything over the
     * configured threshold stay as files in the published asset folder.
     * Returns null when the file should be copied instead of inlined.
     *
     * @param array<string, mixed> $row
     */
    public static function dataUriForRow(array $row): ?string
    {
        $mime = strtolower((string) ($row['mime'] ?? ''));
        if (!str_starts_with($mime, 'image/')) {
            return null;
        }
        $max = Config::inlineImageMaxBytes();
        if ($max < 1) {
            return null;
        }
        $src = self::draftAbs(self::storageKey((string) ($row['path'] ?? '')));
        if (!is_file($src)) {
            return null;
        }
        $size = filesize($src);
        if ($size === false || $size > $max) {
            return null;
        }
        $bytes = file_get_contents($src);
        if ($bytes === false || strlen($bytes) > $max) {
            return null;
        }
        return 'data:' . $mime . ';base64,' . base64_encode($bytes);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function copyToSite(array $row): void
    {
        $key = self::storageKey((string) $row['path']);
        $src = self::draftAbs($key);
        if (!is_file($src)) {
            return;
        }
        $dest = self::publishedAbs($key);
        $dir = dirname($dest);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        if (strtolower(pathinfo($key, PATHINFO_EXTENSION)) === 'svg') {
            // Older uploads were never cleaned: the published copy always is.
            $clean = SvgSanitizer::clean((string) @file_get_contents($src));
            if ($clean === null) {
                @unlink($dest);
                return;
            }
            if (!is_file($dest) || (string) @file_get_contents($dest) !== $clean) {
                file_put_contents($dest, $clean);
            }
            return;
        }
        if (!is_file($dest) || filemtime($src) > filemtime($dest) || filesize($src) !== filesize($dest)) {
            copy($src, $dest);
        }
    }

    /** A sanitized temporary copy of an SVG, or null when it cannot be made safe. */
    private static function safeSvgCopy(string $path): ?string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'sneeze-svg-');
        if ($tmp === false) {
            return null;
        }
        if (!@copy($path, $tmp) || !SvgSanitizer::cleanFile($tmp)) {
            @unlink($tmp);
            return null;
        }
        return $tmp;
    }

    // ---- Internals ---------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $meta
     * @return array<string, mixed>|null
     */
    private function storeFromPath(string $sourcePath, string $filename, int $userId, bool $isUpload, bool $strict = true, array $meta = []): ?array
    {
        $mime = self::detectMime($sourcePath, $filename);
        if ($mime === null) {
            if (!$strict) {
                return null;
            }
            Response::error('File type not allowed');
        }
        if (!self::assertSize($sourcePath, $mime, $strict)) {
            return null;
        }
        $svgTmp = null;
        if ($mime === 'image/svg+xml') {
            $svgTmp = self::safeSvgCopy($sourcePath);
            if ($svgTmp === null) {
                if (!$strict) {
                    return null;
                }
                Response::error('That SVG could not be made safe (scripts, DOCTYPE or invalid XML)');
            }
            $sourcePath = $svgTmp;
            $isUpload = false;
        }
        try {
            return $this->storeChecked($sourcePath, $filename, $userId, $isUpload, $strict, $meta, $mime);
        } finally {
            if ($svgTmp !== null) {
                @unlink($svgTmp);
            }
        }
    }

    /**
     * @param array<string, mixed> $meta
     * @return array<string, mixed>|null
     */
    private function storeChecked(string $sourcePath, string $filename, int $userId, bool $isUpload, bool $strict, array $meta, string $mime): ?array
    {
        $hash = sha1_file($sourcePath) ?: null;
        if ($hash !== null && ($meta['dedupe'] ?? true)) {
            $stmt = Database::pdo()->prepare('SELECT * FROM media WHERE sha1 = ? ORDER BY id LIMIT 1');
            $stmt->execute([$hash]);
            $existing = $stmt->fetch();
            if ($existing && is_file(self::draftAbs(self::storageKey((string) $existing['path'])))) {
                $item = self::formatRows([$existing])[0];
                $item['duplicate'] = true;
                return $item;
            }
        }

        // Validate before the file is written, so a bad folder leaves nothing behind.
        $folderId = self::folderIdOrNull($meta['folder_id'] ?? null);

        $ext = self::ALLOWED[$mime];
        $basename = bin2hex(random_bytes(8)) . '.' . $ext;
        $storageKey = date('Y') . '/' . $basename;

        $dest = self::draftAbs($storageKey);
        $dir = dirname($dest);
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }

        $ok = $isUpload ? @move_uploaded_file($sourcePath, $dest) : copy($sourcePath, $dest);
        if (!$ok && $isUpload) {
            $ok = copy($sourcePath, $dest);
        }
        if (!$ok || !is_file($dest)) {
            Response::error('Failed to store upload', 500);
        }

        $display = self::cleanFilename($filename);
        [$width, $height] = self::dimensions($dest, $mime);
        $pdo = Database::pdo();
        $pdo->prepare(
            'INSERT INTO media (filename, path, mime, size, uploaded_by, title, alt, caption, folder_id, width, height, sha1)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $display !== '' ? $display : $basename,
            $storageKey,
            $mime,
            (int) filesize($dest),
            $userId > 0 ? $userId : null,
            self::cleanText((string) ($meta['title'] ?? ''), 200),
            self::cleanText((string) ($meta['alt'] ?? ''), 500),
            self::cleanText((string) ($meta['caption'] ?? ''), 2000),
            $folderId,
            $width,
            $height,
            $hash,
        ]);
        $id = (int) $pdo->lastInsertId();
        if (isset($meta['tags'])) {
            self::applyTags([$id], ['tags' => $meta['tags']]);
        }
        self::writeThumbnail($dest, $id, $mime);

        $item = $this->get($id);
        $item['duplicate'] = false;
        $user = Auth::user();
        PluginHooks::action(PluginHooks::MEDIA_SAVED, [
            'id' => $id,
            'path' => (string) $item['path'],
            'filename' => (string) $item['filename'],
            'mime' => $mime,
            'folder_id' => $item['folder_id'],
            'tags' => $item['tags'],
            'user_id' => $user ? (int) $user['id'] : ($userId > 0 ? $userId : null),
        ]);
        return $item;
    }

    /**
     * Validate a $_FILES entry and return its temporary path.
     */
    private static function checkUpload(array $file): string
    {
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            Response::error('File too large (max ' . self::formatLimit(self::limits()['max_bytes']) . ')');
        }
        if ($error !== UPLOAD_ERR_OK) {
            Response::error('Upload failed');
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_file($tmp)) {
            Response::error('Upload failed');
        }
        if (($file['size'] ?? 0) > self::absoluteMaxBytes()) {
            Response::error('File too large (max ' . self::formatLimit(self::absoluteMaxBytes()) . ')');
        }
        return $tmp;
    }

    private static function detectMime(string $path, string $filename): ?string
    {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($path) ?: 'application/octet-stream';
        if ($mime === 'image/svg') {
            $mime = 'image/svg+xml';
        }
        if (!isset(self::ALLOWED[$mime])) {
            $byExt = self::BY_EXTENSION[strtolower(pathinfo($filename, PATHINFO_EXTENSION))] ?? null;
            $generic = in_array($mime, ['application/octet-stream', 'text/plain', 'text/xml', 'application/xml'], true);
            if ($byExt !== null && $generic) {
                $mime = $byExt;
            }
        }
        return isset(self::ALLOWED[$mime]) ? $mime : null;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function formatRows(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $tags = [];
        $ids = array_map(static fn(array $r): int => (int) $r['id'], $rows);
        foreach (array_chunk($ids, 500) as $chunk) {
            $stmt = Database::pdo()->prepare(
                'SELECT media_id, tag FROM media_tags WHERE media_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')
                 ORDER BY tag COLLATE NOCASE'
            );
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll() as $t) {
                $tags[(int) $t['media_id']][] = (string) $t['tag'];
            }
        }
        $out = [];
        foreach ($rows as $row) {
            $out[] = self::formatMedia($row, $tags[(int) $row['id']] ?? []);
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $tags
     * @return array<string, mixed>
     */
    private static function formatMedia(array $row, array $tags): array
    {
        $key = self::storageKey((string) $row['path']);
        $id = (int) $row['id'];
        $mime = (string) $row['mime'];
        $thumb = self::thumbPath($id);
        $thumbTime = is_file($thumb) ? (int) filemtime($thumb) : 0;
        return [
            'id' => $id,
            'filename' => (string) $row['filename'],
            'path' => self::publicPath($key),
            'storage_key' => $key,
            'mime' => $mime,
            'type' => self::typeOf($mime),
            'ext' => strtolower(pathinfo($key, PATHINFO_EXTENSION)),
            'size' => (int) $row['size'],
            'width' => isset($row['width']) ? (int) $row['width'] : null,
            'height' => isset($row['height']) ? (int) $row['height'] : null,
            'title' => (string) ($row['title'] ?? ''),
            'alt' => (string) ($row['alt'] ?? ''),
            'caption' => (string) ($row['caption'] ?? ''),
            'folder_id' => isset($row['folder_id']) ? (int) $row['folder_id'] : null,
            'tags' => $tags,
            'url' => self::fileUrl($id),
            'published' => is_file(self::publishedAbs($key)),
            'focal' => self::focalOf($row),
            'crops' => self::cropsOf($row),
            'uploaded_by' => isset($row['uploaded_by']) ? (int) $row['uploaded_by'] : null,
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
            'thumb' => $thumbTime > 0 ? 'api/media/thumb/' . $id . '?v=' . $thumbTime : null,
        ];
    }

    /**
     * @param array<string, mixed> $filter
     * @return array{0: string, 1: list<mixed>}
     */
    private static function filterSql(array $filter): array
    {
        $where = [];
        $params = [];

        if (array_key_exists('folder_id', $filter) && $filter['folder_id'] !== null && $filter['folder_id'] !== '') {
            $folderId = (int) $filter['folder_id'];
            if ($folderId <= 0) {
                $where[] = 'm.folder_id IS NULL';
            } elseif (!empty($filter['recursive'])) {
                $ids = [$folderId];
                $folders = self::folders();
                for ($i = 0; $i < count($ids); $i++) {
                    foreach ($folders as $f) {
                        if ($f['parent_id'] === $ids[$i] && !in_array($f['id'], $ids, true)) {
                            $ids[] = $f['id'];
                        }
                    }
                }
                $where[] = 'm.folder_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
                array_push($params, ...$ids);
            } else {
                $where[] = 'm.folder_id = ?';
                $params[] = $folderId;
            }
        }

        $tags = self::normalizeTags($filter['tag'] ?? []);
        foreach ($tags as $tag) {
            $where[] = 'EXISTS (SELECT 1 FROM media_tags t WHERE t.media_id = m.id AND t.tag = ?)';
            $params[] = $tag;
        }

        $type = (string) ($filter['type'] ?? '');
        if ($type !== '' && $type !== 'all') {
            $where[] = match ($type) {
                'image' => "m.mime LIKE 'image/%'",
                'video' => "m.mime LIKE 'video/%'",
                'audio' => "m.mime LIKE 'audio/%'",
                'document' => "m.mime = 'application/pdf'",
                'font' => "(m.mime LIKE 'font/%' OR m.mime LIKE 'application/font-%')",
                default => '0',
            };
        }

        $q = trim((string) ($filter['q'] ?? ''));
        if ($q !== '') {
            foreach (preg_split('/\s+/u', mb_substr($q, 0, 200)) ?: [] as $word) {
                $like = '%' . strtr($word, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
                $where[] = "(m.filename LIKE ? ESCAPE '\\' OR m.title LIKE ? ESCAPE '\\' OR m.alt LIKE ? ESCAPE '\\'"
                    . " OR m.caption LIKE ? ESCAPE '\\'"
                    . " OR EXISTS (SELECT 1 FROM media_tags t WHERE t.media_id = m.id AND t.tag LIKE ? ESCAPE '\\'))";
                array_push($params, $like, $like, $like, $like, $like);
            }
        }

        if (isset($filter['ids']) && is_array($filter['ids'])) {
            $ids = self::cleanIds($filter['ids']);
            $where[] = $ids === [] ? '0' : 'm.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            array_push($params, ...$ids);
        }

        return [$where === [] ? '' : ' WHERE ' . implode(' AND ', $where), $params];
    }

    /**
     * Replace (tags), add (add_tags), and/or remove (remove_tags) tags on items.
     *
     * @param list<int> $ids
     * @param array<string, mixed> $data
     * @return bool whether any tag changed
     */
    private static function applyTags(array $ids, array $data): bool
    {
        if (!array_key_exists('tags', $data) && !isset($data['add_tags']) && !isset($data['remove_tags'])) {
            return false;
        }
        $pdo = Database::pdo();
        $select = $pdo->prepare('SELECT tag FROM media_tags WHERE media_id = ?');
        $delete = $pdo->prepare('DELETE FROM media_tags WHERE media_id = ?');
        $insert = $pdo->prepare('INSERT OR IGNORE INTO media_tags (media_id, tag) VALUES (?, ?)');
        $changed = false;
        foreach ($ids as $id) {
            $select->execute([$id]);
            $current = array_map('strval', $select->fetchAll(PDO::FETCH_COLUMN) ?: []);
            $next = array_key_exists('tags', $data) ? self::normalizeTags($data['tags']) : $current;
            $next = array_values(array_unique(array_merge($next, self::normalizeTags($data['add_tags'] ?? []))));
            $next = array_values(array_diff($next, self::normalizeTags($data['remove_tags'] ?? [])));
            $next = array_slice($next, 0, self::MAX_TAGS);
            $a = $current;
            $b = $next;
            sort($a);
            sort($b);
            if ($a === $b) {
                continue;
            }
            $changed = true;
            $delete->execute([$id]);
            foreach ($next as $tag) {
                $insert->execute([$id, $tag]);
            }
        }
        return $changed;
    }

    private static function folderIdOrNull(mixed $value): ?int
    {
        if ($value === null || $value === '' || $value === false) {
            return null;
        }
        $id = (int) $value;
        if ($id <= 0) {
            return null;
        }
        $stmt = Database::pdo()->prepare('SELECT 1 FROM media_folders WHERE id = ?');
        $stmt->execute([$id]);
        if (!$stmt->fetch()) {
            Response::error('Folder not found', 404);
        }
        return $id;
    }

    private static function folderName(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($name === '') {
            Response::error('Folder name is required');
        }
        if (str_contains($name, '/') || str_contains($name, '\\')) {
            Response::error('Folder names cannot contain slashes');
        }
        if (mb_strlen($name) > self::MAX_FOLDER_NAME) {
            Response::error('Folder name is too long (max ' . self::MAX_FOLDER_NAME . ' characters)');
        }
        return $name;
    }

    private static function folderNameTaken(string $name, ?int $parentId, int $exceptId): bool
    {
        $stmt = Database::pdo()->prepare(
            'SELECT 1 FROM media_folders WHERE name = ? COLLATE NOCASE AND parent_id IS ? AND id != ?'
        );
        $stmt->execute([$name, $parentId, $exceptId]);
        return (bool) $stmt->fetch();
    }

    private static function assertUniqueFolder(string $name, ?int $parentId, int $exceptId): void
    {
        if (self::folderNameTaken($name, $parentId, $exceptId)) {
            Response::error('A folder named "' . $name . '" already exists there', 409);
        }
    }

    /**
     * @param array<mixed> $ids
     * @return list<int>
     */
    private static function cleanIds(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $out[(int) $id] = true;
            }
        }
        return array_keys($out);
    }

    private static function cleanFilename(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $name));
        return mb_substr($name, 0, 200);
    }

    private static function cleanText(string $value, int $max): string
    {
        $value = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $value));
        return mb_substr($value, 0, $max);
    }

    /**
     * @return array{0: int|null, 1: int|null}
     */
    private static function dimensions(string $path, string $mime): array
    {
        if (!str_starts_with($mime, 'image/')) {
            return [null, null];
        }
        if ($mime === 'image/svg+xml') {
            return self::svgDimensions($path);
        }
        $info = @getimagesize($path);
        if ($info === false || (int) $info[0] < 1) {
            return [null, null];
        }
        [$w, $h] = [(int) $info[0], (int) $info[1]];
        // EXIF orientations 5 to 8 rotate the picture a quarter turn.
        if ($mime === 'image/jpeg' && ImageOptimizer::jpegOrientation($path) >= 5) {
            [$w, $h] = [$h, $w];
        }
        return [$w, $h];
    }

    /**
     * @return array{0: int|null, 1: int|null}
     */
    private static function svgDimensions(string $path): array
    {
        $head = (string) @file_get_contents($path, false, null, 0, 4096);
        if (!preg_match('/<svg\b[^>]*>/is', $head, $m)) {
            return [null, null];
        }
        $tag = $m[0];
        $attr = static function (string $name) use ($tag): ?float {
            return preg_match('/\s' . $name . '\s*=\s*["\']\s*([\d.]+)\s*(px)?\s*["\']/i', $tag, $a) ? (float) $a[1] : null;
        };
        $w = $attr('width');
        $h = $attr('height');
        if (($w === null || $h === null) && preg_match('/\sviewBox\s*=\s*["\']\s*[-\d.]+[\s,]+[-\d.]+[\s,]+([\d.]+)[\s,]+([\d.]+)/i', $tag, $vb)) {
            $w ??= (float) $vb[1];
            $h ??= (float) $vb[2];
        }
        return $w && $h ? [(int) round($w), (int) round($h)] : [null, null];
    }

    private static function thumbPath(int $id): string
    {
        return Config::dataDir() . '/thumbs/' . $id . '.jpg';
    }

    /**
     * JPEG thumbnail for the library grid. Transparent areas become white instead of black,
     * and JPEG EXIF orientation is applied so portrait photos stand upright.
     */
    private static function writeThumbnail(string $path, int $id, string $mime): void
    {
        $thumbPath = self::thumbPath($id);
        if (is_file($thumbPath)) {
            @unlink($thumbPath);
        }
        if (!str_starts_with($mime, 'image/') || $mime === 'image/svg+xml' || !function_exists('imagecreatefromstring')) {
            return;
        }
        $info = @getimagesize($path);
        if ($info !== false && (int) $info[0] * (int) $info[1] > 40_000_000) {
            return;
        }
        $data = file_get_contents($path);
        if ($data === false) {
            return;
        }
        $src = @imagecreatefromstring($data);
        if (!$src) {
            return;
        }
        if ($mime === 'image/jpeg') {
            $src = ImageOptimizer::applyOrientation($src, ImageOptimizer::jpegOrientation($path));
        }

        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(self::THUMB_SIZE / max($w, 1), self::THUMB_SIZE / max($h, 1), 1);
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        imagefill($dst, 0, 0, (int) imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

        $thumbDir = dirname($thumbPath);
        if (!is_dir($thumbDir)) {
            mkdir($thumbDir, 0750, true);
        }
        imagejpeg($dst, $thumbPath, 82);
        imagedestroy($src);
        imagedestroy($dst);
    }

    private static function replaceRefs(string $html, int $id, string $key, string $target): string
    {
        $upload = Config::uploadDir();
        $needles = [
            Config::sneezeOrigin() . Config::sneezeBasePath() . '/api/media/file/' . $id,
            Config::sneezeBasePath() . '/api/media/file/' . $id,
            '/api/media/file/' . $id,
            'api/media/file/' . $id,
            $upload . '/' . $key,
            '/' . $upload . '/' . $key,
        ];
        $web = rtrim(Config::siteWebBase(), '/');
        if ($web !== '' && $web !== '/') {
            $needles[] = $web . '/' . $upload . '/' . $key;
        }
        usort($needles, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        $parts = [];
        foreach (array_unique($needles) as $needle) {
            if ($needle === '') {
                continue;
            }
            // Stop at the end of the number so file/1 does not also rewrite file/12.
            $parts[] = preg_quote($needle, '#') . (str_ends_with($needle, 'api/media/file/' . $id) ? '(?!\d)' : '');
        }
        if ($parts === []) {
            return $html;
        }
        // One pass over the document, longest needle first. Replacing needle by needle would let a
        // shorter needle match inside the target just written (the studio address in a preview URL
        // would be repeated, which broke preview images).
        return (string) preg_replace_callback(
            '#' . implode('|', $parts) . '#',
            static fn(array $m): string => $target,
            $html
        );
    }

    private static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return 0;
        }
        $unit = strtolower(substr($value, -1));
        $n = (float) $value;
        return (int) match ($unit) {
            'g' => $n * 1024 * 1024 * 1024,
            'm' => $n * 1024 * 1024,
            'k' => $n * 1024,
            default => $n,
        };
    }

    private static function formatLimit(int $bytes): string
    {
        return $bytes >= 1024 * 1024 ? round($bytes / 1024 / 1024, 1) . ' MB' : (int) ceil($bytes / 1024) . ' KB';
    }
}
