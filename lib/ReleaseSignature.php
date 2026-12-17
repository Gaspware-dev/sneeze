<?php

declare(strict_types=1);

/**
 * Detached Ed25519 signatures for Sneeze release zips.
 *
 * A release carries two assets: sneeze-<tag>.zip and sneeze-<tag>.zip.sig (the base64 signature of the zip's
 * bytes). The updater installs nothing it cannot verify against PUBLIC_KEY, so a changed update_repo setting or a
 * hijacked GitHub account cannot push code to sites. Generate the key pair and sign releases with
 * tools/release-keygen.php and tools/release-sign.php (docs/RELEASING.md); keep the secret key off the server and out of the repo.
 */
final class ReleaseSignature
{
    /** Hex of the 32-byte Ed25519 public key that release zips must be signed with. Set once with the maintainer's key. */
    public const PUBLIC_KEY = '';

    /** Tests only: replaces PUBLIC_KEY. */
    public static ?string $publicKey = null;

    public static function key(): string
    {
        return strtolower(trim(self::$publicKey ?? self::PUBLIC_KEY));
    }

    /** @throws RuntimeException when the zip is not signed by the release key */
    public static function verifyFile(string $zipPath, string $signatureBase64): void
    {
        $key = self::key();
        if (preg_match('/^[a-f0-9]{64}$/', $key) !== 1) {
            throw new RuntimeException('This copy of Sneeze has no release signing key, so it cannot verify updates. Update by uploading a zip, or see docs/RELEASING.md.');
        }
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            throw new RuntimeException('The PHP sodium extension is needed to verify updates');
        }
        $sig = base64_decode(trim($signatureBase64), true);
        if ($sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new RuntimeException('The update signature is not valid. Nothing was installed.');
        }
        $bytes = @file_get_contents($zipPath);
        if (!is_string($bytes) || !sodium_crypto_sign_verify_detached($sig, $bytes, (string) hex2bin($key))) {
            throw new RuntimeException('The update does not match its signature. Nothing was installed.');
        }
    }
}
