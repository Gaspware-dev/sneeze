<?php

declare(strict_types=1);

/**
 * Child process for tests/upgrade.php. Runs one Sneeze version's Database layer against a data folder.
 *   php upgrade-child.php <lib dir> <install dir> seed|inspect
 * Prints one JSON line. Kept separate because Database holds its connection in a static.
 */
[, $libDir, $installDir, $mode] = $argv + [null, null, null, null];

spl_autoload_register(static function (string $class) use ($libDir): void {
    $file = $libDir . '/' . $class . '.php';
    if (is_file($file)) {
        require $file;
    }
});

Config::init($installDir);
$pdo = Database::connect(Config::dataDir());

if ($mode === 'seed') {
    $now = date('Y-m-d H:i:s');
    $tpl = (int) $pdo->query('SELECT id FROM templates ORDER BY id LIMIT 1')->fetchColumn();
    $pdo->prepare("INSERT INTO users (username, password_hash, role) VALUES ('upgrader', 'x', 'admin')")->execute();
    $pdo->prepare("INSERT INTO pages (title, slug, template_id, status, created_at, updated_at) VALUES (?, ?, ?, 'published', ?, ?)")
        ->execute(['Upgrade Probe', 'upgrade-probe', $tpl, $now, $now]);
    $pageId = (int) $pdo->lastInsertId();
    $type = (int) $pdo->query('SELECT id FROM block_types ORDER BY id LIMIT 1')->fetchColumn();
    $pdo->prepare("INSERT INTO page_blocks (page_id, block_type_id, data_json) VALUES (?, ?, ?)")
        ->execute([$pageId, $type, '{"probe":"kept"}']);
}

$one = static fn (string $sql): mixed => $pdo->query($sql)->fetchColumn();
echo json_encode([
    'user_version' => (int) $one('PRAGMA user_version'),
    'integrity' => $one('PRAGMA integrity_check'),
    'fk_violations' => count($pdo->query('PRAGMA foreign_key_check')->fetchAll()),
    'users' => (int) $one('SELECT COUNT(*) FROM users'),
    'probe_user' => (int) $one("SELECT COUNT(*) FROM users WHERE username = 'upgrader'"),
    'pages' => (int) $one('SELECT COUNT(*) FROM pages'),
    'probe_page' => (string) $one("SELECT title FROM pages WHERE slug = 'upgrade-probe'"),
    'probe_block' => (string) $one("SELECT data_json FROM page_blocks WHERE data_json LIKE '%\"probe\":\"kept\"%'"),
    'templates' => (int) $one('SELECT COUNT(*) FROM templates'),
    'block_types' => (int) $one('SELECT COUNT(*) FROM block_types'),
], JSON_UNESCAPED_SLASHES), "\n";
