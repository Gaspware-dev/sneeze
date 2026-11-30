<?php

declare(strict_types=1);

/**
 * Encrypts deploy credentials at rest with a random key kept in data/deploy.key (mode 0600),
 * apart from the database. A copy of sneeze.db or a site backup therefore does not carry usable
 * passwords or tokens. Moving the site to another server means entering them again.
 */
final class DeploySecrets
{
    private const CIPHER = 'aes-256-gcm';
    private const PREFIX = 'v1:';

    /** @param array<string, string> $values */
    public static function seal(array $values): string
    {
        if ($values === []) {
            return '';
        }
        if (!function_exists('openssl_encrypt') || !in_array(self::CIPHER, openssl_get_cipher_methods(), true)) {
            throw new DeployException('The PHP openssl extension is needed to store deploy credentials');
        }
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(json_encode($values, JSON_THROW_ON_ERROR), self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new DeployException('Could not encrypt deploy credentials');
        }
        return self::PREFIX . base64_encode($iv . $tag . $cipher);
    }

    /** @return array<string, string> */
    public static function open(string $sealed): array
    {
        if ($sealed === '' || !str_starts_with($sealed, self::PREFIX)) {
            return [];
        }
        $raw = base64_decode(substr($sealed, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) < 29) {
            return [];
        }
        $plain = openssl_decrypt(
            substr($raw, 28),
            self::CIPHER,
            self::key(),
            OPENSSL_RAW_DATA,
            substr($raw, 0, 12),
            substr($raw, 12, 16)
        );
        $data = $plain === false ? null : json_decode($plain, true);
        return is_array($data) ? array_map('strval', $data) : [];
    }

    private static function key(): string
    {
        $path = Config::dataDir() . '/deploy.key';
        $key = is_file($path) ? (string) file_get_contents($path) : '';
        if (strlen($key) === 32) {
            return $key;
        }
        $key = random_bytes(32);
        if (!is_dir(Config::dataDir())) {
            mkdir(Config::dataDir(), 0750, true);
        }
        if (file_put_contents($path, $key, LOCK_EX) === false) {
            throw new DeployException('Could not write data/deploy.key');
        }
        @chmod($path, 0600);
        return $key;
    }
}
