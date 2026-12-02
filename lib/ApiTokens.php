<?php

declare(strict_types=1);

/**
 * Personal API tokens for scripts and integrations. Sent as "Authorization: Bearer snz_...".
 * Only a SHA-256 hash is stored; the plain token is shown once at creation. A token acts as its
 * owner, limited by its scopes, and never reaches account endpoints (password, two-factor, tokens, users).
 *
 * Scopes: read (GET), write (changes; implies read), publish (publish and deploy), admin (plugins,
 * server and deploy settings). admin does not imply the others and the owner must still be an admin.
 */
final class ApiTokens
{
    public const SCOPES = ['read', 'write', 'publish', 'admin'];
    private const PREFIX = 'snz_';
    private const TOUCH_SECONDS = 60;

    public static function ensureTable(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS api_tokens (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    token_hash TEXT NOT NULL UNIQUE,
    hint TEXT NOT NULL DEFAULT '',
    scopes TEXT NOT NULL DEFAULT 'read',
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    expires_at TEXT,
    last_used_at TEXT
)
SQL);
    }

    /** @return array{token: array<string, mixed>, secret: string} */
    public static function create(array $user, string $name, array $scopes, ?int $expiresInDays): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            Response::error('Give the token a name of 1 to 80 characters');
        }
        $scopes = array_values(array_unique(array_map('strval', $scopes)));
        if ($scopes === [] || array_diff($scopes, self::SCOPES) !== []) {
            Response::error('Choose at least one scope: ' . implode(', ', self::SCOPES));
        }
        if (in_array('admin', $scopes, true) && ($user['role'] ?? '') !== 'admin') {
            Response::error('Only admins can create admin tokens', 403);
        }
        if ($expiresInDays !== null && ($expiresInDays < 1 || $expiresInDays > 3650)) {
            Response::error('Expiry must be 1 to 3650 days');
        }
        $count = Database::pdo()->prepare('SELECT COUNT(*) FROM api_tokens WHERE user_id = ?');
        $count->execute([(int) $user['id']]);
        if ((int) $count->fetchColumn() >= 50) {
            Response::error('At most 50 tokens per user. Revoke some first.');
        }

        $secret = self::PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expires = $expiresInDays === null ? null : gmdate('Y-m-d H:i:s', time() + $expiresInDays * 86400);
        Database::pdo()->prepare(
            'INSERT INTO api_tokens (user_id, name, token_hash, hint, scopes, expires_at) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([(int) $user['id'], $name, self::hash($secret), substr($secret, 0, 8), implode(',', $scopes), $expires]);
        $id = (int) Database::pdo()->lastInsertId();

        return ['token' => self::find($id) ?? [], 'secret' => $secret];
    }

    /** @return list<array<string, mixed>> */
    public static function listFor(?int $userId): array
    {
        $sql = 'SELECT t.id, t.user_id, u.username, t.name, t.hint, t.scopes, t.created_at, t.expires_at, t.last_used_at '
            . 'FROM api_tokens t JOIN users u ON u.id = t.user_id'
            . ($userId === null ? '' : ' WHERE t.user_id = ?') . ' ORDER BY t.created_at DESC, t.id DESC';
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($userId === null ? [] : [$userId]);
        return array_map([self::class, 'present'], $stmt->fetchAll());
    }

    public static function find(int $id): ?array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT t.id, t.user_id, u.username, t.name, t.hint, t.scopes, t.created_at, t.expires_at, t.last_used_at '
            . 'FROM api_tokens t JOIN users u ON u.id = t.user_id WHERE t.id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ? self::present($row) : null;
    }

    public static function revoke(int $id): void
    {
        Database::pdo()->prepare('DELETE FROM api_tokens WHERE id = ?')->execute([$id]);
    }

    public static function revokeAllFor(int $userId): void
    {
        Database::pdo()->prepare('DELETE FROM api_tokens WHERE user_id = ?')->execute([$userId]);
    }

    /** The bearer token on this request, if any. */
    public static function bearer(): ?string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        return preg_match('/^Bearer\s+(\S+)$/i', (string) $header, $m) === 1 ? $m[1] : null;
    }

    /**
     * The token row for a plain token, or null when unknown or expired.
     * @return array{id: int, user_id: int, scopes: list<string>}|null
     */
    public static function authenticate(string $secret): ?array
    {
        if (!str_starts_with($secret, self::PREFIX)) {
            return null;
        }
        $stmt = Database::pdo()->prepare('SELECT id, user_id, scopes, expires_at, last_used_at FROM api_tokens WHERE token_hash = ?');
        $stmt->execute([self::hash($secret)]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        if ($row['expires_at'] !== null && strtotime($row['expires_at'] . ' UTC') <= time()) {
            return null;
        }
        if ($row['last_used_at'] === null || strtotime($row['last_used_at'] . ' UTC') < time() - self::TOUCH_SECONDS) {
            Database::pdo()->prepare("UPDATE api_tokens SET last_used_at = datetime('now') WHERE id = ?")->execute([(int) $row['id']]);
        }
        return ['id' => (int) $row['id'], 'user_id' => (int) $row['user_id'], 'scopes' => self::splitScopes((string) $row['scopes'])];
    }

    /** The scope a request needs, or null when only a signed-in browser session may call it. */
    public static function requiredScope(string $method, string $uri): ?string
    {
        if (preg_match('#^/api/(auth|tokens|users)(/|$)#', $uri) === 1) {
            return null;
        }
        if (preg_match('#^/api/(plugins|server)(/|$)#', $uri) === 1 || $uri === '/api/forms/settings') {
            return 'admin';
        }
        if (
            $method !== 'GET' && (
                preg_match('#^/api/publish-all(/|$)#', $uri) === 1 || $uri === '/api/deploy/run'
                || preg_match('#^/api/(pages|globals)/\d+/publish$#', $uri) === 1
            )
        ) {
            return 'publish';
        }
        // Reads that expose secrets or the whole site: the 'read' scope must not reach them.
        if (preg_match('#^/api/(backup|settings|schedule|activity)(/|$)#', $uri) === 1) {
            return 'admin';
        }
        if ($uri === '/api/deploy' || str_starts_with($uri, '/api/deploy/')) {
            return 'admin';
        }
        return in_array($method, ['GET', 'HEAD'], true) ? 'read' : 'write';
    }

    /** @param list<string> $granted */
    public static function allows(array $granted, string $needed): bool
    {
        return in_array($needed, $granted, true) || ($needed === 'read' && in_array('write', $granted, true));
    }

    private static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /** @return list<string> */
    private static function splitScopes(string $scopes): array
    {
        return array_values(array_filter(explode(',', $scopes), static fn (string $s): bool => $s !== ''));
    }

    private static function present(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['user_id'] = (int) $row['user_id'];
        $row['scopes'] = self::splitScopes((string) $row['scopes']);
        $row['expired'] = $row['expires_at'] !== null && strtotime($row['expires_at'] . ' UTC') <= time();
        return $row;
    }
}
