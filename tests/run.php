<?php

declare(strict_types=1);

// Test runner. Usage:
//   php tests/run.php                 run every file in tests/suite/ in name order
//   php tests/run.php --only=plugins  run files whose name contains the substring
//   php tests/run.php --online        also run assertions that need the network (W3C validator)
//
// Suite files share globals and database state, so they run in order. With --only, files before the
// first match are replayed silently (output and counts discarded) to rebuild that state, and files
// after the last match are skipped.

$__only = null;
define('SNEEZE_ONLINE', in_array('--online', $argv, true));
foreach ($argv as $__arg) {
    if (str_starts_with($__arg, '--only=')) {
        $__only = substr($__arg, 7);
    }
}

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/helpers.php';

$__files = glob(__DIR__ . '/suite/*.php') ?: [];
sort($__files);
$__match = static fn(string $n): bool => $__only === null || str_contains($n, $__only);
$__last = -1;
foreach ($__files as $__k => $__f) {
    if ($__match(basename($__f, '.php'))) {
        $__last = $__k;
    }
}
foreach ($__files as $__k => $__f) {
    if ($__k > $__last) {
        break;
    }
    if ($__match(basename($__f, '.php'))) {
        require $__f;
        continue;
    }
    $__p = $passed;
    $__fl = $failed;
    $quiet = true;
    ob_start();
    require $__f;
    ob_end_clean();
    $quiet = false;
    $passed = $__p;
    $failed = $__fl;
}

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
