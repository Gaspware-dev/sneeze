<?php

declare(strict_types=1);

/** Part of the studio API: see Api::handle(), which routes to this class. */
final class ApiForms
{
    public static function handle(string $method, string $uri, array $user): void
    {
        if ($uri === '/api/forms/submissions' && $method === 'GET') {
            Response::json(Forms::list(isset($_GET['form']) ? (string) $_GET['form'] : null));
        }

        if (preg_match('#^/api/forms/submissions/(\d+)$#', $uri, $m)) {
            if ($method === 'POST') {
                Auth::verifyCsrf();
                Forms::markRead((int) $m[1]);
                Response::json(['ok' => true]);
            }
            if ($method === 'DELETE') {
                Auth::verifyCsrf();
                Forms::delete((int) $m[1]);
                Auth::audit((int) $user['id'], 'delete_form_submission', (string) $m[1]);
                Response::json(['ok' => true]);
            }
        }

        if ($uri === '/api/forms/export' && $method === 'GET') {
            $csv = Forms::csv(isset($_GET['form']) && $_GET['form'] !== '' ? (string) $_GET['form'] : null);
            Auth::audit((int) $user['id'], 'export_form_submissions');
            http_response_code(200);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="form-submissions.csv"');
            header('X-Content-Type-Options: nosniff');
            echo $csv;
            exit;
        }

        if ($uri === '/api/webhooks' || preg_match('#^/api/webhooks/(\d+)(/test|/secret)?$#', $uri, $m)) {
            Auth::requireAdmin();
            $id = isset($m[1]) ? (int) $m[1] : null;
            $sub = $m[2] ?? '';
            if ($id === null && $method === 'GET') {
                Response::json(Webhooks::list());
            }
            Auth::verifyCsrf();
            if ($id === null && $method === 'POST') {
                $hook = Webhooks::save(null, Api::jsonBody());
                Auth::audit((int) $user['id'], 'create_webhook', (string) $hook['id']);
                Response::json($hook);
            }
            if ($id !== null && $sub === '' && $method === 'PUT') {
                Response::json(Webhooks::save($id, Api::jsonBody()));
            }
            if ($id !== null && $sub === '' && $method === 'DELETE') {
                Webhooks::delete($id);
                Auth::audit((int) $user['id'], 'delete_webhook', (string) $id);
                Response::json(['ok' => true]);
            }
            if ($id !== null && $sub === '/test' && $method === 'POST') {
                Response::json(Webhooks::ping($id));
            }
            if ($id !== null && $sub === '/secret' && $method === 'POST') {
                Auth::audit((int) $user['id'], 'rotate_webhook_secret', (string) $id);
                Response::json(['secret' => Webhooks::rotateSecret($id)]);
            }
        }

        if ($uri === '/api/privacy/export' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $subject = (string) (Api::jsonBody()['subject'] ?? '');
            Auth::audit((int) $user['id'], 'privacy_export');
            Response::json(Privacy::export($subject));
        }

        if ($uri === '/api/privacy/erase' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $subject = trim((string) (Api::jsonBody()['subject'] ?? ''));
            if ($subject === '') {
                Response::error('Enter an email address or username');
            }
            Auth::audit((int) $user['id'], 'privacy_erase');
            Response::json(Privacy::erase($subject, (int) $user['id']));
        }

        if ($uri === '/api/forms/settings') {
            Auth::requireAdmin();
            if ($method === 'GET') {
                Response::json(['settings' => Forms::settings()]);
            }
            if ($method === 'POST') {
                Auth::verifyCsrf();
                Response::json(['settings' => Forms::saveSettings(Api::jsonBody())]);
            }
        }

        if ($uri === '/api/auth/password' && $method === 'POST') {
            Auth::verifyCsrf();
            $body = Api::jsonBody();
            $changed = Auth::changePassword(
                (int) $user['id'],
                (string) ($body['current_password'] ?? ''),
                (string) ($body['new_password'] ?? '')
            );
            Auth::audit((int) $user['id'], 'change_password', $changed['username']);
            Response::json(['ok' => true]);
        }
    }
}
