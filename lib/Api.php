<?php

declare(strict_types=1);

class Api
{
    public static function handle(string $method, string $uri): void
    {
        $router = Router::shared();

        $router->dispatch($method, $uri, 'pre');

        if (!Config::isSetupComplete()) {
            Response::error('Setup required', 503);
        }

        $router->dispatch($method, $uri, 'open');

        $user = Auth::requireAuth();
        Auth::enforceScope($method, $uri);
        Scheduler::maybeRun();

        $router->dispatch($method, $uri, 'auth', $user);

        $router->fail($uri);
    }

    /** Setup, sign-in and the signed links that need no session. */
    public static function routes(Router $r): void
    {
        $r->add('GET', '/api/setup/browse', 'setup', static function (): void {
            Response::json((new PathBrowser(Config::installDir()))->browse($_GET['path'] ?? null));
        });

        $r->add('GET', '/api/setup/checks', 'setup', static function (): void {
            Response::json(SystemHealth::report(false));
        });

        // Once setup is complete this route does not exist, so the request falls through to sign-in.
        $r->add('GET', '/api/setup/starters', 'setup:skip', static function (): void {
            Response::json(['templates' => Starter::onePageTemplates()]);
        });

        $r->add('POST', '/api/setup/validate', 'setup', static function (): void {
            $body = self::jsonBody();
            Response::json((new PathBrowser(Config::installDir()))->validateSiteRoot($body['path'] ?? ''));
        });

        $r->add('POST', '/api/setup/complete', 'setup', static function (): void {
            $pathBrowser = new PathBrowser(Config::installDir());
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
            Config::set(ConfigKeys::SITE_ROOT, realpath($siteRoot));
            Config::set(ConfigKeys::SITE_WEB_BASE, Config::normalizeWebBase(self::stringField($body, 'site_web_base', Config::detectWebBase())));
            Config::set(ConfigKeys::UPLOAD_DIR, $uploadDir);
            Config::set(ConfigKeys::SITE_TITLE, Config::normalizeTitle(self::stringField($body, 'site_title', 'Sneeze Admin')));
            Config::set(ConfigKeys::SETUP_COMPLETE, true);
            try {
                Config::save();
            } catch (RuntimeException $e) {
                // Leave setup re-runnable: no half-created admin without a saved config.
                Database::pdo()->prepare('DELETE FROM users WHERE id = ?')->execute([(int) $user['id']]);
                Config::set(ConfigKeys::SETUP_COMPLETE, false);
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
        });

        $r->add('POST', '/api/auth/login', 'public', static function (): void {
            $body = self::jsonBody();
            $user = Auth::login(self::stringField($body, 'username'), self::stringField($body, 'password'));
            if (!empty($user['two_factor'])) {
                Response::json(['two_factor' => true]);
            }
            Auth::audit((int) $user['id'], 'login', $user['username']);
            self::rememberAdminOrigin($user);
            Response::json(['user' => $user, 'csrf' => Auth::csrfToken()]);
        });

        $r->add('POST', '/api/auth/reset/request', 'public', static function (): void {
            $body = self::jsonBody();
            PasswordReset::request(self::stringField($body, 'identifier'), (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
            Response::json(['ok' => true]);
        });

        $r->add('POST', '/api/auth/reset/check', 'public', static function (): void {
            $name = PasswordReset::check(self::stringField(self::jsonBody(), 'token'));
            Response::json(['valid' => $name !== null, 'username' => $name]);
        });

        $r->add('POST', '/api/auth/reset/confirm', 'public', static function (): void {
            $body = self::jsonBody();
            $target = PasswordReset::complete(self::stringField($body, 'token'), (string) ($body['password'] ?? ''));
            Auth::audit((int) $target['id'], 'password_reset_link', $target['username']);
            Response::json(['ok' => true]);
        });

        $r->add('POST', '/api/auth/login/2fa', 'public', static function (): void {
            $body = self::jsonBody();
            $user = Auth::completeTwoFactor(self::stringField($body, 'code'));
            Auth::audit((int) $user['id'], 'login', $user['username']);
            self::rememberAdminOrigin($user);
            Response::json(['user' => $user, 'csrf' => Auth::csrfToken()]);
        });

        $r->add('POST', '/api/auth/logout', 'public+csrf', static function (): void {
            $leaving = Auth::user();
            if ($leaving) {
                Auth::audit((int) $leaving['id'], 'logout', $leaving['username']);
            }
            Auth::logout();
            Response::json(['ok' => true]);
        });

        $r->add('GET', '/api/auth/me', 'public', static function (): void {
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
        });

        // Public form posts from the published site (OPTIONS answers the CORS preflight).
        $r->add(['POST', 'OPTIONS'], '/api/forms/submit', 'open', static function (): void {
            Forms::handleSubmit();
        });

        // Signed plugin calls and signed preview/media links carry their own proof; what they do not answer falls through.
        $r->add('*', '/api/plugin/{rest:rest}', 'open', static function (array $p, array $u, string $method, string $uri): void {
            Plugins::dispatchSigned($method, $uri);
        });
        foreach (['/api/shared-preview/{rest:rest}', '/api/media/file/{rest:rest}'] as $signed) {
            $r->add('*', $signed, 'open', static function (array $p, array $u, string $method, string $uri): void {
                SharedPreviews::dispatch($method, $uri);
            });
        }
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
        if ($origin === '' || Config::get(ConfigKeys::ADMIN_ORIGIN, '') === $origin) {
            return;
        }
        Config::set(ConfigKeys::ADMIN_ORIGIN, $origin);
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
        foreach ([ConfigKeys::FORMS_CAPTCHA_SECRET, ConfigKeys::CRON_TOKEN] as $secret) {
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
            'site_title' => Config::get(ConfigKeys::SITE_TITLE),
            'site_web_base' => Config::siteWebBase(),
            'upload_dir' => Config::uploadDir(),
            'draft_upload_dir' => 'sneeze/data/uploads',
            'visual_editors' => Config::get(ConfigKeys::VISUAL_EDITORS, true) !== false,
            'rich_editor' => (string) Config::get(ConfigKeys::RICH_EDITOR, 'quill'),
            'studio_pro_for_editors' => Config::get(ConfigKeys::STUDIO_PRO_FOR_EDITORS, true) !== false,
            'review_mode' => Collaboration::mode(),
            'version' => Version::current(),
        ];
    }
}
