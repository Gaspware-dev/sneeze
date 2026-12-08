<?php

declare(strict_types=1);

/**
 * Command-line tool test: sets up a throwaway site, then runs cli.php against it as a real process.
 *   php tests/cli.php
 */
if (!class_exists('ZipArchive')) {
    fwrite(STDERR, "These tests need the PHP zip extension (try: php -d extension=zip tests/cli.php).
");
    exit(1);
}
$root = dirname(__DIR__);
spl_autoload_register(static function (string $class) use ($root): void {
    $file = $root . '/lib/' . $class . '.php';
    if (is_file($file)) {
        require $file;
    }
});

$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
    if ($ok) {
        echo "ok  {$label}\n";
        return;
    }
    $failed++;
    fwrite(STDERR, "FAIL {$label}" . ($detail !== '' ? "\n  {$detail}" : '') . "\n");
};

$tmp = sys_get_temp_dir() . '/sneeze-cli-' . bin2hex(random_bytes(4));
$site = $tmp . '/site';
mkdir($site . '/uploads', 0755, true);
mkdir($tmp . '/install/data', 0755, true);
Config::init($tmp . '/install');
Config::set('setup_complete', true);
Config::set('site_root', $site);
Config::set('site_web_base', '/');
Config::set('upload_dir', 'uploads');
Config::save();
Database::connect(Config::dataDir());
Auth::createUser('boss', 'boss-pass-123', 'admin');

/** @return array{0: int, 1: string, 2: string} */
$cli = static function (array $args, array $env = [], string $stdin = '') use ($root, $tmp): array {
    $proc = proc_open(
        array_merge([PHP_BINARY, $root . '/cli.php'], $args),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        ['SNEEZE_INSTALL_DIR' => $tmp . '/install', 'PATH' => getenv('PATH') ?: ''] + $env + array_filter(['PHP_INI_SCAN_DIR' => getenv('PHP_INI_SCAN_DIR')])
    );
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), (string) $out, (string) $err];
};

[$code, $out] = $cli(['help']);
$check('help exits 0 and lists commands', $code === 0 && str_contains($out, 'user:reset-link'));
[$code, , $err] = $cli(['nonsense']);
$check('unknown command exits 2', $code === 2 && str_contains($err, 'Unknown command'), $err);

[$code, $out] = $cli(['status']);
$check('status shows version, pages and users', $code === 0 && str_contains($out, 'Sneeze ') && str_contains($out, 'Users: 1'), $out);

[$code, $out] = $cli(['health']);
$check('health lists checks', str_contains($out, 'PHP version') && ($code === 0 || $code === 1), $out);

[$code, $out] = $cli(['users']);
$check('users lists the admin', $code === 0 && str_contains($out, 'boss'), $out);

[$code, , $err] = $cli(['user:add', 'ed']);
$check('user:add without a password source exits 2', $code === 2 && str_contains($err, 'SNEEZE_PASSWORD'), $err);
[$code, $out] = $cli(['user:add', 'ed', '--role=editor', '--email=Ed@Example.com'], ['SNEEZE_PASSWORD' => 'ed-pass-12345']);
$check('user:add creates the user', $code === 0 && str_contains($out, 'Added ed (editor)'), $out);
[$code, , $err] = $cli(['user:add', 'ed'], ['SNEEZE_PASSWORD' => 'ed-pass-12345']);
$check('user:add refuses a taken name', $code === 1 && str_contains($err, 'already exists'), $err);
[$code, , $err] = $cli(['user:add', 'weak'], ['SNEEZE_PASSWORD' => 'short']);
$check('user:add enforces the password rules', $code === 1 && str_contains($err, 'at least 8'), $err);
$row = Database::pdo()->query("SELECT email, password_hash FROM users WHERE username = 'ed'")->fetch();
$check('user:add stores the email and a hash', $row['email'] === 'ed@example.com' && password_verify('ed-pass-12345', $row['password_hash']));

[$code] = $cli(['user:password', 'ed', '--password-stdin'], [], "ed-new-pass-1\n");
$row = Database::pdo()->query("SELECT password_hash FROM users WHERE username = 'ed'")->fetch();
$check('user:password sets a new password from stdin', $code === 0 && password_verify('ed-new-pass-1', $row['password_hash']));
[$code, , $err] = $cli(['user:password', 'ghost'], ['SNEEZE_PASSWORD' => 'whatever-123']);
$check('user:password knows when the user is missing', $code === 1 && str_contains($err, 'No user named'), $err);

[$code, $out] = $cli(['user:reset-link', 'ed']);
$check('user:reset-link prints a link with a token', $code === 0 && preg_match('#/reset\?token=[a-f0-9]{64}#', $out) === 1, $out);

[$code, $out] = $cli(['publish', '--all']);
$check('publish --all publishes', $code === 0 && str_contains($out, 'Published'), $out);
$check('published files exist in the site folder', is_file($site . '/index.html'));
[$code, , $err] = $cli(['publish', 'no-such-page']);
$check('publish names a missing page', $code === 1 && str_contains($err, 'No page'), $err);
[$code, , $err] = $cli(['publish']);
$check('publish without a target exits 2', $code === 2, $err);

$zip = $tmp . '/backup.zip';
[$code, $out] = $cli(['backup', $zip]);
$check('backup writes the zip', $code === 0 && is_file($zip) && filesize($zip) > 1000, $out);
$check('backup is a real site backup', (function () use ($zip): bool {
    $z = new ZipArchive();
    return $z->open($zip) === true && $z->locateName('sneeze.db') !== false && $z->locateName('manifest.json') !== false;
})());

[$code, $out] = $cli(['deploy']);
$check('deploy with no targets says so', $code === 0 && str_contains($out, 'No deploy targets'), $out);
[$code, $out] = $cli(['cron']);
$check('cron runs the scheduler', $code === 0 && str_contains($out, '"published"'), $out);
[$code, $out] = $cli(['trash:empty']);
$check('trash:empty works', $code === 0 && str_contains($out, 'Removed'), $out);

Database::disconnect();
gc_collect_cycles();
$leftovers = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($leftovers as $item) {
    $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
}
@rmdir($tmp);
echo $failed === 0 ? "cli tests passed\n" : "{$failed} cli check(s) failed\n";
exit($failed === 0 ? 0 : 1);
