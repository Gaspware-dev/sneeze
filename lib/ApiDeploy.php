<?php

declare(strict_types=1);

/** Part of the studio API: see Router, which serves these routes. */
final class ApiDeploy
{
    /** Settings → Deploy: targets, test connection, deploy now, and the deploy log. All admin only. */
    public static function routes(Router $r): void
    {
        $r->add('GET', '/api/deploy', 'admin', static function (): void {
            Response::json([
                'types' => Deploy::typeCatalog(),
                'targets' => Deploy::all(),
                'log' => Deployer::log(null, 30),
            ]);
        });

        $r->add('GET', '/api/deploy/log', 'admin', static function (): void {
            $target = isset($_GET['target_id']) ? (int) $_GET['target_id'] : null;
            Response::json(['log' => Deployer::log($target, (int) ($_GET['limit'] ?? 30))]);
        });

        $r->add('GET', '/api/deploy/log/{id:int}', 'admin', static function (array $p): void {
            try {
                Response::json(['entry' => Deployer::logEntry($p['id'])]);
            } catch (InvalidArgumentException $e) {
                Response::error($e->getMessage(), 404);
            }
        });

        $r->add('POST', '/api/deploy/targets', 'admin+csrf', static function (array $p, array $user): void {
            try {
                $target = Deploy::save(Api::jsonBody(), null);
            } catch (InvalidArgumentException | DeployException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'deploy_target_add', $target['name']);
            Response::json(['target' => $target], 201);
        });

        $r->add('POST', '/api/deploy/test', 'admin+csrf', static function (): void {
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
        });

        $r->add('POST', '/api/deploy/run', 'admin+csrf', static function (array $p, array $user): void {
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
        });

        $r->add('PUT', '/api/deploy/targets/{id:int}', 'admin+csrf', static function (array $p, array $user): void {
            try {
                $target = Deploy::save(Api::jsonBody(), $p['id']);
            } catch (InvalidArgumentException | DeployException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'deploy_target_save', $target['name']);
            Response::json(['target' => $target]);
        });

        $r->add('DELETE', '/api/deploy/targets/{id:int}', 'admin+csrf', static function (array $p, array $user): void {
            try {
                $name = Deploy::row($p['id'])['name'];
                Deploy::remove($p['id']);
            } catch (InvalidArgumentException $e) {
                Response::error($e->getMessage(), 404);
            }
            Auth::audit((int) $user['id'], 'deploy_target_delete', (string) $name);
            Response::json(['ok' => true]);
        });
    }
}
