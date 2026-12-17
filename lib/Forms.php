<?php

declare(strict_types=1);

/**
 * Submissions posted by the Form block when its destination is Sneeze.
 * Public intake lives at POST /api/forms/submit; the studio lists and deletes
 * rows. Spam checks: honeypot, minimum fill time, per-IP rate limit, optional
 * captcha, and the plugin filter "forms.spam_check".
 */
class Forms
{
    public const MAX_FIELDS = 40;
    public const MAX_VALUE = 5000;
    public const RATE_LIMIT = 5;
    /** Submissions per minute across all visitors, so many addresses cannot flood the table or the inbox. */
    public const GLOBAL_RATE_LIMIT = 60;
    public const MAX_TOTAL = 20000;
    /** Newest submissions kept; older ones are dropped as new ones arrive. */
    public const MAX_ROWS = 10000;

    public static function ensureTable(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS form_submissions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    form_id TEXT NOT NULL DEFAULT 'contact',
    page_url TEXT NOT NULL DEFAULT '',
    data_json TEXT NOT NULL DEFAULT '{}',
    ip_hash TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    read_at TEXT
)
SQL);
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_form_submissions_created ON form_submissions (created_at)');
        $have = array_column($pdo->query('PRAGMA table_info(form_submissions)')->fetchAll(), 'name');
        // Email delivery status: '' (no address set), 'sent' or 'failed'.
        if (!in_array('notify_status', $have, true)) {
            $pdo->exec("ALTER TABLE form_submissions ADD COLUMN notify_status TEXT NOT NULL DEFAULT ''");
        }
    }

    /** Replaced by tests: fn(to, subject, body, headers): bool */
    public static $mailTransport = null;

    public static function settings(bool $withSecret = false): array
    {
        $s = [
            'notify_email' => (string) Config::get(ConfigKeys::FORMS_NOTIFY_EMAIL, ''),
            'min_seconds' => max(0, min(60, (int) Config::get(ConfigKeys::FORMS_MIN_SECONDS, 3))),
            'honeypot' => (bool) Config::get(ConfigKeys::FORMS_HONEYPOT, true),
            'rate_limit' => (bool) Config::get(ConfigKeys::FORMS_RATE_LIMIT, true),
            'captcha_provider' => (string) Config::get(ConfigKeys::FORMS_CAPTCHA_PROVIDER, 'none'),
            'captcha_configured' => (string) Config::get(ConfigKeys::FORMS_CAPTCHA_SECRET, '') !== '',
        ];
        if ($withSecret) {
            $s['captcha_secret'] = self::captchaSecret();
        }
        return $s;
    }

    public static function saveSettings(array $body): array
    {
        $email = trim((string) ($body['notify_email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Response::error('Notification email is not valid');
        }
        $provider = (string) ($body['captcha_provider'] ?? 'none');
        if ($provider !== 'none' && !isset(FormBlock::CAPTCHA[$provider])) {
            Response::error('Unknown captcha provider');
        }
        Config::set(ConfigKeys::FORMS_NOTIFY_EMAIL, $email);
        Config::set(ConfigKeys::FORMS_HONEYPOT, !array_key_exists('honeypot', $body) || !empty($body['honeypot']));
        Config::set(ConfigKeys::FORMS_RATE_LIMIT, !array_key_exists('rate_limit', $body) || !empty($body['rate_limit']));
        Config::set(ConfigKeys::FORMS_MIN_SECONDS, max(0, min(60, (int) ($body['min_seconds'] ?? 3))));
        Config::set(ConfigKeys::FORMS_CAPTCHA_PROVIDER, $provider);
        $secret = (string) ($body['captcha_secret'] ?? '');
        if ($provider === 'none') {
            Config::set(ConfigKeys::FORMS_CAPTCHA_SECRET, '');
        } elseif ($secret !== '') {
            Config::set(ConfigKeys::FORMS_CAPTCHA_SECRET, self::sealSecret($secret));
        }
        Config::save();
        return self::settings();
    }

    /**
     * Handles a public submission and ends the request.
     */
    public static function handleSubmit(): void
    {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type');
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
            http_response_code(204);
            exit;
        }

        $result = self::submit($_POST, ClientIp::get(), (string) ($_SERVER['HTTP_REFERER'] ?? ''));
        Response::json($result['body'], $result['status']);
    }

    /**
     * @return array{status: int, body: array}
     */
    public static function submit(array $post, string $ip, string $referer = ''): array
    {
        $settings = self::settings(true);

        // Honeypot: look successful so bots do not retry.
        if ($settings['honeypot'] && trim((string) ($post[FormBlock::TRAP_SNEEZE] ?? '')) !== '') {
            return ['status' => 200, 'body' => ['ok' => true]];
        }

        $elapsed = (int) ($post['_elapsed'] ?? 0);
        if ($elapsed < $settings['min_seconds'] * 1000) {
            return ['status' => 422, 'body' => ['error' => SiteTexts::get('form_err_wait')]];
        }

        $ipHash = hash('sha256', $ip . '|' . (string) Config::get(ConfigKeys::SITE_TITLE, ''));
        if ($settings['rate_limit']) {
            $stmt = Database::pdo()->prepare("SELECT COUNT(*) FROM form_submissions WHERE ip_hash = ? AND created_at > datetime('now', '-60 seconds')");
            $stmt->execute([$ipHash]);
            if ((int) $stmt->fetchColumn() >= self::RATE_LIMIT) {
                return ['status' => 429, 'body' => ['error' => SiteTexts::get('form_err_rate')]];
            }

            $all = Database::pdo()->query("SELECT COUNT(*) FROM form_submissions WHERE created_at > datetime('now', '-60 seconds')");
            if ((int) $all->fetchColumn() >= self::GLOBAL_RATE_LIMIT) {
                return ['status' => 429, 'body' => ['error' => SiteTexts::get('form_err_busy')]];
            }
        }

        $provider = $settings['captcha_provider'];
        if ($provider !== 'none' && isset(FormBlock::CAPTCHA[$provider]) && $settings['captcha_secret'] !== '') {
            $token = (string) ($post[FormBlock::CAPTCHA[$provider]['field']] ?? '');
            if (!self::verifyCaptcha($provider, $settings['captcha_secret'], $token, $ip)) {
                return ['status' => 422, 'body' => ['error' => SiteTexts::get('form_err_captcha')]];
            }
        }

        $fields = [];
        foreach ($post as $key => $value) {
            $key = (string) $key;
            if ($key === '' || $key[0] === '_' || in_array($key, ['form_id', FormBlock::TRAP_SNEEZE], true)
                || in_array($key, array_column(FormBlock::CAPTCHA, 'field'), true)) {
                continue;
            }
            if (is_array($value) || count($fields) >= self::MAX_FIELDS) {
                continue;
            }
            $fields[substr($key, 0, 60)] = mb_substr(trim((string) $value), 0, self::MAX_VALUE);
        }
        if (strlen(implode('', $fields)) > self::MAX_TOTAL) {
            return ['status' => 413, 'body' => ['error' => 'The message is too long.']];
        }
        if (implode('', $fields) === '') {
            return ['status' => 422, 'body' => ['error' => SiteTexts::get('form_err_empty')]];
        }

        $formId = FormBlock::formId((string) ($post['form_id'] ?? ''));
        $verdict = PluginHooks::filter(PluginHooks::FORMS_SPAM_CHECK, true, ['form_id' => $formId, 'fields' => $fields, 'ip' => $ip]);
        if ($verdict === false) {
            return ['status' => 422, 'body' => ['error' => SiteTexts::get('form_err_send')]];
        }

        // API 7: plugins validate the fields (return a list of messages) before anything is stored.
        $problems = PluginHooks::filter('forms.validate', [], ['form_id' => $formId, 'fields' => $fields]);
        foreach (is_array($problems) ? $problems : [] as $problem) {
            if (is_string($problem) && trim($problem) !== '') {
                return ['status' => 422, 'body' => ['error' => mb_substr(trim($problem), 0, 300)]];
            }
        }

        $page = substr(preg_match('#^https?://#i', $referer) === 1 && filter_var($referer, FILTER_VALIDATE_URL) ? $referer : '', 0, 500);
        Database::pdo()->prepare('INSERT INTO form_submissions (form_id, page_url, data_json, ip_hash) VALUES (?, ?, ?, ?)')
            ->execute([$formId, $page, Json::encode($fields), $ipHash]);

        $submissionId = (int) Database::pdo()->lastInsertId();
        Database::pdo()->exec('DELETE FROM form_submissions WHERE id <= (SELECT MAX(id) FROM form_submissions) - ' . self::MAX_ROWS);
        PluginHooks::action(PluginHooks::FORMS_SUBMITTED, [
            'submission_id' => $submissionId,
            'form_id' => $formId,
            'fields' => $fields,
            'page_url' => $page,
            'ip_hash' => $ipHash,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $mailed = self::notify($settings['notify_email'], $formId, $page, $fields);
        if ($mailed !== '') {
            Database::pdo()->prepare('UPDATE form_submissions SET notify_status = ? WHERE id = ?')->execute([$mailed, $submissionId]);
        }
        return ['status' => 200, 'body' => self::response($formId, $fields, $submissionId)];
    }

    /**
     * The answer to a stored submission. A plugin may add a message the visitor sees and a redirect (a site path or
     * an https address) through the forms.respond filter (API 7).
     *
     * @param array<string, string> $fields
     * @return array<string, mixed>
     */
    private static function response(string $formId, array $fields, int $submissionId): array
    {
        $body = ['ok' => true];
        $filtered = PluginHooks::filter('forms.respond', $body, ['form_id' => $formId, 'fields' => $fields, 'submission_id' => $submissionId]);
        if (!is_array($filtered)) {
            return $body;
        }
        if (is_string($filtered['message'] ?? null) && trim($filtered['message']) !== '') {
            $body['message'] = mb_substr(trim($filtered['message']), 0, 300);
        }
        $redirect = is_string($filtered['redirect'] ?? null) ? trim($filtered['redirect']) : '';
        if ($redirect !== '' && preg_match('#^(https://[^\s"\'<>]+|/(?!/)[^\s"\'<>]*|[A-Za-z0-9][A-Za-z0-9_\-./?=&\#%]*)$#', $redirect) === 1) {
            $body['redirect'] = mb_substr($redirect, 0, 500);
        }
        return $body;
    }

    /** The captcha secret in plain text. It is kept encrypted under data/deploy.key, apart from config.json. */
    public static function captchaSecret(): string
    {
        $stored = (string) Config::get(ConfigKeys::FORMS_CAPTCHA_SECRET, '');
        if (!str_starts_with($stored, 'v1:')) {
            return $stored; // saved before secrets were encrypted
        }
        return (string) (DeploySecrets::open($stored)['secret'] ?? '');
    }

    private static function sealSecret(string $secret): string
    {
        try {
            return DeploySecrets::seal(['secret' => $secret]);
        } catch (DeployException) {
            return $secret; // no openssl: keep working rather than lose the setting
        }
    }

    private static function verifyCaptcha(string $provider, string $secret, string $token, string $ip): bool
    {
        if ($token === '') {
            return false;
        }
        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => http_build_query(['secret' => $secret, 'response' => $token, 'remoteip' => $ip]),
            'timeout' => 8,
            'ignore_errors' => true,
        ]]);
        $raw = @file_get_contents(FormBlock::CAPTCHA[$provider]['verify'], false, $ctx);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($data) && ($data['success'] ?? false) === true;
    }

    /** @return string 'sent', 'failed', or '' when no notification address is set */
    private static function notify(string $to, string $formId, string $page, array $fields): string
    {
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return '';
        }
        $title = preg_replace('/[\r\n]+/', ' ', (string) Config::get(ConfigKeys::SITE_TITLE, 'Sneeze'));
        $body = "New submission from the \"{$formId}\" form\n" . ($page !== '' ? "Page: {$page}\n" : '') . "\n";
        foreach ($fields as $k => $v) {
            $body .= $k . ': ' . $v . "\n";
        }
        $host = preg_replace('/[^a-z0-9.-]/i', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost')) ?: 'localhost';
        $subject = "[{$title}] New {$formId} submission";
        $headers = "From: noreply@{$host}\r\nContent-Type: text/plain; charset=utf-8";
        try {
            $ok = self::$mailTransport !== null ? (bool) (self::$mailTransport)($to, $subject, $body, $headers) : @mail($to, $subject, $body, $headers);
        } catch (Throwable) {
            $ok = false;
        }
        return $ok ? 'sent' : 'failed';
    }

    public static function list(?string $formId = null): array
    {
        $sql = 'SELECT * FROM form_submissions' . ($formId ? ' WHERE form_id = ?' : '') . ' ORDER BY id DESC LIMIT 500';
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($formId ? [$formId] : []);
        $rows = array_map(static function (array $r): array {
            return [
                'id' => (int) $r['id'],
                'form_id' => $r['form_id'],
                'page_url' => $r['page_url'],
                'data' => Json::object($r['data_json']),
                'created_at' => $r['created_at'],
                'read' => $r['read_at'] !== null,
                'email_status' => (string) $r['notify_status'],
            ];
        }, $stmt->fetchAll());
        $forms = Database::pdo()->query('SELECT form_id, COUNT(*) AS n FROM form_submissions GROUP BY form_id ORDER BY form_id')->fetchAll();
        return ['submissions' => $rows, 'forms' => $forms];
    }

    /**
     * Stored submissions for plugins, oldest first when after_id is given, else newest first.
     *
     * @param array{form_id?: string, after_id?: int, unread?: bool, limit?: int} $filter
     * @return list<array<string, mixed>>
     */
    public static function query(array $filter = []): array
    {
        $where = [];
        $params = [];
        if (isset($filter['form_id']) && $filter['form_id'] !== '') {
            $where[] = 'form_id = ?';
            $params[] = (string) $filter['form_id'];
        }
        $after = (int) ($filter['after_id'] ?? 0);
        if ($after > 0) {
            $where[] = 'id > ?';
            $params[] = $after;
        }
        if (!empty($filter['unread'])) {
            $where[] = 'read_at IS NULL';
        }
        $limit = max(1, min(500, (int) ($filter['limit'] ?? 100)));
        $stmt = Database::pdo()->prepare(
            'SELECT * FROM form_submissions' . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY id ' . ($after > 0 ? 'ASC' : 'DESC') . ' LIMIT ' . $limit
        );
        $stmt->execute($params);
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'form_id' => (string) $r['form_id'],
            'page_url' => (string) $r['page_url'],
            'fields' => Json::object($r['data_json']),
            'created_at' => (string) $r['created_at'],
            'read' => $r['read_at'] !== null,
        ], $stmt->fetchAll() ?: []);
    }

    public static function markRead(int $id): void
    {
        Database::pdo()->prepare("UPDATE form_submissions SET read_at = COALESCE(read_at, datetime('now')) WHERE id = ?")->execute([$id]);
    }

    public static function delete(int $id): void
    {
        Database::pdo()->prepare('DELETE FROM form_submissions WHERE id = ?')->execute([$id]);
    }

    /**
     * Every stored submission of one form (or all) as CSV: id, time, form, page, read, email status, then one
     * column per field name. Cells that start with = + - @ or a tab get a leading apostrophe so a spreadsheet
     * never runs a visitor's text as a formula.
     */
    public static function csv(?string $formId = null): string
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM form_submissions' . ($formId ? ' WHERE form_id = ?' : '') . ' ORDER BY id');
        $stmt->execute($formId ? [$formId] : []);
        $rows = $stmt->fetchAll();
        $keys = [];
        foreach ($rows as $r) {
            foreach (array_keys(Json::object($r['data_json'])) as $k) {
                $keys[(string) $k] = true;
            }
        }
        $keys = array_keys($keys);
        $cell = static function (mixed $v): string {
            $v = (string) $v;
            return $v !== '' && strpos("=+-@\t\r", $v[0]) !== false ? "'" . $v : $v;
        };
        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array_merge(['id', 'created_at', 'form', 'page', 'read', 'email_status'], $keys), ',', '"', '');
        foreach ($rows as $r) {
            $data = Json::object($r['data_json']);
            $line = [$r['id'], $r['created_at'], $cell($r['form_id']), $cell($r['page_url']), $r['read_at'] !== null ? 'yes' : 'no', $r['notify_status']];
            foreach ($keys as $k) {
                $line[] = $cell($data[$k] ?? '');
            }
            fputcsv($out, $line, ',', '"', '');
        }
        rewind($out);
        return (string) stream_get_contents($out);
    }

    /**
     * Submissions where any field equals $subject (case-insensitive, e.g. an email address).
     *
     * @return list<array<string, mixed>>
     */
    public static function findBySubject(string $subject): array
    {
        $subject = mb_strtolower(trim($subject));
        if ($subject === '') {
            return [];
        }
        $out = [];
        foreach (Database::pdo()->query('SELECT * FROM form_submissions ORDER BY id')->fetchAll() as $r) {
            foreach (Json::object($r['data_json']) as $v) {
                if (mb_strtolower(trim((string) $v)) === $subject) {
                    $out[] = ['id' => (int) $r['id'], 'form_id' => $r['form_id'], 'page_url' => $r['page_url'], 'data' => Json::object($r['data_json']), 'created_at' => $r['created_at']];
                    break;
                }
            }
        }
        return $out;
    }
}
