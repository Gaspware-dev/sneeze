<?php

declare(strict_types=1);

/**
 * Scheduled publish / unpublish. pages.publish_at and pages.unpublish_at hold UTC
 * 'Y-m-d H:i:s' times. run() applies everything that is due; it is called by
 * cron.php (CLI), the token-protected /cron/run endpoint, and, as a fallback when
 * no cron exists, by studio requests (maybeRun, at most once a minute). Every run ends with the
 * scheduler.run plugin hook.
 */
class Scheduler
{
    public const FALLBACK_INTERVAL = 60;

    /** Parse any date string (ISO 8601 with offset, or UTC 'Y-m-d H:i:s') to UTC storage form; '' clears. */
    public static function normalize(mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        try {
            $dt = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (Exception) {
            Response::error('Invalid schedule date', 422);
        }
        return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public static function token(): string
    {
        $token = (string) Config::get(ConfigKeys::CRON_TOKEN, '');
        if ($token === '') {
            $token = self::regenerateToken();
        }
        return $token;
    }

    public static function regenerateToken(): string
    {
        $token = bin2hex(random_bytes(24));
        Config::set(ConfigKeys::CRON_TOKEN, $token);
        Config::save();
        return $token;
    }

    public static function checkToken(string $given): bool
    {
        $token = (string) Config::get(ConfigKeys::CRON_TOKEN, '');
        return $token !== '' && $given !== '' && hash_equals($token, $given);
    }

    private static function statePath(): string
    {
        return Config::dataDir() . '/scheduler.json';
    }

    /** @return array<string, mixed> */
    public static function status(): array
    {
        $raw = is_file(self::statePath()) ? json_decode((string) file_get_contents(self::statePath()), true) : null;
        $state = is_array($raw) ? $raw : [];
        $pending = Database::pdo()->query(
            'SELECT COUNT(*) FROM pages WHERE archived_at IS NULL AND (publish_at IS NOT NULL OR unpublish_at IS NOT NULL)'
        )->fetchColumn();
        return [
            'last_run' => $state['last_run'] ?? null,
            'last_source' => $state['last_source'] ?? null,
            'last_cron_run' => $state['last_cron_run'] ?? null,
            'last_result' => $state['last_result'] ?? null,
            'pending' => (int) $pending,
            'cron_script' => Config::installDir() . '/cron.php',
        ];
    }

    /** Fallback for installs without cron: run when due, throttled, and never raise. */
    public static function maybeRun(): void
    {
        $path = self::statePath();
        if (is_file($path) && time() - (int) filemtime($path) < self::FALLBACK_INTERVAL) {
            return;
        }
        try {
            self::run('studio');
        } catch (Throwable) {
        }
    }

    /** @return array{page_id: int, page_kind: string, slug: string} */
    private static function pageContext(int $id): array
    {
        $slug = (string) (Database::pdo()->query('SELECT slug FROM pages WHERE id = ' . $id)->fetchColumn() ?: '');
        return ['page_id' => $id, 'page_kind' => PageRepository::kindOf($id), 'slug' => $slug];
    }

    /**
     * @return array{published: list<int>, unpublished: list<int>, errors: list<string>, skipped?: bool}
     */
    public static function run(string $source = 'cron', ?DateTimeImmutable $now = null): array
    {
        $result = ['published' => [], 'unpublished' => [], 'errors' => []];
        $lock = fopen(Config::dataDir() . '/scheduler.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return $result + ['skipped' => true];
        }
        try {
            $utc = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $pdo = Database::pdo();
            $stmt = $pdo->prepare(
                'SELECT id, publish_at, unpublish_at FROM pages
                 WHERE archived_at IS NULL
                   AND ((publish_at IS NOT NULL AND publish_at <= :now) OR (unpublish_at IS NOT NULL AND unpublish_at <= :now))
                 ORDER BY id'
            );
            $stmt->execute([':now' => $utc]);
            $publisher = new Publisher();
            $clear = $pdo->prepare('UPDATE pages SET publish_at = ?, unpublish_at = ? WHERE id = ?');
            foreach ($stmt->fetchAll() as $row) {
                $id = (int) $row['id'];
                $publishAt = $row['publish_at'];
                $unpublishAt = $row['unpublish_at'];
                $publishDue = $publishAt !== null && $publishAt <= $utc;
                $unpublishDue = $unpublishAt !== null && $unpublishAt <= $utc;
                try {
                    // When both are due, the later time wins: publish then unpublish nets to unpublished.
                    if ($unpublishDue && (!$publishDue || $unpublishAt >= $publishAt)) {
                        $publisher->unpublishPage(PageRepository::get($id, false));
                        $pdo->prepare('UPDATE pages SET status = \'draft\', published_at = NULL WHERE id = ?')->execute([$id]);
                        $clear->execute([null, null, $id]);
                        $result['unpublished'][] = $id;
                        PluginHooks::action('scheduler.unpublished', self::pageContext($id));
                        continue;
                    }
                    // With review on, a scheduled publish waits for an admin's approval of the draft.
                    Collaboration::assertApproved($id);
                    $publisher->publishPage($id);
                    $clear->execute([null, $unpublishAt, $id]);
                    $result['published'][] = $id;
                    PluginHooks::action('scheduler.published', self::pageContext($id));
                } catch (Throwable $e) {
                    $result['errors'][] = "page {$id}: " . $e->getMessage();
                    $slug = (string) ($pdo->query('SELECT slug FROM pages WHERE id = ' . $id)->fetchColumn() ?: '');
                    Notifications::tryAdd('Scheduled ' . ($unpublishDue && (!$publishDue || $unpublishAt >= $publishAt) ? 'unpublish' : 'publish') . ' failed', [
                        'kind' => 'publish.failed', 'level' => 'error', 'audience' => 'admins',
                        'body' => ($slug !== '' ? $slug . ': ' : '') . $e->getMessage(),
                        'link' => $slug !== '' ? 'pages/' . rawurlencode($slug) : '',
                        'dedupe_key' => 'sched:' . $id . ':' . md5($e->getMessage()),
                    ]);
                }
            }
            $state = [
                'last_run' => gmdate('c'),
                'last_source' => $source,
                'last_cron_run' => $source === 'studio' ? (self::status()['last_cron_run'] ?? null) : gmdate('c'),
                'last_result' => [
                    'published' => count($result['published']),
                    'unpublished' => count($result['unpublished']),
                    'errors' => count($result['errors']),
                ],
            ];
            file_put_contents(self::statePath(), json_encode($state));
            BackupSchedule::maybeRun();
            // API 7: documents from generatedPages() carry their own publish_at and unpublish_at.
            try {
                $generated = GeneratedPages::sync($publisher);
                if ($generated['written'] !== [] || $generated['removed'] !== []) {
                    $publisher->refreshSiteFiles();
                }
            } catch (Throwable $e) {
                $result['errors'][] = 'generated pages: ' . $e->getMessage();
            }
            $jobs = PluginJobs::runDue(20);
            PluginHooks::action(PluginHooks::SCHEDULER_RUN, [
                'source' => $source,
                'now' => $utc,
                'published' => $result['published'],
                'unpublished' => $result['unpublished'],
                'errors' => $result['errors'],
                'jobs' => $jobs,
            ]);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        return $result;
    }
}
