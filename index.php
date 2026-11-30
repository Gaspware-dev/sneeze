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
Requirements::check();
Database::connect(Config::dataDir());
Auth::startSession($installDir);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = Plugins::normalizeUri(
    $_SERVER['REQUEST_URI'] ?? '/',
    $_SERVER['SCRIPT_NAME'] ?? ''
);

if (str_starts_with($uri, '/assets/')) {
    $assetPath = $installDir . $uri;
    if (is_file($assetPath)) {
        $ext = strtolower(pathinfo($assetPath, PATHINFO_EXTENSION));
        $types = [
            'css' => 'text/css',
            'js' => 'application/javascript',
            'woff2' => 'font/woff2',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'svg' => 'image/svg+xml',
        ];
        header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
        readfile($assetPath);
        exit;
    }
    http_response_code(404);
    exit;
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
    Api::handle($method, $uri);
    exit;
}

$assetBase = Config::adminUrl('assets');
$title = Config::get('site_title', 'Sneeze Admin');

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

if (!Auth::user()) {
    header('Location: ' . Config::adminUrl('login'));
    exit;
}

if ($uri === '/' || $uri === '') {
    require __DIR__ . '/views/admin.php';
    exit;
}

http_response_code(404);
echo 'Not found';
