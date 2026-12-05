<?php

declare(strict_types=1);

/**
 * The published site's .htaccess: read, validate, back up and save it, check whether the
 * web server actually honors it, and translate it into nginx, Caddy and Traefik rules.
 */
class ServerConfig
{
    public const MAX_BYTES = 65536;
    public const NOT_FOUND_PAGE = '404.html';

    /** Replaces the HTTP client in tests: fn(string $url, array $headers): ?array{status:int, body:string} */
    public static ?Closure $fetcher = null;

    /** Containers Apache refuses inside .htaccess (the whole site answers 500). */
    private const SERVER_ONLY_CONTAINERS = ['directory', 'directorymatch', 'location', 'locationmatch', 'virtualhost', 'proxy', 'proxymatch'];

    public static function htaccessPath(): string
    {
        return rtrim(Config::siteRoot(), '/\\') . '/.htaccess';
    }

    public static function read(): array
    {
        $path = self::htaccessPath();
        $exists = is_file($path);
        $content = $exists ? (string) file_get_contents($path) : '';
        return [
            'path' => $path,
            'exists' => $exists,
            'writable' => $exists ? is_writable($path) : is_writable(dirname($path)),
            'content' => $content,
            'warnings' => self::validate($content)['warnings'],
            'backups' => self::backups(),
            'starter' => self::starter(),
        ];
    }

    /**
     * Structural checks that catch the mistakes that turn a whole site into "500 Internal Server Error".
     *
     * @return array{errors: list<string>, warnings: list<string>}
     */
    public static function validate(string $content): array
    {
        $errors = [];
        $warnings = [];
        if (strlen($content) > self::MAX_BYTES) {
            $errors[] = 'The file is larger than ' . (self::MAX_BYTES / 1024) . ' KB.';
        }
        if (str_contains($content, "\0")) {
            $errors[] = 'The file contains a NUL byte.';
        }
        if (!mb_check_encoding($content, 'UTF-8')) {
            $errors[] = 'The file is not valid UTF-8.';
        }
        if ($errors) {
            return ['errors' => $errors, 'warnings' => $warnings];
        }

        $stack = [];
        $rewriteOn = false;
        $usesRewrite = false;
        foreach (self::logicalLines($content) as [$number, $line]) {
            if (preg_match('#^</\s*([A-Za-z][A-Za-z0-9_]*)\s*>$#', $line, $m)) {
                $name = strtolower($m[1]);
                $open = array_pop($stack);
                if ($open === null) {
                    $errors[] = "Line {$number}: </{$m[1]}> closes nothing.";
                } elseif ($open[0] !== $name) {
                    $errors[] = "Line {$number}: </{$m[1]}> closes <{$open[1]}> from line {$open[2]}.";
                }
                continue;
            }
            if (preg_match('#^<\s*([A-Za-z][A-Za-z0-9_]*)(?:\s(?:"[^"]*"|[^>"])*)?>$#', $line, $m)) {
                $name = strtolower($m[1]);
                if (in_array($name, self::SERVER_ONLY_CONTAINERS, true)) {
                    $errors[] = "Line {$number}: <{$m[1]}> is only allowed in the main server config, not in .htaccess.";
                }
                $stack[] = [$name, $m[1], $number];
                continue;
            }
            if ($line[0] === '<') {
                $errors[] = "Line {$number}: malformed section tag.";
                continue;
            }
            if (!preg_match('#^([A-Za-z][A-Za-z0-9_]*)(\s|$)#', $line, $m)) {
                $errors[] = "Line {$number}: expected a directive name.";
                continue;
            }
            $directive = strtolower($m[1]);
            if ($directive === 'rewriteengine') {
                $rewriteOn = preg_match('#^\S+\s+on\b#i', $line) === 1;
            } elseif (str_starts_with($directive, 'rewrite')) {
                $usesRewrite = true;
            }
            if ($stack === [] && preg_match('#^(require\s+all\s+denied|deny\s+from\s+all)\b#i', $line)) {
                $warnings[] = "Line {$number}: this denies every request to the site, including the studio.";
            }
        }
        foreach ($stack as $open) {
            $errors[] = "Line {$open[2]}: <{$open[1]}> is never closed.";
        }
        if ($usesRewrite && !$rewriteOn) {
            $warnings[] = 'Rewrite rules have no effect without "RewriteEngine On".';
        }
        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Validate, back up the current file and write the new one atomically.
     *
     * @throws InvalidArgumentException when validation fails
     * @throws RuntimeException when the file cannot be written
     */
    public static function save(string $content): array
    {
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        $check = self::validate($content);
        if ($check['errors']) {
            throw new InvalidArgumentException(implode(' ', $check['errors']));
        }
        $path = self::htaccessPath();
        $dir = dirname($path);
        if (!is_dir($dir) || !is_writable($dir) || (is_file($path) && !is_writable($path))) {
            throw new RuntimeException('The site folder is not writable, so .htaccess cannot be saved.');
        }
        if (trim($content) === '') {
            $content = '';
        } elseif (!str_ends_with($content, "\n")) {
            $content .= "\n";
        }
        $previous = is_file($path) ? (string) file_get_contents($path) : null;
        if ($previous === $content) {
            return self::read();
        }
        if ($previous !== null) {
            self::backup($path);
        }
        self::writeAtomic($path, $content);

        // Apache answers 500 for the whole site when it cannot parse .htaccess. Put the old file back.
        $home = self::fetch(Config::siteWebBase());
        if ($home !== null && $home['status'] === 500) {
            if ($previous === null) {
                @unlink($path);
            } else {
                self::writeAtomic($path, $previous);
            }
            throw new InvalidArgumentException('The server answered "500 Internal Server Error" with this file, so the previous version was put back. Check for misspelled directives or modules that are not installed.');
        }
        return self::read();
    }

    private static function writeAtomic(string $path, string $content): void
    {
        $tmp = dirname($path) . '/.htaccess.sneeze-' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $content) === false) {
            throw new RuntimeException('Could not write .htaccess.');
        }
        @chmod($tmp, 0644);
        if (!rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Could not replace .htaccess.');
        }
    }

    public static function backupDir(): string
    {
        return Config::dataDir() . '/backups/htaccess';
    }

    /** @return list<array{name: string, size: int, created_at: string}> newest first */
    public static function backups(): array
    {
        $files = glob(self::backupDir() . '/*.htaccess') ?: [];
        rsort($files);
        return array_map(static fn (string $file): array => [
            'name' => basename($file),
            'size' => (int) filesize($file),
            'created_at' => date('Y-m-d H:i:s', (int) filemtime($file)),
        ], $files);
    }

    public static function restore(string $name): array
    {
        if (preg_match('#^\d{4}-\d{2}-\d{2}_\d{6}(-\d+)?\.htaccess$#', $name) !== 1) {
            throw new InvalidArgumentException('Unknown backup.');
        }
        $file = self::backupDir() . '/' . $name;
        if (!is_file($file)) {
            throw new InvalidArgumentException('Unknown backup.');
        }
        return self::save((string) file_get_contents($file));
    }

    private static function backup(string $path): void
    {
        $dir = self::backupDir();
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create the .htaccess backup folder.');
        }
        $stamp = date('Y-m-d_His');
        $target = $dir . '/' . $stamp . '.htaccess';
        for ($n = 2; is_file($target); $n++) {
            $target = $dir . '/' . $stamp . '-' . $n . '.htaccess';
        }
        if (!copy($path, $target)) {
            throw new RuntimeException('Could not back up the current .htaccess, so it was left unchanged.');
        }
        $files = glob($dir . '/*.htaccess') ?: [];
        usort($files, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a) ?: strcmp($b, $a));
        foreach (array_slice($files, Config::backupRetention()) as $old) {
            @unlink($old);
        }
    }

    /** Recommended starting rules for a Sneeze site on Apache. */
    public static function starter(): string
    {
        $base = Config::siteWebBase();
        return "# Sneeze site rules\n"
            . 'ErrorDocument 404 ' . $base . self::NOT_FOUND_PAGE . "\n\n"
            . "<IfModule mod_rewrite.c>\n"
            . "RewriteEngine On\n"
            . "# Clean URLs: /about serves about.html\n"
            . "RewriteCond %{REQUEST_FILENAME} !-f\n"
            . "RewriteCond %{REQUEST_FILENAME} !-d\n"
            . "RewriteCond %{REQUEST_FILENAME}.html -f\n"
            . "RewriteRule ^(.+?)/?$ $1.html [L]\n"
            . "</IfModule>\n\n"
            . "# Redirects, one per line:\n"
            . "# Redirect 301 /old-page " . $base . "new-page\n";
    }

    // ---- Detection -------------------------------------------------------------------------

    /** What the server says about itself, without making requests. */
    public static function serverInfo(): array
    {
        $software = (string) ($_SERVER['SERVER_SOFTWARE'] ?? '');
        $sapi = PHP_SAPI;
        $lower = strtolower($software);
        $server = match (true) {
            $sapi === 'cli-server' => 'php',
            str_contains($lower, 'litespeed') => 'litespeed',
            $sapi === 'apache2handler' || str_contains($lower, 'apache') => 'apache',
            str_contains($lower, 'nginx') || str_contains($lower, 'openresty') => 'nginx',
            str_contains($lower, 'caddy') => 'caddy',
            default => 'unknown',
        };
        $proxied = isset($_SERVER['HTTP_X_FORWARDED_FOR']) || isset($_SERVER['HTTP_X_FORWARDED_PROTO'])
            || isset($_SERVER['HTTP_X_REAL_IP']);
        return [
            'server' => $server,
            'software' => $software,
            'sapi' => $sapi,
            'proxied' => $proxied,
            'reads_htaccess' => in_array($server, ['apache', 'litespeed'], true),
        ];
    }

    /**
     * Ask the live server whether it honors .htaccess: write a throwaway folder into the site
     * and request it over HTTP. Also checks that the studio's data folder is not public.
     */
    public static function detect(): array
    {
        $info = self::serverInfo();
        $result = $info + [
            'htaccess' => 'unknown',
            'rewrite' => null,
            'data_exposed' => null,
            'detail' => '',
        ];

        if ($info['server'] === 'php') {
            $result['htaccess'] = 'ignored';
            $result['detail'] = "PHP's built-in server never reads .htaccess. Use it only for local development.";
        } else {
            $result = array_merge($result, self::probeHtaccess());
        }
        $result['data_exposed'] = self::probeDataExposed();
        $result['recommended'] = self::recommendedServer($result);
        return $result;
    }

    private static function probeHtaccess(): array
    {
        $root = rtrim(Config::siteRoot(), '/\\');
        if (!is_dir($root) || !is_writable($root)) {
            return ['detail' => 'The site folder is not writable, so the server could not be tested.'];
        }
        $name = 'sneeze-probe-' . bin2hex(random_bytes(6));
        $dir = $root . '/' . $name;
        $token = bin2hex(random_bytes(8));
        try {
            // a/: an unknown directive. Apache answers 500 when it reads the file.
            mkdir($dir . '/a', 0755, true);
            file_put_contents($dir . '/a/.htaccess', "SneezeProbeUnknownDirective On\n");
            file_put_contents($dir . '/a/t.txt', 'plain-' . $token);
            // b/: a rewrite. The body says whether mod_rewrite ran.
            mkdir($dir . '/b', 0755, true);
            file_put_contents($dir . '/b/.htaccess', "<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule ^t\\.txt$ r.txt [L]\n</IfModule>\n");
            file_put_contents($dir . '/b/t.txt', 'plain-' . $token);
            file_put_contents($dir . '/b/r.txt', 'rewritten-' . $token);

            $base = Config::siteWebBase() . $name;
            $a = self::fetch($base . '/a/t.txt');
            $b = self::fetch($base . '/b/t.txt');
        } finally {
            self::removeTree($dir);
        }

        if ($a === null && $b === null) {
            return ['detail' => 'The server could not be reached from PHP, so .htaccess support is unknown.'];
        }
        $rewritten = $b !== null && $b['status'] === 200 && str_contains($b['body'], 'rewritten-' . $token);
        $plainB = $b !== null && $b['status'] === 200 && str_contains($b['body'], 'plain-' . $token);
        $aServed = $a !== null && $a['status'] === 200 && str_contains($a['body'], 'plain-' . $token);
        $aBroken = $a !== null && $a['status'] === 500;

        if ($rewritten) {
            return ['htaccess' => 'works', 'rewrite' => true, 'detail' => 'The server reads .htaccess and runs rewrite rules.'];
        }
        if ($aBroken) {
            return [
                'htaccess' => 'works',
                'rewrite' => $plainB ? false : null,
                'detail' => $plainB
                    ? 'The server reads .htaccess, but mod_rewrite is off, so RewriteRule lines do nothing.'
                    : 'The server reads .htaccess.',
            ];
        }
        if ($aServed && $plainB) {
            return [
                'htaccess' => 'ignored',
                'rewrite' => false,
                'detail' => 'The server does not read .htaccess. On Apache, set "AllowOverride All" for the site folder in the server config. On other servers, use the rules below.',
            ];
        }
        return ['detail' => 'The test requests returned something unexpected, so .htaccess support is unknown.'];
    }

    /** True when the studio's data folder (database, config) can be downloaded. */
    private static function probeDataExposed(): ?bool
    {
        if (!is_file(Config::dataDir() . '/config.json')) {
            return null;
        }
        $response = self::fetch(self::studioPath() . 'data/config.json');
        if ($response === null) {
            return null;
        }
        return $response['status'] === 200 && str_contains($response['body'], 'setup_complete');
    }

    private static function recommendedServer(array $detected): string
    {
        if ($detected['htaccess'] === 'works') {
            return 'htaccess';
        }
        return match ($detected['server']) {
            // Apache/LiteSpeed can read it once the server config allows it; no translation needed.
            'apache', 'litespeed' => 'allowoverride',
            'caddy' => 'caddy',
            default => 'nginx',
        };
    }

    /** @return array{status: int, body: string}|null */
    private static function fetch(string $path): ?array
    {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        $candidates = [];
        // Ask the local web server first: behind a proxy (Traefik, Coolify) the public host may
        // not resolve from inside, or may answer with an HTTPS redirect.
        $port = (int) ($_SERVER['SERVER_PORT'] ?? 0);
        if ($port > 0 && $port !== 443 && $host !== '') {
            $candidates[] = ['http://127.0.0.1' . ($port === 80 ? '' : ':' . $port), ['Host: ' . $host]];
        }
        if ($host !== '') {
            $proto = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
            $origin = $proto === 'https' ? 'https://' . $host : Config::sneezeOrigin();
            $candidates[] = [$origin, []];
        }
        $last = null;
        foreach ($candidates as [$base, $headers]) {
            $response = self::$fetcher !== null
                ? (self::$fetcher)($base . $path, $headers)
                : self::httpGet($base . $path, $headers);
            if ($response === null) {
                continue;
            }
            $last = $response;
            if ($response['status'] < 300 || $response['status'] >= 400) {
                return $response;
            }
        }
        return $last;
    }

    /** @return array{status: int, body: string}|null */
    private static function httpGet(string $url, array $headers): ?array
    {
        if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => implode("\r\n", array_merge($headers, ['User-Agent: Sneeze-ServerCheck/1.0', 'Cache-Control: no-cache'])),
                'timeout' => 4,
                'ignore_errors' => true,
                'follow_location' => 0,
            ],
        ]);
        $body = @file_get_contents($url, false, $context, 0, 65536);
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
            }
        }
        if ($status === 0) {
            return null;
        }
        return ['status' => $status, 'body' => (string) $body];
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    // ---- Translation -----------------------------------------------------------------------

    /** Web path of the studio, with a trailing slash, e.g. "/sneeze/". */
    public static function studioPath(): string
    {
        $root = rtrim(str_replace('\\', '/', Config::siteRoot()), '/');
        $install = rtrim(str_replace('\\', '/', Config::installDir()), '/');
        if ($root !== '' && str_starts_with($install, $root . '/')) {
            return Config::siteWebBase() . substr($install, strlen($root) + 1) . '/';
        }
        $base = Config::sneezeBasePath();
        return (str_starts_with($base, '/') ? $base : '/sneeze') . '/';
    }

    /**
     * Pull the parts of an .htaccess that other servers can reproduce: redirects and the 404 page.
     *
     * @return array{redirects: list<array{status: int, pattern: string, target: string, line: int}>, not_found: string, skipped: list<string>}
     */
    public static function parse(string $content): array
    {
        $base = Config::siteWebBase();
        $redirects = [];
        $skipped = [];
        $notFound = $base . self::NOT_FOUND_PAGE;
        $pendingCond = false;
        $statusWords = ['permanent' => 301, 'temp' => 302, 'seeother' => 303, 'gone' => 410];

        foreach (self::logicalLines($content) as [$number, $line]) {
            $parts = self::splitArgs($line);
            $directive = strtolower($parts[0] ?? '');
            $args = array_slice($parts, 1);

            if ($directive === 'errordocument' && ($args[0] ?? '') === '404' && isset($args[1]) && str_starts_with($args[1], '/')) {
                $notFound = $args[1];
                continue;
            }
            if (in_array($directive, ['redirect', 'redirectpermanent', 'redirecttemp', 'redirectmatch'], true)) {
                $status = match ($directive) {
                    'redirectpermanent' => 301,
                    'redirecttemp' => 302,
                    default => 302,
                };
                if (in_array($directive, ['redirect', 'redirectmatch'], true) && isset($args[0])) {
                    $word = strtolower($args[0]);
                    if (isset($statusWords[$word])) {
                        $status = $statusWords[$word];
                        array_shift($args);
                    } elseif (preg_match('#^[1-5]\d\d$#', $args[0])) {
                        $status = (int) $args[0];
                        array_shift($args);
                    }
                }
                $from = $args[0] ?? '';
                $to = $args[1] ?? '';
                if ($from === '' || ($to === '' && $status !== 410)) {
                    $skipped[] = "Line {$number}: {$line}";
                    continue;
                }
                $pattern = $directive === 'redirectmatch'
                    ? $from
                    : '^' . self::regexQuote($from) . (str_ends_with($from, '/') ? '(.*)$' : '(/.*)?$');
                if ($directive !== 'redirectmatch' && $to !== '') {
                    $to .= '$1';
                }
                $redirects[] = ['status' => $status, 'pattern' => $pattern, 'target' => $to, 'line' => $number];
                continue;
            }
            if ($directive === 'rewritecond') {
                $pendingCond = true;
                continue;
            }
            if ($directive === 'rewriterule') {
                $hadCond = $pendingCond;
                $pendingCond = false;
                $flags = strtoupper($args[2] ?? '');
                if (!preg_match('#(?:^\[|,)R(?:=(\d{3}))?(?:,|\])#', $flags, $m)) {
                    continue; // internal rewrites (clean URLs, routing) are covered by the generated rules
                }
                if ($hadCond || !isset($args[1]) || $args[1] === '-') {
                    $skipped[] = "Line {$number}: {$line}";
                    continue;
                }
                $pattern = $args[0];
                // .htaccess rules match the path without its leading slash.
                $pattern = str_starts_with($pattern, '^')
                    ? '^' . $base . substr($pattern, 1)
                    : $pattern;
                $target = $args[1];
                if (!preg_match('#^(/|[a-z][a-z0-9+.-]*://)#i', $target)) {
                    $target = $base . $target;
                }
                $redirects[] = [
                    'status' => isset($m[1]) && $m[1] !== '' ? (int) $m[1] : 302,
                    'pattern' => $pattern,
                    'target' => $target,
                    'line' => $number,
                ];
            }
        }
        return ['redirects' => $redirects, 'not_found' => $notFound, 'skipped' => $skipped];
    }

    /** @return array{nginx: string, caddy: string, traefik: string, redirects: int, skipped: list<string>} */
    public static function rules(?string $htaccess = null): array
    {
        $parsed = self::parse($htaccess ?? (is_file(self::htaccessPath()) ? (string) file_get_contents(self::htaccessPath()) : ''));
        $host = self::hostName();
        return [
            'nginx' => self::nginx($parsed, $host),
            'caddy' => self::caddy($parsed, $host),
            'traefik' => self::traefik($parsed, $host),
            'redirects' => count($parsed['redirects']),
            'skipped' => $parsed['skipped'],
        ];
    }

    private static function hostName(): string
    {
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $host = preg_replace('#:\d+$#', '', $host) ?? '';
        return preg_match('#^[a-z0-9.-]+$#', $host) === 1 && !in_array($host, ['localhost', '127.0.0.1'], true)
            ? $host
            : 'example.com';
    }

    private static function fpmSocket(): string
    {
        return '/run/php/php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '-fpm.sock';
    }

    private static function nginx(array $parsed, string $host): string
    {
        // nginx wants forward slashes, also on Windows.
        $root = str_replace(DIRECTORY_SEPARATOR, '/', Config::siteRoot());
        $studio = self::studioPath();
        $base = Config::siteWebBase();
        $speed = rtrim(SiteSpeed::nginxRules(), "\n") . "\n";
        $speed = trim($speed) === '' ? '' : $speed;
        $out = "# nginx server block for this Sneeze site. Adjust server_name, root and the PHP-FPM socket.\n"
            . "server {\n"
            . "    listen 80;\n"
            . "    server_name {$host};\n"
            . '    root ' . self::nginxQuote($root) . ";\n"
            . "    index index.html index.php;\n\n"
            . '    error_page 404 ' . $parsed['not_found'] . ";\n\n";
        if ($parsed['redirects']) {
            $out .= "    # Redirects from .htaccess\n";
            foreach ($parsed['redirects'] as $r) {
                $return = $r['status'] === 410 ? 'return 410;' : 'return ' . $r['status'] . ' ' . self::nginxQuote($r['target']) . ';';
                $out .= '    location ~ ' . self::nginxQuote($r['pattern']) . " { {$return} }\n";
            }
            $out .= "\n";
        }
        $out .= "    # Sneeze studio: keep runtime data and code private, route the rest through index.php\n"
            . "    location ^~ {$studio} {\n"
            . '        location ~ ^' . self::regexQuote($studio) . "(data|lib|views|plugins)/ { deny all; }\n"
            . "        try_files \$uri \$uri/ {$studio}index.php?\$query_string;\n"
            . "        location ~ \\.php$ {\n"
            . "            try_files \$uri =404;\n"
            . "            include fastcgi_params;\n"
            . "            fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;\n"
            . '            fastcgi_pass unix:' . self::fpmSocket() . ";\n"
            . "        }\n"
            . "    }\n\n"
            . "    # Published pages: /about serves about.html\n"
            . "    location {$base} {\n"
            . "        try_files \$uri \$uri.html \$uri/ =404;\n"
            . "    }\n\n"
            . "    location ~ /\\.ht { deny all; }\n"
            . ($speed !== '' ? "\n" . $speed : '')
            . "}\n";
        return $out;
    }

    private static function caddy(array $parsed, string $host): string
    {
        $studio = self::studioPath();
        $out = "# Caddyfile site block for this Sneeze site. Adjust the domain, root and the PHP-FPM socket.\n"
            . "{$host} {\n"
            . '    root * ' . self::caddyQuote(Config::siteRoot()) . "\n"
            . "    encode gzip\n\n" . SiteSpeed::caddyRules();
        if ($parsed['redirects']) {
            $out .= "    # Redirects from .htaccess (Caddy uses Go regular expressions: no lookarounds)\n";
            foreach ($parsed['redirects'] as $i => $r) {
                $name = 'r' . ($i + 1);
                $out .= "    @{$name} path_regexp {$name} " . self::caddyQuote($r['pattern']) . "\n";
                if ($r['status'] === 410) {
                    $out .= "    respond @{$name} 410\n";
                    continue;
                }
                $target = preg_replace('#\$(\d)#', '{re.' . $name . '.$1}', $r['target']) ?? $r['target'];
                $out .= "    redir @{$name} " . self::caddyQuote($target) . ' ' . $r['status'] . "\n";
            }
            $out .= "\n";
        }
        $out .= "    # Sneeze studio: keep runtime data and code private, route the rest through index.php\n"
            . "    @sneezePrivate path {$studio}data/* {$studio}lib/* {$studio}views/* {$studio}plugins/*\n"
            . "    handle {$studio}* {\n"
            . "        respond @sneezePrivate 403\n"
            . '        php_fastcgi unix/' . self::fpmSocket() . " {\n"
            . "            try_files {path} {path}/index.php {$studio}index.php\n"
            . "        }\n"
            . "        file_server\n"
            . "    }\n\n"
            . "    # Published pages: /about serves about.html\n"
            . "    handle {\n"
            . "        @hidden path_regexp /\\.ht\n"
            . "        respond @hidden 404\n"
            . "        try_files {path} {path}.html {path}/\n"
            . "        file_server\n"
            . "    }\n\n"
            . "    handle_errors {\n"
            . "        @notFound expression {err.status_code} == 404\n"
            . "        handle @notFound {\n"
            . '            rewrite * ' . $parsed['not_found'] . "\n"
            . "            file_server\n"
            . "        }\n"
            . "    }\n"
            . "}\n";
        return $out;
    }

    private static function traefik(array $parsed, string $host): string
    {
        $studio = self::studioPath();
        $middlewares = [];
        $defs = '';
        $skipped = [];
        $n = 0;
        foreach ($parsed['redirects'] as $r) {
            if (!in_array($r['status'], [301, 302, 307, 308], true)) {
                $skipped[] = $r;
                continue;
            }
            $n++;
            $name = 'sneeze-redirect-' . $n;
            $middlewares[] = $name;
            $pattern = $r['pattern'];
            $pattern = str_starts_with($pattern, '^') ? substr($pattern, 1) : '.*' . $pattern;
            $target = preg_replace('#\$(\d)#', '${$1}', $r['target']) ?? $r['target'];
            if (str_starts_with($target, '/')) {
                $target = 'https://' . $host . $target;
            }
            $defs .= "    {$name}:\n"
                . "      redirectRegex:\n"
                . '        regex: ' . self::yamlQuote('^https?://[^/]+' . $pattern) . "\n"
                . '        replacement: ' . self::yamlQuote($target) . "\n"
                . '        permanent: ' . (in_array($r['status'], [301, 308], true) ? 'true' : 'false') . "\n";
        }
        $middlewares[] = 'sneeze-404';
        $privateRule = implode(' || ', array_map(
            static fn (string $dir): string => 'PathPrefix(`' . $studio . $dir . '/`)',
            ['data', 'lib', 'views', 'plugins']
        ));

        $out = "# Traefik v3 dynamic configuration (file provider) for this Sneeze site.\n"
            . "# Traefik routes traffic but does not serve files or run PHP: keep Apache, nginx or Caddy\n"
            . "# behind it (with the .htaccess or the rules on the other tabs) and point the service at it.\n";
        if ($skipped) {
            $out .= "# Not translated (Traefik redirects only send 301/302/307/308):\n";
            foreach ($skipped as $r) {
                $out .= "#   .htaccess line {$r['line']} ({$r['status']})\n";
            }
        }
        $out .= "http:\n"
            . "  routers:\n"
            . "    sneeze-site:\n"
            . '      rule: ' . self::yamlQuote('Host(`' . $host . '`)') . "\n"
            . "      service: sneeze-web\n"
            . "      middlewares:\n";
        foreach ($middlewares as $name) {
            $out .= "        - {$name}\n";
        }
        $out .= "    sneeze-private:\n"
            . '      rule: ' . self::yamlQuote('Host(`' . $host . '`) && (' . $privateRule . ')') . "\n"
            . "      priority: 1000\n"
            . "      service: sneeze-web\n"
            . "      middlewares:\n"
            . "        - sneeze-deny\n"
            . "  middlewares:\n"
            . $defs
            . "    sneeze-404:\n"
            . "      errors:\n"
            . "        status:\n"
            . "          - \"404\"\n"
            . "        service: sneeze-web\n"
            . '        query: ' . self::yamlQuote($parsed['not_found']) . "\n"
            . "    sneeze-deny:\n"
            . "      ipAllowList:\n"
            . "        sourceRange:\n"
            . "          - \"127.0.0.1/32\"\n"
            . "  services:\n"
            . "    sneeze-web:\n"
            . "      loadBalancer:\n"
            . "        servers:\n"
            . "          - url: \"http://web:80\"\n";
        return $out;
    }

    private static function nginxQuote(string $value): string
    {
        if (preg_match('#^[^\s;{}"\'\\\\]+$#', $value) === 1) {
            return $value;
        }
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }

    private static function caddyQuote(string $value): string
    {
        if (preg_match('#^[^\s"{][^\s"]*$#', $value) === 1) {
            return $value;
        }
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }

    /** Escape regex metacharacters only, so the result reads the same in PCRE and Go RE2. */
    private static function regexQuote(string $value): string
    {
        return preg_replace('#[.\\\\+*?\[\]^$(){}|]#', '\\\\$0', $value) ?? $value;
    }

    private static function yamlQuote(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    // ---- Helpers ---------------------------------------------------------------------------

    /**
     * Non-empty, non-comment lines with backslash continuations joined.
     *
     * @return list<array{0: int, 1: string}> [line number, trimmed text]
     */
    private static function logicalLines(string $content): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        $out = [];
        $buffer = '';
        $start = 0;
        foreach ($lines as $i => $raw) {
            if ($buffer === '') {
                $start = $i + 1;
            }
            if (str_ends_with($raw, '\\')) {
                $buffer .= substr($raw, 0, -1) . ' ';
                continue;
            }
            $line = trim($buffer . $raw);
            $buffer = '';
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $out[] = [$start, $line];
        }
        if (trim($buffer) !== '' && trim($buffer)[0] !== '#') {
            $out[] = [$start, trim($buffer)];
        }
        return $out;
    }

    /** Apache-style argument split: whitespace separated, double quotes group. */
    private static function splitArgs(string $line): array
    {
        preg_match_all('#"((?:[^"\\\\]|\\\\.)*)"|(\S+)#', $line, $matches, PREG_SET_ORDER);
        return array_map(
            static fn (array $m): string => isset($m[2]) && $m[2] !== '' ? $m[2] : stripcslashes($m[1]),
            $matches
        );
    }
}
