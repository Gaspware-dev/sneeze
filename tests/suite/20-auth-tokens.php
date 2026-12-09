<?php

declare(strict_types=1);

// Suite file (lines 1004-1225 of the former tests/run.php). Shares globals and database state with the files before it;
// with --only, the runner replays earlier files silently to rebuild this state.

// Password change (self, current password required) and admin reset.
$pwAdmin = Auth::createUser('pw-admin', 'admin-pass-1', 'admin');
$pwEditor = Auth::createUser('pw-editor', 'editor-pass-1', 'editor');
$_SESSION = [];
Auth::login('pw-admin', 'admin-pass-1');
$pwMe = Auth::user();
expect('auth user is signed-in admin', $pwMe['username'] ?? null, 'pw-admin');
expect('auth user hides password hash', array_key_exists('password_hash', $pwMe ?? []), false);
$otherAdminSession = $_SESSION;
expectRejected(
    'change password needs current password',
    $installDir,
    'Auth::changePassword(' . $pwAdmin['id'] . ", 'wrong-pass', 'admin-pass-2');",
    'Current password is incorrect'
);
expectRejected(
    'change password enforces length',
    $installDir,
    'Auth::changePassword(' . $pwAdmin['id'] . ", 'admin-pass-1', 'short');",
    'at least 8 characters'
);
expectRejected(
    'change password rejects same password',
    $installDir,
    'Auth::changePassword(' . $pwAdmin['id'] . ", 'admin-pass-1', 'admin-pass-1');",
    'must be different'
);
Database::pdo()->exec('DELETE FROM login_attempts');
Auth::changePassword((int) $pwAdmin['id'], 'admin-pass-1', 'admin-pass-2');
$pwHash = static function (int $id): string {
    $stmt = Database::pdo()->prepare('SELECT password_hash FROM users WHERE id = ?');
    $stmt->execute([$id]);
    return (string) $stmt->fetchColumn();
};
expect('change password stores new hash', password_verify('admin-pass-2', $pwHash((int) $pwAdmin['id'])), true);
expect('change password drops old hash', password_verify('admin-pass-1', $pwHash((int) $pwAdmin['id'])), false);
expect('change password keeps own session', Auth::user()['username'] ?? null, 'pw-admin');
$currentAdminSession = $_SESSION;
$_SESSION = $otherAdminSession;
expect('change password ends other sessions', Auth::user(), null);
expect('ended session is cleared', isset($_SESSION['sneeze_user_id']), false);
$_SESSION = $currentAdminSession;

expectRejected(
    'reset password refuses own account',
    $installDir,
    'Auth::resetPassword(' . $pwAdmin['id'] . ', ' . $pwAdmin['id'] . ", 'whatever-123');",
    'Use Change password'
);
expectRejected(
    'reset password unknown user',
    $installDir,
    'Auth::resetPassword(' . $pwAdmin['id'] . ", 999999, 'whatever-123');",
    'Not found'
);
expectRejected(
    'reset password enforces length',
    $installDir,
    'Auth::resetPassword(' . $pwAdmin['id'] . ', ' . $pwEditor['id'] . ", 'short');",
    'at least 8 characters'
);
$_SESSION = [];
Auth::login('pw-editor', 'editor-pass-1');
$editorSession = $_SESSION;
$_SESSION = $currentAdminSession;
$resetTarget = Auth::resetPassword((int) $pwAdmin['id'], (int) $pwEditor['id'], 'editor-pass-2');
expect('reset password returns target', $resetTarget['username'], 'pw-editor');
expect('reset password stores new hash', password_verify('editor-pass-2', $pwHash((int) $pwEditor['id'])), true);
expect('reset password keeps admin session', Auth::user()['username'] ?? null, 'pw-admin');
$_SESSION = $editorSession;
expect('reset password signs target out', Auth::user(), null);
Auth::login('pw-editor', 'editor-pass-2');
expect('reset password allows new login', Auth::user()['username'] ?? null, 'pw-editor');
$_SESSION = [];
Database::pdo()->exec('DELETE FROM login_attempts');

// Mutating account routes refuse a request without the CSRF token; resetting a password also needs an admin.
Auth::login('pw-editor', 'editor-pass-2');
unset($_SERVER['HTTP_X_CSRF_TOKEN']);
$pwResetRoute = '/api/users/' . (int) Auth::user()['id'] . '/password';
foreach (['change_password' => '/api/auth/password', 'reset_password' => $pwResetRoute] as $action => $route) {
    expect("password route {$action} checks csrf", apiError('POST', $route), [403, 'Invalid CSRF token']);
}
$_SERVER['HTTP_X_CSRF_TOKEN'] = Auth::csrfToken();
expect('reset password route requires admin', apiError('POST', $pwResetRoute)[0], 403);
unset($_SERVER['HTTP_X_CSRF_TOKEN']);
$_SESSION = [];
Database::pdo()->exec('DELETE FROM login_attempts');
// source-check: the audit trail names are not observable without a full request
$apiSource = apiSource();
foreach (["'/api/auth/password'" => 'change_password', "'/api/users/{id:int}/password'" => 'reset_password'] as $route => $action) {
    $start = strpos($apiSource, $route);
    $chunk = $start === false ? '' : substr($apiSource, $start, 700);
    expectContains("password route {$action} is audited", $chunk, "'{$action}'");
}

// --- Two-factor login and API tokens ---
expect('totp rfc6238 vector', TwoFactor::code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', intdiv(59, 30)), '287082');
expect('totp rfc6238 vector 2', TwoFactor::code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', intdiv(1111111109, 30)), '081804');
expect('base32 roundtrip', TwoFactor::base32Decode(TwoFactor::base32Encode("hello\x00\xff")), "hello\x00\xff");
expect('totp accepts drift of one step', TwoFactor::matchStep('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', '287082', 59 + 30), 1);
expect('totp refuses two steps of drift', TwoFactor::matchStep('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', '287082', 59 + 90), null);
expect('totp refuses non-numeric', TwoFactor::matchStep('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 'abcdef', 59), null);

Database::pdo()->exec('DELETE FROM login_attempts');
$tfUser = Auth::createUser('tf-user', 'tf-pass-123', 'editor');
$tfAdmin = Auth::createUser('tf-admin', 'tf-admin-123', 'admin');
$_SESSION = [];
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$begin = Auth::beginTwoFactor((int) $tfUser['id'], 'tf-pass-123', 'Test Site');
expect('2fa setup returns a secret', strlen($begin['secret']), 32);
expectContains('2fa setup returns an otpauth uri', $begin['uri'], 'otpauth://totp/Test%20Site%3Atf-user?secret=' . $begin['secret']);
$rawSecret = (string) Database::pdo()->query("SELECT totp_pending FROM users WHERE username = 'tf-user'")->fetchColumn();
expect('2fa secret is not stored in plain text', str_contains($rawSecret, $begin['secret']), false);
$stepNow = intdiv(time(), 30);
$recovery = Auth::enableTwoFactor((int) $tfUser['id'], TwoFactor::code($begin['secret'], $stepNow));
expect('2fa enable returns recovery codes', count($recovery), 10);
expect('2fa status on', Auth::twoFactorStatus((int) $tfUser['id'])['enabled'], true);
$hashes = Database::pdo()->query('SELECT code_hash FROM recovery_codes')->fetchAll(PDO::FETCH_COLUMN);
expect('recovery codes are hashed at rest', in_array($recovery[0], $hashes, true), false);

$_SESSION = [];
$step1 = Auth::login('tf-user', 'tf-pass-123');
expect('login with 2fa asks for a code', $step1, ['two_factor' => true]);
expect('login with 2fa gives no session yet', Auth::user(), null);
// Same time step as the one used to enable: replay must be refused, so use the next step's code.
$next = TwoFactor::code($begin['secret'], $stepNow + 1);
$done = Auth::completeTwoFactor($next);
expect('2fa code completes sign-in', $done['username'], 'tf-user');
expect('2fa sign-in gives a session', Auth::user()['username'] ?? null, 'tf-user');

$pendingFor = static fn (int $id): string => '$_SESSION = ["sneeze_2fa_pending" => ["id" => ' . $id . ', "at" => time(), "tries" => 0]];';
expectRejected('2fa code cannot be replayed', $installDir, $pendingFor((int) $tfUser['id']) . 'Auth::completeTwoFactor(' . var_export($next, true) . ');', 'Invalid code');
expectRejected('wrong 2fa code is refused', $installDir, $pendingFor((int) $tfUser['id']) . 'Auth::completeTwoFactor("000000");', 'Invalid code');
$_SESSION = [];
Auth::login('tf-user', 'tf-pass-123');
Auth::completeTwoFactor($recovery[0]);
expect('recovery code signs in', Auth::user()['username'] ?? null, 'tf-user');
expect('recovery code is used up', Auth::twoFactorStatus((int) $tfUser['id'])['recovery_remaining'], 9);
expectRejected('used recovery code is refused', $installDir, $pendingFor((int) $tfUser['id']) . 'Auth::completeTwoFactor(' . var_export($recovery[0], true) . ');', 'Invalid code');
expectRejected('completing 2fa needs a pending sign-in', $installDir, 'Auth::completeTwoFactor("123456");', 'Sign in with your password first');
Database::pdo()->exec('DELETE FROM login_attempts');

$newCodes = Auth::regenerateRecoveryCodes((int) $tfUser['id'], 'tf-pass-123', $recovery[1]);
expect('regenerated recovery codes', count($newCodes), 10);
expect('old recovery codes stop working', Auth::twoFactorStatus((int) $tfUser['id'])['recovery_remaining'], 10);
$oldMatch = Database::pdo()->prepare('SELECT COUNT(*) FROM recovery_codes WHERE code_hash = ?');
$oldMatch->execute([TwoFactor::hashRecoveryCode($recovery[2])]);
$oldCount = (int) $oldMatch->fetchColumn();
$oldMatch->closeCursor();
expect("old recovery code is gone", $oldCount, 0);

expectRejected('admin cannot reset own 2fa', $installDir, 'Auth::resetTwoFactor(' . $tfUser['id'] . ', ' . $tfUser['id'] . ');', 'own account settings');
Auth::resetTwoFactor((int) $tfAdmin['id'], (int) $tfUser['id']);
expect('admin reset turns 2fa off', Auth::twoFactorStatus((int) $tfUser['id']), ['enabled' => false, 'enabled_at' => null, 'recovery_remaining' => 0]);
$_SESSION = [];
expect('login without 2fa after reset', Auth::login('tf-user', 'tf-pass-123')['username'], 'tf-user');

// API tokens
$_SESSION = [];
$made = ApiTokens::create($tfUser, 'ci script', ['write'], 30);
expect('token has prefix', str_starts_with($made['secret'], 'snz_'), true);
expect('token not stored in plain text', (int) Database::pdo()->query("SELECT COUNT(*) FROM api_tokens WHERE token_hash = '" . $made['secret'] . "'")->fetchColumn(), 0);
expect('token hint is shown', $made['token']['hint'], substr($made['secret'], 0, 8));
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $made['secret'];
$tokUser = Auth::user();
expect('bearer token signs in its owner', $tokUser['username'] ?? null, 'tf-user');
expect('bearer request is flagged', Auth::viaToken(), true);
expect('bearer scopes', Auth::tokenScopes(), ['write']);
Auth::verifyCsrf();
expect('bearer skips csrf', true, true);
expect('last_used_at is recorded', ApiTokens::find((int) $made['token']['id'])['last_used_at'] !== null, true);
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer snz_wrongwrongwrong';
expect('unknown bearer token is refused', ApiTokens::authenticate('snz_wrongwrongwrong'), null);
expect('required scope: read', ApiTokens::requiredScope('GET', '/api/pages'), 'read');
expect('required scope: write', ApiTokens::requiredScope('POST', '/api/pages'), 'write');
expect('required scope: publish', ApiTokens::requiredScope('POST', '/api/pages/3/publish'), 'publish');
expect('required scope: publish all', ApiTokens::requiredScope('POST', '/api/publish-all'), 'publish');
expect('required scope: admin for plugins', ApiTokens::requiredScope('GET', '/api/plugins'), 'admin');
expect('required scope: tokens are session only', ApiTokens::requiredScope('GET', '/api/tokens'), null);
expect('required scope: password is session only', ApiTokens::requiredScope('POST', '/api/auth/password'), null);
expect('required scope: users are session only', ApiTokens::requiredScope('GET', '/api/users'), null);
expect('write implies read', ApiTokens::allows(['write'], 'read'), true);
expect('read does not imply write', ApiTokens::allows(['read'], 'write'), false);
expect('write does not imply publish', ApiTokens::allows(['write'], 'publish'), false);
$expired = ApiTokens::create($tfUser, 'old', ['read'], 1);
Database::pdo()->prepare("UPDATE api_tokens SET expires_at = datetime('now', '-1 hour') WHERE id = ?")->execute([$expired['token']['id']]);
expect('expired token is refused', ApiTokens::authenticate($expired['secret']), null);

$tokenEnv = ['HTTP_AUTHORIZATION' => 'Bearer ' . $made['secret']];
$scopeCall = static fn (string $m, string $u): string => 'Auth::user(); Auth::enforceScope(' . var_export($m, true) . ', ' . var_export($u, true) . '); echo json_encode(["error" => "allowed"]);';
$setHeader = '$_SERVER["HTTP_AUTHORIZATION"] = ' . var_export($tokenEnv['HTTP_AUTHORIZATION'], true) . ';';
expectRejected('write token cannot publish', $installDir, $setHeader . $scopeCall('POST', '/api/pages/1/publish'), "needs the 'publish' scope");
expectRejected('token cannot reach account endpoints', $installDir, $setHeader . $scopeCall('POST', '/api/auth/password'), 'Not available to API tokens');
expectRejected('write token can edit', $installDir, $setHeader . $scopeCall('POST', '/api/pages'), 'allowed');
unset($_SERVER['HTTP_AUTHORIZATION']);

expectRejected('editor cannot make admin token', $installDir, 'ApiTokens::create(Auth::createUser("ed-tok", "ed-tok-pass1"), "x", ["admin"], null);', 'Only admins');
expectRejected('token needs a scope', $installDir, 'ApiTokens::create(["id" => ' . $tfUser['id'] . ', "role" => "editor"], "x", [], null);', 'Choose at least one scope');
ApiTokens::revoke((int) $made['token']['id']);
expect('revoked token is refused', ApiTokens::authenticate($made['secret']), null);
$withTok = ApiTokens::create($tfUser, 'again', ['read'], null);
Auth::resetPassword((int) $tfAdmin['id'], (int) $tfUser['id'], 'tf-pass-456');
expect('admin password reset revokes tokens', ApiTokens::authenticate($withTok['secret']), null);

$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SESSION = [];
Database::pdo()->exec('DELETE FROM login_attempts');
Auth::login('pw-admin', 'admin-pass-2');
unset($_SERVER['HTTP_X_CSRF_TOKEN']);
foreach (['/api/auth/2fa/setup', '/api/auth/2fa/enable', '/api/auth/2fa/disable', '/api/auth/2fa/recovery'] as $route) {
    expect("2fa route {$route} checks csrf", apiError('POST', $route), [403, 'Invalid CSRF token']);
}
// (token scope enforcement is covered by the expectRejected() calls above)
$_SESSION = [];
Database::pdo()->exec('DELETE FROM login_attempts');

$hidden = PageRepository::create([
    'title' => 'Hidden',
    'slug' => 'hidden',
    'template_id' => $home['template_id'],
]);
$hostApi->archivePage((int) $hidden['id']);
$hiddenSaved = PageRepository::update((int) $hidden['id'], ['title' => 'Hidden still']);
expect('save keeps archive', ($hiddenSaved['archived_at'] ?? null) !== null, true);
expect('save keeps draft', $hiddenSaved['status'], 'draft');
expectRejected(
    'publish archived rejected',
    $installDir,
    '(new Publisher())->publishPage(' . (int) $hidden['id'] . ');',
    'Restore this page before publishing'
);
expect('archived publish wrote nothing', is_file($siteRoot . '/hidden.html'), false);

