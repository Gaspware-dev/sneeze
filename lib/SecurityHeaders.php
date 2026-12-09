<?php

declare(strict_types=1);

/**
 * Security headers for the published site. Static hosting cannot be told what to send from inside an HTML
 * file, so Sneeze writes what each kind of host reads and shows copy-ready rules for the rest:
 *
 * - `_headers` (Netlify, Cloudflare Pages and compatible hosts), written on every publish.
 * - Apache (.htaccess), nginx and Caddy snippets in Settings, to paste in.
 * - `.well-known/security.txt` with the site's contact address.
 *
 * The Content-Security-Policy is built from what the published pages really load (scripts, styles, images, fonts,
 * frames, form targets), so a third party the site does not use is not allowed. Pages carry their inline
 * scripts and styles, so 'unsafe-inline' stays in script-src and style-src. Choose "Report only" first: the
 * browser console then lists what a rule would have blocked, and nothing breaks.
 *
 * Stored in config.json under "security": {"enabled": bool, "csp": "off|report|enforce", "hsts": bool,
 * "security_txt": bool}.
 */
final class SecurityHeaders
{
    public const FILE = '_headers';
    public const SECURITY_TXT = '.well-known/security.txt';
    public const CSP_MODES = ['off', 'report', 'enforce'];

    /** @return array{enabled: bool, csp: string, hsts: bool, security_txt: bool} */
    public static function stored(): array
    {
        $raw = Config::get(ConfigKeys::SECURITY, []);
        $raw = is_array($raw) ? $raw : [];
        $csp = (string) ($raw['csp'] ?? 'report');
        return [
            'enabled' => !empty($raw['enabled']),
            'csp' => in_array($csp, self::CSP_MODES, true) ? $csp : 'report',
            'hsts' => !empty($raw['hsts']),
            'security_txt' => !empty($raw['security_txt']),
        ];
    }

    /** @param array<string, mixed> $body */
    public static function save(array $body): void
    {
        $csp = (string) ($body['csp'] ?? 'report');
        Config::set(ConfigKeys::SECURITY, [
            'enabled' => !empty($body['enabled']),
            'csp' => in_array($csp, self::CSP_MODES, true) ? $csp : 'report',
            'hsts' => !empty($body['hsts']),
            'security_txt' => !empty($body['security_txt']),
        ]);
        Config::save();
    }

    /** @return list<string> */
    public static function paths(): array
    {
        return [self::FILE, self::SECURITY_TXT];
    }

    /**
     * Header name => value for every page.
     *
     * @return array<string, string>
     */
    public static function headers(?Publisher $publisher = null): array
    {
        $s = self::stored();
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
        ];
        if ($s['hsts']) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000';
        }
        if ($s['csp'] !== 'off') {
            $name = $s['csp'] === 'report' ? 'Content-Security-Policy-Report-Only' : 'Content-Security-Policy';
            $headers[$name] = self::csp($publisher);
        }
        return $headers;
    }

    /** Build the CSP from the origins the published pages use. */
    public static function csp(?Publisher $publisher = null): string
    {
        $publisher ??= new Publisher();
        $origins = ['script' => [], 'style' => [], 'img' => [], 'font' => [], 'frame' => [], 'connect' => [], 'media' => [], 'form' => []];
        $own = SiteFiles::siteUrl();
        foreach (PageRepository::active() as $page) {
            $published = (string) ($page['published_slug'] ?? '');
            if ($published === '') {
                continue;
            }
            $full = $publisher->siteFile(Compiler::outputPath($published));
            $html = $full !== null && is_file($full) ? (string) file_get_contents($full) : '';
            if ($html === '') {
                continue;
            }
            self::collect($html, $origins);
        }
        $list = static fn (array $o, string ...$extra): string => implode(' ', array_values(array_unique(array_merge($extra, array_keys($o)))));
        $directives = [
            "default-src 'self'",
            'script-src ' . $list($origins['script'], "'self'", "'unsafe-inline'", ...(SiteSpeed::stored()['speculation'] ? ["'inline-speculation-rules'"] : [])),
            'style-src ' . $list($origins['style'], "'self'", "'unsafe-inline'"),
            'img-src ' . $list($origins['img'], "'self'", 'data:'),
            'font-src ' . $list($origins['font'], "'self'", 'data:'),
            'media-src ' . $list($origins['media'], "'self'"),
            'frame-src ' . ($origins['frame'] ? $list($origins['frame']) : "'none'"),
            'connect-src ' . $list($origins['connect'], "'self'"),
            'form-action ' . $list($origins['form'], "'self'") . ($own !== '' ? '' : ''),
            "base-uri 'self'",
            "frame-ancestors 'self'",
            "object-src 'none'",
        ];
        return implode('; ', $directives);
    }

    /**
     * @param array<string, array<string, true>> $origins
     */
    private static function collect(string $html, array &$origins): void
    {
        $add = static function (string $kind, string $url) use (&$origins): void {
            $url = html_entity_decode(trim($url), ENT_QUOTES);
            if (str_starts_with($url, '//')) {
                $url = 'https:' . $url;
            }
            $p = preg_match('#^https?://#i', $url) === 1 ? parse_url($url) : false;
            if (is_array($p) && !empty($p['host'])) {
                $origins[$kind][strtolower((string) $p['scheme']) . '://' . strtolower((string) $p['host']) . (isset($p['port']) ? ':' . $p['port'] : '')] = true;
            }
        };
        $tags = [
            '/<script\b[^>]*\bsrc=["\']([^"\']+)/i' => 'script',
            '/<link\b[^>]*\brel=["\']stylesheet["\'][^>]*\bhref=["\']([^"\']+)/i' => 'style',
            '/<img\b[^>]*\bsrc=["\']([^"\']+)/i' => 'img',
            '/<source\b[^>]*\bsrc=["\']([^"\']+)/i' => 'media',
            '/<(?:video|audio)\b[^>]*\bsrc=["\']([^"\']+)/i' => 'media',
            '/<iframe\b[^>]*\bsrc=["\']([^"\']+)/i' => 'frame',
            '/<form\b[^>]*\baction=["\']([^"\']+)/i' => 'form',
            '/data-src=["\']([^"\']+)/i' => 'frame',
            '/data-endpoint=["\']([^"\']+)/i' => 'connect',
        ];
        foreach ($tags as $re => $kind) {
            if (preg_match_all($re, $html, $m)) {
                foreach ($m[1] as $url) {
                    $add($kind, $url);
                }
            }
        }
        if (preg_match_all('/url\(\s*["\']?(https?:[^)"\']+)/i', $html, $m)) {
            foreach ($m[1] as $url) {
                $add(preg_match('/\.(woff2?|ttf|otf)(\?|$)/i', $url) === 1 ? 'font' : 'img', $url);
            }
        }
        if (preg_match_all('/fetch\(\s*["\'](https?:[^"\']+)/i', $html, $m)) {
            foreach ($m[1] as $url) {
                $add('connect', $url);
            }
        }
    }

    /** The `_headers` file. */
    public static function headersFile(?Publisher $publisher = null): string
    {
        $out = SiteFiles::MARKER . "\n/*\n";
        foreach (self::headers($publisher) as $name => $value) {
            $out .= '  ' . $name . ': ' . $value . "\n";
        }
        return $out;
    }

    /** Copy-ready rules for Apache, nginx and Caddy. @return array<string, string> */
    public static function snippets(?Publisher $publisher = null): array
    {
        $headers = self::headers($publisher);
        $apache = "<IfModule mod_headers.c>\n";
        $nginx = '';
        $caddy = "header {\n";
        foreach ($headers as $name => $value) {
            $apache .= '  Header always set ' . $name . ' "' . str_replace('"', '\\"', $value) . "\"\n";
            $nginx .= 'add_header ' . $name . ' "' . str_replace('"', '\\"', $value) . "\" always;\n";
            $caddy .= '  ' . $name . ' "' . str_replace('"', '\\"', $value) . "\"\n";
        }
        return ['apache' => $apache . "</IfModule>\n", 'nginx' => $nginx, 'caddy' => $caddy . "}\n"];
    }

    /** security.txt: contact from Site details, valid for a year. */
    public static function securityTxt(): ?string
    {
        $email = trim((string) (SiteDetails::stored()['email'] ?? ''));
        if ($email === '') {
            return null;
        }
        $out = SiteFiles::MARKER . "\nContact: mailto:" . $email . "\nExpires: " . gmdate('Y-m-d\TH:i:s\Z', strtotime('+1 year')) . "\n";
        $canonical = SiteFiles::siteUrl();
        return $canonical !== '' ? $out . 'Canonical: ' . $canonical . '/' . self::SECURITY_TXT . "\n" : $out;
    }

    /** @return array<string, string> */
    public static function write(Publisher $publisher): array
    {
        $s = self::stored();
        $report = [];
        $report[self::FILE] = $s['enabled']
            ? SiteFiles::writeManaged($publisher, self::FILE, self::headersFile($publisher), false)
            : SiteFiles::removeGenerated($publisher, self::FILE);
        $txt = $s['enabled'] && $s['security_txt'] ? self::securityTxt() : null;
        $report[self::SECURITY_TXT] = $txt !== null
            ? SiteFiles::writeManaged($publisher, self::SECURITY_TXT, $txt, false)
            : SiteFiles::removeGenerated($publisher, self::SECURITY_TXT);
        return $report;
    }
}
