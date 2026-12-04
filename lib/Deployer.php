<?php

declare(strict_types=1);

/**
 * Pushes the published site to the saved deploy targets. For each target it remembers the SHA-1
 * of every file it last delivered (deploy_files), so a run sends only what changed and removes
 * what the site no longer publishes. Every run is written to deploy_log.
 */
final class Deployer
{
    public const LOG_KEEP = 200;
    private const DETAIL_CAP = 300;

    /**
     * Files the site publishes, relative to the site root: pages (and the redirect pages left
     * for renamed ones), sitemap.xml, robots.txt, llms.txt, the discovery files (Markdown copies, llms-full.txt, humans.txt), 404.html and the media folder. The
     * deploy.files hook lets a plugin add more. Files that are missing are left out.
     *
     * @return array<string, array{file: string, sha1: string, size: int}>
     */
    public static function fileSet(): array
    {
        $root = realpath(Config::siteRoot());
        if ($root === false) {
            return [];
        }
        $paths = [];
        $pdo = Database::pdo();
        foreach ($pdo->query('SELECT published_slug FROM pages WHERE published_slug IS NOT NULL AND archived_at IS NULL')->fetchAll(PDO::FETCH_COLUMN) as $slug) {
            $paths[] = Compiler::outputPath((string) $slug);
        }
        foreach ($pdo->query('SELECT slug FROM page_redirects')->fetchAll(PDO::FETCH_COLUMN) as $slug) {
            $paths[] = Compiler::outputPath((string) $slug);
        }
        array_push($paths, 'sitemap.xml', 'robots.txt', 'llms.txt', '404.html', SiteSearch::FILE);
        array_push($paths, ...DiscoveryFiles::paths(), ...SiteIcon::paths(), ...SecurityHeaders::paths(), ...SharedAssets::paths());
        $uploads = $root . '/' . Config::uploadDir();
        if (is_dir($uploads)) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($uploads, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $item) {
                if ($item->isFile() && !$item->isLink()) {
                    $paths[] = ltrim(str_replace('\\', '/', substr($item->getPathname(), strlen($root))), '/');
                }
            }
        }
        array_push($paths, ...array_keys(PluginOutputs::all()));
        $filtered = PluginHooks::filter(PluginHooks::DEPLOY_FILES, $paths, []);
        $paths = is_array($filtered) ? $filtered : $paths;

        $files = [];
        foreach ($paths as $path) {
            if (!is_string($path)) {
                continue;
            }
            $path = ltrim(str_replace('\\', '/', $path), '/');
            if ($path === '' || str_contains($path, '..') || (preg_match('#(^|/)\.#', $path) === 1 && $path !== SecurityHeaders::SECURITY_TXT) || str_contains($path, '.tmp.')) {
                continue;
            }
            $full = realpath($root . '/' . $path);
            if ($full === false || !is_file($full) || !str_starts_with($full, $root . DIRECTORY_SEPARATOR)) {
                continue;
            }
            $sha1 = sha1_file($full);
            if ($sha1 === false) {
                continue;
            }
            $files[$path] = ['file' => $full, 'sha1' => $sha1, 'size' => (int) filesize($full)];
        }
        ksort($files);
        return $files;
    }

    /**
     * What a run would do for one target, without doing it.
     *
     * @param array<string, array{file: string, sha1: string, size: int}>|null $files
     */
    public static function plan(int $targetId, bool $full = false, ?array $files = null): DeployPlan
    {
        $files ??= self::fileSet();
        $known = self::state($targetId);
        $upload = [];
        foreach ($files as $path => $info) {
            if ($full || ($known[$path] ?? null) !== $info['sha1']) {
                $upload[] = $path;
            }
        }
        $delete = [];
        foreach (array_keys($known) as $path) {
            if (!isset($files[$path])) {
                $delete[] = $path;
            }
        }
        return new DeployPlan($files, $upload, $delete, $full);
    }

    /**
     * Run after a publish, rollback or unpublish. Only enabled targets with automatic deploys
     * are used. Never throws: a failed deploy must not undo a successful publish.
     *
     * @return list<array<string, mixed>> one summary per target that ran
     */
    public static function auto(string $trigger, ?int $userId = null): array
    {
        try {
            $count = (int) Database::pdo()->query('SELECT COUNT(*) FROM deploy_targets WHERE enabled = 1 AND auto = 1 AND purpose = \'site\'')->fetchColumn();
            if ($count === 0) {
                return [];
            }
            return self::run(null, $trigger, $userId, false, true);
        } catch (Throwable $e) {
            return [['status' => 'failed', 'message' => $e->getMessage()]];
        }
    }

    /**
     * @param int|null $targetId one target, or every enabled target when null
     * @param bool $full send every file, not only changed ones
     * @param bool $onlyAuto skip targets without automatic deploys
     * @return list<array<string, mixed>> one summary per target
     */
    public static function run(?int $targetId, string $trigger, ?int $userId = null, bool $full = false, bool $onlyAuto = false): array
    {
        $sql = 'SELECT * FROM deploy_targets WHERE enabled = 1 AND purpose = \'site\'' . ($onlyAuto ? ' AND auto = 1' : '') . ($targetId !== null ? ' AND id = ?' : '') . ' ORDER BY id';
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($targetId !== null ? [$targetId] : []);
        $rows = $stmt->fetchAll();
        if ($rows === [] && $targetId !== null) {
            Deploy::row($targetId);
            throw new DeployException('This target is switched off');
        }
        if ($rows === []) {
            return [];
        }
        $lock = self::lock();
        if ($lock === null) {
            throw new DeployException('A deploy is already running. Try again when it has finished.');
        }
        @set_time_limit(0);
        ignore_user_abort(true);
        try {
            $files = self::fileSet();
            $out = [];
            foreach ($rows as $row) {
                $out[] = self::runOne($row, $files, $trigger, $userId, $full);
            }
            return $out;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Send a fixed set of files to one backup target. Files the target holds from earlier runs that are
     * not in $files are deleted there, which is how the retention limit reaches the remote copy.
     *
     * @param array<string, array{file: string, sha1: string, size: int}> $files keyed by remote file name
     * @return array<string, mixed>
     */
    public static function runBackupFiles(int $targetId, array $files, string $trigger, ?int $userId = null): array
    {
        $stmt = Database::pdo()->prepare("SELECT * FROM deploy_targets WHERE id = ? AND enabled = 1 AND purpose = 'backup'");
        $stmt->execute([$targetId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new DeployException('The off-site backup target is missing or switched off');
        }
        $lock = self::lock();
        if ($lock === null) {
            throw new DeployException('A deploy is already running. Try again when it has finished.');
        }
        @set_time_limit(0);
        try {
            return self::runOne($row, $files, $trigger, $userId, false);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array<string, mixed>|null the newest log row for a target, without details */
    public static function lastRun(int $targetId): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT id, status, trigger, uploaded, deleted, skipped, failed, message, started_at, finished_at FROM deploy_log WHERE target_id = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$targetId]);
        $row = $stmt->fetch();
        return $row ? self::logRow($row) : null;
    }

    /** @return list<array<string, mixed>> */
    public static function log(?int $targetId = null, int $limit = 30): array
    {
        $limit = max(1, min(100, $limit));
        $sql = 'SELECT id, target_id, target_name, type, status, trigger, uploaded, deleted, skipped, failed, message, started_at, finished_at FROM deploy_log'
            . ($targetId !== null ? ' WHERE target_id = ?' : '') . ' ORDER BY id DESC LIMIT ' . $limit;
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($targetId !== null ? [$targetId] : []);
        return array_map([self::class, 'logRow'], $stmt->fetchAll());
    }

    /** @return array<string, mixed> one log row with its file-by-file details */
    public static function logEntry(int $id): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM deploy_log WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new InvalidArgumentException('Log entry not found');
        }
        $details = json_decode((string) $row['details_json'], true);
        return self::logRow($row) + ['details' => is_array($details) ? $details : []];
    }

    /** @return array<string, string> path => sha1 this target last delivered */
    public static function state(int $targetId): array
    {
        $stmt = Database::pdo()->prepare('SELECT path, sha1 FROM deploy_files WHERE target_id = ?');
        $stmt->execute([$targetId]);
        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, array{file: string, sha1: string, size: int}> $files
     * @return array<string, mixed>
     */
    private static function runOne(array $row, array $files, string $trigger, ?int $userId, bool $full): array
    {
        $pdo = Database::pdo();
        $id = (int) $row['id'];
        $started = gmdate('Y-m-d H:i:s');
        $report = new DeployReport();
        $fatal = '';
        $plan = null;
        try {
            if (!isset(Deploy::types()[(string) $row['type']])) {
                throw new DeployException('The plugin that provides the "' . $row['type'] . '" target is not enabled');
            }
            $target = Deploy::instance($id);
            $plan = self::plan($id, $full, $files);
            $target->deploy($plan, $report);
        } catch (Throwable $e) {
            $fatal = Deploy::redact($e->getMessage(), $row);
        }

        // Remember what arrived, so the next run sends only what changed after this one.
        $pdo->beginTransaction();
        $put = $pdo->prepare('INSERT OR REPLACE INTO deploy_files (target_id, path, sha1, size) VALUES (?, ?, ?, ?)');
        $drop = $pdo->prepare('DELETE FROM deploy_files WHERE target_id = ? AND path = ?');
        foreach (array_merge(array_keys($report->uploadedFiles()), $report->skippedFiles()) as $path) {
            if (isset($files[$path]) && !isset($report->failures()[$path])) {
                $put->execute([$id, $path, $files[$path]['sha1'], $files[$path]['size']]);
            }
        }
        foreach ($report->deletedFiles() as $path) {
            $drop->execute([$id, $path]);
        }
        $pdo->commit();

        $failures = array_map(static fn (string $m): string => Deploy::redact($m, $row), $report->failures());
        $uploaded = count($report->uploadedFiles());
        $deleted = count($report->deletedFiles());
        $skipped = max(count($report->skippedFiles()), $plan !== null ? count($files) - count($plan->upload) : 0);
        $status = $fatal !== '' ? ($uploaded + $deleted > 0 ? 'partial' : 'failed') : ($failures !== [] ? 'partial' : 'ok');
        $message = $fatal !== '' ? $fatal : ($failures !== [] ? count($failures) . ' file(s) failed. They are retried on the next deploy.' : self::summary($uploaded, $deleted, $skipped));

        $details = [];
        foreach ($report->uploadedFiles() as $path => $bytes) {
            $details[] = ['path' => $path, 'action' => 'upload', 'bytes' => $bytes];
        }
        foreach ($report->deletedFiles() as $path) {
            $details[] = ['path' => $path, 'action' => 'delete'];
        }
        foreach ($failures as $path => $reason) {
            $details[] = ['path' => $path, 'action' => 'failed', 'error' => $reason];
        }
        $extra = count($details) - self::DETAIL_CAP;
        $details = array_slice($details, 0, self::DETAIL_CAP);
        $notes = array_map(static fn (string $n): string => Deploy::redact($n, $row), $report->notes());
        if ($extra > 0) {
            $notes[] = '…and ' . $extra . ' more file(s) not listed.';
        }

        $pdo->prepare(
            'INSERT INTO deploy_log (target_id, target_name, type, status, trigger, user_id, uploaded, deleted, skipped, failed, message, details_json, started_at, finished_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $id, (string) $row['name'], (string) $row['type'], $status, $trigger, $userId, $uploaded, $deleted, $skipped,
            count($failures) + ($fatal !== '' ? 1 : 0), $message, Json::encode(['files' => $details, 'notes' => $notes]), $started, gmdate('Y-m-d H:i:s'),
        ]);
        $logId = (int) $pdo->lastInsertId();
        $pdo->exec('DELETE FROM deploy_log WHERE id <= ' . ($logId - self::LOG_KEEP));
        Auth::audit($userId ?? 0, 'deploy', $row['name'] . ' (' . $status . ')');

        $summary = [
            'log_id' => $logId, 'target_id' => $id, 'name' => (string) $row['name'], 'type' => (string) $row['type'],
            'status' => $status, 'trigger' => $trigger, 'uploaded' => $uploaded, 'deleted' => $deleted,
            'skipped' => $skipped, 'failed' => count($failures) + ($fatal !== '' ? 1 : 0), 'message' => $message,
        ];
        PluginHooks::action(PluginHooks::DEPLOY_FINISHED, $summary + ['user_id' => $userId]);
        if ($status !== 'ok') {
            Notifications::tryAdd(
                $status === 'failed' ? 'Deploy to ' . $row['name'] . ' failed' : 'Deploy to ' . $row['name'] . ' finished with errors',
                [
                    'kind' => 'deploy.failed', 'level' => 'error', 'audience' => 'admins', 'body' => $message,
                    'link' => 'settings/publishing', 'dedupe_key' => 'deploy:' . $id . ':' . md5($message),
                ]
            );
        }
        return $summary;
    }

    private static function summary(int $uploaded, int $deleted, int $skipped): string
    {
        if ($uploaded === 0 && $deleted === 0) {
            return 'Already up to date.';
        }
        return 'Uploaded ' . $uploaded . ', deleted ' . $deleted . ', unchanged ' . $skipped . '.';
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function logRow(array $row): array
    {
        $out = [];
        foreach (['id', 'target_id', 'target_name', 'type', 'status', 'trigger', 'uploaded', 'deleted', 'skipped', 'failed', 'message', 'started_at', 'finished_at'] as $key) {
            if (array_key_exists($key, $row)) {
                $out[$key] = in_array($key, ['id', 'target_id', 'uploaded', 'deleted', 'skipped', 'failed'], true) ? ($row[$key] === null ? null : (int) $row[$key]) : (string) $row[$key];
            }
        }
        return $out;
    }

    /** @return resource|null */
    private static function lock()
    {
        if (!is_dir(Config::dataDir())) {
            @mkdir(Config::dataDir(), 0750, true);
        }
        $handle = @fopen(Config::dataDir() . '/deploy.lock', 'c');
        if ($handle === false) {
            return null;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }
        return $handle;
    }
}
