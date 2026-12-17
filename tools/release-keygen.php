<?php

declare(strict_types=1);

// One-time: php tools/release-keygen.php
// Prints the public key (paste into ReleaseSignature::PUBLIC_KEY) and the secret key (keep it offline, never commit it).

if (!function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "The PHP sodium extension is needed.\n");
    exit(1);
}
$pair = sodium_crypto_sign_keypair();
echo 'PUBLIC_KEY  ' . bin2hex(sodium_crypto_sign_publickey($pair)) . "\n";
echo 'SECRET_KEY  ' . bin2hex(sodium_crypto_sign_secretkey($pair)) . "\n";
