<?php

declare(strict_types=1);

class Auth
{
    private const SESSION_KEY = 'sneeze_user_id';
    private const PASSWORD_KEY = 'sneeze_pw_fingerprint';
    private const CSRF_KEY = 'sneeze_csrf';
    private const MAX_ATTEMPTS = 5;
    private const LOCK_MINUTES = 15;

    public static function startSession(string $installDir): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $basePath = self::cookiePath();
        session_name('SNEEZESESSID');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => $basePath,
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        session_start();

        if (!isset($_SESSION[self::CSRF_KEY])) {
            $_SESSION[self::CSRF_KEY] = bin2hex(random_bytes(32));
        }
    }

    private static function cookiePath(): string
    {
        $script = $_SERVER['SCRIPT_NAME'] ?? '/index.php';
        $dir = dirname(str_replace('\\', '/', $script));
        if ($dir === '/' || $dir === '.') {
            return '/';
        }
        return rtrim($dir, '/') . '/';
    }

    public static function csrfToken(): string
    {
        return $_SESSION[self::CSRF_KEY] ?? '';
    }

    public static function verifyCsrf(): void
    {
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['_csrf'] ?? '';
        if (!is_string($token) || $token === '' || !hash_equals(self::csrfToken(), $token)) {
            Response::error('Invalid CSRF token', 403);
        }
    }

    /** The signed-in user for this request, so repeated checks cost one query. */
    private static ?array $current = null;

    private static ?string $currentFingerprint = null;

    public static function user(): ?array
    {
        $id = $_SESSION[self::SESSION_KEY] ?? null;
        if (!$id) {
            self::$current = null;
            return null;
        }
        $known = $_SESSION[self::PASSWORD_KEY] ?? null;
        if (self::$current !== null && self::$current['id'] === (int) $id && is_string($known) && self::$currentFingerprint === $known) {
            return self::$current;
        }

        $stmt = Database::pdo()->prepare('SELECT id, username, role, created_at, password_hash FROM users WHERE id = ?');
        $stmt->execute([(int) $id]);
        $user = $stmt->fetch();
        if (!$user) {
            return null;
        }

        // A password change or reset ends every other session for that account.
        $fingerprint = self::passwordFingerprint((string) $user['password_hash']);
        $known = $_SESSION[self::PASSWORD_KEY] ?? null;
        if ($known === null) {
            $_SESSION[self::PASSWORD_KEY] = $fingerprint;
        } elseif (!is_string($known) || !hash_equals($fingerprint, $known)) {
            self::logout();
            return null;
        }

        unset($user['password_hash']);
        $user['id'] = (int) $user['id'];
        self::$current = $user;
        $stored = $_SESSION[self::PASSWORD_KEY] ?? null;
        self::$currentFingerprint = is_string($stored) ? $stored : null;
        return $user;
    }

    public static function requireAuth(): array
    {
        $user = self::user();
        if (!$user) {
            Response::error('Unauthorized', 401);
        }
        return $user;
    }

    public static function requireAdmin(): array
    {
        $user = self::requireAuth();
        if ($user['role'] !== 'admin') {
            Response::error('Forbidden', 403);
        }
        return $user;
    }

    public static function login(string $username, string $password): array
    {
        $ip = self::clientIp();
        self::checkLockout($ip);

        $stmt = Database::pdo()->prepare('SELECT * FROM users WHERE username = ? COLLATE NOCASE');
        $stmt->execute([trim($username)]);
        $row = $stmt->fetch();

        if (!$row || !password_verify($password, $row['password_hash'])) {
            self::recordFailedAttempt($ip);
            ActivityLog::record($row ? (int) $row['id'] : 0, 'login_failed', $row ? null : substr(trim($username), 0, 60), [], $ip);
            Response::error('Invalid username or password', 401);
        }

        self::clearAttempts($ip);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $_SESSION[self::SESSION_KEY] = (int) $row['id'];
        $_SESSION[self::PASSWORD_KEY] = self::passwordFingerprint((string) $row['password_hash']);
        self::$current = null;

        return [
            'id' => (int) $row['id'],
            'username' => $row['username'],
            'role' => $row['role'],
        ];
    }

    public static function logout(): void
    {
        unset($_SESSION[self::SESSION_KEY], $_SESSION[self::PASSWORD_KEY]);
        self::$current = null;
    }

    /**
     * Reject a username or password createUser() would refuse, without writing anything.
     */
    public static function assertNewAccount(string $username, string $password): void
    {
        self::assertUsername($username);
        self::assertPasswordPolicy($password);
    }

    public static function createUser(string $username, string $password, string $role = 'editor'): array
    {
        $username = trim($username);
        self::assertNewAccount($username, $password);
        if (!in_array($role, ['admin', 'editor'], true)) {
            Response::error('Invalid role');
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = Database::pdo()->prepare(
            'INSERT INTO users (username, password_hash, role) VALUES (?, ?, ?)'
        );
        try {
            $stmt->execute([$username, $hash, $role]);
        } catch (PDOException $e) {
            Response::error('Username already exists', 409);
        }

        return [
            'id' => (int) Database::pdo()->lastInsertId(),
            'username' => $username,
            'role' => $role,
        ];
    }

    /** 1 to 64 characters, no control characters. Surrounding spaces are trimmed. */
    private static function assertUsername(string $username): void
    {
        $username = trim($username);
        if ($username === '') {
            Response::error('Username is required');
        }
        if (mb_strlen($username) > 64 || preg_match('/[\x00-\x1F\x7F]/', $username) === 1) {
            Response::error('Username must be at most 64 characters, without control characters');
        }
    }

    /**
     * Change the signed-in user's own password. The current password is
     * required, and wrong guesses count toward the same per-IP lockout as login.
     */
    public static function changePassword(int $userId, string $currentPassword, string $newPassword): array
    {
        $ip = self::clientIp();
        self::checkLockout($ip);

        $row = self::userRow($userId);
        if (!$row) {
            Response::error('Not found', 404);
        }
        if ($currentPassword === '' || !password_verify($currentPassword, $row['password_hash'])) {
            self::recordFailedAttempt($ip);
            Response::error('Current password is incorrect', 403);
        }
        self::clearAttempts($ip);
        self::assertPasswordPolicy($newPassword);
        if (password_verify($newPassword, $row['password_hash'])) {
            Response::error('New password must be different from the current one');
        }

        $hash = self::storePassword($userId, $newPassword);
        self::$current = null;
        if (($_SESSION[self::SESSION_KEY] ?? null) === $userId) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            $_SESSION[self::PASSWORD_KEY] = self::passwordFingerprint($hash);
        }

        return ['id' => (int) $row['id'], 'username' => $row['username'], 'role' => $row['role']];
    }

    /**
     * Admin reset of another user's password. Signs that user out everywhere.
     * Admins change their own password with changePassword() instead.
     */
    public static function resetPassword(int $actorId, int $userId, string $newPassword): array
    {
        if ($actorId === $userId) {
            Response::error('Use Change password to change your own password');
        }
        $row = self::userRow($userId);
        if (!$row) {
            Response::error('Not found', 404);
        }
        self::assertPasswordPolicy($newPassword);
        self::storePassword($userId, $newPassword);

        return ['id' => (int) $row['id'], 'username' => $row['username'], 'role' => $row['role']];
    }

    private static function assertPasswordPolicy(string $password): void
    {
        if (strlen($password) < 8) {
            Response::error('Password must be at least 8 characters');
        }
        if (strlen($password) > 1024) {
            Response::error('Password is too long');
        }
    }

    private static function userRow(int $userId): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT id, username, role, password_hash FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    private static function storePassword(int $userId, string $password): string
    {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        Database::pdo()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$hash, $userId]);
        self::$current = null;
        return $hash;
    }

    private static function passwordFingerprint(string $hash): string
    {
        return hash('sha256', $hash);
    }

    /**
     * @param array<string, mixed> $details Optional facts for the activity log (before/after values, counts).
     */
    public static function audit(int $userId, string $action, ?string $targetPath = null, array $details = []): void
    {
        ActivityLog::record($userId, $action, $targetPath, $details, self::clientIp());
    }

    private static function clientIp(): string
    {
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }

    private static function checkLockout(string $ip): void
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM login_attempts WHERE ip = ?');
        $stmt->execute([$ip]);
        $row = $stmt->fetch();
        if ($row && $row['locked_until'] && strtotime($row['locked_until']) > time()) {
            Response::error('Too many login attempts. Try again later.', 429);
        }
    }

    private static function recordFailedAttempt(string $ip): void
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM login_attempts WHERE ip = ?');
        $stmt->execute([$ip]);
        $row = $stmt->fetch();

        if ($row) {
            $attempts = (int) $row['attempts'] + 1;
            $locked = null;
            if ($attempts >= self::MAX_ATTEMPTS) {
                $locked = date('Y-m-d H:i:s', time() + self::LOCK_MINUTES * 60);
                $attempts = 0;
            }
            $upd = $pdo->prepare('UPDATE login_attempts SET attempts = ?, locked_until = ? WHERE ip = ?');
            $upd->execute([$attempts, $locked, $ip]);
        } else {
            $ins = $pdo->prepare('INSERT INTO login_attempts (ip, attempts) VALUES (?, 1)');
            $ins->execute([$ip]);
        }
    }

    private static function clearAttempts(string $ip): void
    {
        $stmt = Database::pdo()->prepare('DELETE FROM login_attempts WHERE ip = ?');
        $stmt->execute([$ip]);
    }

    public static function userCount(): int
    {
        return (int) Database::pdo()->query('SELECT COUNT(*) FROM users')->fetchColumn();
    }
}
