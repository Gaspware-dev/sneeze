<?php

declare(strict_types=1);

if (!class_exists('ZipArchive')) {
    fwrite(STDERR, "These tests need the PHP zip extension (try: php -d extension=zip tests/run.php).
");
    exit(1);
}

$failed = 0;
$passed = 0;
$quiet = false; // true while --only replays earlier files just to build state


define('SNEEZE_ROOT', dirname(__DIR__));

$installDir = sys_get_temp_dir() . '/sneeze-test-' . bin2hex(random_bytes(4));
mkdir($installDir, 0755, true);
mkdir($installDir . '/lib', 0755, true);

spl_autoload_register(function (string $class): void {
    $file = dirname(__DIR__) . '/lib/' . $class . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require dirname(__DIR__) . '/lib/Interpolator.php';
require dirname(__DIR__) . '/lib/Minifier.php';


// Tests never reach the real marketplace; the signed-marketplace suite sets its own keys and transport.
PluginMarketplace::$keysOverride = [];
