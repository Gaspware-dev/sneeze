<?php

declare(strict_types=1);

/** Part of the studio API: see Api::handle(), which routes to this class. */
final class ApiServer
{
    /** Settings → Server rules: the site's .htaccess and its nginx/Caddy/Traefik equivalents. */
    public static function handle(string $method, string $uri, array $user): void
    {
        Auth::requireAdmin();

        if ($uri === '/api/server' && $method === 'GET') {
            Response::json([
                'htaccess' => ServerConfig::read(),
                'server' => ServerConfig::serverInfo(),
                'rules' => ServerConfig::rules(),
            ]);
        }

        if ($uri === '/api/server/check' && $method === 'POST') {
            Auth::verifyCsrf();
            Response::json(['detection' => ServerConfig::detect()]);
        }

        if ($uri === '/api/server/rules' && $method === 'POST') {
            Auth::verifyCsrf();
            $body = Api::jsonBody();
            Response::json(['rules' => ServerConfig::rules((string) ($body['content'] ?? ''))]);
        }

        $isSave = $uri === '/api/server/htaccess' && $method === 'PUT';
        $isRestore = $uri === '/api/server/htaccess/restore' && $method === 'POST';
        if ($isSave || $isRestore) {
            Auth::verifyCsrf();
            $body = Api::jsonBody();
            try {
                $htaccess = $isSave
                    ? ServerConfig::save((string) ($body['content'] ?? ''))
                    : ServerConfig::restore((string) ($body['backup'] ?? ''));
            } catch (InvalidArgumentException | RuntimeException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], $isSave ? 'save_htaccess' : 'restore_htaccess', $isSave ? '' : (string) ($body['backup'] ?? ''));
            Response::json(['htaccess' => $htaccess, 'rules' => ServerConfig::rules()]);
        }

        Response::error('Not found', 404);
    }

    /** Settings → Redirects: 301/302/410 rules, CSV import and export. */
    public static function redirects(string $method, string $uri, array $user): void
    {
        Auth::requireAdmin();

        if ($uri === '/api/redirects' && $method === 'GET') {
            Response::json(Redirects::payload());
        }

        if ($uri === '/api/redirects/export' && $method === 'GET') {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="redirects.csv"');
            header('X-Content-Type-Options: nosniff');
            echo Redirects::toCsv();
            exit;
        }

        if ($method === 'GET') {
            Response::error('Not found', 404);
        }
        Auth::verifyCsrf();
        $body = Api::jsonBody();

        try {
            if ($uri === '/api/redirects/import' && $method === 'POST') {
                $report = Redirects::importCsv((string) ($body['csv'] ?? ''));
                Auth::audit((int) $user['id'], 'import_redirects', $report['added'] . ' added, ' . $report['updated'] . ' updated');
                Response::json(Redirects::payload(Redirects::sync(), $report));
            }
            if ($uri === '/api/redirects' && $method === 'POST') {
                $result = Redirects::upsert(
                    (string) ($body['from'] ?? ''),
                    (string) ($body['to'] ?? ''),
                    $body['status'] ?? 301,
                    'manual',
                    null,
                    false
                );
                Auth::audit((int) $user['id'], 'create_redirect', (string) $result['row']['from_path']);
                Response::json(Redirects::payload(Redirects::sync()), 201);
            }
            if (preg_match('#^/api/redirects/(\d+)$#', $uri, $m) === 1) {
                $id = (int) $m[1];
                if ($method === 'PUT') {
                    $row = Redirects::update($id, (string) ($body['from'] ?? ''), (string) ($body['to'] ?? ''), $body['status'] ?? 301);
                    Auth::audit((int) $user['id'], 'update_redirect', (string) $row['from_path']);
                    Response::json(Redirects::payload(Redirects::sync()));
                }
                if ($method === 'DELETE') {
                    Redirects::delete($id);
                    Auth::audit((int) $user['id'], 'delete_redirect', (string) $id);
                    Response::json(Redirects::payload(Redirects::sync()));
                }
            }
        } catch (InvalidArgumentException $e) {
            Response::error($e->getMessage());
        }

        Response::error('Not found', 404);
    }
}
