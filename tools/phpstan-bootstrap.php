<?php
// PHPStan bootstrap: same flat autoloader as index.php (lib/Foo.php -> class Foo).
spl_autoload_register(static function (string $class): void {
    $file = dirname(__DIR__) . '/lib/' . $class . '.php';
    if (is_file($file)) {
        require $file;
    }
});
