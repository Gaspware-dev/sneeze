<?php

declare(strict_types=1);

/** Part of the studio API: see Api::handle(), which routes to this class. */
final class ApiPlugins
{
    public static function handle(string $method, string $uri, array $user): void
    {
        if ($uri === '/api/plugins' && $method === 'GET') {
            Response::json(Plugins::listPayload($user['role'] === 'admin'));
        }

        if ($uri === '/api/plugins/reference' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(Plugins::referencePayload());
        }

        if ($uri === '/api/plugins/upload' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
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
        }

        if ($uri === '/api/plugins/marketplace' && $method === 'GET') {
            Auth::requireAdmin();
            try {
                Response::json(PluginMarketplace::listing());
            } catch (RuntimeException $e) {
                Response::error($e->getMessage());
            }
        }

        if ($uri === '/api/plugins/marketplace/install' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $id = (string) (Api::jsonBody()['id'] ?? '');
            try {
                $installed = PluginMarketplace::install($id);
            } catch (PluginException | RuntimeException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'install_plugin', $id . ' (marketplace ' . ($installed['version'] ?? '') . ')');
            Response::json(['plugin' => $installed]);
        }

        if (preg_match('#^/api/plugins/([a-z][a-z0-9-]{0,40})/(enable|disable)$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            try {
                $plugin = $m[2] === 'enable' ? Plugins::enable($m[1]) : Plugins::disable($m[1]);
            } catch (PluginException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], $m[2] . '_plugin', $m[1]);
            Response::json(['plugin' => $plugin]);
        }

        if (preg_match('#^/api/plugins/([a-z][a-z0-9-]{0,40})/settings$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            try {
                $settings = Plugins::saveSettings($m[1], Api::jsonBody());
            } catch (PluginException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'plugin_settings', $m[1]);
            Response::json(['settings' => $settings]);
        }

        if (preg_match('#^/api/plugins/([a-z][a-z0-9-]{0,40})/uninstall$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $body = Api::jsonBody();
            try {
                $result = Plugins::uninstall($m[1], !empty($body['force']));
            } catch (PluginCleanupException $e) {
                Response::error($e->getMessage(), 409, ['cleanup_failed' => true]);
            } catch (PluginException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'uninstall_plugin', $m[1]);
            Response::json($result);
        }

        if (preg_match('#^/api/plugins/([a-z][a-z0-9-]{0,40})$#', $uri, $m) && $method === 'DELETE') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $force = in_array((string) ($_GET['force'] ?? ''), ['1', 'true'], true);
            try {
                $result = Plugins::delete($m[1], $force);
            } catch (PluginCleanupException $e) {
                Response::error($e->getMessage(), 409, ['cleanup_failed' => true]);
            } catch (PluginException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'delete_plugin', $m[1]);
            Response::json(['ok' => true] + $result);
        }

        if (str_starts_with($uri, '/api/plugin/')) {
            $verb = strtoupper($method);
            if (!in_array($verb, ['GET', 'HEAD'], true)) {
                Auth::verifyCsrf();
            }
            Plugins::dispatch($method, $uri);
        }

        if ($uri === '/api/globals' && $method === 'GET') {
            Response::json(['sections' => GlobalSections::all()]);
        }

        if ($uri === '/api/globals' && $method === 'POST') {
            Auth::verifyCsrf();
            $body = Api::jsonBody();
            $section = GlobalSections::create((string) ($body['name'] ?? ''), is_array($body['blocks'] ?? null) ? $body['blocks'] : []);
            Auth::audit((int) $user['id'], 'create_global_section', $section['name']);
            Response::json(['section' => $section]);
        }

        if (preg_match('#^/api/globals/(\d+)$#', $uri, $m)) {
            $id = (int) $m[1];
            if ($method === 'GET') {
                Response::json(['section' => GlobalSections::get($id)]);
            }
            if ($method === 'PUT' || $method === 'POST') {
                Auth::verifyCsrf();
                $section = GlobalSections::rename($id, (string) (Api::jsonBody()['name'] ?? ''));
                Auth::audit((int) $user['id'], 'rename_global_section', $section['name']);
                Response::json(['section' => $section]);
            }
            if ($method === 'DELETE') {
                Auth::verifyCsrf();
                Auth::requireAdmin();
                $section = GlobalSections::get($id);
                GlobalSections::delete($id);
                Auth::audit((int) $user['id'], 'delete_global_section', $section['name']);
                Response::json(['ok' => true]);
            }
        }

        if (preg_match('#^/api/globals/(\d+)/publish$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requirePermission(UserPermissions::CORE_PUBLISH);
            $result = GlobalSections::publish((int) $m[1], (int) $user['id']);
            Auth::audit((int) $user['id'], 'publish_global_section', $result['section']['name']);
            Response::json($result);
        }
    }
}
