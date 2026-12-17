<?php

declare(strict_types=1);

/** Part of the studio API: see Router, which serves these routes. */
final class ApiPlugins
{
    /** Plugin management, the plugin API entry point for signed-in users, and global sections. */
    public static function routes(Router $r): void
    {
        $r->add('GET', '/api/plugins', 'auth', static function (array $p, array $user): void {
            Response::json(Plugins::listPayload($user['role'] === 'admin'));
        });

        $r->add('GET', '/api/plugins/reference', 'admin', static function (): void {
            Response::json(Plugins::referencePayload());
        });

        $r->add('POST', '/api/plugins/upload', 'csrf+admin', static function (array $p, array $user): void {
            if (!isset($_FILES['file'])) {
                Response::error('file required');
            }
            try {
                $installed = Plugins::installZip($_FILES['file']);
            } catch (PluginException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'install_plugin', (string) ($installed['id'] ?? ''));
            Response::json(['plugin' => $installed]);
        });

        $r->add('GET', '/api/plugins/marketplace', 'admin', static function (): void {
            try {
                Response::json(PluginMarketplace::listing());
            } catch (RuntimeException $e) {
                Response::error($e->getMessage());
            }
        });

        $r->add('GET', '/api/plugins/marketplace/logo', 'admin', static function (): void {
            $path = PluginMarketplace::logoCachePath((string) ($_GET['id'] ?? ''), max(0, min(4, (int) ($_GET['n'] ?? 0))));
            $mime = $path !== null && is_file($path) ? PluginMarketplace::logoMime($path) : null;
            if ($path === null || $mime === null) {
                Response::error('Not found', 404);
            }
            header("Content-Security-Policy: default-src 'none'; sandbox");
            Response::file($path, $mime);
        });

        $r->add('POST', '/api/plugins/marketplace/install', 'csrf+admin', static function (array $p, array $user): void {
            $id = (string) (Api::jsonBody()['id'] ?? '');
            try {
                $installed = PluginMarketplace::install($id);
            } catch (PluginException | RuntimeException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'install_plugin', $id . ' (marketplace ' . ($installed['version'] ?? '') . ')');
            Response::json(['plugin' => $installed]);
        });

        foreach (['enable', 'disable'] as $toggle) {
            $r->add('POST', '/api/plugins/{id:slug}/' . $toggle, 'csrf+admin', static function (array $p, array $user) use ($toggle): void {
                try {
                    $plugin = $toggle === 'enable' ? Plugins::enable($p['id']) : Plugins::disable($p['id']);
                } catch (PluginException $e) {
                    Response::error($e->getMessage());
                }
                Auth::audit((int) $user['id'], $toggle . '_plugin', $p['id']);
                Response::json(['plugin' => $plugin]);
            });
        }

        $r->add('POST', '/api/plugins/{id:slug}/settings', 'csrf+admin', static function (array $p, array $user): void {
            try {
                $settings = Plugins::saveSettings($p['id'], Api::jsonBody());
            } catch (PluginException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'plugin_settings', $p['id']);
            Response::json(['settings' => $settings]);
        });

        $r->add('POST', '/api/plugins/{id:slug}/uninstall', 'csrf+admin', static function (array $p, array $user): void {
            $body = Api::jsonBody();
            try {
                $result = Plugins::uninstall($p['id'], !empty($body['force']));
            } catch (PluginCleanupException $e) {
                Response::error($e->getMessage(), 409, ['cleanup_failed' => true]);
            } catch (PluginException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'uninstall_plugin', $p['id']);
            Response::json($result);
        });

        $r->add('DELETE', '/api/plugins/{id:slug}', 'csrf+admin', static function (array $p, array $user): void {
            $force = in_array((string) ($_GET['force'] ?? ''), ['1', 'true'], true);
            try {
                $result = Plugins::delete($p['id'], $force);
            } catch (PluginCleanupException $e) {
                Response::error($e->getMessage(), 409, ['cleanup_failed' => true]);
            } catch (PluginException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'delete_plugin', $p['id']);
            Response::json(['ok' => true] + $result);
        });

        // Plugin-defined routes: whatever the plugin does not answer falls through to a 404.
        $r->add('*', '/api/plugin/{rest:rest}', 'auth', static function (array $p, array $user, string $method, string $uri): void {
            if (!in_array(strtoupper($method), ['GET', 'HEAD'], true)) {
                Auth::verifyCsrf();
            }
            Plugins::dispatch($method, $uri);
        });

        $r->add('GET', '/api/globals', 'auth', static function (): void {
            Response::json(['sections' => GlobalSections::all()]);
        });

        $r->add('POST', '/api/globals', 'csrf', static function (array $p, array $user): void {
            $body = Api::jsonBody();
            $section = GlobalSections::create((string) ($body['name'] ?? ''), is_array($body['blocks'] ?? null) ? $body['blocks'] : []);
            Auth::audit((int) $user['id'], 'create_global_section', $section['name']);
            Response::json(['section' => $section]);
        });

        $r->add('GET', '/api/globals/{id:int}', 'auth', static function (array $p): void {
            Response::json(['section' => GlobalSections::get($p['id'])]);
        });

        $r->add(['PUT', 'POST'], '/api/globals/{id:int}', 'csrf', static function (array $p, array $user): void {
            $section = GlobalSections::rename($p['id'], (string) (Api::jsonBody()['name'] ?? ''));
            Auth::audit((int) $user['id'], 'rename_global_section', $section['name']);
            Response::json(['section' => $section]);
        });

        $r->add('DELETE', '/api/globals/{id:int}', 'csrf+admin', static function (array $p, array $user): void {
            $section = GlobalSections::get($p['id']);
            GlobalSections::delete($p['id']);
            Auth::audit((int) $user['id'], 'delete_global_section', $section['name']);
            Response::json(['ok' => true]);
        });

        $r->add('POST', '/api/globals/{id:int}/publish', 'csrf+perm:' . UserPermissions::CORE_PUBLISH, static function (array $p, array $user): void {
            $result = GlobalSections::publish($p['id'], (int) $user['id']);
            Auth::audit((int) $user['id'], 'publish_global_section', $result['section']['name']);
            Response::json($result);
        });
    }
}
