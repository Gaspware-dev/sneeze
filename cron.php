<?php

declare(strict_types=1);

// Run scheduled publish/unpublish from cron: php /path/to/sneeze/cron.php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$installDir = __DIR__;
spl_autoload_register(function (string $class) use ($installDir): void {
    $file = $installDir . '/lib/' . $class . '.php';
    if (is_file($file)) {
        require $file;
    }
});

Config::init($installDir);
if (!Config::isSetupComplete()) {
    fwrite(STDERR, "Sneeze is not set up yet.\n");
    exit(1);
}
Database::connect(Config::dataDir());
Plugins::boot();

$result = Scheduler::run('cli');
echo json_encode($result, JSON_UNESCAPED_SLASHES) . "\n";
exit($result['errors'] === [] ? 0 : 1);
