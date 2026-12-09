<?php

declare(strict_types=1);

/**
 * Password reset by one-time link.
 *
 * Two ways in, both ending at the same /reset page:
 *  - A person who forgot their password asks for a link by username or email address. If the address is on
 *    file, the link is emailed to it (only to the address on file, and only to the origin recorded when an
 *    admin last signed in, so a forged Host header cannot point the link at another site). The answer to the
 *    request is always the same, so it does not reveal which names or addresses exist.
 *  - An admin generates a link for someone from the Users panel and hands it over. This is the way when the
 *    server cannot send mail.
 *
 * Only a SHA-256 of the token is stored. A link works once, for one hour. A new link for the same person
 * replaces older ones. Using it ends every session and API token of that person and never skips two-factor
 * sign-in. Requests are limited per IP address.
 */
final class PasswordReset
{
    public const LIFETIME_SECONDS = 3600;
    public const MAX_REQUESTS_PER_HOUR = 5;

    public static function ensureTable(PDO $pdo): void
    {
        $have = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name');
        if (!in_array('email', $have, true)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN email TEXT NOT NULL DEFAULT ''");
        }
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS password_resets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER REFERENCES users(id) ON DELETE CASCADE,
    token_hash TEXT NOT NULL,
    ip TEXT NOT NULL DEFAULT '',
    created_by INTEGER,
    created_at TEXT NOT NULL,
    expires_at TEXT NOT NULL,
    used_at TEXT
)
SQL);
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_password_resets_hash ON password_resets(token_hash)');
    }

    /** @return string the address, trimmed and lower-cased; '' for none */
    public static function cleanEmail(string $email): string
    {
        $email = strtolower(trim($email));
        if ($email === '') {
            return '';
        }
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false || preg_match('/[\r\n,;<>]/', $email)) {
            Response::error('That is not a valid email address');
        }
        return $email;
    }

    /**
     * Someone asked for a link. Never says whether anything was found.
     *
     * @return array{sent: bool} whether any mail was handed to the mail system (for tests and logs only)
     */
    public static function request(string $identifier, string $ip): array
    {
        $pdo = Database::pdo();
        self::purge($pdo);
        $recent = $pdo->prepare('SELECT COUNT(*) FROM password_resets WHERE ip = ? AND created_at >= ?');
        $recent->execute([$ip, date('Y-m-d H:i:s', time() - 3600)]);
        if ((int) $recent->fetchColumn() >= self::MAX_REQUESTS_PER_HOUR) {
            Response::error('Too many requests. Try again later.', 429);
        }
        // Every request leaves a row, found or not, so the limit counts guesses as well.
        $note = $pdo->prepare('INSERT INTO password_resets (user_id, token_hash, ip, created_at, expires_at) VALUES (NULL, ?, ?, ?, ?)');
        $note->execute([hash('sha256', bin2hex(random_bytes(16))), $ip, date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);

        $identifier = trim($identifier);
        $sent = false;
        $origin = (string) Config::get(ConfigKeys::ADMIN_ORIGIN, '');
        if ($identifier !== '' && strlen($identifier) <= 254 && $origin !== '') {
            $stmt = $pdo->prepare("SELECT id, username, email FROM users WHERE email <> '' AND (username = ? COLLATE NOCASE OR email = ?)");
            $stmt->execute([$identifier, strtolower($identifier)]);
            foreach ($stmt->fetchAll() as $row) {
                $token = self::issue((int) $row['id'], null, $ip);
                $link = $origin . Config::routeUrl('reset') . '?token=' . $token;
                $site = (string) Config::get(ConfigKeys::SITE_TITLE, 'Sneeze');
                $text = "Hello {$row['username']},\n\nSomeone asked to reset the password for your account on {$site}. "
                    . "If that was you, open this link within one hour:\n\n{$link}\n\n"
                    . "The link works once. If you did not ask for it, ignore this message; your password has not changed.\n";
                $sent = Mailer::sendSystem((string) $row['email'], 'Reset your password', $text) || $sent;
            }
        }
        return ['sent' => $sent];
    }

    /**
     * An admin makes a link for someone.
     *
     * @return array{url: string, expires_at: string}
     */
    public static function generate(int $actorId, int $userId): array
    {
        $stmt = Database::pdo()->prepare('SELECT id FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        if (!$stmt->fetchColumn()) {
            Response::error('Not found', 404);
        }
        $token = self::issue($userId, $actorId, '');
        return [
            'url' => (Config::sneezeOrigin() ?: (string) Config::get(ConfigKeys::ADMIN_ORIGIN, '')) . Config::routeUrl('reset') . '?token=' . $token,
            'expires_at' => date('Y-m-d H:i:s', time() + self::LIFETIME_SECONDS),
        ];
    }

    /** Whether a token is still good, and for whom (the username, to show on the page). */
    public static function check(string $token): ?string
    {
        $row = self::find($token);
        if ($row === null) {
            return null;
        }
        $stmt = Database::pdo()->prepare('SELECT username FROM users WHERE id = ?');
        $stmt->execute([(int) $row['user_id']]);
        $name = $stmt->fetchColumn();
        return is_string($name) ? $name : null;
    }

    /**
     * Set the new password and use the link up.
     *
     * @return array{id: int, username: string}
     */
    public static function complete(string $token, string $newPassword): array
    {
        $row = self::find($token);
        if ($row === null) {
            Response::error('This link has expired or was already used. Ask for a new one.', 400);
        }
        $user = Auth::completeReset((int) $row['user_id'], $newPassword);
        $pdo = Database::pdo();
        $pdo->prepare('UPDATE password_resets SET used_at = ? WHERE user_id = ?')->execute([date('Y-m-d H:i:s'), (int) $row['user_id']]);
        return $user;
    }

    private static function issue(int $userId, ?int $createdBy, string $ip): string
    {
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM password_resets WHERE user_id = ? AND used_at IS NULL')->execute([$userId]);
        $token = bin2hex(random_bytes(32));
        $pdo->prepare('INSERT INTO password_resets (user_id, token_hash, ip, created_by, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([
                $userId,
                hash('sha256', $token),
                $ip,
                $createdBy,
                date('Y-m-d H:i:s'),
                date('Y-m-d H:i:s', time() + self::LIFETIME_SECONDS),
            ]);
        return $token;
    }

    /** @return array<string, mixed>|null */
    private static function find(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }
        $stmt = Database::pdo()->prepare('SELECT * FROM password_resets WHERE token_hash = ? AND user_id IS NOT NULL AND used_at IS NULL AND expires_at > ?');
        $stmt->execute([hash('sha256', $token), date('Y-m-d H:i:s')]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    private static function purge(PDO $pdo): void
    {
        $pdo->prepare('DELETE FROM password_resets WHERE created_at < ?')->execute([date('Y-m-d H:i:s', time() - 86400)]);
    }
}
