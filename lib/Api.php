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
            ApiAccount::security($method, $uri, $user);
        }

        ApiForms::handle($method, $uri, $user);

        ApiPlugins::handle($method, $uri, $user);

        ApiPages::handle($method, $uri, $user);

        ApiDesign::handle($method, $uri, $user);

        if (str_starts_with($uri, '/api/media')) {
            ApiMedia::handle($method, $uri, $user);
        }

        ApiUsers::handle($method, $uri, $user);

        if (str_starts_with($uri, '/api/server')) {
            ApiServer::handle($method, $uri, $user);
        }

        if ($uri === '/api/redirects' || str_starts_with($uri, '/api/redirects/')) {
            ApiServer::redirects($method, $uri, $user);
        }

        if ($uri === '/api/notifications' || str_starts_with($uri, '/api/notifications/')) {
            ApiAccount::notifications($method, $uri, $user);
        }

        if ($uri === '/api/deploy' || str_starts_with($uri, '/api/deploy/')) {
            ApiDeploy::handle($method, $uri, $user);
        }

        ApiSettings::handle($method, $uri, $user);

        Response::error('Not found', 404);
    }

    /**
     * Remember where the studio lives, from a signed-in admin's own request, so emailed links point there
     * and never at a Host header someone else supplied.
     *
     * @param array<string, mixed> $user
     */
    public static function rememberAdminOrigin(array $user): void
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
    public static function findOptions(array $body): array
    {
        $scope = (string) ($body['scope'] ?? 'all');
        return [
            'case' => !empty($body['case']),
            'whole' => !empty($body['whole']),
            'scope' => in_array($scope, ['all', 'blocks', 'fields'], true) ? $scope : 'all',
        ];
    }

    /** Keep a record of a publish that blew up, so it is still there after the toast is gone. */
    public static function publishFailed(Throwable $e, int $userId, ?int $pageId = null): void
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
    public static function settingsPayload(): array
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
    public static function stringField(array $body, string $key, string $default = ''): string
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

    /**
     * Field-by-field before/after for the activity log. Long strings are shortened.
     *
     * @param list<string> $keys
     * @return array{changes?: array<string, array{0: mixed, 1: mixed}>}
     */
    public static function changes(array $before, array $after, array $keys): array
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

    public static function jsonBody(): array
    {
        $raw = file_get_contents('php://input') ?: '';
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    public static function navigationPayload(): array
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

    public static function publicConfig(): array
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
