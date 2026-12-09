<?php

declare(strict_types=1);

/** Part of the studio API: see Router, which serves these routes. */
final class ApiForms
{
    public static function routes(Router $r): void
    {
        $r->add('GET', '/api/forms/submissions', 'auth', static function (): void {
            Response::json(Forms::list(isset($_GET['form']) ? (string) $_GET['form'] : null));
        });

        $r->add('POST', '/api/forms/submissions/{id:int}', 'csrf', static function (array $p): void {
            Forms::markRead($p['id']);
            Response::json(['ok' => true]);
        });

        $r->add('DELETE', '/api/forms/submissions/{id:int}', 'csrf', static function (array $p, array $user): void {
            Forms::delete($p['id']);
            Auth::audit((int) $user['id'], 'delete_form_submission', (string) $p['id']);
            Response::json(['ok' => true]);
        });

        $r->add('GET', '/api/forms/export', 'auth', static function (array $p, array $user): void {
            $csv = Forms::csv(isset($_GET['form']) && $_GET['form'] !== '' ? (string) $_GET['form'] : null);
            Auth::audit((int) $user['id'], 'export_form_submissions');
            http_response_code(200);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="form-submissions.csv"');
            header('X-Content-Type-Options: nosniff');
            echo $csv;
            exit;
        });

        $r->add('GET', '/api/webhooks', 'admin', static function (): void {
            Response::json(Webhooks::list());
        });

        $r->add('POST', '/api/webhooks', 'admin+csrf', static function (array $p, array $user): void {
            $hook = Webhooks::save(null, Api::jsonBody());
            Auth::audit((int) $user['id'], 'create_webhook', (string) $hook['id']);
            Response::json($hook);
        });

        $r->add('PUT', '/api/webhooks/{id:int}', 'admin+csrf', static function (array $p): void {
            Response::json(Webhooks::save($p['id'], Api::jsonBody()));
        });

        $r->add('DELETE', '/api/webhooks/{id:int}', 'admin+csrf', static function (array $p, array $user): void {
            Webhooks::delete($p['id']);
            Auth::audit((int) $user['id'], 'delete_webhook', (string) $p['id']);
            Response::json(['ok' => true]);
        });

        $r->add('POST', '/api/webhooks/{id:int}/test', 'admin+csrf', static function (array $p): void {
            Response::json(Webhooks::ping($p['id']));
        });

        $r->add('POST', '/api/webhooks/{id:int}/secret', 'admin+csrf', static function (array $p, array $user): void {
            Auth::audit((int) $user['id'], 'rotate_webhook_secret', (string) $p['id']);
            Response::json(['secret' => Webhooks::rotateSecret($p['id'])]);
        });

        $r->add('POST', '/api/privacy/export', 'csrf+admin', static function (array $p, array $user): void {
            $subject = (string) (Api::jsonBody()['subject'] ?? '');
            Auth::audit((int) $user['id'], 'privacy_export');
            Response::json(Privacy::export($subject));
        });

        $r->add('POST', '/api/privacy/erase', 'csrf+admin', static function (array $p, array $user): void {
            $subject = trim((string) (Api::jsonBody()['subject'] ?? ''));
            if ($subject === '') {
                Response::error('Enter an email address or username');
            }
            Auth::audit((int) $user['id'], 'privacy_erase');
            Response::json(Privacy::erase($subject, (int) $user['id']));
        });

        $r->add('GET', '/api/forms/settings', 'admin', static function (): void {
            Response::json(['settings' => Forms::settings()]);
        });

        $r->add('POST', '/api/forms/settings', 'admin+csrf', static function (): void {
            Response::json(['settings' => Forms::saveSettings(Api::jsonBody())]);
        });

        $r->add('POST', '/api/auth/password', 'csrf', static function (array $p, array $user): void {
            $body = Api::jsonBody();
            $changed = Auth::changePassword(
                (int) $user['id'],
                (string) ($body['current_password'] ?? ''),
                (string) ($body['new_password'] ?? '')
            );
            Auth::audit((int) $user['id'], 'change_password', $changed['username']);
            Response::json(['ok' => true]);
        });
    }
}
