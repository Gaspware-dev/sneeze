<?php

declare(strict_types=1);

/**
 * Outgoing webhooks: the studio POSTs a signed JSON message to an https URL when a site is
 * published, a form is submitted or a page changes. Managed in Settings (admins only).
 *
 * Request headers: X-Sneeze-Event, X-Sneeze-Delivery (unique id) and
 * X-Sneeze-Signature: "t=<unix time>,v1=<hex HMAC-SHA256 of "<t>.<raw body>" with the webhook secret>".
 * A receiver recomputes the HMAC and rejects an old t to stop replays. URLs must be https and
 * cannot reach private addresses (PluginHttp enforces both). A webhook that fails
 * AUTO_DISABLE_AFTER times in a row is switched off.
 */
final class Webhooks
{
    /** Studio event hook => webhook event name. */
    public const EVENTS = [
        PluginHooks::PUBLISH_FINISHED => 'publish',
        PluginHooks::FORMS_SUBMITTED => 'form.submitted',
        PluginHooks::PAGE_SAVED => 'page.saved',
        PluginHooks::PAGE_DELETED => 'page.deleted',
    ];
    public const MAX_HOOKS = 10;
    public const TIMEOUT = 5;
    public const AUTO_DISABLE_AFTER = 10;
    public const KEEP_DELIVERIES = 200;

    private static bool $busy = false;

    public static function ensureTables(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS webhooks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    url TEXT NOT NULL,
    secret TEXT NOT NULL,
    events TEXT NOT NULL DEFAULT '[]',
    active INTEGER NOT NULL DEFAULT 1,
    failures INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS webhook_deliveries (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    webhook_id INTEGER NOT NULL,
    event TEXT NOT NULL,
    status INTEGER NOT NULL DEFAULT 0,
    ok INTEGER NOT NULL DEFAULT 0,
    error TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_webhook_deliveries_hook ON webhook_deliveries (webhook_id, id)');
    }

    /** @return list<string> */
    public static function eventNames(): array
    {
        return array_values(self::EVENTS);
    }

    public static function sign(string $secret, int $time, string $body): string
    {
        return 't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.' . $body, $secret);
    }

    /** Studio-facing list: the secret is shown once at creation, never again. */
    public static function list(): array
    {
        $rows = Database::pdo()->query('SELECT * FROM webhooks ORDER BY id')->fetchAll();
        $last = Database::pdo()->prepare('SELECT event, status, ok, error, created_at FROM webhook_deliveries WHERE webhook_id = ? ORDER BY id DESC LIMIT 5');
        $out = [];
        foreach ($rows as $r) {
            $last->execute([(int) $r['id']]);
            $out[] = self::present($r) + ['deliveries' => $last->fetchAll()];
        }
        return ['webhooks' => $out, 'events' => self::eventNames()];
    }

    /** @return array<string, mixed> */
    private static function present(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'url' => (string) $r['url'],
            'events' => Json::decode((string) $r['events']) ?: [],
            'active' => (int) $r['active'] === 1,
            'failures' => (int) $r['failures'],
            'created_at' => (string) $r['created_at'],
        ];
    }

    /**
     * @param array<string, mixed> $body url, events (list), active
     * @return array<string, mixed> the webhook; a new one also carries its secret
     */
    public static function save(?int $id, array $body): array
    {
        $url = trim((string) ($body['url'] ?? ''));
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || strlen($url) > 500) {
            Response::error('The webhook URL must be an https address without a login');
        }
        $events = array_values(array_intersect(self::eventNames(), array_map('strval', (array) ($body['events'] ?? []))));
        if ($events === []) {
            Response::error('Choose at least one event');
        }
        $pdo = Database::pdo();
        if ($id === null) {
            if ((int) $pdo->query('SELECT COUNT(*) FROM webhooks')->fetchColumn() >= self::MAX_HOOKS) {
                Response::error('At most ' . self::MAX_HOOKS . ' webhooks');
            }
            $secret = 'whsec_' . bin2hex(random_bytes(24));
            $pdo->prepare('INSERT INTO webhooks (url, secret, events, active) VALUES (?, ?, ?, 1)')
                ->execute([$url, $secret, Json::encode($events)]);
            return self::get((int) $pdo->lastInsertId(), true);
        }
        $active = !array_key_exists('active', $body) || !empty($body['active']);
        $stmt = $pdo->prepare('UPDATE webhooks SET url = ?, events = ?, active = ? WHERE id = ?');
        $stmt->execute([$url, Json::encode($events), $active ? 1 : 0, $id]);
        if ($stmt->rowCount() === 0) {
            Response::error('Not found', 404);
        }
        if ($active) {
            $pdo->prepare('UPDATE webhooks SET failures = 0 WHERE id = ?')->execute([$id]);
        }
        return self::get($id, false);
    }

    /** @return array<string, mixed> */
    public static function get(int $id, bool $withSecret = false): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM webhooks WHERE id = ?');
        $stmt->execute([$id]);
        $r = $stmt->fetch();
        if (!$r) {
            Response::error('Not found', 404);
        }
        return self::present($r) + ($withSecret ? ['secret' => (string) $r['secret']] : []);
    }

    public static function delete(int $id): void
    {
        Database::pdo()->prepare('DELETE FROM webhook_deliveries WHERE webhook_id = ?')->execute([$id]);
        Database::pdo()->prepare('DELETE FROM webhooks WHERE id = ?')->execute([$id]);
    }

    /** New signing secret, shown once. */
    public static function rotateSecret(int $id): string
    {
        self::get($id);
        $secret = 'whsec_' . bin2hex(random_bytes(24));
        Database::pdo()->prepare('UPDATE webhooks SET secret = ? WHERE id = ?')->execute([$secret, $id]);
        return $secret;
    }

    /** Sends a test message to one webhook and returns the delivery result. */
    public static function ping(int $id): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM webhooks WHERE id = ?');
        $stmt->execute([$id]);
        $hook = $stmt->fetch();
        if (!$hook) {
            Response::error('Not found', 404);
        }
        return self::deliver($hook, 'ping', ['message' => 'Test message from Sneeze']);
    }

    /** Called for every studio action hook; sends the ones that map to a webhook event. */
    public static function onAction(string $hook, array $context): void
    {
        $event = self::EVENTS[$hook] ?? null;
        if ($event === null || self::$busy || !Config::isSetupComplete()) {
            return;
        }
        self::$busy = true;
        try {
            $stmt = Database::pdo()->query('SELECT * FROM webhooks WHERE active = 1');
            foreach ($stmt->fetchAll() as $hookRow) {
                if (in_array($event, Json::decode((string) $hookRow['events']) ?: [], true)) {
                    self::deliver($hookRow, $event, $context);
                }
            }
        } catch (Throwable) {
            // A broken webhook must never break publishing or a form submission.
        } finally {
            self::$busy = false;
        }
    }

    /**
     * @param array<string, mixed> $hook webhooks row
     * @return array{ok: bool, status: int, error: string}
     */
    private static function deliver(array $hook, string $event, array $data): array
    {
        $body = json_encode([
            'event' => $event,
            'id' => bin2hex(random_bytes(8)),
            'created_at' => gmdate('c'),
            'site' => (string) Config::get(ConfigKeys::SITE_TITLE, ''),
            'data' => $data,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';
        $now = time();
        $host = strtolower((string) parse_url((string) $hook['url'], PHP_URL_HOST));
        $status = 0;
        $error = '';
        try {
            $res = PluginHttp::request([$host], 'POST', (string) $hook['url'], [
                'body' => $body,
                'timeout' => self::TIMEOUT,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'User-Agent' => 'Sneeze-Webhook',
                    'X-Sneeze-Event' => $event,
                    'X-Sneeze-Signature' => self::sign((string) $hook['secret'], $now, $body),
                ],
            ]);
            $status = $res['status'];
            if ($status < 200 || $status >= 300) {
                $error = 'HTTP ' . $status;
            }
        } catch (Throwable $e) {
            $error = substr($e->getMessage(), 0, 200);
        }
        $ok = $error === '';
        $pdo = Database::pdo();
        $id = (int) $hook['id'];
        $pdo->prepare('INSERT INTO webhook_deliveries (webhook_id, event, status, ok, error) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $event, $status, $ok ? 1 : 0, $error]);
        $pdo->prepare('DELETE FROM webhook_deliveries WHERE webhook_id = ? AND id <= (SELECT MAX(id) FROM webhook_deliveries WHERE webhook_id = ?) - ' . self::KEEP_DELIVERIES)
            ->execute([$id, $id]);
        if ($event !== 'ping') {
            if ($ok) {
                $pdo->prepare('UPDATE webhooks SET failures = 0 WHERE id = ?')->execute([$id]);
            } else {
                $pdo->prepare('UPDATE webhooks SET failures = failures + 1, active = CASE WHEN failures + 1 >= ' . self::AUTO_DISABLE_AFTER . ' THEN 0 ELSE active END WHERE id = ?')->execute([$id]);
            }
        }
        return ['ok' => $ok, 'status' => $status, 'error' => $error];
    }
}
