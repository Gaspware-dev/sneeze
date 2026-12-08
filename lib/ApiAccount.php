<?php

declare(strict_types=1);

/** Part of the studio API: see Api::handle(), which routes to this class. */
final class ApiAccount
{
    /**
     * Last resort for an exception no route caught: answer JSON instead of a PHP
     * error page. Validation errors keep their message; anything unexpected is
     * logged and reported without internals (no SQL or stack traces).
     */
    /** Two-factor login and API token management. Browser sessions only (see Auth::enforceScope). */
    public static function security(string $method, string $uri, array $user): void
    {
        $uid = (int) $user['id'];

        if ($uri === '/api/auth/2fa' && $method === 'GET') {
            Response::json(Auth::twoFactorStatus($uid));
        }
        if ($uri === '/api/auth/2fa/setup' && $method === 'POST') {
            Auth::verifyCsrf();
            $body = Api::jsonBody();
            Response::json(Auth::beginTwoFactor($uid, (string) ($body['password'] ?? ''), (string) Config::get('site_title', 'Sneeze')));
        }
        if ($uri === '/api/auth/2fa/enable' && $method === 'POST') {
            Auth::verifyCsrf();
            $body = Api::jsonBody();
            $codes = Auth::enableTwoFactor($uid, (string) ($body['code'] ?? ''));
            Auth::audit($uid, 'enable_2fa');
            Response::json(['ok' => true, 'recovery_codes' => $codes]);
        }
        if ($uri === '/api/auth/2fa/recovery' && $method === 'POST') {
            Auth::verifyCsrf();
            $body = Api::jsonBody();
            $codes = Auth::regenerateRecoveryCodes($uid, (string) ($body['password'] ?? ''), (string) ($body['code'] ?? ''));
            Auth::audit($uid, 'regenerate_recovery_codes');
            Response::json(['recovery_codes' => $codes]);
        }
        if ($uri === '/api/auth/2fa/disable' && $method === 'POST') {
            Auth::verifyCsrf();
            $body = Api::jsonBody();
            Auth::disableTwoFactor($uid, (string) ($body['password'] ?? ''), (string) ($body['code'] ?? ''));
            Auth::audit($uid, 'disable_2fa');
            Response::json(['ok' => true]);
        }

        if ($uri === '/api/tokens' && $method === 'GET') {
            $all = ($_GET['all'] ?? '') === '1';
            if ($all) {
                Auth::requireAdmin();
            }
            Response::json(['tokens' => ApiTokens::listFor($all ? null : $uid), 'scopes' => ApiTokens::SCOPES]);
        }
        if ($uri === '/api/tokens' && $method === 'POST') {
            Auth::verifyCsrf();
            $body = Api::jsonBody();
            $days = isset($body['expires_in_days']) && $body['expires_in_days'] !== '' && $body['expires_in_days'] !== null
                ? (int) $body['expires_in_days'] : null;
            $made = ApiTokens::create(
                $user,
                Api::stringField($body, 'name'),
                is_array($body['scopes'] ?? null) ? $body['scopes'] : [],
                $days
            );
            Auth::audit($uid, 'create_api_token', (string) $made['token']['name']);
            Response::json(['token' => $made['token'], 'secret' => $made['secret']]);
        }
        if (preg_match('#^/api/tokens/(\d+)$#', $uri, $m) && $method === 'DELETE') {
            Auth::verifyCsrf();
            $token = ApiTokens::find((int) $m[1]);
            if (!$token || ($token['user_id'] !== $uid && $user['role'] !== 'admin')) {
                Response::error('Not found', 404);
            }
            ApiTokens::revoke($token['id']);
            Auth::audit($uid, 'revoke_api_token', $token['name'] . ' (' . $token['username'] . ')');
            Response::json(['ok' => true]);
        }
        Response::error('Not found', 404);
    }

    /**
     * Notification center routes: the signed-in user's list, read state and dismissals.
     *
     * @param array<string, mixed> $user
     */
    public static function notifications(string $method, string $uri, array $user): void
    {
        if ($uri === '/api/notifications' && $method === 'GET') {
            Response::json(Notifications::forUser(
                $user,
                (int) ($_GET['limit'] ?? 30),
                ($_GET['unread'] ?? '') === '1',
                isset($_GET['before']) ? (int) $_GET['before'] : null
            ));
        }
        if ($uri === '/api/notifications/count' && $method === 'GET') {
            Response::json(['unread' => Notifications::unreadCount($user)]);
        }
        if (in_array($uri, ['/api/notifications/read', '/api/notifications/dismiss'], true) && $method === 'POST') {
            Auth::verifyCsrf();
            $body = Api::jsonBody();
            $ids = isset($body['ids']) && is_array($body['ids']) ? array_values($body['ids']) : null;
            if ($ids === null && empty($body['all'])) {
                Response::error('Say which notifications, or all: true');
            }
            if ($uri === '/api/notifications/read') {
                Notifications::markRead($user, $ids);
            } else {
                Notifications::dismiss($user, $ids);
            }
            Response::json(['ok' => true, 'unread' => Notifications::unreadCount($user)]);
        }
        Response::error('Not found', 404);
    }
}
