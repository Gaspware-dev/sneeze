<?php

declare(strict_types=1);

class Auth
{
    private const SESSION_KEY = 'sneeze_user_id';
    private const PASSWORD_KEY = 'sneeze_pw_fingerprint';
    private const CSRF_KEY = 'sneeze_csrf';
    private const PENDING_KEY = 'sneeze_2fa_pending';
    private const PENDING_SECONDS = 300;
    private const PENDING_TRIES = 5;
    private const MAX_ATTEMPTS = 5;
    /** Failed passwords for one username, from any address, before that username waits. */
    private const MAX_USER_ATTEMPTS = 10;
    private const LOCK_MINUTES = 15;

    public static function startSession(string $installDir): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $basePath = self::cookiePath();
        // Never accept a session id the server did not issue, and never read one from a URL.
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        session_name('SNEEZESESSID');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => $basePath,
            'secure' => self::isHttps(),
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        session_start();

        if (!isset($_SESSION[self::CSRF_KEY])) {
            $_SESSION[self::CSRF_KEY] = bin2hex(random_bytes(32));
        }
    }

    /** HTTPS directly, or behind a proxy that says so. A spoofed header only makes the cookie stricter. */
    private static function isHttps(): bool
    {
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            return true;
        }
        return strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    private static function cookiePath(): string
    {
        $dir = Config::scriptDir('/index.php');
        if ($dir === '/' || $dir === '.' || $dir === '') {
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
        // A bearer token is not sent by the browser on its own, so there is nothing to forge.
        if (self::$token !== null) {
            return;
        }
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['_csrf'] ?? '';
        if (!is_string($token) || $token === '' || !hash_equals(self::csrfToken(), $token)) {
            Response::error('Invalid CSRF token', 403);
        }
    }

    /** The signed-in user for this request, so repeated checks cost one query. */
    private static ?array $current = null;

    private static ?string $currentFingerprint = null;

    /** The API token behind this request, when it was signed in with one. */
    private static ?array $token = null;

    public static function user(): ?array
    {
        $bearer = ApiTokens::bearer();
        if ($bearer !== null) {
            return self::tokenUser($bearer);
        }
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

    /** @return array<string, mixed>|null */
    private static function tokenUser(string $secret): ?array
    {
        if (self::$token !== null && self::$current !== null && self::$token['secret'] === $secret) {
            return self::$current;
        }
        $found = ApiTokens::authenticate($secret);
        if ($found === null) {
            return null;
        }
        $row = self::userRow($found['user_id']);
        if (!$row) {
            return null;
        }
        $user = [
            'id' => (int) $row['id'],
            'username' => $row['username'],
            'role' => $row['role'],
            'created_at' => $row['created_at'] ?? '',
        ];
        self::$token = ['id' => $found['id'], 'scopes' => $found['scopes'], 'secret' => $secret];
        self::$current = $user;
        return $user;
    }

    public static function viaToken(): bool
    {
        return self::$token !== null;
    }

    /** Scopes of the request's API token, or null for a browser session. */
    public static function tokenScopes(): ?array
    {
        return self::$token['scopes'] ?? null;
    }

    /** Refuse an API token on endpoints a browser session must handle (account security). */
    public static function requireSession(): void
    {
        if (self::$token !== null) {
            Response::error('Not available to API tokens. Sign in to the studio.', 403);
        }
    }

    /** Refuse an API token that lacks the scope this request needs. */
    public static function enforceScope(string $method, string $uri): void
    {
        if (self::$token === null) {
            return;
        }
        $needed = ApiTokens::requiredScope($method, $uri);
        if ($needed === null) {
            self::requireSession();
        }
        if (!ApiTokens::allows(self::$token['scopes'], (string) $needed)) {
            Response::error("This API token needs the '{$needed}' scope for that.", 403);
        }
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
        // Guessing one account from many addresses ends in a wait for that name, whatever the address.
        $userKey = 'user:' . substr(strtolower(trim($username)), 0, 80);
        self::checkLockout($userKey);

        $stmt = Database::pdo()->prepare('SELECT * FROM users WHERE username = ? COLLATE NOCASE');
        $stmt->execute([trim($username)]);
        $row = $stmt->fetch();

        // Hash against a dummy when the user is unknown, so response time does not reveal which usernames exist.
        $hash = $row ? (string) $row['password_hash'] : self::dummyHash();
        if (!password_verify($password, $hash) || !$row) {
            self::recordFailedAttempt($ip);
            self::recordFailedAttempt($userKey, self::MAX_USER_ATTEMPTS);
            ActivityLog::record($row ? (int) $row['id'] : 0, 'login_failed', $row ? null : substr(trim($username), 0, 60), [], $ip);
            Response::error('Invalid username or password', 401);
        }

        if (!empty($row['totp_enabled_at'])) {
            // Password alone is not enough: park the sign-in until a code is given. Failed
            // attempts are not cleared yet, so guessing codes still runs into the IP lockout.
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            $_SESSION[self::PENDING_KEY] = ['id' => (int) $row['id'], 'at' => time(), 'tries' => 0];
            return ['two_factor' => true];
        }

        self::clearAttempts($ip);
        self::clearAttempts($userKey);
        return self::establishSession($row);
    }

    private static function establishSession(array $row): array
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        unset($_SESSION[self::PENDING_KEY]);
        $_SESSION[self::SESSION_KEY] = (int) $row['id'];
        $_SESSION[self::PASSWORD_KEY] = self::passwordFingerprint((string) $row['password_hash']);
        self::$current = null;

        return [
            'id' => (int) $row['id'],
            'username' => $row['username'],
            'role' => $row['role'],
        ];
    }

    /** Second step of a two-factor sign-in: an authenticator code or a recovery code. */
    public static function completeTwoFactor(string $code): array
    {
        $ip = self::clientIp();
        self::checkLockout($ip);

        $pending = $_SESSION[self::PENDING_KEY] ?? null;
        if (!is_array($pending) || time() - (int) $pending['at'] > self::PENDING_SECONDS) {
            unset($_SESSION[self::PENDING_KEY]);
            Response::error('Sign in with your password first', 401);
        }
        $row = self::userRow((int) $pending['id']);
        if (!$row || empty($row['totp_enabled_at'])) {
            unset($_SESSION[self::PENDING_KEY]);
            Response::error('Sign in with your password first', 401);
        }
        if (!self::checkSecondFactor($row, $code)) {
            self::recordFailedAttempt($ip);
            $pending['tries'] = (int) $pending['tries'] + 1;
            if ($pending['tries'] >= self::PENDING_TRIES) {
                unset($_SESSION[self::PENDING_KEY]);
                Response::error('Too many wrong codes. Sign in again.', 401);
            }
            $_SESSION[self::PENDING_KEY] = $pending;
            Response::error('Invalid code', 401);
        }
        self::clearAttempts($ip);
        return self::establishSession($row);
    }

    /**
     * Accepts an authenticator code (once per time step) or an unused recovery code, which is
     * burned on use.
     */
    private static function checkSecondFactor(array $row, string $code): bool
    {
        $pdo = Database::pdo();
        if (TwoFactor::looksLikeRecoveryCode($code)) {
            $stmt = $pdo->prepare('UPDATE recovery_codes SET used_at = datetime(\'now\') WHERE user_id = ? AND code_hash = ? AND used_at IS NULL');
            $stmt->execute([(int) $row['id'], TwoFactor::hashRecoveryCode($code)]);
            return $stmt->rowCount() === 1;
        }
        $secret = TwoFactor::open($row['totp_secret'] ?? null);
        if ($secret === '') {
            return false;
        }
        $step = TwoFactor::matchStep($secret, $code);
        if ($step === null) {
            return false;
        }
        $stmt = $pdo->prepare('UPDATE users SET totp_last_step = ? WHERE id = ? AND totp_last_step < ?');
        $stmt->execute([$step, (int) $row['id'], $step]);
        return $stmt->rowCount() === 1;
    }

    /** @return array{enabled: bool, enabled_at: ?string, recovery_remaining: int} */
    public static function twoFactorStatus(int $userId): array
    {
        $row = self::userRow($userId);
        $left = Database::pdo()->prepare('SELECT COUNT(*) FROM recovery_codes WHERE user_id = ? AND used_at IS NULL');
        $left->execute([$userId]);
        return [
            'enabled' => !empty($row['totp_enabled_at']),
            'enabled_at' => $row['totp_enabled_at'] ?? null,
            'recovery_remaining' => (int) $left->fetchColumn(),
        ];
    }

    private static function requirePassword(int $userId, string $password): array
    {
        $ip = self::clientIp();
        self::checkLockout($ip);
        $row = self::userRow($userId);
        if (!$row) {
            Response::error('Not found', 404);
        }
        if ($password === '' || !password_verify($password, $row['password_hash'])) {
            self::recordFailedAttempt($ip);
            Response::error('Password is incorrect', 403);
        }
        self::clearAttempts($ip);
        return $row;
    }

    /** Start enrolment: make a secret that only counts once a code from it is confirmed. */
    public static function beginTwoFactor(int $userId, string $password, string $issuer): array
    {
        $row = self::requirePassword($userId, $password);
        if (!empty($row['totp_enabled_at'])) {
            Response::error('Two-factor login is already on');
        }
        try {
            $secret = TwoFactor::newSecret();
            $sealed = TwoFactor::seal($secret);
        } catch (DeployException $e) {
            Response::error($e->getMessage(), 500);
        }
        Database::pdo()->prepare('UPDATE users SET totp_pending = ? WHERE id = ?')->execute([$sealed, $userId]);
        return ['secret' => $secret, 'uri' => TwoFactor::uri($secret, (string) $row['username'], $issuer)];
    }

    /** @return list<string> the recovery codes, shown once */
    public static function enableTwoFactor(int $userId, string $code): array
    {
        $ip = self::clientIp();
        self::checkLockout($ip);
        $row = self::userRow($userId);
        $secret = $row ? TwoFactor::open($row['totp_pending'] ?? null) : '';
        if ($secret === '') {
            Response::error('Start setup first');
        }
        $step = TwoFactor::matchStep($secret, $code);
        if ($step === null) {
            self::recordFailedAttempt($ip);
            Response::error('That code did not match. Check the clock on your device and try again.');
        }
        self::clearAttempts($ip);
        $pdo = Database::pdo();
        $pdo->prepare(
            "UPDATE users SET totp_secret = totp_pending, totp_pending = NULL, totp_enabled_at = datetime('now'), totp_last_step = ? WHERE id = ?"
        )->execute([$step, $userId]);
        return self::newRecoveryCodes($userId);
    }

    /** @return list<string> */
    private static function newRecoveryCodes(int $userId): array
    {
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM recovery_codes WHERE user_id = ?')->execute([$userId]);
        $codes = TwoFactor::generateRecoveryCodes();
        $ins = $pdo->prepare('INSERT INTO recovery_codes (user_id, code_hash) VALUES (?, ?)');
        foreach ($codes as $code) {
            $ins->execute([$userId, TwoFactor::hashRecoveryCode($code)]);
        }
        return $codes;
    }

    /** New recovery codes; needs the password and a current code. Old codes stop working. */
    public static function regenerateRecoveryCodes(int $userId, string $password, string $code): array
    {
        $row = self::requirePassword($userId, $password);
        if (empty($row['totp_enabled_at']) || !self::checkSecondFactor($row, $code)) {
            self::recordFailedAttempt(self::clientIp());
            Response::error('Invalid code', 403);
        }
        return self::newRecoveryCodes($userId);
    }

    public static function disableTwoFactor(int $userId, string $password, string $code): void
    {
        $row = self::requirePassword($userId, $password);
        if (empty($row['totp_enabled_at'])) {
            Response::error('Two-factor login is not on');
        }
        if (!self::checkSecondFactor($row, $code)) {
            self::recordFailedAttempt(self::clientIp());
            Response::error('Invalid code', 403);
        }
        self::clearTwoFactor($userId);
    }

    /** Admin reset for a user who lost their device and recovery codes. */
    public static function resetTwoFactor(int $actorId, int $userId): array
    {
        if ($actorId === $userId) {
            Response::error('Turn off two-factor login from your own account settings instead');
        }
        $row = self::userRow($userId);
        if (!$row) {
            Response::error('Not found', 404);
        }
        self::clearTwoFactor($userId);
        return ['id' => (int) $row['id'], 'username' => $row['username'], 'role' => $row['role']];
    }

    private static function clearTwoFactor(int $userId): void
    {
        $pdo = Database::pdo();
        $pdo->prepare(
            'UPDATE users SET totp_secret = NULL, totp_pending = NULL, totp_enabled_at = NULL, totp_last_step = 0 WHERE id = ?'
        )->execute([$userId]);
        $pdo->prepare('DELETE FROM recovery_codes WHERE user_id = ?')->execute([$userId]);
    }

    public static function logout(): void
    {
        unset($_SESSION[self::SESSION_KEY], $_SESSION[self::PASSWORD_KEY], $_SESSION[self::PENDING_KEY]);
        self::$current = null;
        if (session_status() === PHP_SESSION_ACTIVE) {
            // A new id and CSRF token, so nothing captured before sign-out stays usable.
            session_regenerate_id(true);
            $_SESSION[self::CSRF_KEY] = bin2hex(random_bytes(32));
        }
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
        ApiTokens::revokeAllFor($userId);

        return ['id' => (int) $row['id'], 'username' => $row['username'], 'role' => $row['role']];
    }

    /**
     * Finish a password reset by link: new password, every API token revoked. Sessions end by themselves
     * because they carry a fingerprint of the old hash. Two-factor sign-in still applies afterwards.
     *
     * @return array{id: int, username: string}
     */
    public static function completeReset(int $userId, string $newPassword): array
    {
        $row = self::userRow($userId);
        if (!$row) {
            Response::error('Not found', 404);
        }
        self::assertPasswordPolicy($newPassword);
        self::storePassword($userId, $newPassword);
        ApiTokens::revokeAllFor($userId);
        self::clearAttempts(self::clientIp());
        return ['id' => (int) $row['id'], 'username' => (string) $row['username']];
    }

    /** The address a person gave for password resets ('' for none). */
    public static function email(int $userId): string
    {
        $stmt = Database::pdo()->prepare('SELECT email FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        return (string) ($stmt->fetchColumn() ?: '');
    }

    public static function setEmail(int $userId, string $email): string
    {
        $email = PasswordReset::cleanEmail($email);
        Database::pdo()->prepare('UPDATE users SET email = ? WHERE id = ?')->execute([$email, $userId]);
        return $email;
    }

    /** Error 403 unless the signed-in user has the permission (admins always do). */
    public static function requirePermission(string $permission): array
    {
        $user = self::requireAuth();
        if (!UserPermissions::can((int) $user['id'], $permission)) {
            Response::error('You do not have permission to do this', 403);
        }
        return $user;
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
        $stmt = Database::pdo()->prepare('SELECT id, username, role, created_at, password_hash, totp_secret, totp_pending, totp_enabled_at FROM users WHERE id = ?');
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

    private static function dummyHash(): string
    {
        static $hash = null;
        return $hash ??= password_hash('sneeze-dummy-password', PASSWORD_DEFAULT);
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
        return ClientIp::get();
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

    private static function recordFailedAttempt(string $ip, int $max = self::MAX_ATTEMPTS): void
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM login_attempts WHERE ip = ?');
        $stmt->execute([$ip]);
        $row = $stmt->fetch();

        if ($row) {
            $attempts = (int) $row['attempts'] + 1;
            $locked = null;
            if ($attempts >= $max) {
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
