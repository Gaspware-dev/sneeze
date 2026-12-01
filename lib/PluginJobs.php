<?php

declare(strict_types=1);

/**
 * Background jobs for plugins. A plugin registers a handler with PluginApi::job() and queues work with queue().
 * Jobs run at the end of every scheduler run (cron.php, /cron/run, or a studio visit) and on demand through
 * PluginApi::runJobs(). A job that throws is retried with a growing delay until max_attempts, then marked failed.
 */
final class PluginJobs
{
    public const MAX_PAYLOAD = 200000;

    /** @var array<string, array<string, callable>> plugin id => job name => handler */
    private static array $handlers = [];

    public static function ensureTable(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS plugin_jobs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    plugin_id TEXT NOT NULL,
    name TEXT NOT NULL,
    payload_json TEXT NOT NULL DEFAULT '{}',
    status TEXT NOT NULL DEFAULT 'pending',
    attempts INTEGER NOT NULL DEFAULT 0,
    max_attempts INTEGER NOT NULL DEFAULT 3,
    run_at INTEGER NOT NULL,
    last_error TEXT NOT NULL DEFAULT '',
    created_at INTEGER NOT NULL,
    finished_at INTEGER
)
SQL);
        $pdo->exec('CREATE INDEX IF NOT EXISTS plugin_jobs_due ON plugin_jobs (status, run_at)');
    }

    public static function register(string $pluginId, string $name, callable $handler): void
    {
        if (!preg_match('/^[a-z][a-z0-9_.-]{0,60}$/', $name)) {
            throw new PluginException('Job name is invalid');
        }
        self::$handlers[$pluginId][$name] = $handler;
    }

    public static function forget(string $pluginId): void
    {
        unset(self::$handlers[$pluginId]);
    }

    public static function reset(): void
    {
        self::$handlers = [];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array{delay?: int, max_attempts?: int} $opts
     */
    public static function queue(string $pluginId, string $name, array $payload, array $opts = []): int
    {
        if (!preg_match('/^[a-z][a-z0-9_.-]{0,60}$/', $name)) {
            throw new PluginException('Job name is invalid');
        }
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || strlen($json) > self::MAX_PAYLOAD) {
            throw new PluginException('Job payload cannot be stored');
        }
        $now = time();
        $pdo = Database::pdo();
        $pdo->prepare(
            'INSERT INTO plugin_jobs (plugin_id, name, payload_json, max_attempts, run_at, created_at) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $pluginId,
            $name,
            $json,
            max(1, min(20, (int) ($opts['max_attempts'] ?? 3))),
            $now + max(0, min(86400 * 30, (int) ($opts['delay'] ?? 0))),
            $now,
        ]);
        return (int) $pdo->lastInsertId();
    }

    /** @return list<array<string, mixed>> */
    public static function list(string $pluginId, ?string $status = null, int $limit = 50): array
    {
        $sql = 'SELECT * FROM plugin_jobs WHERE plugin_id = ?';
        $args = [$pluginId];
        if ($status !== null) {
            $sql .= ' AND status = ?';
            $args[] = $status;
        }
        $stmt = Database::pdo()->prepare($sql . ' ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)));
        $stmt->execute($args);
        return array_map([self::class, 'format'], $stmt->fetchAll() ?: []);
    }

    /** Cancel a job that has not started. Returns whether one was cancelled. */
    public static function cancel(string $pluginId, int $id): bool
    {
        $stmt = Database::pdo()->prepare(
            "UPDATE plugin_jobs SET status = 'cancelled', finished_at = ? WHERE id = ? AND plugin_id = ? AND status = 'pending'"
        );
        $stmt->execute([time(), $id, $pluginId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Run due jobs whose handler is registered in this request, until $seconds have passed.
     *
     * @return array{ran: int, failed: int, retried: int}
     */
    public static function runDue(int $seconds = 20, ?string $pluginId = null): array
    {
        $pdo = Database::pdo();
        $now = time();
        // A job left running by a request that died is picked up again after ten minutes.
        $pdo->prepare("UPDATE plugin_jobs SET status = 'pending' WHERE status = 'running' AND run_at < ?")->execute([$now - 600]);
        $out = ['ran' => 0, 'failed' => 0, 'retried' => 0];
        $deadline = microtime(true) + max(1, $seconds);
        while (microtime(true) < $deadline) {
            $job = self::claim($pluginId);
            if ($job === null) {
                break;
            }
            $handler = self::$handlers[$job['plugin_id']][$job['name']] ?? null;
            try {
                if ($handler === null) {
                    throw new RuntimeException('No handler for job ' . $job['name']);
                }
                $handler(json_decode((string) $job['payload_json'], true) ?: [], self::format($job));
                $pdo->prepare("UPDATE plugin_jobs SET status = 'done', finished_at = ?, last_error = '' WHERE id = ?")
                    ->execute([time(), $job['id']]);
                $out['ran']++;
            } catch (Throwable $e) {
                $attempts = (int) $job['attempts'];
                if ($attempts >= (int) $job['max_attempts']) {
                    $pdo->prepare("UPDATE plugin_jobs SET status = 'failed', finished_at = ?, last_error = ? WHERE id = ?")
                        ->execute([time(), mb_substr($e->getMessage(), 0, 500), $job['id']]);
                    $out['failed']++;
                    Notifications::tryAdd('Background job failed: ' . $job['name'], [
                        'kind' => 'job.failed', 'level' => 'error', 'audience' => 'admins', 'source' => (string) $job['plugin_id'],
                        'body' => mb_substr($e->getMessage(), 0, 300), 'link' => 'settings/plugins',
                    ]);
                } else {
                    $pdo->prepare("UPDATE plugin_jobs SET status = 'pending', run_at = ?, last_error = ? WHERE id = ?")
                        ->execute([time() + 60 * $attempts * $attempts, mb_substr($e->getMessage(), 0, 500), $job['id']]);
                    $out['retried']++;
                }
            }
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    private static function claim(?string $pluginId): ?array
    {
        $pdo = Database::pdo();
        $names = [];
        foreach (self::$handlers as $pid => $jobs) {
            if ($pluginId !== null && $pid !== $pluginId) {
                continue;
            }
            foreach (array_keys($jobs) as $name) {
                $names[] = [$pid, $name];
            }
        }
        if ($names === []) {
            return null;
        }
        $where = implode(' OR ', array_fill(0, count($names), '(plugin_id = ? AND name = ?)'));
        $args = [time()];
        foreach ($names as [$pid, $name]) {
            $args[] = $pid;
            $args[] = $name;
        }
        $stmt = $pdo->prepare("SELECT * FROM plugin_jobs WHERE status = 'pending' AND run_at <= ? AND ($where) ORDER BY run_at, id LIMIT 1");
        $stmt->execute($args);
        $job = $stmt->fetch();
        if (!$job) {
            return null;
        }
        $take = $pdo->prepare("UPDATE plugin_jobs SET status = 'running', attempts = attempts + 1, run_at = ? WHERE id = ? AND status = 'pending'");
        $take->execute([time(), $job['id']]);
        if ($take->rowCount() === 0) {
            return null;
        }
        $job['attempts'] = (int) $job['attempts'] + 1;
        return $job;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function format(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'status' => (string) $row['status'],
            'attempts' => (int) $row['attempts'],
            'max_attempts' => (int) $row['max_attempts'],
            'run_at' => (int) $row['run_at'],
            'last_error' => (string) $row['last_error'],
            'payload' => json_decode((string) $row['payload_json'], true) ?: [],
        ];
    }
}
