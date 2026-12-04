<?php

declare(strict_types=1);

class Api
{
    public static function handle(string $method, string $uri): void
    {
        $pathBrowser = new PathBrowser(Config::installDir());

        if ($uri === '/api/setup/browse' && $method === 'GET') {
            if (Config::isSetupComplete()) {
                Response::error('Setup already complete', 403);
            }
            Response::json($pathBrowser->browse($_GET['path'] ?? null));
        }

        if ($uri === '/api/setup/checks' && $method === 'GET') {
            if (Config::isSetupComplete()) {
                Response::error('Setup already complete', 403);
            }
            Response::json(SystemHealth::report(false));
        }

        if ($uri === '/api/setup/starters' && $method === 'GET' && !Config::isSetupComplete()) {
            Response::json(['templates' => Starter::onePageTemplates()]);
        }

        if ($uri === '/api/setup/validate' && $method === 'POST') {
            if (Config::isSetupComplete()) {
                Response::error('Setup already complete', 403);
            }
            $body = self::jsonBody();
            Response::json($pathBrowser->validateSiteRoot($body['path'] ?? ''));
        }

        if ($uri === '/api/setup/complete' && $method === 'POST') {
            if (Config::isSetupComplete()) {
                Response::error('Setup already complete', 403);
            }
            if (Auth::userCount() > 0) {
                Response::error('Setup already complete', 403);
            }
            $body = self::jsonBody();
            $username = self::stringField($body, 'username');
            $password = self::stringField($body, 'password');
            // Check the account before anything is saved: a rejected password must not
            // leave setup marked complete with no user to sign in as.
            Auth::assertNewAccount($username, $password);
            $siteRoot = self::stringField($body, 'site_root');
            $pathBrowser->validateSiteRoot($siteRoot);

            $uploadDir = Config::sanitizeUploadDir(self::stringField($body, 'upload_dir', 'uploads'));
            $user = Auth::createUser($username, $password, 'admin');
            Config::set('site_root', realpath($siteRoot));
            Config::set('site_web_base', Config::normalizeWebBase(self::stringField($body, 'site_web_base', Config::detectWebBase())));
            Config::set('upload_dir', $uploadDir);
            Config::set('site_title', Config::normalizeTitle(self::stringField($body, 'site_title', 'Sneeze Admin')));
            Config::set('setup_complete', true);
            try {
                Config::save();
            } catch (RuntimeException $e) {
                // Leave setup re-runnable: no half-created admin without a saved config.
                Database::pdo()->prepare('DELETE FROM users WHERE id = ?')->execute([(int) $user['id']]);
                Config::set('setup_complete', false);
                Response::error($e->getMessage(), 500);
            }

            $starter = trim((string) ($body['starter'] ?? ''));
            $language = trim((string) ($body['language'] ?? 'en'));
            $language = isset(SiteTexts::PRESETS[$language]) ? $language : 'en';
            $starterError = null;
            if ($language !== 'en') {
                try {
                    Starter::applyLanguage($language);
                } catch (Throwable $e) {
                    $starterError = $e->getMessage();
                }
            }
            if ($starter !== '' && $starter !== 'standard') {
                try {
                    Starter::applyOnePage($starter, $language);
                } catch (Throwable $e) {
                    $starterError = $e->getMessage(); // The site still works: it keeps the default home page.
                }
            }

            Auth::login($username, $password);
            Response::json(['ok' => true, 'user' => $user] + ($starterError !== null ? ['starter_error' => $starterError] : []));
        }

        if ($uri === '/api/auth/login' && $method === 'POST') {
            $body = self::jsonBody();
            $user = Auth::login(self::stringField($body, 'username'), self::stringField($body, 'password'));
            if (!empty($user['two_factor'])) {
                Response::json(['two_factor' => true]);
            }
            Auth::audit((int) $user['id'], 'login', $user['username']);
            self::rememberAdminOrigin($user);
            Response::json(['user' => $user, 'csrf' => Auth::csrfToken()]);
        }

        if ($uri === '/api/auth/reset/request' && $method === 'POST') {
            $body = self::jsonBody();
            PasswordReset::request(self::stringField($body, 'identifier'), (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
            Response::json(['ok' => true]);
        }

        if ($uri === '/api/auth/reset/check' && $method === 'POST') {
            $name = PasswordReset::check(self::stringField(self::jsonBody(), 'token'));
            Response::json(['valid' => $name !== null, 'username' => $name]);
        }

        if ($uri === '/api/auth/reset/confirm' && $method === 'POST') {
            $body = self::jsonBody();
            $target = PasswordReset::complete(self::stringField($body, 'token'), (string) ($body['password'] ?? ''));
            Auth::audit((int) $target['id'], 'password_reset_link', $target['username']);
            Response::json(['ok' => true]);
        }

        if ($uri === '/api/auth/login/2fa' && $method === 'POST') {
            $body = self::jsonBody();
            $user = Auth::completeTwoFactor(self::stringField($body, 'code'));
            Auth::audit((int) $user['id'], 'login', $user['username']);
            self::rememberAdminOrigin($user);
            Response::json(['user' => $user, 'csrf' => Auth::csrfToken()]);
        }

        if ($uri === '/api/auth/logout' && $method === 'POST') {
            Auth::verifyCsrf();
            $leaving = Auth::user();
            if ($leaving) {
                Auth::audit((int) $leaving['id'], 'logout', $leaving['username']);
            }
            Auth::logout();
            Response::json(['ok' => true]);
        }

        if ($uri === '/api/auth/me' && $method === 'GET') {
            $user = Auth::user();
            if (!$user) {
                Response::json(['user' => null]);
            }
            $user['two_factor'] = Auth::twoFactorStatus((int) $user['id'])['enabled'];
            $profile = UserProfiles::get((int) $user['id']);
            $user['display_name'] = $profile['display_name'] ?? $user['username'];
            $user['permissions'] = UserPermissions::forUser((int) $user['id']) + [UserPermissions::CORE_PUBLISH => UserPermissions::can((int) $user['id'], UserPermissions::CORE_PUBLISH)];
            $user['email'] = Auth::email((int) $user['id']);
            Response::json(['user' => $user, 'csrf' => Auth::csrfToken(), 'config' => self::publicConfig()]);
        }

        if (!Config::isSetupComplete()) {
            Response::error('Setup required', 503);
        }

        if ($uri === '/api/forms/submit' && in_array($method, ['POST', 'OPTIONS'], true)) {
            Forms::handleSubmit();
        }

        if (str_starts_with($uri, '/api/plugin/')) {
            Plugins::dispatchSigned($method, $uri);
        }
        if (str_starts_with($uri, '/api/shared-preview/') || str_starts_with($uri, '/api/media/file/')) {
            SharedPreviews::dispatch($method, $uri);
        }

        $user = Auth::requireAuth();
        Auth::enforceScope($method, $uri);
        Scheduler::maybeRun();

        if (str_starts_with($uri, '/api/auth/2fa') || str_starts_with($uri, '/api/tokens')) {
            self::handleAccountSecurity($method, $uri, $user);
        }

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
                $hook = Webhooks::save(null, self::jsonBody());
                Auth::audit((int) $user['id'], 'create_webhook', (string) $hook['id']);
                Response::json($hook);
            }
            if ($id !== null && $sub === '' && $method === 'PUT') {
                Response::json(Webhooks::save($id, self::jsonBody()));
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
            $subject = (string) (self::jsonBody()['subject'] ?? '');
            Auth::audit((int) $user['id'], 'privacy_export');
            Response::json(Privacy::export($subject));
        }

        if ($uri === '/api/privacy/erase' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $subject = trim((string) (self::jsonBody()['subject'] ?? ''));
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
                Response::json(['settings' => Forms::saveSettings(self::jsonBody())]);
            }
        }

        if ($uri === '/api/auth/password' && $method === 'POST') {
            Auth::verifyCsrf();
            $body = self::jsonBody();
            $changed = Auth::changePassword(
                (int) $user['id'],
                (string) ($body['current_password'] ?? ''),
                (string) ($body['new_password'] ?? '')
            );
            Auth::audit((int) $user['id'], 'change_password', $changed['username']);
            Response::json(['ok' => true]);
        }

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
            $id = (string) (self::jsonBody()['id'] ?? '');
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
                $settings = Plugins::saveSettings($m[1], self::jsonBody());
            } catch (PluginException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'plugin_settings', $m[1]);
            Response::json(['settings' => $settings]);
        }

        if (preg_match('#^/api/plugins/([a-z][a-z0-9-]{0,40})/uninstall$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $body = self::jsonBody();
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
            $body = self::jsonBody();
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
                $section = GlobalSections::rename($id, (string) (self::jsonBody()['name'] ?? ''));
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

        if ($uri === '/api/pages' && $method === 'GET') {
            // Pages a plugin kind keeps out of the page editor stay out unless ?kind= asks for that kind.
            $kind = PageKinds::clean($_GET['kind'] ?? '');
            $listed = $kind !== '' ? PageRepository::ofKind($kind) : PageRepository::listed('pages');
            Response::json([
                'pages' => $listed,
                'kinds' => array_values(PageKinds::all()),
                'columns' => PluginListColumns::all(),
                'column_values' => (object) PluginListColumns::values($listed),
            ]);
        }

        if ($uri === '/api/pages' && $method === 'POST') {
            Auth::verifyCsrf();
            $page = PageRepository::create(self::jsonBody());
            Auth::audit((int) $user['id'], 'create_page', $page['slug']);
            Response::json(['page' => $page]);
        }

        if ($uri === '/api/pages/bulk' && $method === 'POST') {
            Auth::verifyCsrf();
            Response::json(self::bulkPages(self::jsonBody(), $user));
        }

        if ($uri === '/api/dashboard' && $method === 'GET') {
            Response::json(self::dashboard($user));
        }

        if (preg_match('#^/api/pages/(\d+)/inbound-links$#', $uri, $m) && $method === 'GET') {
            $id = (int) $m[1];
            $page = PageRepository::get($id, false);
            Response::json(['links' => (new LinkChecker())->inbound($id), 'targets' => self::redirectTargets($id, (string) $page['slug'])]);
        }

        if (preg_match('#^/api/pages/(\d+)/archive$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            $id = (int) $m[1];
            $redirectTo = trim((string) (self::jsonBody()['redirect_to'] ?? ''));
            $page = PageRepository::archive($id);
            (new Publisher())->unpublishPage($page);
            if ($redirectTo !== '') {
                // Visitors and search engines that still use the old address are sent on (301), as with a renamed page.
                try {
                    Redirects::upsert(Compiler::pageUrl((string) $page['slug']), $redirectTo, 301, 'page-removed');
                    Redirects::sync();
                } catch (InvalidArgumentException $e) {
                    Response::error($e->getMessage());
                }
            }
            Auth::audit((int) $user['id'], 'archive_page', $page['slug']);
            Response::json(['page' => PageRepository::get($id, false)]);
        }

        if (preg_match('#^/api/pages/(\d+)/duplicate$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            $page = PageRepository::duplicate((int) $m[1]);
            Auth::audit((int) $user['id'], 'duplicate_page', $page['slug']);
            Response::json(['page' => $page]);
        }

        if (preg_match('#^/api/pages/(\d+)/translate$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            $body = self::jsonBody();
            $page = Languages::translate((int) $m[1], (string) ($body['lang'] ?? ''));
            Auth::audit((int) $user['id'], 'translate_page', $page['slug']);
            Response::json(['page' => $page]);
        }

        if (preg_match('#^/api/pages/(\d+)/restore$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            $id = (int) $m[1];
            $page = PageRepository::restore($id);
            Auth::audit((int) $user['id'], 'restore_page', $page['slug']);
            Response::json(['page' => $page]);
        }

        if (preg_match('#^/api/pages/(\d+)$#', $uri, $m)) {
            $id = (int) $m[1];
            if ($method === 'GET') {
                Response::json(['page' => PageRepository::get($id)]);
            }
            if ($method === 'PUT' || $method === 'POST') {
                Auth::verifyCsrf();
                $before = PageRepository::get($id, false);
                $body = self::jsonBody();
                if (trim((string) ($body['publish_at'] ?? '')) !== '' && trim((string) ($body['publish_at'] ?? '')) !== trim((string) ($before['publish_at'] ?? ''))) {
                    // Scheduling a publish is publishing.
                    Auth::requirePermission(UserPermissions::CORE_PUBLISH);
                }
                $page = PageRepository::update($id, $body);
                Auth::audit((int) $user['id'], 'save_page', $page['slug'], self::changes($before, $page, [
                    'title', 'slug', 'template_id', 'lang', 'seo_title', 'seo_description', 'status', 'noindex',
                    'og_title', 'og_image', 'og_image_alt', 'canonical_url', 'schema_json', 'publish_at', 'unpublish_at',
                ]) + ['page_id' => $id]);
                Response::json(['page' => $page]);
            }
            if ($method === 'DELETE') {
                Auth::verifyCsrf();
                Auth::requireAdmin();
                $page = PageRepository::get($id, false);
                PageRepository::delete($id);
                (new Publisher())->unpublishPage($page);
                Auth::audit((int) $user['id'], 'delete_page', $page['slug']);
                Response::json(['ok' => true]);
            }
        }

        if (preg_match('#^/api/pages/(\d+)/preview$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            $html = (new Compiler())->compilePage((int) $m[1], true, self::jsonBody() ?: null);
            Response::json(['html' => $html]);
        }

        if (preg_match('#^/api/pages/(\d+)/preview$#', $uri, $m) && $method === 'GET') {
            $html = (new Compiler())->compilePage((int) $m[1], true);
            Response::html($html);
        }

        if (preg_match('#^/api/pages/(\d+)/link-check$#', $uri, $m) && $method === 'GET') {
            Response::json(['pages' => [(new LinkChecker())->checkPage((int) $m[1])]]);
        }

        if (preg_match('#^/api/pages/(\d+)/a11y-check$#', $uri, $m) && $method === 'GET') {
            Response::json(['pages' => [(new AccessibilityChecker())->checkPage((int) $m[1])]]);
        }

        if ($uri === '/api/a11y-check' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['pages' => (new AccessibilityChecker())->checkAll()]);
        }

        if ($uri === '/api/link-check' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['pages' => (new LinkChecker())->checkAll()]);
        }

        if (preg_match('#^/api/pages/(\d+)/publish$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            $oldSlugAction = Publisher::oldSlugAction(self::jsonBody()['old_slug_action'] ?? null);
            try {
                $published = (new Publisher())->publishPage((int) $m[1], (int) $user['id'], $oldSlugAction);
            } catch (Throwable $e) {
                self::publishFailed($e, (int) $user['id'], (int) $m[1]);
                throw $e;
            }
            Response::json($published);
        }

        if (preg_match('#^/api/pages/(\d+)/revisions$#', $uri, $m) && $method === 'GET') {
            Response::json(['revisions' => PageRepository::revisions((int) $m[1])]);
        }

        if (preg_match('#^/api/pages/(\d+)/revisions/(\d+)$#', $uri, $m) && $method === 'GET') {
            Response::json(['revision' => PageRepository::revision((int) $m[1], (int) $m[2])]);
        }

        if (preg_match('#^/api/pages/(\d+)/revisions/(\d+)/restore$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            $oldSlugAction = Publisher::oldSlugAction(self::jsonBody()['old_slug_action'] ?? null);
            Response::json((new Publisher())->restoreRevision((int) $m[1], (int) $m[2], (int) $user['id'], $oldSlugAction));
        }

        if (preg_match('#^/api/pages/(\d+)/revisions/(\d+)/meta$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            $body = self::jsonBody();
            $label = array_key_exists('label', $body) ? (string) $body['label'] : null;
            $pinned = array_key_exists('pinned', $body) ? (bool) $body['pinned'] : null;
            Response::json(['revision' => PageHistory::setRevisionMeta((int) $m[1], (int) $m[2], $label, $pinned)]);
        }

        if (preg_match('#^/api/pages/(\d+)/revisions/(\d+)/compare/(\d+)$#', $uri, $m) && $method === 'GET') {
            Response::json(['compare' => PageHistory::compare((int) $m[1], (int) $m[2], (int) $m[3])]);
        }

        if (preg_match('#^/api/pages/(\d+)/checkpoints$#', $uri, $m) && $method === 'GET') {
            Response::json(['checkpoints' => PageHistory::checkpoints((int) $m[1])]);
        }

        if (preg_match('#^/api/pages/(\d+)/checkpoints$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            $label = (string) (self::jsonBody()['label'] ?? '');
            PageRepository::get((int) $m[1], false);
            PageHistory::checkpoint((int) $m[1], PageHistory::KIND_MANUAL, (int) $user['id'], $label, true);
            Response::json(['checkpoints' => PageHistory::checkpoints((int) $m[1])]);
        }

        if (preg_match('#^/api/pages/(\d+)/checkpoints/(\d+)$#', $uri, $m) && $method === 'GET') {
            Response::json(['checkpoint' => PageHistory::checkpointRow((int) $m[1], (int) $m[2])]);
        }

        if (preg_match('#^/api/pages/(\d+)/checkpoints/(\d+)/restore$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            Response::json(PageHistory::restoreCheckpoint((int) $m[1], (int) $m[2], (int) $user['id']));
        }

        if ($uri === '/api/site/restore-points' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['restore_points' => PageHistory::restorePoints()]);
        }

        if ($uri === '/api/site/rollback' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['plan' => Publisher::planSiteRestore((string) ($_GET['at'] ?? ''))]);
        }

        if ($uri === '/api/site/rollback' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $body = self::jsonBody();
            if (($body['confirm'] ?? '') !== 'rollback') {
                Response::error('Site rollback not confirmed');
            }
            @set_time_limit(0);
            Response::json((new Publisher())->restoreSiteAt(
                Publisher::normalizeRestoreTime($body['at'] ?? ''),
                (int) $user['id'],
                Publisher::oldSlugAction($body['old_slug_action'] ?? null)
            ));
        }

        if (preg_match('#^/api/pages/(\d+)/comments$#', $uri, $m)) {
            $pageId = (int) $m[1];
            if ($method === 'GET') {
                Response::json(['comments' => Collaboration::comments($pageId)]);
            }
            if ($method === 'POST') {
                Auth::verifyCsrf();
                $body = self::jsonBody();
                $comment = Collaboration::addComment(
                    $pageId,
                    (int) $user['id'],
                    self::stringField($body, 'body'),
                    isset($body['block_id']) ? (int) $body['block_id'] : null,
                    isset($body['parent_id']) ? (int) $body['parent_id'] : null
                );
                Response::json(['comment' => $comment]);
            }
        }

        if (preg_match('#^/api/comments/(\d+)$#', $uri, $m)) {
            $id = (int) $m[1];
            if ($method === 'PUT' || $method === 'POST') {
                Auth::verifyCsrf();
                Response::json(['comment' => Collaboration::editComment($id, $user, self::stringField(self::jsonBody(), 'body'))]);
            }
            if ($method === 'DELETE') {
                Auth::verifyCsrf();
                Collaboration::deleteComment($id, $user);
                Response::json(['ok' => true]);
            }
        }

        if (preg_match('#^/api/comments/(\d+)/resolve$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            $resolved = (self::jsonBody()['resolved'] ?? true) !== false;
            Response::json(['comment' => Collaboration::resolveComment((int) $m[1], (int) $user['id'], $resolved)]);
        }

        if (preg_match('#^/api/pages/(\d+)/review$#', $uri, $m)) {
            $pageId = (int) $m[1];
            if ($method === 'GET') {
                Response::json(Collaboration::reviewStatus($pageId, $user));
            }
            if ($method === 'POST') {
                Auth::verifyCsrf();
                $body = self::jsonBody();
                $action = self::stringField($body, 'action');
                $note = self::stringField($body, 'note');
                if ($action === 'request') {
                    Collaboration::requestReview($pageId, (int) $user['id'], $note);
                    Auth::audit((int) $user['id'], 'request_review', PageRepository::get($pageId, false)['slug']);
                } elseif ($action === 'approve' || $action === 'changes') {
                    Auth::requireAdmin();
                    Collaboration::decide($pageId, (int) $user['id'], $action === 'approve', $note);
                    Auth::audit((int) $user['id'], $action === 'approve' ? 'approve_page' : 'request_page_changes', PageRepository::get($pageId, false)['slug']);
                } elseif ($action === 'cancel') {
                    Collaboration::cancelReview($pageId, $user);
                } else {
                    Response::error('Unknown review action');
                }
                Response::json(Collaboration::reviewStatus($pageId, $user));
            }
        }

        if ($uri === '/api/reviews' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['reviews' => Collaboration::pendingReviews()]);
        }

        if (preg_match('#^/api/pages/(\d+)/presence$#', $uri, $m) && in_array($method, ['POST', 'DELETE'], true)) {
            Auth::verifyCsrf();
            if ($method === 'DELETE') {
                Collaboration::leave((int) $m[1], (int) $user['id']);
                Response::json(['ok' => true]);
            }
            Response::json(Collaboration::heartbeat((int) $m[1], (int) $user['id']));
        }

        if ($uri === '/api/find' && $method === 'POST') {
            Auth::requireAdmin();
            $body = self::jsonBody();
            Response::json(FindReplace::search(self::stringField($body, 'needle'), self::findOptions($body)));
        }

        if ($uri === '/api/replace' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $body = self::jsonBody();
            $only = array_values(array_filter(array_map('strval', is_array($body['only'] ?? null) ? $body['only'] : []), static fn (string $k): bool => preg_match('/^(page:\d+:field:[a-z_]+|block:\d+:.+)$/', $k) === 1));
            $result = FindReplace::replace(self::stringField($body, 'needle'), (string) ($body['replacement'] ?? ''), self::findOptions($body), $only, (int) $user['id']);
            Auth::audit((int) $user['id'], 'find_replace', mb_substr(self::stringField($body, 'needle'), 0, 60), $result);
            Response::json(['ok' => true] + $result);
        }

        if ($uri === '/api/trash' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['items' => Trash::items(), 'days' => Trash::days()]);
        }

        if ($uri === '/api/trash' && $method === 'DELETE') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $count = Trash::empty();
            Auth::audit((int) $user['id'], 'empty_trash', null, ['count' => $count]);
            Response::json(['ok' => true, 'removed' => $count]);
        }

        if (preg_match('#^/api/trash/(\d+)/restore$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $restored = Trash::restore((int) $m[1]);
            Auth::audit((int) $user['id'], 'restore_from_trash', (string) ($restored['page']['slug'] ?? $restored['media']['path'] ?? $m[1]), ['type' => $restored['type']]);
            Response::json(['ok' => true] + $restored);
        }

        if (preg_match('#^/api/trash/(\d+)$#', $uri, $m) && $method === 'DELETE') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            Trash::purge((int) $m[1]);
            Auth::audit((int) $user['id'], 'purge_trash_item', $m[1]);
            Response::json(['ok' => true]);
        }

        if ($uri === '/api/system' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(SystemHealth::report() + ['log' => ErrorLog::recent(50)]);
        }

        if ($uri === '/api/system/log' && $method === 'DELETE') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            ErrorLog::clear();
            Auth::audit((int) $user['id'], 'clear_error_log');
            Response::json(['ok' => true]);
        }

        if ($uri === '/api/publish-all' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            try {
                $published = (new Publisher())->publishAll((int) $user['id'], !empty(self::jsonBody()['full']));
            } catch (Throwable $e) {
                self::publishFailed($e, (int) $user['id']);
                throw $e;
            }
            Response::json($published);
        }

        // Publish all in steps, for a progress bar: start lists the pages, batch publishes some of them, finish
        // writes the sitemap and runs the deploys. /api/publish-all does the same in one request.
        if ($uri === '/api/publish-all/start' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $pages = array_map(static fn (array $p): array => ['id' => (int) $p['id'], 'title' => (string) $p['title']], PageRepository::active());
            Response::json(['pages' => $pages, 'full' => !empty(self::jsonBody()['full'])]);
        }

        if ($uri === '/api/publish-all/batch' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $body = self::jsonBody();
            $ids = array_values(array_filter(array_map('intval', is_array($body['ids'] ?? null) ? $body['ids'] : []), static fn (int $id): bool => $id > 0));
            try {
                $results = (new Publisher())->publishBatch(array_slice($ids, 0, 200), (int) $user['id'], !empty($body['full']));
            } catch (Throwable $e) {
                self::publishFailed($e, (int) $user['id']);
                throw $e;
            }
            Response::json(['results' => array_map(static fn (array $r): array => [
                'path' => $r['path'], 'skipped' => !empty($r['skipped']), 'title' => (string) ($r['page']['title'] ?? ''),
            ], $results)]);
        }

        if ($uri === '/api/publish-all/finish' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $body = self::jsonBody();
            $ids = array_values(array_filter(array_map('intval', is_array($body['ids'] ?? null) ? $body['ids'] : []), static fn (int $id): bool => $id > 0));
            try {
                $done = (new Publisher())->finishAll((int) $user['id'], $ids);
            } catch (Throwable $e) {
                self::publishFailed($e, (int) $user['id']);
                throw $e;
            }
            unset($done['pages']);
            Response::json($done);
        }

        if ($uri === '/api/publish-preflight' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json((new PublishPreflight())->run());
        }

        if (preg_match('#^/api/pages/(\d+)/shares$#', $uri, $m)) {
            $pageId = (int) $m[1];
            if ($method === 'GET') {
                PageRepository::get($pageId, false);
                Response::json(['links' => SharedPreviews::list($pageId)]);
            }
            if ($method === 'POST') {
                Auth::verifyCsrf();
                Auth::requirePermission(UserPermissions::CORE_PUBLISH);
                $body = self::jsonBody();
                $ttl = (int) ($body['ttl'] ?? SignedLinks::DEFAULT_TTL);
                $link = SharedPreviews::create($pageId, $ttl, trim((string) ($body['label'] ?? '')));
                Auth::audit((int) $user['id'], 'share_preview', (string) PageRepository::get($pageId, false)['slug']);
                Response::json($link);
            }
        }

        if (preg_match('#^/api/pages/(\d+)/shares/(\d+)$#', $uri, $m) && $method === 'DELETE') {
            Auth::verifyCsrf();
            Auth::requirePermission(UserPermissions::CORE_PUBLISH);
            Response::json(['ok' => SharedPreviews::revoke((int) $m[2])]);
        }

        if ($uri === '/api/templates' && $method === 'GET') {
            Response::json(['templates' => TemplateRepository::all()]);
        }

        if ($uri === '/api/templates' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $template = TemplateRepository::save(self::jsonBody());
            Auth::audit((int) $user['id'], 'save_template', (string) ($template['name'] ?? $template['slug'] ?? ''), ['template_id' => (int) ($template['id'] ?? 0)]);
            Response::json(['template' => $template]);
        }

        if (preg_match('#^/api/templates/(\d+)/duplicate$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $template = TemplateRepository::duplicate((int) $m[1]);
            Auth::audit((int) $user['id'], 'save_template', (string) ($template['name'] ?? $template['slug'] ?? ''), ['duplicated_from' => (int) $m[1]]);
            Response::json(['template' => $template]);
        }

        if (preg_match('#^/api/templates/(\d+)$#', $uri, $m)) {
            Auth::requireAdmin();
            $id = (int) $m[1];
            if ($method === 'GET') {
                Response::json(['template' => TemplateRepository::get($id)]);
            }
            if ($method === 'PUT' || $method === 'POST') {
                Auth::verifyCsrf();
                $body = self::jsonBody();
                $body['id'] = $id;
                $template = TemplateRepository::save($body);
                Auth::audit((int) $user['id'], 'save_template', (string) ($template['name'] ?? $template['slug'] ?? ''), ['template_id' => $id]);
                Response::json(['template' => $template]);
            }
            if ($method === 'DELETE') {
                Auth::verifyCsrf();
                $gone = TemplateRepository::get($id);
                TemplateRepository::delete($id);
                Auth::audit((int) $user['id'], 'delete_template', (string) ($gone['name'] ?? $gone['slug'] ?? $id));
                Response::json(['ok' => true]);
            }
        }

        if ($uri === '/api/block-types' && $method === 'GET') {
            Response::json(['block_types' => BlockTypeRepository::all()]);
        }

        if (preg_match('#^/api/block-types/(\d+)/sample$#', $uri, $m) && $method === 'GET') {
            $type = BlockTypeRepository::get((int) $m[1]);
            Response::html((new Compiler())->compileBlockSample($type));
        }

        if ($uri === '/api/block-types' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $type = BlockTypeRepository::save(self::jsonBody());
            Auth::audit((int) $user['id'], 'save_block_type', (string) ($type['name'] ?? $type['slug'] ?? ''), ['block_type_id' => (int) ($type['id'] ?? 0)]);
            Response::json(['block_type' => $type]);
        }

        if (preg_match('#^/api/block-types/(\d+)/duplicate$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $type = BlockTypeRepository::duplicate((int) $m[1]);
            Auth::audit((int) $user['id'], 'save_block_type', (string) ($type['name'] ?? $type['slug'] ?? ''), ['duplicated_from' => (int) $m[1]]);
            Response::json(['block_type' => $type]);
        }

        if (preg_match('#^/api/block-types/(\d+)$#', $uri, $m)) {
            $id = (int) $m[1];
            if ($method === 'GET') {
                Response::json(['block_type' => BlockTypeRepository::get($id)]);
            }
            if ($method === 'PUT' || $method === 'POST') {
                Auth::verifyCsrf();
                Auth::requireAdmin();
                $body = self::jsonBody();
                $body['id'] = $id;
                $type = BlockTypeRepository::save($body);
                Auth::audit((int) $user['id'], 'save_block_type', (string) ($type['name'] ?? $type['slug'] ?? ''), ['block_type_id' => $id]);
                Response::json(['block_type' => $type]);
            }
            if ($method === 'DELETE') {
                Auth::verifyCsrf();
                Auth::requireAdmin();
                $gone = BlockTypeRepository::get($id);
                BlockTypeRepository::delete($id);
                Auth::audit((int) $user['id'], 'delete_block_type', (string) ($gone['name'] ?? $gone['slug'] ?? $id));
                Response::json(['ok' => true]);
            }
        }

        if ($uri === '/api/design' && $method === 'GET') {
            Response::json([
                'tokens' => DesignRepository::tokens(),
                'stylesheets' => DesignRepository::stylesheets(),
                'scripts' => DesignRepository::scripts(),
                'chrome' => DesignRepository::chrome(),
                'toolchain' => ToolchainRepository::settings(),
            ]);
        }

        if ($uri === '/api/navigation' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(self::navigationPayload());
        }

        if ($uri === '/api/navigation' && $method === 'PUT') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            NavRepository::save(self::jsonBody());
            Auth::audit((int) $user['id'], 'save_navigation');
            Response::json(self::navigationPayload());
        }

        if ($uri === '/api/design/chrome' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['chrome' => DesignRepository::chrome()]);
        }

        if ($uri === '/api/design/chrome' && $method === 'PUT') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $chrome = DesignRepository::saveChrome(self::jsonBody());
            Auth::audit((int) $user['id'], 'save_chrome', 'header & footer');
            Response::json(['chrome' => $chrome]);
        }

        if ($uri === '/api/design/chrome/render' && $method === 'POST') {
            // Preset settings as editable HTML, for "Switch to custom HTML".
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $layout = ChromeLayouts::normalize(self::jsonBody()['layout'] ?? []);
            Response::json([
                'header_html' => ChromeLayouts::renderHeader($layout['header']),
                'footer_html' => ChromeLayouts::renderFooter($layout['footer']),
            ]);
        }

        if ($uri === '/api/design/fonts/usage' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['usage' => Fonts::usageReport()]);
        }

        if ($uri === '/api/design/fonts/google' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $b = self::jsonBody();
            try {
                $fonts = Fonts::importGoogle((string) ($b['family'] ?? ''), is_array($b['weights'] ?? null) ? $b['weights'] : [400, 700], !empty($b['italic']), is_array($b['subsets'] ?? null) ? $b['subsets'] : ['latin'], (int) $user['id']);
            } catch (PluginException $e) {
                Response::error('Could not download the font: ' . $e->getMessage(), 502);
            }
            Auth::audit((int) $user['id'], 'import_google_font', (string) ($b['family'] ?? ''));
            Response::json(['fonts' => $fonts]);
        }

        if ($uri === '/api/design/fonts') {
            Auth::requireAdmin();
            if ($method === 'GET') {
                Response::json(['fonts' => Fonts::settings()]);
            }
            if ($method === 'PUT') {
                Auth::verifyCsrf();
                $fonts = Fonts::save(self::jsonBody());
                Auth::audit((int) $user['id'], 'save_fonts', (string) count($fonts['files']) . ' files');
                Response::json(['fonts' => $fonts]);
            }
        }

        if ($uri === '/api/site-texts') {
            Auth::requireAdmin();
            if ($method === 'GET') {
                Response::json(['site_texts' => SiteTexts::settings()]);
            }
            if ($method === 'PUT') {
                Auth::verifyCsrf();
                $texts = SiteTexts::save(self::jsonBody());
                Auth::audit((int) $user['id'], 'save_site_texts', $texts['preset']);
                Response::json(['site_texts' => $texts]);
            }
        }

        if ($uri === '/api/site-details') {
            Auth::requireAdmin();
            if ($method === 'GET') {
                Response::json(['site_details' => SiteDetails::settings()]);
            }
            if ($method === 'PUT') {
                Auth::verifyCsrf();
                $details = SiteDetails::save(self::jsonBody());
                Auth::audit((int) $user['id'], 'save_site_details', '');
                Response::json(['site_details' => $details]);
            }
        }

        if ($uri === '/api/external-links') {
            Auth::requireAdmin();
            if ($method === 'GET') {
                Response::json(ExternalLinks::payload());
            }
            if ($method === 'POST') {
                Auth::verifyCsrf();
                Response::json(ExternalLinks::payload(ExternalLinks::run()));
            }
        }

        if ($uri === '/api/site-tools') {
            Auth::requireAdmin();
            if ($method === 'GET') {
                Response::json(SiteTools::payload());
            }
            if ($method === 'PUT') {
                Auth::verifyCsrf();
                $report = SiteTools::save(self::jsonBody(), new Publisher());
                Auth::audit((int) $user['id'], 'save_site_tools', implode(', ', array_keys(array_filter($report, static fn ($r) => $r === 'written' || $r === 'removed'))));
                Response::json(SiteTools::payload($report));
            }
        }

        if ($uri === '/api/design/tokens' && $method === 'PUT') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $body = self::jsonBody();
            $tokens = DesignRepository::saveTokens($body['tokens'] ?? $body);
            Auth::audit((int) $user['id'], 'save_tokens', 'design tokens');
            Response::json(['tokens' => $tokens]);
        }

        if ($uri === '/api/design/toolchain' && $method === 'PUT') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $toolchain = ToolchainRepository::save(self::jsonBody());
            Auth::audit((int) $user['id'], 'save_toolchain');
            Response::json(['toolchain' => $toolchain]);
        }

        if ($uri === '/api/design/stylesheets' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $sheet = DesignRepository::saveStylesheet(self::jsonBody());
            Auth::audit((int) $user['id'], 'save_stylesheet', (string) ($sheet['name'] ?? ''));
            Response::json(['stylesheet' => $sheet]);
        }

        if (preg_match('#^/api/design/stylesheets/(\d+)$#', $uri, $m) && ($method === 'PUT' || $method === 'POST')) {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $body = self::jsonBody();
            $body['id'] = (int) $m[1];
            $sheet = DesignRepository::saveStylesheet($body);
            Auth::audit((int) $user['id'], 'save_stylesheet', (string) ($sheet['name'] ?? ''));
            Response::json(['stylesheet' => $sheet]);
        }

        if (preg_match('#^/api/design/stylesheets/(\d+)$#', $uri, $m) && $method === 'DELETE') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            DesignRepository::deleteStylesheet((int) $m[1]);
            Auth::audit((int) $user['id'], 'delete_stylesheet', (string) $m[1]);
            Response::json(['ok' => true]);
        }

        if ($uri === '/api/design/scripts' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $script = DesignRepository::saveScript(self::jsonBody());
            Auth::audit((int) $user['id'], 'save_script', (string) ($script['name'] ?? ''));
            Response::json(['script' => $script]);
        }

        if (preg_match('#^/api/design/scripts/(\d+)$#', $uri, $m) && ($method === 'PUT' || $method === 'POST')) {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $body = self::jsonBody();
            $body['id'] = (int) $m[1];
            $script = DesignRepository::saveScript($body);
            Auth::audit((int) $user['id'], 'save_script', (string) ($script['name'] ?? ''));
            Response::json(['script' => $script]);
        }

        if (preg_match('#^/api/design/scripts/(\d+)$#', $uri, $m) && $method === 'DELETE') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            DesignRepository::deleteScript((int) $m[1]);
            Auth::audit((int) $user['id'], 'delete_script', (string) $m[1]);
            Response::json(['ok' => true]);
        }

        if (str_starts_with($uri, '/api/media')) {
            self::handleMedia($method, $uri, $user);
        }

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
                $body = self::jsonBody();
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
                $body = self::jsonBody();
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
                $profile = UserProfiles::save((int) $m[1], self::jsonBody());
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
                $body = self::jsonBody();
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
            $body = self::jsonBody();
            $newUser = Auth::createUser(
                self::stringField($body, 'username'),
                self::stringField($body, 'password'),
                self::stringField($body, 'role', 'editor')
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
            $body = self::jsonBody();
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
            $email = Auth::setEmail((int) $m[1], (string) (self::jsonBody()['email'] ?? ''));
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

        if (str_starts_with($uri, '/api/server')) {
            self::handleServer($method, $uri, $user);
        }

        if ($uri === '/api/redirects' || str_starts_with($uri, '/api/redirects/')) {
            self::handleRedirects($method, $uri, $user);
        }

        if ($uri === '/api/notifications' || str_starts_with($uri, '/api/notifications/')) {
            self::handleNotifications($method, $uri, $user);
        }

        if ($uri === '/api/deploy' || str_starts_with($uri, '/api/deploy/')) {
            self::handleDeploy($method, $uri, $user);
        }

        if ($uri === '/api/settings' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['settings' => self::settingsPayload()]);
        }

        if ($uri === '/api/schedule' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['schedule' => Scheduler::status() + ['token' => Scheduler::token()]]);
        }

        if ($uri === '/api/schedule/token' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            Scheduler::regenerateToken();
            Response::json(['schedule' => Scheduler::status() + ['token' => Scheduler::token()]]);
        }

        if ($uri === '/api/languages' && $method === 'GET') {
            Response::json(['languages' => Languages::settings()]);
        }

        if ($uri === '/api/languages' && $method === 'PUT') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $settings = Languages::save(self::jsonBody());
            Auth::audit((int) $user['id'], 'languages', implode(',', array_column($settings['items'], 'code')));
            Response::json(['languages' => $settings]);
        }

        if ($uri === '/api/site-files' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(SiteFiles::payload());
        }

        if ($uri === '/api/site-files' && $method === 'PUT') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $report = SiteFiles::save(self::jsonBody(), new Publisher());
            Auth::audit((int) $user['id'], 'site_files', implode(', ', array_keys(array_filter($report, static fn ($r) => $r === 'written' || $r === 'removed'))));
            Response::json(SiteFiles::payload($report));
        }

        if ($uri === '/api/settings/browse' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json($pathBrowser->browse($_GET['path'] ?? null));
        }

        if ($uri === '/api/settings/update' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            if (!isset($_FILES['file'])) {
                Response::error('file required');
            }
            $result = Updater::applyUpload($_FILES['file']);
            Auth::audit((int) $user['id'], 'update_sneeze', $result['version']);
            Response::json($result);
        }

        if ($uri === '/api/settings/update/github' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['settings' => GitHubUpdater::settings(), 'current' => Version::current()]);
        }

        if (in_array($uri, ['/api/settings/update/github/check', '/api/settings/update/github/install'], true) && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $body = self::jsonBody();
            $channel = (string) ($body['channel'] ?? 'stable');
            $tag = trim((string) ($body['tag'] ?? ''));
            if (!in_array($channel, GitHubUpdater::CHANNELS, true)) {
                Response::error('Unknown update channel');
            }
            if ($channel === 'tag' && !GitHubUpdater::validTag($tag)) {
                Response::error('Enter a tag, for example v2.0.0');
            }
            // Remember the choice so the picker opens on it next time.
            Config::set('update_channel', $channel);
            Config::set('update_tag', $channel === 'tag' ? $tag : '');
            Config::save();
            try {
                if ($uri === '/api/settings/update/github/check') {
                    Response::json(GitHubUpdater::check($channel, $tag));
                }
                $result = GitHubUpdater::install($channel, $tag);
            } catch (RuntimeException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'update_sneeze', $result['version'] . ' (GitHub ' . $result['tag'] . ')');
            Response::json($result);
        }

        if ($uri === '/api/activity' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(ActivityLog::query($_GET) + ActivityLog::facets());
        }

        if ($uri === '/api/activity/export' && $method === 'GET') {
            Auth::requireAdmin();
            Auth::audit((int) $user['id'], 'export_activity');
            $out = fopen('php://temp', 'w+');
            fputcsv($out, ['time (UTC)', 'user', 'category', 'source', 'action', 'target', 'ip', 'details'], ',', '"', '');
            foreach (ActivityLog::export($_GET) as $e) {
                // A leading = + - @ would be run as a formula by a spreadsheet.
                $cell = static fn ($v) => is_string($v) && $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false ? "'" . $v : (string) $v;
                fputcsv($out, [
                    $e['created_at'], $cell($e['username'] ?? ''), $e['category'], $e['source'], $cell($e['action']),
                    $cell($e['target'] ?? ''), $e['ip'], $e['details'] ? $cell(json_encode($e['details'], JSON_UNESCAPED_UNICODE)) : '',
                ], ',', '"', '');
            }
            rewind($out);
            $csv = (string) stream_get_contents($out);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="sneeze-activity-' . gmdate('Ymd') . '.csv"');
            echo $csv;
            exit;
        }

        if ($uri === '/api/starters' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['themes' => Starter::themes()]);
        }

        if ($uri === '/api/starters/apply' && $method === 'POST') {
            Auth::requireAdmin();
            Auth::verifyCsrf();
            $body = self::jsonBody();
            try {
                $result = Starter::apply((string) ($body['theme'] ?? ''), !empty($body['sample']));
            } catch (InvalidArgumentException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'apply_starter_theme', $result['theme']);
            Response::json($result);
        }

        if ($uri === '/api/theme/export' && $method === 'GET') {
            Auth::requireAdmin();
            $parts = isset($_GET['parts']) && $_GET['parts'] !== '' ? explode(',', (string) $_GET['parts']) : null;
            $pack = ThemePack::export($parts, trim((string) ($_GET['name'] ?? '')));
            $slug = TemplateRepository::slug((string) $pack['name']) ?: 'theme';
            http_response_code(200);
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: no-store');
            header('Content-Disposition: attachment; filename="' . $slug . '.sneeze-theme.json"');
            echo json_encode($pack, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($uri === '/api/theme/import' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $body = self::jsonBody();
            $apply = !empty($body['apply']);
            try {
                $result = ThemePack::import(
                    is_array($body['pack'] ?? null) ? $body['pack'] : [],
                    isset($body['parts']) && is_array($body['parts']) ? $body['parts'] : null,
                    (string) ($body['mode'] ?? 'skip'),
                    $apply
                );
            } catch (InvalidArgumentException $e) {
                Response::error($e->getMessage());
            }
            if ($apply) {
                Auth::audit((int) $user['id'], 'import_theme', (string) count($result['plan']));
            }
            Response::json($result + ['contents' => ThemePack::contents(is_array($body['pack'] ?? null) ? $body['pack'] : [])]);
        }

        if ($uri === '/api/backup' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json([
                'safety_backups' => SiteBackup::safetyBackups(),
                'max_upload_bytes' => SiteBackup::maxUploadBytes(),
                'zip_available' => class_exists('ZipArchive'),
                'schedule' => BackupSchedule::status(),
                'scheduled' => BackupSchedule::list(),
                'targets' => Deploy::all('backup'),
                'types' => array_values(array_filter(Deploy::typeCatalog(), static fn (array $t): bool => in_array($t['type'], Deploy::BACKUP_TYPES, true))),
            ]);
        }

        if ($uri === '/api/backup/schedule' && $method === 'PUT') {
            Auth::requireAdmin();
            Auth::verifyCsrf();
            try {
                $schedule = BackupSchedule::save(self::jsonBody());
            } catch (InvalidArgumentException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'backup_schedule_save', $schedule['frequency']);
            Response::json(['schedule' => BackupSchedule::status()]);
        }

        if ($uri === '/api/backup/run' && $method === 'POST') {
            Auth::requireAdmin();
            Auth::verifyCsrf();
            try {
                $result = BackupSchedule::run('manual', (int) $user['id']);
            } catch (Throwable $e) {
                Response::error($e->getMessage(), 500);
            }
            Response::json(['result' => $result, 'schedule' => BackupSchedule::status(), 'scheduled' => BackupSchedule::list(), 'targets' => Deploy::all('backup')]);
        }

        if (preg_match('#^/api/backup/scheduled/([A-Za-z0-9.-]+)$#', $uri, $m) && $method === 'GET') {
            Auth::requireAdmin();
            $path = BackupSchedule::path($m[1]);
            if ($path === null) {
                Response::error('Not found', 404);
            }
            SiteBackup::send($path, $m[1], false);
        }

        if ($uri === '/api/backup/download' && $method === 'GET') {
            Auth::requireAdmin();
            try {
                $zipPath = SiteBackup::create();
            } catch (RuntimeException $e) {
                Response::error($e->getMessage(), 500);
            }
            Auth::audit((int) $user['id'], 'download_site_backup');
            SiteBackup::send($zipPath, SiteBackup::downloadName(), true);
        }

        if (preg_match('#^/api/backup/safety/([A-Za-z0-9.-]+)$#', $uri, $m) && $method === 'GET') {
            Auth::requireAdmin();
            $path = SiteBackup::safetyPath($m[1]);
            if ($path === null) {
                Response::error('Not found', 404);
            }
            SiteBackup::send($path, $m[1], false);
        }

        if ($uri === '/api/backup/restore' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $file = $_FILES['file'] ?? null;
            if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $code = is_array($file) ? (int) ($file['error'] ?? 0) : UPLOAD_ERR_NO_FILE;
                Response::error(in_array($code, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                    ? 'Backup is larger than this server accepts (PHP upload_max_filesize / post_max_size)'
                    : 'Choose a backup zip to upload');
            }
            if (($_POST['confirm'] ?? '') !== 'restore') {
                Response::error('Restore not confirmed');
            }
            @set_time_limit(0);
            try {
                $result = SiteBackup::restore((string) $file['tmp_name']);
            } catch (RuntimeException $e) {
                Response::error($e->getMessage());
            }
            // User ids in the restored database may belong to someone else: sign in again.
            Auth::logout();
            Response::json(['ok' => true, 'relogin' => true] + $result);
        }

        if ($uri === '/api/settings' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $body = self::jsonBody();
            if (isset($body['site_root'])) {
                $siteRoot = self::stringField($body, 'site_root');
                $pathBrowser->validateSiteRoot($siteRoot);
                Config::set('site_root', realpath($siteRoot));
            }
            if (isset($body['site_web_base'])) {
                Config::set('site_web_base', Config::normalizeWebBase(self::stringField($body, 'site_web_base')));
            }
            if (isset($body['upload_dir'])) {
                Config::set('upload_dir', Config::sanitizeUploadDir(self::stringField($body, 'upload_dir')));
            }
            if (isset($body['backup_retention'])) {
                Config::set('backup_retention', max(1, min(500, (int) $body['backup_retention'])));
            }
            if (isset($body['site_title'])) {
                Config::set('site_title', Config::normalizeTitle(self::stringField($body, 'site_title')));
            }
            if (array_key_exists('visual_editors', $body)) {
                Config::set('visual_editors', (bool) $body['visual_editors']);
            }
            if (array_key_exists('rich_editor', $body)) {
                $editor = is_string($body['rich_editor']) ? $body['rich_editor'] : '';
                Config::set('rich_editor', preg_match('/^[a-z][a-z0-9-]{1,30}$/', $editor) === 1 ? $editor : 'quill');
            }
            if (array_key_exists('review_mode', $body)) {
                Config::set('review_mode', Collaboration::normalizeMode($body['review_mode']));
            }
            if (array_key_exists('studio_pro_for_editors', $body)) {
                Config::set('studio_pro_for_editors', (bool) $body['studio_pro_for_editors']);
            }
            if (isset($body['inline_image_max_bytes'])) {
                Config::set('inline_image_max_bytes', Config::normalizeInlineImageMaxBytes($body['inline_image_max_bytes']));
            }
            if (isset($body['media_audio_max_mb'])) {
                Config::set('media_audio_max_mb', Config::normalizeMediaAudioMaxMb($body['media_audio_max_mb']));
            }
            if (array_key_exists('image_optimize', $body)) {
                Config::set('image_optimize', (bool) $body['image_optimize']);
            }
            foreach (['image_avif', 'image_lazy'] as $flag) {
                if (array_key_exists($flag, $body)) {
                    Config::set($flag, (bool) $body[$flag]);
                }
            }
            if (isset($body['image_max_width'])) {
                Config::set('image_max_width', Config::normalizeImageMaxWidth($body['image_max_width']));
            }
            Config::save();
            Auth::audit((int) $user['id'], 'save_settings', implode(', ', array_keys($body)));
            Response::json(['settings' => self::settingsPayload()]);
        }

        Response::error('Not found', 404);
    }

    /**
     * Last resort for an exception no route caught: answer JSON instead of a PHP
     * error page. Validation errors keep their message; anything unexpected is
     * logged and reported without internals (no SQL or stack traces).
     */
    /** Two-factor login and API token management. Browser sessions only (see Auth::enforceScope). */
    private static function handleAccountSecurity(string $method, string $uri, array $user): void
    {
        $uid = (int) $user['id'];

        if ($uri === '/api/auth/2fa' && $method === 'GET') {
            Response::json(Auth::twoFactorStatus($uid));
        }
        if ($uri === '/api/auth/2fa/setup' && $method === 'POST') {
            Auth::verifyCsrf();
            $body = self::jsonBody();
            Response::json(Auth::beginTwoFactor($uid, (string) ($body['password'] ?? ''), (string) Config::get('site_title', 'Sneeze')));
        }
        if ($uri === '/api/auth/2fa/enable' && $method === 'POST') {
            Auth::verifyCsrf();
            $body = self::jsonBody();
            $codes = Auth::enableTwoFactor($uid, (string) ($body['code'] ?? ''));
            Auth::audit($uid, 'enable_2fa');
            Response::json(['ok' => true, 'recovery_codes' => $codes]);
        }
        if ($uri === '/api/auth/2fa/recovery' && $method === 'POST') {
            Auth::verifyCsrf();
            $body = self::jsonBody();
            $codes = Auth::regenerateRecoveryCodes($uid, (string) ($body['password'] ?? ''), (string) ($body['code'] ?? ''));
            Auth::audit($uid, 'regenerate_recovery_codes');
            Response::json(['recovery_codes' => $codes]);
        }
        if ($uri === '/api/auth/2fa/disable' && $method === 'POST') {
            Auth::verifyCsrf();
            $body = self::jsonBody();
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
            $body = self::jsonBody();
            $days = isset($body['expires_in_days']) && $body['expires_in_days'] !== '' && $body['expires_in_days'] !== null
                ? (int) $body['expires_in_days'] : null;
            $made = ApiTokens::create(
                $user,
                self::stringField($body, 'name'),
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
     * Remember where the studio lives, from a signed-in admin's own request, so emailed links point there
     * and never at a Host header someone else supplied.
     *
     * @param array<string, mixed> $user
     */
    private static function rememberAdminOrigin(array $user): void
    {
        if (($user['role'] ?? '') !== 'admin') {
            return;
        }
        $origin = Config::sneezeOrigin();
        if ($origin === '' || Config::get('admin_origin', '') === $origin) {
            return;
        }
        Config::set('admin_origin', $origin);
        try {
            Config::save();
        } catch (RuntimeException) {
            // The origin is only a convenience for reset emails; never fail a sign-in over it.
        }
    }

    /**
     * @param array<string, mixed> $body
     * @return array{case: bool, whole: bool, scope: string}
     */
    private static function findOptions(array $body): array
    {
        $scope = (string) ($body['scope'] ?? 'all');
        return [
            'case' => !empty($body['case']),
            'whole' => !empty($body['whole']),
            'scope' => in_array($scope, ['all', 'blocks', 'fields'], true) ? $scope : 'all',
        ];
    }

    /** Keep a record of a publish that blew up, so it is still there after the toast is gone. */
    private static function publishFailed(Throwable $e, int $userId, ?int $pageId = null): void
    {
        $slug = '';
        if ($pageId !== null) {
            $stmt = Database::pdo()->prepare('SELECT slug FROM pages WHERE id = ?');
            $stmt->execute([$pageId]);
            $slug = (string) ($stmt->fetchColumn() ?: '');
        }
        Notifications::tryAdd($pageId !== null ? 'Publishing a page failed' : 'Publishing the site failed', [
            'kind' => 'publish.failed', 'level' => 'error', 'audience' => 'user', 'user_id' => $userId,
            'body' => ($slug !== '' ? $slug . ': ' : '') . $e->getMessage(),
            'link' => $slug !== '' ? 'pages/' . rawurlencode($slug) : '',
        ]);
    }

    /**
     * Notification center routes: the signed-in user's list, read state and dismissals.
     *
     * @param array<string, mixed> $user
     */
    private static function handleNotifications(string $method, string $uri, array $user): void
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
            $body = self::jsonBody();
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

    public static function failed(Throwable $e): void
    {
        if ($e instanceof PluginException || $e instanceof InvalidArgumentException) {
            $status = 400;
            $message = $e->getMessage();
        } elseif ($e instanceof RuntimeException && !$e instanceof PDOException) {
            $status = 500;
            $message = $e->getMessage();
        } else {
            $status = 500;
            $message = 'Internal error.';
        }
        $ref = ErrorLog::log('API', $e);
        if ($status >= 500 && $message === 'Internal error.') {
            $message = 'Internal error (reference ' . $ref . '). Admins find the details in Settings → Updates & system.';
        }
        if (headers_sent()) {
            return;
        }
        Response::error($message !== '' ? $message : 'Request failed', $status);
    }

    /** Settings as the Settings workspace reads them. */
    private static function settingsPayload(): array
    {
        $settings = Config::all();
        // Secrets stay in config.json; the studio only needs to know whether they are set.
        foreach (['forms_captcha_secret', 'cron_token'] as $secret) {
            unset($settings[$secret]);
        }
        $settings['version'] = Version::current();
        $settings['image_support'] = ImageOptimizer::support();
        return $settings;
    }

    /**
     * A string from the JSON body. Numbers are accepted as text; arrays, objects
     * and other types are rejected instead of being cast to "Array".
     */
    private static function stringField(array $body, string $key, string $default = ''): string
    {
        if (!array_key_exists($key, $body) || $body[$key] === null) {
            return $default;
        }
        $value = $body[$key];
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        Response::error($key . ' must be text');
        return $default;
    }

    /** Settings → Server rules: the site's .htaccess and its nginx/Caddy/Traefik equivalents. */
    private static function handleServer(string $method, string $uri, array $user): void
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
            $body = self::jsonBody();
            Response::json(['rules' => ServerConfig::rules((string) ($body['content'] ?? ''))]);
        }

        $isSave = $uri === '/api/server/htaccess' && $method === 'PUT';
        $isRestore = $uri === '/api/server/htaccess/restore' && $method === 'POST';
        if ($isSave || $isRestore) {
            Auth::verifyCsrf();
            $body = self::jsonBody();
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
    private static function handleRedirects(string $method, string $uri, array $user): void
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
        $body = self::jsonBody();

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

    /** Settings → Deploy: targets, test connection, deploy now, and the deploy log. */
    private static function handleDeploy(string $method, string $uri, array $user): void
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
                $target = Deploy::save(self::jsonBody(), null);
            } catch (InvalidArgumentException | DeployException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'deploy_target_add', $target['name']);
            Response::json(['target' => $target], 201);
        }

        if ($uri === '/api/deploy/test' && $method === 'POST') {
            Auth::verifyCsrf();
            $body = self::jsonBody();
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
            $body = self::jsonBody();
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
                    $target = Deploy::save(self::jsonBody(), $id);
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

    /**
     * Media Manager routes. Every signed-in user may manage media; writes need the CSRF header.
     *
     * @param array<string, mixed> $user
     */
    private static function handleMedia(string $method, string $uri, array $user): void
    {
        $media = new MediaStore();
        $userId = (int) $user['id'];

        if ($uri === '/api/media' && $method === 'GET') {
            if ($_GET === []) {
                Response::json(['items' => $media->list()]);
            }
            Response::json($media->query(self::mediaFilter($_GET)));
        }

        if ($uri === '/api/media/library' && $method === 'GET') {
            MediaStore::backfillMeta();
            $total = (int) Database::pdo()->query('SELECT COUNT(*) FROM media')->fetchColumn();
            $unfiled = (int) Database::pdo()->query('SELECT COUNT(*) FROM media WHERE folder_id IS NULL')->fetchColumn();
            Response::json([
                'folders' => MediaStore::folders(),
                'tags' => MediaStore::tags(),
                'limits' => MediaStore::limits(),
                'counts' => ['all' => $total, 'unfiled' => $unfiled],
            ]);
        }

        if ($uri === '/api/media' && $method === 'POST') {
            Auth::verifyCsrf();
            if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
                Response::error('file required');
            }
            $meta = [
                'folder_id' => $_POST['folder_id'] ?? null,
                'tags' => (string) ($_POST['tags'] ?? ''),
                'title' => (string) ($_POST['title'] ?? ''),
                'alt' => (string) ($_POST['alt'] ?? ''),
                'dedupe' => ($_POST['allow_duplicate'] ?? '') !== '1',
            ];
            $item = $media->upload($_FILES['file'], $userId, $meta);
            if (empty($item['duplicate'])) {
                Auth::audit($userId, 'upload', $item['path']);
            }
            Response::json(['item' => $item, 'duplicate' => !empty($item['duplicate'])]);
        }

        if ($uri === '/api/media/chunk' && $method === 'POST') {
            Auth::verifyCsrf();
            $result = $media->receiveChunk($_POST, $_FILES['chunk'] ?? [], $userId);
            if (isset($result['item']) && empty($result['item']['duplicate'])) {
                Auth::audit($userId, 'upload', $result['item']['path']);
            }
            Response::json($result);
        }

        if ($uri === '/api/media/bulk' && $method === 'POST') {
            Auth::verifyCsrf();
            $body = self::jsonBody();
            $ids = is_array($body['ids'] ?? null) ? $body['ids'] : [];
            if ($ids === []) {
                Response::error('ids required');
            }
            $action = (string) ($body['action'] ?? '');
            if ($action === 'delete') {
                $deleted = $media->deleteMany($ids, (bool) ($body['force'] ?? false));
                foreach ($deleted as $id) {
                    Auth::audit($userId, 'delete_media', (string) $id);
                }
                Response::json(['deleted' => $deleted]);
            }
            $data = match ($action) {
                'move' => ['folder_id' => $body['folder_id'] ?? null],
                'tag' => ['add_tags' => $body['tags'] ?? []],
                'untag' => ['remove_tags' => $body['tags'] ?? []],
                default => null,
            };
            if ($data === null) {
                Response::error('action must be move, tag, untag, or delete');
            }
            $items = $media->updateMany($ids, $data);
            Auth::audit($userId, 'media_bulk', $action . ' ' . count($ids) . ' item(s)', ['ids' => array_slice(array_map('intval', $ids), 0, 50)]);
            Response::json(['items' => $items]);
        }

        if ($uri === '/api/media/folders' && $method === 'GET') {
            Response::json(['folders' => MediaStore::folders()]);
        }

        if ($uri === '/api/media/folders' && $method === 'POST') {
            Auth::verifyCsrf();
            $body = self::jsonBody();
            $parent = isset($body['parent_id']) && (int) $body['parent_id'] > 0 ? (int) $body['parent_id'] : null;
            $folder = MediaStore::createFolder((string) ($body['name'] ?? ''), $parent);
            Auth::audit($userId, 'media_folder', 'create ' . (string) ($folder['name'] ?? ''));
            Response::json(['folder' => $folder]);
        }

        if (preg_match('#^/api/media/folders/(\d+)$#', $uri, $m)) {
            if ($method === 'PUT') {
                Auth::verifyCsrf();
                $folder = MediaStore::updateFolder((int) $m[1], self::jsonBody());
                Auth::audit($userId, 'media_folder', 'update ' . (string) ($folder['name'] ?? $m[1]));
                Response::json(['folder' => $folder]);
            }
            if ($method === 'DELETE') {
                Auth::verifyCsrf();
                MediaStore::deleteFolder((int) $m[1]);
                Auth::audit($userId, 'media_folder', 'delete #' . $m[1]);
                Response::json(['ok' => true]);
            }
        }

        if ($uri === '/api/media/tags' && $method === 'GET') {
            Response::json(['tags' => MediaStore::tags()]);
        }

        if (preg_match('#^/api/media/(\d+)/usage$#', $uri, $m) && $method === 'GET') {
            Response::json(['used_on' => MediaStore::usage((int) $m[1])]);
        }

        if (preg_match('#^/api/media/(\d+)/replace$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
                Response::error('file required');
            }
            $item = $media->replace((int) $m[1], $_FILES['file'], $userId);
            Auth::audit($userId, 'replace_media', $item['path']);
            Response::json(['item' => $item]);
        }

        if (preg_match('#^/api/media/(\d+)$#', $uri, $m)) {
            if ($method === 'GET') {
                Response::json(['item' => $media->get((int) $m[1])]);
            }
            if ($method === 'PUT') {
                Auth::verifyCsrf();
                $item = $media->update((int) $m[1], self::jsonBody());
                Auth::audit($userId, 'update_media', (string) ($item['path'] ?? $m[1]), ['media_id' => (int) $m[1]]);
                Response::json(['item' => $item]);
            }
            if ($method === 'DELETE') {
                Auth::verifyCsrf();
                $media->delete((int) $m[1], (bool) (self::jsonBody()['force'] ?? false));
                Auth::audit($userId, 'delete_media', $m[1]);
                Response::json(['ok' => true]);
            }
        }

        if (preg_match('#^/api/media/file/(\d+)$#', $uri, $m) && $method === 'GET') {
            $media->stream((int) $m[1]);
        }

        if (preg_match('#^/api/media/thumb/(\d+)$#', $uri, $m) && $method === 'GET') {
            $media->streamThumb((int) $m[1]);
        }
    }

    /**
     * Query-string filter for GET /api/media. Keys match MediaStore::query().
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private static function mediaFilter(array $query): array
    {
        $filter = [];
        if (isset($query['folder']) && $query['folder'] !== '' && $query['folder'] !== 'all') {
            $filter['folder_id'] = $query['folder'] === 'none' ? 0 : (int) $query['folder'];
            $filter['recursive'] = ($query['recursive'] ?? '') === '1';
        }
        foreach (['type', 'q', 'sort', 'limit', 'offset'] as $key) {
            if (isset($query[$key]) && is_scalar($query[$key]) && $query[$key] !== '') {
                $filter[$key] = (string) $query[$key];
            }
        }
        if (isset($query['tag'])) {
            $filter['tag'] = is_array($query['tag']) ? $query['tag'] : (string) $query['tag'];
        }
        if (isset($query['ids']) && is_string($query['ids'])) {
            $filter['ids'] = explode(',', $query['ids']);
        }
        return $filter;
    }

    /**
     * Field-by-field before/after for the activity log. Long strings are shortened.
     *
     * @param list<string> $keys
     * @return array{changes?: array<string, array{0: mixed, 1: mixed}>}
     */
    private static function changes(array $before, array $after, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $a = $before[$key] ?? null;
            $b = $after[$key] ?? null;
            if ($a == $b) {
                continue;
            }
            $out[$key] = [
                is_string($a) ? mb_substr($a, 0, 120) : $a,
                is_string($b) ? mb_substr($b, 0, 120) : $b,
            ];
        }
        return $out === [] ? [] : ['changes' => $out];
    }

    /**
     * Bulk page actions for the Pages list: publish, archive, restore, move (folder).
     * Pages that cannot take the action are reported in "skipped" instead of failing the batch.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private static function bulkPages(array $body, array $user): array
    {
        $action = (string) ($body['action'] ?? '');
        $ids = array_values(array_unique(array_map('intval', is_array($body['ids'] ?? null) ? $body['ids'] : [])));
        if (!in_array($action, ['publish', 'archive', 'restore', 'move', 'unpublish', 'duplicate', 'template'], true) || $ids === []) {
            Response::error('Choose pages and an action');
        }
        if (count($ids) > 200) {
            Response::error('Select 200 pages or fewer at a time');
        }
        $userId = (int) $user['id'];
        if ($action === 'move') {
            $folder = PageRepository::normalizeFolder($body['folder'] ?? '');
            $hidden = array_flip(array_map(static fn (array $p): int => $p['id'], array_filter(
                PageRepository::all(),
                static fn (array $p): bool => !PageKinds::listed($p['page_kind'], 'pages')
            )));
            $n = PageRepository::setFolder(array_values(array_filter($ids, static fn (int $id): bool => !isset($hidden[$id]))), $folder);
            Auth::audit($userId, 'move_pages', $folder === '' ? '(no folder)' : $folder, ['count' => $n]);
            return ['done' => $ids, 'skipped' => [], 'folder' => $folder];
        }
        $done = [];
        $skipped = [];
        $toPublish = [];
        $publisher = new Publisher();
        $templateId = 0;
        if ($action === 'unpublish' && !UserPermissions::can($userId, UserPermissions::CORE_PUBLISH)) {
            Response::error('You do not have permission to unpublish pages', 403);
        }
        if ($action === 'template') {
            $templateId = (int) ($body['template_id'] ?? 0);
            try {
                TemplateRepository::get($templateId);
            } catch (Throwable) {
                Response::error('Choose a template');
            }
        }
        foreach ($ids as $id) {
            try {
                $page = PageRepository::get($id, false);
            } catch (Throwable) {
                continue;
            }
            $archived = ($page['archived_at'] ?? null) !== null;
            $reason = null;
            if ($page['kind'] !== 'page') {
                $reason = 'Not a page';
            } elseif (!PageKinds::listed($page['page_kind'], 'pages')) {
                $reason = 'Managed by a plugin';
            } elseif ($action === 'publish') {
                if ($archived) {
                    $reason = 'Archived. Restore it first';
                } else {
                    try {
                        Collaboration::assertCanPublish($id, $userId);
                        $toPublish[] = $id;
                    } catch (InvalidArgumentException $e) {
                        $reason = $e->getMessage();
                    }
                }
            } elseif ($action === 'unpublish') {
                if ($page['slug'] === 'index') {
                    $reason = 'The home page cannot be unpublished';
                } elseif ($archived || $page['status'] !== 'published') {
                    $reason = 'Not published';
                } else {
                    $publisher->unpublishPage($page);
                    Database::pdo()->prepare('UPDATE pages SET status = \'draft\', published_at = NULL, publish_at = NULL WHERE id = ?')->execute([$id]);
                    Auth::audit($userId, 'unpublish_page', $page['slug']);
                    $done[] = $id;
                }
            } elseif ($action === 'duplicate') {
                if ($archived) {
                    $reason = 'Archived. Restore it first';
                } else {
                    $copy = PageRepository::duplicate($id);
                    Auth::audit($userId, 'duplicate_page', $copy['slug']);
                    $done[] = $id;
                }
            } elseif ($action === 'template') {
                if ($archived) {
                    $reason = 'Archived. Restore it first';
                } elseif ((int) $page['template_id'] === $templateId) {
                    $reason = 'Already uses that template';
                } else {
                    PageRepository::update($id, ['template_id' => $templateId]);
                    Auth::audit($userId, 'save_page', $page['slug'], ['page_id' => $id, 'template_id' => $templateId]);
                    $done[] = $id;
                }
            } elseif ($action === 'archive') {
                if ($page['slug'] === 'index') {
                    $reason = 'The home page cannot be archived';
                } elseif ($archived) {
                    $reason = 'Already archived';
                } else {
                    $archivedPage = PageRepository::archive($id);
                    $publisher->unpublishPage($archivedPage);
                    Auth::audit($userId, 'archive_page', $page['slug']);
                    $done[] = $id;
                }
            } elseif (!$archived) {
                $reason = 'Not archived';
            } else {
                PageRepository::restore($id);
                Auth::audit($userId, 'restore_page', $page['slug']);
                $done[] = $id;
            }
            if ($reason !== null) {
                $skipped[] = ['id' => $id, 'title' => (string) $page['title'], 'reason' => $reason];
            }
        }
        if ($toPublish !== []) {
            $publisher->publishPages($toPublish, $userId);
            array_push($done, ...$toPublish);
        }
        return ['done' => $done, 'skipped' => $skipped];
    }

    /**
     * Tiles plugins add to the dashboard through the dashboard.counts filter. Core counts are not changeable;
     * each extra is {key, label, value, hint}. Anything that is not a number or a labelled value is dropped.
     *
     * @param array<string, int> $counts
     * @param array<string, mixed> $user
     * @return list<array{key: string, label: string, value: int|string, hint: string}>
     */
    private static function extraDashboardCounts(array $counts, array $user): array
    {
        $filtered = PluginHooks::filter(PluginHooks::DASHBOARD_COUNTS, $counts, [
            'user_id' => (int) ($user['id'] ?? 0),
            'role' => (string) ($user['role'] ?? ''),
        ]);
        if (!is_array($filtered)) {
            return [];
        }
        $out = [];
        foreach ($filtered as $key => $entry) {
            $key = (string) $key;
            if (array_key_exists($key, $counts) || count($out) >= 8) {
                continue;
            }
            $label = $key;
            $hint = '';
            $value = $entry;
            if (is_array($entry)) {
                $label = trim((string) ($entry['label'] ?? $key));
                $hint = mb_substr(trim((string) ($entry['hint'] ?? '')), 0, 60);
                $value = $entry['value'] ?? null;
            }
            if (is_string($value) && mb_strlen($value) <= 12) {
                $value = trim($value);
            } elseif (is_float($value) || is_int($value)) {
                $value = (int) $value;
            } else {
                continue;
            }
            $out[] = ['key' => $key, 'label' => mb_substr($label !== '' ? $label : $key, 0, 30), 'value' => $value, 'hint' => $hint];
        }
        return $out;
    }

    /**
     * Data for the Studio dashboard: counts, the latest edits, and pages waiting for review
     * (all of them for admins, your own requests for editors).
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private static function dashboard(array $user): array
    {
        $pages = PageRepository::listed('pages');
        $counts = ['pages' => 0, 'published' => 0, 'drafts' => 0, 'archived' => 0];
        foreach ($pages as $page) {
            if ($page['archived_at'] !== null) {
                $counts['archived']++;
                continue;
            }
            $counts['pages']++;
            $counts[$page['status'] === 'published' ? 'published' : 'drafts']++;
        }
        $reviews = [];
        if (Collaboration::reviewRequired()) {
            foreach (Collaboration::pendingReviews() as $review) {
                if (($user['role'] ?? '') === 'admin' || (int) $review['requested_by'] === (int) $user['id']) {
                    $reviews[] = $review;
                }
            }
        }
        $extraCounts = self::extraDashboardCounts($counts, $user);
        $recent = array_map(static fn (array $p): array => [
            'id' => $p['id'],
            'title' => $p['title'],
            'slug' => $p['slug'],
            'page_kind' => $p['page_kind'],
            'status' => $p['status'],
            'folder' => $p['folder'],
            'updated_at' => $p['updated_at'],
            'published_at' => $p['published_at'],
        ], PageRepository::recent(8));
        $drafts = array_values(array_filter($recent, static fn (array $p): bool => $p['status'] !== 'published'));
        return [
            'counts' => $counts,
            'extra_counts' => $extraCounts,
            'recent' => $recent,
            'reviews' => $reviews,
            'review_mode' => Collaboration::reviewRequired(),
            'drafts' => $drafts,
            'privacy' => ($user['role'] ?? '') === 'admin' ? PrivacyStatus::summary() : null,
        ];
    }

    /**
     * Places visitors can be sent when a page goes away: the home page, then the pages next to it in its folder.
     *
     * @return list<array{url: string, label: string}>
     */
    private static function redirectTargets(int $pageId, string $slug): array
    {
        $out = [['url' => Compiler::pageUrl('index'), 'label' => 'Home page']];
        $folder = str_contains($slug, '/') ? substr($slug, 0, (int) strrpos($slug, '/')) : '';
        foreach (PageRepository::active() as $page) {
            if ((int) $page['id'] === $pageId || (string) $page['slug'] === 'index' || ($page['status'] ?? '') !== 'published') {
                continue;
            }
            $pageFolder = str_contains((string) $page['slug'], '/') ? substr((string) $page['slug'], 0, (int) strrpos((string) $page['slug'], '/')) : '';
            if ($pageFolder === $folder) {
                $out[] = ['url' => Compiler::pageUrl((string) $page['slug']), 'label' => (string) $page['title']];
            }
        }
        return array_slice($out, 0, 40);
    }

    private static function jsonBody(): array
    {
        $raw = file_get_contents('php://input') ?: '';
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    private static function navigationPayload(): array
    {
        $header = DesignRepository::effectiveChrome()['header_html'];
        return [
            'navigation' => NavRepository::settings(),
            // Menu destinations plugins offer (blog index, collections), for the "Add plugin link" picker.
            'destinations' => array_values(array_map(
                static fn (array $d): array => ['id' => $d['id'], 'label' => $d['label'], 'url' => $d['url'], 'plugin_id' => $d['plugin_id']],
                NavDestinations::all()
            )),
            // The header must loop over {{#each nav}} for these settings to show on the site.
            'header_uses_nav' => preg_match('/\{\{\s*#each\s+nav\s*\}\}/', $header) === 1,
        ];
    }

    private static function publicConfig(): array
    {
        return [
            'site_title' => Config::get('site_title'),
            'site_web_base' => Config::siteWebBase(),
            'upload_dir' => Config::uploadDir(),
            'draft_upload_dir' => 'sneeze/data/uploads',
            'visual_editors' => Config::get('visual_editors', true) !== false,
            'rich_editor' => (string) Config::get('rich_editor', 'quill'),
            'studio_pro_for_editors' => Config::get('studio_pro_for_editors', true) !== false,
            'review_mode' => Collaboration::mode(),
            'version' => Version::current(),
        ];
    }
}
