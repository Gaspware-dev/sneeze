<?php

declare(strict_types=1);

/** Part of the studio API: see Api::handle(), which routes to this class. */
final class ApiDeploy
{
    /** Settings → Deploy: targets, test connection, deploy now, and the deploy log. */
    public static function handle(string $method, string $uri, array $user): void
    {
        Auth::requireAdmin();

        if ($uri === '/api/deploy' && $method === 'GET') {
            Response::json([
                'types' => Deploy::typeCatalog(),
                'targets' => Deploy::all(),
                'log' => Deployer::log(null, 30),
            ]);
        }

        if ($uri === '/api/deploy/log' && $method === 'GET') {
            $target = isset($_GET['target_id']) ? (int) $_GET['target_id'] : null;
            Response::json(['log' => Deployer::log($target, (int) ($_GET['limit'] ?? 30))]);
        }

        if (preg_match('#^/api/deploy/log/(\d+)$#', $uri, $m) && $method === 'GET') {
            try {
                Response::json(['entry' => Deployer::logEntry((int) $m[1])]);
            } catch (InvalidArgumentException $e) {
                Response::error($e->getMessage(), 404);
            }
        }

        if ($uri === '/api/deploy/targets' && $method === 'POST') {
            Auth::verifyCsrf();
            try {
                $target = Deploy::save(Api::jsonBody(), null);
            } catch (InvalidArgumentException | DeployException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'deploy_target_add', $target['name']);
            Response::json(['target' => $target], 201);
        }

        if ($uri === '/api/deploy/test' && $method === 'POST') {
            Auth::verifyCsrf();
            $body = Api::jsonBody();
            $id = isset($body['id']) ? (int) $body['id'] : null;
            try {
                $row = $id !== null ? Deploy::row($id) : [];
                $target = Deploy::instance(
                    $id,
                    is_array($body['config'] ?? null) ? $body['config'] : [],
                    isset($body['type']) ? (string) $body['type'] : null
                );
                Response::json(['ok' => true, 'message' => $target->test()]);
            } catch (InvalidArgumentException | DeployException $e) {
                Response::json(['ok' => false, 'message' => Deploy::redact($e->getMessage(), $row ?? [])]);
            }
        }

        if ($uri === '/api/deploy/run' && $method === 'POST') {
            Auth::verifyCsrf();
            $body = Api::jsonBody();
            try {
                $results = Deployer::run(
                    isset($body['target_id']) ? (int) $body['target_id'] : null,
                    'manual',
                    (int) $user['id'],
                    !empty($body['full'])
                );
            } catch (InvalidArgumentException | DeployException $e) {
                Response::error($e->getMessage());
            }
            Response::json(['results' => $results, 'targets' => Deploy::all(), 'log' => Deployer::log(null, 30)]);
        }

        if (preg_match('#^/api/deploy/targets/(\d+)$#', $uri, $m)) {
            $id = (int) $m[1];
            if ($method === 'PUT') {
                Auth::verifyCsrf();
                try {
                    $target = Deploy::save(Api::jsonBody(), $id);
                } catch (InvalidArgumentException | DeployException $e) {
                    Response::error($e->getMessage());
                }
                Auth::audit((int) $user['id'], 'deploy_target_save', $target['name']);
                Response::json(['target' => $target]);
            }
            if ($method === 'DELETE') {
                Auth::verifyCsrf();
                try {
                    $name = Deploy::row($id)['name'];
                    Deploy::remove($id);
                } catch (InvalidArgumentException $e) {
                    Response::error($e->getMessage(), 404);
                }
                Auth::audit((int) $user['id'], 'deploy_target_delete', (string) $name);
                Response::json(['ok' => true]);
            }
        }

        Response::error('Not found', 404);
    }
}
