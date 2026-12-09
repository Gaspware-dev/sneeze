<?php

declare(strict_types=1);

class Config
{
    private static ?array $data = null;
    private static string $configPath;
    private static string $installDir;

    public static function init(string $installDir): void
    {
        self::$installDir = realpath($installDir) ?: $installDir;
        self::$configPath = self::$installDir . '/data/config.json';
        self::load();
    }

    public static function installDir(): string
    {
        return self::$installDir;
    }

    public static function dataDir(): string
    {
        return self::$installDir . '/data';
    }

    public static function load(): void
    {
        if (!is_file(self::$configPath)) {
            self::$data = self::defaults();
            return;
        }

        $json = file_get_contents(self::$configPath);
        $decoded = json_decode($json ?: '{}', true);
        self::$data = array_merge(self::defaults(), is_array($decoded) ? $decoded : []);
    }

    public static function defaults(): array
    {
        $parent = realpath(self::$installDir . '/..') ?: dirname(self::$installDir);

        return [
            'setup_complete' => false,
            'site_root' => $parent,
            'site_web_base' => '/',
            'upload_dir' => 'uploads',
            'backup_retention' => 20,
            'site_title' => 'Sneeze Admin',
            'visual_editors' => true,
            // Which rich text editor Studio uses: "quill" (built in) or the id of one a plugin added.
            'rich_editor' => 'quill',
            // Editors may switch the Studio to Pro mode. Off hides the switch for them.
            'studio_pro_for_editors' => true,
            // "editors": an editor's publish needs an admin's approval. "off": no review step.
            'review_mode' => 'off',
            // Images at or under this size are embedded as data URIs on publish.
            // 0 disables inlining. Capped at 512 KiB.
            'inline_image_max_bytes' => 8192,
            // On publish, scale JPEG/PNG/WebP wider than image_max_width down and write
            // srcset variants (plus WebP copies when GD supports it). Needs GD.
            'image_optimize' => true,
            'image_max_width' => 2000,
            // Also write AVIF copies when GD can encode AVIF and they are smaller.
            'image_avif' => true,
            // Add loading="lazy" to published images except the first one on each page.
            'image_lazy' => true,
        ];
    }

    public static function all(): array
    {
        return self::$data ?? self::defaults();
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return self::$data[$key] ?? $default;
    }

    /** Value of a key, or its ConfigKeys schema default when unset. */
    public static function typed(string $key): mixed
    {
        return self::get($key, ConfigKeys::defaultFor($key));
    }

    public static function set(string $key, mixed $value): void
    {
        self::$data[$key] = $value;
    }

    public static function isSetupComplete(): bool
    {
        return (bool) self::get('setup_complete', false)
            && is_string(self::get('site_root'))
            && self::get('site_root') !== '';
    }

    public static function siteRoot(): string
    {
        $root = (string) self::get('site_root', '');
        $real = realpath($root);
        return $real ?: $root;
    }

    public static function siteWebBase(): string
    {
        return self::normalizeWebBase((string) self::get('site_web_base', '/'));
    }

    /**
     * Public URL path of the site: "/" or "/sub/folder/". Backslashes, repeated
     * slashes, whitespace and "." / ".." segments are dropped.
     */
    public static function normalizeWebBase(string $base): string
    {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', trim($base))) as $part) {
            $part = trim($part);
            if ($part === '' || $part === '.' || $part === '..') {
                continue;
            }
            $parts[] = $part;
        }
        return $parts === [] ? '/' : '/' . implode('/', $parts) . '/';
    }

    /** Site title: one line, at most 200 characters. */
    public static function normalizeTitle(string $title): string
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));
        if ($title === '') {
            return 'Sneeze';
        }
        return mb_substr($title, 0, 200);
    }

    public static function uploadDir(): string
    {
        return self::sanitizeUploadDir((string) self::get('upload_dir', 'uploads'), false);
    }

    /**
     * Folder inside the site root where published media is copied.
     */
    public static function sanitizeUploadDir(string $dir, bool $strict = true): string
    {
        $dir = str_replace('\\', '/', trim($dir));
        $dir = trim($dir, '/');
        if ($dir === '') {
            $dir = 'uploads';
        }
        $valid = !str_contains($dir, '..')
            && !str_starts_with($dir, '/')
            && preg_match('#^[A-Za-z0-9][A-Za-z0-9/_-]*$#', $dir) === 1;
        if (!$valid) {
            if ($strict) {
                Response::error('Asset folder must be a relative path (letters, numbers, /, -, _)');
            }
            return 'uploads';
        }
        return $dir;
    }

    public static function draftUploadDir(): string
    {
        return self::dataDir() . '/uploads';
    }

    /**
     * Directory of the running script as a URL path with forward slashes.
     * On Windows dirname('/index.php') returns '\', so the result is normalised again.
     */
    public static function scriptDir(string $default = '/sneeze/index.php'): string
    {
        $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? $default));
        return str_replace('\\', '/', dirname($script));
    }

    public static function sneezeBasePath(): string
    {
        $dir = self::scriptDir();
        if ($dir === '/' || $dir === '.' || $dir === '') {
            return '';
        }
        return rtrim($dir, '/');
    }

    /**
     * URL path to a page of the Sneeze app itself, e.g. adminUrl('login').
     * Always a single leading slash, so the app at the site root yields
     * "/login" and never "//login" (which browsers read as a host name).
     */
    public static function adminUrl(string $path = ''): string
    {
        return self::sneezeBasePath() . '/' . ltrim($path, '/');
    }

    /**
     * URL path to a route that index.php answers (login, api/..., plugin-assets/...).
     * Same as adminUrl() when URL rewriting works; with rewriting off it goes
     * through index.php/..., so the studio still works without mod_rewrite.
     * Real files (assets/...) keep using adminUrl().
     */
    public static function routeUrl(string $path = ''): string
    {
        $path = ltrim($path, '/');
        return self::adminUrl($path === '' ? '' : self::routePrefix() . $path);
    }

    /**
     * "index.php/" when requests cannot be rewritten to index.php, else "".
     *
     * Rewriting counts as off when the studio .htaccess flags it (SetEnv
     * SNEEZE_NO_REWRITE, set when mod_rewrite is missing), when Apache reports
     * no mod_rewrite, or when this request itself came in as index.php/...
     */
    public static function routePrefix(): string
    {
        foreach (['SNEEZE_NO_REWRITE', 'REDIRECT_SNEEZE_NO_REWRITE'] as $key) {
            $flag = $_SERVER[$key] ?? null;
            if ($flag !== null && $flag !== '' && $flag !== '0') {
                return 'index.php/';
            }
        }
        if (PHP_SAPI === 'apache2handler' && function_exists('apache_get_modules')
            && !in_array('mod_rewrite', apache_get_modules(), true)) {
            return 'index.php/';
        }
        $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        $uri = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '');
        if (str_ends_with($script, '/index.php') && str_starts_with($uri, $script . '/')) {
            return 'index.php/';
        }
        return '';
    }

    public static function sneezeOrigin(): string
    {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($host === '') {
            return '';
        }
        // Behind a proxy or CDN the request reaches PHP as plain http; a form action baked in as http:// would be
        // blocked as mixed content on the https site and the visitor would only see "Network error".
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443'
            || strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0])) === 'https';
        return ($https ? 'https' : 'http') . '://' . $host;
    }

    public static function backupRetention(): int
    {
        return max(1, (int) self::get('backup_retention', 20));
    }

    /**
     * Bytes at or under which published images are inlined as base64 data URIs.
     * 0 disables inlining. Values above 512 KiB are capped.
     */
    public static function inlineImageMaxBytes(): int
    {
        return self::normalizeInlineImageMaxBytes(self::get('inline_image_max_bytes', 8192));
    }

    public static function normalizeInlineImageMaxBytes(mixed $bytes): int
    {
        $n = (int) $bytes;
        if ($n < 0) {
            $n = 0;
        }
        return min($n, 524288);
    }

    /** Largest audio file the media library accepts, in bytes (setting media_audio_max_mb, 1 to 2048 MB, default 100). */
    public static function mediaAudioMaxBytes(): int
    {
        return self::normalizeMediaAudioMaxMb(self::get('media_audio_max_mb', 100)) * 1024 * 1024;
    }

    public static function normalizeMediaAudioMaxMb(mixed $mb): int
    {
        return max(1, min(2048, (int) $mb));
    }

    public static function imageOptimize(): bool
    {
        return (bool) self::get('image_optimize', true);
    }

    public static function imageAvif(): bool
    {
        return (bool) self::get('image_avif', true);
    }

    public static function imageLazy(): bool
    {
        return (bool) self::get('image_lazy', true);
    }

    public static function imageMaxWidth(): int
    {
        return self::normalizeImageMaxWidth(self::get('image_max_width', 2000));
    }

    /**
     * Published images are capped between 320 and 8000 px wide.
     */
    public static function normalizeImageMaxWidth(mixed $width): int
    {
        return max(320, min(8000, (int) $width));
    }

    public static function save(): void
    {
        $dir = dirname(self::$configPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        if (isset(self::$data[ConfigKeys::INLINE_IMAGE_MAX_BYTES])) {
            self::$data[ConfigKeys::INLINE_IMAGE_MAX_BYTES] = self::normalizeInlineImageMaxBytes(self::$data[ConfigKeys::INLINE_IMAGE_MAX_BYTES]);
        }
        $json = json_encode(self::$data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        // Write a temp file and rename it, so a full disk or a crash never leaves half a config.
        $tmp = self::$configPath . '.tmp.' . bin2hex(random_bytes(4));
        if ($json === false || file_put_contents($tmp, $json) === false || !rename($tmp, self::$configPath)) {
            @unlink($tmp);
            throw new RuntimeException('Could not save data/config.json. Check that the data folder is writable.');
        }
    }

    public static function detectWebBase(): string
    {
        $dir = rtrim(self::scriptDir(), '/');
        if (str_ends_with($dir, '/sneeze')) {
            $base = substr($dir, 0, -strlen('/sneeze'));
        } else {
            $base = $dir;
        }
        if ($base === '' || $base === '.') {
            return '/';
        }
        return rtrim($base, '/') . '/';
    }
}
