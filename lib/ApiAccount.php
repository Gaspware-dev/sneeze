<?php

declare(strict_types=1);

/** Part of the studio API: see Router, which serves these routes. */
final class ApiAccount
{
    /**
     * Two-factor login, API token management and the notification center: the signed-in user's own account.
     * The two-factor and token routes are for browser sessions only (see Auth::enforceScope).
     */
    public static function routes(Router $r): void
    {
        $r->add('GET', '/api/auth/2fa', 'auth', static function (array $p, array $user): void {
            Response::json(Auth::twoFactorStatus((int) $user['id']));
        });

        $r->add('POST', '/api/auth/2fa/setup', 'csrf', static function (array $p, array $user): void {
            $body = Api::jsonBody();
            Response::json(Auth::beginTwoFactor((int) $user['id'], (string) ($body['password'] ?? ''), (string) Config::get(ConfigKeys::SITE_TITLE, 'Sneeze')));
        });

        $r->add('POST', '/api/auth/2fa/enable', 'csrf', static function (array $p, array $user): void {
            $uid = (int) $user['id'];
            $body = Api::jsonBody();
            $codes = Auth::enableTwoFactor($uid, (string) ($body['code'] ?? ''));
            Auth::audit($uid, 'enable_2fa');
            Response::json(['ok' => true, 'recovery_codes' => $codes]);
        });

        $r->add('POST', '/api/auth/2fa/recovery', 'csrf', static function (array $p, array $user): void {
            $uid = (int) $user['id'];
            $body = Api::jsonBody();
            $codes = Auth::regenerateRecoveryCodes($uid, (string) ($body['password'] ?? ''), (string) ($body['code'] ?? ''));
            Auth::audit($uid, 'regenerate_recovery_codes');
            Response::json(['recovery_codes' => $codes]);
        });

        $r->add('POST', '/api/auth/2fa/disable', 'csrf', static function (array $p, array $user): void {
            $uid = (int) $user['id'];
            $body = Api::jsonBody();
            Auth::disableTwoFactor($uid, (string) ($body['password'] ?? ''), (string) ($body['code'] ?? ''));
            Auth::audit($uid, 'disable_2fa');
            Response::json(['ok' => true]);
        });

        $r->add('GET', '/api/tokens', 'auth', static function (array $p, array $user): void {
            $all = ($_GET['all'] ?? '') === '1';
            if ($all) {
                Auth::requireAdmin();
            }
            Response::json(['tokens' => ApiTokens::listFor($all ? null : (int) $user['id']), 'scopes' => ApiTokens::SCOPES]);
        });

        $r->add('POST', '/api/tokens', 'csrf', static function (array $p, array $user): void {
            $body = Api::jsonBody();
            $days = isset($body['expires_in_days']) && $body['expires_in_days'] !== '' && $body['expires_in_days'] !== null
                ? (int) $body['expires_in_days'] : null;
            $made = ApiTokens::create(
                $user,
                Api::stringField($body, 'name'),
                is_array($body['scopes'] ?? null) ? $body['scopes'] : [],
                $days
            );
            Auth::audit((int) $user['id'], 'create_api_token', (string) $made['token']['name']);
            Response::json(['token' => $made['token'], 'secret' => $made['secret']]);
        });

        $r->add('DELETE', '/api/tokens/{id:int}', 'csrf', static function (array $p, array $user): void {
            $uid = (int) $user['id'];
            $token = ApiTokens::find($p['id']);
            if (!$token || ($token['user_id'] !== $uid && $user['role'] !== 'admin')) {
                Response::error('Not found', 404);
            }
            ApiTokens::revoke($token['id']);
            Auth::audit($uid, 'revoke_api_token', $token['name'] . ' (' . $token['username'] . ')');
            Response::json(['ok' => true]);
        });

        // Notification center: the signed-in user's list, read state and dismissals.
        $r->add('GET', '/api/notifications', 'auth', static function (array $p, array $user): void {
            Response::json(Notifications::forUser(
                $user,
                (int) ($_GET['limit'] ?? 30),
                ($_GET['unread'] ?? '') === '1',
                isset($_GET['before']) ? (int) $_GET['before'] : null
            ));
        });

        $r->add('GET', '/api/notifications/count', 'auth', static function (array $p, array $user): void {
            Response::json(['unread' => Notifications::unreadCount($user)]);
        });

        foreach (['read' => 'markRead', 'dismiss' => 'dismiss'] as $action => $apply) {
            $r->add('POST', '/api/notifications/' . $action, 'csrf', static function (array $p, array $user) use ($apply): void {
                $body = Api::jsonBody();
                $ids = isset($body['ids']) && is_array($body['ids']) ? array_values($body['ids']) : null;
                if ($ids === null && empty($body['all'])) {
                    Response::error('Say which notifications, or all: true');
                }
                Notifications::$apply($user, $ids);
                Response::json(['ok' => true, 'unread' => Notifications::unreadCount($user)]);
            });
        }
    }
}
