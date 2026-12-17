<?php

declare(strict_types=1);

// Sign a release zip: SNEEZE_RELEASE_SECRET_KEY=<hex> php tools/release-sign.php sneeze-v2.1.0.zip
// Writes sneeze-v2.1.0.zip.sig next to it. Upload both files as assets of the GitHub release.

if (!function_exists('sodium_crypto_sign_detached')) {
    fwrite(STDERR, "The PHP sodium extension is needed.\n");
    exit(1);
}
$zip = $argv[1] ?? '';
$secret = (string) getenv('SNEEZE_RELEASE_SECRET_KEY');
if (!is_file($zip) || preg_match('/^[a-f0-9]{128}$/', $secret) !== 1) {
    fwrite(STDERR, "Usage: SNEEZE_RELEASE_SECRET_KEY=<128 hex chars> php tools/release-sign.php <release.zip>\n");
    exit(1);
}
$sig = sodium_crypto_sign_detached((string) file_get_contents($zip), (string) hex2bin($secret));
file_put_contents($zip . '.sig', base64_encode($sig));
echo "Wrote {$zip}.sig\n";
