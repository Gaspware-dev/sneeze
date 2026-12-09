<?php

declare(strict_types=1);

$installDir = __DIR__;

spl_autoload_register(function (string $class) use ($installDir): void {
    $file = $installDir . '/lib/' . $class . '.php';
    if (is_file($file)) {
        require $file;
    }
});

Config::init($installDir);
ErrorLog::install();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = Plugins::normalizeUri(
    $_SERVER['REQUEST_URI'] ?? '/',
    $_SERVER['SCRIPT_NAME'] ?? ''
);

if (str_starts_with($uri, '/assets/')) {
    // Normally the web server sends these files itself; this covers servers that route everything here.
    $assetsRoot = realpath($installDir . '/assets');
    $assetPath = realpath($installDir . rawurldecode($uri));
    $types = [
        'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'woff2' => 'font/woff2',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'ico' => 'image/x-icon',
        'svg' => 'image/svg+xml',
    ];
    $ext = $assetPath === false ? '' : strtolower(pathinfo($assetPath, PATHINFO_EXTENSION));
    if ($assetsRoot !== false && $assetPath !== false && is_file($assetPath)
        && str_starts_with($assetPath, $assetsRoot . DIRECTORY_SEPARATOR) && isset($types[$ext])) {
        header('Content-Type: ' . $types[$ext]);
        header('X-Content-Type-Options: nosniff');
        if (in_array($ext, ['js', 'css'], true)) {
            // Studio scripts and styles change with every update and import each other by plain path, so a
            // cached copy would pair old scripts with new pages. Revalidate on each load instead.
            $etag = '"' . dechex((int) filemtime($assetPath)) . '-' . dechex((int) filesize($assetPath)) . '"';
            header('Cache-Control: no-cache');
            header('ETag: ' . $etag);
            if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
                http_response_code(304);
                exit;
            }
        } else {
            header('Cache-Control: public, max-age=3600');
        }
        header('Content-Length: ' . filesize($assetPath));
        readfile($assetPath);
        exit;
    }
    http_response_code(404);
    exit;
}

// Static files above need no database or session.
Requirements::check();
Database::connect(Config::dataDir());
Auth::startSession($installDir);

// The studio is never meant to be framed by another site, and its responses are not for sniffing.
header('X-Frame-Options: SAMEORIGIN');
// No plugins, no <base> tricks, forms only post back here. Scripts are not restricted: the studio loads
// its editors from a CDN and plugins add their own code.
header("Content-Security-Policy: frame-ancestors 'self'; object-src 'none'; base-uri 'self'; form-action 'self'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
// Studio pages and API answers belong to one signed-in person: never keep them in a shared cache.
header('Cache-Control: no-store');
if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
    header('Strict-Transport-Security: max-age=15552000');
}

if (Config::isSetupComplete()) {
    Plugins::boot();
}

if (str_starts_with($uri, '/plugin-assets/')) {
    if (!Config::isSetupComplete()) {
        http_response_code(404);
        exit;
    }
    Plugins::serveAsset($uri);
    exit;
}

if ($uri === '/cron/run') {
    header('Content-Type: application/json');
    $bearer = preg_match('/^Bearer\s+(\S+)$/i', $_SERVER['HTTP_AUTHORIZATION'] ?? '', $m) ? $m[1] : '';
    $given = $bearer !== '' ? $bearer : (string) ($_GET['token'] ?? '');
    if (!Config::isSetupComplete() || !Scheduler::checkToken($given)) {
        http_response_code(403);
        echo '{"error":"Forbidden"}';
        exit;
    }
    echo json_encode(Scheduler::run('http'), JSON_UNESCAPED_SLASHES);
    exit;
}

if (str_starts_with($uri, '/api/')) {
    set_exception_handler([Api::class, 'failed']);
    Api::handle($method, $uri);
    exit;
}

$assetBase = Config::adminUrl('assets');
$routePrefix = Config::routePrefix();
$title = Config::get(ConfigKeys::SITE_TITLE, 'Sneeze Admin');

if (!Config::isSetupComplete()) {
    require __DIR__ . '/views/setup.php';
    exit;
}

if ($uri === '/login') {
    if (Auth::user()) {
        header('Location: ' . Config::adminUrl());
        exit;
    }
    require __DIR__ . '/views/login.php';
    exit;
}

if ($uri === '/reset') {
    require __DIR__ . '/views/reset.php';
    exit;
}

if (!Auth::user()) {
    header('Location: ' . Config::routeUrl('login'));
    exit;
}

// The studio answers at /, and at an address per panel (/home, /pages/about, /settings/themes, ...)
// so a reload or a shared link lands on the same panel. The browser picks the panel from the address.
if ($uri === '/' || $uri === '' || preg_match(
    '#^/(?:(?:home|dashboard|all-pages|pages|library|media|forms|design|users|settings|plugin-[A-Za-z0-9_-]+)(?:/[^/]+)?|plugin(?:/[^/]+){1,2})$#',
    $uri
) === 1) {
    require __DIR__ . '/views/admin.php';
    exit;
}

http_response_code(404);
echo 'Not found';
