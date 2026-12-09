<?php

declare(strict_types=1);

/**
 * Scheduled backups. A run builds the same zip as Download backup, keeps the newest N in
 * data/scheduled-backups/, and can send them to an off-site target (S3 or SFTP, a deploy target
 * with purpose 'backup'). The remote copy follows the same retention: older zips are deleted there.
 * Scheduler::run() calls maybeRun() on every cron tick; it does nothing until a backup is due.
 */
final class BackupSchedule
{
    public const FREQUENCIES = ['off', 'daily', 'weekly'];
    private const RETRY_AFTER = 3600;

    /** @return array{frequency: string, keep: int, target_id: int|null} */
    public static function settings(): array
    {
        $raw = Config::get(ConfigKeys::BACKUP_SCHEDULE, []);
        $raw = is_array($raw) ? $raw : [];
        $frequency = in_array($raw['frequency'] ?? '', self::FREQUENCIES, true) ? (string) $raw['frequency'] : 'off';
        $target = isset($raw['target_id']) && (int) $raw['target_id'] > 0 ? (int) $raw['target_id'] : null;
        return ['frequency' => $frequency, 'keep' => max(1, min(100, (int) ($raw['keep'] ?? 7))), 'target_id' => $target];
    }

    /**
     * @param array<string, mixed> $body
     * @return array{frequency: string, keep: int, target_id: int|null}
     */
    public static function save(array $body): array
    {
        $current = self::settings();
        $frequency = (string) ($body['frequency'] ?? $current['frequency']);
        if (!in_array($frequency, self::FREQUENCIES, true)) {
            throw new InvalidArgumentException('Choose off, daily or weekly');
        }
        $target = array_key_exists('target_id', $body) ? ((int) $body['target_id'] > 0 ? (int) $body['target_id'] : null) : $current['target_id'];
        if ($target !== null) {
            $row = Deploy::row($target);
            if ($row['purpose'] !== 'backup') {
                throw new InvalidArgumentException('That target is not an off-site backup target');
            }
        }
        $keep = max(1, min(100, (int) ($body['keep'] ?? $current['keep'])));
        Config::set(ConfigKeys::BACKUP_SCHEDULE, ['frequency' => $frequency, 'keep' => $keep, 'target_id' => $target]);
        Config::save();
        return self::settings();
    }

    /** @return array<string, mixed> */
    public static function status(): array
    {
        $state = self::state();
        return self::settings() + [
            'last_run' => $state['last_run'] ?? null,
            'last_ok' => $state['last_ok'] ?? null,
            'last_message' => $state['last_message'] ?? '',
            'next_due' => self::nextDue($state),
        ];
    }

    /** @return list<array{name: string, size: int, created_at: string}> newest first */
    public static function list(): array
    {
        $dir = self::dir(false);
        $items = [];
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $name) {
            if (self::validName($name)) {
                $items[] = ['name' => $name, 'size' => (int) filesize($dir . '/' . $name), 'created_at' => gmdate('c', (int) filemtime($dir . '/' . $name))];
            }
        }
        usort($items, static fn (array $a, array $b): int => strcmp($b['name'], $a['name']));
        return $items;
    }

    public static function path(string $name): ?string
    {
        if (!self::validName($name)) {
            return null;
        }
        $path = self::dir(false) . '/' . $name;
        return is_file($path) ? $path : null;
    }

    public static function due(?int $now = null): bool
    {
        $settings = self::settings();
        if ($settings['frequency'] === 'off') {
            return false;
        }
        $state = self::state();
        $now ??= time();
        $interval = $settings['frequency'] === 'weekly' ? 7 * 86400 : 86400;
        $lastOk = isset($state['last_ok']) ? (int) strtotime((string) $state['last_ok']) : 0;
        $lastRun = isset($state['last_run']) ? (int) strtotime((string) $state['last_run']) : 0;
        // A cron tick a few minutes early must not push the backup a whole day out.
        if ($now - $lastOk < $interval - 600) {
            return false;
        }
        return $now - $lastRun >= self::RETRY_AFTER || $lastRun <= $lastOk;
    }

    /** Called by the scheduler. Never throws. */
    public static function maybeRun(string $trigger = 'schedule'): ?array
    {
        try {
            return self::due() ? self::run($trigger) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Back up now: write the zip, apply retention, send it off-site when a target is set.
     *
     * @return array{ok: bool, name: string, size: int, offsite: array<string, mixed>|null, message: string}
     */
    public static function run(string $trigger = 'manual', ?int $userId = null): array
    {
        $settings = self::settings();
        @set_time_limit(0);
        $name = 'scheduled-' . gmdate('Ymd-His') . '-' . sprintf('%03d', (int) (fmod(microtime(true), 1) * 1000)) . '.zip';
        $offsite = null;
        $message = '';
        $ok = true;
        try {
            $zip = SiteBackup::create();
            $dest = self::dir(true) . '/' . $name;
            if (!@rename($zip, $dest) && !(@copy($zip, $dest) && @unlink($zip))) {
                @unlink($zip);
                throw new RuntimeException('Could not save the backup in ' . self::dir(false));
            }
            clearstatcache();
            foreach (array_slice(self::list(), $settings['keep']) as $old) {
                @unlink(self::dir(false) . '/' . $old['name']);
            }
            $message = 'Saved ' . $name;
            if ($settings['target_id'] !== null) {
                $files = [];
                foreach (self::list() as $item) {
                    $file = self::dir(false) . '/' . $item['name'];
                    $files[$item['name']] = ['file' => $file, 'sha1' => (string) sha1_file($file), 'size' => $item['size']];
                }
                $offsite = Deployer::runBackupFiles($settings['target_id'], $files, 'backup', $userId);
                if ($offsite['status'] !== 'ok') {
                    $ok = false;
                    $message .= '. Off-site copy failed: ' . $offsite['message'];
                } else {
                    $message .= ' and sent it off-site';
                }
            }
        } catch (Throwable $e) {
            $ok = false;
            $message = 'Backup failed: ' . $e->getMessage();
        }
        $state = self::state();
        $state['last_run'] = gmdate('c');
        $state['last_message'] = $message;
        if ($ok) {
            $state['last_ok'] = $state['last_run'];
        } else {
            Notifications::tryAdd('Scheduled backup failed', [
                'kind' => 'backup.failed', 'level' => 'error', 'audience' => 'admins', 'body' => $message,
                'link' => 'settings/backup', 'dedupe_key' => 'backup:' . md5($message),
            ]);
        }
        file_put_contents(self::statePath(), json_encode($state));
        Auth::audit($userId ?? 0, 'scheduled_backup', $message);
        $file = self::dir(false) . '/' . $name;
        return ['ok' => $ok, 'name' => $name, 'size' => is_file($file) ? (int) filesize($file) : 0, 'offsite' => $offsite, 'message' => $message];
    }

    /** @param array<string, mixed> $state */
    private static function nextDue(array $state): ?string
    {
        $frequency = self::settings()['frequency'];
        if ($frequency === 'off') {
            return null;
        }
        $last = isset($state['last_ok']) ? (int) strtotime((string) $state['last_ok']) : 0;
        return gmdate('c', max(time(), $last + ($frequency === 'weekly' ? 7 : 1) * 86400));
    }

    /** @return array<string, mixed> */
    private static function state(): array
    {
        $raw = is_file(self::statePath()) ? json_decode((string) file_get_contents(self::statePath()), true) : null;
        return is_array($raw) ? $raw : [];
    }

    private static function statePath(): string
    {
        return Config::dataDir() . '/backup-schedule.json';
    }

    private static function dir(bool $create): string
    {
        $dir = Config::dataDir() . '/scheduled-backups';
        if ($create && !is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create the scheduled backup folder');
        }
        return $dir;
    }

    private static function validName(string $name): bool
    {
        return preg_match('/^scheduled-\d{8}-\d{6}-\d{3}\.zip$/', $name) === 1;
    }
}
