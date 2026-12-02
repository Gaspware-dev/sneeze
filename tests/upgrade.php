<?php

declare(strict_types=1);

/**
 * Upgrade-path test: build a site with an older Sneeze release, then open it with this checkout.
 *
 *   php tests/upgrade.php [git-ref]      (default: newest v* tag; SNEEZE_UPGRADE_FROM also works)
 *
 * Checks that the schema reaches the current version, nothing is lost, the integrity and foreign-key
 * checks pass, running the migrations a second time changes nothing, and a database rewound to an
 * early schema version migrates forward again. Needs git history for the tag (CI uses fetch-depth 0).
 */

$root = dirname(__DIR__);
$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
    if ($ok) {
        echo "ok  {$label}\n";
        return;
    }
    $failed++;
    fwrite(STDERR, "FAIL {$label}" . ($detail !== '' ? "\n  {$detail}" : '') . "\n");
};

$ref = $argv[1] ?? getenv('SNEEZE_UPGRADE_FROM') ?: '';
if ($ref === '') {
    $tags = trim((string) shell_exec('git -C ' . escapeshellarg($root) . ' tag --list "v*" --sort=-v:refname 2>/dev/null'));
    $ref = $tags === '' ? '' : strtok($tags, "\n");
}
if ($ref === '' || !shell_exec('git -C ' . escapeshellarg($root) . ' rev-parse --verify --quiet ' . escapeshellarg($ref . '^{commit}'))) {
    fwrite(STDERR, "SKIP no release tag found to upgrade from (fetch tags: git fetch --tags)\n");
    exit(0);
}

$tmp = sys_get_temp_dir() . '/sneeze-upgrade-' . bin2hex(random_bytes(4));
$oldLib = $tmp . '/old-lib';
$install = $tmp . '/install';
mkdir($oldLib, 0755, true);
mkdir($install . '/data', 0755, true);

exec('git -C ' . escapeshellarg($root) . ' archive ' . escapeshellarg($ref) . ' lib | tar -x -C ' . escapeshellarg($oldLib) . ' --strip-components=1 2>&1', $out, $code);
$check("extract lib from {$ref}", $code === 0 && is_file($oldLib . '/Database.php'), implode("\n", $out));

$run = static function (string $lib, string $mode) use ($root, $install): array {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tests/upgrade-child.php') . ' '
        . escapeshellarg($lib) . ' ' . escapeshellarg($install) . ' ' . escapeshellarg($mode) . ' 2>&1';
    $raw = (string) shell_exec($cmd);
    $line = trim(strrchr("\n" . trim($raw), "\n") ?: '');
    $data = json_decode($line, true);
    return is_array($data) ? $data : ['error' => $raw];
};

$old = $run($oldLib, 'seed');
$check("{$ref} creates a site", isset($old['user_version']), (string) ($old['error'] ?? ''));

$new = $run($root . '/lib', 'inspect');
$check('current code opens the old site', isset($new['user_version']), (string) ($new['error'] ?? ''));

if (isset($old['user_version'], $new['user_version'])) {
    $check('schema version does not go down', $new['user_version'] >= $old['user_version'], json_encode([$old['user_version'], $new['user_version']]));
    $check('integrity check passes', $new['integrity'] === 'ok');
    $check('no foreign key violations', $new['fk_violations'] === 0);
    $check('users kept', $new['users'] === $old['users'] && $new['probe_user'] === 1);
    $check('pages kept', $new['pages'] === $old['pages'] && $new['probe_page'] === 'Upgrade Probe');
    $check('block data kept', str_contains($new['probe_block'], 'kept'));
    $check('templates and block types kept', $new['templates'] >= $old['templates'] && $new['block_types'] >= $old['block_types']);

    $again = $run($root . '/lib', 'inspect');
    $check('second open changes nothing', array_diff_assoc($again, $new) === [] && array_diff_assoc($new, $again) === []);
}

// Rewind the version marker: a half-finished earlier update must be safe to run again.
$pdo = new PDO('sqlite:' . $install . '/data/sneeze.db');
$pdo->exec('PRAGMA user_version = 3');
unset($pdo);
$rewound = $run($root . '/lib', 'inspect');
$check('rewound to version 3 migrates forward again', isset($new['user_version'], $rewound['user_version']) && $rewound['user_version'] === $new['user_version'] && $rewound['pages'] === $new['pages'], (string) ($rewound['error'] ?? ''));

exec('rm -rf ' . escapeshellarg($tmp));
echo $failed === 0 ? "upgrade tests passed\n" : "{$failed} upgrade check(s) failed\n";
exit($failed === 0 ? 0 : 1);
