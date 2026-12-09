<?php

declare(strict_types=1);

/**
 * The checks behind Settings → Updates & system and the setup screen: what PHP offers, whether the folders
 * Sneeze writes to can be written, and what is likely to go wrong on this host. Each check says ok, warn or
 * fail, with a plain sentence and what to do. Nothing here changes anything or calls out over HTTP;
 * the studio's "Check the web server" button does that through ServerConfig::detect().
 */
final class SystemHealth
{
    /**
     * @return array{status: string, checks: list<array{id: string, group: string, label: string, status: string, detail: string, fix: string}>, info: array<string, string>}
     */
    public static function report(bool $setupDone = true): array
    {
        $checks = [];
        $add = static function (string $id, string $group, string $label, string $status, string $detail, string $fix = '') use (&$checks): void {
            $checks[] = ['id' => $id, 'group' => $group, 'label' => $label, 'status' => $status, 'detail' => $detail, 'fix' => $fix];
        };

        // PHP
        $add('php', 'PHP', 'PHP version', version_compare(PHP_VERSION, '8.2.0', '>=') ? 'ok' : 'fail', PHP_VERSION, 'Sneeze needs PHP 8.2 or newer.');
        foreach ([
            ['pdo_sqlite', 'SQLite (pdo_sqlite)', 'fail', 'Stores every page. Install php-sqlite3.'],
            ['dom', 'XML (dom)', 'fail', 'Needed to import and check HTML. Install php-xml.'],
            ['fileinfo', 'File type detection (fileinfo)', 'fail', 'Needed to check uploads. Usually part of PHP.'],
            ['mbstring', 'Multibyte text (mbstring)', 'warn', 'Names and text in other languages can be cut wrong without it. Install php-mbstring.'],
            ['gd', 'Images (gd)', 'warn', 'Without it Sneeze cannot make thumbnails, resize or convert images. Install php-gd.'],
            ['zip', 'Zip files (zip)', 'warn', 'Needed for backups, theme packs and updates from a zip. Install php-zip.'],
            ['openssl', 'HTTPS requests (openssl)', 'warn', 'Needed for updates from GitHub and the marketplace.'],
        ] as [$ext, $label, $level, $fix]) {
            $loaded = extension_loaded($ext) || ($ext === 'dom' && class_exists('DOMDocument'));
            $add('ext-' . $ext, 'PHP', $label, $loaded ? 'ok' : $level, $loaded ? 'Loaded' : 'Missing', $loaded ? '' : $fix);
        }
        $canFetch = function_exists('curl_init') || (bool) ini_get('allow_url_fopen');
        $add('http', 'PHP', 'Outgoing requests', $canFetch ? 'ok' : 'warn', $canFetch ? 'Available (curl or allow_url_fopen)' : 'Neither curl nor allow_url_fopen', $canFetch ? '' : 'Updates, the marketplace, link checks and deploys need one of them.');
        $memory = self::bytes((string) ini_get('memory_limit'));
        $add('memory', 'PHP', 'Memory limit', $memory === -1 || $memory >= 128 * 1048576 ? 'ok' : 'warn', (string) ini_get('memory_limit'), 'Large images and Publish all work better with 128M or more.');
        $upload = min(self::bytes((string) ini_get('upload_max_filesize')) ?: PHP_INT_MAX, self::bytes((string) ini_get('post_max_size')) ?: PHP_INT_MAX);
        $add('uploads', 'PHP', 'Largest upload', $upload >= 8 * 1048576 ? 'ok' : 'warn', self::size($upload) . ' (upload_max_filesize and post_max_size)', 'Photos are often larger than this. Raise both in php.ini.');
        $time = (int) ini_get('max_execution_time');
        $add('time', 'PHP', 'Time limit per request', $time === 0 || $time >= 30 ? 'ok' : 'warn', $time === 0 ? 'No limit' : $time . ' seconds', 'Publishing a big site can need 30 seconds or more.');
        $add('display-errors', 'PHP', 'Error display', filter_var(ini_get('display_errors'), FILTER_VALIDATE_BOOLEAN) ? 'warn' : 'ok', filter_var(ini_get('display_errors'), FILTER_VALIDATE_BOOLEAN) ? 'PHP prints errors to the page' : 'Errors go to the log', 'Turn display_errors off on a live site: errors can show file paths. Sneeze writes them to data/logs/error.log instead.');

        // Folders and disk
        $data = Config::dataDir();
        $add('data-writable', 'Storage', 'Data folder', is_dir($data) && is_writable($data) ? 'ok' : 'fail', $data, 'Sneeze keeps its database here and cannot work if it cannot write. Make it writable by the web server user.');
        if ($setupDone) {
            $root = Config::siteRoot();
            $add('site-writable', 'Storage', 'Site folder', is_dir($root) && is_writable($root) ? 'ok' : 'fail', $root, 'Publishing writes the HTML files here. Make it writable by the web server user.');
            $draft = Config::draftUploadDir();
            $add('uploads-writable', 'Storage', 'Uploads folder', is_dir($draft) ? (is_writable($draft) ? 'ok' : 'fail') : 'ok', is_dir($draft) ? $draft : 'Created on the first upload', 'Make it writable by the web server user.');
        }
        $free = @disk_free_space($data);
        if ($free !== false) {
            $add('disk', 'Storage', 'Free disk space', $free < 20 * 1048576 ? 'fail' : ($free < 200 * 1048576 ? 'warn' : 'ok'), self::size((int) $free) . ' free', 'Backups, uploads and publishing need room. Free some space or move the site.');
        }
        $db = $data . '/sneeze.db';
        $add('database', 'Storage', 'Database', is_file($db) ? 'ok' : 'warn', is_file($db) ? self::size((int) filesize($db)) . ', SQLite ' . self::sqliteVersion() : 'Not created yet');

        // Setup-time checks stop here; the rest needs a configured site.
        if ($setupDone) {
            $server = ServerConfig::serverInfo();
            $add('server', 'Web server', 'Server', 'ok', $server['software'] !== '' ? $server['software'] : $server['sapi'], '');
            if ($server['server'] === 'php') {
                $add('dev-server', 'Web server', 'Built-in PHP server', 'warn', "PHP's built-in server ignores .htaccess", 'Fine for trying Sneeze out, not for a live site.');
            }
            $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
            $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
            $local = $host === '' || preg_match('/^(localhost|127(\.\d+){3}|\[::1\]|[^:]+\.(test|local|localhost))(:\d+)?$/', $host) === 1;
            $add('https', 'Security', 'HTTPS', $https || $local ? 'ok' : 'warn', $https ? 'The studio is served over HTTPS' : ($local ? 'Local address' : 'The studio is served over plain HTTP'), 'Passwords and sessions travel unprotected over HTTP. Put the site behind HTTPS.');
            $admins = (int) Database::pdo()->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
            $withTfa = (int) Database::pdo()->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND totp_enabled_at IS NOT NULL")->fetchColumn();
            $add('two-factor', 'Security', 'Two-factor sign-in for admins', $withTfa === $admins ? 'ok' : 'warn', $withTfa . ' of ' . $admins . ' admins', 'Each admin can turn it on from their account menu.');
            $noEmail = (int) Database::pdo()->query("SELECT COUNT(*) FROM users WHERE email = ''")->fetchColumn();
            $add('emails', 'Security', 'Email addresses for password reset', $noEmail === 0 ? 'ok' : 'warn', $noEmail === 0 ? 'Everyone has one' : $noEmail . ' ' . ($noEmail === 1 ? 'person has' : 'people have') . ' none', 'Without one a person cannot ask for a reset link. An admin can still make one for them in Users.');
            $mail = (string) ini_get('sendmail_path') !== '' || (string) ini_get('SMTP') !== '';
            $add('mail', 'Security', 'Sending email', $mail ? 'ok' : 'warn', $mail ? 'PHP mail() is set up' : 'PHP mail() has no mail program', 'Reset links and form notifications use it. Ask your host, or hand out reset links from Users.');
            $add('origin', 'Security', 'Studio address for emailed links', Config::get(ConfigKeys::ADMIN_ORIGIN, '') !== '' ? 'ok' : 'warn', (string) Config::get(ConfigKeys::ADMIN_ORIGIN, '') ?: 'Not recorded yet', 'It is recorded the next time an admin signs in.');

            // Scheduling
            $sched = Scheduler::status();
            $last = (string) ($sched['last_cron_run'] ?? '');
            if ($sched['pending'] > 0) {
                $stale = $last === '' || strtotime($last) < time() - 3600;
                $add('cron', 'Publishing', 'Scheduled publishing', $stale ? 'warn' : 'ok', $sched['pending'] . ' scheduled; ' . ($last === '' ? 'cron has never run' : 'cron last ran ' . $last), 'Without cron, scheduled pages go live when someone opens the studio. Add the cron line from Settings → Publishing.');
            } else {
                $add('cron', 'Publishing', 'Scheduled publishing', 'ok', 'Nothing scheduled');
            }

            // Errors
            $errors = count(ErrorLog::recent(1000));
            $add('errors', 'Errors', 'Recent errors', $errors === 0 ? 'ok' : 'warn', $errors === 0 ? 'None logged' : $errors . ' logged (newest below)', 'Open the log below and look at the newest line.');
        }

        $worst = 'ok';
        foreach ($checks as $c) {
            if ($c['status'] === 'fail') {
                $worst = 'fail';
                break;
            }
            if ($c['status'] === 'warn') {
                $worst = 'warn';
            }
        }
        return [
            'status' => $worst,
            'checks' => $checks,
            'info' => [
                'sneeze' => Version::current(),
                'php' => PHP_VERSION . ' (' . PHP_SAPI . ')',
                'os' => PHP_OS_FAMILY,
                'sqlite' => self::sqliteVersion(),
                'time' => gmdate('Y-m-d H:i:s') . ' UTC',
            ],
        ];
    }

    private static function sqliteVersion(): string
    {
        try {
            return (string) Database::pdo()->query('SELECT sqlite_version()')->fetchColumn();
        } catch (Throwable) {
            return 'unknown';
        }
    }

    /** php.ini sizes like "128M" in bytes; -1 for "no limit"; 0 when unreadable. */
    private static function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '-1') {
            return -1;
        }
        if (preg_match('/^(\d+)\s*([kmg]?)b?$/i', $value, $m) !== 1) {
            return 0;
        }
        return (int) $m[1] * match (strtolower($m[2])) {
            'k' => 1024,
            'm' => 1048576,
            'g' => 1073741824,
            default => 1,
        };
    }

    private static function size(int $bytes): string
    {
        if ($bytes >= PHP_INT_MAX / 2) {
            return 'no limit';
        }
        foreach (['B', 'KB', 'MB', 'GB'] as $i => $unit) {
            if ($bytes < 1024 ** ($i + 1) || $unit === 'GB') {
                return round($bytes / 1024 ** $i, $i === 0 ? 0 : 1) . ' ' . $unit;
            }
        }
        return $bytes . ' B';
    }
}
