<?php

declare(strict_types=1);

function expect(string $label, mixed $actual, mixed $expected): void
{
    global $failed, $passed, $quiet;
    if ($actual !== $expected) {
        $failed++;
        $quiet || fwrite(STDERR, "FAIL {$label}\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");
        return;
    }
    $passed++;
    echo "ok  {$label}\n";
}

function expectContains(string $label, string $haystack, string $needle): void
{
    global $failed, $passed, $quiet;
    if (!str_contains($haystack, $needle)) {
        $failed++;
        $quiet || fwrite(STDERR, "FAIL {$label}\n  missing: {$needle}\n");
        return;
    }
    $passed++;
    echo "ok  {$label}\n";
}

/** The studio API's source: Api.php plus the route groups it hands over to (ApiPages.php, ApiMedia.php, ...). */
function adminJsSource(): string
{
    $dir = dirname(__DIR__) . '/assets/js';
    $out = '';
    foreach (array_merge([$dir . '/admin.js'], glob($dir . '/admin/*.js') ?: []) as $file) {
        $out .= (string) file_get_contents($file) . "\n";
    }
    return (string) preg_replace('/^export /m', '', $out);
}

function apiSource(): string
{
    $out = '';
    foreach (glob(dirname(__DIR__) . '/lib/Api*.php') ?: [] as $file) {
        $out .= (string) file_get_contents($file) . "\n";
    }
    return $out;
}

function rmTreeTest(string $d): void { foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $i) { $i->isDir() ? rmdir($i->getPathname()) : unlink($i->getPathname()); } rmdir($d); }

function addMediaFile(string $bytes, string $filename, string $mime): array
{
    $ext = pathinfo($filename, PATHINFO_EXTENSION) ?: 'bin';
    $key = '2026/' . bin2hex(random_bytes(4)) . '.' . $ext;
    $dest = MediaStore::draftAbs($key);
    if (!is_dir(dirname($dest))) {
        mkdir(dirname($dest), 0755, true);
    }
    file_put_contents($dest, $bytes);
    Database::pdo()->prepare(
        'INSERT INTO media (filename, path, mime, size, uploaded_by) VALUES (?, ?, ?, ?, NULL)'
    )->execute([$filename, $key, $mime, strlen($bytes)]);

    return [
        'id' => (int) Database::pdo()->lastInsertId(),
        'path' => Config::uploadDir() . '/' . $key,
        'storage_key' => $key,
        'mime' => $mime,
        'size' => strlen($bytes),
    ];
}

function copyPluginDir(string $from, string $to): void
{
    if (!is_dir($to) && !mkdir($to, 0755, true) && !is_dir($to)) {
        throw new RuntimeException('Could not copy plugin directory');
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $dest = $to . '/' . $iterator->getSubPathname();
        if ($item->isDir()) {
            if (!is_dir($dest)) {
                mkdir($dest, 0755, true);
            }
            continue;
        }
        $parent = dirname($dest);
        if (!is_dir($parent)) {
            mkdir($parent, 0755, true);
        }
        copy($item->getPathname(), $dest);
    }
}

function remigrate(): void
{
    $prop = new ReflectionProperty(Database::class, 'pdo');
    $prop->setValue(null, null);
    Database::connect(Config::dataDir());
}

function expectThrows(string $label, callable $call, string $needle): void
{
    $message = '';
    try {
        $call();
    } catch (Throwable $e) {
        $message = $e->getMessage();
    }
    expectContains($label, $message, $needle);
}

function pluginOption(string $pluginId, string $key): mixed
{
    $stmt = Database::pdo()->prepare(
        'SELECT value_json FROM plugin_options WHERE plugin_id = ? AND option_key = ?'
    );
    $stmt->execute([$pluginId, $key]);
    $json = $stmt->fetchColumn();
    return json_decode((string) $json, true);
}

function pluginById(array $plugins, string $id): ?array
{
    foreach ($plugins as $plugin) {
        if (($plugin['id'] ?? '') === $id) {
            return $plugin;
        }
    }
    return null;
}

function expectRejected(string $label, string $installDir, string $call, string $needle): void
{
    $repo = dirname(__DIR__);
    $script = $installDir . '/reject-' . bin2hex(random_bytes(4)) . '.php';
    $source = "<?php\ndeclare(strict_types=1);\n"
        . '$repo = ' . var_export($repo, true) . ";\n"
        . '$install = ' . var_export($installDir, true) . ";\n"
        . <<<'PHP'
spl_autoload_register(function (string $class) use ($repo): void {
    $file = $repo . '/lib/' . $class . '.php';
    if (is_file($file)) {
        require $file;
    }
});
Config::init($install);
Database::connect(Config::dataDir());
PHP
        . "\n" . $call . "\n";
    file_put_contents($script, $source);
    $pipes = [];
    $proc = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    @unlink($script);
    $data = json_decode((string) $stdout, true);
    $message = is_array($data) ? (string) ($data['error'] ?? '') : '';
    if ($message === '') {
        fwrite(STDERR, "reject helper {$label}\nstderr: {$stderr}\nstdout: {$stdout}\n");
    }
    expectContains($label, $message, $needle);
}

function w3cErrors(string $html): array
{
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: text/html; charset=utf-8\r\nUser-Agent: SneezeTests/1.0\r\n",
            'content' => $html,
            'timeout' => 25,
            'ignore_errors' => true,
        ],
    ]);
    $raw = @file_get_contents('https://validator.w3.org/nu/?out=json', false, $context);
    if ($raw === false) {
        return ['validator unreachable'];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return ['validator returned non-json'];
    }
    $errors = [];
    foreach ($data['messages'] ?? [] as $message) {
        if (($message['type'] ?? '') === 'error') {
            $errors[] = ($message['message'] ?? 'error') . ' (line ' . ($message['lastLine'] ?? '?') . ')';
        }
    }
    return $errors;
}

/** Runs a studio API route in-process; returns [status, error message] (200, '' when it answered normally). */
function apiError(string $method, string $uri): array
{
    $before = Response::$throw;
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? null;
    unset($_SERVER['HTTP_AUTHORIZATION']); // a leftover bearer header from earlier tests would bypass the session
    // Auth remembers the last bearer token it saw; a session request must not inherit it.
    (new ReflectionProperty(Auth::class, 'token'))->setValue(null, null);
    Response::$throw = true;
    ob_start();
    try {
        Api::handle($method, $uri);
        return [200, ''];
    } catch (Throwable $e) {
        return [(int) $e->getCode(), $e->getMessage()];
    } finally {
        ob_end_clean();
        Response::$throw = $before;
        if ($auth !== null) {
            $_SERVER['HTTP_AUTHORIZATION'] = $auth;
        }
    }
}
