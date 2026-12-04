<?php

declare(strict_types=1);

/** Part of the studio API: see Api::handle(), which routes to this class. */
final class ApiUsers
{
    public static function handle(string $method, string $uri, array $user): void
    {
        $pathBrowser = new PathBrowser(Config::installDir());
        if ($uri === '/api/import/html' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $html = '';
            $sourcePath = null;
            $name = null;
            $slug = null;
            $opts = [];
            if (isset($_FILES['file']) && is_array($_FILES['file']) && ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $html = (string) file_get_contents($_FILES['file']['tmp_name']);
                $name = pathinfo((string) ($_FILES['file']['name'] ?? 'imported'), PATHINFO_FILENAME);
                $opts = [
                    'name' => $_POST['name'] ?? $name,
                    'slug' => $_POST['slug'] ?? null,
                    'create_template' => ($_POST['create_template'] ?? '1') !== '0',
                    'create_page' => ($_POST['create_page'] ?? '1') !== '0',
                    'copy_assets' => ($_POST['copy_assets'] ?? '1') !== '0',
                    'template_id' => isset($_POST['template_id']) ? (int) $_POST['template_id'] : 0,
                    'user_id' => (int) $user['id'],
                ];
            } else {
                $body = Api::jsonBody();
                if (!empty($body['path'])) {
                    $file = $pathBrowser->readHtmlFile((string) $body['path']);
                    $html = $file['html'];
                    $sourcePath = $file['path'];
                    $name = pathinfo($file['name'], PATHINFO_FILENAME);
                } else {
                    $html = (string) ($body['html'] ?? '');
                    $name = $body['name'] ?? 'Imported';
                    $sourcePath = isset($body['source_path']) ? (string) $body['source_path'] : null;
                }
                $opts = [
                    'name' => $body['name'] ?? $name,
                    'slug' => $body['slug'] ?? null,
                    'source_path' => $sourcePath,
                    'create_template' => ($body['create_template'] ?? true) !== false,
                    'create_page' => ($body['create_page'] ?? true) !== false,
                    'copy_assets' => ($body['copy_assets'] ?? true) !== false,
                    'template_id' => (int) ($body['template_id'] ?? 0),
                    'user_id' => (int) $user['id'],
                ];
            }
            $result = (new HtmlImporter())->import($html, $opts);
            Auth::audit((int) $user['id'], 'import_html', $result['page']['slug'] ?? $result['template']['slug'] ?? '');
            Response::json($result);
        }

        if ($uri === '/api/import/site' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $file = $_FILES['file'] ?? null;
            if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                Response::error('Choose a .zip, .md, .html or WordPress .xml file to import');
            }
            $type = (string) ($_POST['type'] ?? 'auto');
            $result = (new SiteImporter())->import((string) $file['tmp_name'], [
                'type' => in_array($type, ['markdown', 'html', 'wordpress'], true) ? $type : 'auto',
                'original_name' => (string) ($file['name'] ?? ''),
                'template_id' => (int) ($_POST['template_id'] ?? 0),
                'copy_assets' => ($_POST['copy_assets'] ?? '1') !== '0',
                'user_id' => (int) $user['id'],
            ]);
            Auth::audit((int) $user['id'], 'import_site', $result['type'] . ': ' . $result['counts']['pages'] . ' pages, ' . count($result['posts']) . ' posts');
            Response::json($result);
        }

        if ($uri === '/api/users' && $method === 'GET') {
            Auth::requireAdmin();
            $stmt = Database::pdo()->query(
                'SELECT id, username, role, created_at, email, (totp_enabled_at IS NOT NULL) AS two_factor FROM users ORDER BY username'
            );
            $users = $stmt->fetchAll();
            $profiles = [];
            foreach (UserProfiles::all() as $profile) {
                $profiles[$profile['id']] = $profile;
            }
            foreach ($users as &$u) {
                $u['two_factor'] = (bool) $u['two_factor'];
                $u['can_publish'] = UserPermissions::can((int) $u['id'], UserPermissions::CORE_PUBLISH);
                $u['display_name'] = $profiles[(int) $u['id']]['display_name'] ?? $u['username'];
            }
            unset($u);
            Response::json(['users' => $users]);
        }

        if ($uri === '/api/auth/profile') {
            if ($method === 'GET') {
                Response::json(['profile' => (UserProfiles::get((int) $user['id']) ?? []) + ['email' => Auth::email((int) $user['id'])], 'fields' => UserProfiles::declaredList()]);
            }
            if ($method === 'PUT') {
                Auth::verifyCsrf();
                $body = Api::jsonBody();
                try {
                    $profile = UserProfiles::save((int) $user['id'], $body);
                } catch (PluginException $e) {
                    Response::error($e->getMessage());
                }
                if (array_key_exists('email', $body)) {
                    Auth::setEmail((int) $user['id'], (string) $body['email']);
                }
                $profile['email'] = Auth::email((int) $user['id']);
                Auth::audit((int) $user['id'], 'save_profile', $user['username']);
                Response::json(['profile' => $profile, 'fields' => UserProfiles::declaredList()]);
            }
        }

        if (preg_match('#^/api/users/(\d+)/profile$#', $uri, $m) && $method === 'PUT') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            try {
                $profile = UserProfiles::save((int) $m[1], Api::jsonBody());
            } catch (PluginException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'save_profile', $profile['username'] ?? (string) $m[1]);
            Response::json(['profile' => $profile]);
        }

        if (preg_match('#^/api/users/(\d+)/permissions$#', $uri, $m)) {
            Auth::requireAdmin();
            $target = (int) $m[1];
            if ($method === 'PUT') {
                Auth::verifyCsrf();
                $body = Api::jsonBody();
                $allowed = array_key_exists('allowed', $body) && $body['allowed'] !== null ? (bool) $body['allowed'] : null;
                try {
                    UserPermissions::set($target, (string) ($body['permission'] ?? ''), $allowed);
                } catch (PluginException $e) {
                    Response::error($e->getMessage());
                }
                Auth::audit((int) $user['id'], 'set_permission', (string) ($body['permission'] ?? ''), ['user_id' => $target]);
            }
            if ($method === 'GET' || $method === 'PUT') {
                Response::json([
                    'declared' => array_values(UserPermissions::declared()),
                    'overrides' => (object) UserPermissions::overrides($target),
                    'effective' => (object) UserPermissions::forUser($target),
                ]);
            }
        }

        if ($uri === '/api/users' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $body = Api::jsonBody();
            $newUser = Auth::createUser(
                Api::stringField($body, 'username'),
                Api::stringField($body, 'password'),
                Api::stringField($body, 'role', 'editor')
            );
            if (trim((string) ($body['email'] ?? '')) !== '') {
                Auth::setEmail((int) $newUser['id'], (string) $body['email']);
            }
            Auth::audit((int) $user['id'], 'create_user', $newUser['username'] . ' (' . $newUser['role'] . ')');
            Response::json(['user' => $newUser]);
        }

        if (preg_match('#^/api/users/(\d+)/password$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $body = Api::jsonBody();
            $target = Auth::resetPassword((int) $user['id'], (int) $m[1], (string) ($body['password'] ?? ''));
            Auth::audit((int) $user['id'], 'reset_password', $target['username']);
            Response::json(['ok' => true]);
        }

        if (preg_match('#^/api/users/(\d+)/reset-link$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            if ((int) $m[1] === (int) $user['id']) {
                Response::error('Use Change password to change your own password');
            }
            $link = PasswordReset::generate((int) $user['id'], (int) $m[1]);
            Auth::audit((int) $user['id'], 'password_reset_link_created', (string) $m[1]);
            Response::json($link);
        }

        if (preg_match('#^/api/users/(\d+)/email$#', $uri, $m) && $method === 'PUT') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $email = Auth::setEmail((int) $m[1], (string) (Api::jsonBody()['email'] ?? ''));
            Auth::audit((int) $user['id'], 'set_user_email', (string) $m[1]);
            Response::json(['email' => $email]);
        }

        if (preg_match('#^/api/users/(\d+)/2fa/reset$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $target = Auth::resetTwoFactor((int) $user['id'], (int) $m[1]);
            Auth::audit((int) $user['id'], 'reset_2fa', $target['username']);
            Response::json(['ok' => true]);
        }

        if (preg_match('#^/api/users/(\d+)$#', $uri, $m) && $method === 'DELETE') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $id = (int) $m[1];
            if ($id === (int) $user['id']) {
                Response::error('Cannot delete yourself');
            }
            $admins = (int) Database::pdo()->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
            $stmt = Database::pdo()->prepare('SELECT username, role FROM users WHERE id = ?');
            $stmt->execute([$id]);
            $target = $stmt->fetch();
            if (!$target) {
                Response::error('Not found', 404);
            }
            if ($target['role'] === 'admin' && $admins <= 1) {
                Response::error('Cannot delete last admin');
            }
            Database::pdo()->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
            Auth::audit((int) $user['id'], 'delete_user', (string) $target['username']);
            Response::json(['ok' => true]);
        }
    }
}
