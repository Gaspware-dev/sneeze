<?php

declare(strict_types=1);

// Suite file (lines 3414-3588 of the former tests/run.php). Shares globals and database state with the files before it;
// with --only, the runner replays earlier files silently to rebuild this state.

// ---- Server rules (.htaccess editor, detection, translation) ----
$serverRoot = $installDir . '/server-site';
mkdir($serverRoot, 0755, true);
$savedSiteRoot = Config::get('site_root');
Config::set('site_root', $serverRoot);
$_SERVER['HTTP_HOST'] = 'shop.test';
$_SERVER['SERVER_PORT'] = '8081';
$offline = static fn (string $url, array $headers): ?array => null;
ServerConfig::$fetcher = $offline;
// Page renames earlier in this run already made .htaccess backups for the main site root.
foreach (glob(ServerConfig::backupDir() . '/*.htaccess') ?: [] as $oldBackup) {
    unlink($oldBackup);
}

$htInfo = ServerConfig::read();
expect('htaccess missing at first', $htInfo['exists'], false);
expect('htaccess starter has 404', str_contains($htInfo['starter'], 'ErrorDocument 404 /404.html'), true);
expect('htaccess starter validates', ServerConfig::validate($htInfo['starter'])['errors'], []);

expect('htaccess unclosed section', ServerConfig::validate("<IfModule mod_rewrite.c>\nRewriteEngine On\n")['errors'], ['Line 1: <IfModule> is never closed.']);
expect('htaccess mismatched close', ServerConfig::validate("<IfModule x>\n</Files>\n")['errors'], ['Line 2: </Files> closes <IfModule> from line 1.']);
expect('htaccess stray close', ServerConfig::validate("</IfModule>\n")['errors'], ['Line 1: </IfModule> closes nothing.']);
expectContains('htaccess refuses Directory', implode(' ', ServerConfig::validate("<Directory /var/www>\n</Directory>\n")['errors']), 'only allowed in the main server config');
expect('htaccess junk line', ServerConfig::validate("RewriteEngine On\n= nope\n")['errors'], ['Line 2: expected a directive name.']);
expect('htaccess quoted If ok', ServerConfig::validate("<If \"%{QUERY_STRING} =~ /a>b/\">\nHeader set X 1\n</If>\n")['errors'], []);
expect('htaccess continuation ok', ServerConfig::validate("Redirect 301 \\\n  /a /b\n")['errors'], []);
expect('htaccess nul refused', ServerConfig::validate("A\0")['errors'], ['The file contains a NUL byte.']);
expectContains('htaccess warns rewrite off', implode(' ', ServerConfig::validate("RewriteRule ^a$ b [L]\n")['warnings']), 'RewriteEngine On');
expectContains('htaccess warns deny all', implode(' ', ServerConfig::validate("Require all denied\n")['warnings']), 'denies every request');

$threw = '';
try {
    ServerConfig::save("<IfModule x>\n");
} catch (InvalidArgumentException $e) {
    $threw = $e->getMessage();
}
expectContains('htaccess save refuses invalid', $threw, 'never closed');
expect('htaccess invalid not written', is_file($serverRoot . '/.htaccess'), false);

$first = "Redirect 301 /old-page /new-page\r\nErrorDocument 404 /missing.html";
$saved = ServerConfig::save($first);
expect('htaccess saved', (string) file_get_contents($serverRoot . '/.htaccess'), "Redirect 301 /old-page /new-page\nErrorDocument 404 /missing.html\n");
expect('htaccess no backup for new file', count($saved['backups']), 0);
$saved = ServerConfig::save($first);
expect('htaccess unchanged skips backup', count($saved['backups']), 0);
$saved = ServerConfig::save("RewriteEngine On\nRewriteRule ^blog/(.*)$ /news/$1 [R=301,L]\n");
expect('htaccess backup made', count($saved['backups']), 1);
expect('htaccess backup holds old', (string) file_get_contents(ServerConfig::backupDir() . '/' . $saved['backups'][0]['name']), "Redirect 301 /old-page /new-page\nErrorDocument 404 /missing.html\n");
$restored = ServerConfig::restore($saved['backups'][0]['name']);
expectContains('htaccess restored', $restored['content'], 'Redirect 301 /old-page');
expect('htaccess restore backs up current', count($restored['backups']), 2);
$threw = '';
try {
    ServerConfig::restore('../config.json');
} catch (InvalidArgumentException $e) {
    $threw = $e->getMessage();
}
expect('htaccess restore refuses traversal', $threw, 'Unknown backup.');

$beforeBroken = (string) file_get_contents($serverRoot . '/.htaccess');
ServerConfig::$fetcher = static fn (string $url, array $headers): ?array => ['status' => 500, 'body' => ''];
$threw = '';
try {
    ServerConfig::save("SomeMisspeltDirective on\n");
} catch (InvalidArgumentException $e) {
    $threw = $e->getMessage();
}
ServerConfig::$fetcher = $offline;
expectContains('htaccess 500 rolled back message', $threw, 'previous version was put back');
expect('htaccess 500 rolled back file', (string) file_get_contents($serverRoot . '/.htaccess'), $beforeBroken);

$parsed = ServerConfig::parse(implode("\n", [
    'Redirect 301 /old-page /new-page',
    'Redirect gone /retired',
    'RedirectMatch 302 ^/p/(\d+)$ /posts/$1',
    'RewriteEngine On',
    'RewriteRule ^blog/(.*)$ news/$1 [R=301,L]',
    'RewriteCond %{HTTP_HOST} ^www\. [NC]',
    'RewriteRule ^(.*)$ https://shop.test/$1 [R=301,L]',
    'RewriteRule ^(.+?)/?$ $1.html [L]',
    'ErrorDocument 404 /missing.html',
]));
expect('parse redirect count', count($parsed['redirects']), 4);
expect('parse prefix redirect', $parsed['redirects'][0], ['status' => 301, 'pattern' => '^/old-page(/.*)?$', 'target' => '/new-page$1', 'line' => 1]);
expect('parse gone', [$parsed['redirects'][1]['status'], $parsed['redirects'][1]['target']], [410, '']);
expect('parse redirectmatch', [$parsed['redirects'][2]['pattern'], $parsed['redirects'][2]['target']], ['^/p/(\d+)$', '/posts/$1']);
expect('parse rewrite redirect', [$parsed['redirects'][3]['pattern'], $parsed['redirects'][3]['target']], ['^/blog/(.*)$', '/news/$1']);
expect('parse skips conditional', count($parsed['skipped']), 1);
expect('parse 404 page', $parsed['not_found'], '/missing.html');

ServerConfig::save("Redirect 301 /old-page /new-page\nRedirect 410 /retired\n");
$rules = ServerConfig::rules();
expect('rules count redirects', $rules['redirects'], 2);
expectContains('nginx 404', $rules['nginx'], 'error_page 404 /404.html;');
expectContains('nginx redirect', $rules['nginx'], 'location ~ ^/old-page(/.*)?$ { return 301 /new-page$1; }');
expectContains('nginx gone', $rules['nginx'], '{ return 410; }');
expectContains('nginx host', $rules['nginx'], 'server_name shop.test;');
expectContains('nginx root', $rules['nginx'], 'root ' . str_replace(DIRECTORY_SEPARATOR, '/', realpath($serverRoot)) . ';');
expectContains('nginx clean urls', $rules['nginx'], 'try_files $uri $uri.html $uri/ =404;');
expectContains('caddy redirect', $rules['caddy'], 'redir @r1 /new-page{re.r1.1} 301');
expectContains('caddy 404', $rules['caddy'], 'rewrite * /404.html');
expectContains('caddy gone', $rules['caddy'], 'respond @r2 410');
expectContains('traefik redirect', $rules['traefik'], "regex: '^https?://[^/]+/old-page(/.*)?$'");
expectContains('traefik replacement', $rules['traefik'], "replacement: 'https://shop.test/new-page\${1}'");
expectContains('traefik 404', $rules['traefik'], "query: '/404.html'");
expectContains('traefik skips gone', $rules['traefik'], '.htaccess line 2 (410)');
expect('studio path outside site', ServerConfig::studioPath(), '/sneeze/');
expectContains('nginx studio private', $rules['nginx'], 'location ~ ^/sneeze/(data|lib|views|plugins)/ { deny all; }');
expectContains('nginx quotes braces', ServerConfig::rules("RedirectMatch 301 ^/x{2}$ /y\n")['nginx'], 'location ~ "^/x{2}$" { return 301 /y; }');

// Detection: simulate servers through the fetcher hook.
$probeUrls = [];
$serve = static function (callable $answer) use (&$probeUrls): Closure {
    return static function (string $url, array $headers) use ($answer, &$probeUrls): ?array {
        $probeUrls[] = [$url, $headers];
        return $answer($url);
    };
};
$readFile = static function (string $url) use ($serverRoot): ?array {
    $path = parse_url($url, PHP_URL_PATH);
    $file = $serverRoot . $path;
    return is_file($file) ? ['status' => 200, 'body' => (string) file_get_contents($file)] : ['status' => 404, 'body' => ''];
};
ServerConfig::$fetcher = $serve(static function (string $url) use ($readFile): ?array {
    if (str_ends_with($url, '/a/t.txt')) {
        return ['status' => 500, 'body' => 'Internal Server Error'];
    }
    if (str_ends_with($url, '/b/t.txt')) {
        return $readFile(str_replace('/b/t.txt', '/b/r.txt', $url));
    }
    return ['status' => 403, 'body' => 'Forbidden'];
});
$detected = ServerConfig::detect();
expect('detect apache works', $detected['htaccess'], 'works');
expect('detect rewrite on', $detected['rewrite'], true);
expect('detect recommends htaccess', $detected['recommended'], 'htaccess');
expect('detect probe cleaned', glob($serverRoot . '/sneeze-probe-*'), []);
expect('detect asks loopback first', [$probeUrls[0][1], str_starts_with($probeUrls[0][0], 'http://127.0.0.1:8081/sneeze-probe-')], [['Host: shop.test'], true]);

ServerConfig::$fetcher = $serve(static function (string $url) use ($readFile): ?array {
    if (str_ends_with($url, '/a/t.txt')) {
        return ['status' => 500, 'body' => ''];
    }
    return $readFile($url);
});
$detected = ServerConfig::detect();
expect('detect no mod_rewrite', [$detected['htaccess'], $detected['rewrite']], ['works', false]);

$_SERVER['SERVER_SOFTWARE'] = 'Apache/2.4.58';
ServerConfig::$fetcher = $serve($readFile);
$detected = ServerConfig::detect();
expect('detect apache override none', [$detected['htaccess'], $detected['recommended']], ['ignored', 'allowoverride']);

$_SERVER['SERVER_SOFTWARE'] = 'nginx/1.24.0';
ServerConfig::$fetcher = $serve(static function (string $url) use ($readFile, $installDir): ?array {
    if (str_ends_with($url, '/data/config.json')) {
        return ['status' => 200, 'body' => (string) file_get_contents($installDir . '/data/config.json')];
    }
    return $readFile($url);
});
$detected = ServerConfig::detect();
expect('detect nginx ignores', [$detected['server'], $detected['htaccess']], ['nginx', 'ignored']);
expect('detect recommends nginx', $detected['recommended'], 'nginx');
expect('detect data exposed', $detected['data_exposed'], true);

$probeUrls = [];
ServerConfig::$fetcher = $serve(static function (string $url): ?array {
    // loopback refused; public origin answers
    return str_starts_with($url, 'http://127.0.0.1') ? null : ['status' => 404, 'body' => ''];
});
$detected = ServerConfig::detect();
expect('detect falls back to origin', str_starts_with($probeUrls[1][0] ?? '', 'http://shop.test/'), true);
expect('detect unknown on odd answers', $detected['htaccess'], 'unknown');
expect('detect data not exposed', $detected['data_exposed'], false);

