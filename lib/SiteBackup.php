<?php

declare(strict_types=1);

/**
 * Whole-site backup and restore: one zip with a consistent snapshot of
 * data/sneeze.db, the studio uploads (data/uploads) and media thumbnails.
 *
 * Restore validates the zip, takes a safety backup of the current site,
 * swaps the database and uploads in, and runs migrations on the result.
 * Published HTML is not part of a backup: it is rebuilt by Publish all.
 */
class SiteBackup
{
    public const FORMAT = 'sneeze-site-backup';
    public const FORMAT_VERSION = 1;

    /** Pre-restore safety backups kept in data/site-backups. */
    private const SAFETY_KEEP = 5;
    private const MAX_ENTRIES = 50000;
    private const MAX_UNPACKED_BYTES = 4 * 1024 * 1024 * 1024;
    private const REQUIRED_TABLES = ['users', 'pages', 'page_blocks', 'templates', 'block_types', 'media'];

    /**
     * Build a backup zip in data/ and return its path. The caller owns the file.
     */
    public static function create(): string
    {
        self::requireZip();
        $dataDir = Config::dataDir();
        $zipPath = $dataDir . '/site-backup-' . bin2hex(random_bytes(6)) . '.zip';
        $dbCopy = $dataDir . '/site-backup-' . bin2hex(random_bytes(6)) . '.db';

        try {
            self::snapshotDatabase($dbCopy);
            $zip = new ZipArchive();
            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not create backup zip');
            }
            $counts = ['uploads' => 0, 'thumbs' => 0];
            foreach (['uploads', 'thumbs'] as $dir) {
                foreach (self::filesUnder($dataDir . '/' . $dir) as $relative => $absolute) {
                    $zip->addFile($absolute, $dir . '/' . $relative);
                    $counts[$dir]++;
                }
            }
            $zip->addFile($dbCopy, 'sneeze.db');
            // API 7: files plugins add through the export.entries filter, kept under plugin-data/<plugin id>/.
            $pluginFiles = 0;
            foreach (self::pluginEntries() as $entry) {
                $zip->addFromString('plugin-data/' . $entry['plugin'] . '/' . $entry['name'], $entry['content']);
                $pluginFiles++;
            }
            $zip->addFromString('manifest.json', Json::encode([
                'format' => self::FORMAT,
                'format_version' => self::FORMAT_VERSION,
                'sneeze_version' => Version::current(),
                'schema_version' => self::schemaVersion(Database::pdo()),
                'created_at' => gmdate('c'),
                'site_title' => (string) Config::get(ConfigKeys::SITE_TITLE, ''),
                'uploads' => $counts['uploads'],
                'thumbs' => $counts['thumbs'],
                'plugins' => self::pluginIds(Database::pdo()),
                'plugin_files' => $pluginFiles,
            ]));
            if (!$zip->close()) {
                throw new RuntimeException('Could not write backup zip');
            }
        } catch (Throwable $e) {
            @unlink($zipPath);
            throw $e instanceof RuntimeException ? $e : new RuntimeException('Backup failed: ' . $e->getMessage(), 0, $e);
        } finally {
            @unlink($dbCopy);
        }

        return $zipPath;
    }

    public static function downloadName(): string
    {
        $title = strtolower((string) Config::get(ConfigKeys::SITE_TITLE, 'sneeze'));
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', $title), '-');
        return ($slug !== '' ? $slug : 'sneeze') . '-backup-' . gmdate('Ymd-His') . '.zip';
    }

    /**
     * Send a backup zip as a download and delete it afterwards.
     */
    public static function send(string $zipPath, string $filename, bool $deleteAfter): void
    {
        if ($deleteAfter) {
            ignore_user_abort(true);
            register_shutdown_function(static fn () => @unlink($zipPath));
        }
        http_response_code(200);
        header('Content-Type: application/zip');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        header('Content-Length: ' . (string) filesize($zipPath));
        header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $filename) . '"');
        readfile($zipPath);
        exit;
    }

    /**
     * Restore the site from a backup zip.
     *
     * @return array{safety_backup: string, schema_version: int, pages: int, media: int, uploads: int, missing_plugins: list<string>}
     */
    public static function restore(string $zipPath): array
    {
        self::requireZip();
        $dataDir = Config::dataDir();
        $lock = fopen($dataDir . '/site-restore.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Another restore is already running');
        }

        $work = $dataDir . '/site-restore-' . bin2hex(random_bytes(6));
        try {
            if (!mkdir($work, 0750, true) && !is_dir($work)) {
                throw new RuntimeException('Could not create restore folder');
            }
            $manifest = self::extract($zipPath, $work);
            $info = self::validateDatabase($work . '/sneeze.db', self::schemaVersion(Database::pdo()));

            $safetyPath = self::create();
            $safetyName = 'pre-restore-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(2)) . '.zip';
            $safetyDir = self::safetyDir();
            if (!rename($safetyPath, $safetyDir . '/' . $safetyName)) {
                @unlink($safetyPath);
                throw new RuntimeException('Could not store the safety backup');
            }
            self::pruneSafety();

            self::swapIn($work);
            self::recordAudit($manifest, $safetyName);
            self::handBackPluginEntries($work);

            // Plugin code is not in a backup. Name the ones this install lacks.
            $missing = [];
            foreach (is_array($manifest['plugins'] ?? null) ? $manifest['plugins'] : [] as $id) {
                if (!is_string($id) || preg_match('/^[a-z][a-z0-9-]{0,40}$/', $id) !== 1) {
                    continue;
                }
                if (!is_dir(Config::installDir() . '/plugins/' . $id) && !is_dir($dataDir . '/plugins/' . $id)) {
                    $missing[] = $id;
                }
            }

            return [
                'safety_backup' => $safetyName,
                'schema_version' => self::schemaVersion(Database::pdo()),
                'pages' => $info['pages'],
                'media' => $info['media'],
                'uploads' => self::countFiles($dataDir . '/uploads'),
                'missing_plugins' => $missing,
            ];
        } finally {
            self::rmTree($work);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @return list<array{name: string, size: int, created_at: string}>
     */
    public static function safetyBackups(): array
    {
        $dir = Config::dataDir() . '/site-backups';
        if (!is_dir($dir)) {
            return [];
        }
        $items = [];
        foreach (scandir($dir) ?: [] as $name) {
            if (!self::validSafetyName($name)) {
                continue;
            }
            $path = $dir . '/' . $name;
            $items[] = [
                'name' => $name,
                'size' => (int) filesize($path),
                'created_at' => gmdate('c', (int) filemtime($path)),
            ];
        }
        usort($items, static fn ($a, $b) => strcmp($b['name'], $a['name']));
        return $items;
    }

    public static function safetyPath(string $name): ?string
    {
        if (!self::validSafetyName($name)) {
            return null;
        }
        $path = Config::dataDir() . '/site-backups/' . $name;
        return is_file($path) ? $path : null;
    }

    public static function maxUploadBytes(): int
    {
        $limits = array_filter([
            self::iniBytes((string) ini_get('upload_max_filesize')),
            self::iniBytes((string) ini_get('post_max_size')),
        ], static fn ($n) => $n > 0);
        return $limits ? min($limits) : 0;
    }

    private static function validSafetyName(string $name): bool
    {
        return preg_match('/^pre-restore-\d{8}-\d{6}-[0-9a-f]{4}\.zip$/', $name) === 1;
    }

    private static function safetyDir(): string
    {
        $dir = Config::dataDir() . '/site-backups';
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create the safety backup folder');
        }
        return $dir;
    }

    private static function pruneSafety(): void
    {
        $items = self::safetyBackups();
        foreach (array_slice($items, self::SAFETY_KEEP) as $old) {
            @unlink(Config::dataDir() . '/site-backups/' . $old['name']);
        }
    }

    private static function snapshotDatabase(string $dest): void
    {
        $pdo = Database::pdo();
        try {
            $pdo->prepare('VACUUM INTO ?')->execute([$dest]);
            return;
        } catch (PDOException) {
            @unlink($dest);
        }
        // SQLite before 3.27 has no VACUUM INTO: hold a write lock and copy the file.
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if (!copy(Config::dataDir() . '/sneeze.db', $dest)) {
                throw new RuntimeException('Could not snapshot the database');
            }
        } finally {
            $pdo->exec('ROLLBACK');
        }
    }

    /**
     * Validate every entry name and size, then stream entries into $work.
     *
     * @return array<string, mixed> the manifest
     */
    private static function extract(string $zipPath, string $work): array
    {
        $zip = new ZipArchive();
        if (!is_file($zipPath) || $zip->open($zipPath) !== true) {
            throw new RuntimeException('That file is not a zip archive');
        }
        try {
            $count = $zip->numFiles;
            if ($count > self::MAX_ENTRIES) {
                throw new RuntimeException('Backup has too many files');
            }
            $manifestRaw = $zip->getFromName('manifest.json');
            $manifest = is_string($manifestRaw) ? json_decode($manifestRaw, true) : null;
            if (!is_array($manifest) || ($manifest['format'] ?? '') !== self::FORMAT) {
                throw new RuntimeException('This zip is not a Sneeze site backup (manifest.json missing or wrong)');
            }
            if ((int) ($manifest['format_version'] ?? 0) > self::FORMAT_VERSION) {
                throw new RuntimeException('This backup was made by a newer Sneeze. Update Sneeze first.');
            }
            if ($zip->locateName('sneeze.db') === false) {
                throw new RuntimeException('Backup is missing sneeze.db');
            }

            $total = 0;
            $entries = [];
            for ($i = 0; $i < $count; $i++) {
                $stat = $zip->statIndex($i);
                $name = (string) ($stat['name'] ?? '');
                if (str_ends_with($name, '/')) {
                    self::safeEntryName(rtrim($name, '/') . '/x');
                    continue;
                }
                if ($name === 'manifest.json') {
                    continue;
                }
                self::safeEntryName($name);
                $total += (int) ($stat['size'] ?? 0);
                if ($total > self::MAX_UNPACKED_BYTES) {
                    throw new RuntimeException('Backup is too large to restore');
                }
                $entries[$i] = $name;
            }

            $written = 0;
            foreach ($entries as $name) {
                $dest = $work . '/' . $name;
                $parent = dirname($dest);
                if (!is_dir($parent) && !mkdir($parent, 0750, true) && !is_dir($parent)) {
                    throw new RuntimeException('Could not unpack ' . $name);
                }
                $in = $zip->getStream($name);
                $out = fopen($dest, 'wb');
                if ($in === false || $out === false) {
                    throw new RuntimeException('Could not unpack ' . $name);
                }
                try {
                    while (!feof($in)) {
                        $chunk = fread($in, 1048576);
                        if ($chunk === false) {
                            throw new RuntimeException('Could not read ' . $name);
                        }
                        $written += strlen($chunk);
                        if ($written > self::MAX_UNPACKED_BYTES) {
                            throw new RuntimeException('Backup is too large to restore');
                        }
                        fwrite($out, $chunk);
                    }
                } finally {
                    fclose($in);
                    fclose($out);
                }
            }
            return $manifest;
        } finally {
            $zip->close();
        }
    }

    /**
     * Files plugins want in a backup (export.entries): {plugin: string, name: string, content: string}. A plugin
     * id has to be a real one, a name a plain relative path; a file is at most 5 MB and the lot at most 50 MB.
     *
     * @return list<array{plugin: string, name: string, content: string}>
     */
    public static function pluginEntries(): array
    {
        $raw = PluginHooks::filter('export.entries', [], ['kind' => 'backup']);
        $out = [];
        $total = 0;
        foreach (is_array($raw) ? $raw : [] as $entry) {
            if (!is_array($entry) || !is_string($entry['content'] ?? null)) {
                continue;
            }
            $plugin = (string) ($entry['plugin'] ?? '');
            $name = (string) ($entry['name'] ?? '');
            if (preg_match('/^[a-z][a-z0-9-]{0,40}$/', $plugin) !== 1 || preg_match('#^[A-Za-z0-9][A-Za-z0-9._-]*(/[A-Za-z0-9][A-Za-z0-9._-]*)*$#', $name) !== 1
                || strlen($name) > 150 || strlen($entry['content']) > 5 * 1024 * 1024 || $total + strlen($entry['content']) > 50 * 1024 * 1024) {
                continue;
            }
            $total += strlen($entry['content']);
            $out[] = ['plugin' => $plugin, 'name' => $name, 'content' => $entry['content']];
        }
        return $out;
    }

    /** After a restore, give the plugin files of the backup back to their plugins (restore.entries action). */
    private static function handBackPluginEntries(string $work): void
    {
        $root = $work . '/plugin-data';
        if (!is_dir($root)) {
            return;
        }
        $entries = [];
        foreach (self::filesUnder($root) as $relative => $absolute) {
            [$plugin, $name] = array_pad(explode('/', $relative, 2), 2, '');
            if ($plugin !== '' && $name !== '' && filesize($absolute) <= 5 * 1024 * 1024) {
                $entries[] = ['plugin' => $plugin, 'name' => $name, 'content' => (string) file_get_contents($absolute)];
            }
        }
        if ($entries !== []) {
            PluginHooks::action('restore.entries', ['entries' => $entries]);
        }
    }

    /**
     * Only sneeze.db, uploads/… and thumbs/<id>.jpg may appear in a backup.
     */
    private static function safeEntryName(string $name): void
    {
        $bad = $name === ''
            || str_contains($name, '\\')
            || str_contains($name, "\0")
            || str_contains($name, ':')
            || str_starts_with($name, '/');
        if (!$bad) {
            foreach (explode('/', $name) as $segment) {
                if ($segment === '' || $segment === '.' || $segment === '..') {
                    $bad = true;
                    break;
                }
            }
        }
        $allowed = $name === 'sneeze.db'
            || str_starts_with($name, 'uploads/')
            || str_starts_with($name, 'plugin-data/')
            || preg_match('#^thumbs/(\d+\.jpg|x)$#', $name) === 1;
        if ($bad || !$allowed) {
            throw new RuntimeException('Backup contains an unexpected file: ' . substr($name, 0, 120));
        }
    }

    /**
     * @return array{pages: int, media: int}
     */
    private static function validateDatabase(string $path, int $liveVersion): array
    {
        $head = (string) @file_get_contents($path, false, null, 0, 16);
        if ($head !== "SQLite format 3\0") {
            throw new RuntimeException('Backup database is not a SQLite file');
        }
        try {
            $pdo = new PDO('sqlite:' . $path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $check = (string) $pdo->query('PRAGMA integrity_check')->fetchColumn();
            if ($check !== 'ok') {
                throw new RuntimeException('Backup database is damaged (' . substr($check, 0, 120) . ')');
            }
            $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
            $missing = array_diff(self::REQUIRED_TABLES, $tables);
            if ($missing) {
                throw new RuntimeException('Backup database is missing tables: ' . implode(', ', $missing));
            }
            $version = self::schemaVersion($pdo);
            if ($version > $liveVersion) {
                throw new RuntimeException(
                    "Backup database is schema v{$version}, newer than this Sneeze (v{$liveVersion}). Update Sneeze first."
                );
            }
            $admins = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
            if ($admins < 1) {
                throw new RuntimeException('Backup has no admin user, so nobody could sign in after restoring it');
            }
            $info = [
                'pages' => (int) $pdo->query('SELECT COUNT(*) FROM pages')->fetchColumn(),
                'media' => (int) $pdo->query('SELECT COUNT(*) FROM media')->fetchColumn(),
            ];
        } catch (PDOException $e) {
            throw new RuntimeException('Backup database could not be read: ' . $e->getMessage(), 0, $e);
        } finally {
            $pdo = null;
        }
        return $info;
    }

    /**
     * Move the unpacked database, uploads and thumbs into data/. Rolls back
     * to the previous files if anything fails, including migrations.
     */
    private static function swapIn(string $work): void
    {
        $dataDir = Config::dataDir();
        $stamp = bin2hex(random_bytes(4));
        $moves = [
            'sneeze.db' => $work . '/sneeze.db',
            'uploads' => $work . '/uploads',
            'thumbs' => $work . '/thumbs',
        ];
        if (!is_dir($moves['uploads'])) {
            mkdir($moves['uploads'], 0750, true);
        }
        if (!is_dir($moves['thumbs'])) {
            mkdir($moves['thumbs'], 0750, true);
        }

        Database::disconnect();
        foreach (['-journal', '-wal', '-shm'] as $suffix) {
            @unlink($dataDir . '/sneeze.db' . $suffix);
        }

        $old = [];
        $placed = [];
        try {
            foreach ($moves as $target => $source) {
                $live = $dataDir . '/' . $target;
                if (file_exists($live)) {
                    $aside = $live . '.pre-restore-' . $stamp;
                    if (!rename($live, $aside)) {
                        throw new RuntimeException('Could not move the current ' . $target . ' aside');
                    }
                    $old[$target] = $aside;
                }
                if (!rename($source, $live)) {
                    throw new RuntimeException('Could not move the restored ' . $target . ' into place');
                }
                $placed[] = $target;
            }
            Database::connect($dataDir);
        } catch (Throwable $e) {
            Database::disconnect();
            foreach (array_keys($moves) as $target) {
                $live = $dataDir . '/' . $target;
                if (in_array($target, $placed, true)) {
                    is_dir($live) ? self::rmTree($live) : @unlink($live);
                }
                if (isset($old[$target])) {
                    @rename($old[$target], $live);
                }
            }
            Database::connect($dataDir);
            throw new RuntimeException('Restore failed and the previous site was put back: ' . $e->getMessage(), 0, $e);
        }

        foreach ($old as $aside) {
            is_dir($aside) ? self::rmTree($aside) : @unlink($aside);
        }
    }

    private static function recordAudit(array $manifest, string $safetyName): void
    {
        $made = (string) ($manifest['created_at'] ?? 'unknown date');
        // The restored database may predate the activity-log columns.
        ActivityLog::ensureColumns(Database::pdo());
        ActivityLog::record(
            0,
            'restore_site_backup',
            'backup from ' . substr($made, 0, 40) . '; safety backup ' . $safetyName
        );
    }

    private static function schemaVersion(PDO $pdo): int
    {
        return (int) $pdo->query('PRAGMA user_version')->fetchColumn();
    }

    /**
     * @return list<string>
     */
    private static function pluginIds(PDO $pdo): array
    {
        try {
            return array_map('strval', $pdo->query('SELECT id FROM plugins ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        } catch (PDOException) {
            return [];
        }
    }

    /**
     * @return array<string, string> relative path => absolute path
     */
    private static function filesUnder(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $item) {
            if (!$item->isFile() || $item->isLink()) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($dir) + 1));
            $files[$relative] = $item->getPathname();
        }
        ksort($files);
        return $files;
    }

    private static function countFiles(string $dir): int
    {
        return count(self::filesUnder($dir));
    }

    private static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }
        $n = (int) $value;
        return match (strtolower(substr($value, -1))) {
            'g' => $n * 1024 * 1024 * 1024,
            'm' => $n * 1024 * 1024,
            'k' => $n * 1024,
            default => $n,
        };
    }

    private static function requireZip(): void
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('PHP zip extension is required for backups. Install php-zip.');
        }
    }

    private static function rmTree(string $path): void
    {
        if (!file_exists($path) && !is_link($path)) {
            return;
        }
        if (is_file($path) || is_link($path)) {
            @unlink($path);
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($path);
    }
}
